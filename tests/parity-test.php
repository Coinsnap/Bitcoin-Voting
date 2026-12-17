<?php
/**
 * Parity test, plain PHP (no WordPress, no network; see tests/wp-stubs.php):
 *   php tests/parity-test.php
 *
 * What the plugin sends when a vote is started, and what the browser gets back, for both providers,
 * polls priced in sats and in euro, with and without the voter's details, with and without a
 * Payment Confirmation page. tests/fixtures/invoice-body-before.json was recorded on version 1.3.1
 * (the plugin's own payment code) before the payment code moved to coinsnap-core; this test sends the
 * same votes through coinsnap-core and compares. Every difference to the recording must be listed in
 * pr_known_differences() with its reason, so nothing changes for a store without being written down here.
 * Do not record again: the fixture is the behaviour of 1.3.1.
 */
require __DIR__ . '/payment-helpers.php';
// phpcs:ignoreFile -- test.

$fixture = __DIR__ . '/fixtures/invoice-body-before.json';

/** Random and per-run parts replaced, so two runs give the same text. */
function pr_normal( $value ) {
	if ( is_array( $value ) ) {
		$out = array();
		foreach ( $value as $k => $v ) {
			$out[ $k ] = pr_normal( $v );
		}
		return $out;
	}
	if ( ! is_string( $value ) ) {
		return $value;
	}
	$value = preg_replace( '/VTNG_[a-f0-9]{16}/', 'VTNG_<random>', $value );
	$value = preg_replace( '/cbv_ref=[a-f0-9]{32}/', 'cbv_ref=<reference>', $value );
	$value = preg_replace( '/ptInv\d+/', 'ptInv<n>', $value );
	$value = preg_replace( '/ptinv\d+/', 'ptinv<n>', $value );
	return str_replace( array( PT_CS_KEY, PT_BTC_KEY ), '<api key>', $value );
}

function pr_sorted( array $a ): array {
	ksort( $a );
	return $a;
}

/** One vote: the requests it caused at the payment provider and the answer to the browser. */
function pr_case( string $provider, array $poll_meta, array $vote, bool $confirmation_page = true ): array {
	static $page = null;
	if ( null === $page ) {
		$page = (int) get_option( 'cbv_confirmation_page_id' );
	}
	update_option( 'cbv_confirmation_page_id', $confirmation_page ? $page : 0 );
	pt_settings( $provider );
	delete_transient( 'coinsnap_bitcoin_voting_rates' );
	$poll = pt_poll( $poll_meta );
	$GLOBALS['pt_requests'] = array();
	$answer = pt_vote( array_merge( array( 'poll_id' => $poll, 'option_id' => 2 ), $vote ) );
	$sent   = array();
	foreach ( $GLOBALS['pt_requests'] as $r ) {
		if ( in_array( $r['host'], array( 'api.coingecko.com', 'api.kraken.com' ), true ) ) {
			continue; // which rates service is asked is not part of what the store receives
		}
		$headers = array();
		foreach ( $r['headers'] as $name => $v ) {
			$headers[ strtolower( $name ) ] = $v;
		}
		$sent[] = array( 'method' => $r['method'], 'host' => $r['host'], 'path' => $r['path'], 'headers' => pr_sorted( $headers ), 'body' => $r['body'] );
	}
	$row = is_array( $answer->get_data() ) && isset( $answer->get_data()['id'] ) ? pt_row( (string) $answer->get_data()['id'] ) : null;
	if ( $row ) {
		unset( $row['id'], $row['created_at'] );
		$row['return_token'] = preg_match( '/^[a-f0-9]{32}$/', (string) $row['return_token'] ) ? '<reference>' : $row['return_token'];
	}
	$text = (string) wp_json_encode( pr_normal( array( 'requests' => $sent, 'status' => $answer->get_status(), 'answer' => $answer->get_data(), 'row' => $row ) ) );
	return json_decode( str_replace( 'poll-' . $poll . '-', 'poll-<poll>-', preg_replace( '/"(pollId|poll_id)":"' . $poll . '"/', '"$1":"<poll>"', $text ) ), true );
}

$donor_poll = array(
	'collect_donor_info' => '1', 'first_name_visibility' => 'mandatory', 'last_name_visibility' => 'optional', 'email_visibility' => 'mandatory',
	'address_visibility' => 'optional', 'custom_field_visibility' => 'optional', 'custom_field_name' => 'Company',
);
$donor = array(
	'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.org', 'street' => 'Main St', 'house_number' => '7',
	'postal' => '10115', 'town' => 'Berlin', 'country' => 'DE', 'custom' => 'Analytical Ltd', 'page_url' => 'https://vote.test/polls/best-wallet/',
);

$cases = array();
foreach ( array( 'coinsnap', 'btcpay' ) as $provider ) {
	$cases[ $provider . ': poll in sats, no voter details' ]              = pr_case( $provider, array(), array() );
	$cases[ $provider . ': poll in euro, voter details, page address' ]   = pr_case( $provider, array( 'amount' => '1.50', 'currency' => 'EUR' ) + $donor_poll, $donor );
	$cases[ $provider . ': no confirmation page, page on this site' ]     = pr_case( $provider, array(), array( 'page_url' => 'https://vote.test/polls/best-wallet/' ), false );
	$cases[ $provider . ': no confirmation page, page on another site' ]  = pr_case( $provider, array(), array( 'page_url' => 'https://evil.example/phish' ), false );
	$cases[ $provider . ': voter details sent to a poll that collects none' ] = pr_case( $provider, array(), $donor );
}

