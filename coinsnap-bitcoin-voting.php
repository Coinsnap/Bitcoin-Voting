<?php
/*
 * Plugin Name:        Coinsnap Bitcoin Voting
 * Plugin URI:         https://coinsnap.io/coinsnap-bitcoin-voting-plugin/
 * Description:        Easy Bitcoin voting on a WordPress website
 * Version:            1.3.1
 * Author:             Coinsnap
 * Author URI:         https://coinsnap.io/
 * Text Domain:        coinsnap-bitcoin-voting
 * Domain Path:         /languages
 * Tested up to:        7.1
 * License:             GPL2
 * License URI:         https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

if(!defined( 'COINSNAP_BITCOIN_VOTING_REFERRAL_CODE' ) ) { define( 'COINSNAP_BITCOIN_VOTING_REFERRAL_CODE', 'D46835' );}
if(!defined( 'COINSNAP_BITCOIN_VOTING_VERSION' ) ) { define( 'COINSNAP_BITCOIN_VOTING_VERSION', '1.3.1' );}
if(!defined( 'COINSNAP_BITCOIN_VOTING_PHP_VERSION' ) ) { define( 'COINSNAP_BITCOIN_VOTING_PHP_VERSION', '8.0' );}
if(!defined( 'COINSNAP_BITCOIN_VOTING_PLUGIN_DIR' ) ){ define('COINSNAP_BITCOIN_VOTING_PLUGIN_DIR',plugin_dir_url(__FILE__));}
if(!defined( 'COINSNAP_BITCOIN_VOTING_PLUGIN_PATH' ) ){ define('COINSNAP_BITCOIN_VOTING_PLUGIN_PATH',plugin_dir_path(__FILE__));}
if(!defined('COINSNAP_CURRENCIES')){define( 'COINSNAP_CURRENCIES', array("EUR","USD","SATS","BTC","CAD","JPY","GBP","CHF","RUB") );}
if(!defined('COINSNAP_SERVER_URL')){define( 'COINSNAP_SERVER_URL', 'https://app.coinsnap.io' );}
if(!defined('COINSNAP_API_PATH')){define( 'COINSNAP_API_PATH', '/api/v1/');}
if(!defined('COINSNAP_SERVER_PATH')){define( 'COINSNAP_SERVER_PATH', 'stores' );}

// Shared Coinsnap core library (namespace CoinsnapCore): settings page, admin styles, log files.
// Payments do not go through it: invoices, webhooks and the paid check are in
// includes/class-coinsnap-bitcoin-voting-security.php.
// Installed with Composer (coinsnap/coinsnap-core) and committed in vendor/. Only the core's own
// bootstrap is included, never Composer's autoloader: when several plugins bundle the core, the
// bootstrap runs the newest copy. Core classes and coinsnap_core_*() are used on plugins_loaded or
// later only, so that every plugin has registered its copy before the choice is made.
require_once COINSNAP_BITCOIN_VOTING_PLUGIN_PATH . 'vendor/coinsnap/coinsnap-core/coinsnap-core.php';

/**
 * This plugin's configuration for the shared core.
 */
function coinsnap_bitcoin_voting_plugin_instance(): \CoinsnapCore\PluginInstance {
    static $inst = null;
    if (null === $inst) {
        $inst = new \CoinsnapCore\PluginInstance([
            'plugin_name'              => 'Coinsnap Bitcoin Voting',
            'option_key'               => 'coinsnap_bitcoin_voting_options',
            'webhook_key'              => 'cbv_webhook',
            'rest_namespace'           => 'coinsnap-bitcoin-voting/v1',
            'table_suffix'             => 'voting_payments',
            'referral_code'            => COINSNAP_BITCOIN_VOTING_REFERRAL_CODE,
            'text_domain'              => 'coinsnap-bitcoin-voting',
            'log_dir_name'             => 'cbv-logs',
            'log_file_name'            => 'cbv.log',
            'btcpay_callback_endpoint' => 'voting-btcpay-settings-callback',
            'btcpay_app_name'          => 'CoinsnapBitcoinVoting',
            'menu_slug'                => 'coinsnap-bitcoin-voting',
            'plugin_url'               => COINSNAP_BITCOIN_VOTING_PLUGIN_DIR,
            'plugin_dir'               => COINSNAP_BITCOIN_VOTING_PLUGIN_PATH,
            'plugin_icon_url'          => COINSNAP_BITCOIN_VOTING_PLUGIN_DIR . 'assets/images/bitcoin.svg',
        ]);
    }
    return $inst;
}

