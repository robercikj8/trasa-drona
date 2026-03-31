#!/usr/bin/env python3
"""
Skrypt do reaktywacji kontaktów wypisanych (unsubscribed) w MailerLite New API.

UWAGA PRAWNA (RODO / CAN-SPAM / PECR):
    Programowe przywracanie statusu "active" kontaktom, które się wypisały,
    jest dopuszczalne WYŁĄCZNIE gdy:
    - Posiadasz udokumentowaną ponowną zgodę kontaktu (re-opt-in)
    - Wypisanie nastąpiło omyłkowo (np. błąd integracji, migracja danych)
    - Działasz na podstawie decyzji prawnej lub audytu compliance

    Reaktywowanie kontaktów bez ich zgody narusza RODO (art. 7 ust. 3),
    dyrektywę ePrivacy/PECR oraz CAN-SPAM Act. Odpowiedzialność za zgodność
    z prawem spoczywa na użytkowniku skryptu.
"""

import json
import logging
import os
import time
from datetime import datetime, date

import requests

# =============================================================================
# KONFIGURACJA — edytuj tylko tę sekcję
# =============================================================================

API_KEY = os.environ.get("MAILERLITE_API_KEY", "twój_klucz_api")

# Przedział dat wypisania (inclusive) — format YYYY-MM-DD
DATE_FROM = "2025-12-01"
DATE_TO = "2025-12-31"

# Tryb suchy — True = tylko loguje co ZROBIŁBY, nie wysyła żadnych zmian
DRY_RUN = True

# Opóźnienie między requestami resubscribe (sekundy) — ochrona przed rate limit
REQUEST_DELAY = 0.2

# Maksymalna liczba kontaktów na stronę (MailerLite max 1000)
PAGE_LIMIT = 1000

# Retry przy błędach sieciowych / rate limit
MAX_RETRIES = 3
BACKOFF_BASE = 2  # sekundy — exponential backoff: 2, 4, 8...

# =============================================================================
# LOGGING — plik + konsola
# =============================================================================

LOG_FILENAME = f"resubscribe_log_{date.today().isoformat()}.txt"

logger = logging.getLogger("mailerlite_resubscribe")
logger.setLevel(logging.DEBUG)

# Handler: plik
fh = logging.FileHandler(LOG_FILENAME, encoding="utf-8")
fh.setLevel(logging.DEBUG)
fh.setFormatter(logging.Formatter("%(asctime)s [%(levelname)s] %(message)s"))
logger.addHandler(fh)

# Handler: konsola
ch = logging.StreamHandler()
ch.setLevel(logging.INFO)
ch.setFormatter(logging.Formatter("%(asctime)s [%(levelname)s] %(message)s"))
logger.addHandler(ch)

# =============================================================================
# STAŁE API
# =============================================================================

BASE_URL = "https://connect.mailerlite.com/api"
HEADERS = {
    "Authorization": f"Bearer {API_KEY}",
    "Content-Type": "application/json",
    "Accept": "application/json",
}


# =============================================================================
# FUNKCJE POMOCNICZE
# =============================================================================


def _request_with_retry(method, url, **kwargs):
    """
    Wykonuje request HTTP z obsługą retry (429 rate limit, timeout, błędy sieciowe).
    Zwraca obiekt Response lub rzuca wyjątek po wyczerpaniu prób.
    """
    for attempt in range(1, MAX_RETRIES + 1):
        try:
            response = requests.request(
                method, url, headers=HEADERS, timeout=30, **kwargs
            )

            # Rate limit — czekamy i ponawiamy
            if response.status_code == 429:
                retry_after = int(response.headers.get("Retry-After", BACKOFF_BASE ** attempt))
                logger.warning(
                    "Rate limit (429) — ponawiam za %ds (próba %d/%d)",
                    retry_after, attempt, MAX_RETRIES,
                )
                time.sleep(retry_after)
                continue

            return response

        except requests.exceptions.Timeout:
            wait = BACKOFF_BASE ** attempt
            logger.warning(
                "Timeout — ponawiam za %ds (próba %d/%d)",
                wait, attempt, MAX_RETRIES,
            )
            time.sleep(wait)

        except requests.exceptions.RequestException as exc:
            wait = BACKOFF_BASE ** attempt
            logger.warning(
                "Błąd sieciowy: %s — ponawiam za %ds (próba %d/%d)",
                exc, wait, attempt, MAX_RETRIES,
            )
            time.sleep(wait)

    raise requests.exceptions.RetryError(
        f"Wyczerpano {MAX_RETRIES} prób dla {method} {url}"
    )


