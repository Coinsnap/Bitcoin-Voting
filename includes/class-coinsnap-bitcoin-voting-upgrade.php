<?php
if (!defined('ABSPATH')){ exit; }

use CoinsnapCore\Admin\SettingsPage;
use CoinsnapCore\Webhook\Registrar;

/**
 * The update from version 1.3.1 (the plugin's own payment code) to coinsnap-core, with no action by the merchant.
 *
 * run() runs on plugins_loaded while the option coinsnap_bitcoin_voting_db_version is below '4' and the running
 * core is usable. It only reads and writes options; it never calls a payment provider:
 *  1. a saved ngrok_url is removed unless the site is local (1.3.1 used it only then; the core uses it everywhere);
 *  2. webhook secrets: coinsnap_bitcoin_voting_webhook_secrets ("<provider>:<store>" => secret, webhook_id)
 *     -> the core's record coinsnap_bitcoin_voting_webhook (provider => id, secret, url '', store_id), for each
 *     provider whose saved store is the one the secret was made for; the old option is deleted. From then on the
 *     core checks webhook signatures with the same secret the provider already signs with;
 *  3. what is left to do at the provider is noted: the webhook of 1.3.1 to move (MOVE_OPTION), and, when the
 *     site ever ran version 1.3.0, its webhook to delete (OLD_130_OPTION);
 *  4. db_version '4'.
 * Each step can run again without changing anything. The settings keep their names (1.3.1 already used the
 * core's). Votes need no migration: the votes table {prefix}voting_payments stays the ledger, and the core's
 * amount record of a vote that is still unpaid is written from its row when the payment arrives
 * (Coinsnap_Bitcoin_Voting_Webhooks).
 *
 * Webhooks registered by 1.3.1 point to .../coinsnap-bitcoin-voting/v1/webhook (no provider at the end), which
 * the core's Registrar does not take for this plugin's own route: it would create a second webhook and leave the
 * old one. So the old webhook is moved once (one PUT of the address, the events and the kept secret), on an
 * administrator's admin page or just before the core's BTCPay callback, before the Registrar is asked; a webhook
 * of 1.3.1 that the saved record does not name is deleted instead. The old address stays served, for webhooks
 * already on their way and for a provider that could not be reached or refused the move.
 */
class Coinsnap_Bitcoin_Voting_Upgrade {

    const DB_VERSION      = '4';
    const VERSION_OPTION  = 'coinsnap_bitcoin_voting_db_version';
    const SETTINGS_OPTION = 'coinsnap_bitcoin_voting_options';
    /** Version 1.3.1: [ "<provider>:<store>" => [ 'secret' => ..., 'webhook_id' => ... ] ]. */
    const SECRETS_OPTION  = 'coinsnap_bitcoin_voting_webhook_secrets';
    /** The core's webhook record of this plugin (the instance's webhook_key). */
    const WEBHOOK_OPTION  = 'coinsnap_bitcoin_voting_webhook';
    /** Version 1.3.0: the core's record of a webhook that pointed to an address no route ever answered. */
    const WEBHOOK_130_OPTION = 'cbv_webhook';
    /** The webhooks of 1.3.1 still to be moved: [ provider => [ 'id' => webhook id ('' = find it by its old address), 'store' => store ID ] ]. */
    const MOVE_OPTION = 'coinsnap_bitcoin_voting_webhook_move';
    /** Providers whose store may still have the webhook of 1.3.0: [ provider => store ID ]. */
    const OLD_130_OPTION = 'coinsnap_bitcoin_voting_webhook_130';
    /** Why the last move was refused (plain text, for the settings page); deleted once every move is done. */
    const MOVE_ERROR = 'coinsnap_bitcoin_voting_webhook_move_error';
    /** After a refused move, wait this long before asking the provider again (guide 6.15: changes are limited per day). */
    const MOVE_WAIT = 'coinsnap_bitcoin_voting_webhook_move_wait';
    /** Set once the core's Registrar checked the webhook on an administrator's first admin page after the update. */
    const CHECKED_OPTION = 'coinsnap_bitcoin_voting_webhook_checked';

    /** plugins_loaded, after the steps up to '3' (coinsnap_bitcoin_voting_upgrade()). */
    public static function maybe_run(): void {
        $version = (string) get_option(self::VERSION_OPTION, '');
        if ($version === '' || version_compare($version, self::DB_VERSION, '>=') || !coinsnap_bitcoin_voting_core_ok()) {
            return;
        }
        self::run();
    }

