<?php
if (!defined('ABSPATH')){ exit; }

require_once plugin_dir_path(__FILE__) . 'class-coinsnap-bitcoin-voting-list.php';

class Bitcoin_Voting_Settings{
    private $donation_list;

    public function __construct(){
        $this->donation_list = new Bitcoin_Donation_List();

        // Register menus
        add_action('admin_menu', [$this, 'coinsnap_bitcoin_voting_add_admin_menu']);
        add_action('admin_init', [$this, 'coinsnap_bitcoin_voting_settings_init']);
    }

    function coinsnap_bitcoin_voting_add_admin_menu()
    {
        add_menu_page(
            'Coinsnap Bitcoin Voting',
            'Coinsnap Bitcoin Voting',
            'manage_options',
            'coinsnap-bitcoin-voting',
            [$this, 'coinsnap_bitcoin_voting_options_page'],
            plugin_dir_url(dirname(__FILE__)) . 'assets/images/bitcoin.svg',

            100
        );
        add_submenu_page(
            'coinsnap-bitcoin-voting',
            'Settings',
            'Settings',
            'manage_options',
            'coinsnap-bitcoin-voting',
            [$this, 'coinsnap_bitcoin_voting_options_page']
        );

        add_submenu_page(
            'coinsnap-bitcoin-voting',
            'Donations',
            'Donations',
            'manage_options',
            'coinsnap-bitcoin-voting-donation-list',
            [$this->donation_list, 'render_donations_page']
        );

        add_submenu_page(
            'coinsnap-bitcoin-voting',
            'Polls',
            'Polls',
            'manage_options',
            'edit.php?post_type=coinsnap-polls'
        );

        add_submenu_page(
            'coinsnap-bitcoin-voting',
            'Donor Information',
            'Donor Information',
            'manage_options',
            'edit.php?post_type=coinsnap-pds'
        );
    }

