<?php
/**
 * The update of a site that runs version 1.3.1 to the payment code on coinsnap-core, plain PHP
 * (no WordPress, no network; see tests/wp-stubs.php):
 *   php tests/core-upgrade-test.php
 *
 * A merchant who updates must not lose a payment and must not have to connect again:
 *  - the webhook secrets of 1.3.1 are carried into coinsnap-core's record without a call to the provider;
 *  - the address of 1.3.1 keeps counting votes with that secret, also for a vote started before the update,
 *    and also while the provider can't be reached;
 *  - on an administrator's admin page the provider's webhook is moved to the new address with one PUT that
 *    keeps the secret; no second webhook is created;
 *  - a webhook whose secret the site does not have, and the dead webhook of 1.3.0, are deleted;
 *  - a saved ngrok_url is dropped on a site that is not local;
 *  - no key or secret appears in a log.
 */
$GLOBALS['stub_no_boot'] = true;
require __DIR__ . '/payment-helpers.php';
// phpcs:ignoreFile -- test.

const UP_OLD_URL = 'https://vote.test/wp-json/coinsnap-bitcoin-voting/v1/webhook';
const UP_NEW_CS  = 'https://vote.test/wp-json/coinsnap-bitcoin-voting/v1/webhook/coinsnap';
const UP_NEW_BTC = 'https://vote.test/wp-json/coinsnap-bitcoin-voting/v1/webhook/btcpay';

/** The provider calls about webhooks since the request log was last cleared, as "METHOD path-after-/webhooks". */
function up_webhook_calls( string $method = '' ): array {
	$out = array();
	foreach ( $GLOBALS['pt_requests'] as $r ) {
		if ( preg_match( '#/webhooks(/[^/]+)?$#', $r['path'], $m ) && ( '' === $method || $method === $r['method'] ) ) {
			$out[] = $r;
		}
	}
	return $out;
}
function up_provider_calls(): int {
	$n = 0;
	foreach ( $GLOBALS['pt_requests'] as $r ) {
		if ( in_array( $r['host'], array( 'app.coinsnap.io', 'btcpay.pt.test' ), true ) ) {
			++$n;
		}
	}
	return $n;
}
/** An administrator opens an admin page. */
function up_admin_page(): void {
	$GLOBALS['stub_user']     = 1;
	$GLOBALS['stub_is_admin'] = true;
	$GLOBALS['pagenow']       = 'index.php';
	do_action( 'admin_init' );
	$GLOBALS['stub_user']     = 0;
	$GLOBALS['stub_is_admin'] = false;
}
/** A vote as 1.3.1 left it: the row, the invoice at the provider, no amount record of coinsnap-core. */
function up_old_vote( string $provider, int $poll ): string {
	pt_settings( $provider, (array) $GLOBALS['up_more_settings'] );
	$id = (string) pt_vote( array( 'poll_id' => $poll, 'option_id' => 1 ) )->get_data()['id'];
	delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_bitcoin_voting_options|' . $id ) );
	pt_settle( $id );
	return $id;
}
$GLOBALS['up_more_settings'] = array();

/* ------------------------------------------------------------------------------------------------------------
 * 1. A connected 1.3.1 site (both providers have saved credentials and a webhook; Coinsnap is the active one).
 * ---------------------------------------------------------------------------------------------------------- */
pt_settings( 'coinsnap' );
update_option( 'coinsnap_bitcoin_voting_db_version', '3', false );
update_option( 'coinsnap_bitcoin_voting_security_upgraded_at', time() - 30 * DAY_IN_SECONDS, false );
update_option( 'coinsnap_bitcoin_voting_webhook_secrets', array(
	'coinsnap:' . PT_CS_STORE => array( 'secret' => PT_CS_SECRET, 'webhook_id' => 'whOldCS' ),
	'btcpay:' . PT_BTC_STORE  => array( 'secret' => PT_BTC_SECRET, 'webhook_id' => 'whOldBTC' ),
), false );
set_transient( 'coinsnap_bitcoin_voting_webhook_error', 'old reason', DAY_IN_SECONDS );
$GLOBALS['pt_webhooks']['coinsnap']['whOldCS'] = array( 'url' => UP_OLD_URL, 'secret' => PT_CS_SECRET, 'events' => array( 'Settled' ) );
$GLOBALS['pt_webhooks']['btcpay']['whOldBTC']  = array( 'url' => UP_OLD_URL, 'secret' => PT_BTC_SECRET, 'events' => array( 'InvoiceSettled' ) );

