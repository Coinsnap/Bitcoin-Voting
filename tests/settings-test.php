<?php
/**
 * Settings test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-voting/tests/settings-test.php
 *
 * Checks that the plugin reads its connection settings without PHP warnings when they are
 * missing or incomplete; that a save through the settings page (the shared core's form) keeps
 * stored keys, never prints them, drops a BTCPay key when the server address changes and refuses
 * a pasted BTCPay key that has not exactly the rights the plugin needs for the one store; and that settings saved by version 1.3.0
 * are used as they are, while settings saved under the older names ("provider", "btcpay_url")
 * are copied once, without registering a webhook.
 * Nothing leaves the site (pre_http_request answers every request). The plugin's settings
 * and webhook record are put back at the end. Still: don't run it on a real site.
 * The plugin's bundled coinsnap-core (1.3.0) must be the copy that runs on the site.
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
foreach ( array( 'coinsnap_bitcoin_voting_options', 'coinsnap_bitcoin_voting_webhook' ) as $name ) {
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
	// What coinsnap-core noted about the refused webhook attempts of this test.
	delete_transient( 'coinsnap-bitcoin-voting_webhook_backoff' );
	delete_transient( 'coinsnap-bitcoin-voting_webhook_error' );
} );
// The one check of the webhook on an administrator's first admin page after the update is not part of this test.
add_filter( 'pre_option_coinsnap_bitcoin_voting_webhook_checked', function () {
	return '1';
} );

// BTCPay answers what a key may do; everything else gets 401.
$GLOBALS['s_keys'] = array(
	'limited-key-0001'      => array( 'btcpay.store.cancreateinvoice:STORE2', 'btcpay.store.canviewinvoices:STORE2', 'btcpay.store.canviewstoresettings:STORE2', 'btcpay.store.webhooks.canmodifywebhooks:STORE2' ),
	'unrestricted-key-0002' => array( 'unrestricted' ),
	'otherstore-key-0003'   => array( 'btcpay.store.cancreateinvoice:STORE9', 'btcpay.store.canviewinvoices:STORE9', 'btcpay.store.canviewstoresettings:STORE9', 'btcpay.store.webhooks.canmodifywebhooks:STORE9' ),
	'toomuch-key-0004'      => array( 'btcpay.store.cancreateinvoice:STORE2', 'btcpay.store.canviewinvoices:STORE2', 'btcpay.store.canviewstoresettings:STORE2', 'btcpay.store.webhooks.canmodifywebhooks:STORE2', 'btcpay.store.canmodifystoresettings:STORE2' ),
);
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$auth = (string) ( ( (array) ( $args['headers'] ?? array() ) )['Authorization'] ?? '' );
	$GLOBALS['s_calls'][] = ( $args['method'] ?? 'GET' ) . ' ' . $url . ' ' . $auth;
	$code = 401;
	$body = '';
	if ( preg_match( '#^https://[a-z.]+/api/v1/api-keys/current$#', $url ) && isset( $GLOBALS['s_keys'][ substr( $auth, 6 ) ] ) ) {
		$code = 200;
		$body = wp_json_encode( array( 'permissions' => $GLOBALS['s_keys'][ substr( $auth, 6 ) ] ) );
	}
	return array( 'response' => array( 'code' => $code, 'message' => '' ), 'body' => $body, 'headers' => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ), 'cookies' => array() );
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
s_ok( 'the shared core that runs on the site can take payments for the plugin (1.3.0 or newer)', coinsnap_bitcoin_voting_core_ok() );

// 1. The plugin's reader of the connection settings with missing or half-filled settings.
$s_plugin = ( new ReflectionClass( 'Coinsnap_Bitcoin_Voting' ) )->newInstanceWithoutConstructor();
$s_cs     = 'https://app.coinsnap.io';
foreach ( array(
	'no settings'               => array( null, array( 'provider' => 'coinsnap', 'url' => $s_cs, 'store_id' => '', 'api_key' => '' ), false ),
	'empty settings'            => array( array(), array( 'provider' => 'coinsnap', 'url' => $s_cs, 'store_id' => '', 'api_key' => '' ), false ),
	'BTCPay chosen, no details' => array( array( 'payment_provider' => 'btcpay' ), array( 'provider' => 'btcpay', 'url' => '', 'store_id' => '', 'api_key' => '' ), false ),
	'Coinsnap saved'            => array( array( 'payment_provider' => 'coinsnap', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1' ), array( 'provider' => 'coinsnap', 'url' => $s_cs, 'store_id' => 'STORE1', 'api_key' => 'test-key' ), true ),
	'BTCPay saved'              => array( array( 'payment_provider' => 'btcpay', 'btcpay_host' => 'https://btc.test/', 'btcpay_api_key' => 'btcpay-key', 'btcpay_store_id' => 'STORE2' ), array( 'provider' => 'btcpay', 'url' => 'https://btc.test', 'store_id' => 'STORE2', 'api_key' => 'btcpay-key' ), true ),
	'BTCPay saved by 1.2.3, not copied yet' => array( array( 'provider' => 'btcpay', 'btcpay_url' => 'https://btc.test/', 'btcpay_api_key' => 'btcpay-key', 'btcpay_store_id' => 'STORE2' ), array( 'provider' => 'btcpay', 'url' => 'https://btc.test', 'store_id' => 'STORE2', 'api_key' => 'btcpay-key' ), true ),
	'a wrong type in the settings' => array( array( 'payment_provider' => array( 'btcpay' ), 'btcpay_host' => array( 'x' ) ), array( 'provider' => 'coinsnap', 'url' => $s_cs, 'store_id' => '', 'api_key' => '' ), false ),
) as $s_case => $s_data ) {
	s_settings( $s_data[0] );
	list( $s_got, $s_warnings ) = s_watch( function () {
		$cfg = Coinsnap_Bitcoin_Voting_Security::config();
		return array( $cfg, Coinsnap_Bitcoin_Voting_Security::is_configured( $cfg ) );
	} );
	s_ok( "connection settings, $s_case: no PHP warnings (" . implode( ' | ', $s_warnings ) . ')', array() === $s_warnings );
	s_ok( "connection settings, $s_case: values", array( $s_data[1], $s_data[2] ) === $s_got );
}

// 2. Saving through the settings form: the shared core's rules for saved settings.
$s_form = ( new ReflectionClass( 'Coinsnap_Bitcoin_Voting_Settings' ) )->newInstanceWithoutConstructor();
$s_form->register_settings(); // what admin_init does on a real admin request
$s_save = function ( array $fields ) {
	$GLOBALS['s_calls'] = array();
	update_option( 'coinsnap_bitcoin_voting_options', $fields );
	wp_cache_delete( 'alloptions', 'options' );
	return (array) get_option( 'coinsnap_bitcoin_voting_options' );
};
$s_form_fields = array( 'payment_provider' => 'btcpay', 'coinsnap_store_id' => 'STORE1', 'coinsnap_api_key' => '', 'btcpay_host' => 'https://btc.test', 'btcpay_api_key' => '', 'btcpay_store_id' => 'STORE2', 'theme' => 'dark', 'log_level' => 'error' );
$s_stored      = array( 'payment_provider' => 'btcpay', 'coinsnap_store_id' => 'STORE1', 'coinsnap_api_key' => 'coinsnap-key-9999', 'btcpay_host' => 'https://btc.test', 'btcpay_api_key' => 'limited-key-0001', 'btcpay_store_id' => 'STORE2', 'theme' => 'light', 'log_level' => 'error', 'ngrok_url' => 'https://tunnel.test' );

s_settings( $s_stored );
$s_saved = $s_save( $s_form_fields );
s_ok( 'save with empty key fields: both stored keys stay', 'coinsnap-key-9999' === ( $s_saved['coinsnap_api_key'] ?? null ) && 'limited-key-0001' === ( $s_saved['btcpay_api_key'] ?? null ) );
s_ok( 'save: the other fields are stored under the names of the form', 'btcpay' === ( $s_saved['payment_provider'] ?? null ) && 'https://btc.test' === ( $s_saved['btcpay_host'] ?? null ) && 'dark' === ( $s_saved['theme'] ?? null ) );
s_ok( 'save: the ngrok address the form did not send is kept', 'https://tunnel.test' === ( $s_saved['ngrok_url'] ?? null ) );

s_settings( $s_stored );
$s_saved = $s_save( array( 'disable_webhook_verification' => '1' ) + $s_form_fields );
s_ok( 'save: webhook verification cannot be switched off', false === ( $s_saved['disable_webhook_verification'] ?? null ) );

s_settings( $s_stored );
$s_saved = $s_save( array( 'btcpay_host' => 'https://evil.test' ) + $s_form_fields );
s_ok( 'new BTCPay address, key field empty: the stored key is gone (6.14)', '' === ( $s_saved['btcpay_api_key'] ?? null ) && 'https://evil.test' === ( $s_saved['btcpay_host'] ?? null ) );
s_ok( 'new BTCPay address: no request carries the old key', array() === preg_grep( '/limited-key-0001/', $GLOBALS['s_calls'] ) );

s_settings( array( 'btcpay_api_key' => '' ) + $s_stored );
$s_saved = $s_save( array( 'btcpay_api_key' => 'limited-key-0001' ) + $s_form_fields );
s_ok( 'pasted BTCPay key limited to the store: accepted', 'limited-key-0001' === ( $s_saved['btcpay_api_key'] ?? null ) );

s_settings( $s_stored );
$s_saved = $s_save( array( 'btcpay_api_key' => 'unrestricted-key-0002' ) + $s_form_fields );
s_ok( 'pasted unrestricted BTCPay key: refused, the stored key stays', 'limited-key-0001' === ( $s_saved['btcpay_api_key'] ?? null ) );
s_ok( 'pasted unrestricted BTCPay key: the admin is told', array() !== array_filter( get_settings_errors( 'coinsnap_bitcoin_voting_options' ), function ( $e ) {
	return 'btcpay_api_key' === $e['code'];
} ) );

s_settings( $s_stored );
$s_saved = $s_save( array( 'btcpay_api_key' => 'toomuch-key-0004' ) + $s_form_fields );
s_ok( 'pasted BTCPay key of the store with one more right than needed: refused', 'limited-key-0001' === ( $s_saved['btcpay_api_key'] ?? null ) );

s_settings( $s_stored );
$s_saved = $s_save( array( 'btcpay_api_key' => 'otherstore-key-0003' ) + $s_form_fields );
s_ok( 'pasted BTCPay key of another store: refused', 'limited-key-0001' === ( $s_saved['btcpay_api_key'] ?? null ) );

s_settings( $s_stored );
$s_saved = $s_save( array( 'btcpay_api_key' => 'unrestricted-key-0002', 'btcpay_host' => 'https://evil.test' ) + $s_form_fields );
s_ok( 'pasted refused key with a new address: the BTCPay connection stays as it was (address and key)', 'limited-key-0001' === ( $s_saved['btcpay_api_key'] ?? null ) && 'https://btc.test' === ( $s_saved['btcpay_host'] ?? null ) );
s_ok( 'pasted refused key with a new address: the stored key was not sent to the new address', array() === preg_grep( '/limited-key-0001/', $GLOBALS['s_calls'] ) );

// The settings page never prints a stored key (only its last four characters).
s_settings( $s_stored );
ob_start();
list( , $s_warnings ) = s_watch( function () use ( $s_form ) {
	$s_form->render_settings_page();
} );
$s_html = ob_get_clean();
s_ok( 'settings page: rendered by the shared core, no PHP warnings (' . implode( ' | ', $s_warnings ) . ')', false !== strpos( $s_html, 'csc-settings-page' ) && array() === $s_warnings );
s_ok( 'settings page: no stored API key in the HTML', false === strpos( $s_html, 'coinsnap-key-9999' ) && false === strpos( $s_html, 'limited-key-0001' ) );
s_ok( 'settings page: the last four characters show that a key is saved', false !== strpos( $s_html, '9999' ) && false !== strpos( $s_html, '0001' ) );
s_ok( 'settings page: no switch to turn webhook verification off', false === strpos( $s_html, 'disable_webhook_verification' ) );
wp_set_current_user( 0 );
$s_denied = false;
add_filter( 'wp_die_handler', $s_die = function () use ( &$s_denied ) {
	return function () use ( &$s_denied ) {
		$s_denied = true;
		throw new Exception( 'wp_die' );
	};
} );
ob_start();
try {
	$s_form->render_settings_page();
} catch ( Exception $e ) {
	unset( $e );
}
$s_html = ob_get_clean();
remove_filter( 'wp_die_handler', $s_die );
s_ok( 'settings page: refused without the manage_options capability, nothing printed', $s_denied && '' === $s_html );
wp_set_current_user( (int) ( $s_admins[0] ?? 0 ) );

// 3. Settings saved by other versions. The copy runs on plugins_loaded, before the settings form is registered.
unregister_setting( 'coinsnap-bitcoin-voting_settings_group', 'coinsnap_bitcoin_voting_options' );
$s_adopt = function ( $from_dev_build = false ) {
	$GLOBALS['s_calls'] = array();
	coinsnap_bitcoin_voting_adopt_settings( $from_dev_build );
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
update_option( 'coinsnap_bitcoin_voting_webhook', array() );
update_option( 'cbv_webhook', array( 'id' => 'old', 'secret' => 'old-secret' ) ); // 1.3.0's webhook: not carried over

// Version 1.3.0 used the names this version reads: nothing to copy.
s_settings( $s_130_btcpay );
$s_new = $s_adopt();
$s_cfg = Coinsnap_Bitcoin_Voting_Security::config();
s_ok( '1.3.0 BTCPay: provider and server address are read', array( 'provider' => 'btcpay', 'url' => 'https://btc.test', 'store_id' => 'STORE2', 'api_key' => 'btcpay-key' ) === $s_cfg );
s_ok( '1.3.0 BTCPay: the settings are not changed', $s_130_btcpay === $s_new );
s_ok( '1.3.0 BTCPay: nothing is sent to the provider, no webhook is registered', array() === $GLOBALS['s_calls'] && ! \CoinsnapCore\Webhook\Registrar::is_connected( coinsnap_bitcoin_voting_plugin_instance() ) );
s_ok( '1.3.0 BTCPay: the "Connect webhook" notice is shown', false !== strpos( $s_notice(), 'Connect webhook' ) );

s_settings( $s_130_coinsnap );
$s_new = $s_adopt();
$s_cfg = Coinsnap_Bitcoin_Voting_Security::config();
s_ok( '1.3.0 Coinsnap: provider, store and key are read', array( 'provider' => 'coinsnap', 'url' => 'https://app.coinsnap.io', 'store_id' => 'STORE1', 'api_key' => 'test-key' ) === $s_cfg );
s_ok( '1.3.0 Coinsnap: the settings are not changed', $s_130_coinsnap === $s_new );
s_ok( '1.3.0 Coinsnap: nothing is sent to the provider, no webhook is registered', array() === $GLOBALS['s_calls'] && ! \CoinsnapCore\Webhook\Registrar::is_connected( coinsnap_bitcoin_voting_plugin_instance() ) );
s_ok( '1.3.0 Coinsnap: the "Connect webhook" notice is shown', false !== strpos( $s_notice(), 'Connect webhook' ) );
s_ok( '1.3.0: the switched-off webhook verification it stored is ignored', false === \CoinsnapCore\Admin\SettingsPage::get_settings_for( coinsnap_bitcoin_voting_plugin_instance() )['disable_webhook_verification'] );

// Versions up to 1.2.3 used "provider" and "btcpay_url": copied once to the names of the settings page.
$s_123 = array( 'provider' => 'btcpay', 'theme' => 'dark', 'coinsnap_store_id' => '', 'coinsnap_api_key' => '', 'btcpay_store_id' => 'STORE2', 'btcpay_url' => 'https://btc.test/', 'btcpay_api_key' => 'btcpay-key' );
s_settings( $s_123 );
$s_new = $s_adopt();
s_ok( '1.2.3 BTCPay: provider and server address are copied', 'btcpay' === ( $s_new['payment_provider'] ?? null ) && 'https://btc.test' === ( $s_new['btcpay_host'] ?? null ) );
s_ok( '1.2.3 BTCPay: the key, the store and the old names stay', $s_123 === array_intersect_key( $s_new, $s_123 ) );
s_ok( '1.2.3 BTCPay: nothing is sent to the provider, no webhook is registered', array() === $GLOBALS['s_calls'] && ! \CoinsnapCore\Webhook\Registrar::is_connected( coinsnap_bitcoin_voting_plugin_instance() ) );
s_ok( '1.2.3 BTCPay: a second run changes nothing', $s_new === $s_adopt() );
s_ok( '1.2.3 BTCPay: the settings page shows BTCPay Server', 'btcpay' === \CoinsnapCore\Admin\SettingsPage::get_settings_for( coinsnap_bitcoin_voting_plugin_instance() )['payment_provider'] );

// Both sets of names side by side. On a site that never ran a 1.3.1 development build the old names
// are leftovers of 1.2.3 and the names of 1.3.0 win; a development build was using the old names.
$s_both = array( 'provider' => 'coinsnap', 'btcpay_url' => '', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1' ) + $s_130_btcpay;
s_settings( $s_both );
s_ok( '1.3.0 settings with leftovers of 1.2.3: nothing changes', $s_both === $s_adopt( false ) );
s_settings( $s_both );
$s_new = $s_adopt( true );
s_ok( 'development build: the provider it used wins', 'coinsnap' === ( $s_new['payment_provider'] ?? null ) && '' === ( $s_new['btcpay_host'] ?? null ) );
s_ok( 'development build: nothing is sent to the provider', array() === $GLOBALS['s_calls'] );

s_settings( null );
s_ok( 'no settings: none are created', false === $s_adopt() );
s_ok( "copying the settings leaves 1.3.0's webhook option alone (the update to coinsnap-core removes it, see core-upgrade-test.php)", array( 'id' => 'old', 'secret' => 'old-secret' ) === get_option( 'cbv_webhook' ) );
delete_option( 'cbv_webhook' );

echo $GLOBALS['s_fail'] ? $GLOBALS['s_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['s_fail'] ) {
	exit( 1 );
}
