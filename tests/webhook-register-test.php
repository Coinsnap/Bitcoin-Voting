<?php
/**
 * Webhook registration test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-voting/tests/webhook-register-test.php
 *
 * Coinsnap answers GET /stores/{id}/webhooks with 400 {"message":"No webhooks found."} when the
 * store has no webhook yet (a new store). That is an empty list: the plugin must go on and create
 * its webhook. Real API errors (401, 429, 5xx, network, any other 400) must still never create one.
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
	return array( 'provider' => $GLOBALS['w_provider'], 'coinsnap_api_key' => 'test-key-1234', 'coinsnap_store_id' => 'STORE1', 'btcpay_url' => 'https://btc.test', 'btcpay_api_key' => 'btcpay-key-1234', 'btcpay_store_id' => 'STORE2' );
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

echo $GLOBALS['w_fail'] ? $GLOBALS['w_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['w_fail'] ) {
	exit( 1 );
}
