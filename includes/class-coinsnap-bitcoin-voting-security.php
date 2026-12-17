<?php
if (!defined('ABSPATH')){ exit; }

/**
 * What is this plugin's own in a payment: the connection settings as the plugin reads them, the
 * price of a vote, and the plugin's check that a settled invoice pays exactly that price.
 *
 * Talking to Coinsnap and BTCPay Server (invoices, webhook registration, webhook signatures, the
 * paid check with its amount records, BTCPay "Generate API key", exchange rates) is coinsnap-core;
 * see Coinsnap_Bitcoin_Voting_Webhooks for how the two are put together.
 */
class Coinsnap_Bitcoin_Voting_Security {

    const OPTIONS        = 'coinsnap_bitcoin_voting_options';
    const UPGRADED_AT    = 'coinsnap_bitcoin_voting_security_upgraded_at';
    const LEGACY_WINDOW  = DAY_IN_SECONDS;
    const INVOICE_TYPE   = 'Coinsnap Bitcoin Voting';

    /** The code sent with every invoice (Coinsnap: top level and metadata; BTCPay: metadata). */
    // Coinsnap's code for this plugin ("Voting (WP)"). Up to 1.3.1 the Donation plugin's code was sent.
    const REFERRAL_CODE  = 'D2AUXC';

    /* ---------------------------------------------------------------------
     * Configuration
     * ------------------------------------------------------------------- */

    /**
     * The connection settings. The provider is stored as "payment_provider" and the BTCPay Server
     * address as "btcpay_host" (the names of the shared core's settings page and of version 1.3.0);
     * "provider" and "btcpay_url" are the names of versions up to 1.2.3, read only while the new ones are missing.
     */
    public static function config(): array {
        $o = (array) get_option(self::OPTIONS, []);
        $provider = (($o['payment_provider'] ?? $o['provider'] ?? '') === 'btcpay') ? 'btcpay' : 'coinsnap';
        if ($provider === 'btcpay') {
            $host = $o['btcpay_host'] ?? $o['btcpay_url'] ?? '';
            return [
                'provider' => 'btcpay',
                'url'      => rtrim(is_string($host) ? $host : '', '/'),
                'store_id' => (string) ($o['btcpay_store_id'] ?? ''),
                'api_key'  => (string) ($o['btcpay_api_key'] ?? ''),
            ];
        }
        return [
            'provider' => 'coinsnap',
            'url'      => rtrim(COINSNAP_SERVER_URL, '/'),
            'store_id' => (string) ($o['coinsnap_store_id'] ?? ''),
            'api_key'  => (string) ($o['coinsnap_api_key'] ?? ''),
        ];
    }

    public static function is_configured(array $cfg): bool {
        return $cfg['url'] !== '' && $cfg['store_id'] !== '' && $cfg['api_key'] !== '';
    }

    /** The invoice's BIP21 link, or one built from the address and the amount in sats. */
    public static function bip21(string $bip21, string $address, int $sats): string {
        if (stripos($bip21, 'bitcoin:') === 0) {
            return $bip21;
        }
        if ($address === '' || !preg_match('/^[A-Za-z0-9]{14,90}$/', $address)) {
            return '';
        }
        $btc = rtrim(rtrim(sprintf('%d.%08d', intdiv($sats, 100000000), $sats % 100000000), '0'), '.');
        return 'bitcoin:' . $address . '?amount=' . $btc;
    }

    /* ---------------------------------------------------------------------
     * Poll price: always from the poll's own settings, never from the browser (3)
     * ------------------------------------------------------------------- */

    /**
     * The price of one vote in sats at the current rate.
     * Returns ['result' => true, 'sats' => int, 'amount' => float, 'currency' => string]
     * or ['result' => false, 'error' => string, 'min_value' => mixed].
     */
    public static function poll_price(int $pollId, array $cfg): array {
        $amount = (float) get_post_meta($pollId, '_coinsnap_bitcoin_voting_polls_amount', true);
        $currency = strtoupper((string) get_post_meta($pollId, '_coinsnap_bitcoin_voting_polls_currency', true));
        if ($currency === '') {
            $currency = 'EUR';
        }
        if ($amount <= 0) {
            return ['result' => false, 'error' => 'amountError', 'min_value' => ''];
        }
        if ($currency === 'SATS') {
            // Priced in sats already: no exchange rate needed.
            $sats = (int) round($amount);
            if ($sats < 1 || abs($amount - $sats) > 0.000001) {
                return ['result' => false, 'error' => 'amountError', 'min_value' => 1];
            }
            return ['result' => true, 'sats' => $sats, 'amount' => $amount, 'currency' => $currency];
        }

        if (!coinsnap_bitcoin_voting_core_ok()) {
            return ['result' => false, 'error' => 'coreError', 'min_value' => ''];
        }
        $kind = 'coinsnap';
        if ($cfg['provider'] === 'btcpay') {
            $methods = \CoinsnapCore\Admin\AjaxHandlers::get_store_payment_methods($cfg['url'], $cfg['api_key'], $cfg['store_id']);
            $kind = '';
            if (($methods['code'] ?? 0) === 200) {
                if (!empty($methods['result']['lightning'])) {
                    $kind = 'lightning';
                } elseif (!empty($methods['result']['onchain'])) {
                    $kind = 'bitcoin';
                }
            }
            if ($kind === '') {
                return ['result' => false, 'error' => 'paymentMethodError', 'min_value' => ''];
            }
        }

        // The core checks currency and minimum. For Coinsnap it loads no exchange rate (Coinsnap converts
        // itself); the plugin creates its invoices in sats, so it asks the core's rates for that case too.
        $check = \CoinsnapCore\Util\ExchangeRates::check_payment_data($amount, $currency, $kind);
        if (empty($check['result'])) {
            return ['result' => false, 'error' => (string) ($check['error'] ?? 'error'), 'min_value' => $check['min_value'] ?? ''];
        }
        if (!isset($check['rate'])) {
            $rates = \CoinsnapCore\Util\ExchangeRates::load_rates();
            if (empty($rates['result'])) {
                return ['result' => false, 'error' => (string) ($rates['error'] ?? 'ratesLoadingError'), 'min_value' => ''];
            }
            $perBtc = (float) ($rates['data'][strtolower($currency)]['value'] ?? 0);
            if ($perBtc <= 0) {
                return ['result' => false, 'error' => 'currencyError', 'min_value' => ''];
            }
            $check['rate'] = 1 / $perBtc;
        }
        $sats = (int) round($amount * (float) $check['rate'] * 100000000);
        if ($sats < 1) {
            return ['result' => false, 'error' => 'amountError', 'min_value' => ''];
        }
        return ['result' => true, 'sats' => $sats, 'amount' => $amount, 'currency' => $currency];
    }

