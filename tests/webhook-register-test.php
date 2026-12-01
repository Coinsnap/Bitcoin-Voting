<?php
/**
 * Webhook registration test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-voting/tests/webhook-register-test.php
 *
 * Coinsnap answers GET /stores/{id}/webhooks with 400 {"message":"No webhooks found."} when the
 * store has no webhook yet (a new store). That is an empty list: the plugin must go on and create
 * its webhook. Real API errors (401, 429, 5xx, network, any other 400) must still never create one.
 * When the API refuses, its own reason is kept for the administrator (plain text, capped) and
 * logged with the HTTP status; the API key and the webhook secret are never logged, and a buyer
 * still sees only the generic text.
 * The API is faked with pre_http_request; nothing leaves the site. Settings and webhook secrets
 * are replaced through option filters only (never written).
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['w_fail']     = 0;
$GLOBALS['w_provider'] = 'coinsnap';
$GLOBALS['w_secrets']  = array();
$GLOBALS['w_list']     = array( 400, array( 'message' => 'No webhooks found.' ) );
$GLOBALS['w_write']    = null; // null: accept; array( code, body ): refuse; 'down': network error
$GLOBALS['w_calls']    = array();

function w_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS['w_fail'] += $cond ? 0 : 1;
}
function w_resp( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => is_string( $body ) ? $body : wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
}

add_filter( 'pre_option_coinsnap_bitcoin_voting_options', function () {
	return array( 'payment_provider' => $GLOBALS['w_provider'], 'coinsnap_api_key' => 'test-key-1234', 'coinsnap_store_id' => 'STORE1', 'btcpay_host' => 'https://btc.test', 'btcpay_api_key' => 'btcpay-key-1234', 'btcpay_store_id' => 'STORE2' );
} );
// Secrets stay in memory: reads come from the global, writes go to it and never reach the database.
add_filter( 'pre_option_coinsnap_bitcoin_voting_webhook_secrets', function () {
	return $GLOBALS['w_secrets'];
} );
add_filter( 'pre_update_option_coinsnap_bitcoin_voting_webhook_secrets', function ( $value, $old ) {
	$GLOBALS['w_secrets'] = $value;
	return $old;
}, 10, 2 );

// Fake webhook API of Coinsnap (shaped like the backend's routes/api/webhook.js) and BTCPay.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( $args['method'] ?? 'GET' );
	$body   = isset( $args['body'] ) ? json_decode( (string) $args['body'], true ) : null;
	$GLOBALS['w_calls'][] = array( $method, $url, $body );
	if ( ! preg_match( '#^https://(app\.coinsnap\.io/api/v1/stores/STORE1|btc\.test/api/v1/stores/STORE2)/webhooks#', $url ) ) {
		return w_resp( 404, array() );
	}
	if ( 'GET' === $method ) {
		return 'down' === $GLOBALS['w_list'] ? new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) : w_resp( $GLOBALS['w_list'][0], $GLOBALS['w_list'][1] );
	}
	if ( 'down' === $GLOBALS['w_write'] ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}
	if ( null !== $GLOBALS['w_write'] ) {
		return w_resp( $GLOBALS['w_write'][0], $GLOBALS['w_write'][1] );
	}
	if ( 'DELETE' === $method ) {
		return w_resp( 200, array( 'message' => 'Webhook deleted' ) );
	}
	return w_resp( 200, array( 'id' => 'POST' === $method ? '101' : '55', 'url' => $body['url'] ) );
}, 1, 3 );

$sec    = 'Coinsnap_Bitcoin_Voting_Security';
$url    = $sec::webhook_url();
$writes = function () {
	return array_values( array_filter( $GLOBALS['w_calls'], function ( $c ) {
		return 'GET' !== $c[0];
	} ) );
};
$w_try = function ( $list, $write = null, $provider = 'coinsnap' ) use ( $sec ) {
	$GLOBALS['w_provider'] = $provider;
	$GLOBALS['w_secrets']  = array();
	$GLOBALS['w_calls']    = array();
	$GLOBALS['w_list']     = $list;
	$GLOBALS['w_write']    = $write;
	return $sec::register_webhook();
};

// 1. New Coinsnap store: 400 "No webhooks found." -> the webhook is created.
$ok = $w_try( array( 400, array( 'message' => 'No webhooks found.' ) ) );
$w  = $writes();
w_ok( 'new store (400 No webhooks found.): webhook is registered', true === $ok );
w_ok( 'new store: one POST /webhooks with this site URL and the Settled event',
	1 === count( $w ) && 'POST' === $w[0][0] && 'https://app.coinsnap.io/api/v1/stores/STORE1/webhooks' === $w[0][1] && $url === ( $w[0][2]['url'] ?? '' ) && array( 'Settled' ) === ( $w[0][2]['events'] ?? null ) );
w_ok( 'new store: the secret sent is the secret stored',
	1 === count( $w ) && '' !== $sec::get_secret( $sec::config() ) && $sec::get_secret( $sec::config() ) === ( $w[0][2]['secret'] ?? null ) );

// 2. A store that already has this site's webhook: it is updated, not created again.
$ok = $w_try( array( 200, array( array( 'id' => '55', 'url' => $url, 'events' => array( 'Settled' ) ), array( 'id' => '56', 'url' => 'https://other.test/hook' ) ) ) );
$w  = $writes();
w_ok( 'existing webhook: one PUT /webhooks/55, no POST', true === $ok && 1 === count( $w ) && 'PUT' === $w[0][0] && 'https://app.coinsnap.io/api/v1/stores/STORE1/webhooks/55' === $w[0][1] );

// 2b. Version 1.3.0 registered a webhook for an address of this site that never existed
//     (.../wp-json/voting/v1/webhook/coinsnap). It is deleted first, then this version's webhook is created.
//     Webhooks of other sites and plugins are left alone.
$w_old = $sec::webhook_url_130( 'coinsnap' );
w_ok( 'the 1.3.0 webhook address is on this site and is not the current one', 0 === strpos( $w_old, home_url( '/' ) ) && $w_old !== $url && '/wp-json/voting/v1/webhook/coinsnap' === substr( $w_old, -35 ) );
$ok = $w_try( array( 200, array( array( 'id' => '70', 'url' => $w_old ), array( 'id' => '56', 'url' => 'https://other.test/hook' ), array( 'id' => '57', 'url' => $w_old . '-of-another-plugin' ) ) ) );
$w  = $writes();
w_ok( 'webhook of 1.3.0 on the store: deleted, then ours is created', true === $ok && 2 === count( $w )
	&& 'DELETE' === $w[0][0] && 'https://app.coinsnap.io/api/v1/stores/STORE1/webhooks/70' === $w[0][1]
	&& 'POST' === $w[1][0] && $url === ( $w[1][2]['url'] ?? '' ) );
$ok = $w_try( array( 200, array( array( 'id' => '70', 'url' => $w_old ), array( 'id' => '55', 'url' => $url ) ) ) );
$w  = $writes();
w_ok( 'webhook of 1.3.0 next to ours: deleted, ours updated', true === $ok && 2 === count( $w ) && 'DELETE' === $w[0][0] && 'PUT' === $w[1][0] && 'https://app.coinsnap.io/api/v1/stores/STORE1/webhooks/55' === $w[1][1] );
$ok = $w_try( array( 200, array( array( 'id' => 'B70', 'url' => $sec::webhook_url_130( 'btcpay' ) ), array( 'id' => 'B71', 'url' => $w_old ) ) ), null, 'btcpay' );
$w  = $writes();
w_ok( 'BTCPay: only the BTCPay address of 1.3.0 is deleted', true === $ok && 2 === count( $w ) && 'DELETE' === $w[0][0] && 'https://btc.test/api/v1/stores/STORE2/webhooks/B70' === $w[0][1] && 'POST' === $w[1][0] );

// 3. API errors are still not "no webhook": nothing is created, no secret is stored.
foreach ( array(
	'401'                 => array( 401, array( 'message' => 'Unauthorized' ) ),
	'403'                 => array( 403, array( 'message' => 'Forbidden' ) ),
	'another 400'         => array( 400, array( 'message' => 'Store ID is required.' ) ),
	'400 without message' => array( 400, array() ),
	'429'                 => array( 429, array( 'message' => 'Too many requests', 'code' => 'rate_limited' ) ),
	'500'                 => array( 500, array( 'success' => false, 'message' => 'Internal server error' ) ),
	'200 not a list'      => array( 200, 'not a list' ),
	'network error'       => 'down',
) as $w_case => $w_list ) {
	$ok = $w_try( $w_list );
	w_ok( "list answers $w_case: not registered, nothing created, no secret", false === $ok && array() === $writes() && '' === $sec::get_secret( $sec::config() ) );
}

// 4. BTCPay is unchanged: an empty list is 200 [], and a 400 there is an error.
$ok = $w_try( array( 200, array() ), null, 'btcpay' );
$w  = $writes();
w_ok( 'BTCPay, empty list: one POST to the saved server', true === $ok && 1 === count( $w ) && 'POST' === $w[0][0] && 'https://btc.test/api/v1/stores/STORE2/webhooks' === $w[0][1] );
$ok = $w_try( array( 400, array( 'message' => 'No webhooks found.' ) ), null, 'btcpay' );
w_ok( 'BTCPay, 400: not registered, nothing created', false === $ok && array() === $writes() );

// 5. When the API refuses, its reason is kept for the administrator and logged with the HTTP status.
//    The log goes to a file of its own for this part; the reason transient is put back at the end.
$w_saved_error = get_transient( 'coinsnap_bitcoin_voting_webhook_error' );
$w_log         = tempnam( sys_get_temp_dir(), 'vtlog' );
$w_old_log     = ini_set( 'error_log', $w_log );
register_shutdown_function( function () use ( $w_saved_error, $w_log, $w_old_log ) {
	false === $w_saved_error ? delete_transient( 'coinsnap_bitcoin_voting_webhook_error' ) : set_transient( 'coinsnap_bitcoin_voting_webhook_error', $w_saved_error, HOUR_IN_SECONDS );
	ini_set( 'error_log', (string) $w_old_log );
	@unlink( $w_log );
} );
$w_reason = function () use ( $sec ) {
	return method_exists( $sec, 'webhook_error' ) ? $sec::webhook_error() : '';
};
$w_empty = array( 400, array( 'message' => 'No webhooks found.' ) );
$w_long  = str_repeat( 'x', 500 );
foreach ( array(
	'not HTTPS'       => array( $w_empty, array( 400, array( 'message' => 'Webhook URL must be a valid HTTPS URL.', 'field' => 'url' ) ), 'HTTP 400: Webhook URL must be a valid HTTPS URL.' ),
	'webhook limit'   => array( $w_empty, array( 403, array( 'message' => 'This store has reached its webhook limit.' ) ), 'HTTP 403: This store has reached its webhook limit.' ),
	'rate limit'      => array( $w_empty, array( 429, array( 'message' => 'Too many requests', 'code' => 'rate_limited' ) ), 'HTTP 429: Too many requests' ),
	'no message'      => array( $w_empty, array( 500, '<html>Bad Gateway</html>' ), 'HTTP 500' ),
	'network error'   => array( $w_empty, 'down', 'no connection: cURL error 28: Operation timed out' ),
	'HTML in message' => array( $w_empty, array( 400, array( 'message' => "Bad <b>URL</b>\n<script>alert(1)</script> here" ) ), 'HTTP 400: Bad URL here' ),
	'long message'    => array( $w_empty, array( 400, array( 'message' => $w_long ) ), 'HTTP 400: ' . str_repeat( 'x', 200 ) ),
	'key in message'  => array( $w_empty, array( 400, array( 'message' => 'Key test-key-1234 is not allowed.' ) ), 'HTTP 400: Key *** is not allowed.' ),
	'list refused'    => array( array( 401, array( 'message' => 'Unauthorized' ) ), null, 'HTTP 401: Unauthorized' ),
) as $w_case => $w_data ) {
	delete_transient( 'coinsnap_bitcoin_voting_webhook_error' );
	$ok = $w_try( $w_data[0], $w_data[1] );
	w_ok( "refused ($w_case): not registered, reason kept as \"{$w_data[2]}\"", false === $ok && $w_data[2] === $w_reason() && '' === $sec::get_secret( $sec::config() ) );
}
$ok = $w_try( array( 200, array() ), array( 422, array( array( 'path' => 'url', 'message' => 'The url field is required.' ) ) ), 'btcpay' );
w_ok( 'refused (BTCPay validation list): reason is the first message', false === $ok && 'HTTP 422: The url field is required.' === $w_reason() );
$ok = $w_try( array( 200, array() ), array( 403, array( 'code' => 'missing-permission', 'message' => 'Insufficient API Permissions.' ) ), 'btcpay' );
w_ok( 'refused (BTCPay create): reason kept', false === $ok && 'HTTP 403: Insufficient API Permissions.' === $w_reason() );

$ok = $w_try( $w_empty );
w_ok( 'registered after a failure: the reason is cleared', true === $ok && '' === $w_reason() );

// The log has the status and the message, and never the API key or the webhook secret.
$w_try( $w_empty, array( 403, array( 'message' => 'This store has reached its webhook limit.' ) ) );
$w_sent   = $writes();
$w_secret = (string) ( $w_sent[0][2]['secret'] ?? 'no-secret-sent' );
$w_logged = (string) file_get_contents( $w_log );
w_ok( 'log: status and message of the refusal', false !== strpos( $w_logged, 'webhook register failed, HTTP 403: This store has reached its webhook limit.' ) && false !== strpos( $w_logged, 'webhook list failed, HTTP 401: Unauthorized' ) );
w_ok( 'log: no API key, no webhook secret', false === strpos( $w_logged, 'test-key-1234' ) && false === strpos( $w_logged, 'btcpay-key-1234' ) && false === strpos( $w_logged, $w_secret ) );

// A refused invoice: the buyer gets the same generic text as before, the log gets the reason.
$w_poll = wp_insert_post( array( 'post_type' => 'coinsnap-polls', 'post_status' => 'publish', 'post_title' => 'Reason test poll' ) );
foreach ( array( 'active' => '1', 'amount' => '100', 'currency' => 'SATS', 'option_1' => 'A', 'option_2' => 'B' ) as $k => $v ) {
	update_post_meta( $w_poll, '_coinsnap_bitcoin_voting_polls_' . $k, $v );
}
$GLOBALS['w_provider'] = 'coinsnap';
$GLOBALS['w_secrets']  = array( 'coinsnap:STORE1' => array( 'secret' => 'kept-secret', 'webhook_id' => '101' ) );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( 'https://app.coinsnap.io/api/v1/stores/STORE1/invoices' === $url ) {
		return w_resp( 422, array( 'success' => false, 'message' => 'Amount is below the minimum of this store.' ) );
	}
	return $pre;
}, 2, 3 );
$w_req = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-voting/v1/invoice' );
$w_req->set_header( 'Content-Type', 'application/json' );
$w_req->set_body( wp_json_encode( array( 'poll_id' => $w_poll, 'option_id' => 1, 'page_url' => home_url( '/' ) ) ) );
$w_res    = rest_do_request( $w_req );
$w_public = wp_json_encode( $w_res->get_data() );
wp_delete_post( $w_poll, true );
$w_logged = (string) file_get_contents( $w_log );
w_ok( 'refused invoice: the buyer sees only the generic text', 503 === $w_res->get_status() && false !== strpos( $w_public, 'The payment could not be created. Please try again later.' ) && false === strpos( $w_public, 'below the minimum' ) && false === strpos( $w_public, '422' ) );
w_ok( 'refused invoice: the log has the status and the message', false !== strpos( $w_logged, 'invoice create failed, HTTP 422: Amount is below the minimum of this store.' ) );

echo $GLOBALS['w_fail'] ? $GLOBALS['w_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['w_fail'] ) {
	exit( 1 );
}
