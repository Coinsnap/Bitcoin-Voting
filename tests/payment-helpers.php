<?php
/**
 * Shared by the plain-PHP payment tests (not a test itself): a fake Coinsnap and BTCPay Server behind
 * pre_http_request, the settings, a poll, webhook signatures and the stored vote rows.
 * Loads tests/wp-stubs.php and then the plugin. Nothing leaves the machine.
 */
if ( PHP_SAPI !== 'cli' ) {
	exit;
}
// phpcs:ignoreFile -- test helpers.

$pt_boot = empty( $GLOBALS['stub_no_boot'] );
$GLOBALS['stub_no_boot'] = true;
require_once __DIR__ . '/wp-stubs.php';

const PT_CS_KEY      = 'pt-coinsnap-key-7Hq2';
const PT_BTC_KEY     = 'pt-btcpay-key-9Wd4';
const PT_CS_STORE    = 'PTSTORECS';
const PT_BTC_STORE   = 'PTSTOREBTC';
const PT_BTC_HOST    = 'https://btcpay.pt.test';
const PT_CS_SECRET   = 'pt-webhook-secret-coinsnap-51aa';
const PT_BTC_SECRET  = 'pt-webhook-secret-btcpay-93bc';
const PT_EUR_PER_BTC = 50000.0;

$GLOBALS['pt_pass']      = 0;
$GLOBALS['pt_fail']      = 0;
$GLOBALS['pt_invoices']  = array();   // id => invoice as the API reports it
$GLOBALS['pt_requests']  = array();   // every outgoing request
$GLOBALS['pt_api_down']  = false;     // GET invoice answers 500
$GLOBALS['pt_rates_ok']  = true;
$GLOBALS['pt_next_post'] = null;      // array( code, body ) for the next POST /invoices
$GLOBALS['pt_seq']       = 0;
// What BTCPay Server says the saved key may do: the four store permissions the plugin asks for, for this store only.
$GLOBALS['pt_key_permissions'] = array_map( function ( $p ) { return $p . ':' . PT_BTC_STORE; }, array( 'btcpay.store.cancreateinvoice', 'btcpay.store.canviewinvoices', 'btcpay.store.canviewstoresettings', 'btcpay.store.webhooks.canmodifywebhooks' ) );

function pt_ok( string $name, bool $cond, string $detail = '' ): void {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . ( $cond || '' === $detail ? '' : ' -- ' . $detail ) . "\n";
	$GLOBALS[ $cond ? 'pt_pass' : 'pt_fail' ]++;
}

function pt_done(): void {
	if ( $GLOBALS['stub_unhandled_http'] ) {
		pt_ok( 'no request left the fake API', false, implode( ', ', array_unique( $GLOBALS['stub_unhandled_http'] ) ) );
	}
	echo "\n" . $GLOBALS['pt_pass'] . ' passed, ' . $GLOBALS['pt_fail'] . " failed\n";
	exit( $GLOBALS['pt_fail'] > 0 ? 1 : 0 );
}

