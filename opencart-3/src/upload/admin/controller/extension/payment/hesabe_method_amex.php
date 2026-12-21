<?php
/**
 * American Express as its own entry on the checkout. The Hesabe extension installs this one and holds its
 * settings.
 */
class ControllerExtensionPaymentHesabeMethodAmex extends Controller {
	public function index() {
		$this->response->redirect($this->url->link('extension/payment/hesabe', 'user_token=' . $this->session->data['user_token'], true));
	}
}
