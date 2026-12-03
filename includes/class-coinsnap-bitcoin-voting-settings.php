<?php
if (!defined('ABSPATH')){ exit; }

require_once plugin_dir_path(__FILE__) . 'class-coinsnap-bitcoin-voting-list.php';

/**
 * Admin menu and settings page.
 *
 * The page is the card-based settings page of the shared Coinsnap core, as in version 1.3.0. It
 * stores the provider as "payment_provider" and the BTCPay Server address as "btcpay_host". This
 * class adds the menu, the webhook status and the rules the core's form does not have.
 */
class Coinsnap_Bitcoin_Voting_Settings {

    const OPTIONS = 'coinsnap_bitcoin_voting_options';

    private $donation_list;

    public function __construct(){
        $this->donation_list = new Coinsnap_Bitcoin_Voting_Donation_List();

        add_action('admin_menu', [$this, 'coinsnap_bitcoin_voting_add_admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_notices', [$this, 'setup_notice']);
        add_filter('pre_update_option_' . self::OPTIONS, [$this, 'check_saved_settings'], 10, 2);
    }

    public function coinsnap_bitcoin_voting_add_admin_menu(){
        add_menu_page(
            'Coinsnap Bitcoin Voting',
            'Coinsnap Bitcoin Voting',
            'manage_options',
            'coinsnap-bitcoin-voting',
            [$this, 'render_settings_page'],
            plugin_dir_url(dirname(__FILE__)) . 'assets/images/bitcoin.svg',
            100
        );
        add_submenu_page(
            'coinsnap-bitcoin-voting',
            'Settings',
            'Settings',
            'manage_options',
            'coinsnap-bitcoin-voting',
            [$this, 'render_settings_page']
        );

        add_submenu_page(
            'coinsnap-bitcoin-voting',
            'Transactions',
            'Transactions',
            'manage_options',
            'coinsnap-bitcoin-voting-donation-list',
            [$this->donation_list, 'render_donations_page']
        );

        add_submenu_page(
            'coinsnap-bitcoin-voting',
            'Polls',
            'Polls',
            'manage_options',
            'edit.php?post_type=coinsnap-polls'
        );

        add_submenu_page(
            'coinsnap-bitcoin-voting',
            'Donor Information',
            'Donor Information',
            'manage_options',
            'edit.php?post_type=coinsnap-pds'
        );

        add_submenu_page(
            'coinsnap-bitcoin-voting',
            'Logs',
            'Logs',
            'manage_options',
            'coinsnap-bitcoin-voting-logs',
            [$this, 'render_logs_page']
        );

        // The address the shared core links to ("configure your settings", "Log Settings"), as in
        // version 1.3.0. Not in the menu; it sends the browser to the settings page before any output.
        $redirect = function () {
            wp_safe_redirect(admin_url('admin.php?page=coinsnap-bitcoin-voting'));
            exit;
        };
        $hook = add_submenu_page('', 'Settings', 'Settings', 'manage_options', 'coinsnap-bitcoin-voting-settings', $redirect);
        if ($hook) {
            add_action('load-' . $hook, $redirect);
        }
    }

    public function register_settings(){
        if (coinsnap_bitcoin_voting_core_ok()) {
            \CoinsnapCore\Admin\SettingsPage::register_for(coinsnap_bitcoin_voting_plugin_instance());
        }
    }

    /** "Payment gateway is not configured", for administrators, until a store is connected. */
    public function setup_notice(){
        if (current_user_can('manage_options') && coinsnap_bitcoin_voting_core_ok()) {
            \CoinsnapCore\Admin\SettingsPage::maybe_show_setup_notice(coinsnap_bitcoin_voting_plugin_instance());
        }
    }

    /** Shown instead of a core page when another plugin runs a copy of the core older than 1.1.0 (no vote invoice is created then). */
    private function old_core_notice(){
        echo '<div class="wrap"><h1>Coinsnap Bitcoin Voting</h1><div class="notice notice-error inline"><p>'
            . esc_html__('Another Coinsnap plugin on this site loaded an older version of the shared Coinsnap library, which would show the saved API keys on this page. Update all Coinsnap plugins, then reload this page. Until then no vote can be paid.', 'coinsnap-bitcoin-voting')
            . '</p></div></div>';
    }

    public function render_settings_page(){
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Insufficient permissions.', 'coinsnap-bitcoin-voting'));
        }
        if (!coinsnap_bitcoin_voting_core_ok()) {
            $this->old_core_notice();
            return;
        }

        settings_errors('coinsnap_bitcoin_voting_settings');

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
        $voting_webhook = isset($_GET['voting_webhook']) ? sanitize_key(wp_unslash($_GET['voting_webhook'])) : '';
        if ($voting_webhook === 'ok') {
            echo '<div class="notice notice-success"><p>' . esc_html__('Webhook connected.', 'coinsnap-bitcoin-voting') . '</p></div>';
        } elseif ($voting_webhook === 'failed') {
            $reason = Coinsnap_Bitcoin_Voting_Security::webhook_error();
            echo '<div class="notice notice-error"><p>' . esc_html__('Could not connect the webhook. Check the store ID and API key.', 'coinsnap-bitcoin-voting');
            if ($reason !== '') {
                $provider = (Coinsnap_Bitcoin_Voting_Security::config()['provider'] === 'btcpay') ? 'BTCPay Server' : 'Coinsnap';
                /* translators: 1: Coinsnap or BTCPay Server, 2: the reason the provider gave, e.g. "HTTP 400: Webhook URL must be a valid HTTPS URL." */
                echo ' ' . esc_html(sprintf(__('%1$s answered: %2$s', 'coinsnap-bitcoin-voting'), $provider, $reason));
            }
            echo '</p></div>';
        }

        // The webhook secret is never shown: only whether a webhook is connected, and a button for a new one.
        $cfg = Coinsnap_Bitcoin_Voting_Security::config();
        if (Coinsnap_Bitcoin_Voting_Security::is_configured($cfg)) {
            $url = wp_nonce_url(admin_url('admin-post.php?action=coinsnap_bitcoin_voting_register_webhook'), 'coinsnap_bitcoin_voting_register_webhook');
            echo '<div class="notice notice-info inline coinsnap-bitcoin-voting-webhook-status"><p><span class="coinsnapConnectionStatus"></span> <a class="button" href="' . esc_url($url) . '">'
                . esc_html__('Check and connect webhook', 'coinsnap-bitcoin-voting') . '</a></p></div>';
        }

        \CoinsnapCore\Admin\SettingsPage::render_page_for(coinsnap_bitcoin_voting_plugin_instance());
    }

