<?php
/**
 * Transactions admin page test, run inside a throwaway WordPress with the plugin active:
 *   wp eval-file wp-content/plugins/coinsnap-bitcoin-voting/tests/transactions-page-test.php
 *
 * The page (named "Donations" before) lists the paid votes from the plugin's own table. Opens it
 * with settings that are missing, half filled, stored by version 1.3.0 or by 1.2.3, and checks
 * that it renders without PHP warnings and never calls the payment provider. Then checks what
 * is listed: paid votes of this version and of version 1.3.0, not unpaid invoices, with every
 * value escaped, and with invoice links to the Coinsnap app or the merchant's own BTCPay Server.
 * Every outgoing request is recorded and refused; nothing leaves the site. The plugin's settings
 * are put back and the test rows removed at the end. Still: don't run it on a real site.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wpdb;

$GLOBALS['d_fail']  = 0;
$GLOBALS['d_calls'] = array();

function d_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS['d_fail'] += $cond ? 0 : 1;
}

$d_table = $wpdb->prefix . 'voting_payments';

// Keep the site's own settings and put them back however the test ends; remove the test rows.
$d_keep = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", 'coinsnap_bitcoin_voting_options' ), ARRAY_A );
register_shutdown_function( function () use ( $d_keep, $d_table ) {
	global $wpdb;
	$wpdb->delete( $wpdb->options, array( 'option_name' => 'coinsnap_bitcoin_voting_options' ) );
	if ( is_array( $d_keep ) ) {
		$wpdb->insert( $wpdb->options, array( 'option_name' => 'coinsnap_bitcoin_voting_options', 'option_value' => $d_keep['option_value'], 'autoload' => $d_keep['autoload'] ) );
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE payment_id LIKE %s', $d_table, 'tptest%' ) );
	wp_cache_delete( 'coinsnap_bitcoin_voting_options', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
} );

// The page must not need the payment provider: every outgoing request is recorded and fails.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$GLOBALS['d_calls'][] = $url;
	return new WP_Error( 'http_request_failed', 'offline test' );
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

/** Render the page. Returns the HTML, PHP warnings and the exception, if any. */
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
		( new Coinsnap_Bitcoin_Voting_Donation_List() )->render_donations_page();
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

$d_not_connected = 'The payment provider is not connected yet';

