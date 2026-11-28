<?php
/**
 * Settings test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-voting/tests/settings-test.php
 *
 * Checks that the plugin reads its connection settings without PHP warnings when they are
 * missing or incomplete.
 * Nothing leaves the site (pre_http_request answers every request). The plugin's settings
 * and webhook secrets are put back at the end. Still: don't run it on a real site.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb;

$GLOBALS['s_fail']  = 0;
$GLOBALS['s_calls'] = array();

function s_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS['s_fail'] += $cond ? 0 : 1;
}

// Keep the site's own values and put them back however the test ends.
$s_keep = array();
foreach ( array( 'coinsnap_bitcoin_voting_options', 'coinsnap_bitcoin_voting_webhook_secrets' ) as $name ) {
	$s_keep[ $name ] = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A );
}
register_shutdown_function( function () use ( $s_keep ) {
	global $wpdb;
	foreach ( $s_keep as $name => $value ) {
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
		if ( is_array( $value ) ) {
			$wpdb->insert( $wpdb->options, array( 'option_name' => $name, 'option_value' => $value['option_value'], 'autoload' => $value['autoload'] ) );
		}
		wp_cache_delete( $name, 'options' );
	}
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
} );

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$GLOBALS['s_calls'][] = ( $args['method'] ?? 'GET' ) . ' ' . $url;
	return array( 'response' => array( 'code' => 401, 'message' => '' ), 'body' => '', 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
}, 1, 3 );

// Store the settings as they are, the way another plugin version left them: no sanitize callback, no hooks.
function s_settings( $value ) {
	global $wpdb;
	$wpdb->delete( $wpdb->options, array( 'option_name' => 'coinsnap_bitcoin_voting_options' ) );
	if ( null !== $value ) {
		$wpdb->insert( $wpdb->options, array( 'option_name' => 'coinsnap_bitcoin_voting_options', 'option_value' => maybe_serialize( $value ), 'autoload' => 'yes' ) );
	}
	wp_cache_delete( 'coinsnap_bitcoin_voting_options', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
}

/** Run $fn and return [its result, the PHP warnings it raised]. */
function s_watch( $fn ) {
	$warnings = array();
	set_error_handler( function ( $no, $str ) use ( &$warnings ) {
		$warnings[] = $str;
		return true;
	} );
	try {
		$result = $fn();
	} finally {
		restore_error_handler();
	}
	return array( $result, $warnings );
}

$s_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
wp_set_current_user( (int) ( $s_admins[0] ?? 0 ) );
s_ok( 'test runs as an administrator', current_user_can( 'manage_options' ) );

// 1. The connection check's own readers (API key, store ID, API URL) with missing or half-filled settings.
$s_plugin  = ( new ReflectionClass( 'Coinsnap_Bitcoin_Voting' ) )->newInstanceWithoutConstructor();
$s_readers = function () use ( $s_plugin ) {
	$out = array();
	foreach ( array( 'getApiKey', 'getStoreId', 'getApiUrl' ) as $method ) {
		$m = new ReflectionMethod( 'Coinsnap_Bitcoin_Voting', $method );
		$m->setAccessible( true );
		$out[ $method ] = $m->invoke( $s_plugin );
	}
	return $out;
};
foreach ( array(
	'no settings'               => array( null, array( 'getApiKey' => '', 'getStoreId' => '', 'getApiUrl' => 'https://app.coinsnap.io' ) ),
	'empty settings'            => array( array(), array( 'getApiKey' => '', 'getStoreId' => '', 'getApiUrl' => 'https://app.coinsnap.io' ) ),
	'BTCPay chosen, no details' => array( array( 'provider' => 'btcpay' ), array( 'getApiKey' => '', 'getStoreId' => '', 'getApiUrl' => '' ) ),
	'Coinsnap saved'            => array( array( 'provider' => 'coinsnap', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1' ), array( 'getApiKey' => 'test-key', 'getStoreId' => 'STORE1', 'getApiUrl' => 'https://app.coinsnap.io' ) ),
	'BTCPay saved'              => array( array( 'provider' => 'btcpay', 'btcpay_url' => 'https://btc.test/', 'btcpay_api_key' => 'btcpay-key', 'btcpay_store_id' => 'STORE2' ), array( 'getApiKey' => 'btcpay-key', 'getStoreId' => 'STORE2', 'getApiUrl' => 'https://btc.test' ) ),
) as $s_case => $s_data ) {
	s_settings( $s_data[0] );
	list( $s_got, $s_warnings ) = s_watch( $s_readers );
	s_ok( "connection check, $s_case: no PHP warnings (" . implode( ' | ', $s_warnings ) . ')', array() === $s_warnings );
	s_ok( "connection check, $s_case: values", $s_data[1] === $s_got );
}

// 2. "Generate API key" before the first save stores only the BTCPay URL: the saved settings are still complete.
$s_form = ( new ReflectionClass( 'Bitcoin_Voting_Settings' ) )->newInstanceWithoutConstructor();
s_settings( null );
$s_saved = $s_form->sanitize_options( array( 'btcpay_url' => 'https://btc.test', 'btcpay_api_key' => '', 'btcpay_store_id' => '' ) );
s_ok( 'BTCPay URL only: provider and store IDs are stored too', 'coinsnap' === ( $s_saved['provider'] ?? null ) && '' === ( $s_saved['coinsnap_store_id'] ?? null )
	&& '' === ( $s_saved['btcpay_store_id'] ?? null ) && 'https://btc.test' === ( $s_saved['btcpay_url'] ?? null ) && '' === ( $s_saved['coinsnap_api_key'] ?? null ) && '' === ( $s_saved['btcpay_api_key'] ?? null ) );
$s_saved = $s_form->sanitize_options( array() );
s_ok( 'empty save: all connection keys are stored', array() === array_diff( array( 'provider', 'coinsnap_store_id', 'coinsnap_api_key', 'btcpay_url', 'btcpay_store_id', 'btcpay_api_key' ), array_keys( $s_saved ) ) );
// A provider that was chosen before stays.
s_settings( array( 'provider' => 'btcpay', 'btcpay_url' => 'https://btc.test', 'btcpay_api_key' => 'btcpay-key', 'btcpay_store_id' => 'STORE2' ) );
$s_saved = $s_form->sanitize_options( array( 'btcpay_url' => 'https://btc.test' ) );
s_ok( 'BTCPay URL only, BTCPay already chosen: provider, store and key stay', 'btcpay' === ( $s_saved['provider'] ?? null ) && 'STORE2' === ( $s_saved['btcpay_store_id'] ?? null ) && 'btcpay-key' === ( $s_saved['btcpay_api_key'] ?? null ) );

echo $GLOBALS['s_fail'] ? $GLOBALS['s_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['s_fail'] ) {
	exit( 1 );
}
