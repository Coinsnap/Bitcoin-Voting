<?php
if (!defined('ABSPATH')){ exit; }

/**
 * Payment Confirmation page: shortcode [coinsnap_bitcoin_voting_confirmation] and the page that holds it.
 *
 * The voter arrives here after paying, with a random reference the server created together with
 * the invoice (?cbv_ref=...). The page shows what the server recorded for that invoice. Nothing in
 * the address decides whether a vote was paid, and opening the page never counts a vote.
 */
class Coinsnap_Bitcoin_Voting_Confirmation {

    const PAGE_OPTION = 'cbv_confirmation_page_id';
    const QUERY_ARG   = 'cbv_ref';

    public function __construct() {
        add_shortcode('coinsnap_bitcoin_voting_confirmation', [$this, 'render']);
        add_action('init', [$this, 'maybe_create_confirmation_page']);
    }

    /**
     * Create the page if the stored page ID does not point to a published page (as version 1.3.0 does).
     */
    public function maybe_create_confirmation_page() {
        $page_id = (int) get_option(self::PAGE_OPTION);
        if ($page_id && get_post_status($page_id) === 'publish') {
            return;
        }

        $page_id = wp_insert_post([
            'post_title'   => __('Payment Confirmation', 'coinsnap-bitcoin-voting'),
            'post_content' => '[coinsnap_bitcoin_voting_confirmation]',
            'post_status'  => 'publish',
            'post_type'    => 'page',
        ]);

        if ($page_id && !is_wp_error($page_id)) {
            update_option(self::PAGE_OPTION, $page_id);
        }
    }

    /** The address of the confirmation page, '' if there is none. */
    public static function get_url(): string {
        $page_id = (int) get_option(self::PAGE_OPTION);
        if ($page_id && get_post_status($page_id) === 'publish') {
            return (string) get_permalink($page_id);
        }
        return '';
    }

    /** A new random reference for one invoice. */
    public static function new_reference(): string {
        return bin2hex(random_bytes(16));
    }

    /** The address a voter is sent to after paying the invoice with this reference, '' without a confirmation page. */
    public static function url_for(string $reference): string {
        $url = self::get_url();
        return ($url !== '' && $reference !== '') ? add_query_arg(self::QUERY_ARG, $reference, $url) : '';
    }