    function coinsnap_bitcoin_voting_settings_init()
    {
        register_setting('coinsnap_bitcoin_voting_settings', 'coinsnap_bitcoin_voting_options', [
            'type'              => 'array',
            'sanitize_callback' => [$this, 'sanitize_options']
        ]);

        // Provider Section
        add_settings_section(
            'coinsnap_bitcoin_voting_provider_section',
            'General Settings',
            [$this, 'provider_section_callback'],
            'coinsnap-bitcoin-voting'
        );

        add_settings_field(
            'provider',
            'Payment Gateway',
            [$this, 'render_field'],
            'coinsnap-bitcoin-voting',
            'coinsnap_bitcoin_voting_provider_section',
            [
                'label_for' => 'provider',
                'type'      => 'select',
                'options'   => [
                    'coinsnap' => 'Coinsnap',
                    'btcpay'   => 'BTCPay'
                ]
            ]
        );
        
        add_settings_field(
            'theme',
            'Theme',
            [$this, 'render_field'],
            'coinsnap-bitcoin-voting',
            'coinsnap_bitcoin_voting_provider_section',
            [
                'label_for' => 'theme',
                'type'      => 'select',
                'options'   => [
                    'light' => 'Light',
                    'dark'   => 'Dark'
                ]
            ]
        );

        // Add ngrok field if site is running on localhost
        if (strpos(get_site_url(), 'localhost') !== false) {
            add_settings_field(
                'ngrok_url',
                'Ngrok URL',
                [$this, 'render_field'],
                'coinsnap-bitcoin-voting',
                'coinsnap_bitcoin_voting_provider_section',
                [
                    'label_for' => 'ngrok_url',
                    'type'      => 'text',
                    'description' => 'Enter your ngrok URL for webhook testing (e.g., https://your-tunnel.ngrok.io)'
                ]
            );
        }

        // Coinsnap Section
        add_settings_section(
            'coinsnap_bitcoin_voting_coinsnap_section',
            'Coinsnap Settings',
            [$this, 'coinsnap_section_callback'],
            'coinsnap-bitcoin-voting'
        );

        add_settings_field(
            'coinsnap_store_id',
            'Coinsnap Store ID',
            [$this, 'render_field'],
            'coinsnap-bitcoin-voting',
            'coinsnap_bitcoin_voting_coinsnap_section',
            [
                'label_for' => 'coinsnap_store_id',
                'type'      => 'text'
            ]
        );

        add_settings_field(
            'coinsnap_api_key',
            'Coinsnap API Key',
            [$this, 'render_field'],
            'coinsnap-bitcoin-voting',
            'coinsnap_bitcoin_voting_coinsnap_section',
            [
                'label_for' => 'coinsnap_api_key',
                'type'      => 'secret'
            ]
        );

        add_settings_field(
            'check_connection_coinsnap',
            'Check Connection',
            [$this, 'render_field'],
            'coinsnap-bitcoin-voting',
            'coinsnap_bitcoin_voting_coinsnap_section',
            [
                'label_for' => 'check_connection_coinsnap',
                'type'      => 'check_connection',
                'id'        => 'check_connection_coinsnap'

            ]
        );

        // BTCPay Section
        add_settings_section(
            'coinsnap_bitcoin_voting_btcpay_section',
            'BTCPay Settings',
            [$this, 'btcpay_section_callback'],
            'coinsnap-bitcoin-voting'
        );

        add_settings_field(
            'btcpay_url',
            'BTCPay URL',
            [$this, 'render_field'],
            'coinsnap-bitcoin-voting',
            'coinsnap_bitcoin_voting_btcpay_section',
            [
                'label_for' => 'btcpay_url',
                'type'      => 'text',
                'description' => '<button class="button btcpay-apikey-link" type="button" id="coinsnap_bitcoin_voting_btcpay_wizard_button" target="_blank">'. esc_html__('Generate API key','coinsnap-bitcoin-voting') .'</button>'
            ]
        );
        
        add_settings_field(
            'btcpay_store_id',
            'BTCPay Store ID',
            [$this, 'render_field'],
            'coinsnap-bitcoin-voting',
            'coinsnap_bitcoin_voting_btcpay_section',
            [
                'label_for' => 'btcpay_store_id',
                'type'      => 'text'
            ]
        );

        add_settings_field(
            'btcpay_api_key',
            'BTCPay API Key',
            [$this, 'render_field'],
            'coinsnap-bitcoin-voting',
            'coinsnap_bitcoin_voting_btcpay_section',
            [
                'label_for' => 'btcpay_api_key',
                'type'      => 'secret'
            ]
        );
        
        add_settings_field(
            'check_connection_btcpay',
            'Check Connection',
            [$this, 'render_field'],
            'coinsnap-bitcoin-voting',
            'coinsnap_bitcoin_voting_btcpay_section',
            [
                'label_for' => 'check_connection_btcpay',
                'type'      => 'check_connection',
                'id'        => 'check_connection_btcpay'
            ]
        );
    }

