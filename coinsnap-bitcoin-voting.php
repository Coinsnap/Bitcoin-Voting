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
 * License:             GPL2
 * License URI:         https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

if(!defined( 'COINSNAP_BITCOIN_VOTING_REFERRAL_CODE' ) ) { define( 'COINSNAP_BITCOIN_VOTING_REFERRAL_CODE', 'D2AUXC' );}
if(!defined( 'COINSNAP_BITCOIN_VOTING_VERSION' ) ) { define( 'COINSNAP_BITCOIN_VOTING_VERSION', '1.3.1' );}
if(!defined( 'COINSNAP_BITCOIN_VOTING_PHP_VERSION' ) ) { define( 'COINSNAP_BITCOIN_VOTING_PHP_VERSION', '8.0' );}
if(!defined( 'COINSNAP_BITCOIN_VOTING_PLUGIN_DIR' ) ){ define('COINSNAP_BITCOIN_VOTING_PLUGIN_DIR',plugin_dir_url(__FILE__));}
if(!defined( 'COINSNAP_BITCOIN_VOTING_PLUGIN_PATH' ) ){ define('COINSNAP_BITCOIN_VOTING_PLUGIN_PATH',plugin_dir_path(__FILE__));}
if(!defined('COINSNAP_CURRENCIES')){define( 'COINSNAP_CURRENCIES', array("EUR","USD","SATS","BTC","CAD","JPY","GBP","CHF","RUB") );}
if(!defined('COINSNAP_SERVER_URL')){define( 'COINSNAP_SERVER_URL', 'https://app.coinsnap.io' );}
if(!defined('COINSNAP_API_PATH')){define( 'COINSNAP_API_PATH', '/api/v1/');}
if(!defined('COINSNAP_SERVER_PATH')){define( 'COINSNAP_SERVER_PATH', 'stores' );}

// Shared Coinsnap core library (namespace CoinsnapCore): invoices, webhooks (registration and
// signatures), the paid check with its amount records, BTCPay "Generate API key", exchange rates,
// the settings page, admin styles and log files. The plugin keeps what is its own: polls, the
// price of a vote, the votes table and when a vote counts (see Coinsnap_Bitcoin_Voting_Webhooks).
// Installed with Composer (coinsnap/coinsnap-core) and committed in vendor/. Only the core's own
// bootstrap is included, never Composer's autoloader: when several plugins bundle the core, the
// bootstrap runs the newest copy. Core classes and coinsnap_core_*() are used on plugins_loaded or
// later only, so that every plugin has registered its copy before the choice is made.
require_once COINSNAP_BITCOIN_VOTING_PLUGIN_PATH . 'vendor/coinsnap/coinsnap-core/coinsnap-core.php';

/**
 * This plugin's configuration for the shared core. Call on plugins_loaded or later only.
 *
 * The option, the REST namespace and the BTCPay callback endpoint are the names of version 1.3.1,
 * so saved settings and the BTCPay "Generate API key" return address keep working. The webhook
 * record is new (Coinsnap_Bitcoin_Voting_Upgrade fills it from the secrets 1.3.1 stored):
 * "cbv_webhook" may still hold the record of version 1.3.0, whose webhook pointed to an address
 * that never existed.
 */
