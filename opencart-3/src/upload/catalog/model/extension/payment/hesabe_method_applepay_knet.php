<?php
require_once DIR_APPLICATION . 'model/extension/payment/hesabe.php';

/**
 * Apple Pay (KNET) as its own entry on the checkout.
 */
class ModelExtensionPaymentHesabeMethodApplepayKnet extends ModelExtensionPaymentHesabe {
	protected $method = 'applepay_knet';
}
