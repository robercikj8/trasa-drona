<?php
/**
 * Panel administracyjny wtyczki WC mBank Sync.
 *
 * Funkcje:
 * - Konfiguracja API mBank (Client-ID, TPP-ID, certyfikat, IBAN)
 * - Autoryzacja OAuth2 (consent + redirect)
 * - Przycisk "Synchronizuj teraz"
 * - Log ostatnich synchronizacji
 * - Status połączenia (zielony/czerwony)
 */

defined('ABSPATH') || exit;

class WCMBS_Admin_Page {

    public function __construct() {
        add_action('admin_menu', [$this, 'add_menu_page']);
        add_action('admin_init', [$this, 'handle_actions']);
        add_action('admin_init', [$this, 'handle_oauth_callback']);
        add_action('wp_ajax_wcmbs_manual_sync', [$this, 'ajax_manual_sync']);
        add_action('wp_ajax_wcmbs_test_connection', [$this, 'ajax_test_connection']);
    }

    /**
     * Rejestracja strony w menu WP Admin
     */
    public function add_menu_page(): void {
        add_submenu_page(
            'woocommerce',
            'mBank Sync',
            'mBank Sync',
            'manage_woocommerce',
            'wcmbs-settings',
            [$this, 'render_page']
        );
    }

    /**
     * Obsługa callback OAuth z mBank (po consent)
     */
    public function handle_oauth_callback(): void {
        if (!isset($_GET['page'], $_GET['wcmbs_callback'], $_GET['code'])) {
            return;
        }

        if ($_GET['page'] !== 'wcmbs-settings') {
            return;
        }

        // Weryfikacja nonce (state)
        if (!isset($_GET['state']) || !wp_verify_nonce(sanitize_text_field($_GET['state']), 'wcmbs_oauth')) {
            add_settings_error('wcmbs', 'oauth_error', 'Nieprawidłowy state — możliwy atak CSRF.', 'error');
            return;
        }

        $auth_code = sanitize_text_field($_GET['code']);
        $api = new WCMBS_MBank_API();
        $result = $api->exchange_auth_code($auth_code);

        if (!empty($result['access_token'])) {
            add_settings_error('wcmbs', 'oauth_success', 'Autoryzacja zakończona sukcesem! Token zapisany.', 'updated');
        } else {
            add_settings_error('wcmbs', 'oauth_error', 'Nie udało się wymienić kodu na token.', 'error');
        }
    }