function coinsnap_bitcoin_voting_plugin_instance(): \CoinsnapCore\PluginInstance {
    static $inst = null;
    if (null === $inst) {
        $inst = new \CoinsnapCore\PluginInstance([
            'plugin_name'              => 'Coinsnap Bitcoin Voting',
            'option_key'               => 'coinsnap_bitcoin_voting_options',
            'webhook_key'              => 'coinsnap_bitcoin_voting_webhook',
            'rest_namespace'           => 'coinsnap-bitcoin-voting/v1',
            // The name of a table that is never created: the plugin has no core payment table. The
            // votes table {prefix}voting_payments (other columns) stays the only ledger, and the core
            // then tells this plugin's invoices by its amount records alone.
            'table_suffix'             => 'coinsnap_voting_payments',
            // The only event the plugin acts on and the only one 1.3.1 registered (BTCPay: InvoiceSettled).
            'webhook_events'           => ['Settled'],
            // The code version 1.3.1 sent with every Coinsnap invoice.
            'referral_code'            => Coinsnap_Bitcoin_Voting_Security::REFERRAL_CODE,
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
 * Whether the running copy of the shared core can take payments for this plugin.
 *
 * Only one copy of the core runs per site: the newest copy bundled by the active Coinsnap plugins,
 * unless another plugin used an older copy before this one could register (the core then shows
 * administrators a notice naming that plugin). The plugin needs core 1.3.0 (webhook registrar,
 * payment details, amount records with clean-up). With an older copy no invoice is created, every
 * webhook is answered 503 (the provider sends it again later), no webhook is registered and the
 * core's admin pages are not shown (a copy older than 1.1.0 printed the saved API keys).
 * Call on plugins_loaded or later only: coinsnap_core_usable() fixes the running copy.
 */
function coinsnap_bitcoin_voting_core_ok(): bool {
    return function_exists('coinsnap_core_usable')
        && coinsnap_core_usable()
        && version_compare((string) coinsnap_core_active()['version'], '1.3.0', '>=')
        && class_exists('\\CoinsnapCore\\Webhook\\Registrar')
        && method_exists('\\CoinsnapCore\\Webhook\\InvoiceCheck', 'delete_all');
}

// Plugin settings
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-security.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-upgrade.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-polls.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-public-donors.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-settings.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-shortcode-voting.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-webhooks.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-coinsnap-bitcoin-voting-confirmation.php';

register_activation_hook(__FILE__, 'coinsnap_bitcoin_voting_activate');
register_deactivation_hook(__FILE__, 'coinsnap_bitcoin_voting_deactivate');

function coinsnap_bitcoin_voting_deactivate(){
    wp_clear_scheduled_hook('coinsnap_bitcoin_voting_purge');
    flush_rewrite_rules();
}

// Once a day: the core's clean-up of old amount records (the core runs it only inside
// Registrar::ensure(), which this plugin calls on administrators' actions only).
add_action('coinsnap_bitcoin_voting_purge', function () {
    if (coinsnap_bitcoin_voting_core_ok()) {
        \CoinsnapCore\Webhook\InvoiceCheck::purge(coinsnap_bitcoin_voting_plugin_instance());
    }
});
add_action('init', function () {
    if (!wp_next_scheduled('coinsnap_bitcoin_voting_purge') && coinsnap_bitcoin_voting_core_ok()) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'coinsnap_bitcoin_voting_purge');
    }
});

// '3': the votes table with its unique key and return_token (1.3.1); '4': payments moved to
// coinsnap-core (Coinsnap_Bitcoin_Voting_Upgrade).
define('COINSNAP_BITCOIN_VOTING_DB_VERSION', '4');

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
    // Never lowers the version: a site already moved to coinsnap-core ('4') stays there.
    $version = (string) get_option('coinsnap_bitcoin_voting_db_version', '');
    if ($version === '' || version_compare($version, '3', '<')) {
        update_option('coinsnap_bitcoin_voting_db_version', '3', false);
    }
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
 * The steps up to database version '3' (the votes table, the settings names, the voter posts). Runs
 * on the first request after an update from a version before 1.3.1, and on activation (a plugin
 * replaced while it was inactive is upgraded there). The move to coinsnap-core ('4') follows on
 * plugins_loaded, see Coinsnap_Bitcoin_Voting_Upgrade: activation may run on another plugin's
 * older copy of the core, so nothing of the core is used there.
 */
function coinsnap_bitcoin_voting_upgrade(bool $activating = false){
    $dbVersion = get_option('coinsnap_bitcoin_voting_db_version');
    $current = (is_string($dbVersion) && $dbVersion !== '' && version_compare($dbVersion, '3', '>='));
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
    Coinsnap_Bitcoin_Voting_Upgrade::maybe_run();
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

    /**
     * Connect the webhook with the core's Registrar (not forced). Callers check capability and nonce (6.5).
     * A webhook of version 1.3.1 that still points to the old address is moved first; while that move is
     * pending the Registrar is not asked (it would create a second webhook), and the old address keeps
     * receiving with the saved secret.
     *
     * @param bool $now An administrator asked for it: try at once, even within the wait after a refusal.
     * @return array Registrar::ensure() result: ok, changed, reason, status.
     */
    public static function connect_webhook(bool $now = false): array {
        if (!coinsnap_bitcoin_voting_core_ok()) {
            return ['ok' => false, 'changed' => false, 'reason' => 'not available', 'status' => 0];
        }
        $core = coinsnap_bitcoin_voting_plugin_instance();
        $provider = Coinsnap_Bitcoin_Voting_Security::config()['provider'];
        if ($now) {
            delete_transient(Coinsnap_Bitcoin_Voting_Upgrade::MOVE_WAIT);
        }
        Coinsnap_Bitcoin_Voting_Upgrade::move_old_webhooks();
        if (Coinsnap_Bitcoin_Voting_Upgrade::move_pending($provider)) {
            // Not "connected": the provider still sends to the address of 1.3.1 (which keeps working) and refused the move.
            $why = Coinsnap_Bitcoin_Voting_Upgrade::move_error();
            return ['ok' => false, 'changed' => false, 'reason' => 'the webhook of the previous version could not be moved to the new address yet' . ($why !== '' ? ': ' . $why : ''), 'status' => 0];
        }
        if ($now) {
            delete_transient(\CoinsnapCore\Webhook\Registrar::backoff_key($core));
        }
        return \CoinsnapCore\Webhook\Registrar::ensure($core);
    }

    /** Why the webhook is not connected, in the provider's words ('' when unknown). Plain text, for administrators. */
    public static function webhook_error(): string {
        if (!coinsnap_bitcoin_voting_core_ok()) {
            return '';
        }
        if (Coinsnap_Bitcoin_Voting_Upgrade::move_pending(Coinsnap_Bitcoin_Voting_Security::config()['provider'])) {
            $why = Coinsnap_Bitcoin_Voting_Upgrade::move_error();
            if ($why !== '') {
                return $why;
            }
        }
        return \CoinsnapCore\Webhook\Registrar::last_error(coinsnap_bitcoin_voting_plugin_instance());
    }

    /** Admin action: check capability and nonce before any API call (6.5). */
    public function registerWebhookAction(){
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Forbidden', 'coinsnap-bitcoin-voting'), '', ['response' => 403]);
        }
        check_admin_referer('coinsnap_bitcoin_voting_register_webhook');
        $ok = !empty(self::connect_webhook(true)['ok']);
        wp_safe_redirect(add_query_arg('voting_webhook', $ok ? 'ok' : 'failed', admin_url('admin.php?page=coinsnap-bitcoin-voting')));
        exit;
    }

    /** Settings were saved through options.php (capability and nonce checked by WordPress). */
    public function credentialsAdded($option, $value){
        $this->credentialsChanged([], $value);
    }

    public function credentialsChanged($old, $new){
        if (self::$adoptingSettings || !current_user_can('manage_options') || !coinsnap_bitcoin_voting_core_ok()) {
            return;
        }
        $keys = ['payment_provider', 'coinsnap_store_id', 'coinsnap_api_key', 'btcpay_host', 'btcpay_store_id', 'btcpay_api_key', 'ngrok_url'];
        $old = (array) $old;
        $new = (array) $new;
        foreach ($keys as $k) {
            if (($old[$k] ?? '') !== ($new[$k] ?? '')) {
                $result = self::connect_webhook();
                if (empty($result['ok']) && function_exists('add_settings_error')) {
                    $reason = (string) ($result['reason'] ?? '');
                    if ($reason !== '' && $reason !== \CoinsnapCore\Webhook\Registrar::NOT_CONFIGURED) {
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
        /* translators: 1: Coinsnap or BTCPay Server, 2: the reason the provider gave, e.g. "Webhook URL must be a valid HTTPS URL." */
        return sprintf(__('%1$s answered: %2$s', 'coinsnap-bitcoin-voting'), $provider, $reason);
    }

    public function webhookNotice(){
        if (!current_user_can('manage_options')) {
            return;
        }
        if (!coinsnap_bitcoin_voting_core_ok()) {
            $running = function_exists('coinsnap_core_active') ? (string) coinsnap_core_active()['version'] : '';
            echo '<div class="notice notice-error"><p>' . esc_html(sprintf(
                /* translators: %s: version of the Coinsnap payment library that runs on the site */
                __('Bitcoin Voting takes no votes: the Coinsnap payment library running on this site (version %s) is too old. Another Coinsnap plugin loaded it first; update that plugin (see the notice naming it) or deactivate it.', 'coinsnap-bitcoin-voting'),
                $running !== '' ? $running : '?')) . '</p></div>';
            return;
        }
        $core = coinsnap_bitcoin_voting_plugin_instance();
        if (!Coinsnap_Bitcoin_Voting_Security::is_configured(Coinsnap_Bitcoin_Voting_Security::config()) || \CoinsnapCore\Webhook\Registrar::is_connected($core)) {
            return;
        }
        $url = wp_nonce_url(admin_url('admin-post.php?action=coinsnap_bitcoin_voting_register_webhook'), 'coinsnap_bitcoin_voting_register_webhook');
        // Why the last attempt failed, in the provider's own words (e.g. the site is not reachable over HTTPS).
        $reason = self::webhook_error();
        printf('<div class="notice notice-warning"><p>%s %s<a class="button" href="%s">%s</a></p></div>',
            esc_html__('Bitcoin Voting: votes are not counted until the webhook is connected.', 'coinsnap-bitcoin-voting'),
            $reason !== '' ? esc_html($this->webhookReasonText($reason)) . ' ' : '',
            esc_url($url),
            esc_html__('Connect webhook', 'coinsnap-bitcoin-voting'));
    }

    /**
     * "Re-register Webhook" on the settings page (shown with log level Debug): forced, a new webhook with a
     * new secret. Capability and nonce first (6.5).
     */
    public function reregisterWebhookAjax(){
        $nonce = (string) filter_input(INPUT_POST, 'apiNonce', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if (!current_user_can('manage_options') || !wp_verify_nonce($nonce, 'coinsnap-ajax-nonce')) {
            wp_send_json_error('Unauthorized', 403);
        }
        if (!coinsnap_bitcoin_voting_core_ok()) {
            wp_send_json_error(__('The Coinsnap payment library on this site is too old.', 'coinsnap-bitcoin-voting'));
        }
        $core = coinsnap_bitcoin_voting_plugin_instance();
        $provider = Coinsnap_Bitcoin_Voting_Security::config()['provider'];
        delete_transient(Coinsnap_Bitcoin_Voting_Upgrade::MOVE_WAIT);
        Coinsnap_Bitcoin_Voting_Upgrade::move_old_webhooks();
        if (Coinsnap_Bitcoin_Voting_Upgrade::move_pending($provider)) {
            wp_send_json_error(__('The webhook of the previous version could not be moved yet. Try again in an hour.', 'coinsnap-bitcoin-voting'));
        }
        $result = \CoinsnapCore\Webhook\Registrar::ensure($core, true);
        if (empty($result['ok'])) {
            $reason = (string) ($result['reason'] ?? '');
            // The page prints this as text.
            wp_send_json_error(__('Could not connect the webhook.', 'coinsnap-bitcoin-voting') . ($reason !== '' ? ' ' . $this->webhookReasonText($reason) : ''));
        }
        $record = get_option($core->webhook_key(), []);
        wp_send_json_success(['message' => __('Webhook connected.', 'coinsnap-bitcoin-voting'), 'id' => (string) (is_array($record) ? ($record[$provider]['id'] ?? '') : '')]);
    }

    /**
     * Connection status for the settings page and the poll edit screen (the poll's currency gives the
     * minimum shown). Capability and nonce first; every provider call inside a \Throwable catch (6.6).
     */
    public function coinsnapConnectionHandler(){
        if ( !current_user_can( 'manage_options' ) ) {
            wp_die('Unauthorized!', '', ['response' => 403]);
        }
        $_nonce = (string) filter_input(INPUT_POST,'apiNonce',FILTER_SANITIZE_FULL_SPECIAL_CHARS);
        if ( !wp_verify_nonce( $_nonce, 'coinsnap-ajax-nonce' ) ) {
            wp_die('Unauthorized!', '', ['response' => 401]);
        }
        if (!coinsnap_bitcoin_voting_core_ok()) {
            $this->sendJsonResponse([
                'result' => false,
                'message' => __('Coinsnap Bitcoin Voting: the Coinsnap payment library on this site is too old; no votes are taken.', 'coinsnap-bitcoin-voting'),
            ]);
        }

        $cfg = Coinsnap_Bitcoin_Voting_Security::config();
        $_provider = $cfg['provider'];
        // The poll being edited decides the currency of the "min order amount" hint; EUR on the settings page.
        $_post_id = absint(filter_input(INPUT_POST,'apiPost',FILTER_SANITIZE_NUMBER_INT));
        $currency = ($_post_id > 0) ? (string) get_post_meta($_post_id, '_coinsnap_bitcoin_voting_polls_currency', true) : '';
        if ($currency === '') {
            $currency = 'EUR';
        }

        try {
            if($_provider === 'btcpay'){
                $storePaymentMethods = \CoinsnapCore\Admin\AjaxHandlers::get_store_payment_methods($cfg['url'], $cfg['api_key'], $cfg['store_id']);

                if (($storePaymentMethods['code'] ?? 0) === 200) {
                    if(!empty($storePaymentMethods['result']['onchain']) && empty($storePaymentMethods['result']['lightning'])){
                        $checkInvoice = \CoinsnapCore\Util\ExchangeRates::check_payment_data(0.0, $currency, 'bitcoin', 'calculation');
                    }
                    elseif(!empty($storePaymentMethods['result']['lightning'])){
                        $checkInvoice = \CoinsnapCore\Util\ExchangeRates::check_payment_data(0.0, $currency, 'lightning', 'calculation');
                    }
                }
            }
            else {
                $checkInvoice = \CoinsnapCore\Util\ExchangeRates::check_payment_data(0.0, $currency, 'coinsnap', 'calculation');
            }
        }
        catch (\Throwable $e) {
            $this->sendJsonResponse([
                'result' => false,
                'message' => __('Coinsnap Bitcoin Voting: API connection is not established', 'coinsnap-bitcoin-voting')
            ]);
        }

        if(isset($checkInvoice) && !empty($checkInvoice['result'])){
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

        $response = ['result' => false,'message' => $_message_disconnected];

        try {
            $core = coinsnap_bitcoin_voting_plugin_instance();
            $this_store = \CoinsnapCore\Util\ProviderFactory::create($core, $_provider)->get_store();
            if (($this_store['code'] ?? 0) !== 200) {
                $this->sendJsonResponse($response);
            }
            // Report only; the webhook is connected by an administrator's action, not on page views.
            $hasWebhook = \CoinsnapCore\Webhook\Registrar::is_connected($core);
            $webhookText = $hasWebhook
                ? __('Webhook: connected', 'coinsnap-bitcoin-voting')
                : __('Webhook: not connected', 'coinsnap-bitcoin-voting');
            $webhookReason = $hasWebhook ? '' : self::webhook_error();
            if ($webhookReason !== '') {
                // The settings page's script inserts the message as HTML, so the reason is escaped here.
                $webhookText .= '. ' . esc_html($this->webhookReasonText($webhookReason));
            }
            $response = ['result' => $hasWebhook,'message' => $_message_connected.' ('.$connectionData.'). '.$webhookText];
        }
        catch (\Throwable $e) {
            $response['message'] =  __('Coinsnap Bitcoin Voting: API connection is not established', 'coinsnap-bitcoin-voting');
        }

        $this->sendJsonResponse($response);
    }

    public function sendJsonResponse(array $response): void {
        echo wp_json_encode($response);
        exit();
    }
    
    /**
     * AJAX: BTCPay "Generate API key". Capability first; the core checks the nonce, hands out a one-time
     * state for this server address and asks BTCPay for exactly the four store permissions. The address is
     * saved only by the callback, together with a key BTCPay confirmed for it (6.14).
     */
    public function btcpayApiUrlHandler(){
        if ( !current_user_can( 'manage_options' ) ) {
            wp_die('Unauthorized!', '', ['response' => 403]);
        }
        if (!coinsnap_bitcoin_voting_core_ok()) {
            wp_send_json_error('The Coinsnap payment library on this site is too old.');
        }
        \CoinsnapCore\Admin\AjaxHandlers::handle_btcpay_url(coinsnap_bitcoin_voting_plugin_instance());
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
}
new Coinsnap_Bitcoin_Voting();

// BTCPay posts the new API key to ?voting-btcpay-settings-callback (the endpoint name of 1.3.1). The
// core's handler accepts it only with the one-time state handed out to an administrator, reads the
// key's rights from BTCPay itself, saves server address, key and store together and connects the webhook.
add_action('plugins_loaded', function () {
    if (coinsnap_bitcoin_voting_core_ok()) {
        \CoinsnapCore\Auth\BTCPayAuthorizer::register_callback(coinsnap_bitcoin_voting_plugin_instance());
    }
});

// The core's callback connects the webhook with the Registrar, which does not know the address of
// 1.3.1: a webhook of 1.3.1 still to be moved is handed over first (only for a callback the core will
// accept: its one-time state exists), so the store ends with one webhook of this plugin.
add_action('template_redirect', function () {
    global $wp_query;
    if (!isset($wp_query->query_vars['voting-btcpay-settings-callback']) || !coinsnap_bitcoin_voting_core_ok()
        || !Coinsnap_Bitcoin_Voting_Upgrade::work_pending()) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the one-time state is the token; the core checks and uses it.
    $state = isset($_GET['state']) ? preg_replace('/[^A-Za-z0-9]/', '', (string) wp_unslash($_GET['state'])) : '';
    if ($state === '' || false === get_transient(\CoinsnapCore\Auth\BTCPayAuthorizer::state_key($state))) {
        return;
    }
    delete_transient(Coinsnap_Bitcoin_Voting_Upgrade::MOVE_WAIT);
    Coinsnap_Bitcoin_Voting_Upgrade::move_old_webhooks();
}, 1);