// 1. The page renders whatever the settings look like, and never asks the payment provider.
foreach ( array(
	'no settings'                   => array( null, true ),
	'empty settings'                => array( array(), true ),
	'BTCPay chosen, no details'     => array( array( 'payment_provider' => 'btcpay' ), true ),
	'1.3.0 BTCPay settings'         => array( array( 'payment_provider' => 'btcpay', 'coinsnap_api_key' => '', 'coinsnap_store_id' => '', 'btcpay_api_key' => 'btcpay-key', 'btcpay_store_id' => 'STORE2', 'btcpay_host' => 'https://btc.test', 'log_level' => 'error', 'theme' => 'light' ), false ),
	'1.3.0 Coinsnap settings'       => array( array( 'payment_provider' => 'coinsnap', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1', 'btcpay_api_key' => '', 'btcpay_store_id' => '', 'btcpay_host' => '', 'log_level' => 'error', 'theme' => 'light' ), false ),
	'1.2.3 BTCPay settings'         => array( array( 'provider' => 'btcpay', 'btcpay_url' => 'https://btc.test/', 'btcpay_api_key' => 'btcpay-key', 'btcpay_store_id' => 'STORE2', 'coinsnap_api_key' => '', 'coinsnap_store_id' => '' ), false ),
	'settings that are not an array' => array( 'broken', true ),
) as $d_case => $d_data ) {
	d_settings( $d_data[0] );
	$r = d_page();
	d_ok( "$d_case: no PHP warnings (" . implode( ' | ', $r['warnings'] ) . ')', array() === $r['warnings'] );
	d_ok( "$d_case: no exception (" . $r['thrown'] . ')', '' === $r['thrown'] );
	d_ok( "$d_case: the payment provider is not called", array() === $GLOBALS['d_calls'] );
	d_ok( "$d_case: the table is shown", false !== strpos( $r['html'], 'voting-list-table' ) && false !== strpos( $r['html'], '<h1>Transactions</h1>' ) );
	d_ok( "$d_case: 'not connected' notice " . ( $d_data[1] ? 'shown' : 'not shown' ), $d_data[1] === ( false !== strpos( $r['html'], $d_not_connected ) ) );
}

// 2. What is listed.
$d_poll = wp_insert_post( array( 'post_type' => 'coinsnap-polls', 'post_status' => 'publish', 'post_title' => 'Meetup <b>topic</b>' ) );
$d_row  = function ( array $fields ) use ( $d_table, $d_poll ) {
	global $wpdb;
	$wpdb->insert( $d_table, $fields + array( 'poll_id' => (string) $d_poll, 'option_id' => 2, 'option_title' => 'Mining', 'status' => 'completed' ) );
};
// A vote paid with this version: amount, voter name.
$d_row( array( 'payment_id' => 'tptestPaid1', 'amount' => 1000, 'currency' => 'SATS', 'created_at' => '2026-11-30 10:00:00',
	'donor_data' => wp_json_encode( array( 'public_donor' => 1, 'donor' => array( 'first_name' => 'Jane', 'last_name' => '<script>alert(1)</script>', 'email' => 'jane@example.com' ) ) ) ) );
// A vote recorded by version 1.3.0: no amount, no voter data.
$wpdb->query( $wpdb->prepare( "INSERT INTO %i (payment_id, poll_id, option_id, option_title, status, created_at) VALUES ('tptestLive130', %s, 1, 'Lightning', 'completed', '2026-07-10 09:00:00')", $d_table, (string) $d_poll ) );
// An invoice that was never paid, and a leftover row without a poll (donation popup of old versions).
$d_row( array( 'payment_id' => 'tptestUnpaid', 'amount' => 1000, 'currency' => 'SATS', 'status' => 'pending' ) );
$d_row( array( 'payment_id' => 'tptestNoPoll', 'poll_id' => '', 'option_id' => 0, 'option_title' => '' ) );
// Values that came from a visitor or the provider are escaped.
$d_row( array( 'payment_id' => 'tptestEvil"><i>x', 'option_title' => '<img src=x onerror=alert(2)>', 'amount' => 21, 'currency' => 'SATS', 'created_at' => '2026-11-29 10:00:00' ) );

d_settings( array( 'payment_provider' => 'coinsnap', 'coinsnap_api_key' => 'test-key', 'coinsnap_store_id' => 'STORE1' ) );
$r = d_page();
d_ok( 'list: no PHP warnings, no exception, no request (' . $r['thrown'] . implode( ' | ', $r['warnings'] ) . ')', '' === $r['thrown'] && array() === $r['warnings'] && array() === $GLOBALS['d_calls'] );
d_ok( 'list: the paid vote is listed with its amount', false !== strpos( $r['html'], 'tptestPaid1' ) && false !== strpos( $r['html'], '1,000 sats' ) );
d_ok( 'list: poll title and option, escaped', false !== strpos( $r['html'], 'Meetup &lt;b&gt;topic&lt;/b&gt;: Mining' ) );
d_ok( 'list: the voter name, escaped', false !== strpos( $r['html'], 'Jane &lt;script&gt;alert(1)&lt;/script&gt;' ) && false === strpos( $r['html'], '<script>alert(1)' ) );
d_ok( 'list: the e-mail address of the voter is not shown', false === strpos( $r['html'], 'jane@example.com' ) );
d_ok( 'list: a vote recorded by version 1.3.0 is listed, without an amount', 1 === preg_match( '#2026-07-10 09:00:00</td>\s*<td>-</td>\s*<td>[^<]*Lightning</td>#', $r['html'] ) && false !== strpos( $r['html'], 'tptestLive130' ) );
d_ok( 'list: an unpaid invoice is not listed', false === strpos( $r['html'], 'tptestUnpaid' ) );
d_ok( 'list: a row without a poll is not listed', false === strpos( $r['html'], 'tptestNoPoll' ) );
d_ok( 'list: option title and invoice ID from outside are escaped', false === strpos( $r['html'], '<img src=x' ) && false === strpos( $r['html'], '"><i>x' ) );
d_ok( 'list: Coinsnap invoices link to the Coinsnap app', false !== strpos( $r['html'], 'href="https://app.coinsnap.io/transactions/tptestPaid1"' ) );
d_ok( 'list: newest first', strpos( $r['html'], 'tptestPaid1' ) < strpos( $r['html'], 'tptestLive130' ) );
d_ok( 'list: no API key or store ID on the page', false === strpos( $r['html'], 'test-key' ) && false === strpos( $r['html'], 'STORE1' ) );

d_settings( array( 'payment_provider' => 'btcpay', 'btcpay_host' => 'https://btc.test/', 'btcpay_api_key' => 'btcpay-key', 'btcpay_store_id' => 'STORE2' ) );
$r = d_page();
d_ok( 'BTCPay: the invoice links to the saved server', false !== strpos( $r['html'], 'href="https://btc.test/invoices/tptestPaid1"' ) && false === strpos( $r['html'], 'app.coinsnap.io' ) );
d_ok( 'BTCPay: link to the store\'s invoices', false !== strpos( $r['html'], 'https://btc.test/stores/STORE2/invoices' ) );
d_ok( 'BTCPay: no API key on the page, no request', false === strpos( $r['html'], 'btcpay-key' ) && array() === $GLOBALS['d_calls'] );

// 3. Pages of 20.
for ( $i = 1; $i <= 24; $i++ ) {
	$d_row( array( 'payment_id' => sprintf( 'tptestPage%02d', $i ), 'amount' => $i, 'currency' => 'SATS', 'created_at' => sprintf( '2026-01-%02d 08:00:00', $i ) ) );
}
$d_fetch = new ReflectionMethod( 'Coinsnap_Bitcoin_Voting_Donation_List', 'fetch_transactions' );
$d_fetch->setAccessible( true );
$d_list  = new Coinsnap_Bitcoin_Voting_Donation_List();
$d_first = $d_fetch->invoke( $d_list, 1 );
$d_total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'completed' AND poll_id <> '' AND poll_id <> '0'", $d_table ) );
$d_last  = $d_fetch->invoke( $d_list, (int) ceil( $d_total / 20 ) );
d_ok( 'pages: 20 rows on the first page, the total counts paid votes only', 20 === count( $d_first['rows'] ) && $d_total === $d_first['total'] && $d_total >= 27 );
d_ok( 'pages: the last page holds the rest', count( $d_last['rows'] ) === ( $d_total % 20 ?: 20 ) );

// 4. Only administrators see the page.
wp_set_current_user( 0 );
$r = d_page();
d_ok( 'logged out: nothing is printed', '' === trim( $r['html'] ) );
wp_set_current_user( (int) ( $d_admins[0] ?? 0 ) );
wp_delete_post( $d_poll, true );

// 5. No AJAX action is registered to a method that does not exist.
global $wp_filter;
$d_broken = array();
foreach ( $wp_filter as $d_hook => $d_handlers ) {
	if ( 0 !== strpos( $d_hook, 'wp_ajax_' ) ) {
		continue;
	}
	foreach ( $d_handlers->callbacks as $d_priority ) {
		foreach ( $d_priority as $d_handler ) {
			$d_fn = $d_handler['function'];
			if ( is_array( $d_fn ) && is_object( $d_fn[0] ) && false !== stripos( get_class( $d_fn[0] ), 'Bitcoin_Voting' ) && ! is_callable( $d_fn ) ) {
				$d_broken[] = $d_hook;
			}
		}
	}
}
d_ok( 'every AJAX action of the plugin has a handler (' . implode( ', ', $d_broken ) . ')', array() === $d_broken );
d_ok( 'no AJAX action for logged-out visitors', array() === array_filter( array_keys( $wp_filter ), function ( $hook ) {
	return 0 === strpos( $hook, 'wp_ajax_nopriv_' ) && false !== strpos( $hook, 'voting' );
} ) );

echo $GLOBALS['d_fail'] ? $GLOBALS['d_fail'] . " failed\n" : "all passed\n";
if ( $GLOBALS['d_fail'] ) {
	exit( 1 );
}