/**
 * The recording of 1.3.1, changed into what is expected now that coinsnap-core sends the requests. Each change
 * is one the provider's API does not notice or that only adds what the other Coinsnap plugins already send.
 * Everything else (the amount in sats, the currency, every metadata key, orderId, the return address, the
 * referral code, what the browser gets and the stored vote) must be exactly as recorded.
 */
function pr_known_differences( array $before, string $name ): array {
	foreach ( $before['requests'] ?? array() as $i => $r ) {
		$create = 'POST' === $r['method'] && '/invoices' === substr( $r['path'], -9 );
		if ( 'app.coinsnap.io' === $r['host'] ) {
			// The core sends the key in both headers Coinsnap accepts (1.3.1: x-api-key only).
			$r['headers']['authorization'] = 'token <api key>';
			ksort( $r['headers'] );
			if ( $create ) {
				// Coinsnap reads the return address and the redirect flag at the top level, where they still are;
				// 1.3.1 sent both a second time inside "checkout". The core sends its default payment method there.
				unset( $r['body']['checkout']['redirectAutomatically'], $r['body']['checkout']['redirectUrl'] );
				$r['body']['checkout']['defaultPaymentMethod'] = 'LightningNetwork';
			}
		} elseif ( $create || preg_match( '#/invoices/[^/]+/payment-methods$#', $r['path'] ) ) {
			// BTCPay Server answers JSON whatever "Accept" says; the core does not send the header.
			unset( $r['headers']['accept'] );
			if ( $create ) {
				// BTCPay's create-invoice request takes the amount as a string, has no top-level orderId,
				// buyerEmail, redirectUrl or redirectAutomatically (1.3.1 sent them; BTCPay ignored them and read
				// metadata.orderId, metadata.buyerEmail and checkout.*, which are all still sent), and spells
				// the return address checkout.redirectURL.
				$r['body']['amount'] = (string) $r['body']['amount'];
				unset( $r['body']['orderId'], $r['body']['buyerEmail'], $r['body']['redirectUrl'], $r['body']['redirectAutomatically'] );
				if ( isset( $r['body']['checkout']['redirectUrl'] ) ) {
					$r['body']['checkout']['redirectURL'] = $r['body']['checkout']['redirectUrl'];
					unset( $r['body']['checkout']['redirectUrl'] );
				}
			}
		}
		$before['requests'][ $i ] = $r;
	}
	return $before;
}

/** Flat "path => value" list, to name what differs. */
function pr_flat( $value, string $prefix = '' ): array {
	if ( ! is_array( $value ) ) {
		return array( $prefix => $value );
	}
	$out = array() === $value ? array( $prefix => array() ) : array();
	foreach ( $value as $k => $v ) {
		$out += pr_flat( $v, '' === $prefix ? (string) $k : $prefix . '.' . $k );
	}
	return $out;
}

// The one intended difference from 1.3.1: the referral code. 1.3.1 sent the Donation plugin's code (D19833),
// so Coinsnap listed votes as donations; the plugin now sends its own. Everything else must be as recorded.
$recorded = str_replace( '"D19833"', '"' . Coinsnap_Bitcoin_Voting_Security::REFERRAL_CODE . '"', (string) file_get_contents( $fixture ) );
// The recording carries the version it was made on; an invoice carries the version that runs.
$recorded = str_replace( '"pluginVersion": "1.3.1"', '"pluginVersion": "' . COINSNAP_BITCOIN_VOTING_VERSION . '"', $recorded );
pt_ok( 'the plugin sends its own referral code, not the Donation plugin\'s', 'D2AUXC' === Coinsnap_Bitcoin_Voting_Security::REFERRAL_CODE && COINSNAP_BITCOIN_VOTING_REFERRAL_CODE === Coinsnap_Bitcoin_Voting_Security::REFERRAL_CODE );
$before = json_decode( $recorded, true );
pt_ok( 'the fixture has the same cases', is_array( $before ) && array_keys( $before ) === array_keys( $cases ) );
foreach ( $cases as $name => $now ) {
	$expected = pr_flat( pr_known_differences( $before[ $name ] ?? array(), $name ) );
	$actual   = pr_flat( $now );
	$diff     = array();
	foreach ( array_unique( array_merge( array_keys( $expected ), array_keys( $actual ) ) ) as $path ) {
		$e = array_key_exists( $path, $expected ) ? wp_json_encode( $expected[ $path ] ) : '(absent)';
		$a = array_key_exists( $path, $actual ) ? wp_json_encode( $actual[ $path ] ) : '(absent)';
		if ( $e !== $a ) {
			$diff[] = $path . ': recorded ' . $e . ', now ' . $a;
		}
	}
	pt_ok( $name, array() === $diff, implode( '; ', $diff ) );
}
pt_ok( 'no API key or webhook secret in any answer to the browser', ! pt_has_secret( array_column( $cases, 'answer' ) ) );
pt_done();
