<?php
/**
 * Moduł dopasowania transakcji bankowych do zamówień WooCommerce.
 *
 * Logika matchingu:
 * 1. Pobierz zamówienia ze statusem "pending" lub "on-hold"
 * 2. Dla każdej transakcji → wyciągnij NIP nadawcy
 * 3. Porównaj NIP z polem _billing_nip zamówienia
 * 4. Opcjonalnie: weryfikuj kwotę i/lub prefix tytułu
 *
 * WAŻNE: Matching musi być DOKŁADNY (exact match na NIP).
 * Żadnych "prawdopodobnych" dopasowań — tylko 100% pewność.
 */

defined('ABSPATH') || exit;

class WCMBS_Order_Matcher {

    /**
     * Dopasowuje transakcje do zamówień WooCommerce.
     *
     * @param array $transactions Znormalizowane transakcje z WCMBS_MBank_API
     * @return array Lista dopasowań: [['transaction' => ..., 'order_id' => ..., 'match_type' => ...], ...]
     */
    public function match(array $transactions): array {
        $settings     = get_option('wcmbs_settings', []);
        $title_prefix = $settings['title_prefix'] ?? '';

        // Pobierz zamówienia oczekujące na płatność
        $pending_orders = $this->get_pending_orders();
        if (empty($pending_orders)) {
            WCMBS_Logger::debug('Brak zamówień oczekujących na płatność');
            return [];
        }

        // Zbuduj indeks NIP → [order_id, ...]
        $nip_index = $this->build_nip_index($pending_orders);
        WCMBS_Logger::debug(sprintf('Indeks NIP: %d unikalnych NIP-ów, %d zamówień', count($nip_index), count($pending_orders)));

        $matches = [];

        foreach ($transactions as $tx) {
            // Pomiń transakcje bez NIP
            if (empty($tx['sender_nip'])) {
                WCMBS_Logger::debug("Transakcja {$tx['transaction_id']} — brak NIP nadawcy, pomijam");
                continue;
            }

            // Pomiń ujemne kwoty (obciążenia, prowizje)
            if ($tx['amount'] <= 0) {
                continue;
            }

            // Sprawdź prefix tytułu (jeśli skonfigurowany)
            if (!empty($title_prefix) && stripos($tx['title'], $title_prefix) === false) {
                WCMBS_Logger::debug("Transakcja {$tx['transaction_id']} — tytuł nie zawiera prefixu '{$title_prefix}', pomijam");
                continue;
            }

            $nip = self::normalize_nip($tx['sender_nip']);

            if (!isset($nip_index[$nip])) {
                WCMBS_Logger::debug("Transakcja {$tx['transaction_id']} NIP {$nip} — brak pasującego zamówienia");
                continue;
            }

            // Znajdź najlepsze dopasowanie wśród zamówień z tym NIP
            $match = $this->find_best_match($tx, $nip_index[$nip]);

            if ($match !== null) {
                $matches[] = $match;

                // Usuń dopasowane zamówienie z indeksu (1 transakcja = 1 zamówienie)
                $nip_index[$nip] = array_filter(
                    $nip_index[$nip],
                    fn($o) => $o['order_id'] !== $match['order_id']
                );
                if (empty($nip_index[$nip])) {
                    unset($nip_index[$nip]);
                }
            }
        }

        WCMBS_Logger::debug(sprintf('Dopasowano %d transakcji do zamówień', count($matches)));
        return $matches;
    }