    public static function run(): void {
        self::drop_foreign_ngrok();
        self::carry_webhook_secrets();
        update_option(self::VERSION_OPTION, self::DB_VERSION, false);
    }

    /** The rule of 1.3.1 for ngrok_url: used only when the site address contains "localhost". */
    public static function local_site(): bool {
        return false !== strpos((string) get_site_url(), 'localhost');
    }

    /**
     * 1. Version 1.3.1 used a saved ngrok_url only on a local site; the core uses it wherever it is saved. A value
     * left from a site built on localhost and moved to its real address would send the webhook to the tunnel, so
     * it is removed here when the site is not local (a local site keeps it).
     */
    private static function drop_foreign_ngrok(): void {
        $o = get_option(self::SETTINGS_OPTION, null);
        if (!is_array($o) || (string) ($o['ngrok_url'] ?? '') === '' || self::local_site()) {
            return;
        }
        // Emptied, not removed: the core's rule for saved settings puts a missing key back from the stored value.
        $o['ngrok_url'] = '';
        // This write must not register a webhook or call an API.
        Coinsnap_Bitcoin_Voting::$adoptingSettings = true;
        try {
            update_option(self::SETTINGS_OPTION, $o);
        } finally {
            Coinsnap_Bitcoin_Voting::$adoptingSettings = false;
        }
    }

    /**
     * 2 and 3. The secrets of 1.3.1 -> the core's webhook record, and the webhooks that must be moved to the new
     * address: for each provider with a store and a key in the settings, the webhook id the 1.3.1 secret was
     * saved with, or '' (no usable secret: the webhook is looked up by its old address and, its secret being
     * unknown, deleted). A site that ran 1.3.0 is noted for the removal of that version's webhook.
     */
    private static function carry_webhook_secrets(): void {
        $s = get_option(self::SETTINGS_OPTION, []);
        $s = is_array($s) ? $s : [];

        if (false !== get_option(self::WEBHOOK_130_OPTION) && false === get_option(self::OLD_130_OPTION)) {
            $old130 = [];
            foreach (['coinsnap', 'btcpay'] as $provider) {
                $store = trim((string) ($s[$provider . '_store_id'] ?? ''));
                if ($store !== '' && (string) ($s[$provider . '_api_key'] ?? '') !== '') {
                    $old130[$provider] = $store;
                }
            }
            if ($old130 !== []) {
                update_option(self::OLD_130_OPTION, $old130, false);
            }
        }
        delete_option(self::WEBHOOK_130_OPTION);

        $old = get_option(self::SECRETS_OPTION, null);
        if ($old === null) {
            return;
        }
        $record = get_option(self::WEBHOOK_OPTION, []);
        $record = is_array($record) ? $record : [];
        $move = self::moves();
        foreach (['coinsnap', 'btcpay'] as $provider) {
            $store = trim((string) ($s[$provider . '_store_id'] ?? ''));
            $key = (string) ($s[$provider . '_api_key'] ?? '');
            if ($store === '' || $key === '' || isset($move[$provider])) {
                continue;
            }
            $entry = is_array($old) ? ($old[$provider . ':' . $store] ?? null) : null;
            $id = is_array($entry) ? (string) ($entry['webhook_id'] ?? '') : '';
            if (!isset($record[$provider]) && is_array($entry) && is_string($entry['secret'] ?? null) && $entry['secret'] !== '') {
                $record[$provider] = [
                    'id'       => $id,
                    'secret'   => $entry['secret'],
                    'url'      => '',
                    'store_id' => $store,
                ];
            }
            $move[$provider] = ['id' => $id, 'store' => $store];
        }
        if ($record !== []) {
            update_option(self::WEBHOOK_OPTION, $record, false);
        }
        if ($move !== []) {
            update_option(self::MOVE_OPTION, $move, false);
        }
        delete_option(self::SECRETS_OPTION);
        delete_transient('coinsnap_bitcoin_voting_webhook_error');
        delete_transient('coinsnap_bitcoin_voting_btcpay_state');
    }

    /* ---------------------------------------------------------------------------------------------------------------
     * The webhook of 1.3.1: moved once to the new address, then the core's Registrar takes over.
     * ------------------------------------------------------------------------------------------------------------- */

