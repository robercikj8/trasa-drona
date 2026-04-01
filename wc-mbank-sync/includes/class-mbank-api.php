<?php
/**
 * Moduł komunikacji z mBank PSD2 API v2 (AIS — Account Information Service).
 *
 * Autentykacja: OAuth 2.0 z podpisem JWS (QSEALC).
 * Endpointy:
 *   - Consent: POST /psd2/v2/consents
 *   - Authorization: GET /psd2/v2/authorize
 *   - Token: POST /psd2/v2/token
 *   - Accounts: GET /psd2/v2/accounts
 *   - Transactions: GET /psd2/v2/accounts/{accountId}/transactions
 *
 * Dokumentacja: https://developer.api.mbank.pl/documentation/api-v2
 */

defined('ABSPATH') || exit;

class WCMBS_MBank_API {

    private string $base_url;
    private string $client_id;
    private string $tpp_id;
    private string $account_id;
    private string $jws_private_key;
    private string $jws_cert_url;
    private string $jws_cert_fingerprint;

    private const MAX_RETRIES = 3;
    private const BACKOFF_BASE = 2; // sekundy

    public function __construct() {
        $settings = get_option('wcmbs_settings', []);

        $this->base_url    = rtrim($settings['api_base_url'] ?? 'https://sandbox.api.mbank.pl', '/');
        $this->client_id   = $settings['client_id'] ?? '';
        $this->tpp_id      = $settings['tpp_id'] ?? '';
        $this->account_id  = $settings['account_id'] ?? '';

        // Credentials zaszyfrowane w bazie — deszyfrowanie
        $this->jws_private_key      = self::decrypt($settings['jws_private_key'] ?? '');
        $this->jws_cert_url         = $settings['jws_cert_url'] ?? '';
        $this->jws_cert_fingerprint = $settings['jws_cert_fingerprint'] ?? '';
    }

    // =========================================================================
    // SZYFROWANIE CREDENTIALS (AES-256-CBC z AUTH_KEY WordPressa)
    // =========================================================================

