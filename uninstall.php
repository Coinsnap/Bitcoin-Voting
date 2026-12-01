<?php
if (!defined('ABSPATH')){ exit; }
if (!defined('WP_UNINSTALL_PLUGIN')) { exit; }

// Remove only what this plugin created. Never touch a name another Coinsnap
// plugin may use, such as the shared coinsnap_webhook_secret (6.4).
global $wpdb;
$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'voting_payments'));

// The Payment Confirmation page the plugin created is removed if it still holds only the shortcode.
$coinsnap_bitcoin_voting_page = (int) get_option('cbv_confirmation_page_id');
if ($coinsnap_bitcoin_voting_page > 0
    && trim((string) get_post_field('post_content', $coinsnap_bitcoin_voting_page, 'raw')) === '[coinsnap_bitcoin_voting_confirmation]') {
    wp_delete_post($coinsnap_bitcoin_voting_page, true);
}

foreach ([
    'coinsnap_bitcoin_voting_options',
    'coinsnap_bitcoin_voting_webhook_secrets',
    'coinsnap_bitcoin_voting_db_version',
    'coinsnap_bitcoin_voting_security_upgraded_at',
    'coinsnap_bitcoin_voting_rates_last_good',
    'cbv_webhook',              // webhook data of version 1.3.0
    'cbv_confirmation_page_id',
] as $coinsnap_bitcoin_voting_option) {
    delete_option($coinsnap_bitcoin_voting_option);
}
delete_transient('coinsnap_bitcoin_voting_btcpay_state');
delete_transient('coinsnap_bitcoin_voting_rates');
delete_transient('coinsnap_bitcoin_voting_webhook_error');

// Short-lived transients with this plugin's own prefix (status-check throttle, log limiter).
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
    $wpdb->esc_like('_transient_coinsnap_bitcoin_voting_') . '%',
    $wpdb->esc_like('_transient_timeout_coinsnap_bitcoin_voting_') . '%'
));