# =============================================================================
# POBIERANIE KONTAKTÓW UNSUBSCRIBED
# =============================================================================


def get_unsubscribed(date_from: str, date_to: str) -> list[dict]:
    """
    Pobiera wszystkich kontaktów ze statusem 'unsubscribed' z paginacją cursor-based.
    Filtruje po stronie klienta — zwraca tylko te, których pole unsubscribed_at
    mieści się w przedziale [date_from, date_to] (inclusive).

    Zwraca listę słowników z kluczami: id, email, unsubscribed_at.
    """
    dt_from = datetime.strptime(date_from, "%Y-%m-%d")
    dt_to = datetime.strptime(date_to, "%Y-%m-%d").replace(hour=23, minute=59, second=59)

    filtered = []
    cursor = None
    page_num = 0

    logger.info("Pobieram kontakty unsubscribed z przedziału %s — %s", date_from, date_to)

    while True:
        page_num += 1
        params = {
            "filter[status]": "unsubscribed",
            "limit": PAGE_LIMIT,
        }
        if cursor:
            params["cursor"] = cursor

        logger.debug("Pobieram stronę %d (cursor=%s)", page_num, cursor or "start")

        resp = _request_with_retry("GET", f"{BASE_URL}/subscribers", params=params)

        if resp.status_code != 200:
            logger.error(
                "Błąd API przy pobieraniu kontaktów: %d %s",
                resp.status_code, resp.text,
            )
            raise RuntimeError(f"GET /subscribers zwrócił {resp.status_code}: {resp.text}")

        data = resp.json()
        subscribers = data.get("data", [])

        if not subscribers:
            logger.debug("Brak kontaktów na stronie %d — kończę paginację", page_num)
            break

        for sub in subscribers:
            unsub_at_raw = sub.get("unsubscribed_at")
            if not unsub_at_raw:
                continue

            # MailerLite zwraca daty w formacie ISO 8601: "2025-12-15 10:30:00"
            try:
                unsub_at = datetime.strptime(unsub_at_raw, "%Y-%m-%d %H:%M:%S")
            except ValueError:
                # Alternatywny format z T i Z
                try:
                    unsub_at = datetime.fromisoformat(unsub_at_raw.replace("Z", "+00:00")).replace(tzinfo=None)
                except ValueError:
                    logger.warning("Nierozpoznany format daty '%s' dla %s — pomijam", unsub_at_raw, sub.get("email"))
                    continue

            if dt_from <= unsub_at <= dt_to:
                filtered.append({
                    "id": sub["id"],
                    "email": sub["email"],
                    "unsubscribed_at": unsub_at_raw,
                })

        # Paginacja cursor-based — sprawdzamy meta.next_cursor
        meta = data.get("meta", {})
        next_cursor = meta.get("next_cursor")

        if not next_cursor:
            logger.debug("Brak next_cursor — koniec paginacji po stronie %d", page_num)
            break

        cursor = next_cursor
        time.sleep(REQUEST_DELAY)

    logger.info(
        "Znaleziono %d kontaktów unsubscribed w przedziale %s — %s (przeszukano %d stron)",
        len(filtered), date_from, date_to, page_num,
    )
    return filtered


# =============================================================================
# REAKTYWACJA KONTAKTU
# =============================================================================


