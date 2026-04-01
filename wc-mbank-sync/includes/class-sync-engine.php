<?php
/**
 * Silnik synchronizacji — orchestrator całego procesu:
 * 1. Pobierz transakcje z mBank API
 * 2. Deduplikuj (nie przetwarzaj ponownie)
 * 3. Dopasuj do zamówień WooCommerce
 * 4. Zaktualizuj statusy zamówień
 * 5. Zaloguj wynik
 * 6. Wyślij alert jeśli 3 kolejne błędy
 */

defined('ABSPATH') || exit;

class WCMBS_Sync_Engine {

    private WCMBS_MBank_API $api;
    private WCMBS_Order_Matcher $matcher;

    public function __construct() {
        $this->api     = new WCMBS_MBank_API();
        $this->matcher = new WCMBS_Order_Matcher();
    }

    /**
     * Uruchomienie pełnego cyklu synchronizacji.
     * Wywoływane przez WP-Cron lub ręcznie z panelu admina.
     *
     * @return array Podsumowanie: fetched, matched, updated, errors, details
     */
    public function run(): array {
        WCMBS_Logger::debug('=== START SYNCHRONIZACJI ===');

        $stats = [
            'fetched' => 0,
            'matched' => 0,
            'updated' => 0,
            'errors'  => 0,
            'details' => [],
        ];

        try {
            // Krok 1: Określ przedział dat
            $date_range = $this->get_date_range();
            WCMBS_Logger::debug("Przedział dat: {$date_range['from']} — {$date_range['to']}");

            // Krok 2: Pobierz transakcje z mBank
            $transactions = $this->api->get_transactions($date_range['from'], $date_range['to']);
            $stats['fetched'] = count($transactions);
            WCMBS_Logger::debug("Pobrano {$stats['fetched']} transakcji");

            if (empty($transactions)) {
                $this->record_success($stats);
                return $stats;
            }

            // Krok 3: Deduplikacja — odfiltruj już przetworzone
            $new_transactions = $this->filter_new_transactions($transactions);
            WCMBS_Logger::debug(sprintf(
                'Po deduplikacji: %d nowych z %d pobranych',
                count($new_transactions), count($transactions)
            ));

            if (empty($new_transactions)) {
                $this->record_success($stats);
                return $stats;
            }

            // Krok 4: Matching NIP → zamówienia
            $matches = $this->matcher->match($new_transactions);
            $stats['matched'] = count($matches);

            // Krok 5: Aktualizacja statusów zamówień
            foreach ($matches as $match) {
                $success = $this->update_order_status($match);
                if ($success) {
                    $stats['updated']++;
                    $stats['details'][] = sprintf(
                        'Zamówienie #%d ← transakcja %s (%.2f %s, NIP: %s)',
                        $match['order_id'],
                        $match['transaction']['transaction_id'],
                        $match['transaction']['amount'],
                        $match['transaction']['currency'],
                        $match['transaction']['sender_nip'] ?? 'n/a'
                    );
                } else {
                    $stats['errors']++;
                }
            }

            // Krok 6: Zapisz przetworzone transakcje (deduplikacja na przyszłość)
            $this->mark_transactions_processed($new_transactions, $matches);

            // Zapisz czas ostatniej synchronizacji
            update_option('wcmbs_last_sync', current_time('mysql', true));

            $this->record_success($stats);

        } catch (\Exception $e) {
            $stats['errors']++;
            $stats['details'][] = 'BŁĄD: ' . $e->getMessage();

            WCMBS_Logger::debug('Synchronizacja nie powiodła się: ' . $e->getMessage(), 'ERROR');
            WCMBS_Logger::log_sync(
                $stats['fetched'], $stats['matched'], $stats['updated'],
                $stats['errors'], 'error', $stats['details']
            );

            $this->handle_consecutive_failure();
        }

        WCMBS_Logger::debug('=== KONIEC SYNCHRONIZACJI ===');
        return $stats;
    }

    /**
     * Określa przedział dat do pobrania transakcji.
     * Strategia: od ostatniej synchronizacji (lub 24h wstecz) do teraz.
     */
    private function get_date_range(): array {
        $last_sync = get_option('wcmbs_last_sync', '');

        if (!empty($last_sync)) {
            // Od ostatniej synchronizacji (z marginesem 1h wstecz)
            $from = date('Y-m-d', strtotime($last_sync . ' -1 hour'));
        } else {
            // Pierwszy raz — ostatnie 7 dni
            $from = date('Y-m-d', strtotime('-7 days'));
        }

        return [
            'from' => $from,
            'to'   => date('Y-m-d'),
        ];
    }

    /**
     * Filtruje transakcje — zwraca tylko te, które jeszcze nie były przetworzone.
     */
    private function filter_new_transactions(array $transactions): array {
        global $wpdb;
        $table = $wpdb->prefix . 'wcmbs_processed_transactions';

        if (empty($transactions)) {
            return [];
        }

        $tx_ids = array_column($transactions, 'transaction_id');
        $placeholders = implode(',', array_fill(0, count($tx_ids), '%s'));

        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $existing = $wpdb->get_col($wpdb->prepare(
            "SELECT transaction_id FROM {$table} WHERE transaction_id IN ({$placeholders})",
            ...$tx_ids
        ));

        $existing_set = array_flip($existing);

        return array_filter($transactions, function ($tx) use ($existing_set) {
            return !isset($existing_set[$tx['transaction_id']]);
        });
    }

