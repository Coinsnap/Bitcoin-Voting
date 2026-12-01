<?php
if (!defined('ABSPATH')){ exit; }

/**
 * Admin page "Transactions": the paid votes, newest first.
 *
 * Read from the plugin's own table, where the server keeps one row per invoice and marks it
 * completed once the payment is confirmed. No request to the payment provider is needed, and
 * votes recorded by earlier versions are listed too (without an amount: they did not store one).
 */
class Coinsnap_Bitcoin_Voting_Donation_List {

	const PER_PAGE = 20;

	/** Paid votes of one page, or null when the table could not be read. */
	private function fetch_transactions(int $page): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'voting_payments';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
			return null;
		}
		// Rows without a poll are leftovers of the donation popup of old versions, not votes.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status = 'completed' AND poll_id <> '' AND poll_id <> '0'", $table));
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT * FROM %i WHERE status = 'completed' AND poll_id <> '' AND poll_id <> '0' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
			$table, self::PER_PAGE, ($page - 1) * self::PER_PAGE
		), ARRAY_A);
		if (!is_array($rows)) {
			return null;
		}
		return array('total' => $total, 'rows' => $rows);
	}

	/** The voter's name as stored with the vote, '' if the poll did not ask for one. */
	private function voter_name(array $row): string {
		$stored = json_decode((string) ($row['donor_data'] ?? ''), true);
		$donor = (is_array($stored) && is_array($stored['donor'] ?? null)) ? $stored['donor'] : array();
		$name = trim((string) ($donor['first_name'] ?? '') . ' ' . (string) ($donor['last_name'] ?? ''));
		return $name !== '' ? $name : trim((string) ($donor['legacy_name'] ?? ''));
	}

	public function render_donations_page()
	{
		if (!current_user_can('manage_options')) {
			return;
		}

		$cfg         = Coinsnap_Bitcoin_Voting_Security::config();
		$provider    = $cfg['provider'];
		$configured  = Coinsnap_Bitcoin_Voting_Security::is_configured($cfg);
		$btcpay_href = $cfg['url'] . '/stores/' . rawurlencode($cfg['store_id']) . '/invoices';

		$paged = filter_input(INPUT_GET,'paged',FILTER_SANITIZE_NUMBER_INT);
		$current_page = max(1, (int) $paged);
		$transactions = $this->fetch_transactions($current_page);
		$load_failed  = ($transactions === null);
		$rows         = $load_failed ? array() : $transactions['rows'];
		$total_pages  = $load_failed ? 0 : (int) ceil($transactions['total'] / self::PER_PAGE);

?>
		<div class="wrap">
			<h1><?php esc_html_e('Transactions', 'coinsnap-bitcoin-voting'); ?></h1>
			<?php if (!$configured): ?>
				<div class="notice notice-warning inline"><p>
					<?php esc_html_e('The payment provider is not connected yet.', 'coinsnap-bitcoin-voting'); ?>
					<a href="<?php echo esc_url(admin_url('admin.php?page=coinsnap-bitcoin-voting')); ?>"><?php esc_html_e('Open the settings', 'coinsnap-bitcoin-voting'); ?></a>
				</p></div>
			<?php endif; ?>
			<?php if ($load_failed): ?>
				<div class="notice notice-error inline"><p>
					<?php esc_html_e('The list of paid votes could not be read from the database. Deactivate and activate the plugin once, then reload this page.', 'coinsnap-bitcoin-voting'); ?>
				</p></div>
			<?php endif; ?>
			<?php if ($provider === 'btcpay' && $configured): ?>
				<h4><?php esc_html_e('Paid votes of this site.', 'coinsnap-bitcoin-voting'); ?> <a href="<?php echo esc_url($btcpay_href); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open the invoices in BTCPay Server', 'coinsnap-bitcoin-voting'); ?></a></h4>
			<?php elseif ($provider !== 'btcpay'): ?>
				<h4><?php esc_html_e('Paid votes of this site.', 'coinsnap-bitcoin-voting'); ?> <a href="https://app.coinsnap.io/transactions" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open the transactions in the Coinsnap app', 'coinsnap-bitcoin-voting'); ?></a></h4>
			<?php endif; ?>

			<table class="wp-list-table widefat fixed striped voting-list-table">
				<thead>
					<tr>
						<th><?php esc_html_e('Date', 'coinsnap-bitcoin-voting'); ?></th>
						<th><?php esc_html_e('Amount', 'coinsnap-bitcoin-voting'); ?></th>
						<th><?php esc_html_e('Poll Option', 'coinsnap-bitcoin-voting'); ?></th>
						<th><?php esc_html_e('Voter Name', 'coinsnap-bitcoin-voting'); ?></th>
						<th><?php esc_html_e('Invoice ID', 'coinsnap-bitcoin-voting'); ?></th>
					</tr>
				</thead>
				<tbody id="voting-list-body">
					<?php
					if (empty($rows)) {
						echo '<tr><td colspan="5">' . esc_html__('No transactions found.', 'coinsnap-bitcoin-voting') . '</td></tr>';
					} else {
						foreach ($rows as $row) {
							$this->render_row($row, $cfg);
						}
					}
					?>
				</tbody>
			</table>

			<?php
			if ($total_pages > 1) {
				$pagination_base = add_query_arg('paged', '%#%');
				$pagination_links = paginate_links([
					'base'      => $pagination_base,
					'format'    => '',
					'current'   => $current_page,
					'total'     => $total_pages,
					'prev_text' => esc_html('&laquo; ' . __('Previous','coinsnap-bitcoin-voting')),
					'next_text' => esc_html(__('Next','coinsnap-bitcoin-voting') . ' &raquo;'),
				]);

				if ($pagination_links) {
					echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses($pagination_links,['span'=>['aria-current'=>true,'class'=>true],'a'=>['href'  => true,'title' => true],'class'=>true]) . '</div></div>';
				}
			}
			?>
		</div>
	<?php
	}

	private function render_row(array $row, array $cfg)
	{
		$invoice_id = (string) $row['payment_id'];
		// The invoice in the merchant's own BTCPay Server, or in the Coinsnap app.
		$href = ($cfg['provider'] === 'btcpay')
			? $cfg['url'] . '/invoices/' . rawurlencode($invoice_id)
			: 'https://app.coinsnap.io/transactions/' . rawurlencode($invoice_id);
		$poll_title = trim((string) get_the_title((int) $row['poll_id']));
		$option = (string) $row['option_title'];
		$amount = (int) ($row['amount'] ?? 0);
	?>
		<tr>
			<td><?php echo esc_html((string) $row['created_at']); ?></td>
			<td><?php echo esc_html($amount > 0 ? number_format_i18n($amount) . ' sats' : '-'); ?></td>
			<td><?php echo esc_html($poll_title !== '' ? $poll_title . ': ' . $option : $option); ?></td>
			<td><?php echo esc_html($this->voter_name($row)); ?></td>
			<td>
				<?php if ($cfg['provider'] === 'btcpay' && $cfg['url'] === ''): ?>
					<?php echo esc_html($invoice_id); ?>
				<?php else: ?>
				<a href="<?php echo esc_url($href); ?>" class="btn btn-primary" target="_blank" rel="noopener noreferrer">
					<?php echo esc_html($invoice_id); ?>
				</a>
				<?php endif; ?>
			</td>
		</tr>
<?php
	}
}