    /** A message a voter can read for a poll_price() error code. */
    public static function price_error_message(array $price, string $currency): string {
        $error = (string) ($price['error'] ?? '');
        if ($error === 'currencyError') {
            /* translators: 1: Currency */
            return sprintf(__('Currency %1$s is not supported by Coinsnap', 'coinsnap-bitcoin-voting'), strtoupper($currency));
        }
        if ($error === 'amountError') {
            if (($price['min_value'] ?? '') === '') {
                return __('The vote amount of this poll is not valid.', 'coinsnap-bitcoin-voting');
            }
            /* translators: 1: Amount, 2: Currency */
            return sprintf(__('Invoice amount cannot be less than %1$s %2$s', 'coinsnap-bitcoin-voting'), $price['min_value'], strtoupper($currency));
        }
        if ($error === 'ratesLoadingError' || $error === 'ratesListError') {
            return __('The exchange rate is temporarily unavailable. Please try again in a few minutes.', 'coinsnap-bitcoin-voting');
        }
        if ($error === 'paymentMethodError') {
            return __('No payment method is available for this store right now.', 'coinsnap-bitcoin-voting');
        }
        return __('Voting is temporarily unavailable. Please try again later.', 'coinsnap-bitcoin-voting');
    }

    /* ---------------------------------------------------------------------
     * When is a vote paid (3)
     * ------------------------------------------------------------------- */

    /**
     * Paid only if Settled, not marked by hand, the same currency, and the amount
     * the plugin recorded when it created the invoice. Invoices are in SATS.
     * (The plugin's own check, kept next to the core's: the core compares its amount record with
     * Coinsnap's invoiceAmount, this one the stored vote's sats with `amount`; both must agree.)
     */
    public static function invoice_pays(array $invoice, int $expectedSats, string $currency, bool $isBtcpay): bool {
        if ($expectedSats <= 0 || ($invoice['status'] ?? '') !== 'Settled') {
            return false;
        }
        if ($isBtcpay && ($invoice['additionalStatus'] ?? '') === 'Marked') {
            return false;
        }
        if (strtoupper((string) ($invoice['currency'] ?? '')) !== strtoupper($currency) || strtoupper($currency) !== 'SATS') {
            return false;
        }
        $paid = (string) ($invoice['amount'] ?? '');
        if (!preg_match('/^\d+(?:\.0+)?$/', $paid)) {
            return false;
        }
        return (int) $paid === $expectedSats;
    }

    /* ---------------------------------------------------------------------
     * Logs: a fixed reason and the invoice ID, nothing else (5, 6.13)
     * ------------------------------------------------------------------- */

    /**
     * One line in the plugin's log file (Logs page), written by the core: SECURITY and ERROR lines always
     * (SECURITY at most 10 a minute), INFO lines from log level "Info". Never a request body, a key, a
     * secret or a store ID.
     *
     * @param string $level     'security', 'error' or 'info'.
     * @param string $reason    Fixed reason.
     * @param string $invoiceId Invoice ID, if any.
     * @param string $detail    Extra text for 'error' lines (status=... message=...), already free of secrets.
     */
    public static function log(string $level, string $reason, string $invoiceId = '', string $detail = ''): void {
        if (!function_exists('coinsnap_bitcoin_voting_core_ok') || !coinsnap_bitcoin_voting_core_ok()) {
            return;
        }
        if ($level !== 'error') {
            \CoinsnapCore\Rest\WebhookHelper::log(coinsnap_bitcoin_voting_plugin_instance(), $level === 'security' ? 'security' : 'info', $reason, $invoiceId);
            return;
        }
        $id = substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', $invoiceId), 0, 64);
        $logger = self::logger();
        if ($logger !== null) {
            $logger->error(sprintf('ERROR webhook reason=%s invoice=%s', $reason, $id !== '' ? $id : '-') . ($detail !== '' ? ' ' . $detail : ''));
        }
    }

    /**
     * The plugin's log file, kept by the shared core in uploads/cbv-logs (the directory of version 1.3.0)
     * under a random name, with the log level from the settings. Null when the core can't be used.
     */
    public static function logger(): ?\CoinsnapCore\Util\Logger {
        static $logger = null;
        if ($logger === null && function_exists('coinsnap_bitcoin_voting_core_ok') && coinsnap_bitcoin_voting_core_ok()) {
            $o = (array) get_option(self::OPTIONS, []);
            $logger = new \CoinsnapCore\Util\Logger('cbv-logs', 'cbv.log', is_string($o['log_level'] ?? null) ? $o['log_level'] : 'error');
        }
        return $logger;
    }
}