def resubscribe_contact(subscriber_id: str, email: str) -> str:
    """
    Zmienia status kontaktu na 'active' przez PUT /subscribers/{id}.

    Zwraca jeden z wyników:
        "success"  — status zmieniony
        "skipped"  — MailerLite zablokował operację (422 / 403)
        "error"    — inny błąd
    """
    if DRY_RUN:
        logger.info("[DRY RUN] Pomijam reaktywację: %s (id=%s)", email, subscriber_id)
        return "success"

    payload = json.dumps({"status": "active"})

    try:
        resp = _request_with_retry(
            "PUT",
            f"{BASE_URL}/subscribers/{subscriber_id}",
            data=payload,
        )

        if resp.status_code in (200, 201):
            logger.info("Reaktywowano: %s (id=%s)", email, subscriber_id)
            return "success"

        if resp.status_code in (422, 403):
            # MailerLite może blokować resubscribe ze względów compliance
            logger.warning(
                "Pominięto (status %d): %s — %s",
                resp.status_code, email, resp.text,
            )
            return "skipped"

        logger.error(
            "Błąd przy reaktywacji %s: %d %s",
            email, resp.status_code, resp.text,
        )
        return "error"

    except requests.exceptions.RequestException as exc:
        logger.error("Wyjątek przy reaktywacji %s: %s", email, exc)
        return "error"


# =============================================================================
# BLOK GŁÓWNY
# =============================================================================


if __name__ == "__main__":
    logger.info("=" * 60)
    logger.info("Start skryptu — DRY_RUN=%s", DRY_RUN)
    logger.info("Przedział dat: %s — %s", DATE_FROM, DATE_TO)
    logger.info("=" * 60)

    if DRY_RUN:
        logger.info("TRYB SUCHY — żadne zmiany NIE zostaną wprowadzone")

    # Krok 1: pobierz kontakty
    try:
        contacts = get_unsubscribed(DATE_FROM, DATE_TO)
    except Exception as exc:
        logger.critical("Nie udało się pobrać kontaktów: %s", exc)
        raise SystemExit(1)

    if not contacts:
        logger.info("Brak kontaktów do reaktywacji — kończę")
        raise SystemExit(0)

    # Krok 2: reaktywuj każdy kontakt
    stats = {"success": 0, "skipped": 0, "error": 0}

    for i, contact in enumerate(contacts, 1):
        logger.info(
            "Przetwarzam %d/%d: %s (wypisany: %s)",
            i, len(contacts), contact["email"], contact["unsubscribed_at"],
        )

        result = resubscribe_contact(contact["id"], contact["email"])
        stats[result] += 1

        # Opóźnienie między requestami (nie dotyczy dry run)
        if not DRY_RUN:
            time.sleep(REQUEST_DELAY)

    # Krok 3: podsumowanie
    logger.info("=" * 60)
    logger.info("PODSUMOWANIE%s:", " (DRY RUN)" if DRY_RUN else "")
    logger.info("  Reaktywowanych: %d", stats["success"])
    logger.info("  Pominiętych:    %d", stats["skipped"])
    logger.info("  Błędów:         %d", stats["error"])
    logger.info("  Łącznie:        %d", sum(stats.values()))
    logger.info("Log zapisany do: %s", LOG_FILENAME)
    logger.info("=" * 60)


# =============================================================================
# JAK URUCHOMIĆ
# =============================================================================
#
# 1. Wymagania:
#    pip install requests
#
# 2. Konfiguracja:
#    Ustaw zmienną środowiskową z kluczem API:
#      export MAILERLITE_API_KEY="twój_klucz_z_mailerlite"
#
#    Lub edytuj zmienną API_KEY na początku tego pliku.
#
# 3. Ustaw przedział dat:
#    Edytuj DATE_FROM i DATE_TO na początku pliku.
#
# 4. Tryb suchy (domyślnie włączony):
#    python3 mailerlite_resubscribe.py
#    → Skrypt pokaże co ZROBIŁBY, bez wprowadzania zmian.
#
# 5. Tryb produkcyjny:
#    Zmień DRY_RUN = False i uruchom ponownie:
#    python3 mailerlite_resubscribe.py
#
# 6. Jako cron job (np. codziennie o 3:00):
#    0 3 * * * cd /ścieżka/do/skryptu && python3 mailerlite_resubscribe.py
#
# 7. Logi:
#    Skrypt tworzy plik resubscribe_log_YYYY-MM-DD.txt w bieżącym katalogu.
# =============================================================================
