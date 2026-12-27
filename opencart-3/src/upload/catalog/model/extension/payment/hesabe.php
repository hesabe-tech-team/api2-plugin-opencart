<?php
require_once DIR_SYSTEM . 'library/hesabe/autoload.php';

use Hesabe\OpenCart\Gateway;
use Hesabe\OpenCart\Methods;

/**
 * Lists a Hesabe payment method on the checkout. This class is the single entry that opens
 * Hesabe's payment page; the extension of each method (hesabe_method_knet and so on) extends it.
 */
class ModelExtensionPaymentHesabe extends Model {
	/** The method this entry pays with. */
	protected $method = 'all';

	public function getMethod($address, $total) {
		$this->load->language('extension/payment/hesabe');

		$geo_zone_id = (int)$this->config->get('payment_hesabe_geo_zone_id');

		if ($geo_zone_id) {
			$query = $this->db->query("SELECT `geo_zone_id` FROM `" . DB_PREFIX . "zone_to_geo_zone` WHERE `geo_zone_id` = '" . $geo_zone_id . "' AND `country_id` = '" . (int)$address['country_id'] . "' AND (`zone_id` = '" . (int)$address['zone_id'] . "' OR `zone_id` = '0')");

			if (!$query->num_rows) {
				return array();
			}
		}

		$gateway = new Gateway($this->registry);

		// The total decides whether a method with a minimum, which is Deema, is listed.
		$position = array_search($this->method, $gateway->listedMethods((float)$total), true);

		if ($position === false) {
			return array();
		}

		return array(
			'code'       => $this->method === Methods::ALL ? 'hesabe' : Methods::EXTENSION_PREFIX . $this->method,
			'title'      => $this->language->get('text_method_' . $this->method),
			'terms'      => '',
			// The fraction keeps the methods in the order of the settings page.
			'sort_order' => (int)$this->config->get('payment_hesabe_sort_order') + $position / 100
		);
	}
}
