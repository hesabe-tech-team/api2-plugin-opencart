<?php
require_once DIR_APPLICATION . 'model/extension/payment/hesabe.php';

/**
 * American Express as its own entry on the checkout.
 */
class ModelExtensionPaymentHesabeMethodAmex extends ModelExtensionPaymentHesabe {
	protected $method = 'amex';
}
