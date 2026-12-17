<?php
/**
 * When a vote counts, plain PHP (no WordPress, no network; see tests/wp-stubs.php):
 *   php tests/vote-rules-test.php
 *
 * Through the public routes only (start a vote, the webhook, the payment status, the results), against a fake
 * Coinsnap and BTCPay Server, for both providers:
 *  - a webhook without a valid signature never counts a vote and never asks the payment provider;
 *  - a vote counts only when the provider's API reports the invoice Settled (the webhook body decides nothing);
 *  - the paid invoice must have the amount and the currency the vote was created for;
 *  - an invoice this site did not create (no stored vote, or another poll in its metadata) is not accepted;
 *  - a vote counts once per invoice, however often the webhook or the status check runs;
 *  - API keys and webhook secrets appear in no log line and no answer.
 * Written on version 1.3.1 (the plugin's own payment code) and kept through the move to coinsnap-core.
 */
require __DIR__ . '/payment-helpers.php';
// phpcs:ignoreFile -- test.

pt_connect_webhooks();
// A site that got the server-side payment code more than a day ago: the one-day window for invoices the
// browser created before that (tested at the end) is closed.
update_option( 'coinsnap_bitcoin_voting_security_upgraded_at', time() - 2 * DAY_IN_SECONDS, false );
$answers = array(); // every REST answer of this test, searched for secrets at the end

function vr_donors( string $invoice_id ): int {
	return count( get_posts( array( 'post_type' => 'coinsnap-pds', 'post_status' => 'any', 'meta_key' => '_coinsnap_bitcoin_voting_payment_id', 'meta_value' => $invoice_id, 'fields' => 'ids' ) ) );
}

/** GETs of this invoice at the provider since the request log was last cleared. */
function vr_asked( string $invoice_id ): int {
	$n = 0;
	foreach ( $GLOBALS['pt_requests'] as $r ) {
		if ( 'GET' === $r['method'] && preg_match( '#/api/v1/stores/[^/]+/invoices/' . preg_quote( $invoice_id, '#' ) . '$#', $r['path'] ) ) {
			++$n;
		}
	}
	return $n;
}

