<?php
/**
 * The administrator's actions around the connection, plain PHP (no WordPress, no network; see
 * tests/wp-stubs.php):
 *   php tests/admin-handlers-test.php
 *
 *  - "Connect webhook", saving the settings and BTCPay's "Generate API key" return connect exactly one
 *    webhook through coinsnap-core's Registrar, for the event the plugin acts on, at the address the
 *    plugin serves;
 *  - none of it works for a visitor or a subscriber, or without the nonce;
 *  - a refusal is shown in the provider's words, without a key or a secret;
 *  - the daily clean-up of coinsnap-core's amount records is scheduled, and removed on deactivation.
 * Not covered here (they read the request with filter_input(), which plain PHP can't fill): the AJAX
 * handlers with a valid nonce; see tests/webhook-register-test.php and tests/settings-test.php (wp eval-file).
 */
require __DIR__ . '/payment-helpers.php';
// phpcs:ignoreFile -- test.

const AH_NEW_CS  = 'https://vote.test/wp-json/coinsnap-bitcoin-voting/v1/webhook/coinsnap';
const AH_NEW_BTC = 'https://vote.test/wp-json/coinsnap-bitcoin-voting/v1/webhook/btcpay';

/** Run a hook and return how it ended: array( kind, data ) of the Stub_Exit, or null, plus what it printed. */
function ah_run( string $hook ): array {
	ob_start();
	$exit = null;
	try {
		do_action( $hook );
	} catch ( Stub_Exit $e ) {
		$exit = $e;
	}
	return array( $exit, (string) ob_get_clean() );
}
function ah_exit_data( $exit ) {
	foreach ( array( 'data', 'payload', 'value' ) as $prop ) {
		if ( is_object( $exit ) && property_exists( $exit, $prop ) ) {
			return $exit->$prop;
		}
	}
	return null;
}
function ah_provider_calls(): int {
	$n = 0;
	foreach ( $GLOBALS['pt_requests'] as $r ) {
		if ( in_array( $r['host'], array( 'app.coinsnap.io', 'btcpay.pt.test' ), true ) ) {
			++$n;
		}
	}
	return $n;
}
function ah_clear(): void {
	$GLOBALS['pt_requests'] = array();
	$_REQUEST               = array();
	$_GET                   = array();
	$_POST                  = array();
}
$seen = ''; // everything shown to anyone in this test

pt_ok( 'the plugin is at database version 4 on a new site and nothing waits to be moved', '4' === get_option( 'coinsnap_bitcoin_voting_db_version' ) && ! Coinsnap_Bitcoin_Voting_Upgrade::work_pending() );
pt_ok( 'the daily clean-up of amount records is scheduled', false !== wp_next_scheduled( 'coinsnap_bitcoin_voting_purge' ) );

// The settings arrive on the site without an administrator in the request (e.g. an import): nothing is connected.
$GLOBALS['stub_user'] = 0;
ah_clear();
pt_settings( 'coinsnap' );
pt_ok( 'settings written outside an administrator\'s request connect nothing', 0 === ah_provider_calls() && array() === $GLOBALS['pt_webhooks']['coinsnap'] );
// Without the first-admin-page check, so each action below is seen on its own. The admin page registers the
// core's rules for saved settings, as on every admin request.
update_option( 'coinsnap_bitcoin_voting_webhook_checked', '1', false );
$GLOBALS['stub_user'] = 1;
do_action( 'admin_init' );
pt_ok( 'an admin page after the first one calls no provider', 0 === ah_provider_calls() );

/* "Connect webhook" (admin-post) ------------------------------------------------------------------------- */
$action = 'admin_post_coinsnap_bitcoin_voting_register_webhook';
foreach ( array( 0 => 'a visitor', 2 => 'a subscriber' ) as $user => $who ) {
	$GLOBALS['stub_user'] = $user;
	ah_clear();
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'coinsnap_bitcoin_voting_register_webhook' );
	list( $exit, $out )   = ah_run( $action );
	$seen                .= $out . wp_json_encode( ah_exit_data( $exit ) );
	pt_ok( "\"Connect webhook\" by $who: refused, no call to the provider", $exit instanceof Stub_Exit && 0 === ah_provider_calls() && array() === $GLOBALS['pt_webhooks']['coinsnap'] );
}
$GLOBALS['stub_user'] = 1;
ah_clear();
list( $exit ) = ah_run( $action );
pt_ok( '"Connect webhook" by an administrator without the nonce: refused, no call to the provider', $exit instanceof Stub_Exit && 0 === ah_provider_calls() );

