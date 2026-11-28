<?php
/**
 * Settings test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-voting/tests/settings-test.php
 *
 * Checks that the plugin reads its connection settings without PHP warnings when they are
 * missing or incomplete, that every save stores the full set of connection keys, and that
 * settings saved by version 1.3.0 are taken over once without registering a webhook.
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

// 3. Settings saved by version 1.3.0 ("payment_provider", "btcpay_host") are copied once to the names this version reads.
$s_adopt = function () {
	if ( function_exists( 'coinsnap_bitcoin_voting_adopt_130_settings' ) ) {
		coinsnap_bitcoin_voting_adopt_130_settings();
	}
	wp_cache_delete( 'alloptions', 'options' );
	return get_option( 'coinsnap_bitcoin_voting_options' );
};
$s_notice = function () use ( $s_plugin ) {
	ob_start();
	$s_plugin->webhookNotice();
	return ob_get_clean();
};
$s_130 = array(
	'log_level' => 'error', 'theme' => 'light', 'disable_webhook_verification' => true,
	'bitcoin_discount_enabled' => false, 'bitcoin_discount_type' => 'percentage', 'bitcoin_discount_value' => 0,
);
$s_130_btcpay   = array( 'payment_provider' => 'btcpay', 'coinsnap_api_key' => '', 'coinsnap_store_id' => '', 'btcpay_api_key' => 'btcpay-key', 'btcpay_store_id' => 'STORE2', 'btcpay_host' => 'https://btc.test/' ) + $s_130;
$s_130_coinsnap = array( 'payment_provider' => 'coinsnap', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1', 'btcpay_api_key' => '', 'btcpay_store_id' => '', 'btcpay_host' => '' ) + $s_130;
update_option( 'coinsnap_bitcoin_voting_webhook_secrets', array() );
update_option( 'cbv_webhook', array( 'id' => 'old', 'secret' => 'old-secret' ) ); // 1.3.0's webhook: not carried over

s_settings( $s_130_btcpay );
$GLOBALS['s_calls'] = array();
$s_new = $s_adopt();
$s_cfg = Coinsnap_Bitcoin_Voting_Security::config();
s_ok( '1.3.0 BTCPay: provider and server address are read', array( 'provider' => 'btcpay', 'url' => 'https://btc.test', 'store_id' => 'STORE2', 'api_key' => 'btcpay-key' ) === $s_cfg );
s_ok( '1.3.0 BTCPay: the 1.3.0 keys and other values stay', $s_130_btcpay === array_intersect_key( $s_new, $s_130_btcpay ) );
s_ok( '1.3.0 BTCPay: nothing is sent to the provider, no webhook is registered', array() === $GLOBALS['s_calls'] && '' === Coinsnap_Bitcoin_Voting_Security::get_secret( $s_cfg ) );
s_ok( '1.3.0 BTCPay: the "Connect webhook" notice is shown', false !== strpos( $s_notice(), 'Connect webhook' ) );
s_ok( '1.3.0 BTCPay: a second run changes nothing', $s_new === $s_adopt() );

s_settings( $s_130_coinsnap );
$GLOBALS['s_calls'] = array();
$s_new = $s_adopt();
$s_cfg = Coinsnap_Bitcoin_Voting_Security::config();
s_ok( '1.3.0 Coinsnap: provider, store and key are read', array( 'provider' => 'coinsnap', 'url' => 'https://app.coinsnap.io', 'store_id' => 'STORE1', 'api_key' => 'test-key' ) === $s_cfg );
s_ok( '1.3.0 Coinsnap: "provider" and "btcpay_url" are stored', 'coinsnap' === ( $s_new['provider'] ?? null ) && '' === ( $s_new['btcpay_url'] ?? null ) );
s_ok( '1.3.0 Coinsnap: nothing is sent to the provider, no webhook is registered', array() === $GLOBALS['s_calls'] && '' === Coinsnap_Bitcoin_Voting_Security::get_secret( $s_cfg ) );
s_ok( '1.3.0 Coinsnap: the "Connect webhook" notice is shown', false !== strpos( $s_notice(), 'Connect webhook' ) );

// A value saved by this version wins over the 1.3.0 keys left beside it.
$s_mixed = array( 'provider' => 'coinsnap', 'btcpay_url' => '', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1' ) + $s_130_btcpay;
s_settings( $s_mixed );
s_ok( 'saved by this version, 1.3.0 keys beside it: nothing changes', $s_mixed === $s_adopt() );
$s_mixed = array( 'provider' => 'btcpay', 'btcpay_url' => 'https://other.test' ) + $s_130_btcpay;
s_settings( $s_mixed );
s_ok( 'a BTCPay address saved by this version is not replaced', $s_mixed === $s_adopt() );

// Settings that never saw 1.3.0, and no settings at all, are left alone.
$s_main = array( 'provider' => 'coinsnap', 'theme' => 'light', 'coinsnap_store_id' => 'STORE1', 'btcpay_store_id' => '', 'btcpay_url' => '', 'ngrok_url' => '', 'coinsnap_api_key' => 'test-key', 'btcpay_api_key' => '' );
s_settings( $s_main );
s_ok( 'settings saved by this version only: nothing changes', $s_main === $s_adopt() );
s_settings( null );
s_ok( 'no settings: none are created', false === $s_adopt() );
s_ok( "1.3.0's webhook option is left alone", array( 'id' => 'old', 'secret' => 'old-secret' ) === get_option( 'cbv_webhook' ) );
delete_option( 'cbv_webhook' );

echo $GLOBALS['s_fail'] ? $GLOBALS['s_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['s_fail'] ) {
	exit( 1 );
}