$GLOBALS['pt_requests'] = array();
stub_boot(); // the first request after the files were replaced (activation runs too: harmless on an updated site)

$record = get_option( 'coinsnap_bitcoin_voting_webhook' );
pt_ok( 'the first request after the update calls no payment provider', 0 === up_provider_calls() );
pt_ok( 'the database version is 4', '4' === get_option( 'coinsnap_bitcoin_voting_db_version' ) );
pt_ok( 'the secrets are in coinsnap-core\'s record, each bound to its store', is_array( $record )
	&& array( 'id' => 'whOldCS', 'secret' => PT_CS_SECRET, 'url' => '', 'store_id' => PT_CS_STORE ) === ( $record['coinsnap'] ?? null )
	&& array( 'id' => 'whOldBTC', 'secret' => PT_BTC_SECRET, 'url' => '', 'store_id' => PT_BTC_STORE ) === ( $record['btcpay'] ?? null ), wp_json_encode( array_keys( (array) $record ) ) );
pt_ok( 'the option of 1.3.1 and its error note are gone', false === get_option( 'coinsnap_bitcoin_voting_webhook_secrets' ) && false === get_transient( 'coinsnap_bitcoin_voting_webhook_error' ) );
pt_ok( 'both webhooks are noted to be moved', array( 'coinsnap' => array( 'id' => 'whOldCS', 'store' => PT_CS_STORE ), 'btcpay' => array( 'id' => 'whOldBTC', 'store' => PT_BTC_STORE ) ) === Coinsnap_Bitcoin_Voting_Upgrade::moves() );
pt_ok( 'the saved settings are unchanged', PT_CS_KEY === get_option( 'coinsnap_bitcoin_voting_options' )['coinsnap_api_key'] && PT_BTC_KEY === get_option( 'coinsnap_bitcoin_voting_options' )['btcpay_api_key'] && 'coinsnap' === get_option( 'coinsnap_bitcoin_voting_options' )['payment_provider'] );
pt_ok( 'the site counts as connected (no "connect the webhook" notice)', \CoinsnapCore\Webhook\Registrar::is_connected( coinsnap_bitcoin_voting_plugin_instance() ) );

$poll = pt_poll( array( 'amount' => '2100', 'currency' => 'SATS' ) );

// Before any administrator opened the admin: the provider still sends to the address of 1.3.1.
foreach ( array( 'coinsnap', 'btcpay' ) as $p ) {
	$id = up_old_vote( $p, $poll );
	$before = pt_votes( $poll );
	pt_ok( "[$p] unsigned webhook at the old address: refused", in_array( pt_webhook( $p, $id, 'Settled', false )->get_status(), array( 401, 403 ), true ) && pt_votes( $poll ) === $before );
	$r = pt_webhook( $p, $id );
	pt_ok( "[$p] a vote started on 1.3.1, paid after the update, webhook at the old address with the old secret: counted", 200 === $r->get_status() && pt_votes( $poll ) === $before + 1 && 'completed' === pt_row( $id )['status'], 'status ' . $r->get_status() );
	pt_webhook( $p, $id );
	pt_ok( "[$p] the same webhook again: still one vote", pt_votes( $poll ) === $before + 1 );
}
pt_settings( 'coinsnap' );

// The provider can't be reached when the administrator opens the admin.
$GLOBALS['pt_webhooks_fail'] = array( 0, '' );
$GLOBALS['pt_requests']      = array();
up_admin_page();
pt_ok( 'provider unreachable on the admin page: the move stays pending, nothing is lost',
	Coinsnap_Bitcoin_Voting_Upgrade::move_pending( 'coinsnap' ) && Coinsnap_Bitcoin_Voting_Upgrade::move_pending( 'btcpay' )
	&& PT_CS_SECRET === get_option( 'coinsnap_bitcoin_voting_webhook' )['coinsnap']['secret']
	&& 'API unavailable' === Coinsnap_Bitcoin_Voting_Upgrade::move_error() );
pt_ok( '... and no new webhook was asked for', array() === up_webhook_calls( 'POST' ) && false === get_option( 'coinsnap_bitcoin_voting_webhook_checked' ) );
$GLOBALS['pt_requests'] = array();
up_admin_page();
up_admin_page();
pt_ok( '... the next admin pages within the hour do not ask the provider again', 0 === up_provider_calls() );
$GLOBALS['pt_webhooks_fail'] = null;
$id     = up_old_vote( 'coinsnap', $poll );
$before = pt_votes( $poll );
pt_ok( '... and a payment that arrives meanwhile at the old address is counted', 200 === pt_webhook( 'coinsnap', $id )->get_status() && pt_votes( $poll ) === $before + 1 );