    /** The pending moves, [ provider => [ id, store ] ]. */
    public static function moves(): array {
        $move = get_option(self::MOVE_OPTION, []);
        $out = [];
        foreach (is_array($move) ? $move : [] as $provider => $m) {
            if (in_array($provider, ['coinsnap', 'btcpay'], true) && is_array($m)) {
                $out[$provider] = ['id' => (string) ($m['id'] ?? ''), 'store' => (string) ($m['store'] ?? '')];
            }
        }
        return $out;
    }

    /** The providers whose store may still have the webhook of 1.3.0, [ provider => store ]. */
    public static function old_130(): array {
        $old = get_option(self::OLD_130_OPTION, []);
        $out = [];
        foreach (is_array($old) ? $old : [] as $provider => $store) {
            if (in_array($provider, ['coinsnap', 'btcpay'], true) && is_string($store) && $store !== '') {
                $out[$provider] = $store;
            }
        }
        return $out;
    }

    /** Whether anything is left to do at a provider. */
    public static function work_pending(): bool {
        return self::moves() !== [] || self::old_130() !== [];
    }

    /** Whether the 1.3.1 webhook of this provider still has to be moved before the Registrar may run for it. */
    public static function move_pending(string $provider): bool {
        return isset(self::moves()[$provider]);
    }

    /** Why the last move was refused ('' when none is pending). */
    public static function move_error(): string {
        $e = get_option(self::MOVE_ERROR, '');
        return is_string($e) ? $e : '';
    }

    /** Where 1.3.1 registered its webhook (its rule: the saved ngrok_url only on a local site). */
    public static function old_url(): string {
        $o = get_option(self::SETTINGS_OPTION, []);
        $ngrok = is_array($o) ? (string) ($o['ngrok_url'] ?? '') : '';
        $path = 'wp-json/coinsnap-bitcoin-voting/v1/webhook';
        if ($ngrok !== '' && self::local_site()) {
            return rtrim($ngrok, '/') . '/' . $path;
        }
        return rtrim((string) home_url('/'), '/') . '/' . $path;
    }

    /** The address version 1.3.0 registered at the provider. No route ever answered there. */
    public static function url_130(string $provider): string {
        return rtrim((string) home_url('/'), '/') . '/wp-json/voting/v1/webhook/' . ($provider === 'btcpay' ? 'btcpay' : 'coinsnap');
    }

    /** Where the webhook moves to: the core's address; never a saved ngrok_url on a site that is not local. */
    public static function new_url(string $provider): string {
        $core = coinsnap_bitcoin_voting_plugin_instance();
        return self::local_site() ? Registrar::url($core, $provider) : (string) rest_url($core->rest_namespace() . '/webhook/' . $provider);
    }