foreach ( array( 'coinsnap', 'btcpay' ) as $p ) {
	pt_settings( $p );
	$poll  = pt_poll( array( 'collect_donor_info' => '1', 'first_name_visibility' => 'optional', 'email_visibility' => 'optional' ) );
	$other = 'btcpay' === $p ? 'coinsnap' : 'btcpay';
	$start = function ( array $more = array() ) use ( $poll, &$answers ): string {
		$a         = pt_vote( array_merge( array( 'poll_id' => $poll, 'option_id' => 1, 'first_name' => 'Vera', 'email' => 'vera@example.org' ), $more ) );
		$answers[] = $a->get_data();
		return (string) ( $a->get_data()['id'] ?? '' );
	};

	/* ---- signature ---- */
	$inv = $start();
	pt_ok( "[$p] a vote is started: pending row with the poll's price", 'pending' === ( pt_row( $inv )['status'] ?? '' ) && 2100 === (int) pt_row( $inv )['amount'] && 'SATS' === pt_row( $inv )['currency'] );
	pt_settle( $inv );
	$GLOBALS['pt_requests'] = array();
	$r = pt_webhook( $p, $inv, 'Settled', false );
	pt_ok( "[$p] webhook without a signature: refused, nothing counted, the API is not asked", $r->get_status() >= 400 && 'pending' === pt_row( $inv )['status'] && 0 === vr_asked( $inv ), 'status ' . $r->get_status() );
	$r = pt_webhook( $p, $inv, 'Settled', 'not-the-secret' );
	pt_ok( "[$p] webhook signed with another secret: refused, nothing counted", $r->get_status() >= 400 && 'pending' === pt_row( $inv )['status'] && 0 === vr_asked( $inv ) );
	$r = pt_webhook( $p, $inv, 'Settled', '' );
	pt_ok( "[$p] webhook signed with an empty secret: refused, nothing counted", $r->get_status() >= 400 && 'pending' === pt_row( $inv )['status'] );
	// The other provider's signature header and secret on this provider's store: refused.
	$r = pt_webhook( $other, $inv, 'Settled', 'btcpay' === $p ? PT_BTC_SECRET : PT_CS_SECRET );
	pt_ok( "[$p] webhook signed in the other provider's way: nothing counted", 'pending' === pt_row( $inv )['status'] && 0 === pt_votes( $poll ) );
	if ( 'coinsnap' === $p ) {
		$r = pt_webhook( $p, $inv, 'Settled', true, 301 );
		pt_ok( "[$p] valid signature with a timestamp older than 5 minutes: refused", $r->get_status() >= 400 && 'pending' === pt_row( $inv )['status'] );
		$r = pt_webhook( $p, $inv, 'Settled', true, -301 );
		pt_ok( "[$p] valid signature with a timestamp more than 5 minutes ahead: refused", $r->get_status() >= 400 && 'pending' === pt_row( $inv )['status'] );
	}
	pt_ok( "[$p] the poll still has no vote", 0 === pt_votes( $poll ) && 0 === vr_donors( $inv ) );

	/* ---- counted once ---- */
	$r = pt_webhook( $p, $inv );
	pt_ok( "[$p] signed webhook for a Settled invoice: 200, the vote is counted, the voter is listed", 200 === $r->get_status() && 'completed' === pt_row( $inv )['status'] && 1 === pt_votes( $poll ) && 1 === vr_donors( $inv ) );
	$r = pt_webhook( $p, $inv );
	pt_webhook( $p, $inv );
	delete_transient( 'coinsnap_bitcoin_voting_chk_' . md5( $inv ) );
	$s = rest_do_request( new WP_REST_Request( 'GET', '/voting/v1/check-payment-status/' . $inv ) );
	$answers[] = $s->get_data();
	pt_ok( "[$p] the same webhook twice more and a status check: 200, still one vote, one voter entry", 200 === $r->get_status() && 1 === pt_votes( $poll ) && 1 === vr_donors( $inv ) && array( 'status' => 'completed' ) === $s->get_data() );

	/* ---- the webhook body decides nothing ---- */
	$inv = $start();
	$r   = pt_webhook( $p, $inv, 'Settled' );
	pt_ok( "[$p] signed webhook says Settled, the API says New: not counted", 200 === $r->get_status() && 'pending' === pt_row( $inv )['status'] && 1 === pt_votes( $poll ) );
	foreach ( array( 'Processing', 'Expired', 'Invalid' ) as $status ) {
		pt_set( $inv, array( 'status' => $status ) );
		pt_webhook( $p, $inv, 'Settled' );
		pt_ok( "[$p] the API says $status: not counted", 'pending' === pt_row( $inv )['status'] );
	}

	/* ---- amount and currency ---- */
	$less = 'btcpay' === $p ? array( 'amount' => '2099' ) : array( 'amount' => 2099, 'invoiceAmount' => 2099 );
	pt_set( $inv, array( 'status' => 'Settled' ) + $less );
	pt_webhook( $p, $inv );
	pt_ok( "[$p] Settled with one sat less than the vote costs: not counted", 'pending' === pt_row( $inv )['status'] );
	$more = 'btcpay' === $p ? array( 'amount' => '2101' ) : array( 'amount' => 2101, 'invoiceAmount' => 2101 );
	pt_set( $inv, $more );
	pt_webhook( $p, $inv );
	pt_ok( "[$p] Settled with one sat more: not counted", 'pending' === pt_row( $inv )['status'] );
	$right = 'btcpay' === $p ? array( 'amount' => '2100' ) : array( 'amount' => 2100, 'invoiceAmount' => 2100 );
	pt_set( $inv, $right + array( 'currency' => 'EUR' ) );
	pt_webhook( $p, $inv );
	pt_ok( "[$p] Settled with the right number in another currency (2100 EUR): not counted", 'pending' === pt_row( $inv )['status'] );
	pt_set( $inv, array( 'currency' => 'BTC' ) );
	pt_webhook( $p, $inv );
	pt_ok( "[$p] Settled with the right number in BTC: not counted", 'pending' === pt_row( $inv )['status'] );
	if ( 'coinsnap' === $p ) {
		pt_set( $inv, array( 'currency' => 'SATS', 'amount' => 21, 'invoiceAmount' => 2100 ) );
		pt_webhook( $p, $inv );
		pt_ok( "[$p] the amount in sats (amount) is wrong, invoiceAmount is right: not counted", 'pending' === pt_row( $inv )['status'] );
	}
	if ( 'btcpay' === $p ) {
		pt_set( $inv, $right + array( 'currency' => 'SATS', 'additionalStatus' => 'Marked' ) );
		pt_webhook( $p, $inv );
		pt_ok( "[$p] Settled because someone marked it paid by hand in BTCPay: not counted", 'pending' === pt_row( $inv )['status'] );
		pt_set( $inv, array( 'additionalStatus' => 'None' ) );
	}
	pt_ok( "[$p] none of these counted a vote or listed a voter", 1 === pt_votes( $poll ) && 0 === vr_donors( $inv ) );
	// The status check (the fallback when no webhook arrives) applies the same rules.
	pt_set( $inv, $less + array( 'currency' => 'SATS' ) );
	delete_transient( 'coinsnap_bitcoin_voting_chk_' . md5( $inv ) );
	pt_ok( "[$p] status check, Settled with the wrong amount: not counted", false === Coinsnap_Bitcoin_Voting_Webhooks::confirm_invoice( $inv ) && 'pending' === pt_row( $inv )['status'] );
	pt_set( $inv, $right );
	$GLOBALS['pt_requests'] = array();
	pt_ok( "[$p] status check again within 10 seconds: the API is not asked again", false === Coinsnap_Bitcoin_Voting_Webhooks::confirm_invoice( $inv ) && 0 === vr_asked( $inv ) );
	delete_transient( 'coinsnap_bitcoin_voting_chk_' . md5( $inv ) );
	pt_ok( "[$p] status check, Settled with the right amount and currency: counted", true === Coinsnap_Bitcoin_Voting_Webhooks::confirm_invoice( $inv ) && 'completed' === pt_row( $inv )['status'] && 2 === pt_votes( $poll ) && 1 === vr_donors( $inv ) );
	pt_webhook( $p, $inv );
	pt_ok( "[$p] the webhook after the status check: still counted once", 2 === pt_votes( $poll ) && 1 === vr_donors( $inv ) );

	/* ---- not created by this site ---- */
	$foreign = 'ptForeign' . $p;
	$GLOBALS['pt_invoices'][ $foreign ] = array( 'id' => $foreign, 'status' => 'Settled', 'additionalStatus' => 'None', 'amount' => 'btcpay' === $p ? '2100' : 2100, 'invoiceAmount' => 2100, 'currency' => 'SATS',
		'createdAt' => time(), 'createdTime' => time(), 'metadata' => array( 'type' => 'Coinsnap Bitcoin Voting', 'pollId' => (string) $poll, 'optionId' => '1' ) );
	$r = pt_webhook( $p, $foreign );
	pt_ok( "[$p] a Settled invoice of the same store that this site did not create (it even names the poll): 200, no row, no vote", 200 === $r->get_status() && null === pt_row( $foreign ) && 2 === pt_votes( $poll ) );
	delete_transient( 'coinsnap_bitcoin_voting_chk_' . md5( $foreign ) );
	pt_ok( "[$p] the status check for it: not paid", false === Coinsnap_Bitcoin_Voting_Webhooks::confirm_invoice( $foreign ) && null === pt_row( $foreign ) );
	$r = pt_webhook( $p, 'ptUnknown' . $p );
	pt_ok( "[$p] an invoice the provider does not know: 200, nothing stored", 200 === $r->get_status() && null === pt_row( 'ptUnknown' . $p ) );

	$inv = $start();
	pt_settle( $inv );
	$meta = $GLOBALS['pt_invoices'][ $inv ]['metadata'];
	pt_set( $inv, array( 'metadata' => array_merge( $meta, array( 'pollId' => (string) ( $poll + 1000 ) ) ) ) );
	pt_webhook( $p, $inv );
	pt_ok( "[$p] the invoice's metadata names another poll than the stored vote: not counted", 'pending' === pt_row( $inv )['status'] );
	pt_set( $inv, array( 'metadata' => array_diff_key( $meta, array( 'pollId' => 1 ) ) ) );
	pt_webhook( $p, $inv );
	pt_ok( "[$p] the invoice's metadata names no poll: not counted", 'pending' === pt_row( $inv )['status'] );
	pt_set( $inv, array( 'metadata' => $meta, 'id' => 'ptSomethingElse' ) );
	pt_webhook( $p, $inv );
	pt_ok( "[$p] the API answers with another invoice's ID: not counted", 'pending' === pt_row( $inv )['status'] );
	pt_set( $inv, array( 'id' => $inv ) );

	/* ---- provider not reachable ---- */
	$GLOBALS['pt_api_down'] = true;
	$r = pt_webhook( $p, $inv );
	pt_ok( "[$p] the provider's API fails while the webhook is handled: 503 (the provider sends it again), not counted", 503 === $r->get_status() && 'pending' === pt_row( $inv )['status'] );
	$GLOBALS['pt_api_down'] = false;
	$r = pt_webhook( $p, $inv );
	pt_ok( "[$p] the webhook sent again: counted", 200 === $r->get_status() && 'completed' === pt_row( $inv )['status'] && 3 === pt_votes( $poll ) );

	/* ---- what the webhook body may contain ---- */
	$inv = $start();
	pt_settle( $inv );
	$r = pt_webhook( $p, $inv, 'Expired' );
	pt_ok( "[$p] a signed webhook of another type for a Settled invoice: the API decides, counted once", 200 === $r->get_status() && 'completed' === pt_row( $inv )['status'] && 4 === pt_votes( $poll ) );
	$r = pt_webhook( $p, '../../' . $inv );
	pt_ok( "[$p] a signed webhook with an invoice ID that is not an ID: 200, nothing done", 200 === $r->get_status() && 4 === pt_votes( $poll ) );

	/* ---- the price comes from the poll ---- */
	$inv = $start( array( 'amount' => 1, 'sats' => 1, 'price' => 1, 'currency' => 'SATS' ) );
	pt_ok( "[$p] an amount sent by the browser is ignored: the invoice is for the poll's price", 2100 === (int) pt_row( $inv )['amount'] && 2100 === (int) $GLOBALS['pt_invoices'][ $inv ]['amount'] );
	$a = pt_vote( array( 'poll_id' => $poll, 'option_id' => 9 ) );
	pt_ok( "[$p] an option the poll does not have: 400, no invoice", 400 === $a->get_status() );
	$a = pt_vote( array( 'poll_id' => $poll + 5000, 'option_id' => 1 ) );
	pt_ok( "[$p] a poll that does not exist: 404", 404 === $a->get_status() );
}

