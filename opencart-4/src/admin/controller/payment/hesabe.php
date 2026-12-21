<?php
namespace Opencart\Admin\Controller\Extension\Hesabe\Payment;

require_once DIR_EXTENSION . 'hesabe/system/library/hesabe/autoload.php';

use Hesabe\OpenCart\Gateway;
use Hesabe\OpenCart\HesabeException;
use Hesabe\OpenCart\Methods;
use Hesabe\OpenCart\Schema;
use Hesabe\OpenCart\Settings;

/**
 * The Hesabe settings page.
 */
class Hesabe extends \Opencart\System\Engine\Controller {
	private const ROUTE = 'extension/hesabe/payment/hesabe';

	public function index(): void {
		$this->load->language(self::ROUTE);

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=payment')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link(self::ROUTE, $token)]
		];

		$data['save'] = $this->url->link(self::ROUTE . '.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=payment');

		$settings = $this->settings();

		foreach ($settings as $name => $value) {
			$data[Gateway::SETTING . $name] = $value;
		}

		$data['methods'] = [];

		foreach (Methods::keys() as $key) {
			$data['methods'][] = [
				'key'       => $key,
				'name'      => $this->language->get('text_method_' . $key),
				'ticked'    => in_array($key, $settings['methods'], true),
				'available' => Methods::isAvailable($key, $settings['account_types'])
			];
		}

		$this->load->model('localisation/order_status');

		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		// Until the merchant chooses: Processing, which is status 2 in a shop that kept OpenCart's own.
		if (!in_array($settings['order_status_id'], array_column($data['order_statuses'], 'order_status_id'))) {
			$data['payment_hesabe_order_status_id'] = in_array(2, array_column($data['order_statuses'], 'order_status_id')) ? 2 : (int)$this->config->get('config_order_status_id');
		}

		$this->load->model('localisation/geo_zone');

		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		// Set by save(), which reloads the page so the methods show what Hesabe just listed.
		$data['success'] = $this->session->data['success'] ?? '';

		unset($this->session->data['success']);

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view(self::ROUTE, $data));
	}

	public function save(): void {
		$this->load->language(self::ROUTE);

		$json = [];

		if (!$this->user->hasPermission('modify', self::ROUTE)) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		if (!$json) {
			[$settings, $errors] = Settings::fromPost($this->request->post, $this->settings());

			foreach ($errors as $field => $key) {
				$json['error'][$field] = $this->language->get($key);
			}
		}

		// The keys are tried against Hesabe before a shopper can meet them.
		if (!$json && $settings['status']) {
			try {
				$settings['account_types'] = Settings::accountTypes($settings, HTTP_CATALOG);
			} catch (HesabeException $exception) {
				$json['error']['warning'] = sprintf($this->language->get('error_connection'), $exception->getMessage());
			}
		}

		if (!$json) {
			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('payment_hesabe', Settings::prefixed($settings));

			$names = [];

			foreach (Methods::keys() as $key) {
				if ($settings['account_types'] && Methods::isAvailable($key, $settings['account_types'])) {
					$names[] = $this->language->get('text_method_' . $key);
				}
			}

			$this->session->data['success'] = $names ? sprintf($this->language->get('text_success_methods'), implode(', ', $names)) : $this->language->get('text_success');

			$json['redirect'] = $this->url->link(self::ROUTE, 'user_token=' . $this->session->data['user_token'], true);
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function install(): void {
		if ($this->user->hasPermission('modify', 'extension/payment')) {
			Schema::install($this->db);
		}
	}

	/**
	 * The stored settings, keyed without their prefix, with the defaults of a new installation
	 * for what was never saved.
	 *
	 * @return array<string, mixed>
	 */
	private function settings(): array {
		$settings = Settings::defaults();

		foreach ($settings as $name => $default) {
			if ($this->config->has(Gateway::SETTING . $name)) {
				$stored = $this->config->get(Gateway::SETTING . $name);

				$settings[$name] = is_array($default) ? (array)$stored : $stored;
			}
		}

		return $settings;
	}
}