// The provider refuses the move (e.g. limit of changes per day): same.
delete_transient( 'coinsnap_bitcoin_voting_webhook_move_wait' );
$GLOBALS['pt_webhooks_fail'] = array( 429, array( 'message' => 'Too many changes for key ' . PT_CS_KEY ) );
up_admin_page();
pt_ok( 'provider refuses the move: pending, and the reason kept for the settings page is free of the key',
	Coinsnap_Bitcoin_Voting_Upgrade::move_pending( 'coinsnap' ) && '' !== Coinsnap_Bitcoin_Voting_Upgrade::move_error() && ! pt_has_secret( Coinsnap_Bitcoin_Voting_Upgrade::move_error() ), Coinsnap_Bitcoin_Voting_Upgrade::move_error() );
$GLOBALS['pt_webhooks_fail'] = null;

// An hour later the provider answers.
delete_transient( 'coinsnap_bitcoin_voting_webhook_move_wait' );
$GLOBALS['pt_requests'] = array();
up_admin_page();
$puts = up_webhook_calls( 'PUT' );
pt_ok( 'the move is one PUT per provider, with the new address, the event and the kept secret', 2 === count( $puts )
	&& array( 'url' => UP_NEW_CS, 'events' => array( 'Settled' ), 'secret' => PT_CS_SECRET ) === $puts[0]['body']
	&& UP_NEW_BTC === $puts[1]['body']['url'] && PT_BTC_SECRET === $puts[1]['body']['secret']
	&& array( 'everything' => false, 'specificEvents' => array( 'InvoiceSettled' ) ) === $puts[1]['body']['authorizedEvents'], wp_json_encode( array_column( $puts, 'body' ) ) );
pt_ok( 'no webhook was created or deleted: each store still has exactly its one webhook, now at the new address',
	array() === up_webhook_calls( 'POST' ) && array() === up_webhook_calls( 'DELETE' )
	&& array( 'whOldCS' ) === array_keys( $GLOBALS['pt_webhooks']['coinsnap'] ) && UP_NEW_CS === $GLOBALS['pt_webhooks']['coinsnap']['whOldCS']['url']
	&& array( 'whOldBTC' ) === array_keys( $GLOBALS['pt_webhooks']['btcpay'] ) && UP_NEW_BTC === $GLOBALS['pt_webhooks']['btcpay']['whOldBTC']['url'] );
$record = get_option( 'coinsnap_bitcoin_voting_webhook' );
pt_ok( 'the record names the new address and keeps id and secret', UP_NEW_CS === $record['coinsnap']['url'] && 'whOldCS' === $record['coinsnap']['id'] && PT_CS_SECRET === $record['coinsnap']['secret']
	&& UP_NEW_BTC === $record['btcpay']['url'] && PT_BTC_SECRET === $record['btcpay']['secret'] );
pt_ok( 'nothing is left to move and the error note is gone', ! Coinsnap_Bitcoin_Voting_Upgrade::work_pending() && false === get_option( 'coinsnap_bitcoin_voting_webhook_move' ) && false === get_option( 'coinsnap_bitcoin_voting_webhook_move_error' ) );
pt_ok( 'the webhook was checked once by coinsnap-core', '1' === get_option( 'coinsnap_bitcoin_voting_webhook_checked' ) );
$GLOBALS['pt_requests'] = array();
up_admin_page();
pt_ok( 'later admin pages call no provider', 0 === up_provider_calls() );

