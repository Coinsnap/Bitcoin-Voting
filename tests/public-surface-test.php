<?php
/**
 * Public surface test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-voting/tests/public-surface-test.php
 *
 * Version 1.3.0 had public routes that recorded a vote for any invoice ID (voting/v1/record-payment)
 * and returned whole table rows. This test pins down what a visitor can reach: the list of REST
 * routes, that the routes of 1.3.0 are gone and change nothing, that the public routes return only
 * counts and paid yes/no, that polls and voter details are not in the WordPress REST API, that no
 * setting or key is readable over REST, and that every admin action refuses a visitor and a
 * low-privilege user before it does anything.
 * Every outgoing request is recorded and refused; nothing leaves the site. Settings and webhook
 * secrets are replaced through option filters only (never written). Test rows and posts are removed.
 * The plugin's bundled coinsnap-core (1.3.0) must be the copy that runs on the site.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb;

$GLOBALS['p_fail']  = 0;
$GLOBALS['p_calls'] = array();

function p_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS['p_fail'] += $cond ? 0 : 1;
}

add_filter( 'pre_option_coinsnap_bitcoin_voting_options', function () {
	return array( 'payment_provider' => 'coinsnap', 'coinsnap_api_key' => 'surface-key-1234', 'coinsnap_store_id' => 'SURFACESTORE' );
} );
// The webhook record of coinsnap-core: the secret, bound to the store.
$GLOBALS['p_secrets'] = array( 'coinsnap' => array( 'id' => 'wh', 'secret' => 'surface-secret-5678', 'url' => '', 'store_id' => 'SURFACESTORE' ) );
add_filter( 'pre_option_coinsnap_bitcoin_voting_webhook', function () {
	return $GLOBALS['p_secrets'];
} );
add_filter( 'pre_update_option_coinsnap_bitcoin_voting_webhook', function ( $value, $old ) {
	$GLOBALS['p_secrets'] = $value;
	return $old;
}, 10, 2 );
// The one check of the webhook on an administrator's first admin page after the update is not part of this test.
add_filter( 'pre_option_coinsnap_bitcoin_voting_webhook_checked', function () {
	return '1';
} );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$GLOBALS['p_calls'][] = strtoupper( $args['method'] ?? 'GET' ) . ' ' . $url;
	return new WP_Error( 'http_request_failed', 'offline test' );
}, 1, 3 );

$p_table = $wpdb->prefix . 'voting_payments';
$p_poll  = wp_insert_post( array( 'post_type' => 'coinsnap-polls', 'post_status' => 'publish', 'post_title' => 'Surface poll' ) );
foreach ( array( 'active' => '1', 'amount' => '100', 'currency' => 'SATS', 'option_1' => 'Yes', 'option_2' => 'No' ) as $k => $v ) {
	update_post_meta( $p_poll, '_coinsnap_bitcoin_voting_polls_' . $k, $v );
}
$p_donor = wp_insert_post( array( 'post_type' => 'coinsnap-pds', 'post_status' => 'publish', 'post_title' => 'Surface Voter' ) );
update_post_meta( $p_donor, '_coinsnap_bitcoin_voting_email', 'surface-voter@example.com' );
$wpdb->insert( $p_table, array( 'payment_id' => 'surfacePaid1', 'poll_id' => (string) $p_poll, 'option_id' => 1, 'option_title' => 'Yes', 'amount' => 100, 'currency' => 'SATS', 'status' => 'completed',
	'donor_data' => wp_json_encode( array( 'public_donor' => 1, 'donor' => array( 'first_name' => 'Surface Voter', 'email' => 'surface-voter@example.com' ) ) ) ) );
$wpdb->insert( $p_table, array( 'payment_id' => 'surfaceOpen1', 'poll_id' => (string) $p_poll, 'option_id' => 2, 'option_title' => 'No', 'amount' => 100, 'currency' => 'SATS', 'status' => 'pending', 'return_token' => str_repeat( 'b', 32 ) ) );
set_transient( 'coinsnap_bitcoin_voting_chk_' . md5( 'surfaceOpen1' ), 1, 60 ); // the status route already asked the provider a moment ago
register_shutdown_function( function () use ( $p_table, $p_poll, $p_donor ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE poll_id = %s OR payment_id LIKE %s', $p_table, (string) $p_poll, 'surface%' ) );
	delete_transient( 'coinsnap_bitcoin_voting_chk_' . md5( 'surfaceOpen1' ) );
	// coinsnap-core's amount record of the open test vote (written when the signed webhook is handled).
	delete_option( 'coinsnap_core_inv_' . md5( 'coinsnap_bitcoin_voting_options|surfaceOpen1' ) );
	wp_delete_post( $p_poll, true );
	wp_delete_post( $p_donor, true );
} );

$p_request = function ( $method, $route, array $params = array(), array $headers = array() ) {
	$GLOBALS['p_calls'] = array();
	$request            = new WP_REST_Request( $method, $route );
	foreach ( $headers as $name => $value ) {
		$request->set_header( $name, $value );
	}
	if ( 'GET' === $method ) {
		$request->set_query_params( $params );
	} else {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );
	}
	return rest_do_request( $request );
};
$p_votes = function () use ( $p_table, $p_poll ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE poll_id = %s AND status = 'completed'", $p_table, (string) $p_poll ) );
};
$p_rows = function () use ( $p_table ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $p_table ) );
};
$p_secret_words = array( 'surface-key-1234', 'SURFACESTORE', 'surface-secret-5678', 'surface-voter@example.com', 'Surface Voter' );
$p_clean        = function ( $data ) use ( $p_secret_words ) {
	$text = wp_json_encode( $data );
	foreach ( $p_secret_words as $word ) {
		if ( false !== strpos( $text, $word ) ) {
			return false;
		}
	}
	return true;
};

wp_set_current_user( 0 );

// 1. The plugin's REST routes: exactly these.
$p_routes = array();
foreach ( array_keys( rest_get_server()->get_routes() ) as $route ) {
	if ( 0 === strpos( $route, '/voting/v1/' ) || 0 === strpos( $route, '/coinsnap-bitcoin-voting/v1/' ) ) {
		$p_routes[] = $route;
	}
}
sort( $p_routes );
$p_expected = array(
	'/coinsnap-bitcoin-voting/v1/invoice',
	'/coinsnap-bitcoin-voting/v1/webhook',          // the address of 1.3.1, still served
	'/coinsnap-bitcoin-voting/v1/webhook/btcpay',
	'/coinsnap-bitcoin-voting/v1/webhook/coinsnap',
	'/voting/v1/check-payment-status/(?P<payment_id>[A-Za-z0-9_-]{1,64})',
	'/voting/v1/voting_results/(?P<poll_id>\d+)',
);
p_ok( 'REST routes of the plugin: invoice, the webhook addresses, payment status, results and nothing else (' . implode( ' ', array_diff( $p_routes, $p_expected ) ) . ')', $p_expected === $p_routes );

// 2. The routes of version 1.3.0 that let a visitor record a payment or read rows are gone.
$p_before      = array( $p_votes(), $p_rows() );
$p_rest_nonce  = wp_create_nonce( 'wp_rest' );
foreach ( array(
	'record-payment'           => array( 'POST', '/voting/v1/record-payment', array( 'invoice_id' => 'forged123', 'poll_id' => $p_poll, 'option_id' => 1 ) ),
	'create-invoice'           => array( 'POST', '/voting/v1/create-invoice', array( 'poll_id' => $p_poll, 'option_id' => 1 ) ),
	'check-invoice-status'     => array( 'POST', '/voting/v1/check-invoice-status', array( 'invoice_id' => 'surfacePaid1' ) ),
	'payment-status-long-poll' => array( 'GET', '/voting/v1/payment-status-long-poll/surfacePaid1/' . $p_poll, array() ),
	'webhook/coinsnap of the core' => array( 'POST', '/voting/v1/webhook/coinsnap', array( 'type' => 'Settled', 'invoiceId' => 'forged123' ) ),
) as $p_name => $p_call ) {
	$p_reply = $p_request( $p_call[0], $p_call[1], $p_call[2], array( 'X-WP-Nonce' => $p_rest_nonce ) );
	p_ok( "1.3.0 route $p_name: 404, nothing recorded, no API call", 404 === $p_reply->get_status() && array( $p_votes(), $p_rows() ) === $p_before && array() === $GLOBALS['p_calls'] );
}

// 3. What the public routes return.
$p_reply = $p_request( 'GET', '/voting/v1/voting_results/' . $p_poll );
$p_data  = $p_reply->get_data();
p_ok( 'results: counts per option and a total, nothing else', 200 === $p_reply->get_status() && array( 'results', 'total' ) === array_keys( $p_data ) && 1 === $p_data['total']
	&& array( array( 'option_id' => 1, 'votes' => 1 ) ) === $p_data['results'] && $p_clean( $p_data ) );
p_ok( 'results of something that is not a poll: 404', 404 === $p_request( 'GET', '/voting/v1/voting_results/' . $p_donor )->get_status() );
$p_reply = $p_request( 'GET', '/voting/v1/check-payment-status/surfacePaid1' );
p_ok( 'payment status of a paid invoice: {"status":"completed"} only', array( 'status' => 'completed' ) === $p_reply->get_data() );
$p_reply = $p_request( 'GET', '/voting/v1/check-payment-status/doesNotExist99' );
p_ok( 'payment status of an unknown invoice: pending, the provider is not asked, no row created', array( 'status' => 'pending' ) === $p_reply->get_data() && array() === $GLOBALS['p_calls'] && $p_before[1] === $p_rows() );

// 4. Starting a vote: the browser cannot set the price, the poll or the status.
$p_reply = $p_request( 'POST', '/coinsnap-bitcoin-voting/v1/invoice', array( 'poll_id' => $p_poll, 'option_id' => 1, 'amount' => 1, 'currency' => 'SATS', 'status' => 'completed', 'page_url' => 'https://evil.test/' ) );
p_ok( 'invoice route: the provider is asked for the invoice (it is offline here), the visitor gets a generic message', 503 === $p_reply->get_status() && array( 'POST https://app.coinsnap.io/api/v1/stores/SURFACESTORE/invoices', 'POST https://app.coinsnap.io/api/stores/SURFACESTORE/invoices' ) === $GLOBALS['p_calls'] && $p_clean( $p_reply->get_data() ) && false === strpos( wp_json_encode( $p_reply->get_data() ), 'offline test' ) );
p_ok( 'invoice route: a failed attempt leaves no row and no vote', array( $p_votes(), $p_rows() ) === $p_before );
foreach ( array( 'a poll that does not exist' => array( 'poll_id' => 99999999, 'option_id' => 1 ), 'a post that is not a poll' => array( 'poll_id' => $p_donor, 'option_id' => 1 ), 'an option the poll does not have' => array( 'poll_id' => $p_poll, 'option_id' => 4 ) ) as $p_name => $p_body ) {
	$p_reply = $p_request( 'POST', '/coinsnap-bitcoin-voting/v1/invoice', $p_body );
	p_ok( "invoice route, $p_name: refused without an API call", $p_reply->get_status() >= 400 && array() === $GLOBALS['p_calls'] && array( $p_votes(), $p_rows() ) === $p_before );
}

// 5. The webhook route refuses everything that is not signed with this plugin's secret.
$p_body = wp_json_encode( array( 'type' => 'Settled', 'invoiceId' => 'surfaceOpen1' ) );
$p_hook = function ( array $headers, $route = '/coinsnap-bitcoin-voting/v1/webhook' ) use ( $p_body ) {
	$GLOBALS['p_calls'] = array();
	$request            = new WP_REST_Request( 'POST', $route );
	$request->set_header( 'Content-Type', 'application/json' );
	foreach ( $headers as $name => $value ) {
		$request->set_header( $name, $value );
	}
	$request->set_body( $p_body );
	return rest_do_request( $request )->get_status();
};
$p_now = time();
foreach ( array(
	'no signature'                     => array(),
	'wrong secret'                     => array( 'X-Coinsnap-Signature' => 't=' . $p_now . ',v1=' . hash_hmac( 'sha256', $p_now . '.' . $p_body, 'wrong' ) ),
	'empty secret'                     => array( 'X-Coinsnap-Signature' => 't=' . $p_now . ',v1=' . hash_hmac( 'sha256', $p_now . '.' . $p_body, '' ) ),
	'right secret, 10 minutes old'     => array( 'X-Coinsnap-Signature' => 't=' . ( $p_now - 600 ) . ',v1=' . hash_hmac( 'sha256', ( $p_now - 600 ) . '.' . $p_body, 'surface-secret-5678' ) ),
	'right secret, timestamp replaced' => array( 'X-Coinsnap-Signature' => 't=' . $p_now . ',v1=' . hash_hmac( 'sha256', ( $p_now - 600 ) . '.' . $p_body, 'surface-secret-5678' ) ),
	'the untimed X-Coinsnap-Sig only'  => array( 'X-Coinsnap-Sig' => 'sha256=' . hash_hmac( 'sha256', $p_body, 'surface-secret-5678' ) ),
	'a BTCPay signature on a Coinsnap store' => array( 'BTCPay-Sig' => 'sha256=' . hash_hmac( 'sha256', $p_body, 'surface-secret-5678' ) ),
	'the shared secret of old versions' => array( 'X-Coinsnap-Sig' => 'sha256=' . hash_hmac( 'sha256', $p_body, (string) get_option( 'coinsnap_webhook_secret', 'shared' ) ) ),
) as $p_name => $p_headers ) {
	foreach ( array( '/coinsnap-bitcoin-voting/v1/webhook', '/coinsnap-bitcoin-voting/v1/webhook/coinsnap', '/coinsnap-bitcoin-voting/v1/webhook/btcpay' ) as $p_route ) {
		$p_status = $p_hook( $p_headers, $p_route );
		p_ok( "webhook at $p_route, $p_name: 401, no API call, nothing counted", 401 === $p_status && array() === $GLOBALS['p_calls'] && array( $p_votes(), $p_rows() ) === $p_before );
	}
}
$p_status = $p_hook( array( 'X-Coinsnap-Signature' => 't=' . $p_now . ',v1=' . hash_hmac( 'sha256', $p_now . '.' . $p_body, 'surface-secret-5678' ) ), '/coinsnap-bitcoin-voting/v1/webhook/btcpay' );
p_ok( 'webhook, signed for Coinsnap, sent to the BTCPay address: 401, no API call', 401 === $p_status && array() === $GLOBALS['p_calls'] );
$p_status = $p_hook( array( 'X-Coinsnap-Signature' => 't=' . $p_now . ',v1=' . hash_hmac( 'sha256', $p_now . '.' . $p_body, 'surface-secret-5678' ) ) );
p_ok( 'webhook, signed, provider unreachable: 503 so the provider retries, nothing counted', 503 === $p_status && array( 'GET https://app.coinsnap.io/api/v1/stores/SURFACESTORE/invoices/surfaceOpen1', 'GET https://app.coinsnap.io/api/stores/SURFACESTORE/invoices/surfaceOpen1' ) === $GLOBALS['p_calls'] && $p_before[0] === $p_votes() );

// 6. Polls, voter details and settings are not in the WordPress REST API.
foreach ( array( '/wp/v2/coinsnap-polls', '/wp/v2/coinsnap-pds', '/wp/v2/coinsnap-pds/' . $p_donor, '/wp/v2/coinsnap-polls/' . $p_poll ) as $p_route ) {
	p_ok( "$p_route: no such route", 404 === $p_request( 'GET', $p_route )->get_status() );
}
p_ok( 'post types: polls and voter details are not shown in REST', false === get_post_type_object( 'coinsnap-polls' )->show_in_rest && false === get_post_type_object( 'coinsnap-pds' )->show_in_rest );
$p_search = $p_request( 'GET', '/wp/v2/search', array( 'search' => 'Surface' ) );
p_ok( 'REST search does not find polls or voters', $p_clean( $p_search->get_data() ) && false === strpos( wp_json_encode( $p_search->get_data() ), 'Surface poll' ) );
$p_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
wp_set_current_user( (int) ( $p_admins[0] ?? 0 ) );
( new ReflectionClass( 'Coinsnap_Bitcoin_Voting_Settings' ) )->newInstanceWithoutConstructor()->register_settings(); // what admin_init does on a real admin request
$p_settings = $p_request( 'GET', '/wp/v2/settings' );
p_ok( 'REST settings, even for an administrator: no plugin settings, no key', 200 === $p_settings->get_status() && ! array_key_exists( 'coinsnap_bitcoin_voting_options', (array) $p_settings->get_data() ) && $p_clean( $p_settings->get_data() ) );
wp_set_current_user( 0 );

// 7. Admin actions: a visitor and a subscriber are refused before anything happens (6.5).
global $wp_filter;
$p_nopriv = array_filter( array_keys( $wp_filter ), function ( $hook ) {
	return ( 0 === strpos( $hook, 'wp_ajax_nopriv_' ) || 0 === strpos( $hook, 'admin_post_nopriv_' ) ) && ( false !== strpos( $hook, 'voting' ) || false !== strpos( $hook, 'cbv' ) );
} );
p_ok( 'no AJAX or admin-post action for logged-out visitors', array() === $p_nopriv );
$p_subscriber = wp_insert_user( array( 'user_login' => 'surface_sub_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
$p_plugin     = ( new ReflectionClass( 'Coinsnap_Bitcoin_Voting' ) )->newInstanceWithoutConstructor();
$p_refused    = function ( callable $action ) {
	$GLOBALS['p_calls'] = array();
	$died               = false;
	$handler            = function () use ( &$died ) {
		return function () use ( &$died ) {
			$died = true;
			throw new Exception( 'wp_die' );
		};
	};
	add_filter( 'wp_die_handler', $handler );
	add_filter( 'wp_die_ajax_handler', $handler );
	add_filter( 'wp_doing_ajax', '__return_true' ); // wp_send_json_error() ends through wp_die() only then
	set_error_handler( function ( $no, $str ) {
		return false !== strpos( $str, 'headers already sent' ); // this test prints before the action sends its headers
	} );
	ob_start();
	try {
		$action();
	} catch ( Exception $e ) {
		unset( $e );
	}
	$out = ob_get_clean();
	remove_filter( 'wp_die_handler', $handler );
	remove_filter( 'wp_die_ajax_handler', $handler );
	remove_filter( 'wp_doing_ajax', '__return_true' );
	restore_error_handler();
	return $died && array() === $GLOBALS['p_calls'] && false === strpos( $out, 'surface-key-1234' );
};
$p_secret_before = $GLOBALS['p_secrets'];
foreach ( array( 'visitor' => 0, 'subscriber' => (int) $p_subscriber ) as $p_who => $p_user ) {
	wp_set_current_user( $p_user );
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'coinsnap_bitcoin_voting_register_webhook' ); // even with a token of their own
	foreach ( array( 'registerWebhookAction' => 'connect webhook', 'reregisterWebhookAjax' => 're-register webhook (AJAX)', 'coinsnapConnectionHandler' => 'connection check', 'btcpayApiUrlHandler' => 'BTCPay connect' ) as $p_method => $p_label ) {
		p_ok( "$p_who, $p_label: refused, no API call", $p_refused( array( $p_plugin, $p_method ) ) );
	}
	$p_form = ( new ReflectionClass( 'Coinsnap_Bitcoin_Voting_Settings' ) )->newInstanceWithoutConstructor();
	p_ok( "$p_who, settings page: refused", $p_refused( array( $p_form, 'render_settings_page' ) ) );
	p_ok( "$p_who, logs page: refused", $p_refused( array( $p_form, 'render_logs_page' ) ) );
	ob_start();
	$p_plugin->webhookNotice();
	( new Coinsnap_Bitcoin_Voting_Donation_List() )->render_donations_page();
	p_ok( "$p_who: no admin notice, no transactions list", '' === trim( ob_get_clean() ) );
}
unset( $_REQUEST['_wpnonce'] );
p_ok( 'the webhook secret was not replaced by any of these attempts', $p_secret_before === $GLOBALS['p_secrets'] );
// An administrator without the token is refused too.
wp_set_current_user( (int) ( $p_admins[0] ?? 0 ) );
p_ok( 'administrator without the token, connect webhook: refused, no API call', $p_refused( array( $p_plugin, 'registerWebhookAction' ) ) );
p_ok( 'administrator without the token, re-register webhook (AJAX): refused, no API call', $p_refused( array( $p_plugin, 'reregisterWebhookAjax' ) ) );
p_ok( 'administrator without the token, connection check: refused, no API call', $p_refused( array( $p_plugin, 'coinsnapConnectionHandler' ) ) );
p_ok( 'administrator without the token, BTCPay connect: refused, no API call', $p_refused( array( $p_plugin, 'btcpayApiUrlHandler' ) ) );
wp_set_current_user( 0 );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( (int) $p_subscriber );

// 8. The BTCPay connect callback is coinsnap-core's: it accepts only the one-time state an administrator was
// given (answering 403 and ending the request otherwise, which can't be run inside this script; check it with
// a real request: POST <site>/?voting-btcpay-settings-callback&state=made-up must answer 403 and save nothing).
p_ok( 'BTCPay callback: the plugin has no state code of its own, and a made-up state is unknown to the core', ! method_exists( 'Coinsnap_Bitcoin_Voting_Security', 'btcpay_consume_state' )
	&& false === get_transient( \CoinsnapCore\Auth\BTCPayAuthorizer::state_key( 'madeup' ) ) );

echo $GLOBALS['p_fail'] ? $GLOBALS['p_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['p_fail'] ) {
	exit( 1 );
}
