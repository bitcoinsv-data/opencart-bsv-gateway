<?php
namespace Opencart\Catalog\Controller\Extension\Bitcoinsv\Cron;
/**
 * Class Bitcoinsv
 *
 * The hourly cron job: checks the pending Bitcoin SV (BSV) payments of every order.
 *
 * @package Opencart\Catalog\Controller\Extension\Bitcoinsv\Cron
 */
class Bitcoinsv extends \Opencart\System\Engine\Controller {
	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->model('extension/bitcoinsv/payment/bitcoinsv');

		try {
			$this->model_extension_bitcoinsv_payment_bitcoinsv->buildEngine()->runBatch();
		} catch (\BsvData\Gateway\ConfigError $e) {
			// The extension is not set up: there is nothing to check.
		} catch (\Throwable $e) {
			$this->log->write('Bitcoin SV (BSV) cron: ' . $e->getMessage());
		}
	}
}
