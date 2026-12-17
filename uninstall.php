<?php
if (!defined('ABSPATH')){ exit; }
if (!defined('WP_UNINSTALL_PLUGIN')) { exit; }

// Remove only what this plugin created. Never touch a name another Coinsnap
// plugin may use, such as the shared coinsnap_webhook_secret (6.4).
global $wpdb;

// coinsnap-core's amount records of this plugin's invoices (one option per invoice, named after this
// plugin's settings option, so no other plugin's record is touched), their index and the clean-up cursor.
// Deleted by name: uninstall runs on whatever copy of the core the site runs, possibly none of ours.
$coinsnap_bitcoin_voting_table = $wpdb->prefix . 'voting_payments';
$coinsnap_bitcoin_voting_index = get_option('coinsnap_core_inv_index_' . md5('coinsnap_bitcoin_voting_options'), []);
$coinsnap_bitcoin_voting_ids = is_array($coinsnap_bitcoin_voting_index) ? array_map('strval', array_keys($coinsnap_bitcoin_voting_index)) : [];
if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $coinsnap_bitcoin_voting_table)) === $coinsnap_bitcoin_voting_table) {
    $coinsnap_bitcoin_voting_ids = array_merge($coinsnap_bitcoin_voting_ids, (array) $wpdb->get_col($wpdb->prepare('SELECT payment_id FROM %i', $coinsnap_bitcoin_voting_table)));
}
foreach (array_unique($coinsnap_bitcoin_voting_ids) as $coinsnap_bitcoin_voting_id) {
    delete_option('coinsnap_core_inv_' . md5('coinsnap_bitcoin_voting_options|' . $coinsnap_bitcoin_voting_id));
}
delete_option('coinsnap_core_inv_index_' . md5('coinsnap_bitcoin_voting_options'));
delete_option('coinsnap_core_inv_legacy_' . md5('coinsnap_bitcoin_voting_options'));

$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $coinsnap_bitcoin_voting_table));

// The Payment Confirmation page the plugin created is removed if it still holds only the shortcode.
$coinsnap_bitcoin_voting_page = (int) get_option('cbv_confirmation_page_id');
if ($coinsnap_bitcoin_voting_page > 0
    && trim((string) get_post_field('post_content', $coinsnap_bitcoin_voting_page, 'raw')) === '[coinsnap_bitcoin_voting_confirmation]') {
    wp_delete_post($coinsnap_bitcoin_voting_page, true);
}

foreach ([
    'coinsnap_bitcoin_voting_options',
    'coinsnap_bitcoin_voting_webhook_secrets', // version 1.3.1
    'coinsnap_bitcoin_voting_webhook',         // coinsnap-core's webhook record
    'coinsnap_bitcoin_voting_webhook_move',
    'coinsnap_bitcoin_voting_webhook_130',
    'coinsnap_bitcoin_voting_webhook_move_error',
    'coinsnap_bitcoin_voting_webhook_checked',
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
// coinsnap-core's transients of this plugin (named after its menu slug).
delete_transient('coinsnap-bitcoin-voting_webhook_error');
delete_transient('coinsnap-bitcoin-voting_webhook_backoff');
delete_transient('coinsnap-bitcoin-voting_inv_purged');

wp_clear_scheduled_hook('coinsnap_bitcoin_voting_purge');

// Short-lived transients with this plugin's own prefix (status-check throttle, the wait after a refused webhook move).
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
    $wpdb->esc_like('_transient_coinsnap_bitcoin_voting_') . '%',
    $wpdb->esc_like('_transient_timeout_coinsnap_bitcoin_voting_') . '%'
));
