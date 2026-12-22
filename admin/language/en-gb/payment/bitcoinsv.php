<?php
// Heading
$_['heading_title']                       = 'Bitcoin SV (BSV)';

// Text
$_['text_extension']                      = 'Extensions';
$_['text_success']                        = 'Success: You have modified Bitcoin SV (BSV) details!';
$_['text_edit']                           = 'Edit Bitcoin SV (BSV)';
$_['text_description']                    = 'Accept Bitcoin SV (BSV) payments on OpenCart orders, straight into your own wallet.';
$_['text_bitcoinsv']                      = '<a href="https://github.com/bitcoinsv-data/opencart-bsv-gateway" target="_blank" rel="noopener"><img src="../extension/bitcoinsv/admin/view/image/payment/bitcoinsv.png" alt="Bitcoin SV (BSV)" title="Bitcoin SV (BSV)" style="height:25px"/></a>';
$_['text_speed_medium']                   = 'Medium Speed';
$_['text_speed_low']                      = 'Low Speed';
$_['text_speed_lowmedium']                = 'Low Medium Speed';
$_['text_cron_job']                       = 'Cron job';
$_['text_cron_ok']                        = 'Once an hour, on OpenCart\'s cron (its last run: %s)';
$_['text_cron_never']                     = 'Once an hour, on OpenCart\'s cron (its last run: never. Is OpenCart\'s cron job running?)';
$_['text_cron_off']                       = 'Not hooked into OpenCart\'s cron. Uninstall and install the Bitcoin SV (BSV) payment method again.';
$_['text_setup_check']                    = 'Setup check';
$_['text_testing']                        = 'Testing Bitcoin SV (BSV) setup...';
$_['text_save_first']                     = 'Click Save to save settings and then hit Test Setup';
$_['text_powered']                        = 'Powered by CoinGecko';
$_['text_gmp_missing']                    = 'Bitcoin SV (BSV) requires PHP\'s GMP extension. Learn more about it <a href="https://www.php.net/manual/en/book.gmp.php" target="_blank" rel="noopener noreferrer">here</a>.';

// Tab
$_['tab_order_status']                    = 'Order Status';

// Entry
$_['entry_status']                        = 'Status';
$_['entry_xpub']                          = 'Account extended public key (xpub)';
$_['entry_test_mode']                     = 'Test mode';
$_['entry_tpub']                          = 'Test account extended public key (tpub)';
$_['entry_policy_speed']                  = 'Policy Speed';
$_['entry_tolerance']                     = 'Underpayment Tolerance (%)';
$_['entry_total']                         = 'Total';
$_['entry_geo_zone']                      = 'Geo Zone';
$_['entry_sort_order']                    = 'Sort Order';
$_['entry_sample_address']                = 'Your address';
$_['entry_new_status']                    = 'New Status';
$_['entry_paid_status']                   = 'Paid (unconfirmed) Status';
$_['entry_settled_status']                = 'Settled Status';
$_['entry_settled_paidover_status']       = 'Settled (paid over)';
$_['entry_invalid_status']                = 'Invalid Status';
$_['entry_expired_status']                = 'Expired Status';
$_['entry_expired_partialpayment_status'] = 'Expired (partial payment) Status';
$_['entry_expired_paidlate_status']       = 'Expired (paid late) Status';

// Placeholder
$_['placeholder_key_saved']               = 'Key configured — leave blank to keep it';
$_['placeholder_sample_address']          = 'Address from your wallet (optional)';

// Help
$_['help_key']                            = 'Note: Never enter a seed phrase or private key, the Bitcoin SV (BSV) gateway never asks you to.';
$_['help_policy_speed']                   = 'How many confirmations a payment needs before the order is marked paid. Medium Speed (default): 1 confirmation. Low Medium Speed: 2 confirmations. Low Speed: 6 confirmations.';
$_['help_tolerance']                      = 'Percentage of order total by which an underpayment is still accepted (e.g. 2 = accept if paid ≥98%). Set to 0 to require exact amount.';
$_['help_total']                          = 'The checkout total the order must reach before this payment method becomes active.';

// Button
$_['button_test']                         = 'Test Setup';

// Error
$_['error_permission']                    = 'Warning: You do not have permission to modify Bitcoin SV (BSV)!';
$_['error_warning']                       = 'Warning: Please check the form carefully for errors!';
$_['error_xpub']                          = 'Account extended public key (xpub) required!';
$_['error_tpub']                          = 'Test account extended public key (tpub) required!';
$_['error_policy_speed']                  = 'Policy Speed required!';
$_['error_tolerance']                     = 'Underpayment Tolerance (%) must be between 0 and 100!';
$_['error_gmp']                           = 'The PHP GMP extension is required for the "Bitcoin SV (BSV)" payment gateway.';
$_['error_test']                          = 'Test Setup failed before it could complete. Check that your admin session is still valid.';