/**
 * Only one copy of the shared core runs per site: the newest copy bundled by the active Coinsnap
 * plugins, unless another plugin used an older copy before this one could register (the core then
 * shows administrators a notice naming that plugin). A copy older than 1.1.0 prints the saved API
 * keys into the settings page, so with it the settings page is not shown (see
 * Coinsnap_Bitcoin_Voting_Settings) and the plugin's log file is not written. Votes are not
 * affected: invoices, webhooks and the paid check are this plugin's own code.
 * Call on plugins_loaded or later only: coinsnap_core_usable() fixes the running copy.
 */
function coinsnap_bitcoin_voting_core_ok(): bool {
    return function_exists('coinsnap_core_usable')
        && coinsnap_core_usable()
        && method_exists('\\CoinsnapCore\\Rest\\WebhookHelper', 'check_request');
}

// Plugin settings
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-security.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-polls.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-public-donors.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-settings.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-shortcode-voting.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-webhooks.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-client.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-confirmation.php';

register_activation_hook(__FILE__, 'coinsnap_bitcoin_voting_activate');
register_deactivation_hook(__FILE__, 'coinsnap_bitcoin_voting_deactivate');

function coinsnap_bitcoin_voting_deactivate(){
    flush_rewrite_rules();
}

define('COINSNAP_BITCOIN_VOTING_DB_VERSION', '3');

function coinsnap_bitcoin_voting_create_voting_payments_table(){
    global $wpdb;
    $table_name = $wpdb->prefix . 'voting_payments';
    $charset_collate = $wpdb->get_charset_collate();

    // Webhook retries used to insert the same invoice more than once, and the
    // old handler added a second, empty row for every vote. Keep the first row
    // per invoice so the unique key below can be added.
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name)) === $table_name) {
        $wpdb->query($wpdb->prepare(
            'DELETE t1 FROM %i t1 INNER JOIN %i t2 ON t1.payment_id = t2.payment_id AND t1.id > t2.id',
            $table_name, $table_name
        ));
    }

    // One row per invoice, created by the server when it creates the invoice.
    // return_token: the random reference in the address of the Payment Confirmation page.
    $sql = "CREATE TABLE $table_name (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  payment_id varchar(191) NOT NULL,
  poll_id varchar(255) NOT NULL,
  option_id int(4) NOT NULL,
  option_title varchar(255) NOT NULL,
  amount bigint(20) NOT NULL DEFAULT 0,
  currency varchar(10) NOT NULL DEFAULT 'SATS',
  donor_data longtext,
  return_token varchar(64) NOT NULL DEFAULT '',
  status varchar(50) NOT NULL,
  created_at datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY  (id),
  UNIQUE KEY payment_id (payment_id),
  KEY return_token (return_token)
) $charset_collate;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    if (!get_option(Coinsnap_Bitcoin_Voting_Security::UPGRADED_AT)) {
        update_option(Coinsnap_Bitcoin_Voting_Security::UPGRADED_AT, time(), false);
    }
    update_option('coinsnap_bitcoin_voting_db_version', COINSNAP_BITCOIN_VOTING_DB_VERSION, false);
}

/**
 * The settings page of the shared core stores the provider as "payment_provider" and the BTCPay
 * Server address as "btcpay_host", as version 1.3.0 did. Versions up to 1.2.3 and development
 * builds of 1.3.1 stored them as "provider" and "btcpay_url". Copy those to the names this version
 * reads, once. A site that ran a 1.3.1 development build ($fromDevBuild) was using the old names,
 * so they win there; everywhere else a value already saved under the new name is never replaced.
 * The old keys stay where they are. The webhook is not carried over; the admin notice asks the
 * merchant to connect it.
 */
