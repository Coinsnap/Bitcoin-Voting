<?php
/**
 * Payment Confirmation page test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-voting/tests/confirmation-page-test.php
 *
 * The page of version 1.3.0 printed "Payment Successful" for whatever stood in its address. Here:
 * the server creates a random reference with each invoice, sends the voter back to the page with
 * it, and the page shows the server's record of that invoice. It says "successful" only when the
 * payment provider confirms the invoice; opening it with anything else in the address shows no
 * payment and counts no vote.
 * The API is faked with pre_http_request; nothing leaves the site. Settings and webhook secrets are
 * replaced through option filters only (never written). The plugin's bundled coinsnap-core (1.3.0)
 * must be the copy that runs on the site. Test polls, rows and posts are removed at the end.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb;

$GLOBALS['c_fail']     = 0;
$GLOBALS['c_calls']    = array();
$GLOBALS['c_invoices'] = array();
$GLOBALS['c_sent']     = null;

function c_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS['c_fail'] += $cond ? 0 : 1;
}
function c_resp( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
}

add_filter( 'pre_option_coinsnap_bitcoin_voting_options', function () {
	return array( 'payment_provider' => 'coinsnap', 'coinsnap_api_key' => 'test-key-1234', 'coinsnap_store_id' => 'STORE1' );
} );
// The webhook record of coinsnap-core: the secret, bound to the store.
add_filter( 'pre_option_coinsnap_bitcoin_voting_webhook', function () {
	return array( 'coinsnap' => array( 'id' => 'wh', 'secret' => 'test-secret', 'url' => '', 'store_id' => 'STORE1' ) );
} );

// Fake Coinsnap invoice API: creation, and the invoice as the API reports it later.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method               = strtoupper( $args['method'] ?? 'GET' );
	$GLOBALS['c_calls'][] = $method . ' ' . $url;
	if ( 'POST' === $method && 'https://app.coinsnap.io/api/v1/stores/STORE1/invoices' === $url ) {
		$body              = json_decode( $args['body'], true );
		$GLOBALS['c_sent'] = $body;
		$id                = 'cinv' . wp_generate_password( 12, false, false );
		$GLOBALS['c_invoices'][ $id ] = array( 'id' => $id, 'status' => 'New', 'additionalStatus' => null, 'amount' => $body['amount'], 'invoiceAmount' => $body['amount'], 'currency' => $body['currency'], 'metadata' => $body['metadata'] ?? array(), 'createdAt' => time(), 'checkoutLink' => 'https://pay.test/i/' . $id );
		return c_resp( 200, $GLOBALS['c_invoices'][ $id ] );
	}
	if ( 'GET' === $method && preg_match( '#^https://app\.coinsnap\.io/api/v1/stores/STORE1/invoices/([A-Za-z0-9]+)$#', $url, $m ) ) {
		return isset( $GLOBALS['c_invoices'][ $m[1] ] ) ? c_resp( 200, $GLOBALS['c_invoices'][ $m[1] ] ) : c_resp( 400, array( 'message' => 'Invoice not found.' ) );
	}
	return new WP_Error( 'http_request_failed', 'offline test' );
}, 1, 3 );

$c_table = $wpdb->prefix . 'voting_payments';
$c_poll  = wp_insert_post( array( 'post_type' => 'coinsnap-polls', 'post_status' => 'publish', 'post_title' => 'Next <b>meetup</b>' ) );
foreach ( array( 'active' => '1', 'amount' => '500', 'currency' => 'SATS', 'option_1' => 'Lightning', 'option_2' => 'Mining', 'collect_donor_info' => '1', 'first_name_visibility' => 'optional', 'email_visibility' => 'optional' ) as $k => $v ) {
	update_post_meta( $c_poll, '_coinsnap_bitcoin_voting_polls_' . $k, $v );
}
$c_poll_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Vote here', 'post_content' => '[coinsnap_bitcoin_voting id="' . $c_poll . '"]' ) );
register_shutdown_function( function () use ( $c_table, $c_poll, $c_poll_page ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE poll_id = %s', $c_table, (string) $c_poll ) );
	foreach ( get_posts( array( 'post_type' => 'coinsnap-pds', 'post_status' => 'any', 'meta_key' => '_coinsnap_bitcoin_voting_form_type', 'numberposts' => -1, 'fields' => 'ids', 'title' => 'Jane Confirm' ) ) as $pid ) {
		wp_delete_post( $pid, true );
	}
	wp_delete_post( $c_poll, true );
	wp_delete_post( $c_poll_page, true );
} );

$c_vote = function ( array $extra = array() ) use ( $c_poll ) {
	$request = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-voting/v1/invoice' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $extra + array( 'poll_id' => $c_poll, 'option_id' => 2, 'page_url' => home_url( '/vote-here/' ), 'first_name' => 'Jane Confirm', 'email' => 'jane@example.com' ) ) );
	return rest_do_request( $request )->get_data();
};
$c_page = function ( array $get ) {
	$_GET               = $get;
	$GLOBALS['c_calls'] = array();
	$html               = do_shortcode( '[coinsnap_bitcoin_voting_confirmation]' );
	$_GET               = array();
	return $html;
};
$c_row = function ( $invoice ) use ( $c_table ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE payment_id = %s', $c_table, $invoice ), ARRAY_A );
};
$c_votes = function () use ( $c_table, $c_poll ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE poll_id = %s AND status = 'completed'", $c_table, (string) $c_poll ) );
};
$c_unthrottle = function ( $invoice ) {
	delete_transient( 'coinsnap_bitcoin_voting_chk_' . md5( $invoice ) );
};
$c_success = 'Payment Successful!';
$c_nothing = 'No payment information found.';

// 1. The page and its shortcode exist, as in version 1.3.0.
( new ReflectionClass( 'Coinsnap_Bitcoin_Voting_Confirmation' ) )->newInstanceWithoutConstructor()->maybe_create_confirmation_page();
$c_page_id = (int) get_option( 'cbv_confirmation_page_id' );
c_ok( 'the Payment Confirmation page exists, published, with the shortcode', $c_page_id > 0 && 'publish' === get_post_status( $c_page_id ) && false !== strpos( (string) get_post_field( 'post_content', $c_page_id ), '[coinsnap_bitcoin_voting_confirmation]' ) );
c_ok( 'the shortcode is registered', shortcode_exists( 'coinsnap_bitcoin_voting_confirmation' ) );
$c_url = Coinsnap_Bitcoin_Voting_Confirmation::get_url();
c_ok( 'its address is known', '' !== $c_url && get_permalink( $c_page_id ) === $c_url );
( new ReflectionClass( 'Coinsnap_Bitcoin_Voting_Confirmation' ) )->newInstanceWithoutConstructor()->maybe_create_confirmation_page();
c_ok( 'a second run does not create a second page', $c_page_id === (int) get_option( 'cbv_confirmation_page_id' ) );

// 2. Creating an invoice: the return address is the confirmation page with a random reference.
$c_first = $c_vote();
$c_inv   = (string) ( $c_first['id'] ?? '' );
$c_stored = $c_row( $c_inv );
$c_ref   = (string) ( $c_stored['return_token'] ?? '' );
c_ok( 'invoice created, row pending', '' !== $c_inv && 'pending' === ( $c_stored['status'] ?? '' ) );
c_ok( 'a random reference of 32 hex characters is stored with the invoice', 1 === preg_match( '/^[a-f0-9]{32}$/', $c_ref ) );
c_ok( 'the browser gets the confirmation address with that reference', add_query_arg( 'cbv_ref', $c_ref, $c_url ) === ( $c_first['confirmationUrl'] ?? '' ) );
c_ok( 'the invoice sends the voter back to the same address', ( $c_first['confirmationUrl'] ?? '-' ) === ( $GLOBALS['c_sent']['redirectUrl'] ?? '' ) && true === ( $GLOBALS['c_sent']['redirectAutomatically'] ?? null ) );
c_ok( 'the reference is not the invoice ID and is not sent in the metadata', false === strpos( wp_json_encode( $GLOBALS['c_sent']['metadata'] ), $c_ref ) && $c_ref !== $c_inv );
$c_second = $c_vote();
c_ok( 'every invoice gets its own reference', ( $c_second['confirmationUrl'] ?? '' ) !== ( $c_first['confirmationUrl'] ?? '' ) );

// 3. The address decides nothing.
c_ok( 'no reference: no payment shown', false !== strpos( $c_page( array() ), $c_nothing ) );
$html = $c_page( array( 'invoice_id' => $c_inv, 'invoiceId' => $c_inv, 'poll_id' => (string) $c_poll, 'option' => 'Mining', 'amount' => '500', 'currency' => 'SATS', 'poll_title' => 'Next meetup' ) );
c_ok( 'the address parameters of 1.3.0 (invoice_id, poll_id, option, amount): no payment shown, nothing echoed', false !== strpos( $html, $c_nothing ) && false === strpos( $html, $c_success ) && false === strpos( $html, 'Mining' ) );
c_ok( 'the address parameters of 1.3.0: the provider is not asked, no vote counted', array() === $GLOBALS['c_calls'] && 0 === $c_votes() );
foreach ( array( 'unknown reference' => str_repeat( 'a', 32 ), 'the invoice ID as reference' => $c_inv, 'too short' => substr( $c_ref, 0, 31 ), 'an array' => array( $c_ref ), 'SQL in it' => "' OR '1'='1", 'upper case' => strtoupper( $c_ref ) ) as $c_case => $c_value ) {
	$html = $c_page( array( 'cbv_ref' => $c_value ) );
	c_ok( "reference is $c_case: no payment shown, no request", false !== strpos( $html, $c_nothing ) && false === strpos( $html, $c_success ) && array() === $GLOBALS['c_calls'] );
}

// 4. The right reference, but the invoice is not paid: waiting, not successful; opening the page counts nothing.
$c_unthrottle( $c_inv );
$html = $c_page( array( 'cbv_ref' => $c_ref ) );
c_ok( 'unpaid invoice: "waiting", not "successful"', false !== strpos( $html, 'Waiting for payment confirmation' ) && false === strpos( $html, $c_success ) );
c_ok( 'unpaid invoice: the provider was asked about this invoice only', array( 'GET https://app.coinsnap.io/api/v1/stores/STORE1/invoices/' . $c_inv ) === $GLOBALS['c_calls'] );
c_ok( 'unpaid invoice: no vote counted, no "voted" cookie script', 0 === $c_votes() && 'pending' === $c_row( $c_inv )['status'] && false === strpos( $html, 'document.cookie' ) );
$html = $c_page( array( 'cbv_ref' => $c_ref ) );
c_ok( 'opening the page again right away does not ask the provider again', array() === $GLOBALS['c_calls'] && false === strpos( $html, $c_success ) );

// An invoice of the right amount that is settled for another amount or currency is not a paid vote.
$GLOBALS['c_invoices'][ $c_inv ]['status'] = 'Settled';
$GLOBALS['c_invoices'][ $c_inv ]['amount'] = 1;
$c_unthrottle( $c_inv );
c_ok( 'settled with a smaller amount: not successful, no vote', false === strpos( $c_page( array( 'cbv_ref' => $c_ref ) ), $c_success ) && 0 === $c_votes() );
$GLOBALS['c_invoices'][ $c_inv ]['amount'] = 500;

// 5. Paid, and no webhook arrived: the page asks the provider and the vote is counted once.
$c_unthrottle( $c_inv );
$html = $c_page( array( 'cbv_ref' => $c_ref ) );
c_ok( 'paid invoice: "Payment Successful!"', false !== strpos( $html, $c_success ) && false !== strpos( $html, 'Your vote has been registered.' ) );
c_ok( 'paid invoice: poll, option and amount from the server\'s record, escaped', false !== strpos( $html, 'Next &lt;b&gt;meetup&lt;/b&gt;' ) && false !== strpos( $html, 'Mining' ) && false !== strpos( $html, '500 SATS' ) && false === strpos( $html, '<b>meetup</b>' ) );
c_ok( 'paid invoice: the voter\'s details are not on the page', false === strpos( $html, 'Jane Confirm' ) && false === strpos( $html, 'jane@example.com' ) && false === strpos( $html, $c_inv ) );
c_ok( 'paid invoice: "Back to poll" leads to the page with the poll', false !== strpos( $html, 'href="' . esc_url( get_permalink( $c_poll_page ) ) . '"' ) );
c_ok( 'paid invoice: the vote is counted', 1 === $c_votes() && 'completed' === $c_row( $c_inv )['status'] );
$c_page( array( 'cbv_ref' => $c_ref ) );
$c_unthrottle( $c_inv );
$html = $c_page( array( 'cbv_ref' => $c_ref ) );
c_ok( 'reloading the page: still successful, counted once, provider not asked again', false !== strpos( $html, $c_success ) && 1 === $c_votes() && array() === $GLOBALS['c_calls'] );
c_ok( 'paid invoice: the browser is marked as having voted in this poll', false !== strpos( $html, '"coinsnap_poll_' . $c_poll . '=2"' ) );

// 6. The usual order: the webhook counts the vote first, then the voter arrives.
$c_inv2 = (string) ( $c_second['id'] ?? '' );
$c_ref2 = (string) $c_row( $c_inv2 )['return_token'];
$GLOBALS['c_invoices'][ $c_inv2 ]['status'] = 'Settled';
$c_body = wp_json_encode( array( 'type' => 'Settled', 'invoiceId' => $c_inv2 ) );
$c_t    = time();
$c_hook = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-voting/v1/webhook' );
$c_hook->set_header( 'Content-Type', 'application/json' );
$c_hook->set_header( 'X-Coinsnap-Signature', 't=' . $c_t . ',v1=' . hash_hmac( 'sha256', $c_t . '.' . $c_body, 'test-secret' ) );
$c_hook->set_body( $c_body );
$c_reply = rest_do_request( $c_hook );
c_ok( 'signed webhook: vote counted', 200 === $c_reply->get_status() && 2 === $c_votes() );
$html = $c_page( array( 'cbv_ref' => $c_ref2 ) );
c_ok( 'after the webhook: successful without asking the provider', false !== strpos( $html, $c_success ) && array() === $GLOBALS['c_calls'] && 2 === $c_votes() );

// 7. Without a published confirmation page the voter returns to the page with the poll, as before.
add_filter( 'pre_option_cbv_confirmation_page_id', '__return_zero' );
$c_third = $c_vote();
c_ok( 'no confirmation page: no confirmation address for the browser', '' === ( $c_third['confirmationUrl'] ?? null ) && '' === Coinsnap_Bitcoin_Voting_Confirmation::get_url() );
c_ok( 'no confirmation page: the invoice returns to the page the vote came from', home_url( '/vote-here/' ) === ( $GLOBALS['c_sent']['redirectUrl'] ?? '' ) );
remove_filter( 'pre_option_cbv_confirmation_page_id', '__return_zero' );

echo $GLOBALS['c_fail'] ? $GLOBALS['c_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['c_fail'] ) {
	exit( 1 );
}
