<?php
/**
 * Donations admin page test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-voting/tests/donations-page-test.php
 *
 * Opens the Donations page with settings that are missing, half filled, or stored by
 * version 1.3.0 (which named two keys differently), and checks that the page renders
 * without PHP warnings and without calling the payment provider. Then makes the
 * provider fail in several ways and checks the page shows an error notice instead of crashing.
 * The API is faked with pre_http_request; nothing leaves the site. The plugin's settings
 * are put back at the end. Still: don't run it on a real site.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb;

$GLOBALS['d_fail']  = 0;
$GLOBALS['d_calls'] = array();
$GLOBALS['d_reply'] = null;

function d_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS['d_fail'] += $cond ? 0 : 1;
}
function d_resp( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => is_string( $body ) ? $body : wp_json_encode( $body ), 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
}

// Keep the site's own settings and put them back however the test ends.
$d_keep = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", 'coinsnap_bitcoin_voting_options' ), ARRAY_A );
register_shutdown_function( function () use ( $d_keep ) {
	global $wpdb;
	$wpdb->delete( $wpdb->options, array( 'option_name' => 'coinsnap_bitcoin_voting_options' ) );
	if ( is_array( $d_keep ) ) {
		$wpdb->insert( $wpdb->options, array( 'option_name' => 'coinsnap_bitcoin_voting_options', 'option_value' => $d_keep['option_value'], 'autoload' => $d_keep['autoload'] ) );
	}
	wp_cache_delete( 'coinsnap_bitcoin_voting_options', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
} );

// Every outgoing request is recorded and answered here.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$GLOBALS['d_calls'][] = array( 'url' => $url, 'headers' => (array) ( $args['headers'] ?? array() ) );
	return is_callable( $GLOBALS['d_reply'] ) ? call_user_func( $GLOBALS['d_reply'] ) : d_resp( 200, array() );
}, 1, 3 );

// Store the settings as they are, the way another plugin version left them: no sanitize callback.
function d_settings( $value ) {
	global $wpdb;
	$wpdb->delete( $wpdb->options, array( 'option_name' => 'coinsnap_bitcoin_voting_options' ) );
	if ( null !== $value ) {
		$wpdb->insert( $wpdb->options, array( 'option_name' => 'coinsnap_bitcoin_voting_options', 'option_value' => maybe_serialize( $value ), 'autoload' => 'yes' ) );
	}
	wp_cache_delete( 'coinsnap_bitcoin_voting_options', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
}

/** Render the page as an administrator. Returns the HTML, PHP warnings and the exception, if any. */
function d_page() {
	$GLOBALS['d_calls'] = array();
	$warnings           = array();
	set_error_handler( function ( $no, $str ) use ( &$warnings ) {
		$warnings[] = $str;
		return true;
	} );
	$thrown = '';
	ob_start();
	try {
		( new Bitcoin_Donation_List() )->render_donations_page();
	} catch ( Throwable $e ) {
		$thrown = get_class( $e ) . ': ' . $e->getMessage();
	}
	$html = ob_get_clean();
	restore_error_handler();
	return array( 'html' => $html, 'warnings' => $warnings, 'thrown' => $thrown );
}

$d_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
wp_set_current_user( (int) ( $d_admins[0] ?? 0 ) );
d_ok( 'test runs as an administrator', current_user_can( 'manage_options' ) );
$GLOBALS['title'] = 'Donations'; // WP-CLI has no admin screen for get_admin_page_title() to read.

$d_not_connected = 'The payment provider is not connected yet';

// 1. Fresh install: the settings were never saved.
d_settings( null );
$r = d_page();
d_ok( 'no settings: no PHP warnings (' . implode( ' | ', $r['warnings'] ) . ')', array() === $r['warnings'] );
d_ok( 'no settings: no exception (' . $r['thrown'] . ')', '' === $r['thrown'] );
d_ok( 'no settings: the provider is not called', array() === $GLOBALS['d_calls'] );
d_ok( 'no settings: the page says the provider is not connected', false !== strpos( $r['html'], $d_not_connected ) && false !== strpos( $r['html'], 'page=coinsnap-bitcoin-voting' ) );
d_ok( 'no settings: the table is still shown', false !== strpos( $r['html'], 'No donations found.' ) );

