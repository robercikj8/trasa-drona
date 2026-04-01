<?php
/**
 * Plugin Name: WooCommerce mBank Sync
 * Plugin URI:  https://github.com/robercikj8/trasa-drona
 * Description: Automatyczna synchronizacja transakcji mBank z zamówieniami WooCommerce.
 *              Identyfikacja płatności po NIP nadawcy, aktualizacja statusów 2x dziennie.
 * Version:     1.0.0
 * Author:      Pikip
 * Requires PHP: 8.0
 * Requires at least: 6.0
 * WC requires at least: 7.0
 *
 * UWAGA: Wtyczka wymaga:
 * - WooCommerce (aktywne)
 * - Dostęp do mBank PSD2 API (certyfikat QSEALC + Client-ID)
 * - Pole NIP w zamówieniach (meta: _billing_nip)
 */

defined('ABSPATH') || exit;

// Stałe wtyczki
define('WCMBS_VERSION', '1.0.0');
define('WCMBS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WCMBS_PLUGIN_URL', plugin_dir_url(__FILE__));
define('WCMBS_PLUGIN_BASENAME', plugin_basename(__FILE__));

/**
 * Sprawdzenie zależności — WooCommerce musi być aktywne
 */
function wcmbs_check_dependencies(): bool {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p>';
            echo '<strong>WooCommerce mBank Sync</strong> wymaga aktywnej wtyczki WooCommerce.';
            echo '</p></div>';
        });
        return false;
    }
    return true;
}

/**
 * Inicjalizacja wtyczki po załadowaniu WordPress
 */
function wcmbs_init(): void {
    if (!wcmbs_check_dependencies()) {
        return;
    }

    // Załaduj klasy
    require_once WCMBS_PLUGIN_DIR . 'includes/class-logger.php';
    require_once WCMBS_PLUGIN_DIR . 'includes/class-mbank-api.php';
    require_once WCMBS_PLUGIN_DIR . 'includes/class-order-matcher.php';
    require_once WCMBS_PLUGIN_DIR . 'includes/class-sync-engine.php';
    require_once WCMBS_PLUGIN_DIR . 'includes/class-admin-page.php';

    // Panel admina
    new WCMBS_Admin_Page();
}
add_action('plugins_loaded', 'wcmbs_init');

/**
 * Aktywacja wtyczki — rejestracja cron i tabeli logów
 */
function wcmbs_activate(): void {
    // Tabela logów
    global $wpdb;
    $table = $wpdb->prefix . 'wcmbs_sync_log';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE IF NOT EXISTS {$table} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        sync_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        transactions_fetched INT NOT NULL DEFAULT 0,
        orders_matched INT NOT NULL DEFAULT 0,
        orders_updated INT NOT NULL DEFAULT 0,
        errors INT NOT NULL DEFAULT 0,
        details LONGTEXT,
        status VARCHAR(20) NOT NULL DEFAULT 'success',
        PRIMARY KEY (id),
        KEY sync_time (sync_time)
    ) {$charset};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    // Tabela przetworzonych transakcji (deduplikacja)
    $table2 = $wpdb->prefix . 'wcmbs_processed_transactions';
    $sql2 = "CREATE TABLE IF NOT EXISTS {$table2} (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        transaction_id VARCHAR(255) NOT NULL,
        order_id BIGINT UNSIGNED DEFAULT NULL,
        amount DECIMAL(15,2) NOT NULL,
        sender_nip VARCHAR(20) DEFAULT NULL,
        sender_name VARCHAR(255) DEFAULT NULL,
        booking_date DATE NOT NULL,
        processed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY transaction_id (transaction_id),
        KEY sender_nip (sender_nip),
        KEY booking_date (booking_date)
    ) {$charset};";

    dbDelta($sql2);

    // Zaplanuj WP-Cron
    wcmbs_schedule_cron();

    // Domyślne ustawienia
    if (get_option('wcmbs_settings') === false) {
        update_option('wcmbs_settings', [
            'client_id'       => '',
            'tpp_id'          => '',
            'api_base_url'    => 'https://sandbox.api.mbank.pl',
            'account_id'      => '',
            'title_prefix'    => '',
            'sync_hour_1'     => '08:00',
            'sync_hour_2'     => '16:00',
            'consecutive_failures' => 0,
        ]);
    }
}
register_activation_hook(__FILE__, 'wcmbs_activate');

/**
 * Deaktywacja — usunięcie cron
 */
function wcmbs_deactivate(): void {
    wp_clear_scheduled_hook('wcmbs_sync_transactions');
}
register_deactivation_hook(__FILE__, 'wcmbs_deactivate');

/**
 * Rejestracja custom cron schedule (2x dziennie)
 */
function wcmbs_cron_schedules(array $schedules): array {
    $schedules['wcmbs_twice_daily'] = [
        'interval' => 12 * HOUR_IN_SECONDS,
        'display'  => 'Dwa razy dziennie (WC mBank Sync)',
    ];
    return $schedules;
}
add_filter('cron_schedules', 'wcmbs_cron_schedules');

/**
 * Planowanie crona z uwzględnieniem godzin z ustawień
 */
function wcmbs_schedule_cron(): void {
    if (!wp_next_scheduled('wcmbs_sync_transactions')) {
        $settings = get_option('wcmbs_settings', []);
        $hour = (int) ($settings['sync_hour_1'] ?? 8);

        // Następne uruchomienie — dziś lub jutro o zadanej godzinie (UTC)
        $next = strtotime("today {$hour}:00 UTC");
        if ($next < time()) {
            $next = strtotime("tomorrow {$hour}:00 UTC");
        }

        wp_schedule_event($next, 'wcmbs_twice_daily', 'wcmbs_sync_transactions');
    }
}

/**
 * Hook crona — uruchomienie synchronizacji
 */
function wcmbs_run_scheduled_sync(): void {
    if (!class_exists('WCMBS_Sync_Engine')) {
        require_once WCMBS_PLUGIN_DIR . 'includes/class-logger.php';
        require_once WCMBS_PLUGIN_DIR . 'includes/class-mbank-api.php';
        require_once WCMBS_PLUGIN_DIR . 'includes/class-order-matcher.php';
        require_once WCMBS_PLUGIN_DIR . 'includes/class-sync-engine.php';
    }

    $engine = new WCMBS_Sync_Engine();
    $engine->run();
}
add_action('wcmbs_sync_transactions', 'wcmbs_run_scheduled_sync');