foreach ( array( 'coinsnap' => '/coinsnap-bitcoin-voting/v1/webhook/coinsnap', 'btcpay' => '/coinsnap-bitcoin-voting/v1/webhook/btcpay' ) as $p => $route ) {
	$id     = up_old_vote( $p, $poll );
	$before = pt_votes( $poll );
	pt_ok( "[$p] webhook at the new address with the kept secret: counted", 200 === pt_webhook( $p, $id, 'Settled', true, 0, $route )->get_status() && pt_votes( $poll ) === $before + 1 );
	$id     = up_old_vote( $p, $poll );
	$before = pt_votes( $poll );
	pt_ok( "[$p] a webhook still on its way to the old address: counted", 200 === pt_webhook( $p, $id )->get_status() && pt_votes( $poll ) === $before + 1 );
	$other  = 'coinsnap' === $p ? '/coinsnap-bitcoin-voting/v1/webhook/btcpay' : '/coinsnap-bitcoin-voting/v1/webhook/coinsnap';
	$id     = up_old_vote( $p, $poll );
	$before = pt_votes( $poll );
	pt_ok( "[$p] the same webhook at the other provider's address: refused", in_array( pt_webhook( $p, $id, 'Settled', true, 0, $other )->get_status(), array( 401, 403 ), true ) && pt_votes( $poll ) === $before );
}
pt_settings( 'coinsnap' );

// Running the upgrade again changes nothing.
$snapshot = get_option( 'coinsnap_bitcoin_voting_webhook' );
update_option( 'coinsnap_bitcoin_voting_db_version', '3', false );
Coinsnap_Bitcoin_Voting_Upgrade::maybe_run();
pt_ok( 'the upgrade can run twice', $snapshot === get_option( 'coinsnap_bitcoin_voting_webhook' ) && ! Coinsnap_Bitcoin_Voting_Upgrade::work_pending() && '4' === get_option( 'coinsnap_bitcoin_voting_db_version' ) );

/* ------------------------------------------------------------------------------------------------------------
 * Other sites. Each starts from the options a 1.3.1 site would have.
 * ---------------------------------------------------------------------------------------------------------- */
function up_reset( array $settings, $secrets, array $hooks ): void {
	foreach ( array( 'coinsnap_bitcoin_voting_webhook', 'coinsnap_bitcoin_voting_webhook_move', 'coinsnap_bitcoin_voting_webhook_130', 'coinsnap_bitcoin_voting_webhook_move_error', 'coinsnap_bitcoin_voting_webhook_checked', 'coinsnap_bitcoin_voting_webhook_secrets', 'cbv_webhook' ) as $o ) {
		delete_option( $o );
	}
	foreach ( array( 'coinsnap_bitcoin_voting_webhook_move_wait', 'coinsnap-bitcoin-voting_webhook_backoff', 'coinsnap-bitcoin-voting_webhook_error' ) as $t ) {
		delete_transient( $t );
	}
	Coinsnap_Bitcoin_Voting::$adoptingSettings = true; // as on a 1.3.1 site: saving here must not connect anything
	pt_settings( $settings['payment_provider'] ?? 'coinsnap', $settings );
	Coinsnap_Bitcoin_Voting::$adoptingSettings = false;
	if ( null !== $secrets ) {
		update_option( 'coinsnap_bitcoin_voting_webhook_secrets', $secrets, false );
	}
	$GLOBALS['pt_webhooks'] = $hooks + array( 'coinsnap' => array(), 'btcpay' => array() );
	update_option( 'coinsnap_bitcoin_voting_db_version', '3', false );
	$GLOBALS['pt_requests'] = array();
	Coinsnap_Bitcoin_Voting_Upgrade::maybe_run();
}

// 2. The secret was saved for another store than the one in the settings now.
up_reset( array(), array( 'coinsnap:OTHERSTORE' => array( 'secret' => 'secret-of-the-other-store', 'webhook_id' => 'whOther' ) ),
	array( 'coinsnap' => array( 'whStray' => array( 'url' => UP_OLD_URL, 'secret' => 'unknown-here', 'events' => array( 'Settled' ) ), 'whForeign' => array( 'url' => 'https://other-plugin.test/hook', 'secret' => 'x', 'events' => array( 'Settled' ) ) ) ) );
$record = get_option( 'coinsnap_bitcoin_voting_webhook', array() );
pt_ok( 'a secret saved for another store is not carried over', ! isset( $record['coinsnap'] ) && 0 === up_provider_calls() );
pt_ok( '... and a webhook signed with it is refused', in_array( pt_webhook( 'coinsnap', 'ptInvNone', 'Settled', 'secret-of-the-other-store' )->get_status(), array( 401, 403 ), true ) );
up_admin_page();
$hooks = $GLOBALS['pt_webhooks']['coinsnap'];
$urls  = array_column( $hooks, 'url' );
sort( $urls );
pt_ok( '... on the admin page the webhook at the old address (its secret unknown here) is deleted and one new webhook is connected; another plugin\'s webhook is untouched',
	array( 'https://other-plugin.test/hook', UP_NEW_CS ) === $urls && isset( $hooks['whForeign'] ) && ! isset( $hooks['whStray'] ), wp_json_encode( $urls ) );
