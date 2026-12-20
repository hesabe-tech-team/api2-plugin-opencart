<?php
require_once DIR_APPLICATION . 'model/extension/payment/hesabe.php';

/**
 * Apple Pay as its own entry on the checkout.
 */
class ModelExtensionPaymentHesabeMethodApplepay extends ModelExtensionPaymentHesabe {
	protected $method = 'applepay';
}
