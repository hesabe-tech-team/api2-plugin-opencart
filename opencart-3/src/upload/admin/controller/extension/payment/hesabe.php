<?php
require_once DIR_SYSTEM . 'library/hesabe/autoload.php';

use Hesabe\OpenCart\Gateway;
use Hesabe\OpenCart\HesabeException;
use Hesabe\OpenCart\Methods;
use Hesabe\OpenCart\Schema;
use Hesabe\OpenCart\Settings;

/**
 * The Hesabe settings page.
 *
 * OpenCart 3 shows one entry per payment extension on the checkout. So that each payment method
 * is its own entry, each has a small extension of its own (hesabe_knet, hesabe_card and so on),
 * which this one installs, switches on and off, and removes. Their settings are all here.
 */
class ControllerExtensionPaymentHesabe extends Controller {
	private $error = array();

	public function index() {
		$this->load->language('extension/payment/hesabe');

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$settings = $this->settings();

		if ($this->request->server['REQUEST_METHOD'] == 'POST' && $this->validate()) {
			list($settings, $errors) = Settings::fromPost($this->request->post, $settings);

			foreach ($errors as $field => $key) {
				$this->error[$field] = $this->language->get($key);
			}

			// The keys are tried against Hesabe before a shopper can meet them.
			if (!$this->error && $settings['status']) {
				try {
					$settings['account_types'] = Settings::accountTypes($settings, HTTPS_CATALOG);
				} catch (HesabeException $exception) {
					$this->error['warning'] = sprintf($this->language->get('error_connection'), $exception->getMessage());
				}
			}

			if (!$this->error) {
				$this->load->model('setting/setting');

				$this->model_setting_setting->editSetting('payment_hesabe', Settings::prefixed($settings));

				$this->syncMethods($settings);

				$names = array();

				foreach (Methods::keys() as $key) {
					if ($settings['account_types'] && Methods::isAvailable($key, $settings['account_types'])) {
						$names[] = $this->language->get('text_method_' . $key);
					}
				}

				$this->session->data['success'] = $names ? sprintf($this->language->get('text_success_methods'), implode(', ', $names)) : $this->language->get('text_success');

				// Back to this page, so the methods show what Hesabe just listed.
				$this->response->redirect($this->url->link('extension/payment/hesabe', $token, true));
			}
		}

		$data['errors'] = $this->error;

		$data['success'] = isset($this->session->data['success']) ? $this->session->data['success'] : '';

		unset($this->session->data['success']);

		$data['breadcrumbs'] = array(
			array('text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token, true)),
			array('text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=payment', true)),
			array('text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/payment/hesabe', $token, true))
		);

		$data['action'] = $this->url->link('extension/payment/hesabe', $token, true);
		$data['cancel'] = $this->url->link('marketplace/extension', $token . '&type=payment', true);

		foreach ($settings as $name => $value) {
			$data[Gateway::SETTING . $name] = $value;
		}

		$data['methods'] = array();

		foreach (Methods::keys() as $key) {
			$data['methods'][] = array(
				'key'       => $key,
				'name'      => $this->language->get('text_method_' . $key),
				'ticked'    => in_array($key, $settings['methods'], true),
				'available' => Methods::isAvailable($key, $settings['account_types'])
			);
		}

		$this->load->model('localisation/order_status');

		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		// Until the merchant chooses: Processing, which is status 2 in a shop that kept OpenCart's own.
		if (!in_array($settings['order_status_id'], array_column($data['order_statuses'], 'order_status_id'))) {
			$data['payment_hesabe_order_status_id'] = in_array(2, array_column($data['order_statuses'], 'order_status_id')) ? 2 : (int)$this->config->get('config_order_status_id');
		}

		$this->load->model('localisation/geo_zone');

		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/payment/hesabe', $data));
	}

	public function install() {
		Schema::install($this->db);

		$this->syncMethods($this->settings());
	}

	public function uninstall() {
		$this->load->model('setting/extension');

		foreach (Methods::keys() as $key) {
			$this->model_setting_extension->uninstall('payment', Methods::EXTENSION_PREFIX . $key);
		}
	}

	protected function validate() {
		if (!$this->user->hasPermission('modify', 'extension/payment/hesabe')) {
			$this->error['warning'] = $this->language->get('error_permission');
		}

		return !$this->error;
	}

	/**
	 * Installs the extension of each payment method and switches it on when the checkout is to
	 * list it, so OpenCart's list of payment extensions shows what the checkout shows.
	 *
	 * @param array<string, mixed> $settings Keyed without their prefix.
	 */
	private function syncMethods(array $settings) {
		$this->load->model('setting/extension');
		$this->load->model('setting/setting');
		$this->load->model('user/user_group');

		foreach (Methods::keys() as $key) {
			$code = Methods::EXTENSION_PREFIX . $key;
			$listed = $settings['status'] && $settings['display'] === 'methods' && in_array($key, $settings['methods'], true) && Methods::isAvailable($key, $settings['account_types']);

			$this->model_setting_extension->install('payment', $code);

			// addPermission() adds without looking, and the settings are saved many times.
			foreach (array('access', 'modify') as $type) {
				if (!$this->user->hasPermission($type, 'extension/payment/' . $code)) {
					$this->model_user_user_group->addPermission($this->user->getGroupId(), $type, 'extension/payment/' . $code);
				}
			}

			$this->model_setting_setting->editSetting('payment_' . $code, array(
				'payment_' . $code . '_status'     => $listed ? 1 : 0,
				'payment_' . $code . '_sort_order' => $settings['sort_order']
			));
		}
	}

	/**
	 * The stored settings, keyed without their prefix, with the defaults of a new installation
	 * for what was never saved.
	 *
	 * @return array<string, mixed>
	 */
	private function settings() {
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