    /**
     * Hand the webhooks of earlier versions over to the core, once, before the core's Registrar runs for that
     * provider (callers check manage_options, or a BTCPay callback state the core will accept). Only this plugin's
     * own webhooks at the store they were made for are ever touched:
     *  - the webhook of 1.3.0 (listed under exactly that version's address, which never existed): deleted, as
     *    1.3.1 did when it registered its own;
     *  - the webhook of 1.3.1 that the saved record names and has the secret of: one PUT with the new address, the
     *    events and that secret (as 1.3.1 sent it on every PUT), so the provider signs with the secret the site
     *    keeps; a secret in the reply wins;
     *  - a webhook of 1.3.1 whose secret is unknown here, or when the Registrar has meanwhile created our webhook
     *    under another id: deleted, so exactly one webhook of ours stays;
     *  - the provider no longer has it (Coinsnap 400 "Webhook doesn't exist", 404): forgotten.
     * Any other answer (also no answer) leaves everything as it is: the old address keeps receiving and its
     * signatures are still checked with the saved secret, the reason is kept for the settings page, and the next
     * try is an hour later.
     */
    public static function move_old_webhooks(): void {
        $move = self::moves();
        $old130 = self::old_130();
        if (($move === [] && $old130 === []) || false !== get_transient(self::MOVE_WAIT) || !coinsnap_bitcoin_voting_core_ok()) {
            return;
        }
        $core = coinsnap_bitcoin_voting_plugin_instance();
        $s = SettingsPage::get_settings_for($core);
        $all = get_option($core->webhook_key(), []);
        $all = is_array($all) ? $all : [];
        $events = array_values(array_filter((array) $core->get('webhook_events', []), 'is_string'));
        $error = '';
        // What must never reach a log or a notice, whichever provider's answer repeats it.
        $private = array_filter([(string) $s['coinsnap_api_key'], (string) $s['btcpay_api_key']], 'strlen');
        foreach ($all as $r) {
            if (is_array($r) && is_string($r['secret'] ?? null) && $r['secret'] !== '') {
                $private[] = $r['secret'];
            }
        }
        foreach (['coinsnap', 'btcpay'] as $provider) {
            if (!isset($move[$provider]) && !isset($old130[$provider])) {
                continue;
            }
            $btcpay = $provider === 'btcpay';
            $base = $btcpay ? rtrim((string) $s['btcpay_host'], '/') : rtrim((string) ($s['coinsnap_api_base'] ? $s['coinsnap_api_base'] : 'https://app.coinsnap.io'), '/');
            $key = (string) ($btcpay ? $s['btcpay_api_key'] : $s['coinsnap_api_key']);
            $store = trim((string) ($btcpay ? $s['btcpay_store_id'] : $s['coinsnap_store_id']));
            $madeFor = isset($move[$provider]) ? $move[$provider]['store'] : $old130[$provider];
            if ($base === '' || $key === '' || $store === '' || $madeFor !== $store || (isset($old130[$provider]) && $old130[$provider] !== $store)) {
                // Another store now: its old webhooks are not reachable with these credentials.
                unset($move[$provider], $old130[$provider]);
                continue;
            }
            $api = function (string $method, string $path, ?array $body = null) use ($base, $key, $store, $btcpay): array {
                $headers = ['Authorization' => 'token ' . $key, 'Content-Type' => 'application/json', 'accept' => 'application/json'];
                if (!$btcpay) {
                    $headers['X-Api-Key'] = $key;
                }
                $args = ['method' => $method, 'headers' => $headers, 'timeout' => 20];
                if ($body !== null) {
                    $args['body'] = wp_json_encode($body);
                }
                $res = wp_remote_request($base . '/api/v1/stores/' . rawurlencode($store) . '/webhooks' . $path, $args);
                $text = is_wp_error($res) ? '' : (string) wp_remote_retrieve_body($res);
                $json = json_decode($text, true);
                return [is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res), $text, is_array($json) ? $json : []];
            };
            $record = (isset($all[$provider]) && is_array($all[$provider])) ? $all[$provider] : [];
            $secret = is_string($record['secret'] ?? null) ? $record['secret'] : '';
            $fail = function (int $code, string $text, array $json, string $what) use ($private, $provider): string {
                $msg = is_string($json['message'] ?? null) ? $json['message'] : '';
                $safe = mb_substr(trim(sanitize_text_field($msg)), 0, 200);
                foreach ($private as $p) {
                    if (false !== strpos($text, $p)) {
                        $safe = 'refused';
                    }
                }
                Coinsnap_Bitcoin_Voting_Security::log('error', 'webhook move failed', '', sprintf('provider=%s step=%s status=%d message=%s', $provider, $what, $code, $safe !== '' ? $safe : '-'));
                return ($code === 0 || $code >= 500) ? 'API unavailable' : ($safe !== '' ? $safe : 'refused (HTTP ' . $code . ')');
            };
            $gone = function (int $code, array $json) use ($btcpay): bool {
                return 404 === $code || (!$btcpay && 400 === $code && "Webhook doesn't exist" === ($json['message'] ?? ''));
            };

            // The store's webhooks are listed when an old webhook has to be found by its address.
            $old_id = isset($move[$provider]) ? $move[$provider]['id'] : '';
            $needList = isset($old130[$provider]) || (isset($move[$provider]) && $old_id === '');
            $list = [];
            if ($needList) {
                list($code, $text, $json) = $api('GET', '');
                if (!$btcpay && 400 === $code && 'No webhooks found.' === ($json['message'] ?? '')) {
                    unset($move[$provider], $old130[$provider]); // Nothing of an earlier version left at the provider.
                    continue;
                }
                if ($code < 200 || $code >= 300 || '[' !== substr(ltrim($text), 0, 1)) {
                    $error = $fail($code, $text, $json, 'list');
                    continue;
                }
                $list = $json;
            }

            // Version 1.3.0: delete what is listed under exactly its address.
            if (isset($old130[$provider])) {
                $left = false;
                foreach ($list as $w) {
                    if (!is_array($w) || ($w['url'] ?? '') !== self::url_130($provider) || !is_string($w['id'] ?? null) || $w['id'] === '') {
                        continue;
                    }
                    list($code, $text, $json) = $api('DELETE', '/' . rawurlencode($w['id']));
                    if (($code >= 200 && $code < 300) || $gone($code, $json)) {
                        Coinsnap_Bitcoin_Voting_Security::log('error', 'webhook of version 1.3.0 deleted', '', sprintf('provider=%s status=%d', $provider, $code));
                        continue;
                    }
                    $error = $fail($code, $text, $json, 'delete-1.3.0');
                    $left = true;
                }
                if (!$left) {
                    unset($old130[$provider]);
                }
            }
            if (!isset($move[$provider])) {
                continue;
            }

            if ($old_id === '') {
                foreach ($list as $w) {
                    if (is_array($w) && ($w['url'] ?? '') === self::old_url() && is_string($w['id'] ?? null)) {
                        $old_id = $w['id'];
                        break;
                    }
                }
                if ($old_id === '') {
                    unset($move[$provider]); // Nothing of 1.3.1 left at the provider.
                    continue;
                }
            }

            $named = $old_id === (string) ($record['id'] ?? '') && $secret !== '' && ($record['store_id'] ?? '') === $store;
            if ($named) {
                $url = self::new_url($provider);
                $body = $btcpay
                    ? [
                        'url'                 => $url,
                        'enabled'             => true,
                        'automaticRedelivery' => true,
                        'authorizedEvents'    => [
                            'everything'     => false,
                            'specificEvents' => array_map(function ($e) {
                                return $e === 'New' ? 'InvoiceCreated' : 'Invoice' . $e;
                            }, $events),
                        ],
                        'secret'              => $secret,
                    ]
                    : ['url' => $url, 'events' => $events, 'secret' => $secret];
                list($code, $text, $json) = $api('PUT', '/' . rawurlencode($old_id), $body);
                if ($code >= 200 && $code < 300) {
                    $record['url'] = $url;
                    if (is_string($json['secret'] ?? null) && $json['secret'] !== '' && $json['secret'] !== $secret) {
                        $record['secret'] = $json['secret']; // The provider says it signs with this one.
                    }
                    $all[$provider] = $record;
                    update_option($core->webhook_key(), $all, false);
                    unset($move[$provider]);
                    Coinsnap_Bitcoin_Voting_Security::log('error', 'webhook moved to the new address', '', sprintf('provider=%s status=%d', $provider, $code));
                    continue;
                }
                if ($gone($code, $json)) {
                    unset($move[$provider]); // The provider no longer has it: the Registrar creates a new one.
                    Coinsnap_Bitcoin_Voting_Security::log('error', 'old webhook not found at the provider', '', sprintf('provider=%s status=%d', $provider, $code));
                    continue;
                }
                $error = $fail($code, $text, $json, 'move');
                continue;
            }

            // Its secret is unknown here, or our webhook now has another id: the webhook of 1.3.1 is deleted.
            list($code, $text, $json) = $api('DELETE', '/' . rawurlencode($old_id));
            if (($code >= 200 && $code < 300) || $gone($code, $json)) {
                unset($move[$provider]);
                Coinsnap_Bitcoin_Voting_Security::log('error', 'old webhook deleted (not named by the saved record)', '', sprintf('provider=%s status=%d', $provider, $code));
                continue;
            }
            $error = $fail($code, $text, $json, 'delete');
        }
        if ($error !== '') {
            set_transient(self::MOVE_WAIT, 1, HOUR_IN_SECONDS);
            update_option(self::MOVE_ERROR, $error, false);
        }
        if ($move === []) {
            delete_option(self::MOVE_OPTION);
        } else {
            update_option(self::MOVE_OPTION, $move, false);
        }
        if ($old130 === []) {
            delete_option(self::OLD_130_OPTION);
        } else {
            update_option(self::OLD_130_OPTION, $old130, false);
        }
        if ($move === [] && $old130 === []) {
            delete_option(self::MOVE_ERROR);
        }
    }
}
