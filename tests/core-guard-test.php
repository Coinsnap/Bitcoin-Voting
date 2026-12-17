<?php
/**
 * Another Coinsnap plugin on the site loaded an old copy of coinsnap-core first (only one copy runs per
 * site), plain PHP (no WordPress, no network; see tests/wp-stubs.php):
 *   php tests/core-guard-test.php
 *
 * The plugin then takes no payment and counts no vote on its own account: no invoice is created, every
 * webhook is answered 503 so the provider sends it again once the site is fixed, nothing stored is changed,
 * and administrators are told.
 */
$GLOBALS['stub_no_boot']     = true;
$GLOBALS['stub_legacy_core'] = true;
require __DIR__ . '/payment-helpers.php';
// phpcs:ignoreFile -- test.

function cg_provider_calls(): int {
	$n = 0;
	foreach ( $GLOBALS['pt_requests'] as $r ) {
		if ( in_array( $r['host'], array( 'app.coinsnap.io', 'btcpay.pt.test' ), true ) ) {
			++$n;
		}
	}
	return $n;
}

// A connected 1.3.1 site.
pt_settings( 'coinsnap' );
$secrets = array( 'coinsnap:' . PT_CS_STORE => array( 'secret' => PT_CS_SECRET, 'webhook_id' => 'whOldCS' ) );
update_option( 'coinsnap_bitcoin_voting_db_version', '3', false );
update_option( 'coinsnap_bitcoin_voting_webhook_secrets', $secrets, false );
stub_boot();

pt_ok( 'the running core is the old copy and the plugin does not use it', '1.0.0' === coinsnap_core_active()['version'] && ! coinsnap_bitcoin_voting_core_ok() );
pt_ok( 'the upgrade waits: version 3, the secrets of 1.3.1 untouched, nothing written for coinsnap-core',
	'3' === get_option( 'coinsnap_bitcoin_voting_db_version' ) && $secrets === get_option( 'coinsnap_bitcoin_voting_webhook_secrets' ) && false === get_option( 'coinsnap_bitcoin_voting_webhook' ) );
pt_ok( 'the daily clean-up is not scheduled', false === wp_next_scheduled( 'coinsnap_bitcoin_voting_purge' ) );

$poll = pt_poll( array( 'amount' => '2100', 'currency' => 'SATS' ) );
$GLOBALS['pt_requests'] = array();
$r = pt_vote( array( 'poll_id' => $poll, 'option_id' => 1 ) );
pt_ok( 'starting a vote: 503 with the general text, no invoice is created', 503 === $r->get_status() && 0 === cg_provider_calls() && ! pt_has_secret( wp_json_encode( $r->get_data() ) ), 'status ' . $r->get_status() );

// A vote that was started before the other plugin was activated.
global $wpdb;
$wpdb->insert( $wpdb->prefix . 'voting_payments', array( 'payment_id' => 'ptInvOld1C', 'poll_id' => (string) $poll, 'option_id' => 1, 'option_title' => 'A', 'amount' => 2100, 'currency' => 'SATS', 'donor_data' => '{"public_donor":0,"donor":[]}', 'return_token' => 'tokOld1', 'status' => 'pending' ) );
$GLOBALS['pt_invoices']['ptInvOld1C'] = array( 'id' => 'ptInvOld1C', 'status' => 'Settled', 'amount' => 2100, 'invoiceAmount' => 2100, 'currency' => 'SATS', 'metadata' => array( 'pollId' => (string) $poll ) );
foreach ( array( '/coinsnap-bitcoin-voting/v1/webhook', '/coinsnap-bitcoin-voting/v1/webhook/coinsnap' ) as $route ) {
	$r = pt_webhook( 'coinsnap', 'ptInvOld1C', 'Settled', true, 0, $route );
	pt_ok( "a correctly signed webhook at $route: 503 (the provider sends it again), not counted, the provider is not asked", 503 === $r->get_status() && 'pending' === pt_row( 'ptInvOld1C' )['status'] && 0 === cg_provider_calls(), 'status ' . $r->get_status() );
	$r = pt_webhook( 'coinsnap', 'ptInvOld1C', 'Settled', false, 0, $route );
	pt_ok( "an unsigned webhook at $route: not accepted either", $r->get_status() >= 400 && 'pending' === pt_row( 'ptInvOld1C' )['status'] );
}
$r = rest_do_request( new WP_REST_Request( 'GET', '/voting/v1/check-payment-status/ptInvOld1C' ) );
pt_ok( 'the payment status check does not count it and does not ask the provider', 'pending' === pt_row( 'ptInvOld1C' )['status'] && 0 === cg_provider_calls() );
pt_ok( 'the results stay readable', 0 === pt_votes( $poll ) );

// Administrators.
$GLOBALS['stub_user']     = 1;
$GLOBALS['stub_is_admin'] = true;
$GLOBALS['pagenow']       = 'index.php';
do_action( 'admin_init' );
ob_start();
do_action( 'admin_notices' );
$notice = (string) ob_get_clean();
pt_ok( 'an admin page calls no provider and changes nothing stored', 0 === cg_provider_calls() && $secrets === get_option( 'coinsnap_bitcoin_voting_webhook_secrets' ) );
pt_ok( 'administrators are told that no votes are taken and why', false !== strpos( $notice, 'takes no votes' ) && false !== strpos( $notice, '1.0.0' ) && ! pt_has_secret( $notice ), $notice );
$result = Coinsnap_Bitcoin_Voting::connect_webhook( true );
pt_ok( '"Connect webhook" reports failure without a call', false === $result['ok'] && 0 === cg_provider_calls() );
$price = Coinsnap_Bitcoin_Voting_Security::poll_price( pt_poll( array( 'amount' => '1', 'currency' => 'EUR' ), 'Euro poll' ), Coinsnap_Bitcoin_Voting_Security::config() );
pt_ok( 'the price of a vote in euro is not calculated (no request for rates)', false === $price['result'] && array() === $GLOBALS['pt_requests'] && '' !== Coinsnap_Bitcoin_Voting_Security::price_error_message( $price, 'EUR' ) );

pt_ok( 'no request went anywhere', empty( $GLOBALS['stub_unhandled_http'] ) );
pt_done();
