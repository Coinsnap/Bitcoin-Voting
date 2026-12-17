<?php
if (!defined('ABSPATH')){ exit; }

use CoinsnapCore\Rest\WebhookHelper;
use CoinsnapCore\Util\ProviderFactory;
use CoinsnapCore\Webhook\InvoiceCheck;

/**
 * The plugin's REST routes: start a vote, its payment status, the poll results, and the webhooks.
 *
 * Talking to Coinsnap and BTCPay Server, checking webhook signatures and deciding "paid" from the API and the
 * amount record come from coinsnap-core. The plugin keeps its own rules on top: only an invoice with a row in
 * the votes table {prefix}voting_payments counts (the server writes the row when it creates the invoice), the
 * invoice must belong to the row's poll (metadata.pollId) and pay exactly the sats the row asked for, and the
 * row moves from pending to completed once.
 */
class Coinsnap_Bitcoin_Voting_Webhooks {

    public function __construct(){
        add_action('rest_api_init', [$this, 'register_webhook_endpoint']);
        add_action('rest_api_init', [$this, 'register_invoice_endpoint']);
        add_action('rest_api_init', [$this, 'register_poll_results_endpoint']);
        add_action('rest_api_init', [$this, 'register_check_payment_endpoint']);
    }

    /** The one instance; its constructor registers the routes. */
    private static $instance = null;

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * For the confirmation page: the stored record of the invoice that was created with this random
     * reference, or null. Only what the page shows; never the voter's details.
     */
    public static function row_by_reference(string $reference): ?array
    {
        global $wpdb;
        if ($reference === '') {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT payment_id, poll_id, option_id, option_title, amount, currency, status FROM %i WHERE return_token = %s",
            $wpdb->prefix . 'voting_payments', $reference
        ), ARRAY_A);
        return $row ?: null;
    }

    /**
     * For the confirmation page: whether the vote of this invoice is counted. If no webhook has
     * arrived, the payment provider is asked, with the same checks and the same throttle as the status route.
     */
    public static function confirm_invoice(string $invoiceId): bool
    {
        return self::instance()->confirm_from_api($invoiceId);
    }

    private function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'voting_payments';
    }

    /** The options of a poll, keyed 1..4, from the poll's own settings. */
    private function poll_options(int $poll_id): array
    {
        $options = [];
        for ($i = 1; $i <= 4; $i++) {
            $option = (string) get_post_meta($poll_id, "_coinsnap_bitcoin_voting_polls_option_{$i}", true);
            if ($option !== '') {
                $options[$i] = $option;
            }
        }
        return $options;
    }

    /* ---------------------------------------------------------------------
     * Public: poll results. Open on purpose, returns vote counts only.
     * ------------------------------------------------------------------- */

    public function register_poll_results_endpoint(){
        register_rest_route('voting/v1', '/voting_results/(?P<poll_id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_results'],
            'permission_callback' => '__return_true', // public: returns only the number of votes per option
            'args' => [
                'poll_id' => [
                    'required' => true,
                    'validate_callback' => function ($param) {
                        return is_numeric($param) && $param > 0;
                    }
                ]
            ]
        ]);
    }

    function get_results($request){
        $poll_id = (int) $request['poll_id'];
        if (get_post_type($poll_id) !== 'coinsnap-polls') {
            return new WP_Error('not_found', 'Not found', ['status' => 404]);
        }
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_id, COUNT(*) AS votes FROM %i WHERE status = 'completed' AND poll_id = %s GROUP BY option_id",
            $this->table(), (string) $poll_id
        ), ARRAY_A);

        $results = [];
        $total = 0;
        foreach ((array) $rows as $row) {
            $votes = (int) $row['votes'];
            $results[] = ['option_id' => (int) $row['option_id'], 'votes' => $votes];
            $total += $votes;
        }
        return ['results' => $results, 'total' => $total];
    }

    /* ---------------------------------------------------------------------
     * Public: payment status. Open on purpose, returns paid yes/no only.
     * ------------------------------------------------------------------- */

    public function register_check_payment_endpoint()
    {
        register_rest_route('voting/v1', '/check-payment-status/(?P<payment_id>[A-Za-z0-9_-]{1,64})', [
            'methods' => 'GET',
            'callback' => [$this, 'get_check_payment_status'],
            'permission_callback' => '__return_true', // public: returns only the status of one invoice
        ]);
    }

    function get_check_payment_status($request)
    {
        global $wpdb;
        $payment_id = (string) $request['payment_id'];
        if ($this->confirm_from_api($payment_id)) {
            return ['status' => 'completed'];
        }
        $start_time = time();
        $timeout = 5;

        while (time() - $start_time < $timeout) {
            $status = $wpdb->get_var($wpdb->prepare(
                "SELECT status FROM %i WHERE payment_id = %s",
                $this->table(), $payment_id
            ));
            if ($status === 'completed') {
                return ['status' => 'completed'];
            }
            sleep(1);
        }
        return ['status' => 'pending'];
    }

    /**
     * Fallback for when no webhook arrives (e.g. it could not be registered): ask the
     * API about an invoice this plugin created and count the vote with the same checks
     * as the webhook. Only for pending rows in our table, at most every few seconds per
     * invoice, so the public route can't be used to hammer the API.
     */
    private function confirm_from_api(string $invoiceId): bool
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE payment_id = %s", $this->table(), $invoiceId), ARRAY_A);
        if (!$row) {
            return false;
        }
        if ($row['status'] === 'completed') {
            return true;
        }
        if ($row['status'] !== 'pending') {
            return false;
        }
        $throttle = 'coinsnap_bitcoin_voting_chk_' . md5($invoiceId);
        if (get_transient($throttle)) {
            return false;
        }
        set_transient($throttle, 1, 10);

        $cfg = Coinsnap_Bitcoin_Voting_Security::config();
        if (!Coinsnap_Bitcoin_Voting_Security::is_configured($cfg)) {
            return false;
        }
        return $this->apply_invoice($invoiceId, false, false, $cfg['provider']) === 'paid';
    }

    /** Whether the settings have address, store and key for this provider. */
    private static function configured(string $provider): bool
    {
        $o = (array) get_option(Coinsnap_Bitcoin_Voting_Security::OPTIONS, []);
        if ($provider === 'btcpay') {
            return (string) ($o['btcpay_host'] ?? '') !== '' && (string) ($o['btcpay_store_id'] ?? '') !== '' && (string) ($o['btcpay_api_key'] ?? '') !== '';
        }
        return (string) ($o['coinsnap_store_id'] ?? '') !== '' && (string) ($o['coinsnap_api_key'] ?? '') !== '';
    }

    /**
     * The core's amount record for a vote that is still unpaid, from its row (the sats the server asked for when
     * it created the invoice), unless there is one. The core writes the record itself when it creates an invoice;
     * this is for votes started by version 1.3.1, whose rows have none, and for a record the core's clean-up removed.
     */
    private static function ensure_amount_record(array $row): void
    {
        $core = coinsnap_bitcoin_voting_plugin_instance();
        $invoiceId = (string) ($row['payment_id'] ?? '');
        if ($invoiceId === '' || (string) ($row['status'] ?? '') !== 'pending' || (int) ($row['amount'] ?? 0) <= 0) {
            return;
        }
        if (false === get_option('coinsnap_core_inv_' . md5($core->option_key() . '|' . $invoiceId))) {
            InvoiceCheck::record($core, $invoiceId, number_format((float) $row['amount'], 8, '.', ''), (string) ($row['currency'] ?? 'SATS'));
        }
    }

    /**
     * Ask the core about the invoice and, if it pays the stored vote, count the vote once and list the voter.
     * Used by the webhook and by the status check, with the same rules.
     *
     * Counted = the votes table has a pending row for the invoice (so this site created it) AND the core says
     * paid (the provider's API reports it Settled, not marked by hand on BTCPay, with the amount and currency of
     * the core's amount record) AND the invoice's metadata.pollId is the row's poll AND the invoice pays exactly
     * the row's sats (the check of 1.3.1, kept) AND the row moves from pending to completed in this call.
     *
     * @param bool   $claimsPaid  The webhook said Settled (only for the forged-status log).
     * @param bool   $fromWebhook Webhook call: also accepts invoices from before version 1.3.1 that have no row
     *                            (one day after the update), and logs. The status check only acts on existing rows, quietly.
     * @param string $provider    'coinsnap' or 'btcpay': whose API is asked.
     * @return string 'paid', 'retry' (API unavailable) or 'ignored'
     */
    private function apply_invoice(string $invoiceId, bool $claimsPaid, bool $fromWebhook, string $provider): string
    {
        $log = static function (string $level, string $reason) use ($fromWebhook, $invoiceId): void {
            if ($fromWebhook) {
                Coinsnap_Bitcoin_Voting_Security::log($level, $reason, $invoiceId);
            }
        };
        if (!coinsnap_bitcoin_voting_core_ok() || !self::configured($provider)) {
            return 'retry';
        }
        global $wpdb;
        $core = coinsnap_bitcoin_voting_plugin_instance();

        // The poll and option come from the row the server stored when it
        // created the invoice, never from the webhook body.
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE payment_id = %s", $this->table(), $invoiceId), ARRAY_A);
        if ($row) {
            self::ensure_amount_record($row);
        }

        $client = ProviderFactory::create($core, $provider);
        $status = $client->check_invoice_status($invoiceId);
        if (!empty($status['retry'])) {
            $log('info', 'retry: API unavailable');
            return 'retry';
        }
        $invoice = is_array($status['metadata'] ?? null) ? $status['metadata'] : [];
        if (($status['status'] ?? '') === 'error' || ($invoice['id'] ?? '') !== $invoiceId) {
            $log('info', 'unknown invoice');
            return 'ignored';
        }

        if (!$row && $fromWebhook) {
            $row = $this->legacy_row($invoice);
            if ($row) {
                self::ensure_amount_record($row);
                $status = $client->check_invoice_status($invoiceId); // now with this vote's amount record
                if (!empty($status['retry'])) {
                    $log('info', 'retry: API unavailable');
                    return 'retry';
                }
                $invoice = is_array($status['metadata'] ?? null) ? $status['metadata'] : [];
                if (($invoice['id'] ?? '') !== $invoiceId) {
                    $log('info', 'unknown invoice');
                    return 'ignored';
                }
            }
        }
        $metaPoll = (string) ($invoice['metadata']['pollId'] ?? '');
        if (!$row || $metaPoll !== (string) $row['poll_id']) {
            $log('info', 'not ours');
            return 'ignored';
        }

        // Already counted (a replay or a retry): nothing to do, and not a forged status.
        if ((string) $row['status'] === 'completed') {
            $log('info', 'already processed');
            return 'paid';
        }

        if (empty($status['paid']) || !Coinsnap_Bitcoin_Voting_Security::invoice_pays($invoice, (int) $row['amount'], (string) $row['currency'], $provider === 'btcpay')) {
            $forged = $claimsPaid && ($invoice['additionalStatus'] ?? '') !== 'Marked';
            $log($forged ? 'security' : 'info',
                $forged ? 'forged status' : 'status ' . preg_replace('/[^A-Za-z]/', '', (string) ($invoice['status'] ?? '?')));
            return 'ignored';
        }

        // Act once, and only move pending -> completed: the vote counts once. One statement, so a webhook and
        // a status check racing on the same invoice can't both get through.
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status = 'completed' WHERE payment_id = %s AND status = 'pending'",
            $this->table(), $invoiceId
        ));
        if ($updated !== 1) {
            $log('info', 'already processed');
            return 'paid';
        }

        // The poll's edit screen caches its vote counts for a few minutes.
        wp_cache_delete('cbv_poll_votes_' . (int) $row['poll_id'], 'coinsnap_bitcoin_voting');

        $this->create_donor_post($row, $invoiceId);
        return 'paid';
    }

    /* ---------------------------------------------------------------------
     * Public: start a vote. The browser sends the poll ID, the option and the
     * donor's form fields; the server sets the price and creates the invoice.
     * ------------------------------------------------------------------- */

    public function register_invoice_endpoint()
    {
        register_rest_route('coinsnap-bitcoin-voting/v1', '/invoice', [
            'methods' => 'POST',
            'callback' => [$this, 'create_invoice'],
            'permission_callback' => '__return_true', // public: visitors vote without an account
        ]);
    }

    private function field(array $data, string $key, int $max = 255): string
    {
        $value = $data[$key] ?? '';
        if (!is_scalar($value)) {
            return '';
        }
        return mb_substr(sanitize_text_field((string) $value), 0, $max);
    }

    public function create_invoice(WP_REST_Request $request)
    {
        $data = $request->get_json_params();
        if (!is_array($data)) {
            return new WP_Error('bad_request', 'Bad request', ['status' => 400]);
        }

        $poll_id = (int) ($data['poll_id'] ?? 0);
        if ($poll_id <= 0 || get_post_type($poll_id) !== 'coinsnap-polls' || get_post_status($poll_id) !== 'publish'
            || !get_post_meta($poll_id, '_coinsnap_bitcoin_voting_polls_active', true)) {
            return new WP_Error('not_found', 'Not found', ['status' => 404]);
        }

        // Same open/closed rule as the shortcode.
        $now = current_time('timestamp');
        $start = strtotime((string) get_post_meta($poll_id, '_coinsnap_bitcoin_voting_polls_starting_date', true));
        $end = strtotime((string) get_post_meta($poll_id, '_coinsnap_bitcoin_voting_polls_ending_date', true));
        if (($start !== false && $now < $start) || ($end !== false && $now > $end)) {
            return new WP_Error('poll_closed', __('This poll is not open for voting', 'coinsnap-bitcoin-voting'), ['status' => 400]);
        }

        $options = $this->poll_options($poll_id);
        $option_id = (int) ($data['option_id'] ?? 0);
        if (!isset($options[$option_id])) {
            return new WP_Error('invalid_option', __('Invalid option', 'coinsnap-bitcoin-voting'), ['status' => 400]);
        }

        // No payment with a core copy that is too old, or without credentials: nothing is sent anywhere.
        $cfg = Coinsnap_Bitcoin_Voting_Security::config();
        if (!coinsnap_bitcoin_voting_core_ok() || !Coinsnap_Bitcoin_Voting_Security::is_configured($cfg)) {
            return new WP_Error('unavailable', __('Voting is temporarily unavailable. Please try again later.', 'coinsnap-bitcoin-voting'), ['status' => 503]);
        }

        $price = Coinsnap_Bitcoin_Voting_Security::poll_price($poll_id, $cfg);
        if (empty($price['result'])) {
            $currency = (string) get_post_meta($poll_id, '_coinsnap_bitcoin_voting_polls_currency', true);
            return new WP_Error('unavailable', Coinsnap_Bitcoin_Voting_Security::price_error_message($price, $currency), ['status' => 503]);
        }
        $sats = (int) $price['sats'];

        // Donor fields are accepted only when this poll collects them.
        $collect = (bool) get_post_meta($poll_id, '_coinsnap_bitcoin_voting_polls_collect_donor_info', true);
        $donor = [];
        if ($collect) {
            $visibility = [
                'first_name' => 'first_name', 'last_name' => 'last_name', 'email' => 'email',
                'street' => 'address', 'house_number' => 'address', 'postal' => 'address', 'town' => 'address', 'country' => 'address',
                'custom' => 'custom_field',
            ];
            foreach ($visibility as $key => $metaKey) {
                $mode = (string) get_post_meta($poll_id, '_coinsnap_bitcoin_voting_polls_' . $metaKey . '_visibility', true);
                if ($mode === '' || $mode === 'hidden') {
                    continue;
                }
                $value = $key === 'email' ? sanitize_email((string) ($data['email'] ?? '')) : $this->field($data, $key);
                if ($mode === 'mandatory' && $value === '') {
                    return new WP_Error('missing_field', __('Please fill in the required fields', 'coinsnap-bitcoin-voting'), ['status' => 400]);
                }
                $donor[$key] = $value;
            }
        }

        // The return address may only point back to this site.
        $pageUrl = is_string($data['page_url'] ?? null) ? esc_url_raw($data['page_url']) : '';
        $redirectUrl = $pageUrl !== '' ? wp_validate_redirect($pageUrl, home_url('/')) : home_url('/');

        // With a Payment Confirmation page, the voter returns there after paying, with a random
        // reference only this invoice has. The page shows the server's record; it decides nothing.
        $reference = Coinsnap_Bitcoin_Voting_Confirmation::new_reference();
        $confirmationUrl = Coinsnap_Bitcoin_Voting_Confirmation::url_for($reference);
        if ($confirmationUrl !== '') {
            $redirectUrl = $confirmationUrl;
        }

        $metadata = [
            'type'         => Coinsnap_Bitcoin_Voting_Security::INVOICE_TYPE,
            'referralCode' => Coinsnap_Bitcoin_Voting_Security::REFERRAL_CODE,
            'orderNumber'  => 'Voted for ' . $options[$option_id],
            'pollId'       => (string) $poll_id,
            'optionId'     => (string) $option_id,
            'option'       => $options[$option_id],
            'amountFiat'   => $price['amount'] . ' ' . $price['currency'],
        ];
        // Standard invoice fields (BTCPay/Coinsnap names) next to the keys above, which stay as they are.
        $metadata += $this->standard_metadata($poll_id, $option_id, $options[$option_id], $sats, $price, $donor, $pageUrl);

        // The core adds metadata.form_id (the poll ID again, as a number); 1.3.1 never sent it. An empty value is
        // dropped by the core, so the metadata stays what 1.3.1 sent (pollId carries the poll).
        $metadata['form_id'] = null;

        // The core sends orderId (Coinsnap: top level and metadata.orderId; BTCPay: metadata.orderId), the voter's
        // email as top-level buyerEmail on Coinsnap when there is one, the return address (only one on this site),
        // drops empty metadata values, records the amount for the payment check, and returns the payment details
        // (BTCPay: one more request for them).
        $orderId = 'VTNG_' . bin2hex(random_bytes(8));
        $invoice = ProviderFactory::create(coinsnap_bitcoin_voting_plugin_instance(), $cfg['provider'])->create_invoice($poll_id, $sats, 'SATS', [
            'order_id'               => $orderId,
            'redirect_url'           => (string) $redirectUrl,
            'redirect_automatically' => true,
            'with_details'           => true,
            'metadata'               => $metadata,
        ]);

        $failed = new WP_Error('unavailable', __('The payment could not be created. Please try again later.', 'coinsnap-bitcoin-voting'), ['status' => 503]);
        $invoiceId = is_string($invoice['invoice_id'] ?? null) ? $invoice['invoice_id'] : '';
        if ($invoiceId === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $invoiceId)) {
            // The voter gets a general text; the provider's own reason (if it gave one) goes to the log, without the key.
            $reason = ($invoice['error'] ?? '') === 'invoice_refused' ? (string) ($invoice['message'] ?? '') : '';
            if ($cfg['api_key'] !== '') {
                $reason = str_replace($cfg['api_key'], '***', $reason);
            }
            Coinsnap_Bitcoin_Voting_Security::log('error', 'invoice create failed', '', sprintf('status=%d message=%s', (int) ($invoice['status'] ?? 0), $reason !== '' ? $reason : '-'));
            return $failed;
        }

        global $wpdb;
        $stored = $wpdb->insert($this->table(), [
            'payment_id'   => $invoiceId,
            'poll_id'      => (string) $poll_id,
            'option_id'    => $option_id,
            'option_title' => $options[$option_id],
            'amount'       => $sats,
            'currency'     => 'SATS',
            'donor_data'   => wp_json_encode(['public_donor' => $collect ? 1 : 0, 'donor' => $donor]),
            'return_token' => $reference,
            'status'       => 'pending',
        ], ['%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s']);
        if ($stored === false) {
            // Without the row the payment could never be counted: tell the voter now, not after paying.
            Coinsnap_Bitcoin_Voting_Security::log('error', 'vote not stored', $invoiceId);
            return $failed;
        }

        $answer = $this->browser_answer($invoiceId, $sats, $cfg['provider'], is_array($invoice['details'] ?? null) ? $invoice['details'] : []);
        // Where the browser goes once the payment is confirmed ('' without a confirmation page).
        $answer['confirmationUrl'] = $confirmationUrl;
        return $answer;
    }

    /**
     * What the popup gets: the keys version 1.3.1 returned, each a string ('' when the provider sent nothing
     * usable). The values come from the core, which keeps only those of the expected form (no quotes, spaces or
     * angle brackets; links only http(s), lightning: or bitcoin:). They go to the browser as JSON.
     */
    private function browser_answer(string $invoiceId, int $sats, string $provider, array $details): array
    {
        $qr = is_array($details['qrCodes'] ?? null) ? $details['qrCodes'] : [];
        $onchain = (string) ($details['onchainAddress'] ?? '');
        // As in 1.3.1, the on-chain QR code is passed on only as an image the provider sent inline.
        $bip21QR = '';
        foreach (['bip21QR', 'bitcoinQR'] as $qrKey) {
            if (strpos((string) ($qr[$qrKey] ?? ''), 'data:image/') === 0) {
                $bip21QR = (string) $qr[$qrKey];
                break;
            }
        }
        return [
            'id'               => $invoiceId,
            'amount'           => $sats,
            'checkoutLink'     => (string) ($details['checkoutLink'] ?? ''),
            'lightningInvoice' => (string) ($details['lightningInvoice'] ?? ''),
            'onchainAddress'   => $onchain,
            // BIP21 link with the amount, for stores without Lightning (a bare address has no amount).
            'bip21'            => Coinsnap_Bitcoin_Voting_Security::bip21((string) ($details['bip21'] ?? ''), $onchain, $sats),
            'qrCodes'          => [
                'lightningQR' => (string) ($qr['lightningQR'] ?? ''),
                'bip21QR'     => $bip21QR,
            ],
            // A wallet link only from BTCPay's payment methods, as in 1.3.1.
            'paymentLink'      => $provider === 'btcpay' ? (string) ($details['paymentLink'] ?? '') : '',
        ];
    }

    /**
     * What the vote is for and the voter's fields, under the BTCPay/Coinsnap names. Plain values;
     * empty ones are left out when the invoice is created.
     */
    private function standard_metadata(int $poll_id, int $option_id, string $option, int $sats, array $price, array $donor, string $pageUrl): array
    {
        $pollTitle = trim((string) get_post_field('post_title', $poll_id, 'raw'));
        $itemDesc = $pollTitle !== '' ? sprintf('Vote for %s (%s)', $option, $pollTitle) : sprintf('Vote for %s', $option);
        $itemCode = 'poll-' . $poll_id . '-option-' . $option_id;
        $name = trim(($donor['first_name'] ?? '') . ' ' . ($donor['last_name'] ?? ''));
        $formFields = [];
        if (($donor['custom'] ?? '') !== '') {
            $label = (string) get_post_meta($poll_id, '_coinsnap_bitcoin_voting_polls_custom_field_name', true);
            $formFields[$label !== '' ? $label : 'custom'] = $donor['custom'];
        }
        $page = $pageUrl !== '' ? wp_validate_redirect($pageUrl, '') : '';

        return [
            'itemDesc'      => $itemDesc,
            'itemCode'      => $itemCode,
            'lineItems'     => [[
                'name'     => $itemDesc,
                'sku'      => $itemCode,
                'quantity' => 1,
                'price'    => $sats,
                'total'    => $sats,
                'currency' => 'SATS',
            ]],
            'pollTitle'     => $pollTitle,
            'voteOption'    => $option,
            'pageUrl'       => is_string($page) ? $page : '',
            'customerName'  => $name,
            'buyerName'     => $name,
            'buyerEmail'    => (string) ($donor['email'] ?? ''),
            'buyerAddress1' => trim(($donor['street'] ?? '') . ' ' . ($donor['house_number'] ?? '')),
            'buyerZip'      => (string) ($donor['postal'] ?? ''),
            'buyerCity'     => (string) ($donor['town'] ?? ''),
            'buyerCountry'  => (string) ($donor['country'] ?? ''),
            'formFields'    => $formFields,
            'platform'      => 'wordpress',
            'plugin'        => 'coinsnap-bitcoin-voting',
            'pluginVersion' => COINSNAP_BITCOIN_VOTING_VERSION,
            'language'      => (string) get_locale(),
        ];
    }

    /* ---------------------------------------------------------------------
     * Webhook
     * ------------------------------------------------------------------- */

    /**
     * POST coinsnap-bitcoin-voting/v1/webhook/coinsnap and /webhook/btcpay (where the core's Registrar points the
     * webhook), and the address of version 1.3.1, /webhook, for webhooks already on their way and until the old
     * webhook is moved (its provider is the one whose signature header the request carries). Each route checks the
     * signature with the core before anything runs; with a core copy that is too old every webhook gets 503, so
     * the provider sends it again later.
     */
    public function register_webhook_endpoint()
    {
        foreach (['/webhook' => '', '/webhook/coinsnap' => 'coinsnap', '/webhook/btcpay' => 'btcpay'] as $path => $provider) {
            register_rest_route('coinsnap-bitcoin-voting/v1', $path, [
                'methods'  => ['POST'],
                'callback' => function (WP_REST_Request $request) use ($provider) {
                    return $this->handle_webhook($request, $provider !== '' ? $provider : self::provider_of($request));
                },
                'permission_callback' => function (WP_REST_Request $request) use ($provider) {
                    if (!coinsnap_bitcoin_voting_core_ok()) {
                        return new WP_Error('unavailable', 'Unavailable', ['status' => 503]);
                    }
                    return WebhookHelper::check_request(coinsnap_bitcoin_voting_plugin_instance(), $provider !== '' ? $provider : self::provider_of($request), $request);
                },
            ]);
        }
    }

    /** The old address serves both providers: BTCPay signs with BTCPay-Sig, Coinsnap with X-Coinsnap-Signature. */
    private static function provider_of(WP_REST_Request $request): string
    {
        return ((string) $request->get_header('BTCPay-Sig') !== '') ? 'btcpay' : 'coinsnap';
    }

    public function handle_webhook(WP_REST_Request $request, string $provider = 'coinsnap')
    {
        $data = json_decode($request->get_body(), true);
        $invoiceId = (is_array($data) && is_string($data['invoiceId'] ?? null)) ? $data['invoiceId'] : '';
        if ($invoiceId === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $invoiceId)) {
            return new WP_REST_Response(null, 200);
        }
        $claimsPaid = in_array($data['type'] ?? '', ['Settled', 'InvoiceSettled'], true);

        $result = $this->apply_invoice($invoiceId, $claimsPaid, true, $provider);
        return new WP_REST_Response(null, $result === 'retry' ? 503 : 200);
    }

    /**
     * Invoices created by the browser before this version have no row. They are
     * accepted only during a short window after the upgrade (6.7), with values
     * read from the API's answer and the poll's own options.
     */
    private function legacy_row(array $invoice): ?array
    {
        $upgradedAt = (int) get_option(Coinsnap_Bitcoin_Voting_Security::UPGRADED_AT, 0);
        if ($upgradedAt <= 0 || time() > $upgradedAt + Coinsnap_Bitcoin_Voting_Security::LEGACY_WINDOW) {
            return null;
        }
        $meta = is_array($invoice['metadata'] ?? null) ? $invoice['metadata'] : [];
        $created = (int) ($invoice['createdAt'] ?? $invoice['createdTime'] ?? 0);
        $pollId = (int) ($meta['pollId'] ?? 0);
        $optionId = (int) ($meta['optionId'] ?? 0);
        if (($meta['type'] ?? '') !== Coinsnap_Bitcoin_Voting_Security::INVOICE_TYPE || $pollId <= 0
            || get_post_type($pollId) !== 'coinsnap-polls' || $created <= 0 || $created > $upgradedAt) {
            return null;
        }
        $options = $this->poll_options($pollId);
        if (!isset($options[$optionId])) {
            return null;
        }
        $paid = (string) ($invoice['amount'] ?? '');
        if (strtoupper((string) ($invoice['currency'] ?? '')) !== 'SATS' || !preg_match('/^\d+(?:\.0+)?$/', $paid) || (int) $paid <= 0) {
            return null;
        }

        $donor = [];
        if (trim((string) ($meta['publicDonor'] ?? '')) === '1') {
            $donor = [
                'legacy_name'    => (string) ($meta['donorName'] ?? ''),
                'email'          => (string) ($meta['donorEmail'] ?? ''),
                'legacy_address' => (string) ($meta['donorAddress'] ?? ''),
                'legacy_custom'  => (string) ($meta['donorCustom'] ?? ''),
            ];
        }

        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO %i (payment_id, poll_id, option_id, option_title, amount, currency, donor_data, status) VALUES (%s, %s, %d, %s, %d, 'SATS', %s, 'pending')",
            $this->table(), (string) $invoice['id'], (string) $pollId, $optionId, $options[$optionId], (int) $paid,
            wp_json_encode(['public_donor' => $donor ? 1 : 0, 'donor' => $donor])
        ));
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE payment_id = %s", $this->table(), (string) $invoice['id']), ARRAY_A);
    }

    /** Donor details come from the row the server stored, never from the webhook body. */
    private function create_donor_post(array $row, string $invoiceId): void
    {
        $stored = json_decode((string) ($row['donor_data'] ?? ''), true);
        if (!is_array($stored) || empty($stored['public_donor'])) {
            return;
        }
        $d = is_array($stored['donor'] ?? null) ? $stored['donor'] : [];

        $name = trim(($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($d['legacy_name'] ?? ''));
        }

        $address = (string) ($d['legacy_address'] ?? '');
        if ($address === '' && (($d['street'] ?? '') . ($d['town'] ?? '') . ($d['country'] ?? '')) !== '') {
            $address = sprintf('%s %s, %s %s, %s', $d['street'] ?? '', $d['house_number'] ?? '', $d['postal'] ?? '', $d['town'] ?? '', $d['country'] ?? '');
        }
        $custom = (string) ($d['legacy_custom'] ?? '');
        if ($custom === '' && ($d['custom'] ?? '') !== '') {
            $customName = (string) get_post_meta((int) $row['poll_id'], '_coinsnap_bitcoin_voting_polls_custom_field_name', true);
            $custom = $customName !== '' ? $customName . ': ' . $d['custom'] : $d['custom'];
        }

        $post_id = wp_insert_post([
            'post_title'   => sanitize_text_field($name),
            'post_status'  => 'publish',
            'post_type'    => 'coinsnap-pds', // the "Donor Information" list
            'post_content' => '',
        ]);
        if (!$post_id || is_wp_error($post_id)) {
            return;
        }
        update_post_meta($post_id, '_coinsnap_bitcoin_voting_donor_name', sanitize_text_field($name));
        update_post_meta($post_id, '_coinsnap_bitcoin_voting_amount', (int) $row['amount'] . ' SATS');
        update_post_meta($post_id, '_coinsnap_bitcoin_voting_message', '');
        update_post_meta($post_id, '_coinsnap_bitcoin_voting_form_type', Coinsnap_Bitcoin_Voting_Security::INVOICE_TYPE);
        update_post_meta($post_id, '_coinsnap_bitcoin_voting_dont_show', '0');
        update_post_meta($post_id, '_coinsnap_bitcoin_voting_email', sanitize_email((string) ($d['email'] ?? '')));
        update_post_meta($post_id, '_coinsnap_bitcoin_voting_address', sanitize_text_field($address));
        update_post_meta($post_id, '_coinsnap_bitcoin_voting_payment_id', sanitize_text_field($invoiceId));
        update_post_meta($post_id, '_coinsnap_bitcoin_voting_custom_field', sanitize_text_field($custom));
    }
}
Coinsnap_Bitcoin_Voting_Webhooks::instance();