$record = get_option( 'coinsnap_bitcoin_voting_webhook', array() );
pt_ok( '... and the site verifies with the new webhook\'s secret', is_string( $record['coinsnap']['secret'] ?? null ) && '' !== $record['coinsnap']['secret'] && PT_CS_STORE === $record['coinsnap']['store_id'] && ! Coinsnap_Bitcoin_Voting_Upgrade::work_pending() );

// 3. The provider no longer has the webhook the site has the secret of.
up_reset( array(), array( 'coinsnap:' . PT_CS_STORE => array( 'secret' => PT_CS_SECRET, 'webhook_id' => 'whGone' ) ), array() );
up_admin_page();
pt_ok( 'the provider no longer has the old webhook: one new webhook is connected at the new address',
	1 === count( $GLOBALS['pt_webhooks']['coinsnap'] ) && UP_NEW_CS === array_values( $GLOBALS['pt_webhooks']['coinsnap'] )[0]['url'] && ! Coinsnap_Bitcoin_Voting_Upgrade::work_pending()
	&& array_values( $GLOBALS['pt_webhooks']['coinsnap'] )[0]['secret'] === get_option( 'coinsnap_bitcoin_voting_webhook' )['coinsnap']['secret'] );

// 4. A site that also ran 1.3.0: its webhook pointed to an address no route ever answered.
up_reset( array(), array( 'coinsnap:' . PT_CS_STORE => array( 'secret' => PT_CS_SECRET, 'webhook_id' => 'whOldCS' ) ),
	array( 'coinsnap' => array(
		'whOldCS' => array( 'url' => UP_OLD_URL, 'secret' => PT_CS_SECRET, 'events' => array( 'Settled' ) ),
		'wh130'   => array( 'url' => 'https://vote.test/wp-json/voting/v1/webhook/coinsnap', 'secret' => 'secret-130', 'events' => array( 'New', 'Expired', 'Settled', 'Processing' ) ),
	) ) );
pt_ok( '(without the record of 1.3.0 nothing is noted for it)', array() === Coinsnap_Bitcoin_Voting_Upgrade::old_130() );
update_option( 'cbv_webhook', array( 'coinsnap' => array( 'id' => 'wh130', 'secret' => 'secret-130', 'url' => 'https://vote.test/wp-json/voting/v1/webhook/coinsnap' ) ), false );
update_option( 'coinsnap_bitcoin_voting_webhook_secrets', array( 'coinsnap:' . PT_CS_STORE => array( 'secret' => PT_CS_SECRET, 'webhook_id' => 'whOldCS' ) ), false );
delete_option( 'coinsnap_bitcoin_voting_webhook' );
delete_option( 'coinsnap_bitcoin_voting_webhook_move' );
update_option( 'coinsnap_bitcoin_voting_db_version', '3', false );
Coinsnap_Bitcoin_Voting_Upgrade::maybe_run();
pt_ok( 'the record of 1.3.0 is removed and its webhook noted for deletion (for each provider with saved credentials); its secret is not taken over',
	false === get_option( 'cbv_webhook' ) && array( 'coinsnap' => PT_CS_STORE, 'btcpay' => PT_BTC_STORE ) === Coinsnap_Bitcoin_Voting_Upgrade::old_130() && PT_CS_SECRET === get_option( 'coinsnap_bitcoin_voting_webhook' )['coinsnap']['secret'] );
up_admin_page();
pt_ok( 'on the admin page the webhook of 1.3.0 is deleted and the webhook of 1.3.1 moved: one webhook, the kept secret',
	array( 'whOldCS' ) === array_keys( $GLOBALS['pt_webhooks']['coinsnap'] ) && UP_NEW_CS === $GLOBALS['pt_webhooks']['coinsnap']['whOldCS']['url'] && PT_CS_SECRET === $GLOBALS['pt_webhooks']['coinsnap']['whOldCS']['secret']
	&& ! Coinsnap_Bitcoin_Voting_Upgrade::work_pending() && false === get_option( 'coinsnap_bitcoin_voting_webhook_130' ), wp_json_encode( array_keys( $GLOBALS['pt_webhooks']['coinsnap'] ) ) );

