<?php
require_once DIR_APPLICATION . 'model/extension/payment/hesabe.php';

/**
 * Deema as its own entry on the checkout.
 */
class ModelExtensionPaymentHesabeMethodDeema extends ModelExtensionPaymentHesabe {
	protected $method = 'deema';
}
