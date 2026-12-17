<?php
/**
 * Webhook registration test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-voting/tests/webhook-register-test.php
 *
 * The webhook is connected by coinsnap-core's Registrar, called from the plugin ("Connect webhook",
 * saving the settings). Checked here inside WordPress: a new Coinsnap store (GET /webhooks answers
 * 400 "No webhooks found.") gets one webhook at the address the plugin serves, for Settled only;
 * a store that has it keeps it; API errors (401, 429, 5xx, network, any other 400) never create
 * one. When the API refuses, its own reason is kept for the administrator (plain text, capped) and
 * logged with the HTTP status; the API key and the webhook secret are never logged, and a buyer
 * still sees only the generic text.
 * The same without WordPress, with more cases: tests/admin-handlers-test.php, tests/core-upgrade-test.php.
 * The API is faked with pre_http_request; nothing leaves the site. Settings and the webhook record
 * are replaced through option filters only (never written). The plugin's bundled coinsnap-core
 * (1.3.0) must be the copy that runs on the site.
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
// The webhook record stays in memory: reads come from the global, writes go to it and never reach the database.
add_filter( 'pre_option_coinsnap_bitcoin_voting_webhook', function () {
	return $GLOBALS['w_secrets'];
} );
add_filter( 'pre_update_option_coinsnap_bitcoin_voting_webhook', function ( $value, $old ) {
	$GLOBALS['w_secrets'] = $value;
	return $old;
}, 10, 2 );
// Nothing of an earlier version waits to be moved in this test.
add_filter( 'pre_option_coinsnap_bitcoin_voting_webhook_move', '__return_empty_array' );
add_filter( 'pre_option_coinsnap_bitcoin_voting_webhook_130', '__return_empty_array' );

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
	return w_resp( 200, array( 'id' => 'POST' === $method ? '101' : '55', 'url' => $body['url'], 'secret' => (string) ( $body['secret'] ?? '' ) ) );
}, 1, 3 );

$core   = coinsnap_bitcoin_voting_plugin_instance();
$url    = \CoinsnapCore\Webhook\Registrar::url( $core, 'coinsnap' );
$writes = function () {
	return array_values( array_filter( $GLOBALS['w_calls'], function ( $c ) {
		return 'GET' !== $c[0];
	} ) );
};
$w_secret_now = function () {
	$record = $GLOBALS['w_secrets'][ $GLOBALS['w_provider'] ] ?? array();
	return is_array( $record ) ? (string) ( $record['secret'] ?? '' ) : '';
};
// "Connect webhook" as the administrator presses it (tried at once, whatever was refused before).
$w_try = function ( $list, $write = null, $provider = 'coinsnap', array $record = array() ) {
	$GLOBALS['w_provider'] = $provider;
	$GLOBALS['w_secrets']  = $record;
	$GLOBALS['w_calls']    = array();
	$GLOBALS['w_list']     = $list;
	$GLOBALS['w_write']    = $write;
	return Coinsnap_Bitcoin_Voting::connect_webhook( true );
};
register_shutdown_function( function () {
	// What coinsnap-core noted about the refused attempts of this test.
	delete_transient( 'coinsnap-bitcoin-voting_webhook_backoff' );
	delete_transient( 'coinsnap-bitcoin-voting_webhook_error' );
} );
w_ok( 'the shared core that runs on the site can take payments for the plugin (1.3.0 or newer)', coinsnap_bitcoin_voting_core_ok() );
w_ok( 'the webhook address is on this site and ends with the provider', 0 === strpos( $url, home_url( '/' ) ) && '/coinsnap-bitcoin-voting/v1/webhook/coinsnap' === substr( $url, -44 ) );

// 1. New Coinsnap store: 400 "No webhooks found." -> the webhook is created.
$r = $w_try( array( 400, array( 'message' => 'No webhooks found.' ) ) );
$w = $writes();
w_ok( 'new store (400 No webhooks found.): webhook is registered', true === $r['ok'] );
w_ok( 'new store: one POST /webhooks with this site URL and the Settled event',
	1 === count( $w ) && 'POST' === $w[0][0] && 'https://app.coinsnap.io/api/v1/stores/STORE1/webhooks' === $w[0][1] && $url === ( $w[0][2]['url'] ?? '' ) && array( 'Settled' ) === ( $w[0][2]['events'] ?? null ) );
w_ok( 'new store: the secret sent is the secret stored, bound to the store',
	1 === count( $w ) && '' !== $w_secret_now() && $w_secret_now() === ( $w[0][2]['secret'] ?? null ) && 'STORE1' === ( $GLOBALS['w_secrets']['coinsnap']['store_id'] ?? null ) );

// 2. A store that already has this site's webhook, and the site has its secret: nothing is written.
$w_have = array( 'coinsnap' => array( 'id' => '55', 'secret' => 'kept-secret', 'url' => $url, 'store_id' => 'STORE1' ) );
$r      = $w_try( array( 200, array( array( 'id' => '55', 'url' => $url, 'events' => array( 'Settled' ) ), array( 'id' => '56', 'url' => 'https://other.test/hook', 'events' => array( 'Settled' ) ) ) ), null, 'coinsnap', $w_have );
w_ok( 'existing webhook: kept, nothing is written at the provider, the secret stays', true === $r['ok'] && array() === $writes() && 'kept-secret' === $w_secret_now() );

// 3. API errors are not "no webhook": nothing is created, no secret is stored.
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
	$r = $w_try( $w_list );
	w_ok( "list answers $w_case: not registered, nothing created, no secret", false === $r['ok'] && array() === $writes() && '' === $w_secret_now() );
}

// 4. BTCPay: an empty list is 200 [], and a 400 there is an error.
$r = $w_try( array( 200, array() ), null, 'btcpay' );
$w = $writes();
w_ok( 'BTCPay, empty list: one POST to the saved server, for InvoiceSettled only', true === $r['ok'] && 1 === count( $w ) && 'POST' === $w[0][0] && 'https://btc.test/api/v1/stores/STORE2/webhooks' === $w[0][1]
	&& array( 'InvoiceSettled' ) === ( $w[0][2]['authorizedEvents']['specificEvents'] ?? null ) && false === ( $w[0][2]['authorizedEvents']['everything'] ?? null )
	&& '/coinsnap-bitcoin-voting/v1/webhook/btcpay' === substr( (string) ( $w[0][2]['url'] ?? '' ), -42 ) );
$r = $w_try( array( 400, array( 'message' => 'No webhooks found.' ) ), null, 'btcpay' );
w_ok( 'BTCPay, 400: not registered, nothing created', false === $r['ok'] && array() === $writes() );

// 5. When the API refuses the webhook, its reason is kept for the administrator and logged with the HTTP status.
$w_reason = function () {
	return Coinsnap_Bitcoin_Voting::webhook_error();
};
$w_logged = function () {
	$text = '';
	foreach ( (array) glob( trailingslashit( wp_upload_dir()['basedir'] ) . 'cbv-logs/*' ) as $file ) {
		if ( is_file( $file ) ) {
			$text .= (string) file_get_contents( $file ); // the log has a random name
		}
	}
	return $text;
};
$w_empty = array( 400, array( 'message' => 'No webhooks found.' ) );
$w_long  = str_repeat( 'x', 500 );
foreach ( array(
	'not HTTPS'       => array( $w_empty, array( 400, array( 'message' => 'Webhook URL must be a valid HTTPS URL.', 'field' => 'url' ) ), 'Webhook URL must be a valid HTTPS URL.' ),
	'webhook limit'   => array( $w_empty, array( 403, array( 'message' => 'This store has reached its webhook limit.' ) ), 'This store has reached its webhook limit.' ),
	'rate limit'      => array( $w_empty, array( 429, array( 'message' => 'Too many requests', 'code' => 'rate_limited' ) ), 'Too many requests' ),
	'no message'      => array( $w_empty, array( 500, '<html>Bad Gateway</html>' ), 'API unavailable' ),
	'network error'   => array( $w_empty, 'down', 'API unavailable' ),
	'HTML in message' => array( $w_empty, array( 400, array( 'message' => "Bad <b>URL</b>\n<script>alert(1)</script> here" ) ), 'Bad URL here' ),
	'long message'    => array( $w_empty, array( 400, array( 'message' => $w_long ) ), str_repeat( 'x', 200 ) ),
	'key in message'  => array( $w_empty, array( 400, array( 'message' => 'Key test-key-1234 is not allowed.' ) ), 'refused' ),
	'list refused'    => array( array( 401, array( 'message' => 'Unauthorized' ) ), null, 'API unavailable' ),
) as $w_case => $w_data ) {
	$r = $w_try( $w_data[0], $w_data[1] );
	w_ok( "refused ($w_case): not registered, reason kept as \"" . substr( $w_data[2], 0, 60 ) . '"', false === $r['ok'] && $w_data[2] === $w_reason() && '' === $w_secret_now() );
}
$r = $w_try( array( 200, array() ), array( 403, array( 'code' => 'missing-permission', 'message' => 'Insufficient API Permissions.' ) ), 'btcpay' );
w_ok( 'refused (BTCPay create): reason kept', false === $r['ok'] && 'Insufficient API Permissions.' === $w_reason() );

// The admin notice gives the reason, escaped, and never a key.
$w_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
wp_set_current_user( (int) ( $w_admins[0] ?? 0 ) );
$w_try( $w_empty, array( 400, array( 'message' => 'Bad <b>URL</b> here' ) ) );
ob_start();
( new ReflectionClass( 'Coinsnap_Bitcoin_Voting' ) )->newInstanceWithoutConstructor()->webhookNotice();
$w_notice = (string) ob_get_clean();
wp_set_current_user( 0 );
w_ok( 'admin notice: votes are not counted, the reason, "Connect webhook", no key', false !== strpos( $w_notice, 'votes are not counted until the webhook is connected' ) && false !== strpos( $w_notice, 'Coinsnap answered: Bad URL here' )
	&& false !== strpos( $w_notice, 'Connect webhook' ) && false === strpos( $w_notice, 'test-key-1234' ) );

$r = $w_try( $w_empty );
w_ok( 'registered after a failure: the reason is cleared', true === $r['ok'] && '' === $w_reason() );

// The log has the status and the message, and never the API key or the webhook secret.
$w_try( $w_empty, array( 403, array( 'message' => 'This store has reached its webhook limit.' ) ) );
$w_sent   = $writes();
$w_secret = (string) ( $w_sent[0][2]['secret'] ?? 'no-secret-sent' );
$w_try( array( 401, array( 'message' => 'Unauthorized' ) ) );
$w_text = $w_logged();
w_ok( 'log: status and message of the refusal', false !== strpos( $w_text, 'webhook create failed status=403 message=This store has reached its webhook limit.' ) && false !== strpos( $w_text, 'webhook list failed status=401 message=Unauthorized' ) );
w_ok( 'log: no API key, no webhook secret', false === strpos( $w_text, 'test-key-1234' ) && false === strpos( $w_text, 'btcpay-key-1234' ) && false === strpos( $w_text, $w_secret ) );

// A refused invoice: the buyer gets the same generic text as before, the log gets the reason.
$w_poll = wp_insert_post( array( 'post_type' => 'coinsnap-polls', 'post_status' => 'publish', 'post_title' => 'Reason test poll' ) );
foreach ( array( 'active' => '1', 'amount' => '100', 'currency' => 'SATS', 'option_1' => 'A', 'option_2' => 'B' ) as $k => $v ) {
	update_post_meta( $w_poll, '_coinsnap_bitcoin_voting_polls_' . $k, $v );
}
$GLOBALS['w_provider'] = 'coinsnap';
$GLOBALS['w_secrets']  = array( 'coinsnap' => array( 'id' => '101', 'secret' => 'kept-secret', 'url' => $url, 'store_id' => 'STORE1' ) );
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
$w_text = $w_logged();
w_ok( 'refused invoice: the buyer sees only the generic text', 503 === $w_res->get_status() && false !== strpos( $w_public, 'The payment could not be created. Please try again later.' ) && false === strpos( $w_public, 'below the minimum' ) && false === strpos( $w_public, '422' ) );
w_ok( 'refused invoice: the log has the status and the message', false !== strpos( $w_text, 'reason=invoice create failed' ) && false !== strpos( $w_text, 'status=422 message=Amount is below the minimum of this store.' ) && false === strpos( $w_text, 'test-key-1234' ) );

echo $GLOBALS['w_fail'] ? $GLOBALS['w_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['w_fail'] ) {
	exit( 1 );
}