ah_clear();
$_REQUEST['_wpnonce'] = wp_create_nonce( 'coinsnap_bitcoin_voting_register_webhook' );
list( $exit )         = ah_run( $action );
$where                = (string) wp_json_encode( ah_exit_data( $exit ) );
$hooks                = array_values( $GLOBALS['pt_webhooks']['coinsnap'] );
$record               = get_option( 'coinsnap_bitcoin_voting_webhook', array() );
pt_ok( '"Connect webhook" by an administrator: back to the settings page with "connected"', false !== strpos( $where, 'voting_webhook=ok' ) && false !== strpos( $where, 'page=coinsnap-bitcoin-voting' ), $where );
pt_ok( '... one webhook at the provider, at the address the plugin serves, for Settled only', 1 === count( $hooks ) && AH_NEW_CS === $hooks[0]['url'] && array( 'Settled' ) === $hooks[0]['events'], wp_json_encode( $hooks ) );
pt_ok( '... and the site verifies with that webhook\'s secret, bound to the store', $hooks[0]['secret'] === ( $record['coinsnap']['secret'] ?? null ) && PT_CS_STORE === ( $record['coinsnap']['store_id'] ?? null ) );
pt_ok( '... the secret is not in the redirect', false === strpos( $where, (string) $hooks[0]['secret'] ) );

ah_clear();
$_REQUEST['_wpnonce'] = wp_create_nonce( 'coinsnap_bitcoin_voting_register_webhook' );
ah_run( $action );
pt_ok( 'pressed again: still one webhook, the same secret', 1 === count( $GLOBALS['pt_webhooks']['coinsnap'] ) && $record === get_option( 'coinsnap_bitcoin_voting_webhook' ) );

// A vote through that webhook, signed with the secret the provider got.
$poll = pt_poll( array( 'amount' => '2100', 'currency' => 'SATS' ) );
$GLOBALS['stub_user'] = 0;
$id = (string) pt_vote( array( 'poll_id' => $poll, 'option_id' => 1 ) )->get_data()['id'];
pt_settle( $id );
pt_ok( 'a payment signed with the connected webhook\'s secret counts', 200 === pt_webhook( 'coinsnap', $id, 'Settled', (string) $hooks[0]['secret'], 0, '/coinsnap-bitcoin-voting/v1/webhook/coinsnap' )->get_status() && 1 === pt_votes( $poll ) );

/* The provider refuses ------------------------------------------------------------------------------------ */
$GLOBALS['stub_user'] = 1;
delete_option( 'coinsnap_bitcoin_voting_webhook' );
$GLOBALS['pt_webhooks']['coinsnap'] = array();
$GLOBALS['pt_webhooks_fail']        = array( 422, array( 'message' => 'Webhook URL must be a valid <b>HTTPS</b> URL.' ), 'POST' );
ah_clear();
$_REQUEST['_wpnonce'] = wp_create_nonce( 'coinsnap_bitcoin_voting_register_webhook' );
list( $exit )         = ah_run( $action );
$where                = (string) wp_json_encode( ah_exit_data( $exit ) );
pt_ok( 'the provider refuses: back to the settings page with "failed"', false !== strpos( $where, 'voting_webhook=failed' ), $where );
pt_ok( '... the reason is kept in the provider\'s words', false !== strpos( Coinsnap_Bitcoin_Voting::webhook_error(), 'must be a valid' ), Coinsnap_Bitcoin_Voting::webhook_error() );
list( , $notice ) = ah_run( 'admin_notices' );
$seen            .= $notice;
pt_ok( '... the admin notice says votes are not counted, gives the reason escaped, and offers "Connect webhook"',
	false !== strpos( $notice, 'votes are not counted until the webhook is connected' ) && false !== strpos( $notice, 'Coinsnap answered:' ) && false === strpos( $notice, '<b>HTTPS</b>' ) && false !== strpos( $notice, 'coinsnap_bitcoin_voting_register_webhook' ), $notice );