    /**
     * Szyfruje wartość przed zapisem do wp_options.
     * Używa AUTH_KEY z wp-config.php jako klucza — unikalny per instalacja.
     */
    public static function encrypt(string $plaintext): string {
        if (empty($plaintext)) {
            return '';
        }

        $key    = hash('sha256', AUTH_KEY, true);
        $iv     = random_bytes(16);
        $cipher = openssl_encrypt($plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

        if ($cipher === false) {
            return '';
        }

        // Format: base64(iv + ciphertext)
        return base64_encode($iv . $cipher);
    }

    /**
     * Deszyfruje wartość odczytaną z wp_options.
     */
    public static function decrypt(string $encrypted): string {
        if (empty($encrypted)) {
            return '';
        }

        $key  = hash('sha256', AUTH_KEY, true);
        $data = base64_decode($encrypted, true);

        if ($data === false || strlen($data) < 17) {
            return '';
        }

        $iv         = substr($data, 0, 16);
        $ciphertext = substr($data, 16);
        $plaintext  = openssl_decrypt($ciphertext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);

        return $plaintext !== false ? $plaintext : '';
    }

    // =========================================================================
    // TOKENY OAuth 2.0
    // =========================================================================

    /**
     * Pobiera aktualny access token (z cache lub odświeża)
     */
    public function get_access_token(): string {
        $token_data = get_transient('wcmbs_access_token');

        if (!empty($token_data['access_token'])) {
            return $token_data['access_token'];
        }

        // Spróbuj odświeżyć refresh tokenem
        $refresh_token = get_option('wcmbs_refresh_token', '');
        if (!empty($refresh_token)) {
            $decrypted_refresh = self::decrypt($refresh_token);
            if (!empty($decrypted_refresh)) {
                $new_token = $this->refresh_access_token($decrypted_refresh);
                if ($new_token) {
                    return $new_token;
                }
            }
        }

        WCMBS_Logger::debug('Brak ważnego tokenu — wymagana ponowna autoryzacja w panelu admina', 'WARN');
        return '';
    }

    /**
     * Wymiana authorization code na access token
     * Wywoływane po callback z mBank (redirect po consent)
     */
    public function exchange_auth_code(string $auth_code): array {
        $response = $this->api_request('POST', '/psd2/v2/token', [
            'grant_type' => 'authorization_code',
            'code'       => $auth_code,
            'client_id'  => $this->client_id,
        ], 'form');

        if (isset($response['error'])) {
            WCMBS_Logger::debug("Token exchange failed: " . ($response['error_description'] ?? $response['error']), 'ERROR');
            return [];
        }

        if (!empty($response['access_token'])) {
            $this->store_tokens($response);
        }

        return $response;
    }

    /**
     * Odświeżenie access tokenu
     */
    private function refresh_access_token(string $refresh_token): string {
        $response = $this->api_request('POST', '/psd2/v2/token', [
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refresh_token,
            'client_id'     => $this->client_id,
        ], 'form');

        if (!empty($response['access_token'])) {
            $this->store_tokens($response);
            return $response['access_token'];
        }

        WCMBS_Logger::debug('Nie udało się odświeżyć tokenu', 'ERROR');
        // Wyczyść stary refresh token
        delete_option('wcmbs_refresh_token');
        delete_transient('wcmbs_access_token');

        return '';
    }

    /**
     * Zapisuje tokeny — access w transient (TTL), refresh zaszyfrowany w options
     */
    private function store_tokens(array $token_response): void {
        $expires_in = (int) ($token_response['expires_in'] ?? 3600);

        // Access token — krótkotrwały, w transient z marginesem 60s
        set_transient('wcmbs_access_token', [
            'access_token' => $token_response['access_token'],
        ], max($expires_in - 60, 60));

        // Refresh token — długotrwały, zaszyfrowany w options
        if (!empty($token_response['refresh_token'])) {
            update_option('wcmbs_refresh_token', self::encrypt($token_response['refresh_token']));
        }

        WCMBS_Logger::debug('Tokeny zapisane, wygasa za ' . $expires_in . 's');
    }

    // =========================================================================
    // CONSENT (wymagany przez PSD2 przed dostępem do konta)
    // =========================================================================

    /**
     * Tworzy consent AIS i zwraca URL autoryzacyjny do przekierowania użytkownika
     */
    public function create_consent(): array {
        $consent_response = $this->api_request('POST', '/psd2/v2/consents', [
            'access' => [
                'accounts'    => [['iban' => $this->account_id]],
                'balances'    => [['iban' => $this->account_id]],
                'transactions'=> [['iban' => $this->account_id]],
            ],
            'recurringIndicator' => true,
            'validUntil'         => date('Y-m-d', strtotime('+90 days')),
            'frequencyPerDay'    => 4,
            'combinedServiceIndicator' => false,
        ]);

        if (empty($consent_response['consentId'])) {
            return ['error' => 'Nie udało się utworzyć consent: ' . wp_json_encode($consent_response)];
        }

        // Zapisz consent ID
        update_option('wcmbs_consent_id', $consent_response['consentId']);

        // Pobierz URL autoryzacyjny
        $auth_url = $this->get_authorization_url($consent_response['consentId']);

        return [
            'consent_id' => $consent_response['consentId'],
            'auth_url'   => $auth_url,
        ];
    }

    /**
     * Buduje URL autoryzacji — użytkownik musi otworzyć go w przeglądarce
     * i zatwierdzić dostęp w bankowości mBank
     */
    private function get_authorization_url(string $consent_id): string {
        $redirect_uri = admin_url('admin.php?page=wcmbs-settings&wcmbs_callback=1');

        return $this->base_url . '/psd2/v2/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id'     => $this->client_id,
            'redirect_uri'  => $redirect_uri,
            'scope'         => 'AIS:' . $consent_id,
            'state'         => wp_create_nonce('wcmbs_oauth'),
        ]);
    }

    // =========================================================================
    // POBIERANIE TRANSAKCJI
    // =========================================================================

    /**
     * Pobiera transakcje z konta za podany okres.
     *
     * mBank PSD2 AIS endpoint:
     *   GET /psd2/v2/accounts/{accountId}/transactions
     *   Params: dateFrom, dateTo, bookingStatus (booked|pending|both)
     *
     * Zwraca tablicę transakcji w formacie znormalizowanym:
     * [
     *   [
     *     'transaction_id' => string,
     *     'amount'         => float,
     *     'currency'       => string,
     *     'booking_date'   => string (Y-m-d),
     *     'sender_name'    => string,
     *     'sender_nip'     => string|null,
     *     'sender_iban'    => string,
     *     'title'          => string,
     *   ], ...
     * ]
     */
    public function get_transactions(string $date_from, string $date_to): array {
        $token = $this->get_access_token();
        if (empty($token)) {
            throw new \RuntimeException('Brak ważnego access tokenu — wymagana autoryzacja');
        }

        $consent_id = get_option('wcmbs_consent_id', '');
        if (empty($consent_id)) {
            throw new \RuntimeException('Brak consent ID — wymagane utworzenie consent');
        }

        $endpoint = sprintf('/psd2/v2/accounts/%s/transactions', urlencode($this->account_id));

        $response = $this->api_request('GET', $endpoint, [
            'dateFrom'      => $date_from,
            'dateTo'        => $date_to,
            'bookingStatus' => 'booked',
        ], 'query', [
            'Authorization' => 'Bearer ' . $token,
            'Consent-ID'    => $consent_id,
        ]);

        if (isset($response['error'])) {
            throw new \RuntimeException('Błąd API transakcji: ' . wp_json_encode($response));
        }

        return $this->parse_transactions($response);
    }

    /**
     * Parsuje odpowiedź API na znormalizowany format.
     *
     * mBank zwraca format NextGenPSD2 (Berlin Group):
     * {
     *   "transactions": {
     *     "booked": [
     *       {
     *         "transactionId": "...",
     *         "debtorName": "FIRMA XYZ SP. Z O.O.",
     *         "debtorAccount": {"iban": "PL..."},
     *         "transactionAmount": {"amount": "1500.00", "currency": "PLN"},
     *         "bookingDate": "2025-12-15",
     *         "remittanceInformationUnstructured": "Zamówienie 12345 NIP 1234567890"
     *       }
     *     ]
     *   }
     * }
     */
    private function parse_transactions(array $response): array {
        $booked = $response['transactions']['booked'] ?? [];
        $parsed = [];

        foreach ($booked as $tx) {
            $title       = $tx['remittanceInformationUnstructured'] ?? ($tx['remittanceInformationStructured'] ?? '');
            $sender_name = $tx['debtorName'] ?? '';

            // Próba wyciągnięcia NIP z nazwy nadawcy lub tytułu przelewu
            $sender_nip = self::extract_nip($sender_name . ' ' . $title);

            $parsed[] = [
                'transaction_id' => $tx['transactionId'] ?? uniqid('tx_'),
                'amount'         => (float) ($tx['transactionAmount']['amount'] ?? 0),
                'currency'       => $tx['transactionAmount']['currency'] ?? 'PLN',
                'booking_date'   => $tx['bookingDate'] ?? '',
                'sender_name'    => $sender_name,
                'sender_nip'     => $sender_nip,
                'sender_iban'    => $tx['debtorAccount']['iban'] ?? '',
                'title'          => $title,
            ];
        }

        WCMBS_Logger::debug(sprintf('Sparsowano %d transakcji', count($parsed)));
        return $parsed;
    }

    /**
     * Wyciąga NIP z tekstu (nazwa nadawcy / tytuł przelewu).
     *
     * Obsługiwane formaty:
     *   - 1234567890 (10 cyfr)
     *   - 123-456-78-90
     *   - 123 456 78 90
     *   - PL1234567890
     *   - NIP: 1234567890
     *   - NIP 1234567890
     *
     * Walidacja: algorytm wag NIP (2,3,4,5,6,7,2,3,4)
     */
    public static function extract_nip(string $text): ?string {
        // Szukaj wzorców NIP w tekście
        $patterns = [
            '/\bNIP[:\s]*(\d[\d\s\-]{8,12}\d)\b/i',     // "NIP: 123-456-78-90" lub "NIP 1234567890"
            '/\bPL\s*(\d[\d\s\-]{8,12}\d)\b/i',          // "PL1234567890"
            '/\b(\d{3}[\-\s]\d{3}[\-\s]\d{2}[\-\s]\d{2})\b/', // "123-456-78-90"
            '/\b(\d{10})\b/',                              // "1234567890" (exact 10 digits)
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $matches)) {
                $nip = preg_replace('/[^0-9]/', '', $matches[1]);
                if (strlen($nip) === 10 && self::validate_nip($nip)) {
                    return $nip;
                }
            }
        }

        return null;
    }

    /**
     * Walidacja NIP algorytmem wag
     */
    public static function validate_nip(string $nip): bool {
        if (strlen($nip) !== 10 || !ctype_digit($nip)) {
            return false;
        }

        $weights = [6, 5, 7, 2, 3, 4, 5, 6, 7];
        $sum     = 0;

        for ($i = 0; $i < 9; $i++) {
            $sum += (int) $nip[$i] * $weights[$i];
        }

        return ($sum % 11) === (int) $nip[9];
    }

    // =========================================================================
    // TEST POŁĄCZENIA
    // =========================================================================

    /**
     * Sprawdza czy API jest dostępne i token ważny
     */
    public function test_connection(): array {
        try {
            $token = $this->get_access_token();
            if (empty($token)) {
                return ['status' => 'error', 'message' => 'Brak ważnego tokenu — wymagana autoryzacja'];
            }

            $consent_id = get_option('wcmbs_consent_id', '');
            if (empty($consent_id)) {
                return ['status' => 'error', 'message' => 'Brak consent — kliknij "Autoryzuj dostęp do konta"'];
            }

            // Sprawdź listę kont
            $response = $this->api_request('GET', '/psd2/v2/accounts', [], 'query', [
                'Authorization' => 'Bearer ' . $token,
                'Consent-ID'    => $consent_id,
            ]);

            if (isset($response['accounts'])) {
                $count = count($response['accounts']);
                return ['status' => 'ok', 'message' => "Połączono. Dostępne konta: {$count}"];
            }

            return ['status' => 'error', 'message' => 'Nieoczekiwana odpowiedź: ' . wp_json_encode($response)];

        } catch (\Exception $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    // =========================================================================
    // TRANSPORT HTTP (z retry i exponential backoff)
    // =========================================================================

    /**
     * Wykonuje żądanie HTTP do mBank API z retry logic.
     *
     * @param string $method      HTTP method
     * @param string $endpoint    Ścieżka API (np. /psd2/v2/accounts)
     * @param array  $data        Dane (query params lub body)
     * @param string $data_type   'json' | 'form' | 'query'
     * @param array  $extra_headers Dodatkowe nagłówki
     */
    private function api_request(
        string $method,
        string $endpoint,
        array $data = [],
        string $data_type = 'json',
        array $extra_headers = []
    ): array {
        $url = $this->base_url . $endpoint;

        $headers = array_merge([
            'Accept'       => 'application/json',
            'Content-Type' => $data_type === 'form' ? 'application/x-www-form-urlencoded' : 'application/json',
            'X-Request-ID' => wp_generate_uuid4(),
            'TPP-ID'       => $this->tpp_id,
            'Client-ID'    => $this->client_id,
        ], $extra_headers);

        // Budowanie argumentów wp_remote_request
        $args = [
            'method'  => $method,
            'headers' => $headers,
            'timeout' => 30,
        ];

        if ($method === 'GET' && !empty($data)) {
            $url .= '?' . http_build_query($data);
        } elseif ($data_type === 'form') {
            $args['body'] = $data;
        } elseif ($data_type === 'json' && !empty($data)) {
            $args['body'] = wp_json_encode($data);
        }

        // Retry z exponential backoff
        $last_error = '';
        for ($attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++) {
            $response = wp_remote_request($url, $args);

            if (is_wp_error($response)) {
                $last_error = $response->get_error_message();
                WCMBS_Logger::debug(
                    "API request failed (attempt {$attempt}/" . self::MAX_RETRIES . "): {$last_error}",
                    'WARN'
                );

                if ($attempt < self::MAX_RETRIES) {
                    sleep(self::BACKOFF_BASE ** $attempt);
                }
                continue;
            }

            $code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);

            // Rate limiting (429)
            if ($code === 429) {
                $retry_after = (int) (wp_remote_retrieve_header($response, 'retry-after') ?: self::BACKOFF_BASE ** $attempt);
                WCMBS_Logger::debug("Rate limit 429 — czekam {$retry_after}s (attempt {$attempt})", 'WARN');

                if ($attempt < self::MAX_RETRIES) {
                    sleep($retry_after);
                }
                continue;
            }

            // Server error (5xx) — retry
            if ($code >= 500) {
                $last_error = "HTTP {$code}: {$body}";
                WCMBS_Logger::debug("Server error (attempt {$attempt}): {$last_error}", 'WARN');

                if ($attempt < self::MAX_RETRIES) {
                    sleep(self::BACKOFF_BASE ** $attempt);
                }
                continue;
            }

            // Client error (4xx) — nie retryuj (oprócz 429 wyżej)
            if ($code >= 400) {
                WCMBS_Logger::debug("Client error HTTP {$code}: {$body}", 'ERROR');
                return json_decode($body, true) ?: ['error' => "HTTP {$code}", 'body' => $body];
            }

            // Sukces (2xx)
            return json_decode($body, true) ?: [];
        }

        // Wszystkie próby wyczerpane
        WCMBS_Logger::debug("API request failed after " . self::MAX_RETRIES . " attempts: {$last_error}", 'ERROR');
        return ['error' => "Wyczerpano próby: {$last_error}"];
    }
}
