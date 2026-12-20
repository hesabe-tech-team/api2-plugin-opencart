<?php
require_once DIR_APPLICATION . 'model/extension/payment/hesabe.php';

/**
 * KNET as its own entry on the checkout.
 */
class ModelExtensionPaymentHesabeMethodKnet extends ModelExtensionPaymentHesabe {
	protected $method = 'knet';
}