function coinsnap_bitcoin_voting_adopt_settings(bool $fromDevBuild){
    $stored = get_option('coinsnap_bitcoin_voting_options');
    if (!is_array($stored)) {
        return;
    }
    $settings = $stored;
    if (isset($stored['provider']) && ($fromDevBuild || !isset($stored['payment_provider']))) {
        $settings['payment_provider'] = ($stored['provider'] === 'btcpay') ? 'btcpay' : 'coinsnap';
    }
    if (isset($stored['btcpay_url']) && is_string($stored['btcpay_url']) && ($fromDevBuild || !isset($stored['btcpay_host']))) {
        $settings['btcpay_host'] = rtrim(esc_url_raw($stored['btcpay_url']), '/');
    }
    if ($settings === $stored) {
        return;
    }
    Coinsnap_Bitcoin_Voting::$adoptingSettings = true;
    update_option('coinsnap_bitcoin_voting_options', $settings);
    Coinsnap_Bitcoin_Voting::$adoptingSettings = false;
}

/**
 * Runs once per database version, on the first request after an update, and on activation
 * (a plugin replaced while it was inactive is upgraded there).
 */
function coinsnap_bitcoin_voting_upgrade(bool $activating = false){
    $dbVersion = get_option('coinsnap_bitcoin_voting_db_version');
    $current = ($dbVersion === COINSNAP_BITCOIN_VOTING_DB_VERSION);
    if (!$current) {
        // Version "2" was only ever set by 1.3.1 development builds, which read "provider" / "btcpay_url".
        coinsnap_bitcoin_voting_adopt_settings($dbVersion === '2');
    }
    if (!$current || $activating) {
        coinsnap_bitcoin_voting_create_voting_payments_table();
    }
    if (!$current) {
        // Versions up to 1.2.3 saved voter details as posts of a type that was never registered, so
        // they were not shown anywhere. Move them to the "Donor Information" list.
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update($wpdb->posts, ['post_type' => 'coinsnap-pds'], ['post_type' => 'coinsnap-voting-pds']);
    }
}

function coinsnap_bitcoin_voting_activate(){
    coinsnap_bitcoin_voting_upgrade(true);
}

add_action('plugins_loaded', function () {
    coinsnap_bitcoin_voting_upgrade();
});

class Coinsnap_Bitcoin_Voting
{
    /** True while settings saved by another version are copied: that write must not register a webhook or call an API. */
    public static $adoptingSettings = false;

    public function __construct()
    {
        add_action('wp_enqueue_scripts', [$this, 'coinsnap_bitcoin_voting_enqueue_scripts']);
        add_action('admin_enqueue_scripts', [$this, 'coinsnap_bitcoin_voting_enqueue_admin_styles']);
        add_action('wp_ajax_coinsnap_bitcoin_voting_btcpay_apiurl_handler', [$this, 'btcpayApiUrlHandler']);
        add_action('wp_ajax_coinsnap_bitcoin_voting_connection_handler', [$this, 'coinsnapConnectionHandler']);
        add_action('wp_ajax_coinsnap_bitcoin_voting_reregister_webhook', [$this, 'reregisterWebhookAjax']);
        add_action('admin_post_coinsnap_bitcoin_voting_register_webhook', [$this, 'registerWebhookAction']);
        add_action('add_option_coinsnap_bitcoin_voting_options', [$this, 'credentialsAdded'], 10, 2);
        add_action('update_option_coinsnap_bitcoin_voting_options', [$this, 'credentialsChanged'], 10, 2);
        add_action('admin_notices', [$this, 'webhookNotice']);
    }