// 5. A site that never connected a webhook (votes were counted by the status check).
up_reset( array(), null, array() );
pt_ok( 'never connected: nothing to carry, nothing to move', false === get_option( 'coinsnap_bitcoin_voting_webhook' ) && ! Coinsnap_Bitcoin_Voting_Upgrade::work_pending() );
up_admin_page();
pt_ok( '... the first admin page connects the webhook once', 1 === count( $GLOBALS['pt_webhooks']['coinsnap'] ) && UP_NEW_CS === array_values( $GLOBALS['pt_webhooks']['coinsnap'] )[0]['url']
	&& array( 'Settled' ) === array_values( $GLOBALS['pt_webhooks']['coinsnap'] )[0]['events'] );
$GLOBALS['pt_requests'] = array();
up_admin_page();
pt_ok( '... and only once', 0 === up_provider_calls() );

// 6. Not configured at all.
up_reset( array( 'coinsnap_store_id' => '', 'coinsnap_api_key' => '' ), array(), array() );
up_admin_page();
pt_ok( 'no credentials: no call to a provider, version 4', 0 === up_provider_calls() && '4' === get_option( 'coinsnap_bitcoin_voting_db_version' ) && false === get_option( 'coinsnap_bitcoin_voting_webhook_secrets' ) );

// 7. A saved ngrok_url on a site that is not local was never used by 1.3.1 and must not start to be used now.
up_reset( array( 'ngrok_url' => 'https://abandoned.ngrok.test' ), array( 'coinsnap:' . PT_CS_STORE => array( 'secret' => PT_CS_SECRET, 'webhook_id' => 'whOldCS' ) ),
	array( 'coinsnap' => array( 'whOldCS' => array( 'url' => UP_OLD_URL, 'secret' => PT_CS_SECRET, 'events' => array( 'Settled' ) ) ) ) );
pt_ok( 'a saved ngrok_url is removed on a site that is not local; the other settings stay', '' === (string) ( get_option( 'coinsnap_bitcoin_voting_options' )['ngrok_url'] ?? '' ) && PT_CS_KEY === get_option( 'coinsnap_bitcoin_voting_options' )['coinsnap_api_key'] && 0 === up_provider_calls() );
up_admin_page();
pt_ok( '... and the webhook moves to the site\'s own address', UP_NEW_CS === $GLOBALS['pt_webhooks']['coinsnap']['whOldCS']['url'] );

// 8. "Connect webhook" pressed by the administrator while a move waits: tried at once.
up_reset( array(), array( 'coinsnap:' . PT_CS_STORE => array( 'secret' => PT_CS_SECRET, 'webhook_id' => 'whOldCS' ) ),
	array( 'coinsnap' => array( 'whOldCS' => array( 'url' => UP_OLD_URL, 'secret' => PT_CS_SECRET, 'events' => array( 'Settled' ) ) ) ) );
$GLOBALS['pt_webhooks_fail'] = array( 500, '' );
up_admin_page();
$GLOBALS['stub_user'] = 1;
$result = Coinsnap_Bitcoin_Voting::connect_webhook( true );
pt_ok( 'provider down, "Connect webhook": reported as not connected, with a reason, and no second webhook', false === $result['ok'] && false !== strpos( $result['reason'], 'could not be moved' ) && 1 === count( $GLOBALS['pt_webhooks']['coinsnap'] ) );
$GLOBALS['pt_webhooks_fail'] = null;
$result = Coinsnap_Bitcoin_Voting::connect_webhook( true );
$GLOBALS['stub_user'] = 0;
pt_ok( 'provider back, "Connect webhook": moved at once, one webhook', true === $result['ok'] && array( 'whOldCS' ) === array_keys( $GLOBALS['pt_webhooks']['coinsnap'] ) && UP_NEW_CS === $GLOBALS['pt_webhooks']['coinsnap']['whOldCS']['url'] );

$logs = pt_all_logs();
pt_ok( 'the log tells what happened to the webhooks', false !== strpos( $logs, 'webhook moved to the new address' ) && false !== strpos( $logs, 'webhook move failed' ) && false !== strpos( $logs, 'webhook of version 1.3.0 deleted' ) );
pt_ok( 'no API key and no webhook secret in any log', ! pt_has_secret( $logs ) && false === strpos( $logs, 'secret-of-the-other-store' ) && false === strpos( $logs, 'secret-130' ) );
pt_ok( 'no request went anywhere but the fake providers', empty( $GLOBALS['stub_unhandled_http'] ), wp_json_encode( $GLOBALS['stub_unhandled_http'] ?? array() ) );

pt_done();
