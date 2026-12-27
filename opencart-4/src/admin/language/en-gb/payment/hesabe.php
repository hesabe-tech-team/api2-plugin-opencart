<?php
// Heading
$_['heading_title']          = 'Hesabe';

// Text
$_['text_extension']         = 'Extensions';
$_['text_edit']              = 'Edit Hesabe';
$_['text_success']           = 'The Hesabe settings are saved.';
$_['text_success_methods']   = 'The Hesabe settings are saved. Hesabe lists these payment methods for the account: %s.';
$_['text_sandbox']           = 'Sandbox (test payments)';
$_['text_production']        = 'Production (real payments)';
$_['text_display_methods']   = 'List each payment method';
$_['text_display_page']      = 'One entry that opens Hesabe\'s payment page with every method';
$_['text_method_knet']       = 'KNET';
$_['text_method_card']       = 'Credit or debit card (Visa, Mastercard)';
$_['text_method_amex']       = 'American Express';
$_['text_method_applepay']   = 'Apple Pay';
$_['text_method_applepay_knet'] = 'Apple Pay (KNET)';
$_['text_method_googlepay']  = 'Google Pay';
$_['text_method_samsungpay'] = 'Samsung Pay';
$_['text_method_deema']      = 'Deema';
$_['text_not_on_account']    = 'Not on this Hesabe account';
$_['text_all_zones']         = 'All Zones';

// Section
$_['text_section_account']  = 'Hesabe account';
$_['text_section_checkout'] = 'Checkout';

// Entry
$_['entry_status']           = 'Status';
$_['entry_environment']      = 'Environment';
$_['entry_merchant_code']    = 'Merchant Code';
$_['entry_access_code']      = 'Access Code';
$_['entry_secret_key']       = 'Secret Key';
$_['entry_iv_key']           = 'IV Key';
$_['entry_display']          = 'Checkout shows';
$_['entry_methods']          = 'Payment methods';
$_['entry_order_status']     = 'Paid order status';
$_['entry_geo_zone']         = 'Geo Zone';
$_['entry_sort_order']       = 'Sort Order';

// Help
$_['help_environment']       = 'Each environment has its own four keys. Sandbox keys do not work on production.';
$_['help_keys']              = 'From the Hesabe Merchant Panel, under Profile, Merchant Keys.';
$_['help_secret_key']        = '32 characters.';
$_['help_iv_key']            = '16 characters.';
$_['help_methods']           = 'The checkout lists the ticked methods that the Hesabe account has. Deema is listed for orders of 10.000 KWD or more. Saving reads the account\'s methods from Hesabe.';
$_['help_order_status']      = 'The status an order gets when Hesabe confirms its payment. An unpaid order stays a missing order.';

// Error
$_['error_permission']       = 'Warning: You do not have permission to modify the Hesabe settings!';
$_['error_merchant_code']    = 'The Merchant Code is required.';
$_['error_access_code']      = 'The Access Code is required.';
$_['error_secret_key']       = 'The Secret Key must be 32 characters.';
$_['error_iv_key']           = 'The IV Key must be 16 characters.';
$_['error_methods']          = 'Tick at least one payment method.';
$_['error_order_status']     = 'Choose the status of a paid order.';
$_['error_connection']       = 'The settings were not saved, because the keys did not work with Hesabe. %s';