    public function sanitize_options($options)
    {
        $options = is_array($options) ? $options : [];
        $stored = (array) get_option('coinsnap_bitcoin_voting_options', []);
        $sanitized = [];

        foreach (['provider', 'theme', 'coinsnap_store_id', 'btcpay_store_id'] as $key) {
            if (isset($options[$key])) {
                $sanitized[$key] = sanitize_text_field($options[$key]);
            } elseif (isset($stored[$key])) {
                $sanitized[$key] = $stored[$key];
            }
        }
        foreach (['btcpay_url', 'ngrok_url'] as $key) {
            if (isset($options[$key])) {
                $sanitized[$key] = rtrim(esc_url_raw($options[$key]), '/');
            } elseif (isset($stored[$key])) {
                $sanitized[$key] = $stored[$key];
            }
        }

        // An empty key field keeps the stored key.
        foreach (['coinsnap_api_key', 'btcpay_api_key'] as $key) {
            $submitted = isset($options[$key]) ? trim(sanitize_text_field($options[$key])) : '';
            $sanitized[$key] = $submitted !== '' ? $submitted : (string) ($stored[$key] ?? '');
        }

        // Every save leaves the same connection keys, also when only the BTCPay URL is stored
        // ("Generate API key" before the first save). Coinsnap is the provider until one is chosen.
        $sanitized += ['provider' => 'coinsnap', 'coinsnap_store_id' => '', 'btcpay_store_id' => '', 'btcpay_url' => ''];

        // A BTCPay key belongs to one server: a new URL without a new key drops it (6.14).
        $oldUrl = rtrim((string) ($stored['btcpay_url'] ?? ''), '/');
        $newUrl = (string) ($sanitized['btcpay_url'] ?? '');
        $newBtcpayKey = $sanitized['btcpay_api_key'] !== (string) ($stored['btcpay_api_key'] ?? '');
        if ($newUrl !== $oldUrl && !$newBtcpayKey) {
            $sanitized['btcpay_api_key'] = '';
        }

        // A pasted BTCPay key is accepted only if it is limited to the configured store.
        if ($newBtcpayKey && $sanitized['btcpay_api_key'] !== '') {
            $permissions = Coinsnap_Bitcoin_Voting_Security::btcpay_key_permissions($newUrl, $sanitized['btcpay_api_key']);
            if ($permissions === null || !Coinsnap_Bitcoin_Voting_Security::btcpay_key_is_acceptable($permissions, (string) ($sanitized['btcpay_store_id'] ?? ''))) {
                add_settings_error('coinsnap_bitcoin_voting_settings', 'btcpay_key_refused',
                    __('This BTCPay API key was refused. Use a key limited to this one store, with only the permissions the plugin needs.', 'coinsnap-bitcoin-voting'), 'error');
                $sanitized['btcpay_api_key'] = ($newUrl === $oldUrl) ? (string) ($stored['btcpay_api_key'] ?? '') : '';
            }
        }

        // Check if provider is working
        if (($sanitized['provider'] ?? '') === 'coinsnap' && !empty($sanitized['coinsnap_store_id']) && $sanitized['coinsnap_api_key'] !== '') {
            $this->check_coinsnap_connection($sanitized['coinsnap_store_id'], $sanitized['coinsnap_api_key']);
        } elseif (($sanitized['provider'] ?? '') === 'btcpay' && !empty($sanitized['btcpay_store_id']) && $sanitized['btcpay_api_key'] !== '' && $newUrl !== '') {
            $this->check_btcpay_connection($sanitized['btcpay_store_id'], $sanitized['btcpay_api_key'], $newUrl);
        }

        return $sanitized;
    }

    public function check_coinsnap_connection($coinsnap_store_id, $coinsnap_api_key)
    {
        $response = wp_remote_get("https://app.coinsnap.io/api/v1/stores/" . rawurlencode($coinsnap_store_id), [
            'headers' => [
                'X-api-key' => $coinsnap_api_key,
            ],
        ]);

        if (is_wp_error($response)) {
            add_settings_error(
                'coinsnap_bitcoin_voting_settings',
                'coinsnap_connection_error',
                'Error connecting to Coinsnap. Please check your API key and store ID.',
                'error'
            );
        } else {

            $response_code = wp_remote_retrieve_response_code($response);

            if ($response_code !== 200) {
                add_settings_error(
                    'coinsnap_bitcoin_voting_settings',
                    'coinsnap_response_error',
                    'Coinsnap responded with an error. Please verify your credentials.',
                    'error'
                );
            }
        }
    }

    public function check_btcpay_connection($btcpay_store_id, $btcpay_api_key, $btcpay_url)
    {

        $response = wp_remote_get(rtrim($btcpay_url, '/') . "/api/v1/stores/" . rawurlencode($btcpay_store_id), [
            'headers' => [
                'Authorization' => 'token ' . $btcpay_api_key,
            ],
        ]);

        if (is_wp_error($response)) {
            add_settings_error(
                'coinsnap_bitcoin_voting_settings',
                'btcpay_connection_error',
                'Error connecting to Btcpay. Please check your API key and store ID.',
                'error'
            );
        } else {

            $response_code = wp_remote_retrieve_response_code($response);

            if ($response_code !== 200) {
                add_settings_error(
                    'coinsnap_bitcoin_voting_settings',
                    'btcpay_response_error',
                    'Btcpay responded with an error. Please verify your credentials.',
                    'error'
                );
            }
        }
    }