// 2. Settings stored by version 1.3.0, BTCPay: "payment_provider" and "btcpay_host" instead of "provider" and "btcpay_url".
d_settings( array(
	'payment_provider' => 'btcpay', 'coinsnap_api_key' => '', 'coinsnap_store_id' => '',
	'btcpay_api_key' => 'btcpay-key', 'btcpay_store_id' => 'STORE2', 'btcpay_host' => 'https://btc.test',
	'log_level' => 'error', 'theme' => 'light',
) );
$r = d_page();
d_ok( '1.3.0 BTCPay settings: no PHP warnings (' . implode( ' | ', $r['warnings'] ) . ')', array() === $r['warnings'] );
d_ok( '1.3.0 BTCPay settings: no exception (' . $r['thrown'] . ')', '' === $r['thrown'] );
d_ok( '1.3.0 BTCPay settings: no request without a server address', array() === $GLOBALS['d_calls'] );
d_ok( '1.3.0 BTCPay settings: the page says the provider is not connected', false !== strpos( $r['html'], $d_not_connected ) );

// 3. Settings stored by version 1.3.0, Coinsnap: the store ID and key have the same names, so the list loads.
d_settings( array(
	'payment_provider' => 'coinsnap', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1',
	'btcpay_api_key' => '', 'btcpay_store_id' => '', 'btcpay_host' => '', 'log_level' => 'error', 'theme' => 'light',
) );
$GLOBALS['d_reply'] = function () {
	return d_resp( 200, array(
		array( 'id' => 'invVote1', 'status' => 'Settled', 'amount' => 1000, 'currency' => 'SATS', 'createdAt' => 1700000000, 'metadata' => array( 'referralCode' => 'D19833', 'type' => 'Coinsnap Bitcoin Voting', 'orderNumber' => 'Voted for Mining' ) ),
		array( 'id' => 'invOther', 'status' => 'Settled', 'amount' => 5, 'currency' => 'SATS', 'createdAt' => 1700000001, 'metadata' => array() ),
		array( 'id' => 'invUnpaid', 'status' => 'New', 'amount' => 7, 'currency' => 'SATS', 'createdAt' => 1700000002, 'metadata' => array( 'referralCode' => 'D19833' ) ),
	) );
};
$r    = d_page();
$call = $GLOBALS['d_calls'][0] ?? array( 'url' => '', 'headers' => array() );
d_ok( '1.3.0 Coinsnap settings: no PHP warnings (' . implode( ' | ', $r['warnings'] ) . ')', array() === $r['warnings'] );
d_ok( '1.3.0 Coinsnap settings: no exception (' . $r['thrown'] . ')', '' === $r['thrown'] );
d_ok( '1.3.0 Coinsnap settings: one request to the Coinsnap invoice list with the API key', 1 === count( $GLOBALS['d_calls'] )
	&& 'https://app.coinsnap.io/api/v1/stores/STORE1/invoices' === $call['url'] && 'test-key' === ( $call['headers']['x-api-key'] ?? '' ) );
d_ok( '1.3.0 Coinsnap settings: only the paid vote is listed', false !== strpos( $r['html'], 'invVote1' ) && false === strpos( $r['html'], 'invOther' ) && false === strpos( $r['html'], 'invUnpaid' ) );
d_ok( '1.3.0 Coinsnap settings: no "not connected" notice', false === strpos( $r['html'], $d_not_connected ) );

// 4. BTCPay chosen and saved by this version: the request goes to the saved server.
d_settings( array( 'provider' => 'btcpay', 'btcpay_url' => 'https://btc.test/', 'btcpay_api_key' => 'btcpay-key', 'btcpay_store_id' => 'STORE2', 'coinsnap_api_key' => '', 'coinsnap_store_id' => '' ) );
$GLOBALS['d_reply'] = function () {
	return d_resp( 200, array() );
};
$r    = d_page();
$call = $GLOBALS['d_calls'][0] ?? array( 'url' => '', 'headers' => array() );
d_ok( 'BTCPay settings: no PHP warnings, no exception', array() === $r['warnings'] && '' === $r['thrown'] );
d_ok( 'BTCPay settings: one request to the saved server with the token', 1 === count( $GLOBALS['d_calls'] )
	&& 'https://btc.test/api/v1/stores/STORE2/invoices' === $call['url'] && 'token btcpay-key' === ( $call['headers']['Authorization'] ?? '' ) );
d_ok( 'BTCPay settings: link to the store\'s invoices', false !== strpos( $r['html'], 'https://btc.test/stores/STORE2/invoices' ) );

