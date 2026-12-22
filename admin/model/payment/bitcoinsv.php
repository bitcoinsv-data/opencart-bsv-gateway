<?php
namespace Opencart\Admin\Model\Extension\Bitcoinsv\Payment;
/**
 * Class Bitcoinsv
 *
 * Can be called from $this->load->model('extension/bitcoinsv/payment/bitcoinsv');
 *
 * @package Opencart\Admin\Model\Extension\Bitcoinsv\Payment
 */
class Bitcoinsv extends \Opencart\System\Engine\Model {
	/**
	 * Install: the tables, the default settings and the hourly cron job.
	 *
	 * The payment tables stay when the extension is uninstalled: they hold the payment records and the keys of the
	 * payment page links, and an install uses them again. The README says how to drop them.
	 *
	 * @return void
	 */
	public function install(): void {
		$this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "bitcoinsv_order` (
  `order_id` INT(11) NOT NULL,
  `token` CHAR(32) NOT NULL,
  `date_added` DATETIME NOT NULL,
  PRIMARY KEY (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

		$this->loadLibrary();

		$this->cache->delete('bsv_gateway.schema.v' . \BsvData\Gateway\Store::SCHEMA_VERSION);

		(new \BsvData\Gateway\Store(new \BsvData\Gateway\OpenCart\OpenCartHost($this->registry)))->ensureSchema();

		$this->load->model('setting/setting');

		$defaults = [];

		$defaults['payment_bitcoinsv_policy_speed'] = 'SPEED_MEDIUM';
		$defaults['payment_bitcoinsv_tolerance'] = '0';
		$defaults['payment_bitcoinsv_new_status_id'] = 1;
		$defaults['payment_bitcoinsv_paid_status_id'] = 1;
		$defaults['payment_bitcoinsv_settled_status_id'] = 2;
		$defaults['payment_bitcoinsv_settled_paidover_status_id'] = 2;
		$defaults['payment_bitcoinsv_invalid_status_id'] = 10;
		$defaults['payment_bitcoinsv_expired_status_id'] = 14;
		$defaults['payment_bitcoinsv_expired_partialpayment_status_id'] = 10;
		$defaults['payment_bitcoinsv_expired_paidlate_status_id'] = 14;
		$defaults['payment_bitcoinsv_sort_order'] = 0;

		$this->model_setting_setting->editSetting('payment_bitcoinsv', $defaults);

		$this->load->model('setting/cron');

		$this->model_setting_cron->deleteCronByCode('bitcoinsv');
		$this->model_setting_cron->addCron('bitcoinsv', 'Bitcoin SV (BSV): checks pending payments', 'hour', 'extension/bitcoinsv/cron/bitcoinsv', true);
	}

	/**
	 * Uninstall: the cron job goes. OpenCart deletes the settings; the payment tables stay.
	 *
	 * @return void
	 */
	public function uninstall(): void {
		$this->load->model('setting/cron');

		$this->model_setting_cron->deleteCronByCode('bitcoinsv');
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
	 * The engine with the saved settings and no access to orders, for Test setup.
	 *
	 * @throws \BsvData\Gateway\ConfigError
	 *
	 * @return \BsvData\Gateway\Engine
	 */
	public function buildEngine(): \BsvData\Gateway\Engine {
		$this->loadLibrary();

		return new \BsvData\Gateway\Engine(new \BsvData\Gateway\OpenCart\OpenCartHost($this->registry), new \BsvData\Gateway\OpenCart\NoOrders(), [
			'xpub'         => (string)$this->config->get('payment_bitcoinsv_xpub'),
			'tpub'         => (string)$this->config->get('payment_bitcoinsv_tpub'),
			'test_mode'    => (bool)$this->config->get('payment_bitcoinsv_test_mode'),
			'policy_speed' => (string)$this->config->get('payment_bitcoinsv_policy_speed'),
			'tolerance'    => (string)$this->config->get('payment_bitcoinsv_tolerance'),
			'api_base_url' => defined('BITCOINSV_API_BASE_URL') ? (string)BITCOINSV_API_BASE_URL : ''
		]);
	}

	/**
	 * The cron job of the extension.
	 *
	 * @return array<string, mixed>
	 */
	public function getCron(): array {
		$this->load->model('setting/cron');

		return $this->model_setting_cron->getCronByCode('bitcoinsv');
	}

	/**
	 * The last time OpenCart's cron ran a job: the latest run of any cron job that has run at least once.
	 *
	 * @return string empty when no cron job has run yet
	 */
	public function getLastCronRun(): string {
		$query = $this->db->query("SELECT MAX(`date_modified`) AS `last` FROM `" . DB_PREFIX . "cron` WHERE `date_modified` > `date_added`");

		return (string)($query->row['last'] ?? '');
	}
}