    // Optional section callbacks for additional descriptions
    public function provider_section_callback()
    {
        echo esc_html_e('Select your preferred payment provider and configure its settings below.', 'coinsnap-bitcoin-voting');
    }

    public function coinsnap_section_callback()
    {
        echo esc_html_e('Enter your Coinsnap credentials here if you selected Coinsnap as your payment provider.', 'coinsnap-bitcoin-voting');
    }

    public function btcpay_section_callback()
    {
        echo esc_html_e('Enter your BTCPay credentials here if you selected BTCPay as your payment provider.', 'coinsnap-bitcoin-voting');
    }

    function coinsnap_bitcoin_voting_section_general_callback()
    {
        echo esc_html__('Configure the plugin settings below.', 'coinsnap-bitcoin-voting');
    }

    /**
     * Renders a specific settings section manually.
     *
     * @param string $section_id The ID of the section to render.
     */
    private function render_section($section_id)
    {
        global $wp_settings_sections, $wp_settings_fields;
        if (! isset($wp_settings_sections['coinsnap-bitcoin-voting'][$section_id])) {
            return;
        }

        $section = $wp_settings_sections['coinsnap-bitcoin-voting'][$section_id];

        if ($section['title']) {
            echo '<h3>' . esc_html($section['title']) . '</h3>';
        }
        if ($section['callback']) {
            call_user_func($section['callback'], $section);
        }

        if (! empty($wp_settings_fields['coinsnap-bitcoin-voting'][$section_id])) {
            echo '<table class="form-table">';
            do_settings_fields('coinsnap-bitcoin-voting', $section_id);
            echo '</table>';
        }
    }

    public function render_field($args)
    {
        $options     = get_option('coinsnap_bitcoin_voting_options', []);
        $field_id    = $args['label_for'];
        $field_type  = $args['type'];
        $field_value = isset($options[$field_id]) ? $options[$field_id] : '';
        $defaults = [
            'default_message' => 'Thank you for your work',
            'default_amount'  => '5',
            'button_text'     => 'Donate',
            'title_text'      => 'Donate with Bitcoin',
            'shoutout_default_message' => 'Thank you!',
            'shoutout_default_amount'  => '5',
            'shoutout_button_text'     => 'Shoutout',
            'shoutout_title_text'      => 'Bitcoin Shoutouts',
            'shoutout_minimum_amount'  => '21',
            'shoutout_premium_amount'  => '21000'
        ];
        if ($field_type == 'text') {
            $field_value = isset($options[$field_id]) ? $options[$field_id] : ($defaults[$field_id] ?? '');
        }
        switch ($field_type) {
            case 'select':
                echo '<select 
                id="' . esc_attr($field_id) . '" 
                name="coinsnap_bitcoin_voting_options[' . esc_attr($field_id) . ']"
                class="regular-text">';
                foreach ($args['options'] as $value => $label) {
                    echo '<option value="' . esc_attr($value) . '"' .
                        selected($field_value, $value, false) . '>' .
                        esc_html($label) . '</option>';
                }
                echo '</select>';
                break;

            case 'check_connection':
                $id = isset($args['id']) ? $args['id'] : 'check_connection';

                $url = wp_nonce_url(admin_url('admin-post.php?action=coinsnap_bitcoin_voting_register_webhook'), 'coinsnap_bitcoin_voting_register_webhook');
                echo '<div><a class="button" id="' . esc_attr($id) . '_button" href="' . esc_url($url) . '">' . esc_html__('Check and connect webhook','coinsnap-bitcoin-voting') . '</a> <span id="' . esc_attr($id) . '"></span></div>';
                break;

            case 'secret':
                // Proves a key exists; never shows it (1).
                $hint = Coinsnap_Bitcoin_Voting_Security::secret_hint((string) $field_value);
                echo '<input type="password" id="' . esc_attr($field_id) . '" name="coinsnap_bitcoin_voting_options[' . esc_attr($field_id) . ']" value="" autocomplete="new-password" class="regular-text" placeholder="' . esc_attr($hint !== '' ? $hint : __('Paste your API key', 'coinsnap-bitcoin-voting')) . '">';
                if ($hint !== '') {
                    echo '<p class="description">' . esc_html__('Leave empty to keep the saved key.', 'coinsnap-bitcoin-voting') . '</p>';
                }
                break;

            case 'text':
                echo '<input type="text" 
                id="' . esc_attr($field_id) . '" 
                name="coinsnap_bitcoin_voting_options[' . esc_attr($field_id) . ']" 
                value="' . esc_attr($field_value) . '" 
                class="regular-text"' .
                    (isset($args['readonly']) && $args['readonly'] ? ' readonly' : '') .
                    (isset($args['value']) ? ' value="' . esc_attr($args['value']) . '"' : '') .
                    '>';
                break;
        }

        if (isset($args['description']) && !empty($args['description'])) {
            echo '<p class="description">' . wp_kses($args['description'],[
                'a' => ['href'  => true,'title' => true,'class' => true], 
                'b' => [], 
                'button' => ['class' => true,'type' => true, 'id' => true, 'target' => true]
                ]) . '</p>';
        }
    }