    /** Admin action: check capability and nonce before any API call (6.5). */
    public function registerWebhookAction(){
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Forbidden', 'coinsnap-bitcoin-voting'), '', ['response' => 403]);
        }
        check_admin_referer('coinsnap_bitcoin_voting_register_webhook');
        $ok = Coinsnap_Bitcoin_Voting_Security::register_webhook();
        wp_safe_redirect(add_query_arg('voting_webhook', $ok ? 'ok' : 'failed', admin_url('admin.php?page=coinsnap-bitcoin-voting')));
        exit;
    }

    /** Settings were saved through options.php (capability and nonce checked by WordPress) or the connect callback. */
    public function credentialsAdded($option, $value){
        $this->credentialsChanged([], $value);
    }

    public function credentialsChanged($old, $new){
        if (self::$adoptingSettings || !current_user_can('manage_options')) {
            return;
        }
        $keys = ['payment_provider', 'coinsnap_store_id', 'coinsnap_api_key', 'btcpay_host', 'btcpay_store_id', 'btcpay_api_key', 'ngrok_url'];
        $old = (array) $old;
        $new = (array) $new;
        foreach ($keys as $k) {
            if (($old[$k] ?? '') !== ($new[$k] ?? '')) {
                if (!Coinsnap_Bitcoin_Voting_Security::register_webhook() && function_exists('add_settings_error')) {
                    $reason = Coinsnap_Bitcoin_Voting_Security::webhook_error();
                    if ($reason !== '') {
                        // settings_errors() prints the message as HTML, so it is escaped here.
                        add_settings_error('coinsnap_bitcoin_voting_settings', 'webhook_failed',
                            esc_html(__('Could not connect the webhook.', 'coinsnap-bitcoin-voting') . ' ' . $this->webhookReasonText($reason)), 'error');
                    }
                }
                return;
            }
        }
    }

    /** "Coinsnap answered: <reason>", for an administrator. */
    public function webhookReasonText(string $reason): string {
        $provider = (Coinsnap_Bitcoin_Voting_Security::config()['provider'] === 'btcpay') ? 'BTCPay Server' : 'Coinsnap';
        /* translators: 1: Coinsnap or BTCPay Server, 2: the reason the provider gave, e.g. "HTTP 400: Webhook URL must be a valid HTTPS URL." */
        return sprintf(__('%1$s answered: %2$s', 'coinsnap-bitcoin-voting'), $provider, $reason);
    }

    public function webhookNotice(){
        if (!current_user_can('manage_options')) {
            return;
        }
        $cfg = Coinsnap_Bitcoin_Voting_Security::config();
        if (!Coinsnap_Bitcoin_Voting_Security::is_configured($cfg) || Coinsnap_Bitcoin_Voting_Security::get_secret($cfg) !== '') {
            return;
        }
        $url = wp_nonce_url(admin_url('admin-post.php?action=coinsnap_bitcoin_voting_register_webhook'), 'coinsnap_bitcoin_voting_register_webhook');
        // Why the last attempt failed, in the provider's own words (e.g. the site is not reachable over HTTPS).
        $reason = Coinsnap_Bitcoin_Voting_Security::webhook_error();
        printf('<div class="notice notice-warning"><p>%s %s<a class="button" href="%s">%s</a></p></div>',
            esc_html__('Bitcoin Voting: votes are not counted until the webhook is connected.', 'coinsnap-bitcoin-voting'),
            $reason !== '' ? esc_html($this->webhookReasonText($reason)) . ' ' : '',
            esc_url($url),
            esc_html__('Connect webhook', 'coinsnap-bitcoin-voting'));
    }

    /** "Re-register Webhook" on the settings page (shown with log level Debug). Capability and nonce first (6.5). */
    public function reregisterWebhookAjax(){
        $nonce = (string) filter_input(INPUT_POST, 'apiNonce', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if (!current_user_can('manage_options') || !wp_verify_nonce($nonce, 'coinsnap-ajax-nonce')) {
            wp_send_json_error('Unauthorized', 403);
        }
        if (Coinsnap_Bitcoin_Voting_Security::register_webhook()) {
            wp_send_json_success(['message' => __('Webhook connected.', 'coinsnap-bitcoin-voting'), 'id' => Coinsnap_Bitcoin_Voting_Security::webhook_id()]);
        }
        $reason = Coinsnap_Bitcoin_Voting_Security::webhook_error();
        // The page prints this as text.
        wp_send_json_error(__('Could not connect the webhook.', 'coinsnap-bitcoin-voting') . ($reason !== '' ? ' ' . $this->webhookReasonText($reason) : ''));
    }

    public function coinsnapConnectionHandler(){
        if ( !current_user_can( 'manage_options' ) ) {
            wp_die('Unauthorized!', '', ['response' => 403]);
        }
        $_nonce = (string) filter_input(INPUT_POST,'apiNonce',FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if ( !wp_verify_nonce( $_nonce, 'coinsnap-ajax-nonce' ) ) {
            wp_die('Unauthorized!', '', ['response' => 401]);
        }
        
        $response = [
            'result' => false,
            'message' => __('Empty gateway URL or API Key', 'coinsnap-bitcoin-voting')
        ];
        
        $coinsnap_bitcoin_voting_data = get_option('coinsnap_bitcoin_voting_options', []);
        
        $_provider = Coinsnap_Bitcoin_Voting_Security::config()['provider'];
        // The poll being edited decides the currency of the "min order amount" hint; EUR on the settings page.
        $_post_id = absint(filter_input(INPUT_POST,'apiPost',FILTER_SANITIZE_NUMBER_INT));
        $currency = ($_post_id > 0) ? (string) get_post_meta($_post_id, '_coinsnap_bitcoin_voting_polls_currency', true) : '';
        if ($currency === '') {
            $currency = 'EUR';
        }
        $client = new Coinsnap_Bitcoin_Voting_Client();
        
        if($_provider === 'btcpay'){
            try {
                
                $storePaymentMethods = $client->getStorePaymentMethods($this->getApiUrl(), $this->getApiKey(), $this->getStoreId());

                if (($storePaymentMethods['code'] ?? 0) === 200) {
                    if($storePaymentMethods['result']['onchain'] && !$storePaymentMethods['result']['lightning']){
                        $checkInvoice = $client->checkPaymentData(0,$currency,'bitcoin','calculation');
                    }
                    elseif($storePaymentMethods['result']['lightning']){
                        $checkInvoice = $client->checkPaymentData(0,$currency,'lightning','calculation');
                    }
                }
            }
            catch (\Throwable $e) {
                $response = [
                        'result' => false,
                        'message' => __('Coinsnap Bitcoin Voting: API connection is not established', 'coinsnap-bitcoin-voting')
                ];
                $this->sendJsonResponse($response);
            }
        }
        else {
            $checkInvoice = $client->checkPaymentData(0,$currency,'coinsnap','calculation');
        }
        
        if(isset($checkInvoice) && $checkInvoice['result']){
            $connectionData = __('Min order amount is', 'coinsnap-bitcoin-voting') .' '. $checkInvoice['min_value'].' '.$currency;
        }
        else {
            $connectionData = __('No payment method is configured', 'coinsnap-bitcoin-voting');
        }
        
        $_message_disconnected = ($_provider !== 'btcpay')? 
            __('Coinsnap Bitcoin Voting: Coinsnap server is disconnected', 'coinsnap-bitcoin-voting') :
            __('Coinsnap Bitcoin Voting: BTCPay server is disconnected', 'coinsnap-bitcoin-voting');
        $_message_connected = ($_provider !== 'btcpay')?
            __('Coinsnap Bitcoin Voting: Coinsnap server is connected', 'coinsnap-bitcoin-voting') : 
            __('Coinsnap Bitcoin Voting: BTCPay server is connected', 'coinsnap-bitcoin-voting');
        
        if( wp_verify_nonce($_nonce,'coinsnap-ajax-nonce') ){
            $response = ['result' => false,'message' => $_message_disconnected];

            try {
                $this_store = $client->getStore($this->getApiUrl(), $this->getApiKey(), $this->getStoreId());
                
                if ($this_store['code'] !== 200) {
                    $this->sendJsonResponse($response);
                }
                
                else {
                    $hasWebhook = Coinsnap_Bitcoin_Voting_Security::get_secret(Coinsnap_Bitcoin_Voting_Security::config()) !== '';
                    $webhookText = $hasWebhook
                        ? __('Webhook: connected', 'coinsnap-bitcoin-voting')
                        : __('Webhook: not connected', 'coinsnap-bitcoin-voting');
                    $webhookReason = $hasWebhook ? '' : Coinsnap_Bitcoin_Voting_Security::webhook_error();
                    if ($webhookReason !== '') {
                        // The settings page's script inserts the message as HTML, so the reason is escaped here.
                        $webhookText .= '. ' . esc_html($this->webhookReasonText($webhookReason));
                    }
                    $response = ['result' => $hasWebhook,'message' => $_message_connected.' ('.$connectionData.'). '.$webhookText];
                    $this->sendJsonResponse($response);
                }
            }
            catch (\Throwable $e) {
                $response['message'] =  __('Coinsnap Bitcoin Voting: API connection is not established', 'coinsnap-bitcoin-voting');
            }

            $this->sendJsonResponse($response);
        }            
    }
    
    public function sendJsonResponse(array $response): void {
        echo wp_json_encode($response);
        exit();
    }
    
    // The same settings as the rest of the plugin: a missing value is '', not a PHP warning.
    private function getApiKey() {
        return Coinsnap_Bitcoin_Voting_Security::config()['api_key'];
    }
    
    private function getStoreId() {
        return Coinsnap_Bitcoin_Voting_Security::config()['store_id'];
    }
    
    public function getApiUrl() {
        return Coinsnap_Bitcoin_Voting_Security::config()['url'];
    }
    
    public function btcpayApiUrlHandler(){
            if ( !current_user_can( 'manage_options' ) ) {
                wp_die('Unauthorized!', '', ['response' => 403]);
            }
            $_nonce = (string) filter_input(INPUT_POST,'apiNonce',FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            if ( !wp_verify_nonce( $_nonce, 'coinsnap-ajax-nonce' ) ) {
                wp_die('Unauthorized!', '', ['response' => 401]);
            }

            $host = filter_var(trim((string) filter_input(INPUT_POST,'host',FILTER_UNSAFE_RAW)), FILTER_VALIDATE_URL);
            if ($host === false || (substr( $host, 0, 7 ) !== "http://" && substr( $host, 0, 8 ) !== "https://")) {
                wp_send_json_error("Error validating BTCPayServer URL.");
            }
            $host = rtrim($host, '/');

            try {
                $state = Coinsnap_Bitcoin_Voting_Security::btcpay_start_state();
                $url = $this->getAuthorizeUrl(
                    $host,
                    Coinsnap_Bitcoin_Voting_Security::BTCPAY_PERMISSIONS,
                    'CoinsnapBitcoinVoting',
                    true,
                    true,
                    add_query_arg(['voting-btcpay-settings-callback' => '1', 'state' => $state], home_url('/')),
                    'coinsnap-bitcoin-voting'
                );

                // A key belongs to one server: a new server URL drops the stored key (6.14).
                $stored = (array) get_option('coinsnap_bitcoin_voting_options', []);
                $update = ['btcpay_host' => $host];
                if (rtrim((string) ($stored['btcpay_host'] ?? ''), '/') !== $host) {
                    $update['btcpay_api_key'] = '';
                    $update['btcpay_store_id'] = '';
                }
                coinsnap_settings_update('coinsnap_bitcoin_voting_options', $update);

                wp_send_json_success(['url' => $url]);
            }
            catch (\Throwable $e) {
                wp_send_json_error("Error processing Ajax request.");
            }
    }

    function coinsnap_bitcoin_voting_enqueue_scripts(){
        
        global $post;
    
        if ( is_a($post, 'WP_Post') && has_shortcode($post->post_content, 'coinsnap_bitcoin_voting') ) {
            wp_enqueue_style('coinsnap-bitcoin-voting-style', plugin_dir_url(__FILE__) . 'assets/css/style.css', [], COINSNAP_BITCOIN_VOTING_VERSION);
            wp_enqueue_script('coinsnap-bitcoin-voting-script', plugin_dir_url(__FILE__) . 'assets/js/voting.js', ['jquery'], COINSNAP_BITCOIN_VOTING_VERSION, true);

            wp_enqueue_script('coinsnap-bitcoin-voting-popup-script', plugin_dir_url(__FILE__) . 'assets/js/popup.js', ['jquery'], COINSNAP_BITCOIN_VOTING_VERSION, true);

            // Only public data goes to the browser: no API key, store ID or server URL.
            $sharedDataArray = [
                'provider'   => Coinsnap_Bitcoin_Voting_Security::config()['provider'],
                'invoiceUrl' => rest_url('coinsnap-bitcoin-voting/v1/invoice'),
                'statusUrl'  => rest_url('voting/v1/check-payment-status/'),
                'resultsUrl' => rest_url('voting/v1/voting_results/'),
            ];

            wp_enqueue_script('coinsnap-bitcoin-voting-shared-script', plugin_dir_url(__FILE__) . 'assets/js/shared.js', ['jquery'], COINSNAP_BITCOIN_VOTING_VERSION, true);
            wp_localize_script('coinsnap-bitcoin-voting-shared-script', 'Coinsnap_Bitcoin_Voting_sharedData', $sharedDataArray);
        }
        
        
        
        
    }

    function coinsnap_bitcoin_voting_enqueue_admin_styles($hook){
        $post_id = (filter_input(INPUT_GET,'post',FILTER_SANITIZE_FULL_SPECIAL_CHARS ))? filter_input(INPUT_GET,'post',FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : '';
        $post_type = (filter_input(INPUT_GET,'post_type',FILTER_SANITIZE_FULL_SPECIAL_CHARS ))? filter_input(INPUT_GET,'post_type',FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : 
            ((!empty($post_id))? get_post_type($post_id) : '');
        $page = (filter_input(INPUT_GET,'page',FILTER_SANITIZE_FULL_SPECIAL_CHARS ))? filter_input(INPUT_GET,'page',FILTER_SANITIZE_FULL_SPECIAL_CHARS ) : '';
        $is_plugin_page = (strpos((string) $page, 'coinsnap-bitcoin-voting') === 0);

        // Styles and scripts of the shared core, for its settings and logs pages.
        if ($is_plugin_page && coinsnap_bitcoin_voting_core_ok()) {
            // From the running copy of the core, which may be bundled by another Coinsnap plugin.
            $core = coinsnap_core_active();
            wp_register_style('coinsnap-core-admin', $core['url'] . 'assets/css/admin.css', [], $core['version']);
            wp_register_script('coinsnap-core-admin', $core['url'] . 'assets/js/admin.js', ['jquery'], $core['version'], true);
            wp_localize_script('coinsnap-core-admin', 'CoinsnapCoreAdmin', [
                'option_key'        => 'coinsnap_bitcoin_voting_options',
                'ajax_url'          => admin_url('admin-ajax.php'),
                'nonce'             => wp_create_nonce('coinsnap-ajax-nonce'),
                'connection_action' => 'coinsnap_bitcoin_voting_connection_handler',
                'btcpay_action'     => 'coinsnap_bitcoin_voting_btcpay_apiurl_handler',
                'webhook_action'    => 'coinsnap_bitcoin_voting_reregister_webhook',
            ]);
            wp_enqueue_style('coinsnap-core-admin');
            wp_enqueue_script('coinsnap-core-admin');
        }

        if($is_plugin_page || $post_type === 'coinsnap-polls'){
            wp_enqueue_script('coinsnap-bitcoin-voting-admin-script', plugin_dir_url(__FILE__) . 'assets/js/admin.js', ['jquery'], COINSNAP_BITCOIN_VOTING_VERSION, true);
            wp_localize_script('coinsnap-bitcoin-voting-admin-script', 'coinsnap_bitcoin_voting_ajax', array(
                'ajax_url' => admin_url('admin-ajax.php'),
                'nonce'  => wp_create_nonce( 'coinsnap-ajax-nonce' ),
                'post' => $post_id
            ));
        }

        // Admin styles only on the plugin's own pages.
        if ($is_plugin_page || $post_type === 'coinsnap-polls' || $post_type === 'coinsnap-pds') {
            wp_enqueue_style('coinsnap-bitcoin-voting-admin-style', plugin_dir_url(__FILE__) . 'assets/css/admin-style.css', [], COINSNAP_BITCOIN_VOTING_VERSION);
        }
    }

    function coinsnap_bitcoin_voting_verify_nonce($nonce, $action){
        if (!wp_verify_nonce($nonce, $action)) {
            wp_die(esc_html__('Security check failed', 'coinsnap-bitcoin-voting'));
        }
    }
    
    public function getAuthorizeUrl(string $baseUrl, array $permissions, ?string $applicationName, ?bool $strict, ?bool $selectiveStores, ?string $redirectToUrlAfterCreation, ?string $applicationIdentifier): string
    {
        $url = rtrim($baseUrl, '/') . '/api-keys/authorize';

        $params = [];
        $params['permissions'] = $permissions;
        $params['applicationName'] = $applicationName;
        $params['strict'] = $strict;
        $params['selectiveStores'] = $selectiveStores;
        $params['redirect'] = $redirectToUrlAfterCreation;
        $params['applicationIdentifier'] = $applicationIdentifier;

        // Take out NULL values
        $params = array_filter($params, function ($value) {
            return $value !== null;
        });

        $queryParams = [];

        foreach ($params as $param => $value) {
            if ($value === true) {
                $value = 'true';
            }
            if ($value === false) {
                $value = 'false';
            }

            if (is_array($value)) {
                foreach ($value as $item) {
                    if ($item === true) {
                        $item = 'true';
                    }
                    if ($item === false) {
                        $item = 'false';
                    }
                    $queryParams[] = $param . '=' . urlencode((string)$item);
                }
            } else {
                $queryParams[] = $param . '=' . urlencode((string)$value);
            }
        }

        $queryParams = implode("&", $queryParams);
        $url .= '?' . $queryParams;
        return $url;
    }
}
new Coinsnap_Bitcoin_Voting();

add_action('init', function() {
    // Setting up and handling custom endpoint for api key redirect from BTCPay Server.
    add_rewrite_endpoint('voting-btcpay-settings-callback', EP_ROOT);
});

// To be able to use the endpoint without appended url segments we need to do this.
add_filter('request', function($vars) {
    if (isset($vars['voting-btcpay-settings-callback'])) {
        $vars['voting-btcpay-settings-callback'] = true;
    }
    return $vars;
});

if(!function_exists('coinsnap_settings_update')){
    function coinsnap_settings_update($option,$data){
        
        $form_data = get_option($option, []);
        
        foreach($data as $key => $value){
            $form_data[$key] = $value;
        }
        
        update_option($option,$form_data);
    }
}

// BTCPay posts the new API key here from its own site. The URL is public and the
// admin's login cookie is usually not sent, so the proof is the one-time state
// created when the admin clicked "Generate API key".
add_action( 'template_redirect', function(){

    global $wp_query;
    if (!isset($wp_query->query_vars['voting-btcpay-settings-callback'])
        && !isset($_GET['voting-btcpay-settings-callback'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return;
    }

    $settingsUrl = admin_url('admin.php?page=coinsnap-bitcoin-voting');

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the one-time state is the token
    $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
    if (!Coinsnap_Bitcoin_Voting_Security::btcpay_consume_state($state)) {
        wp_safe_redirect($settingsUrl);
        exit;
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the state above
    $apiKey = isset($_POST['apiKey']) ? sanitize_text_field(wp_unslash($_POST['apiKey'])) : '';
    $options = (array) get_option('coinsnap_bitcoin_voting_options', []);
    $btcpayUrl = (string) ($options['btcpay_host'] ?? ''); // from settings, never from the request

    // Ask BTCPay what the key can do; permissions and store ID in the POST are ignored.
    $permissions = Coinsnap_Bitcoin_Voting_Security::btcpay_key_permissions($btcpayUrl, $apiKey);
    if ($permissions === null) {
        wp_safe_redirect($settingsUrl);
        exit;
    }
    $storeId = Coinsnap_Bitcoin_Voting_Security::btcpay_key_store($permissions);
    if (!Coinsnap_Bitcoin_Voting_Security::btcpay_key_is_acceptable($permissions, $storeId)) {
        wp_safe_redirect($settingsUrl);
        exit;
    }

    coinsnap_settings_update('coinsnap_bitcoin_voting_options', [
        'btcpay_api_key'   => $apiKey,
        'btcpay_store_id'  => $storeId,
        'payment_provider' => 'btcpay',
    ]);
    // The callback has no admin session, so register the webhook here.
    Coinsnap_Bitcoin_Voting_Security::register_webhook();

    wp_safe_redirect($settingsUrl);
    exit;
});
