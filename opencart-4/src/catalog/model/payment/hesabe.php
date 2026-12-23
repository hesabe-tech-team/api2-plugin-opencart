<?php
namespace Opencart\Catalog\Model\Extension\Hesabe\Payment;

require_once DIR_EXTENSION . 'hesabe/system/library/hesabe/autoload.php';

use Hesabe\OpenCart\Gateway;

/**
 * Lists Hesabe's payment methods on the checkout.
 */
class Hesabe extends \Opencart\System\Engine\Model {
	/**
	 * @param array<string, mixed> $address
	 *
	 * @return array<string, mixed>
	 */
	public function getMethods(array $address = []): array {
		$this->load->language('extension/hesabe/payment/hesabe');

		// A subscription is charged again later without the shopper, which needs a saved card.
		if ($this->cart->hasSubscription() || !$this->inGeoZone($address)) {
			return [];
		}

		// The order's total, read the way OpenCart's own free checkout reads it. It decides
		// whether a method with a minimum, which is Deema, is listed.
		$totals = [];
		$taxes = $this->cart->getTaxes();
		$total = 0;

		$this->load->model('checkout/cart');

		($this->model_checkout_cart->getTotals)($totals, $taxes, $total);

		$option_data = [];

		foreach ((new Gateway($this->registry))->listedMethods((float)$total) as $method) {
			$option_data[$method] = [
				'code' => 'hesabe.' . $method,
				'name' => $this->language->get('text_method_' . $method)
			];
		}

		if (!$option_data) {
			return [];
		}

		return [
			'code'       => 'hesabe',
			'name'       => $this->language->get('heading_title'),
			'option'     => $option_data,
			'sort_order' => $this->config->get('payment_hesabe_sort_order')
		];
	}

	/**
	 * @param array<string, mixed> $address
	 */
	private function inGeoZone(array $address): bool {
		$geo_zone_id = (int)$this->config->get('payment_hesabe_geo_zone_id');

		if (!$geo_zone_id || !$this->config->get('config_checkout_payment_address')) {
			return true;
		}

		$query = $this->db->query("SELECT `geo_zone_id` FROM `" . DB_PREFIX . "zone_to_geo_zone` WHERE `geo_zone_id` = '" . $geo_zone_id . "' AND `country_id` = '" . (int)($address['country_id'] ?? 0) . "' AND (`zone_id` = '" . (int)($address['zone_id'] ?? 0) . "' OR `zone_id` = '0')");

		return (bool)$query->num_rows;
	}
}
