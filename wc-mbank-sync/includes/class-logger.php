<?php
/**
 * Logger — zapis logów synchronizacji do bazy danych i WP debug log.
 */

defined('ABSPATH') || exit;

class WCMBS_Logger {

    /**
     * Zapisuje wpis do logu synchronizacji (tabela wcmbs_sync_log)
     */
    public static function log_sync(
        int $fetched,
        int $matched,
        int $updated,
        int $errors,
        string $status = 'success',
        array $details = []
    ): void {
        global $wpdb;
        $table = $wpdb->prefix . 'wcmbs_sync_log';

        $wpdb->insert($table, [
            'sync_time'            => current_time('mysql', true),
            'transactions_fetched' => $fetched,
            'orders_matched'       => $matched,
            'orders_updated'       => $updated,
            'errors'               => $errors,
            'status'               => $status,
            'details'              => wp_json_encode($details, JSON_UNESCAPED_UNICODE),
        ]);

        // Czyszczenie starych logów — zachowaj ostatnie 500
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        if ($count > 500) {
            $keep_from = $wpdb->get_var(
                "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET 499"
            );
            if ($keep_from) {
                $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$table} WHERE id < %d",
                    (int) $keep_from
                ));
            }
        }
    }

    /**
     * Zapis do WP debug log (jeśli WP_DEBUG_LOG włączony)
     */
    public static function debug(string $message, string $level = 'INFO'): void {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log("[WC mBank Sync][{$level}] {$message}");
        }
    }

    /**
     * Pobranie ostatnich logów synchronizacji
     */
    public static function get_recent_logs(int $limit = 50): array {
        global $wpdb;
        $table = $wpdb->prefix . 'wcmbs_sync_log';

        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d",
            $limit
        ), ARRAY_A);

        return $results ?: [];
    }
}