/** The fake payment servers and rate services. */
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$host   = (string) parse_url( $url, PHP_URL_HOST );
	$path   = (string) parse_url( $url, PHP_URL_PATH );
	$body   = json_decode( (string) ( $args['body'] ?? '' ), true );
	$GLOBALS['pt_requests'][] = array( 'method' => $method, 'host' => $host, 'path' => $path, 'headers' => (array) ( $args['headers'] ?? array() ), 'body' => $body, 'raw' => (string) ( $args['body'] ?? '' ) );

	if ( 'api.coingecko.com' === $host ) {
		return $GLOBALS['pt_rates_ok']
			? stub_http_response( 200, array( 'rates' => array( 'btc' => array( 'value' => 1 ), 'sats' => array( 'value' => 100000000 ), 'eur' => array( 'value' => PT_EUR_PER_BTC ), 'usd' => array( 'value' => 60000.0 ) ) ) )
			: stub_http_response( 429, '' );
	}
	if ( 'api.kraken.com' === $host ) {
		return $GLOBALS['pt_rates_ok']
			? stub_http_response( 200, array( 'error' => array(), 'result' => array( 'XXBTZEUR' => array( 'c' => array( '50000.00000', '0.1' ) ), 'XXBTZUSD' => array( 'c' => array( '60000.00000', '0.1' ) ) ) ) )
			: stub_http_response( 429, '' );
	}

	$btc = 'btcpay.pt.test' === $host;
	if ( ! $btc && 'app.coinsnap.io' !== $host ) {
		return new WP_Error( 'http_request_failed', 'offline' );
	}
	if ( '/api/v1/api-keys/current' === $path ) {
		return stub_http_response( 200, array( 'permissions' => $GLOBALS['pt_key_permissions'] ) );
	}
	if ( $btc && '/api/v1/stores' === $path ) {
		return ( (string) ( $args['headers']['Authorization'] ?? '' ) === 'token ' . PT_BTC_KEY )
			? stub_http_response( 200, array( array( 'id' => PT_BTC_STORE, 'name' => 'Test store' ) ) )
			: stub_http_response( 401, array( 'message' => 'Unauthorized' ) );
	}
	$base = '/api/v1/stores/' . ( $btc ? PT_BTC_STORE : PT_CS_STORE );
	if ( 0 !== strpos( $path, $base ) ) {
		return stub_http_response( 0 === strpos( $path, '/api/stores/' ) ? 404 : 401, array( 'message' => 'Unauthorized' ) );
	}
	$key_sent = $btc ? (string) ( $args['headers']['Authorization'] ?? '' ) : (string) ( $args['headers']['x-api-key'] ?? $args['headers']['X-Api-Key'] ?? '' );
	if ( $key_sent !== ( $btc ? 'token ' . PT_BTC_KEY : PT_CS_KEY ) ) {
		return stub_http_response( 401, array( 'message' => 'Unauthorized' ) );
	}
	$rest = (string) substr( $path, strlen( $base ) );

	if ( '' === $rest && 'GET' === $method ) {
		return stub_http_response( 200, array( 'id' => $btc ? PT_BTC_STORE : PT_CS_STORE, 'name' => 'Test store' ) );
	}
	if ( '/payment-methods' === $rest ) {
		return stub_http_response( 200, $GLOBALS['pt_store_methods'] ?? array( array( 'paymentMethodId' => 'BTC-LN', 'enabled' => true ), array( 'paymentMethodId' => 'BTC-CHAIN', 'enabled' => true ) ) );
	}
	if ( 0 === strpos( $rest, '/webhooks' ) ) {
		return pt_webhook_api( $btc, $method, (string) substr( $rest, 9 ), is_array( $body ) ? $body : array() );
	}
	if ( 'POST' === $method && '/invoices' === $rest ) {
		if ( is_array( $GLOBALS['pt_next_post'] ) ) {
			$r = $GLOBALS['pt_next_post'];
			$GLOBALS['pt_next_post'] = null;
			return stub_http_response( $r[0], $r[1] );
		}
		$id  = 'ptInv' . ( ++$GLOBALS['pt_seq'] ) . ( $btc ? 'B' : 'C' );
		$inv = array( 'id' => $id, 'status' => 'New', 'additionalStatus' => 'None', 'currency' => $body['currency'] ?? '', 'metadata' => (array) ( $body['metadata'] ?? array() ), 'checkoutLink' => 'https://pay.pt.test/i/' . $id );
		if ( $btc ) {
			$inv += array( 'amount' => (string) ( $body['amount'] ?? '' ), 'createdTime' => time() );
		} else {
			// Coinsnap reports the amount in sats (amount) and in the invoice currency (invoiceAmount).
			$inv += array(
				'amount' => $body['amount'] ?? 0, 'invoiceAmount' => $body['amount'] ?? 0, 'createdAt' => time(),
				'lightningInvoice' => 'lnbc1pt' . strtolower( $id ), 'onchainAddress' => 'bc1qptaddress000001',
				'qrCodes' => array( 'lightningQR' => 'data:image/png;base64,TE4=', 'bitcoinQR' => 'data:image/png;base64,QlRD' ),
			);
		}
		$GLOBALS['pt_invoices'][ $id ] = $inv;
		return stub_http_response( 200, $inv );
	}
	if ( 'GET' === $method && preg_match( '#^/invoices/([A-Za-z0-9_-]+)/payment-methods$#', $rest, $m ) ) {
		return stub_http_response( 200, array(
			array( 'paymentMethodId' => 'BTC-CHAIN', 'destination' => 'bc1qptbtcpay000001', 'paymentLink' => 'bitcoin:bc1qptbtcpay000001?amount=0.000021' ),
			array( 'paymentMethodId' => 'BTC-LN', 'destination' => 'lnbc1ptbtcpay' . strtolower( $m[1] ), 'paymentLink' => 'lightning:lnbc1ptbtcpay' . strtolower( $m[1] ) ),
		) );
	}
	if ( 'GET' === $method && preg_match( '#^/invoices/([A-Za-z0-9_-]+)$#', $rest, $m ) ) {
		if ( $GLOBALS['pt_api_down'] ) {
			return stub_http_response( 500, array( 'message' => 'down' ) );
		}
		if ( isset( $GLOBALS['pt_invoices'][ $m[1] ] ) ) {
			return stub_http_response( 200, $GLOBALS['pt_invoices'][ $m[1] ] );
		}
		return $btc ? stub_http_response( 404, '' ) : stub_http_response( 400, array( 'message' => 'Invoice not found' ) );
	}
	return stub_http_response( 404, '' );
}, PHP_INT_MAX, 3 );

