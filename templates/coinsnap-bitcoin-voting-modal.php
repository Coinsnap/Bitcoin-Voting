<?php if (!defined('ABSPATH')){ exit;} ?>

<div id="<?php echo esc_html($prefix); ?>qr-container<?php echo esc_html($sufix); ?>" class="qr-container coinsnap-bitcoin-voting" data-public-donors="<?php echo esc_attr($public_donors); ?>">
    <div class="close-popup">&times;</div>
    <div id="<?php echo esc_html($prefix); ?>public-donor-popup<?php echo esc_html($sufix); ?>" class="public-donor-popup">
        
        <form class="public-donor-form">
            <?php if ($first_name !== 'hidden' || $last_name !== 'hidden' || $email !== 'hidden'){?>
            <label><?php esc_html_e('Donor Information', 'coinsnap-bitcoin-voting');?></label>
            <div class="person-grid">
            <?php if ($first_name !== 'hidden'): ?>
                <div class="person-cell">
                <input <?php echo $first_name === 'mandatory' ? 'required="required"' : ''; ?> type="text"
                    id="<?php echo esc_html($prefix); ?>first-name<?php echo esc_html($sufix); ?>"
                    placeholder="<?php esc_html_e('First Name', 'coinsnap-bitcoin-voting'); echo $first_name === 'mandatory' ? '*' : ''; ?>">
                </div>
            <?php endif; ?>

            <?php if ($last_name !== 'hidden'): ?>
                <div class="person-cell">
                    <input <?php echo $last_name === 'mandatory' ? 'required="required"' : ''; ?> type="text"
                    id="<?php echo esc_html($prefix); ?>last-name<?php echo esc_html($sufix); ?>"
                    placeholder="<?php esc_html_e('Last Name', 'coinsnap-bitcoin-voting'); echo $last_name === 'mandatory' ? '*' : ''; ?>">
                </div>
            <?php endif; ?>

            <?php if ($email !== 'hidden'): ?>
                <div class="person-cell">
                <input <?php echo $email === 'mandatory' ? 'required' : ''; ?> type="email"
                    id="<?php echo esc_html($prefix); ?>donor-email<?php echo esc_html($sufix); ?>"
                    placeholder="<?php esc_html_e('Email', 'coinsnap-bitcoin-voting'); echo $email === 'mandatory' ? '*' : ''; ?>">
                </div>
            <?php endif; ?>
            </div>
                
                <?php
            
            }?>

            <?php if ($address !== 'hidden'): ?>
                <label><?php esc_html_e('Address', 'coinsnap-bitcoin-voting');?></label>
                <div class="address-grid">
                    <div class="address-row">
                        <div class="address-cell half">
                            <input <?php echo $address === 'mandatory' ? 'required="required"' : ''; ?> type="text"
                            id="<?php echo esc_html($prefix); ?>street<?php echo esc_html($sufix); ?>"
                            placeholder="<?php esc_html_e('Street', 'coinsnap-bitcoin-voting'); echo ($address === 'mandatory')? '*' : '';?>" />
                        </div>
                        <div class="address-cell quart">
                        <input <?php echo $address === 'mandatory' ? 'required="required"' : ''; ?> type="text"
                            id="<?php echo esc_html($prefix); ?>house-number<?php echo esc_html($sufix); ?>"
                            placeholder="<?php esc_html_e('No.', 'coinsnap-bitcoin-voting'); echo ($address === 'mandatory')? '*' : '';?>" />
                        </div>
                        <div class="address-cell quart">
                        <input <?php echo $address === 'mandatory' ? 'required="required"' : ''; ?> type="text"
                            id="<?php echo esc_html($prefix); ?>postal<?php echo esc_html($sufix); ?>"
                            placeholder="<?php esc_html_e('ZIP', 'coinsnap-bitcoin-voting'); echo ($address === 'mandatory')? '*' : '';?>" />
                        </div>
                    </div>
                    <div class="address-row">
                        <div class="address-cell half">
                        <input <?php echo $address === 'mandatory' ? 'required="required"' : ''; ?>
                            type="text"
                            id="<?php echo esc_html($prefix); ?>town<?php echo esc_html($sufix); ?>"
                            placeholder="<?php esc_html_e('Town', 'coinsnap-bitcoin-voting'); echo ($address === 'mandatory')? '*' : '';?>" />
                        </div>
                        <div class="address-cell half">
                        <input <?php echo $address === 'mandatory' ? 'required="required"' : ''; ?> type="text"
                            id="<?php echo esc_html($prefix); ?>country<?php echo esc_html($sufix); ?>"
                            placeholder="<?php esc_html_e('Country', 'coinsnap-bitcoin-voting'); echo ($address === 'mandatory')? '*' : '';?>" />
                        </div>
                    </div>
                </div>
            <?php endif; ?>
                
        <?php if ($custom !== 'hidden'): ?>
                <label for="<?php echo esc_html($prefix); ?>custom<?php echo esc_html($sufix); ?>"><?php echo esc_html($custom_name);?></label>
                <input <?php echo $custom === 'mandatory' ? 'required="required"' : ''; ?> type="text"
                    id="<?php echo esc_html($prefix); ?>custom<?php echo esc_html($sufix); ?>"
                    placeholder="<?php echo esc_html($custom_name); echo ($custom === 'mandatory')? '*' : '';?>">
        <?php endif; ?>
            <div class="error-message" style="display: none;" role="alert" id="<?php echo esc_html($prefix); ?>invoice-error<?php echo esc_html($sufix); ?>" data-default-message="<?php esc_attr_e('The payment could not be created. Please try again later.', 'coinsnap-bitcoin-voting'); ?>"></div>
            <button type="submit" id="<?php echo esc_html($prefix); ?>public-donors-pay<?php echo esc_html($sufix); ?>"><?php esc_html_e('Pay with Bitcoin', 'coinsnap-bitcoin-voting');?></button>
        </form>
    </div>
    <div id="<?php echo esc_html($prefix); ?>payment-loading<?php echo esc_html($sufix); ?>" class="payment-loading">
        <div id="<?php echo esc_html($prefix); ?>qr-spinner<?php echo esc_html($sufix); ?>" class="loader qr-spinner"></div>
    </div>
    <div id="<?php echo esc_html($prefix); ?>payment-popup<?php echo esc_html($sufix); ?>" class="payment-popup">
        <h4 class="qr-amount" id="<?php echo esc_html($prefix); ?>qr-amount<?php echo esc_html($sufix); ?>"></h4>
        <p class="qr-fiat" id="<?php echo esc_html($prefix); ?>qr-fiat<?php echo esc_html($sufix); ?>"></p>
        <div style="position: relative;">
            <img class="qr-code" style="display: none;" id="<?php echo esc_html($prefix); ?>qrCode<?php echo esc_html($sufix); ?>" alt="QR Code">
            <img class="qr-code-btc" id="<?php echo esc_html($prefix); ?>qrCodeBtc<?php echo esc_html($sufix); ?>" alt="QR Code Btc" src="<?php echo esc_url(COINSNAP_BITCOIN_VOTING_PLUGIN_DIR . 'assets/images/bitcoinqr.svg'); ?>">
        </div>
        <details open class="qr-details">
            <summary id="<?php echo esc_html($prefix); ?>qr-summary<?php echo esc_html($sufix); ?>" class="qr-summary">Details <span class="qr-dropdown">&#9660;</span></summary>
            <div class="qr-address-wrapper" id="<?php echo esc_html($prefix); ?>lightning-wrapper<?php echo esc_html($sufix); ?>" style="display: none; margin-top:8px">
                <div class="qr-address-title">
                    <?php esc_html_e('Lightning', 'coinsnap-bitcoin-voting');?>:
                </div>
                <div id="<?php echo esc_html($prefix); ?>qr-lightning-container<?php echo esc_html($sufix); ?>" style="display: none;" class="qr-lightning-container">
                    <div class="qr-lightning" id="<?php echo esc_html($prefix); ?>qr-lightning<?php echo esc_html($sufix); ?>"></div>
                    <svg class="qr-copy-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#8f979e" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect>
                        <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>
                    </svg>
                </div>
            </div>
            <div id="<?php echo esc_html($prefix); ?>btc-wrapper<?php echo esc_html($sufix); ?>" style="display: none; margin-top:12px" class="qr-address-wrapper">
                <div class="qr-address-title">
                    <?php esc_html_e('Address', 'coinsnap-bitcoin-voting');?>:
                </div>
                <div id="<?php echo esc_html($prefix); ?>qr-btc-container<?php echo esc_html($sufix); ?>" style="display: none;" class="qr-lightning-container">
                    <div class="qr-lightning" id="<?php echo esc_html($prefix); ?>qr-btc<?php echo esc_html($sufix); ?>"></div>
                    <svg class="qr-copy-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#8f979e" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect>
                        <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>
                    </svg>
                </div>
            </div>
        </details>
        <a id="<?php echo esc_html($prefix);?>pay-in-wallet<?php echo esc_html($sufix);?>" class="qr-pay-in-wallet"><?php esc_html_e('Pay in wallet','coinsnap-bitcoin-voting'); ?></a>
        <a id="<?php echo esc_html($prefix);?>checkout-link<?php echo esc_html($sufix);?>" class="qr-checkout-link" style="display: none; margin-top: 10px; text-align: center; font-size: 14px;" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open the payment page','coinsnap-bitcoin-voting'); ?></a>
    </div>
    <div id="<?php echo esc_html($prefix); ?>thank-you-popup<?php echo esc_html($sufix); ?>" class="thank-you-popup">
        <img class="checkmark-img" id="checkmark" alt="Checkmark" src="<?php echo esc_url(COINSNAP_BITCOIN_VOTING_PLUGIN_DIR . 'assets/images/checkmark.svg'); ?>">
        <h3 style="margin: 10px 0 0 0;"><?php echo esc_html($thank_you); ?></h3>
    </div>
</div>