$GLOBALS['stub_user'] = 2;
list( , $notice )     = ah_run( 'admin_notices' );
pt_ok( '... a subscriber sees no such notice', false === strpos( $notice, 'webhook' ) );
$GLOBALS['stub_user']        = 1;
$GLOBALS['pt_webhooks_fail'] = null;

/* Saving the settings ------------------------------------------------------------------------------------- */
ah_clear();
$GLOBALS['stub_settings_errors'] = array();
pt_settings( 'coinsnap', array( 'log_level' => 'debug' ) );
pt_ok( 'saving the settings without a change to the connection calls no provider', 0 === ah_provider_calls() );
pt_settings( 'btcpay', array( 'log_level' => 'debug' ) );
$hooks = array_values( $GLOBALS['pt_webhooks']['btcpay'] );
pt_ok( 'an administrator switches to BTCPay Server: its webhook is connected, for InvoiceSettled only', 1 === count( $hooks ) && AH_NEW_BTC === $hooks[0]['url'] && array( 'InvoiceSettled' ) === $hooks[0]['events']
	&& $hooks[0]['secret'] === ( get_option( 'coinsnap_bitcoin_voting_webhook' )['btcpay']['secret'] ?? null ), wp_json_encode( $hooks ) );
$GLOBALS['pt_webhooks_fail'] = array( 403, array( 'message' => 'Insufficient API Permissions.' ), 'POST' );
delete_option( 'coinsnap_bitcoin_voting_webhook' );
delete_transient( 'coinsnap-bitcoin-voting_webhook_backoff' ); // the wait after the refusal above is over
pt_settings( 'coinsnap', array( 'log_level' => 'debug' ) );
$errors = get_settings_errors( 'coinsnap_bitcoin_voting_settings' );
$seen  .= wp_json_encode( $errors );
pt_ok( 'switching back to a provider that refuses the webhook: the settings page says why', 1 === count( $errors ) && false !== strpos( $errors[0]['message'], 'Could not connect the webhook.' ) && false !== strpos( $errors[0]['message'], 'Insufficient API Permissions' ), wp_json_encode( $errors ) );
$GLOBALS['pt_webhooks_fail'] = null;
delete_transient( 'coinsnap-bitcoin-voting_webhook_backoff' );

/* AJAX handlers: who may call them ------------------------------------------------------------------------ */
foreach ( array( 'wp_ajax_coinsnap_bitcoin_voting_connection_handler', 'wp_ajax_coinsnap_bitcoin_voting_reregister_webhook', 'wp_ajax_coinsnap_bitcoin_voting_btcpay_apiurl_handler' ) as $ajax ) {
	foreach ( array( 2 => 'a subscriber', 1 => 'an administrator without the nonce' ) as $user => $who ) {
		$GLOBALS['stub_user'] = $user;
		ah_clear();
		list( $exit, $out ) = ah_run( $ajax );
		$seen              .= $out . wp_json_encode( ah_exit_data( $exit ) );
		pt_ok( "$ajax by $who: refused, no call to a provider", $exit instanceof Stub_Exit && 0 === ah_provider_calls() && false === strpos( (string) wp_json_encode( ah_exit_data( $exit ) ), '"success":true' ) );
	}
}

/* BTCPay "Generate API key": BTCPay posts the new key to the callback address ----------------------------- */
// The site is on Coinsnap and still has the 1.3.1 webhook of its BTCPay store to move.
$GLOBALS['stub_user'] = 1;
Coinsnap_Bitcoin_Voting::$adoptingSettings = true;
pt_settings( 'coinsnap' );
Coinsnap_Bitcoin_Voting::$adoptingSettings = false;
$GLOBALS['pt_webhooks'] = array( 'coinsnap' => array(), 'btcpay' => array( 'whOldBTC' => array( 'url' => 'https://vote.test/wp-json/coinsnap-bitcoin-voting/v1/webhook', 'secret' => PT_BTC_SECRET, 'events' => array( 'InvoiceSettled' ) ) ) );
update_option( 'coinsnap_bitcoin_voting_webhook', array( 'btcpay' => array( 'id' => 'whOldBTC', 'secret' => PT_BTC_SECRET, 'url' => '', 'store_id' => PT_BTC_STORE ) ), false );
update_option( 'coinsnap_bitcoin_voting_webhook_move', array( 'btcpay' => array( 'id' => 'whOldBTC', 'store' => PT_BTC_STORE ) ), false );