/** The webhooks of the fake store: $GLOBALS['pt_webhooks'][provider][id] = array( url, secret, events ). */
$GLOBALS['pt_webhooks']      = array( 'coinsnap' => array(), 'btcpay' => array() );
$GLOBALS['pt_webhooks_fail'] = null; // array( code, body [, method] ): every webhook call (of that method) answers this
function pt_webhook_api( bool $btc, string $method, string $rest, array $body ) {
	$p = $btc ? 'btcpay' : 'coinsnap';
	if ( is_array( $GLOBALS['pt_webhooks_fail'] ) && ( ! isset( $GLOBALS['pt_webhooks_fail'][2] ) || $GLOBALS['pt_webhooks_fail'][2] === $method ) ) {
		return 0 === $GLOBALS['pt_webhooks_fail'][0] ? new WP_Error( 'http_request_failed', 'timeout' ) : stub_http_response( $GLOBALS['pt_webhooks_fail'][0], $GLOBALS['pt_webhooks_fail'][1] );
	}
	$hooks = &$GLOBALS['pt_webhooks'][ $p ];
	$view  = function ( string $id ) use ( &$hooks, $btc ) {
		$w = $hooks[ $id ];
		return $btc
			? array( 'id' => $id, 'url' => $w['url'], 'enabled' => true, 'authorizedEvents' => array( 'everything' => false, 'specificEvents' => $w['events'] ) )
			: array( 'id' => $id, 'url' => $w['url'], 'events' => $w['events'] );
	};
	$events = $btc ? (array) ( $body['authorizedEvents']['specificEvents'] ?? array() ) : (array) ( $body['events'] ?? $body['authorizedEvents']['specificEvents'] ?? array() );
	if ( '' === $rest && 'GET' === $method ) {
		if ( ! $btc && array() === $hooks ) {
			return stub_http_response( 400, array( 'message' => 'No webhooks found.' ) );
		}
		return stub_http_response( 200, array_map( $view, array_map( 'strval', array_keys( $hooks ) ) ) );
	}
	if ( '' === $rest && 'POST' === $method ) {
		$id           = 'wh' . ( ++$GLOBALS['pt_seq'] );
		$secret       = is_string( $body['secret'] ?? null ) && '' !== $body['secret'] ? $body['secret'] : 'generated-secret-' . $id;
		$hooks[ $id ] = array( 'url' => (string) ( $body['url'] ?? '' ), 'secret' => $secret, 'events' => $events );
		return stub_http_response( 200, $view( $id ) + array( 'secret' => $secret ) );
	}
	$id = ltrim( $rest, '/' );
	if ( ! isset( $hooks[ $id ] ) ) {
		return $btc ? stub_http_response( 404, '' ) : stub_http_response( 400, array( 'message' => "Webhook doesn't exist" ) );
	}
	if ( 'GET' === $method ) {
		return stub_http_response( 200, $view( $id ) );
	}
	if ( 'PUT' === $method ) {
		$hooks[ $id ]['url']    = (string) ( $body['url'] ?? $hooks[ $id ]['url'] );
		$hooks[ $id ]['events'] = $events ? $events : $hooks[ $id ]['events'];
		if ( is_string( $body['secret'] ?? null ) && '' !== $body['secret'] ) {
			$hooks[ $id ]['secret'] = $body['secret'];
		}
		return stub_http_response( 200, $view( $id ) );
	}
	if ( 'DELETE' === $method ) {
		unset( $hooks[ $id ] );
		return stub_http_response( 200, '' );
	}
	return stub_http_response( 405, '' );
}

/** Save the connection settings for one provider (both providers' credentials are stored, as on a real site). */
function pt_settings( string $provider, array $more = array() ): void {
	update_option( 'coinsnap_bitcoin_voting_options', array_merge( array(
		'payment_provider'  => $provider,
		'coinsnap_store_id' => PT_CS_STORE,
		'coinsnap_api_key'  => PT_CS_KEY,
		'btcpay_host'       => PT_BTC_HOST,
		'btcpay_store_id'   => PT_BTC_STORE,
		'btcpay_api_key'    => PT_BTC_KEY,
		'log_level'         => 'info',
	), $more ) );
}

/** A published, active poll. $meta overrides the poll's settings (keys without the _coinsnap_bitcoin_voting_polls_ prefix). */
function pt_poll( array $meta = array(), string $title = 'Best wallet' ): int {
	$id = wp_insert_post( array( 'post_title' => $title, 'post_status' => 'publish', 'post_type' => 'coinsnap-polls' ) );
	foreach ( array_merge( array( 'active' => '1', 'option_1' => 'Alpha', 'option_2' => 'Beta', 'amount' => '2100', 'currency' => 'SATS' ), $meta ) as $k => $v ) {
		update_post_meta( $id, '_coinsnap_bitcoin_voting_polls_' . $k, $v );
	}
	return $id;
}