/* ---- a store that is not connected ---- */
pt_settings( 'coinsnap', array( 'coinsnap_api_key' => '' ) );
$poll = pt_poll();
$GLOBALS['pt_requests'] = array();
$a = pt_vote( array( 'poll_id' => $poll, 'option_id' => 1 ) );
$answers[] = $a->get_data();
pt_ok( 'without an API key: 503, no request to the provider', 503 === $a->get_status() && array() === $GLOBALS['pt_requests'] );

/* ---- the price of a vote in a currency other than sats (exchange rates and minimum from coinsnap-core) ---- */
$posts = function (): int {
	return count( array_filter( $GLOBALS['pt_requests'], function ( $r ) { return 'POST' === $r['method']; } ) );
};
// coinsnap-core keeps the rates for ten minutes, the last good rates for when the rate service is down, and
// does not ask again for a while after a failure. Each case below starts without any of that.
$forget_rates = function (): void {
	delete_transient( 'coinsnap_core_rates' );
	delete_transient( 'coinsnap_core_rates_failed' );
	delete_option( 'coinsnap_core_rates_last' );
};
foreach ( array( 'coinsnap', 'btcpay' ) as $p ) {
	pt_settings( $p );
	$euro = pt_poll( array( 'amount' => '2', 'currency' => 'EUR' ) );
	$forget_rates();
	$GLOBALS['pt_rates_ok'] = false;
	$GLOBALS['pt_requests'] = array();
	$a         = pt_vote( array( 'poll_id' => $euro, 'option_id' => 1 ) );
	$answers[] = $a->get_data();
	pt_ok( "[$p] no exchange rate: 503 that says so, no invoice is created", 503 === $a->get_status() && false !== strpos( (string) wp_json_encode( $a->get_data() ), 'exchange rate' ) && 0 === $posts() );
	$forget_rates();
	$GLOBALS['pt_rates_ok'] = true;
	$a = pt_vote( array( 'poll_id' => $euro, 'option_id' => 1 ) );
	pt_ok( "[$p] 2 EUR at " . (int) PT_EUR_PER_BTC . ' EUR per bitcoin: an invoice of 4000 sats, stored as 4000 SATS', 200 === $a->get_status() && 4000 === $a->get_data()['amount']
		&& '4000' === (string) (int) pt_row( (string) $a->get_data()['id'] )['amount'] && 'SATS' === pt_row( (string) $a->get_data()['id'] )['currency'] );
	$GLOBALS['pt_requests'] = array();
	$a         = pt_vote( array( 'poll_id' => pt_poll( array( 'amount' => '0.0001', 'currency' => 'EUR' ) ), 'option_id' => 1 ) );
	$answers[] = $a->get_data();
	pt_ok( "[$p] a price below the minimum: 503, no invoice is created", 503 === $a->get_status() && 0 === $posts() );
	$a         = pt_vote( array( 'poll_id' => pt_poll( array( 'amount' => '2', 'currency' => 'XYZ' ) ), 'option_id' => 1 ) );
	$answers[] = $a->get_data();
	pt_ok( "[$p] a currency that is not supported: 503 that says so, no invoice is created", 503 === $a->get_status() && false !== strpos( (string) wp_json_encode( $a->get_data() ), 'XYZ is not supported' ) && 0 === $posts() );
}