    /** The page that shows this poll, for the "Back to poll" link. */
    private function poll_page_url(int $poll_id): string {
        global $wpdb;
        $like = '%' . $wpdb->esc_like('[coinsnap_bitcoin_voting id="' . $poll_id . '"') . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $page_id = $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('page', 'post') AND post_content LIKE %s LIMIT 1",
            $like
        ));
        return $page_id ? (string) get_permalink((int) $page_id) : '';
    }

    public function render(): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a random reference in a link, read only
        $reference = isset($_GET[self::QUERY_ARG]) ? sanitize_text_field(wp_unslash($_GET[self::QUERY_ARG])) : '';
        $row = preg_match('/^[a-f0-9]{32}$/', $reference) ? Coinsnap_Bitcoin_Voting_Webhooks::row_by_reference($reference) : null;
        if (!$row) {
            return '<p>' . esc_html__('No payment information found.', 'coinsnap-bitcoin-voting') . '</p>';
        }

        // The webhook normally counted the vote already. If it has not arrived, ask the payment
        // provider about this invoice (same checks as the webhook); the address alone proves nothing.
        $paid = ($row['status'] === 'completed') || Coinsnap_Bitcoin_Voting_Webhooks::confirm_invoice((string) $row['payment_id']);

        $poll_id  = (int) $row['poll_id'];
        $back_url = $this->poll_page_url($poll_id);

        ob_start();
        ?>
        <div class="cbv-confirmation-wrap">
            <div class="cbv-confirmation-card">
                <?php if ($paid) : ?>
                <div class="cbv-confirmation-icon">&#10004;</div>
                <h2><?php esc_html_e('Payment Successful!', 'coinsnap-bitcoin-voting'); ?></h2>
                <p class="cbv-confirmation-sub"><?php esc_html_e('Your vote has been registered.', 'coinsnap-bitcoin-voting'); ?></p>
                <?php else : ?>
                <div class="cbv-confirmation-icon cbv-confirmation-icon-waiting">&#8987;</div>
                <h2><?php esc_html_e('Waiting for payment confirmation', 'coinsnap-bitcoin-voting'); ?></h2>
                <p class="cbv-confirmation-sub"><?php esc_html_e('Your payment has not been confirmed yet. Your vote is counted as soon as it is.', 'coinsnap-bitcoin-voting'); ?></p>
                <?php endif; ?>

                <table class="cbv-confirmation-table">
                    <?php $poll_title = (string) get_the_title($poll_id); if ($poll_title !== '') : ?>
                    <tr>
                        <th><?php esc_html_e('Poll', 'coinsnap-bitcoin-voting'); ?></th>
                        <td><?php echo esc_html($poll_title); ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php if ((string) $row['option_title'] !== '') : ?>
                    <tr>
                        <th><?php esc_html_e('Voted for', 'coinsnap-bitcoin-voting'); ?></th>
                        <td><?php echo esc_html((string) $row['option_title']); ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php if ((int) $row['amount'] > 0) : ?>
                    <tr>
                        <th><?php esc_html_e('Amount', 'coinsnap-bitcoin-voting'); ?></th>
                        <td><?php echo esc_html((int) $row['amount'] . ' ' . strtoupper((string) $row['currency'])); ?></td>
                    </tr>
                    <?php endif; ?>
                </table>

                <?php if (!$paid) : ?>
                <a href="<?php echo esc_url(self::url_for($reference)); ?>" class="cbv-confirmation-back cbv-confirmation-again">
                    <?php esc_html_e('Check again', 'coinsnap-bitcoin-voting'); ?>
                </a>
                <?php endif; ?>
                <?php if ($back_url) : ?>
                <a href="<?php echo esc_url($back_url); ?>" class="cbv-confirmation-back">
                    &larr; <?php esc_html_e('Back to poll', 'coinsnap-bitcoin-voting'); ?>
                </a>
                <?php else : ?>
                <a href="<?php echo esc_url(home_url()); ?>" class="cbv-confirmation-back">
                    &larr; <?php esc_html_e('Back to home', 'coinsnap-bitcoin-voting'); ?>
                </a>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($paid) : ?>
        <script>
        // The poll page hides the options of a "one vote" poll for a browser that has voted.
        document.cookie = <?php echo wp_json_encode('coinsnap_poll_' . $poll_id . '=' . (int) $row['option_id']); ?> + ';max-age=2592000;path=/';
        </script>
        <?php endif; ?>
        <style>
        .cbv-confirmation-wrap {
            display: flex;
            justify-content: center;
            padding: 40px 20px;
        }
        .cbv-confirmation-card {
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 12px;
            padding: 40px;
            max-width: 520px;
            width: 100%;
            text-align: center;
            box-shadow: 0 4px 24px rgba(0,0,0,0.08);
        }
        .cbv-confirmation-icon {
            font-size: 60px;
            color: #22c55e;
            margin-bottom: 16px;
            line-height: 1;
        }
        .cbv-confirmation-icon-waiting {
            color: #f59e0b;
        }
        .cbv-confirmation-card h2 {
            margin: 0 0 8px;
            font-size: 28px;
            color: #111827;
        }
        .cbv-confirmation-sub {
            color: #6b7280;
            margin: 0 0 28px;
            font-size: 16px;
        }
        .cbv-confirmation-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            margin-bottom: 28px;
        }
        .cbv-confirmation-table th,
        .cbv-confirmation-table td {
            padding: 10px 12px;
            border-bottom: 1px solid #f3f4f6;
            font-size: 15px;
        }
        .cbv-confirmation-table th {
            color: #6b7280;
            font-weight: 500;
            width: 40%;
        }
        .cbv-confirmation-table td {
            color: #111827;
            font-weight: 600;
            word-break: break-all;
        }
        .cbv-confirmation-back {
            display: inline-block;
            padding: 11px 28px;
            margin: 0 4px 8px;
            background: #1e3a6e;
            color: #fff;
            border-radius: 8px;
            text-decoration: none;
            font-size: 15px;
            font-weight: 500;
        }
        .cbv-confirmation-back:hover {
            background: #162d57;
            color: #fff;
        }
        .cbv-confirmation-again {
            background: #f7931a;
        }
        .cbv-confirmation-again:hover {
            background: #e8860f;
        }
        </style>
        <?php
        return ob_get_clean();
    }
}
new Coinsnap_Bitcoin_Voting_Confirmation();
