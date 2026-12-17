<?php
/**
 * Uninstall removes what the plugin and coinsnap-core stored for it, and nothing of another plugin,
 * plain PHP (no WordPress, no network; see tests/wp-stubs.php):
 *   php tests/uninstall-test.php
 */
require __DIR__ . '/payment-helpers.php';
// phpcs:ignoreFile -- test.

global $wpdb;
pt_settings( 'coinsnap' );
pt_connect_webhooks();
$poll = pt_poll( array( 'amount' => '2100', 'currency' => 'SATS' ) );
$ids  = array();
foreach ( array( 1, 2 ) as $option ) {
	$ids[] = (string) pt_vote( array( 'poll_id' => $poll, 'option_id' => $option ) )->get_data()['id'];
}
$key = function ( string $id, string $option = 'coinsnap_bitcoin_voting_options' ): string {
	return 'coinsnap_core_inv_' . md5( $option . '|' . $id );
};
$index = 'coinsnap_core_inv_index_' . md5( 'coinsnap_bitcoin_voting_options' );
pt_ok( '(coinsnap-core recorded the amount of both invoices and indexed them)', false !== get_option( $key( $ids[0] ) ) && false !== get_option( $key( $ids[1] ) ) && is_array( get_option( $index ) ) );

// A record whose invoice is in the votes table but not in the index (written from the row for a vote of 1.3.1).
$wpdb->insert( $wpdb->prefix . 'voting_payments', array( 'payment_id' => 'oldInv131', 'poll_id' => (string) $poll, 'option_id' => 1, 'option_title' => 'A', 'amount' => 2100, 'currency' => 'SATS', 'donor_data' => '{}', 'return_token' => 'tok131', 'status' => 'pending' ) );
update_option( $key( 'oldInv131' ), array( 'amount' => '2100.00000000', 'currency' => 'SATS' ), false );
// Another Coinsnap plugin's data on the same site.
update_option( $key( $ids[0], 'coinsnap_bitcoin_donation_options' ), array( 'amount' => '5', 'currency' => 'EUR' ), false );
update_option( 'coinsnap_core_inv_index_' . md5( 'coinsnap_bitcoin_donation_options' ), array( $ids[0] => time() ), false );
update_option( 'coinsnap_webhook_secret', 'shared-by-others', false );
update_option( 'coinsnap_bitcoin_donation_webhook', array( 'coinsnap' => array( 'secret' => 'theirs' ) ), false );
foreach ( array( 'coinsnap_bitcoin_voting_webhook_move', 'coinsnap_bitcoin_voting_webhook_130', 'coinsnap_bitcoin_voting_webhook_move_error', 'coinsnap_bitcoin_voting_webhook_checked', 'coinsnap_bitcoin_voting_webhook_secrets', 'cbv_webhook' ) as $o ) {
	update_option( $o, array( 'x' => 1 ), false );
}
set_transient( 'coinsnap-bitcoin-voting_webhook_error', 'reason', 60 );
set_transient( 'coinsnap-bitcoin-voting_webhook_backoff', array( 'reason' => 'x' ), 60 );

define( 'WP_UNINSTALL_PLUGIN', 'coinsnap-bitcoin-voting/coinsnap-bitcoin-voting.php' );
require dirname( __DIR__ ) . '/uninstall.php';

pt_ok( 'the amount records of this plugin\'s invoices are gone, indexed or not', false === get_option( $key( $ids[0] ) ) && false === get_option( $key( $ids[1] ) ) && false === get_option( $key( 'oldInv131' ) ) && false === get_option( $index ) );
$left = array();
foreach ( array( 'coinsnap_bitcoin_voting_options', 'coinsnap_bitcoin_voting_webhook', 'coinsnap_bitcoin_voting_webhook_secrets', 'coinsnap_bitcoin_voting_webhook_move', 'coinsnap_bitcoin_voting_webhook_130', 'coinsnap_bitcoin_voting_webhook_move_error', 'coinsnap_bitcoin_voting_webhook_checked', 'coinsnap_bitcoin_voting_db_version', 'coinsnap_bitcoin_voting_security_upgraded_at', 'cbv_webhook' ) as $o ) {
	if ( false !== get_option( $o ) ) {
		$left[] = $o;
	}
}
pt_ok( 'the settings (with the API keys), the webhook record (with the secrets) and the upgrade notes are gone', array() === $left, implode( ', ', $left ) );
pt_ok( 'coinsnap-core\'s transients of this plugin and the daily clean-up are gone', false === get_transient( 'coinsnap-bitcoin-voting_webhook_error' ) && false === get_transient( 'coinsnap-bitcoin-voting_webhook_backoff' ) && false === wp_next_scheduled( 'coinsnap_bitcoin_voting_purge' ) );
pt_ok( 'the votes table is gone', null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'voting_payments' ) ) );
pt_ok( 'another Coinsnap plugin\'s amount record, index, webhook record and the shared secret are untouched',
	false !== get_option( $key( $ids[0], 'coinsnap_bitcoin_donation_options' ) ) && false !== get_option( 'coinsnap_core_inv_index_' . md5( 'coinsnap_bitcoin_donation_options' ) )
	&& 'shared-by-others' === get_option( 'coinsnap_webhook_secret' ) && false !== get_option( 'coinsnap_bitcoin_donation_webhook' ) );

pt_done();
