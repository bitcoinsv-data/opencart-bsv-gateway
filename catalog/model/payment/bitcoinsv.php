<?php
namespace Opencart\Catalog\Model\Extension\Bitcoinsv\Payment;
/**
 * Class Bitcoinsv
 *
 * Can be called from $this->load->model('extension/bitcoinsv/payment/bitcoinsv');
 *
 * @package Opencart\Catalog\Model\Extension\Bitcoinsv\Payment
 */
class Bitcoinsv extends \Opencart\System\Engine\Model {
	/**
	 * Get Methods
	 *
	 * @param array<string, mixed> $address array of data
	 *
	 * @return array<string, mixed>
	 */
	public function getMethods(array $address = []): array {
		$this->load->language('extension/bitcoinsv/payment/bitcoinsv');

		$minimum_total = (float)$this->config->get('payment_bitcoinsv_total');

		if (!$this->config->get('payment_bitcoinsv_status') || !$this->engine()) {
			$status = false;
		} elseif ($this->cart->hasSubscription()) {
			$status = false;
		} elseif ($minimum_total > 0 && $this->cart->getTotal() < $minimum_total) {
			$status = false;
		} elseif (!$this->config->get('config_checkout_payment_address')) {
			$status = true;
		} elseif (!$this->config->get('payment_bitcoinsv_geo_zone_id')) {
			$status = true;
		} else {
			// Geo Zone
			$this->load->model('localisation/geo_zone');

			$results = $this->model_localisation_geo_zone->getGeoZone((int)$this->config->get('payment_bitcoinsv_geo_zone_id'), (int)($address['country_id'] ?? 0), (int)($address['zone_id'] ?? 0));

			$status = (bool)$results;
		}

		$method_data = [];

		if ($status) {
			$option_data['bitcoinsv'] = [
				'code' => 'bitcoinsv.bitcoinsv',
				'name' => $this->language->get('text_title')
			];

			$method_data = [
				'code'       => 'bitcoinsv',
				'name'       => $this->language->get('text_title'),
				'option'     => $option_data,
				'sort_order' => $this->config->get('payment_bitcoinsv_sort_order')
			];
		}

		return $method_data;
	}

	/**
	 * Loads the payment engine.
	 *
	 * @return void
	 */
	public function loadLibrary(): void {
		require_once DIR_EXTENSION . 'bitcoinsv/system/library/bitcoinsv/autoload.php';
	}

	/**
	 * The payment engine with the saved settings, or null when the settings cannot work (no key, no GMP).
	 *
	 * @return \BsvData\Gateway\Engine|null
	 */
	public function engine(): ?\BsvData\Gateway\Engine {
		$this->loadLibrary();

		try {
			return $this->buildEngine();
		} catch (\BsvData\Gateway\ConfigError $e) {
			return null;
		}
	}

	/**
	 * @throws \BsvData\Gateway\ConfigError
	 *
	 * @return \BsvData\Gateway\Engine
	 */
	public function buildEngine(): \BsvData\Gateway\Engine {
		$this->loadLibrary();

		$host = new \BsvData\Gateway\OpenCart\OpenCartHost($this->registry);

		return new \BsvData\Gateway\Engine($host, $this->platform(), [
			'xpub'         => (string)$this->config->get('payment_bitcoinsv_xpub'),
			'tpub'         => (string)$this->config->get('payment_bitcoinsv_tpub'),
			'test_mode'    => (bool)$this->config->get('payment_bitcoinsv_test_mode'),
			'policy_speed' => (string)$this->config->get('payment_bitcoinsv_policy_speed'),
			'tolerance'    => (string)$this->config->get('payment_bitcoinsv_tolerance'),
			'api_base_url' => defined('BITCOINSV_API_BASE_URL') ? (string)BITCOINSV_API_BASE_URL : '',
			'decimals'     => \Closure::fromCallable([$host, 'decimals'])
		]);
	}

	/**
	 * @return \BsvData\Gateway\OpenCart\OpenCartPlatform
	 */
	public function platform(): \BsvData\Gateway\OpenCart\OpenCartPlatform {
		$this->loadLibrary();

		return new \BsvData\Gateway\OpenCart\OpenCartPlatform($this->registry);
	}

	/**
	 * The key of the payment page of an order, or an empty string when the order has none.
	 *
	 * @param int $order_id
	 *
	 * @return string
	 */
	public function getToken(int $order_id): string {
		$query = $this->db->query("SELECT `token` FROM `" . DB_PREFIX . "bitcoinsv_order` WHERE `order_id` = '" . (int)$order_id . "'");

		return $query->num_rows ? (string)$query->row['token'] : '';
	}

	/**
	 * The key of the payment page of an order. A new order gets a random one.
	 *
	 * @param int $order_id
	 *
	 * @return string
	 */
	public function addToken(int $order_id): string {
		$token = $this->getToken($order_id);

		if ($token === '') {
			$this->db->query("INSERT IGNORE INTO `" . DB_PREFIX . "bitcoinsv_order` SET `order_id` = '" . (int)$order_id . "', `token` = '" . $this->db->escape(bin2hex(random_bytes(16))) . "', `date_added` = NOW()");

			$token = $this->getToken($order_id);
		}

		return $token;
	}

	/**
	 * A connection-scoped MySQL/MariaDB advisory lock on one order.
	 *
	 * @param int $order_id
	 *
	 * @return bool
	 */
	public function acquireOrderLock(int $order_id): bool {
		$query = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($this->getOrderLockName($order_id)) . "', 5) AS `lock_acquired`");

		return isset($query->row['lock_acquired']) && (int)$query->row['lock_acquired'] === 1;
	}

	/**
	 * @param int $order_id
	 *
	 * @return void
	 */
	public function releaseOrderLock(int $order_id): void {
		$this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($this->getOrderLockName($order_id)) . "')");
	}

	/**
	 * @param int $order_id
	 *
	 * @return string
	 */
	private function getOrderLockName(int $order_id): string {
		return substr('bitcoinsv_' . hash('sha256', DB_DATABASE . DB_PREFIX . 'order:' . (int)$order_id), 0, 64);
	}
}