    public function render_logs_page(){
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Insufficient permissions.', 'coinsnap-bitcoin-voting'));
        }
        if (!coinsnap_bitcoin_voting_core_ok()) {
            $this->old_core_notice();
            return;
        }
        \CoinsnapCore\Admin\LogsPage::render_page_for(coinsnap_bitcoin_voting_plugin_instance(), Coinsnap_Bitcoin_Voting_Security::logger());
    }

    /**
     * Runs for every write of the settings, after the core's own sanitizing:
     * - A BTCPay key belongs to one server: a new server address without a new key drops the key (6.14).
     * - A pasted BTCPay key is accepted only if BTCPay says it is limited to the configured store.
     * - The ngrok address (local sites) is kept when the form did not send it.
     */
    public function check_saved_settings($new, $old){
        if (!is_array($new) || Coinsnap_Bitcoin_Voting::$adoptingSettings) {
            return $new;
        }
        $old = is_array($old) ? $old : [];

        if (!array_key_exists('ngrok_url', $new) && isset($old['ngrok_url'])) {
            $new['ngrok_url'] = $old['ngrok_url'];
        }

        $oldUrl = rtrim((string) ($old['btcpay_host'] ?? ''), '/');
        $newUrl = rtrim((string) ($new['btcpay_host'] ?? ''), '/');
        $oldKey = (string) ($old['btcpay_api_key'] ?? '');
        $newKey = (string) ($new['btcpay_api_key'] ?? '');

        if ($newUrl !== $oldUrl && $newKey === $oldKey) {
            $new['btcpay_api_key'] = '';
            $newKey = '';
        }

        if ($newKey !== '' && $newKey !== $oldKey) {
            $permissions = Coinsnap_Bitcoin_Voting_Security::btcpay_key_permissions($newUrl, $newKey);
            if ($permissions === null || !Coinsnap_Bitcoin_Voting_Security::btcpay_key_is_acceptable($permissions, (string) ($new['btcpay_store_id'] ?? ''))) {
                if (function_exists('add_settings_error')) {
                    add_settings_error('coinsnap_bitcoin_voting_settings', 'btcpay_key_refused',
                        __('This BTCPay API key was refused. Use a key limited to this one store, with only the permissions the plugin needs.', 'coinsnap-bitcoin-voting'), 'error');
                }
                $new['btcpay_api_key'] = ($newUrl === $oldUrl) ? $oldKey : '';
            }
        }

        return $new;
    }
}
new Coinsnap_Bitcoin_Voting_Settings();
