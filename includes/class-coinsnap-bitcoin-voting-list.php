<?php
if (!defined('ABSPATH')){ exit; }

class Bitcoin_Donation_List {

	public function __construct(){
		add_action('wp_ajax_refresh_donations', array($this, 'refresh_donations_ajax'));
	}
	
	/** The paid votes, newest first, or null when the provider could not be asked or refused. */
        private function fetch_donations(){
		// Same settings the rest of the plugin uses; a missing key is an empty value, not a warning.
		$cfg = Coinsnap_Bitcoin_Voting_Security::config();
		$provider = $cfg['provider'];
		$url = $cfg['url'] . '/api/v1/stores/' . rawurlencode($cfg['store_id']) . '/invoices';
		$auth = ($provider == 'coinsnap') ? array('x-api-key' => $cfg['api_key']) : array('Authorization' => 'token ' . $cfg['api_key']);
		$headers = array(
			'headers' => $auth + array('Content-Type' => 'application/json')
		);

		$response = wp_remote_get($url, $headers);
		if (is_wp_error($response)) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code($response);
		// Coinsnap answers 404 "No invoices found." for a store without invoices.
		if ($code === 404 && $provider == 'coinsnap') {
			return array();
		}
		$body = wp_remote_retrieve_body($response);
		$invoices = json_decode($body, true);
		if ($code !== 200 || !is_array($invoices)) {
			return null;
		}
		$filtered_invoices = array_filter($invoices, function ($invoice) {
			return isset($invoice['metadata']['referralCode'])
				&& $invoice['metadata']['referralCode'] === "D19833"
				&& $invoice['status'] === 'Settled';
		});
		if ($provider == 'coinsnap') {
			usort($filtered_invoices, function ($a, $b) {
				return $b['createdAt'] <=> $a['createdAt'];
			});
		} else {
			usort($filtered_invoices, function ($a, $b) {
				return $b['createdTime'] <=> $a['createdTime'];
			});
		}
		return array_values($filtered_invoices);
	}

	public function render_donations_page()
	{
		if (!current_user_can('manage_options')) {
			return;
		}

		$cfg              = Coinsnap_Bitcoin_Voting_Security::config();
		$provider         = $cfg['provider'];
		$btcpay_href      = $cfg['url'] . '/stores/' . $cfg['store_id'] . '/invoices';
		// Without a store and an API key there is nothing to ask the payment provider for.
		$configured       = Coinsnap_Bitcoin_Voting_Security::is_configured($cfg);
		$donations        = $configured ? $this->fetch_donations() : array();
		$load_failed      = ($donations === null);
		if ($load_failed) {
			$donations = array();
		}

		$donations_per_page = 20;
		$paged = filter_input(INPUT_GET,'paged',FILTER_SANITIZE_FULL_SPECIAL_CHARS);
		$current_page = ($paged !== null) ? max(1, intval($paged)) : 1;
                $total_donations = count($donations);
                
                
                
		$total_pages   = ceil($total_donations / $donations_per_page);
		$offset = ($current_page - 1) * $donations_per_page;
		$donations_page = array_slice($donations, $offset, $donations_per_page);

?>
		<div class="wrap">
			<h1><?php echo esc_html(get_admin_page_title()); ?></h1>
			<?php if (!$configured): ?>
				<div class="notice notice-warning inline"><p>
					<?php esc_html_e('The payment provider is not connected yet, so there are no donations to show.', 'coinsnap-bitcoin-voting'); ?>
					<a href="<?php echo esc_url(admin_url('admin.php?page=coinsnap-bitcoin-voting')); ?>"><?php esc_html_e('Open the settings', 'coinsnap-bitcoin-voting'); ?></a>
				</p></div>
			<?php elseif ($load_failed): ?>
				<div class="notice notice-error inline"><p>
					<?php
					/* translators: %s: Coinsnap or BTCPay Server */
					echo esc_html(sprintf(__('The donations could not be loaded from %s. Check the store ID and API key in the settings, then reload this page.', 'coinsnap-bitcoin-voting'), ($provider === 'btcpay') ? 'BTCPay Server' : 'Coinsnap'));
					?>
					<a href="<?php echo esc_url(admin_url('admin.php?page=coinsnap-bitcoin-voting')); ?>"><?php esc_html_e('Open the settings', 'coinsnap-bitcoin-voting'); ?></a>
				</p></div>
			<?php endif; ?>
			<?php if ($provider === 'coinsnap'): ?>
				<h4>Check <a href="https://app.coinsnap.io/transactions" target="_blank" rel="noopener noreferrer">Coinsnap app</a> for a detailed overview</h4>
			<?php elseif ($provider === 'btcpay'): ?>
				<h4>Check <a href="<?php echo esc_html($btcpay_href); ?>" target="_blank" rel="noopener noreferrer">BtcPay server</a> for a detailed overview</h4>
			<?php else: ?>
				<p>Provider not recognized.</p>
			<?php endif; ?>

			<table class="wp-list-table widefat fixed striped voting-list-table">
				<thead>
					<tr>
						<th>Date</th>
						<th>Amount</th>
						<th>Type</th>
						<th>Message</th>
						<th>Invoice ID</th>
					</tr>
				</thead>
				<tbody id="voting-list-body">
					<?php
					if (empty($donations_page)) {
						echo '<tr><td colspan="5">No donations found.</td></tr>';
					} else {
						foreach ($donations_page as $donation) {
							$this->render_donation_row($donation);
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

	private function render_donation_row($donation)
	{
		$invoice_id = $donation['id'];
		$provider = Coinsnap_Bitcoin_Voting_Security::config()['provider'];
		$isBtcpay = $provider === 'btcpay';
		$href = ($isBtcpay)
			? "https://btcpay.coincharge.io/invoices/" . esc_html($invoice_id)
			: "https://app.coinsnap.io/td/" . esc_html($invoice_id);
		$message = isset($donation['metadata']['orderNumber']) ? $donation['metadata']['orderNumber'] : '';
		$message = strlen($message) > 150 ? substr($message, 0, 150) . ' ...' : $message;
		$type = isset($donation['metadata']['type']) ? $donation['metadata']['type'] : '';
	?>
		<tr>
			<td>
				<?php echo esc_html(gmdate('Y-m-d H:i:s', (int)$donation[$isBtcpay ? 'createdTime' :  'createdAt'])); ?>
			</td>

			<td>
				<?php
				$amount =  $donation['amount'];
				$currency = $donation['currency'];
				echo esc_html(number_format($amount, $isBtcpay ? 2 : 0) . ' ' . ($isBtcpay ? $currency : 'sats'));
				?>
			</td>
			<td><?php echo esc_html($type); ?></td>
			<td><?php echo esc_html($message); ?></td>
			<td>
				<a href="<?php echo esc_url($href); ?>" class="btn btn-primary" target="_blank" rel="noopener noreferrer">
					<?php echo esc_html($invoice_id); ?>
				</a>

			</td>
		</tr>
<?php
	}
}