    /**
     * Obsługa zapisywania ustawień i innych akcji
     */
    public function handle_actions(): void {
        if (!isset($_POST['wcmbs_action'])) {
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        check_admin_referer('wcmbs_settings_save');

        $action = sanitize_text_field($_POST['wcmbs_action']);

        if ($action === 'save_settings') {
            $this->save_settings();
        } elseif ($action === 'create_consent') {
            $this->create_consent();
        }
    }

    /**
     * Zapis ustawień
     */
    private function save_settings(): void {
        $settings = get_option('wcmbs_settings', []);

        $settings['client_id']    = sanitize_text_field($_POST['client_id'] ?? '');
        $settings['tpp_id']       = sanitize_text_field($_POST['tpp_id'] ?? '');
        $settings['api_base_url'] = esc_url_raw($_POST['api_base_url'] ?? 'https://sandbox.api.mbank.pl');
        $settings['account_id']   = sanitize_text_field($_POST['account_id'] ?? '');
        $settings['title_prefix'] = sanitize_text_field($_POST['title_prefix'] ?? '');
        $settings['sync_hour_1']  = sanitize_text_field($_POST['sync_hour_1'] ?? '08:00');
        $settings['sync_hour_2']  = sanitize_text_field($_POST['sync_hour_2'] ?? '16:00');

        // Certyfikat JWS — szyfrujemy przed zapisem
        if (!empty($_POST['jws_private_key'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $settings['jws_private_key'] = WCMBS_MBank_API::encrypt(wp_unslash($_POST['jws_private_key']));
        }
        if (!empty($_POST['jws_cert_url'])) {
            $settings['jws_cert_url'] = esc_url_raw($_POST['jws_cert_url']);
        }
        if (!empty($_POST['jws_cert_fingerprint'])) {
            $settings['jws_cert_fingerprint'] = sanitize_text_field($_POST['jws_cert_fingerprint']);
        }

        update_option('wcmbs_settings', $settings);

        // Przeplanuj cron z nowymi godzinami
        wp_clear_scheduled_hook('wcmbs_sync_transactions');
        wcmbs_schedule_cron();

        add_settings_error('wcmbs', 'saved', 'Ustawienia zapisane.', 'updated');
    }

    /**
     * Tworzenie consent w mBank
     */
    private function create_consent(): void {
        $api    = new WCMBS_MBank_API();
        $result = $api->create_consent();

        if (isset($result['auth_url'])) {
            // Redirect do mBank
            wp_redirect($result['auth_url']);
            exit;
        }

        add_settings_error('wcmbs', 'consent_error', 'Błąd consent: ' . ($result['error'] ?? 'Nieznany błąd'), 'error');
    }

    /**
     * AJAX: Ręczna synchronizacja
     */
    public function ajax_manual_sync(): void {
        check_ajax_referer('wcmbs_ajax', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error('Brak uprawnień');
        }

        $engine = new WCMBS_Sync_Engine();
        $result = $engine->run();

        wp_send_json_success($result);
    }

    /**
     * AJAX: Test połączenia
     */
    public function ajax_test_connection(): void {
        check_ajax_referer('wcmbs_ajax', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error('Brak uprawnień');
        }

        $api    = new WCMBS_MBank_API();
        $result = $api->test_connection();

        wp_send_json_success($result);
    }

    /**
     * Renderowanie strony ustawień
     */
    public function render_page(): void {
        $settings  = get_option('wcmbs_settings', []);
        $last_sync = get_option('wcmbs_last_sync', 'Nigdy');
        $next_cron = wp_next_scheduled('wcmbs_sync_transactions');
        $logs      = WCMBS_Logger::get_recent_logs(50);
        $nonce     = wp_create_nonce('wcmbs_ajax');

        settings_errors('wcmbs');
        ?>
        <div class="wrap">
            <h1>WooCommerce mBank Sync</h1>

            <!-- STATUS POŁĄCZENIA -->
            <div id="wcmbs-connection-status" style="margin:15px 0; padding:12px; border-left:4px solid #ccc; background:#f9f9f9;">
                <strong>Status połączenia:</strong>
                <span id="wcmbs-status-text">Sprawdzam...</span>
                <button type="button" class="button button-small" id="wcmbs-test-btn">Sprawdź połączenie</button>
            </div>

            <div style="margin:10px 0; padding:10px; background:#fff3cd; border-left:4px solid #ffc107;">
                <strong>Ostatnia synchronizacja:</strong> <?php echo esc_html($last_sync); ?><br>
                <strong>Następna (WP-Cron):</strong>
                <?php echo $next_cron ? esc_html(date('Y-m-d H:i:s', $next_cron)) . ' UTC' : 'Nie zaplanowana'; ?>
            </div>

            <!-- SYNCHRONIZUJ TERAZ -->
            <div style="margin:15px 0;">
                <button type="button" class="button button-primary button-hero" id="wcmbs-sync-btn">
                    Synchronizuj teraz
                </button>
                <span id="wcmbs-sync-result" style="margin-left:15px;"></span>
            </div>

            <hr>

            <!-- FORMULARZ USTAWIEŃ -->
            <form method="post">
                <?php wp_nonce_field('wcmbs_settings_save'); ?>
                <input type="hidden" name="wcmbs_action" value="save_settings">

                <h2>Konfiguracja mBank API</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="api_base_url">Base URL API</label></th>
                        <td>
                            <select name="api_base_url" id="api_base_url">
                                <option value="https://sandbox.api.mbank.pl" <?php selected($settings['api_base_url'] ?? '', 'https://sandbox.api.mbank.pl'); ?>>
                                    Sandbox (sandbox.api.mbank.pl)
                                </option>
                                <option value="https://api.mbank.pl" <?php selected($settings['api_base_url'] ?? '', 'https://api.mbank.pl'); ?>>
                                    Produkcja (api.mbank.pl)
                                </option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="client_id">Client-ID</label></th>
                        <td>
                            <input type="text" name="client_id" id="client_id" class="regular-text"
                                   value="<?php echo esc_attr($settings['client_id'] ?? ''); ?>">
                            <p class="description">Otrzymany po rejestracji w portalu developer.api.mbank.pl</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="tpp_id">TPP-ID</label></th>
                        <td>
                            <input type="text" name="tpp_id" id="tpp_id" class="regular-text"
                                   value="<?php echo esc_attr($settings['tpp_id'] ?? ''); ?>">
                        </td>
                    </tr>
                    <tr>
                        <th><label for="account_id">IBAN rachunku</label></th>
                        <td>
                            <input type="text" name="account_id" id="account_id" class="regular-text"
                                   value="<?php echo esc_attr($settings['account_id'] ?? ''); ?>"
                                   placeholder="PL12345678901234567890123456">
                        </td>
                    </tr>
                    <tr>
                        <th><label for="jws_private_key">Klucz prywatny JWS (QSEALC)</label></th>
                        <td>
                            <textarea name="jws_private_key" id="jws_private_key" rows="4" class="large-text code"
                                      placeholder="-----BEGIN PRIVATE KEY-----&#10;...&#10;-----END PRIVATE KEY-----"><?php
                                echo !empty($settings['jws_private_key']) ? '••• (zaszyfrowany, wklej nowy aby zmienić)' : '';
                            ?></textarea>
                            <p class="description">Klucz prywatny PEM. Szyfrowany AES-256 przed zapisem do bazy.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="jws_cert_url">URL certyfikatu JWS</label></th>
                        <td>
                            <input type="url" name="jws_cert_url" id="jws_cert_url" class="regular-text"
                                   value="<?php echo esc_attr($settings['jws_cert_url'] ?? ''); ?>">
                        </td>
                    </tr>
                    <tr>
                        <th><label for="jws_cert_fingerprint">Fingerprint SHA-256</label></th>
                        <td>
                            <input type="text" name="jws_cert_fingerprint" id="jws_cert_fingerprint" class="regular-text"
                                   value="<?php echo esc_attr($settings['jws_cert_fingerprint'] ?? ''); ?>">
                            <p class="description">Base64-encoded SHA-256 fingerprint certyfikatu (bez paddingu)</p>
                        </td>
                    </tr>
                </table>

                <h2>Matching zamówień</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="title_prefix">Prefix tytułu przelewu</label></th>
                        <td>
                            <input type="text" name="title_prefix" id="title_prefix" class="regular-text"
                                   value="<?php echo esc_attr($settings['title_prefix'] ?? ''); ?>"
                                   placeholder="np. ZAM/ lub FAK/">
                            <p class="description">Opcjonalny. Jeśli ustawiony, przetwarzane będą tylko przelewy z tym prefixem w tytule.</p>
                        </td>
                    </tr>
                </table>

                <h2>Harmonogram synchronizacji</h2>
                <table class="form-table">
                    <tr>
                        <th><label for="sync_hour_1">Godzina 1 (UTC)</label></th>
                        <td><input type="time" name="sync_hour_1" id="sync_hour_1"
                                   value="<?php echo esc_attr($settings['sync_hour_1'] ?? '08:00'); ?>"></td>
                    </tr>
                    <tr>
                        <th><label for="sync_hour_2">Godzina 2 (UTC)</label></th>
                        <td><input type="time" name="sync_hour_2" id="sync_hour_2"
                                   value="<?php echo esc_attr($settings['sync_hour_2'] ?? '16:00'); ?>"></td>
                    </tr>
                </table>

                <?php submit_button('Zapisz ustawienia'); ?>
            </form>

            <!-- AUTORYZACJA mBank -->
            <hr>
            <h2>Autoryzacja dostępu do konta mBank</h2>
            <p>Kliknij poniżej, aby utworzyć consent PSD2 i autoryzować dostęp do transakcji w bankowości mBank.</p>
            <form method="post">
                <?php wp_nonce_field('wcmbs_settings_save'); ?>
                <input type="hidden" name="wcmbs_action" value="create_consent">
                <button type="submit" class="button button-secondary">Autoryzuj dostęp do konta</button>
            </form>

            <!-- LOG SYNCHRONIZACJI -->
            <hr>
            <h2>Log synchronizacji (ostatnie 50)</h2>
            <?php if (empty($logs)) : ?>
                <p>Brak logów synchronizacji.</p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead>
                        <tr>
                            <th>Data</th>
                            <th>Status</th>
                            <th>Transakcji</th>
                            <th>Dopasowań</th>
                            <th>Zaktualizowano</th>
                            <th>Błędów</th>
                            <th>Szczegóły</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $log) : ?>
                            <tr>
                                <td><?php echo esc_html($log['sync_time']); ?></td>
                                <td>
                                    <?php if ($log['status'] === 'success') : ?>
                                        <span style="color:green;">&#9679; OK</span>
                                    <?php else : ?>
                                        <span style="color:red;">&#9679; Błąd</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo (int) $log['transactions_fetched']; ?></td>
                                <td><?php echo (int) $log['orders_matched']; ?></td>
                                <td><?php echo (int) $log['orders_updated']; ?></td>
                                <td><?php echo (int) $log['errors']; ?></td>
                                <td>
                                    <?php
                                    $details = json_decode($log['details'] ?? '[]', true);
                                    if ($details) {
                                        echo '<ul style="margin:0;">';
                                        foreach (array_slice($details, 0, 5) as $d) {
                                            echo '<li>' . esc_html($d) . '</li>';
                                        }
                                        if (count($details) > 5) {
                                            echo '<li>... i ' . (count($details) - 5) . ' więcej</li>';
                                        }
                                        echo '</ul>';
                                    } else {
                                        echo '—';
                                    }
                                    ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- JAVASCRIPT -->
        <script>
        (function() {
            var nonce = '<?php echo esc_js($nonce); ?>';

            // Test połączenia
            document.getElementById('wcmbs-test-btn').addEventListener('click', function() {
                var statusEl = document.getElementById('wcmbs-status-text');
                statusEl.textContent = 'Sprawdzam...';
                statusEl.style.color = '#666';

                fetch(ajaxurl + '?action=wcmbs_test_connection&nonce=' + nonce)
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        if (res.success && res.data.status === 'ok') {
                            statusEl.textContent = res.data.message;
                            statusEl.style.color = 'green';
                            statusEl.parentElement.style.borderLeftColor = 'green';
                        } else {
                            statusEl.textContent = (res.data && res.data.message) || 'Błąd połączenia';
                            statusEl.style.color = 'red';
                            statusEl.parentElement.style.borderLeftColor = 'red';
                        }
                    })
                    .catch(function() {
                        statusEl.textContent = 'Błąd sieci';
                        statusEl.style.color = 'red';
                    });
            });

            // Ręczna synchronizacja
            document.getElementById('wcmbs-sync-btn').addEventListener('click', function() {
                var btn = this;
                var resultEl = document.getElementById('wcmbs-sync-result');
                btn.disabled = true;
                btn.textContent = 'Synchronizuję...';
                resultEl.textContent = '';

                fetch(ajaxurl + '?action=wcmbs_manual_sync&nonce=' + nonce)
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        btn.disabled = false;
                        btn.textContent = 'Synchronizuj teraz';

                        if (res.success) {
                            var d = res.data;
                            resultEl.innerHTML =
                                '<span style="color:green;">Gotowe!</span> ' +
                                'Transakcji: ' + d.fetched +
                                ', Dopasowań: ' + d.matched +
                                ', Zaktualizowano: ' + d.updated +
                                ', Błędów: ' + d.errors;
                        } else {
                            resultEl.innerHTML = '<span style="color:red;">Błąd: ' + (res.data || 'Nieznany') + '</span>';
                        }

                        // Odśwież stronę po 3s aby pokazać nowe logi
                        setTimeout(function() { location.reload(); }, 3000);
                    })
                    .catch(function() {
                        btn.disabled = false;
                        btn.textContent = 'Synchronizuj teraz';
                        resultEl.innerHTML = '<span style="color:red;">Błąd sieci</span>';
                    });
            });

            // Auto-test połączenia przy załadowaniu
            document.getElementById('wcmbs-test-btn').click();
        })();
        </script>
        <?php
    }
}
