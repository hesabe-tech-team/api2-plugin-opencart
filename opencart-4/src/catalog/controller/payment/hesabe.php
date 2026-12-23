<?php
namespace Opencart\Catalog\Controller\Extension\Hesabe\Payment;

require_once DIR_EXTENSION . 'hesabe/system/library/hesabe/autoload.php';

use Hesabe\OpenCart\Gateway;
use Hesabe\OpenCart\HesabeException;

/**
 * The checkout's side of a Hesabe payment: the confirm button, the way out to Hesabe, the way
 * back, and Hesabe's webhook.
 */
class Hesabe extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/hesabe/payment/hesabe';

	/**
	 * The confirm button under the order summary.
	 */
	public function index(): string {
		$this->load->language(self::ROUTE);

		$data['confirm'] = $this->url->link(self::ROUTE . '.confirm', 'language=' . $this->config->get('config_language'), true);

		return $this->load->view(self::ROUTE, $data);
	}

	/**
	 * Starts the payment session and tells the checkout where to send the shopper.
	 */
	public function confirm(): void {
		$this->load->language(self::ROUTE);

		$json = [];

		$code = (string)($this->session->data['payment_method']['code'] ?? '');

		if (!isset($this->session->data['order_id'])) {
			$json['error'] = $this->language->get('error_order');
		} elseif (strncmp($code, 'hesabe.', 7) !== 0) {
			$json['error'] = $this->language->get('error_payment_method');
		}

		$gateway = new Gateway($this->registry);
		$language = 'language=' . $this->config->get('config_language');

		// OpenCart 4 keeps an order in the session until its success page. An order that Hesabe's
		// webhook paid while the shopper was away goes there now, not to a second payment.
		if (!$json && $gateway->isPaid((int)$this->session->data['order_id'])) {
			$json['redirect'] = $this->url->link('checkout/success', $language, true);
		}

		if (!$json) {
			$key = Gateway::newKey();

			try {
				$json['redirect'] = $gateway->start(
					(int)$this->session->data['order_id'],
					substr($code, 7),
					$key,
					$this->url->link(self::ROUTE . '.callback', $language . '&key=' . $key, true),
					$this->url->link(self::ROUTE . '.webhook', '', true)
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
	 * The shopper arrives here from Hesabe. Hesabe is asked what happened, and the shopper is
	 * passed on to complete().
	 *
	 * OpenCart's session cookie is SameSite=Strict by default, so a browser holds it back on
	 * the way in from another site, and OpenCart answers such a request with a new, empty
	 * session. That cookie is dropped here, which leaves the shopper's own in place, and the
	 * next page is asked for by this page, which is the shop's own, so the browser sends it.
	 */
	public function callback(): void {
		$this->load->language(self::ROUTE);

		header_remove('Set-Cookie');

		$key = (string)($this->request->get['key'] ?? '');
		// The return's `data` is hex, which OpenCart's input filter leaves as it was.
		$data = (string)($this->request->get['data'] ?? '');

		(new Gateway($this->registry))->handleReturn($key, $data);

		$view['title'] = $this->language->get('text_returning');
		$view['continue'] = $this->url->link(self::ROUTE . '.complete', 'language=' . $this->config->get('config_language') . '&key=' . rawurlencode($key));
		$view['button_continue'] = $this->language->get('button_continue');
		$view['direction'] = $this->language->get('direction');
		$view['lang'] = $this->language->get('code');

		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput($this->load->view(self::ROUTE . '_return', $view));
	}

	/**
	 * Shows the shopper how the payment ended, as the extension's own record has it.
	 */
	public function complete(): void {
		$this->load->language(self::ROUTE);

		$language = 'language=' . $this->config->get('config_language');

		$checkout = (new Gateway($this->registry))->outcome((string)($this->request->get['key'] ?? ''));

		if ($checkout === null) {
			$this->response->redirect($this->url->link('checkout/cart', $language, true));

			return;
		}

		$own = isset($this->session->data['order_id']) && (int)$this->session->data['order_id'] === (int)$checkout['order_id'];

		// OpenCart's success page empties the cart of the order in this browser's session.
		if ($checkout['status'] === 'paid' && $own) {
			$this->response->redirect($this->url->link('checkout/success', $language, true));

			return;
		}

		if ($checkout['status'] === 'paid') {
			$state = 'paid';
			$continue = $this->url->link('common/home', $language);
		} elseif ($checkout['status'] === 'failed') {
			$state = 'unpaid';
			$continue = $this->url->link('checkout/checkout', $language);
		} elseif ($checkout['status'] === 'conflict') {
			$state = 'conflict';
			$continue = $this->url->link('information/contact', $language);
		} else {
			$state = 'pending';
			$continue = $this->url->link(self::ROUTE . '.complete', $language . '&key=' . rawurlencode((string)$this->request->get['key']));
		}

		$this->document->setTitle($this->language->get('heading_' . $state));

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/home', $language)],
			['text' => $this->language->get('heading_' . $state), 'href' => $this->url->link(self::ROUTE . '.complete', $language . '&key=' . rawurlencode((string)$this->request->get['key']))]
		];

		$data['heading_title'] = $this->language->get('heading_' . $state);
		$data['text_message'] = '<p>' . sprintf($this->language->get('text_' . $state), (int)$checkout['order_id']) . '</p>';
		$data['button_continue'] = $this->language->get($state === 'pending' ? 'button_check' : ($state === 'unpaid' ? 'button_retry' : 'button_continue'));
		$data['continue'] = $continue;

		$data['column_left'] = $this->load->controller('common/column_left');
		$data['column_right'] = $this->load->controller('common/column_right');
		$data['content_top'] = $this->load->controller('common/content_top');
		$data['content_bottom'] = $this->load->controller('common/content_bottom');
		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput($this->load->view('common/success', $data));
	}

	/**
	 * Hesabe's webhook: the backup for a shopper who pays and never comes back.
	 */
	public function webhook(): void {
		[$status, $answer] = (new Gateway($this->registry))->handleWebhook(
			(string)file_get_contents('php://input'),
			(string)($this->request->server['HTTP_X_SIGNATURE'] ?? '')
		);

		http_response_code($status);

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($answer));
	}
}