    /**
     * Zmienia status zamówienia WooCommerce na "processing".
     * Dodaje notatkę z informacjami o transakcji bankowej.
     * Wysyła email klientowi (standardowy WooCommerce trigger).
     */
    private function update_order_status(array $match): bool {
        $order = wc_get_order($match['order_id']);
        if (!$order) {
            WCMBS_Logger::debug("Zamówienie #{$match['order_id']} nie istnieje", 'ERROR');
            return false;
        }

        // Sprawdź czy status nadal wymaga aktualizacji
        if (!in_array($order->get_status(), ['pending', 'on-hold'], true)) {
            WCMBS_Logger::debug("Zamówienie #{$match['order_id']} ma status '{$order->get_status()}' — pomijam");
            return false;
        }

        $tx = $match['transaction'];

        // Notatka do zamówienia (widoczna dla admina i klienta)
        $note = sprintf(
            'Płatność potwierdzona automatycznie (mBank Sync).' . "\n" .
            'Transakcja: %s' . "\n" .
            'Data księgowania: %s' . "\n" .
            'Kwota: %.2f %s' . "\n" .
            'Nadawca: %s' . "\n" .
            'NIP: %s' . "\n" .
            'Tytuł: %s' . "\n" .
            'Dopasowanie: %s',
            $tx['transaction_id'],
            $tx['booking_date'],
            $tx['amount'],
            $tx['currency'],
            $tx['sender_name'],
            $tx['sender_nip'] ?? 'n/a',
            $tx['title'],
            $match['match_type']
        );

        $order->add_order_note($note, true); // true = widoczna dla klienta

        // Zmiana statusu → processing (WooCommerce automatycznie wyśle email)
        $order->set_status('processing', 'Status zmieniony automatycznie przez WC mBank Sync');
        $order->save();

        WCMBS_Logger::debug("Zamówienie #{$match['order_id']} → processing (transakcja {$tx['transaction_id']})");
        return true;
    }

    /**
     * Zapisuje przetworzone transakcje do bazy (deduplikacja).
     */
    private function mark_transactions_processed(array $transactions, array $matches): void {
        global $wpdb;
        $table = $wpdb->prefix . 'wcmbs_processed_transactions';

        // Indeks: transaction_id → order_id
        $match_index = [];
        foreach ($matches as $m) {
            $match_index[$m['transaction']['transaction_id']] = $m['order_id'];
        }

        foreach ($transactions as $tx) {
            $wpdb->insert($table, [
                'transaction_id' => $tx['transaction_id'],
                'order_id'       => $match_index[$tx['transaction_id']] ?? null,
                'amount'         => $tx['amount'],
                'sender_nip'     => $tx['sender_nip'],
                'sender_name'    => $tx['sender_name'],
                'booking_date'   => $tx['booking_date'],
            ]);
        }
    }

    /**
     * Rejestruje sukces i resetuje licznik kolejnych błędów.
     */
    private function record_success(array $stats): void {
        WCMBS_Logger::log_sync(
            $stats['fetched'], $stats['matched'], $stats['updated'],
            $stats['errors'], 'success', $stats['details']
        );

        // Reset licznika kolejnych błędów
        $settings = get_option('wcmbs_settings', []);
        if (($settings['consecutive_failures'] ?? 0) > 0) {
            $settings['consecutive_failures'] = 0;
            update_option('wcmbs_settings', $settings);
        }
    }

    /**
     * Obsługa kolejnych błędów — alert email po 3 failures z rzędu.
     */
    private function handle_consecutive_failure(): void {
        $settings = get_option('wcmbs_settings', []);
        $failures = ($settings['consecutive_failures'] ?? 0) + 1;
        $settings['consecutive_failures'] = $failures;
        update_option('wcmbs_settings', $settings);

        if ($failures >= 3) {
            $admin_email = get_option('admin_email');
            $site_name   = get_bloginfo('name');

            wp_mail(
                $admin_email,
                "[{$site_name}] WC mBank Sync — {$failures} kolejnych błędów synchronizacji",
                "Synchronizacja transakcji mBank nie powiodła się {$failures} razy z rzędu.\n\n" .
                "Sprawdź:\n" .
                "1. Czy token API mBank jest ważny (panel WP → WC mBank Sync)\n" .
                "2. Czy API mBank jest dostępne\n" .
                "3. Log synchronizacji w panelu wtyczki\n\n" .
                "Ostatnia próba: " . current_time('mysql') . "\n" .
                "Panel: " . admin_url('admin.php?page=wcmbs-settings'),
                ['Content-Type: text/plain; charset=UTF-8']
            );

            WCMBS_Logger::debug("Alert email wysłany do {$admin_email} ({$failures} failures)", 'WARN');
        }
    }
}
