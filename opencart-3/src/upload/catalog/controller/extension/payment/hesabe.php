<?php
require_once DIR_SYSTEM . 'library/hesabe/autoload.php';

use Hesabe\OpenCart\Gateway;
use Hesabe\OpenCart\HesabeException;
use Hesabe\OpenCart\Methods;

/**
 * The checkout's side of a Hesabe payment: the confirm button, the way out to Hesabe, the way
 * back, and Hesabe's webhook.
 */
class ControllerExtensionPaymentHesabe extends Controller {
	/**
	 * The confirm button under the order summary.
	 */
	public function index() {
		$this->load->language('extension/payment/hesabe');

		$data['confirm'] = str_replace('&amp;', '&', $this->url->link('extension/payment/hesabe/confirm', '', true));

		return $this->load->view('extension/payment/hesabe', $data);
	}

	/**
	 * Starts the payment session and tells the checkout where to send the shopper.
	 */
	public function confirm() {
		$this->load->language('extension/payment/hesabe');

		$json = array();

		$code = isset($this->session->data['payment_method']['code']) ? (string)$this->session->data['payment_method']['code'] : '';

		if (!isset($this->session->data['order_id'])) {
			$json['error'] = $this->language->get('error_order');
		} elseif ($code !== 'hesabe' && strpos($code, Methods::EXTENSION_PREFIX) !== 0) {
			$json['error'] = $this->language->get('error_payment_method');
		}

		if (!$json) {
			$key = Gateway::newKey();

			try {
				// OpenCart escapes the links it builds for HTML. Hesabe gets them as they are.
				$json['redirect'] = (new Gateway($this->registry))->start(
					(int)$this->session->data['order_id'],
					$code === 'hesabe' ? Methods::ALL : substr($code, strlen(Methods::EXTENSION_PREFIX)),
					$key,
					str_replace('&amp;', '&', $this->url->link('extension/payment/hesabe/callback', 'key=' . $key, true)),
					str_replace('&amp;', '&', $this->url->link('extension/payment/hesabe/webhook', '', true))
				);
			} catch (HesabeException $exception) {
				// The reason is for the merchant. It can name the account, so the shopper does not see it.
				$this->log->write('Hesabe: order ' . (int)$this->session->data['order_id'] . ' could not start a payment. ' . $exception->getMessage());

				// An order outside the range of the method, such as one too small for Deema.
				$json['error'] = $this->language->get($exception->getCode() === HesabeException::AMOUNT_OUT_OF_RANGE ? 'error_amount' : 'error_start');
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * The shopper arrives here from Hesabe. Hesabe is asked what happened, and the shopper sees
	 * how the payment ended, as the extension's own record has it.
	 */
	public function callback() {
		$this->load->language('extension/payment/hesabe');

		$key = isset($this->request->get['key']) ? (string)$this->request->get['key'] : '';
		// The return's `data` is hex, which OpenCart's input filter leaves as it was.
		$data = isset($this->request->get['data']) ? (string)$this->request->get['data'] : '';

		$checkout = (new Gateway($this->registry))->handleReturn($key, $data);

		if ($checkout === null) {
			$this->response->redirect($this->url->link('checkout/cart', '', true));

			return;
		}

		$own = isset($this->session->data['order_id']) && (int)$this->session->data['order_id'] === (int)$checkout['order_id'];

		// OpenCart's success page empties the cart of the order in this browser's session.
		if ($checkout['status'] === 'paid' && $own) {
			$this->response->redirect($this->url->link('checkout/success', '', true));

			return;
		}

		// The checkout shows this message above its steps, with the cart as it was.
		if ($checkout['status'] === 'failed' && $own) {
			$this->session->data['error'] = sprintf($this->language->get('text_unpaid'), (int)$checkout['order_id']);

			$this->response->redirect($this->url->link('checkout/checkout', '', true));

			return;
		}

		if ($checkout['status'] === 'paid') {
			$state = 'paid';
			$continue = $this->url->link('common/home');
		} elseif ($checkout['status'] === 'failed') {
			$state = 'unpaid';
			$continue = $this->url->link('checkout/checkout', '', true);
		} elseif ($checkout['status'] === 'conflict') {
			$state = 'conflict';
			$continue = $this->url->link('information/contact');
		} else {
			// Opening this address again asks Hesabe again.
			$state = 'pending';
			$continue = $this->url->link('extension/payment/hesabe/callback', 'key=' . $key, true);
		}

		$this->document->setTitle($this->language->get('heading_' . $state));

		$view['breadcrumbs'] = array(
			array('text' => $this->language->get('text_home'), 'href' => $this->url->link('common/home')),
			array('text' => $this->language->get('heading_' . $state), 'href' => $this->url->link('extension/payment/hesabe/callback', 'key=' . $key, true))
		);

		$view['heading_title'] = $this->language->get('heading_' . $state);
		$view['text_message'] = '<p>' . sprintf($this->language->get('text_' . $state), (int)$checkout['order_id']) . '</p>';
		$view['button_continue'] = $this->language->get($state === 'pending' ? 'button_check' : ($state === 'unpaid' ? 'button_retry' : 'button_continue'));
		$view['continue'] = $continue;

		$view['column_left'] = $this->load->controller('common/column_left');
		$view['column_right'] = $this->load->controller('common/column_right');
		$view['content_top'] = $this->load->controller('common/content_top');
		$view['content_bottom'] = $this->load->controller('common/content_bottom');
		$view['footer'] = $this->load->controller('common/footer');
		$view['header'] = $this->load->controller('common/header');

		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput($this->load->view('common/success', $view));
	}

	/**
	 * Hesabe's webhook: the backup for a shopper who pays and never comes back.
	 */
	public function webhook() {
		list($status, $answer) = (new Gateway($this->registry))->handleWebhook(
			(string)file_get_contents('php://input'),
			isset($this->request->server['HTTP_X_SIGNATURE']) ? (string)$this->request->server['HTTP_X_SIGNATURE'] : ''
		);

		http_response_code($status);

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($answer));
	}
}