/** POST coinsnap-bitcoin-voting/v1/invoice as the browser does. */
function pt_vote( array $data ): WP_REST_Response {
	$r = new WP_REST_Request( 'POST', '/coinsnap-bitcoin-voting/v1/invoice' );
	$r->set_header( 'Content-Type', 'application/json' );
	$r->set_body( wp_json_encode( $data ) );
	return rest_do_request( $r );
}

/** The stored row of an invoice, or null. */
function pt_row( string $invoice_id ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE payment_id = %s', $wpdb->prefix . 'voting_payments', $invoice_id ), ARRAY_A );
	return $row ?: null;
}

function pt_votes( int $poll_id ): int {
	$r = rest_do_request( new WP_REST_Request( 'GET', '/voting/v1/voting_results/' . $poll_id ) );
	return (int) ( $r->get_data()['total'] ?? -1 );
}

/** Change what the fake API reports for an invoice. */
function pt_set( string $invoice_id, array $fields ): void {
	$GLOBALS['pt_invoices'][ $invoice_id ] = array_merge( $GLOBALS['pt_invoices'][ $invoice_id ] ?? array( 'id' => $invoice_id ), $fields );
}

/** Mark an invoice paid at the provider, with the amount it was created for. */
function pt_settle( string $invoice_id ): void {
	pt_set( $invoice_id, array( 'status' => 'Settled' ) );
}

/**
 * Send a webhook. $sign: true = a valid signature for $provider, false = no signature header,
 * a string = sign with that secret; $age = seconds the Coinsnap timestamp lies in the past.
 */
function pt_webhook( string $provider, string $invoice_id, string $type = 'Settled', $sign = true, int $age = 0, string $route = '' ): WP_REST_Response {
	if ( '' === $route ) {
		$route = '/coinsnap-bitcoin-voting/v1/webhook';
	}
	$body = wp_json_encode( array( 'type' => 'btcpay' === $provider ? 'Invoice' . $type : $type, 'invoiceId' => $invoice_id ) );
	$r    = new WP_REST_Request( 'POST', $route );
	$r->set_header( 'Content-Type', 'application/json' );
	$r->set_body( $body );
	if ( false !== $sign ) {
		$secret = is_string( $sign ) ? $sign : ( 'btcpay' === $provider ? PT_BTC_SECRET : PT_CS_SECRET );
		if ( 'btcpay' === $provider ) {
			$r->set_header( 'BTCPay-Sig', 'sha256=' . hash_hmac( 'sha256', $body, $secret ) );
		} else {
			$t = time() - $age;
			$r->set_header( 'X-Coinsnap-Signature', 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $body, $secret ) );
		}
	}
	return rest_do_request( $r );
}

/** Store the webhook secrets the site verifies with, as a connected site has them (coinsnap-core's record). */
function pt_connect_webhooks(): void {
	update_option( 'coinsnap_bitcoin_voting_webhook', array(
		'coinsnap' => array( 'id' => 'whCS', 'secret' => PT_CS_SECRET, 'url' => 'https://vote.test/wp-json/coinsnap-bitcoin-voting/v1/webhook/coinsnap', 'store_id' => PT_CS_STORE ),
		'btcpay'   => array( 'id' => 'whBTC', 'secret' => PT_BTC_SECRET, 'url' => 'https://vote.test/wp-json/coinsnap-bitcoin-voting/v1/webhook/btcpay', 'store_id' => PT_BTC_STORE ),
	), false );
}

/** Everything a visitor, a log reader or the browser could see must be free of these. */
function pt_secrets(): array {
	return array( PT_CS_KEY, PT_BTC_KEY, PT_CS_SECRET, PT_BTC_SECRET );
}

function pt_has_secret( $value ): bool {
	$text = is_string( $value ) ? $value : (string) wp_json_encode( $value );
	foreach ( pt_secrets() as $secret ) {
		if ( false !== strpos( $text, $secret ) ) {
			return true;
		}
	}
	return false;
}

/** PHP's error log during the test goes to a file, so it can be searched for secrets. */
$GLOBALS['pt_error_log'] = sys_get_temp_dir() . '/cbv-test-error-' . getmypid() . '.log';
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $GLOBALS['pt_error_log'] );
register_shutdown_function( function () {
	if ( is_file( $GLOBALS['pt_error_log'] ) ) {
		unlink( $GLOBALS['pt_error_log'] );
	}
} );
function pt_all_logs(): string {
	return stub_log_lines() . ( is_file( $GLOBALS['pt_error_log'] ) ? (string) file_get_contents( $GLOBALS['pt_error_log'] ) : '' );
}

// The plugin is loaded last, as WordPress would, unless the test prepares the site first and calls stub_boot() itself.
if ( $pt_boot ) {
	stub_boot();
}
