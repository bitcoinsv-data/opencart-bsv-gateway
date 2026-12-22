<?php
namespace Opencart\Admin\Controller\Extension\Bitcoinsv\Payment;
/**
 * Class Bitcoinsv
 *
 * Settings of the Bitcoin SV (BSV) payment method.
 *
 * @package Opencart\Admin\Controller\Extension\Bitcoinsv\Payment
 */
class Bitcoinsv extends \Opencart\System\Engine\Controller {
	/** Order status settings: the status of the order at each step of the payment. */
	private const STATUSES = ['new', 'paid', 'settled', 'settled_paidover', 'invalid', 'expired', 'expired_partialpayment', 'expired_paidlate'];

	/** Policy Speed choices. */
	private const SPEEDS = ['SPEED_MEDIUM', 'SPEED_LOW', 'SPEED_LOWMEDIUM'];

	/**
	 * Index
	 *
	 * @return void
	 */
	public function index(): void {
		$this->load->language('extension/bitcoinsv/payment/bitcoinsv');

		$this->document->setTitle($this->language->get('heading_title'));

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'])
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_extension'),
			'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment')
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('extension/bitcoinsv/payment/bitcoinsv', 'user_token=' . $this->session->data['user_token'])
		];

		$data['save'] = $this->url->link('extension/bitcoinsv/payment/bitcoinsv.save', 'user_token=' . $this->session->data['user_token']);
		$data['test'] = $this->url->link('extension/bitcoinsv/payment/bitcoinsv.test', 'user_token=' . $this->session->data['user_token'], true);
		$data['back'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment');

		// A saved key is never shown again.
		$data['xpub_saved'] = (string)$this->config->get('payment_bitcoinsv_xpub') !== '';
		$data['tpub_saved'] = (string)$this->config->get('payment_bitcoinsv_tpub') !== '';
		$data['payment_bitcoinsv_test_mode'] = (int)$this->config->get('payment_bitcoinsv_test_mode');
		$data['payment_bitcoinsv_policy_speed'] = (string)($this->config->get('payment_bitcoinsv_policy_speed') ?: 'SPEED_MEDIUM');
		$data['payment_bitcoinsv_tolerance'] = (string)$this->config->get('payment_bitcoinsv_tolerance');

		$data['speeds'] = [];

		foreach (self::SPEEDS as $speed) {
			$data['speeds'][] = ['value' => $speed, 'text' => $this->language->get('text_' . strtolower($speed))];
		}

		// Order Status
		$data['statuses'] = [];

		foreach (self::STATUSES as $status) {
			$data['statuses'][] = [
				'key'   => $status,
				'id'    => str_replace('_', '-', $status),
				'label' => $this->language->get('entry_' . $status . '_status'),
				'value' => (int)$this->config->get('payment_bitcoinsv_' . $status . '_status_id')
			];
		}

		$this->load->model('localisation/order_status');

		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		// Geo Zone
		$data['payment_bitcoinsv_geo_zone_id'] = (int)$this->config->get('payment_bitcoinsv_geo_zone_id');

		$this->load->model('localisation/geo_zone');

		$data['geo_zones'] = $this->model_localisation_geo_zone->getGeoZones();

		$data['payment_bitcoinsv_total'] = $this->config->get('payment_bitcoinsv_total');
		$data['payment_bitcoinsv_status'] = (int)$this->config->get('payment_bitcoinsv_status');
		$data['payment_bitcoinsv_sort_order'] = $this->config->get('payment_bitcoinsv_sort_order');

		$data['gmp_missing'] = !extension_loaded('gmp');

		$data['user_token'] = $this->session->data['user_token'];

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/bitcoinsv/payment/bitcoinsv', $data));
	}

	/**
	 * Save
	 *
	 * @return void
	 */
	public function save(): void {
		$this->load->language('extension/bitcoinsv/payment/bitcoinsv');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/bitcoinsv/payment/bitcoinsv')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		$this->load->model('extension/bitcoinsv/payment/bitcoinsv');
		$this->model_extension_bitcoinsv_payment_bitcoinsv->loadLibrary();

		$post = $this->request->post;
		$settings = [];

		// Keys: an empty field keeps the saved key.
		foreach (['xpub' => false, 'tpub' => true] as $field => $test) {
			$value = trim((string)($post['payment_bitcoinsv_' . $field] ?? ''));

			if ($value === '') {
				$value = (string)$this->config->get('payment_bitcoinsv_' . $field);
			} else {
				try {
					\BsvData\Gateway\Keys::validateExtendedPublicKey($value, $test);
				} catch (\Throwable $e) {
					$json['error'][$field] = $e->getMessage();
				}
			}

			$settings['payment_bitcoinsv_' . $field] = $value;
		}

		$settings['payment_bitcoinsv_test_mode'] = !empty($post['payment_bitcoinsv_test_mode']) ? 1 : 0;
		$settings['payment_bitcoinsv_status'] = !empty($post['payment_bitcoinsv_status']) ? 1 : 0;

		if ($settings['payment_bitcoinsv_status']) {
			if ($settings['payment_bitcoinsv_test_mode'] && $settings['payment_bitcoinsv_tpub'] === '' && empty($json['error']['tpub'])) {
				$json['error']['tpub'] = $this->language->get('error_tpub');
			}

			if (!$settings['payment_bitcoinsv_test_mode'] && $settings['payment_bitcoinsv_xpub'] === '' && empty($json['error']['xpub'])) {
				$json['error']['xpub'] = $this->language->get('error_xpub');
			}

			if (!extension_loaded('gmp')) {
				$json['error']['warning'] = $this->language->get('error_gmp');
			}
		}

		$speed = (string)($post['payment_bitcoinsv_policy_speed'] ?? 'SPEED_MEDIUM');

		if (!in_array($speed, self::SPEEDS, true)) {
			$json['error']['policy_speed'] = $this->language->get('error_policy_speed');
		}

		$settings['payment_bitcoinsv_policy_speed'] = $speed;

		$tolerance = trim((string)($post['payment_bitcoinsv_tolerance'] ?? ''));

		if ($tolerance !== '' && (!is_numeric($tolerance) || (float)$tolerance < 0 || (float)$tolerance > 100)) {
			$json['error']['tolerance'] = $this->language->get('error_tolerance');
		}

		$settings['payment_bitcoinsv_tolerance'] = $tolerance;

		$settings['payment_bitcoinsv_total'] = trim((string)($post['payment_bitcoinsv_total'] ?? ''));

		foreach (self::STATUSES as $status) {
			$settings['payment_bitcoinsv_' . $status . '_status_id'] = (int)($post['payment_bitcoinsv_' . $status . '_status_id'] ?? 0);
		}

		$settings['payment_bitcoinsv_geo_zone_id'] = (int)($post['payment_bitcoinsv_geo_zone_id'] ?? 0);
		$settings['payment_bitcoinsv_sort_order'] = (int)($post['payment_bitcoinsv_sort_order'] ?? 0);

		if (!empty($json['error']) && empty($json['error']['warning'])) {
			$json['error']['warning'] = $this->language->get('error_warning');
		}

		if (!$json) {
			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('payment_bitcoinsv', $settings);

			$json['success'] = $this->language->get('text_success');
			$json['xpub_saved'] = $settings['payment_bitcoinsv_xpub'] !== '';
			$json['tpub_saved'] = $settings['payment_bitcoinsv_tpub'] !== '';
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Test setup: the saved key, an optional address of the merchant's wallet, the tables, the chain data
	 * providers, the price of each currency of the shop and the cron job.
	 *
	 * @return void
	 */
	public function test(): void {
		$this->load->language('extension/bitcoinsv/payment/bitcoinsv');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/bitcoinsv/payment/bitcoinsv')) {
			$json['error'][] = $this->language->get('error_permission');
		}

		if (!$json && !extension_loaded('gmp')) {
			$json['error'][] = $this->language->get('error_gmp');
		}

		if (!$json) {
			$this->load->model('extension/bitcoinsv/payment/bitcoinsv');

			try {
				$engine = $this->model_extension_bitcoinsv_payment_bitcoinsv->buildEngine();

				$json['checks'] = $engine->testSetup((string)($this->request->post['address'] ?? ''));
				$json['checks'][] = ['name' => $this->language->get('text_cron_job')] + $this->cronCheck();
			} catch (\BsvData\Gateway\ConfigError $e) {
				$json['error'][] = $e->getMessage();
			} catch (\Throwable $e) {
				$json['error'][] = $this->language->get('error_test');

				$this->log->write('Bitcoin SV (BSV) Test setup: ' . $e->getMessage());
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Install
	 *
	 * @return void
	 */
	public function install(): void {
		if ($this->user->hasPermission('modify', 'extension/payment')) {
			$this->load->model('extension/bitcoinsv/payment/bitcoinsv');

			$this->model_extension_bitcoinsv_payment_bitcoinsv->install();
		}
	}

	/**
	 * Uninstall
	 *
	 * @return void
	 */
	public function uninstall(): void {
		if ($this->user->hasPermission('modify', 'extension/payment')) {
			$this->load->model('extension/bitcoinsv/payment/bitcoinsv');

			$this->model_extension_bitcoinsv_payment_bitcoinsv->uninstall();
		}
	}

	/**
	 * The cron line of Test Setup: the job of this extension is enabled, and OpenCart's cron has run.
	 *
	 * @return array{ok: bool, message: string}
	 */
	private function cronCheck(): array {
		$this->load->model('extension/bitcoinsv/payment/bitcoinsv');

		$cron = $this->model_extension_bitcoinsv_payment_bitcoinsv->getCron();

		if (!$cron || !$cron['status']) {
			return ['ok' => false, 'message' => $this->language->get('text_cron_off')];
		}

		$last = $this->model_extension_bitcoinsv_payment_bitcoinsv->getLastCronRun();

		if ($last === '') {
			return ['ok' => false, 'message' => $this->language->get('text_cron_never')];
		}

		return ['ok' => true, 'message' => sprintf($this->language->get('text_cron_ok'), date($this->language->get('datetime_format'), strtotime($last)))];
	}
}
