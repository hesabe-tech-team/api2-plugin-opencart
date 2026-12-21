<?php
require_once DIR_APPLICATION . 'model/extension/payment/hesabe.php';

/**
 * Samsung Pay as its own entry on the checkout.
 */
class ModelExtensionPaymentHesabeMethodSamsungpay extends ModelExtensionPaymentHesabe {
	protected $method = 'samsungpay';
}
