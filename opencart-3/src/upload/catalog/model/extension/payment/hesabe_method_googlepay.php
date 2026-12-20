<?php
require_once DIR_APPLICATION . 'model/extension/payment/hesabe.php';

/**
 * Google Pay as its own entry on the checkout.
 */
class ModelExtensionPaymentHesabeMethodGooglepay extends ModelExtensionPaymentHesabe {
	protected $method = 'googlepay';
}