/* ---- the provider refuses the invoice ---- */
pt_settings( 'coinsnap' );
$GLOBALS['pt_next_post'] = array( 400, array( 'message' => 'Amount too small for key ' . PT_CS_KEY ) );
$a = pt_vote( array( 'poll_id' => $poll, 'option_id' => 1 ) );
$answers[] = $a->get_data();
pt_ok( 'the provider refuses the invoice: 503 with a general text, nothing stored', 503 === $a->get_status() && false === strpos( (string) wp_json_encode( $a->get_data() ), 'too small' ) );
$GLOBALS['pt_next_post'] = array( 500, '' );
$a = pt_vote( array( 'poll_id' => $poll, 'option_id' => 1 ) );
$answers[] = $a->get_data();
pt_ok( 'the provider fails with 500: 503 with a general text', 503 === $a->get_status() );

/* ---- invoices the browser created before version 1.3.1 (no stored vote): one day after the update only ---- */
foreach ( array( 'coinsnap', 'btcpay' ) as $p ) {
	pt_settings( $p );
	$poll   = pt_poll();
	$legacy = function ( string $id, int $created, array $more = array() ) use ( $p, $poll ): void {
		$GLOBALS['pt_invoices'][ $id ] = array_merge( array( 'id' => $id, 'status' => 'Settled', 'additionalStatus' => 'None', 'amount' => 'btcpay' === $p ? '1500' : 1500, 'invoiceAmount' => 1500,
			'currency' => 'SATS', 'createdAt' => $created, 'createdTime' => $created, 'metadata' => array( 'type' => 'Coinsnap Bitcoin Voting', 'pollId' => (string) $poll, 'optionId' => '2' ) ), $more );
	};
	$updated = time() - HOUR_IN_SECONDS;
	update_option( 'coinsnap_bitcoin_voting_security_upgraded_at', $updated, false );
	$legacy( 'ptOldAfter' . $p, $updated + 60 );
	pt_webhook( $p, 'ptOldAfter' . $p );
	pt_ok( "[$p] within a day of the update, an invoice without a stored vote created after the update: not counted", null === pt_row( 'ptOldAfter' . $p ) && 0 === pt_votes( $poll ) );
	$legacy( 'ptOldType' . $p, $updated - 60, array( 'metadata' => array( 'type' => 'Bitcoin Donation', 'pollId' => (string) $poll, 'optionId' => '2' ) ) );
	pt_webhook( $p, 'ptOldType' . $p );
	pt_ok( "[$p] ... one created before the update that is not a vote of this plugin: not counted", null === pt_row( 'ptOldType' . $p ) );
	$legacy( 'ptOldNew' . $p, $updated - 60, array( 'status' => 'New' ) );
	pt_webhook( $p, 'ptOldNew' . $p );
	pt_ok( "[$p] ... one created before the update that is not paid: not counted", 'completed' !== ( pt_row( 'ptOldNew' . $p )['status'] ?? '' ) && 0 === pt_votes( $poll ) );
	$legacy( 'ptOld' . $p, $updated - 60 );
	$r = pt_webhook( $p, 'ptOld' . $p );
	pt_webhook( $p, 'ptOld' . $p );
	pt_ok( "[$p] ... a Settled vote created before the update: counted once, for the option in its metadata", 200 === $r->get_status() && 'completed' === ( pt_row( 'ptOld' . $p )['status'] ?? '' ) && 1 === pt_votes( $poll ) && 2 === (int) pt_row( 'ptOld' . $p )['option_id'] && 1500 === (int) pt_row( 'ptOld' . $p )['amount'] );
	update_option( 'coinsnap_bitcoin_voting_security_upgraded_at', time() - DAY_IN_SECONDS - 60, false );
	$legacy( 'ptOldLate' . $p, time() - 2 * DAY_IN_SECONDS );
	pt_webhook( $p, 'ptOldLate' . $p );
	pt_ok( "[$p] more than a day after the update: not counted", null === pt_row( 'ptOldLate' . $p ) && 1 === pt_votes( $poll ) );
}

/* ---- nothing secret anywhere ---- */
$logs = pt_all_logs();
pt_ok( 'the log has lines for the refused webhooks', false !== strpos( $logs, 'bad signature' ) );
pt_ok( 'no API key or webhook secret in any log line', ! pt_has_secret( $logs ) );
pt_ok( 'no API key or webhook secret in any answer of the public routes', ! pt_has_secret( $answers ) );
pt_done();