    /**
     * Pobiera zamówienia WooCommerce ze statusem "pending" lub "on-hold".
     * Zwraca tablicę z kluczami: order_id, nip, total, order_number
     */
    private function get_pending_orders(): array {
        $orders = wc_get_orders([
            'status' => ['pending', 'on-hold'],
            'limit'  => -1,
            'return' => 'ids',
        ]);

        $result = [];
        foreach ($orders as $order_id) {
            $order = wc_get_order($order_id);
            if (!$order) {
                continue;
            }

            // NIP z pola meta zamówienia
            $nip = $order->get_meta('_billing_nip', true);
            if (empty($nip)) {
                // Próba odczytu z alternatywnych nazw pól
                $nip = $order->get_meta('billing_nip', true)
                    ?: $order->get_meta('_nip', true)
                    ?: $order->get_meta('nip', true);
            }

            if (empty($nip)) {
                continue; // Zamówienie bez NIP — nie B2B, pomijamy
            }

            $result[] = [
                'order_id'     => $order->get_id(),
                'nip'          => self::normalize_nip($nip),
                'total'        => (float) $order->get_total(),
                'currency'     => $order->get_currency(),
                'order_number' => $order->get_order_number(),
            ];
        }

        return $result;
    }

    /**
     * Buduje indeks: NIP → [order_data, ...]
     */
    private function build_nip_index(array $orders): array {
        $index = [];
        foreach ($orders as $order) {
            $nip = $order['nip'];
            if (!empty($nip)) {
                $index[$nip][] = $order;
            }
        }
        return $index;
    }

    /**
     * Znajduje najlepsze dopasowanie transakcji do zamówienia.
     *
     * Strategia:
     * 1. NIP musi się zgadzać (warunek konieczny — już spełniony przez indeks)
     * 2. Preferuj zamówienie z pasującą kwotą
     * 3. Jeśli wiele zamówień z tym samym NIP i kwotą — weź najstarsze
     */
    private function find_best_match(array $tx, array $orders): ?array {
        // Szukaj exact match na kwotę
        $amount_matches = [];
        foreach ($orders as $order) {
            // Porównanie kwoty z tolerancją 0.01 (grosze)
            if (abs($order['total'] - $tx['amount']) < 0.01 && $order['currency'] === $tx['currency']) {
                $amount_matches[] = $order;
            }
        }

        if (!empty($amount_matches)) {
            // Wiele zamówień z tym samym NIP i kwotą — weź najstarsze (najniższy ID)
            usort($amount_matches, fn($a, $b) => $a['order_id'] <=> $b['order_id']);
            $matched_order = $amount_matches[0];

            return [
                'transaction' => $tx,
                'order_id'    => $matched_order['order_id'],
                'match_type'  => 'nip_and_amount',
            ];
        }

        // Jeśli jest JEDNO zamówienie z tym NIP (bez weryfikacji kwoty) — dopasuj
        // ALE tylko jeśli różnica kwoty < 5% (zabezpieczenie przed błędami)
        if (count($orders) === 1) {
            $order = $orders[0];
            $diff_pct = abs($order['total'] - $tx['amount']) / max($order['total'], 0.01) * 100;

            if ($diff_pct < 5 && $order['currency'] === $tx['currency']) {
                WCMBS_Logger::debug(sprintf(
                    'Dopasowanie NIP-only: zamówienie #%d (%.2f %s) ← transakcja %.2f %s (różnica %.1f%%)',
                    $order['order_id'], $order['total'], $order['currency'],
                    $tx['amount'], $tx['currency'], $diff_pct
                ));

                return [
                    'transaction' => $tx,
                    'order_id'    => $order['order_id'],
                    'match_type'  => 'nip_only_close_amount',
                ];
            }
        }

        WCMBS_Logger::debug(sprintf(
            'Transakcja %s — NIP pasuje, ale kwota %.2f nie pasuje do żadnego zamówienia',
            $tx['transaction_id'], $tx['amount']
        ));

        return null;
    }

    /**
     * Normalizacja NIP — usunięcie kresek, spacji, prefixu PL.
     * Wynik: 10 cyfr lub pusty string.
     */
    public static function normalize_nip(string $nip): string {
        // Usuń "PL", "NIP", spacje, kreski, kropki
        $nip = preg_replace('/^(PL|pl)\s*/', '', trim($nip));
        $nip = preg_replace('/[^0-9]/', '', $nip);

        return strlen($nip) === 10 ? $nip : '';
    }
}