// A BTCPay invoice links to the merchant's own server.
$GLOBALS['d_reply'] = function () {
	return d_resp( 200, array( array( 'id' => 'invBtc1', 'status' => 'Settled', 'amount' => '2.00', 'currency' => 'EUR', 'createdTime' => 1700000000, 'metadata' => array( 'referralCode' => 'D19833', 'type' => 'Coinsnap Bitcoin Voting' ) ) ) );
};
$r = d_page();
d_ok( 'BTCPay settings: the invoice links to the saved server', false !== strpos( $r['html'], 'href="https://btc.test/invoices/invBtc1"' ) && false === strpos( $r['html'], 'coincharge' ) );

// 5. The provider cannot be reached, answers with something that is not JSON, or refuses the key:
//    the page still renders and says the list could not be loaded.
$d_load_failed = 'The donations could not be loaded from';
$d_table_empty = function ( $html ) {
	return false !== strpos( $html, 'voting-list-table' ) && false !== strpos( $html, 'No donations found.' );
};
foreach ( array(
	'connection error'   => function () { return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ); },
	'HTML error page'    => function () { return d_resp( 502, '<html><body>502 Bad Gateway</body></html>' ); },
	'empty 401 reply'    => function () { return d_resp( 401, '' ); },
	'JSON 401 reply'     => function () { return d_resp( 401, array( 'message' => 'Unauthorized' ) ); },
	'JSON 500 reply'     => function () { return d_resp( 500, array( 'success' => false, 'message' => 'An error occurred while trying to get invoices.' ) ); },
) as $d_case => $d_reply ) {
	foreach ( array( 'coinsnap' => 'Coinsnap', 'btcpay' => 'BTCPay Server' ) as $d_provider => $d_label ) {
		d_settings( array( 'provider' => $d_provider, 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1', 'btcpay_url' => 'https://btc.test', 'btcpay_api_key' => 'btcpay-key', 'btcpay_store_id' => 'STORE2' ) );
		$GLOBALS['d_reply'] = $d_reply;
		$r = d_page();
		d_ok( "$d_provider, $d_case: no exception, no PHP warnings (" . $r['thrown'] . implode( ' | ', $r['warnings'] ) . ')', '' === $r['thrown'] && array() === $r['warnings'] );
		d_ok( "$d_provider, $d_case: error notice names the provider, table still shown", false !== strpos( $r['html'], $d_load_failed . ' ' . $d_label . '.' ) && $d_table_empty( $r['html'] ) );
	}
}

// 6. Coinsnap answers 404 "No invoices found." for a store without invoices: an empty list, not an error.
d_settings( array( 'provider' => 'coinsnap', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1' ) );
$GLOBALS['d_reply'] = function () {
	return d_resp( 404, array( 'success' => false, 'message' => 'No invoices found.' ) );
};
$r = d_page();
d_ok( 'coinsnap, no invoices yet: empty list without an error notice', '' === $r['thrown'] && array() === $r['warnings'] && $d_table_empty( $r['html'] ) && false === strpos( $r['html'], $d_load_failed ) );

// A BTCPay 404 means the store is unknown to that server: an error.
d_settings( array( 'provider' => 'btcpay', 'btcpay_url' => 'https://btc.test', 'btcpay_api_key' => 'btcpay-key', 'btcpay_store_id' => 'STORE2' ) );
$r = d_page();
d_ok( 'btcpay, 404: error notice', '' === $r['thrown'] && false !== strpos( $r['html'], $d_load_failed . ' BTCPay Server.' ) );

// 7. No AJAX action is registered to a method that does not exist.
global $wp_filter;
$d_broken = array();
foreach ( $wp_filter as $d_hook => $d_handlers ) {
	if ( 0 !== strpos( $d_hook, 'wp_ajax_' ) ) {
		continue;
	}
	foreach ( $d_handlers->callbacks as $d_priority ) {
		foreach ( $d_priority as $d_handler ) {
			$d_fn = $d_handler['function'];
			if ( is_array( $d_fn ) && is_object( $d_fn[0] ) && 0 === stripos( get_class( $d_fn[0] ), 'Bitcoin_' ) && ! is_callable( $d_fn ) ) {
				$d_broken[] = $d_hook;
			}
		}
	}
}
d_ok( 'every AJAX action of the Donations list has a handler (' . implode( ', ', $d_broken ) . ')', array() === $d_broken );

echo $GLOBALS['d_fail'] ? $GLOBALS['d_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['d_fail'] ) {
	exit( 1 );
}
