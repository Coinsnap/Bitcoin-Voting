<?php
if (!defined('ABSPATH')){ exit; }

require_once plugin_dir_path(__FILE__) . 'class-coinsnap-bitcoin-voting-list.php';

/**
 * Admin menu and settings page.
 *
 * The page is the card-based settings page of the shared Coinsnap core, as in version 1.3.0. It
 * stores the provider as "payment_provider" and the BTCPay Server address as "btcpay_host". This
 * class adds the menu and the webhook status. The rules for saved settings are the core's (a BTCPay
 * key belongs to one server and one store; keys the form did not send keep their values).
 */
class Coinsnap_Bitcoin_Voting_Settings {

    const OPTIONS = 'coinsnap_bitcoin_voting_options';

    private $donation_list;

    public function __construct(){
        $this->donation_list = new Coinsnap_Bitcoin_Voting_Donation_List();

        add_action('admin_menu', [$this, 'coinsnap_bitcoin_voting_add_admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_notices', [$this, 'setup_notice']);
    }

    public function coinsnap_bitcoin_voting_add_admin_menu(){
        // Menu icon, source in assets/images/menu-icon.svg. WordPress recolours a menu icon by rewriting
        // double-quoted fill attributes only, so the outline sits in a mask and the painted rect takes the colour.
        $menu_icon = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyMCIgaGVpZ2h0PSIyMCIgdmlld0JveD0iMCAwIDI0IDI0Ij48bWFzayBpZD0ibSI+PGcgZmlsbD0nbm9uZScgc3Ryb2tlPScjZmZmJyBzdHJva2Utd2lkdGg9JzEuOScgc3Ryb2tlLWxpbmVjYXA9J3JvdW5kJyBzdHJva2UtbGluZWpvaW49J3JvdW5kJz48cGF0aCBkPSJNNCAxM2gxNmwxIDdIM3pNOCAxM2wtMi00IDktNiA0IDYtNSA0TTEwIDhsMiAxIDMtM004IDE2aDgiLz48L2c+PC9tYXNrPjxyZWN0IHdpZHRoPSIyNCIgaGVpZ2h0PSIyNCIgZmlsbD0iI2E3YWFhZCIgbWFzaz0idXJsKCNtKSIvPjwvc3ZnPg==';
        add_menu_page(
            'Coinsnap Voting',
            'Coinsnap Voting',
            'manage_options',
            'coinsnap-bitcoin-voting',
            [$this, 'render_settings_page'],
            $menu_icon,
            100.07 // One block for all Coinsnap plugins: Paywall .01, Donation .02, Invoice Form .03, Crowdfunding .04, Booking Form .05, Pay-per-comment .06, Voting .07.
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
            $this->maybe_check_webhook_once();
        }
    }

    /**
     * On an administrator's admin page (not AJAX, not admin-post), after the update to coinsnap-core: the webhook
     * of the previous version is moved to the new address (one PUT, its secret kept), then, once, the core's
     * Registrar lists the provider's webhooks and keeps ours (no write) or connects it when the provider has none
     * of ours. Never on a visitor's request (guide 6.15: no registration on every page view); a move the provider
     * refused or could not answer is tried again at most once an hour.
     */
    private function maybe_check_webhook_once(): void {
        global $pagenow;
        if (wp_doing_ajax() || 'admin-post.php' === $pagenow || !current_user_can('manage_options')) {
            return;
        }
        $cfg = Coinsnap_Bitcoin_Voting_Security::config();
        if (!Coinsnap_Bitcoin_Voting_Security::is_configured($cfg)) {
            return;
        }
        Coinsnap_Bitcoin_Voting_Upgrade::move_old_webhooks();
        if (get_option(Coinsnap_Bitcoin_Voting_Upgrade::CHECKED_OPTION) || Coinsnap_Bitcoin_Voting_Upgrade::move_pending($cfg['provider'])) {
            return;
        }
        update_option(Coinsnap_Bitcoin_Voting_Upgrade::CHECKED_OPTION, '1', false);
        \CoinsnapCore\Webhook\Registrar::ensure(coinsnap_bitcoin_voting_plugin_instance());
    }

    /** "Payment gateway is not configured", for administrators, until a store is connected. */
    public function setup_notice(){
        if (current_user_can('manage_options') && coinsnap_bitcoin_voting_core_ok()) {
            \CoinsnapCore\Admin\SettingsPage::maybe_show_setup_notice(coinsnap_bitcoin_voting_plugin_instance());
        }
    }

    /** Shown instead of a core page when another plugin loaded a copy of the core that is too old (see coinsnap_bitcoin_voting_core_ok()). */
    private function old_core_notice(){
        echo '<div class="wrap"><h1>Coinsnap Bitcoin Voting</h1><div class="notice notice-error inline"><p>'
            . esc_html__('Another Coinsnap plugin on this site loaded an older version of the shared Coinsnap library. This page is not shown with it, and no votes are taken until it is updated. Update all Coinsnap plugins, then reload this page. The saved settings are kept.', 'coinsnap-bitcoin-voting')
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
        // The core's own messages about a save (e.g. a BTCPay API key it refused).
        settings_errors(self::OPTIONS);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
        $voting_webhook = isset($_GET['voting_webhook']) ? sanitize_key(wp_unslash($_GET['voting_webhook'])) : '';
        if ($voting_webhook === 'ok') {
            echo '<div class="notice notice-success"><p>' . esc_html__('Webhook connected.', 'coinsnap-bitcoin-voting') . '</p></div>';
        } elseif ($voting_webhook === 'failed') {
            $reason = Coinsnap_Bitcoin_Voting::webhook_error();
            echo '<div class="notice notice-error"><p>' . esc_html__('Could not connect the webhook. Check the store ID and API key.', 'coinsnap-bitcoin-voting');
            if ($reason !== '') {
                $provider = (Coinsnap_Bitcoin_Voting_Security::config()['provider'] === 'btcpay') ? 'BTCPay Server' : 'Coinsnap';
                /* translators: 1: Coinsnap or BTCPay Server, 2: the reason the provider gave, e.g. "Webhook URL must be a valid HTTPS URL." */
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
}
new Coinsnap_Bitcoin_Voting_Settings();
