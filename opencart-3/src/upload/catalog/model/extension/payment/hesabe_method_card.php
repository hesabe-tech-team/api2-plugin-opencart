<?php
require_once DIR_APPLICATION . 'model/extension/payment/hesabe.php';

/**
 * Credit or debit card as its own entry on the checkout.
 */
class ModelExtensionPaymentHesabeMethodCard extends ModelExtensionPaymentHesabe {
	protected $method = 'card';
}