$GLOBALS['stub_user'] = 0; // BTCPay's form post comes without the administrator's login cookie
$GLOBALS['wp_query']  = (object) array( 'query_vars' => array( 'voting-btcpay-settings-callback' => true ) );

// No state: the plugin's own step does nothing (the core then answers 403 and ends the request, which this
// test can't run through; that path is coinsnap-core's own and is covered by its tests).
ah_clear();
$_POST['apiKey'] = 'attacker-key';
$pre = null;
foreach ( $GLOBALS['wp_filter']['template_redirect'][1] ?? array() as $cb ) {
	$pre = $cb[0];
}
pt_ok( '(the test finds the plugin\'s step before the core\'s callback)', null !== $pre );
if ( null !== $pre ) {
	call_user_func( $pre );
	pt_ok( 'callback without a state: the plugin calls no provider and changes nothing', 0 === ah_provider_calls() && Coinsnap_Bitcoin_Voting_Upgrade::move_pending( 'btcpay' ) );
	$_GET['state'] = 'neverhandedout';
	call_user_func( $pre );
	pt_ok( 'callback with a state nobody was given: the same', 0 === ah_provider_calls() && Coinsnap_Bitcoin_Voting_Upgrade::move_pending( 'btcpay' ) && 'coinsnap' === get_option( 'coinsnap_bitcoin_voting_options' )['payment_provider'] );
}

// The state an administrator was given for this server.
ah_clear();
set_transient( \CoinsnapCore\Auth\BTCPayAuthorizer::state_key( 'abc123STATE' ), PT_BTC_HOST, 900 );
$_GET['state']   = 'abc123STATE';
$_POST['apiKey'] = PT_BTC_KEY;
list( $exit )    = ah_run( 'template_redirect' );
$where           = (string) wp_json_encode( ah_exit_data( $exit ) );
$o               = get_option( 'coinsnap_bitcoin_voting_options' );
pt_ok( 'callback with the state an administrator was given: BTCPay Server is saved as the provider, with the key and the store BTCPay names',
	'btcpay' === $o['payment_provider'] && PT_BTC_KEY === $o['btcpay_api_key'] && PT_BTC_STORE === $o['btcpay_store_id'] && PT_BTC_HOST === $o['btcpay_host'], wp_json_encode( array( $o['payment_provider'], $o['btcpay_store_id'] ) ) );
pt_ok( '... the browser is sent to the settings page, without the key', false !== strpos( $where, 'page=coinsnap-bitcoin-voting' ) && false === strpos( $where, PT_BTC_KEY ), $where );
pt_ok( '... the webhook of the previous version was moved first, so the store has one webhook, with the kept secret',
	array( 'whOldBTC' ) === array_keys( $GLOBALS['pt_webhooks']['btcpay'] ) && AH_NEW_BTC === $GLOBALS['pt_webhooks']['btcpay']['whOldBTC']['url'] && PT_BTC_SECRET === $GLOBALS['pt_webhooks']['btcpay']['whOldBTC']['secret']
	&& ! Coinsnap_Bitcoin_Voting_Upgrade::work_pending(), wp_json_encode( $GLOBALS['pt_webhooks']['btcpay'] ) );
pt_ok( '... and the state can\'t be used again', false === get_transient( \CoinsnapCore\Auth\BTCPayAuthorizer::state_key( 'abc123STATE' ) ) );
$GLOBALS['wp_query'] = (object) array( 'query_vars' => array() );

/* Deactivation -------------------------------------------------------------------------------------------- */
call_user_func( $GLOBALS['stub_deactivation'] );
pt_ok( 'deactivation removes the daily clean-up', false === wp_next_scheduled( 'coinsnap_bitcoin_voting_purge' ) );

$logs = pt_all_logs();
pt_ok( 'no API key and no webhook secret in anything shown or logged', ! pt_has_secret( $seen ) && ! pt_has_secret( $logs ) && false === strpos( $seen . $logs, 'generated-secret-' ) );
pt_ok( 'no request went anywhere but the fake providers', empty( $GLOBALS['stub_unhandled_http'] ), wp_json_encode( $GLOBALS['stub_unhandled_http'] ?? array() ) );

pt_done();