    public function coinsnap_bitcoin_voting_options_page(){
?>
        <div class="wrap">
            <h1>Coinsnap Bitcoin Voting Settings</h1>
            <?php settings_errors('coinsnap_bitcoin_voting_settings'); ?>
            <?php
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
            $voting_webhook = isset($_GET['voting_webhook']) ? sanitize_key(wp_unslash($_GET['voting_webhook'])) : '';
            if ($voting_webhook === 'ok') {
                echo '<div class="notice notice-success"><p>' . esc_html__('Webhook connected.', 'coinsnap-bitcoin-voting') . '</p></div>';
            } elseif ($voting_webhook === 'failed') {
                $voting_webhook_reason = Coinsnap_Bitcoin_Voting_Security::webhook_error();
                echo '<div class="notice notice-error"><p>' . esc_html__('Could not connect the webhook. Check the store ID and API key.', 'coinsnap-bitcoin-voting');
                if ($voting_webhook_reason !== '') {
                    $voting_webhook_provider = (Coinsnap_Bitcoin_Voting_Security::config()['provider'] === 'btcpay') ? 'BTCPay Server' : 'Coinsnap';
                    /* translators: 1: Coinsnap or BTCPay Server, 2: the reason the provider gave, e.g. "HTTP 400: Webhook URL must be a valid HTTPS URL." */
                    echo ' ' . esc_html(sprintf(__('%1$s answered: %2$s', 'coinsnap-bitcoin-voting'), $voting_webhook_provider, $voting_webhook_reason));
                }
                echo '</p></div>';
            }
            ?>
            <div class="coinsnapConnectionStatus"></div>
            <form method="post" action="options.php">
                <?php
                settings_fields('coinsnap_bitcoin_voting_settings');
                // Render the General Settings Section
                echo '<div id="general" class="tab-content active">';
                $this->render_section('coinsnap_bitcoin_voting_provider_section');
                // Render Coinsnap Settings inside a wrapper
                echo '<div id="coinsnap-settings-wrapper" class="provider-settings tab-content">';
                $this->render_section('coinsnap_bitcoin_voting_coinsnap_section');
                echo '</div>';

                // Render BTCPay Settings inside a wrapper
                echo '<div id="btcpay-settings-wrapper" class="provider-settings tab-content">';
                $this->render_section('coinsnap_bitcoin_voting_btcpay_section');
                echo '</div>';
                echo '</div>';
                ?>
                <?php
                // Render submit button
                submit_button();
                ?>
            </form>
        </div>
<?php
    }
}
new Bitcoin_Voting_Settings();
