<?php
namespace Opencart\Catalog\Controller\Extension\Bitcoinsv\Payment;
/**
 * Class Bitcoinsv
 *
 * The Bitcoin SV (BSV) payment method: the button on the checkout page, the payment page and its status calls.
 *
 * @package Opencart\Catalog\Controller\Extension\Bitcoinsv\Payment
 */
class Bitcoinsv extends \Opencart\System\Engine\Controller {
	private const METHOD_CODE = 'bitcoinsv.bitcoinsv';

	/**
	 * Index
	 *
	 * @return string
	 */
	public function index(): string {
		$this->load->language('extension/bitcoinsv/payment/bitcoinsv');

		$data['language'] = $this->config->get('config_language');

		return $this->load->view('extension/bitcoinsv/payment/bitcoinsv', $data);
	}

	/**
	 * Confirm: the order waits for the payment and the customer goes to the payment page.
	 *
	 * @return void
	 */
	public function confirm(): void {
		$this->load->language('extension/bitcoinsv/payment/bitcoinsv');

		$json = [];

		if (isset($this->session->data['order_id'])) {
			$order_id = (int)$this->session->data['order_id'];
		} else {
			$order_id = 0;
		}

		$this->load->model('checkout/order');
		$this->load->model('extension/bitcoinsv/payment/bitcoinsv');

		$order_info = $order_id ? $this->model_checkout_order->getOrder($order_id) : [];

		if (!$order_id) {
			$json['error'] = $this->language->get('error_order');
		} elseif (!$order_info) {
			$json['redirect'] = $this->url->link('checkout/failure', 'language=' . $this->config->get('config_language'), true);

			unset($this->session->data['order_id']);
		} elseif ($this->isOpenedElsewhere($order_info)) {
			// OpenCart does not change an order that has a status: the checkout makes a new order for this method.
			$json['redirect'] = $this->url->link('checkout/checkout', 'language=' . $this->config->get('config_language'), true);

			unset($this->session->data['order_id']);
		} else {
			$error = $this->getCheckoutError($order_info);

			if ($error) {
				$json['error'] = $error;
			}
		}

		if (!$json) {
			if (!$this->model_extension_bitcoinsv_payment_bitcoinsv->acquireOrderLock($order_id)) {
				$json['error'] = $this->language->get('error_checkout_busy');
			}
		}

		if (!$json) {
			try {
				// Re-read after obtaining the lock so that two clicks give one payment page.
				$order_info = $this->model_checkout_order->getOrder($order_id);
				$error = $this->getCheckoutError($order_info);

				if ($error) {
					$json['error'] = $error;
				} elseif ((int)$order_info['order_status_id'] && $this->model_extension_bitcoinsv_payment_bitcoinsv->buildEngine()->needsNewOrder($order_id)) {
					// The payment of this order was dropped and its invoice has expired: the checkout makes a new order.
					$json['redirect'] = $this->url->link('checkout/checkout', 'language=' . $this->config->get('config_language'), true);

					unset($this->session->data['order_id']);
				} else {
					$token = $this->model_extension_bitcoinsv_payment_bitcoinsv->addToken($order_id);
					$link = $this->payLink($order_id, $token);

					if (!(int)$order_info['order_status_id']) {
						$this->model_checkout_order->addHistory($order_id, (int)$this->config->get('payment_bitcoinsv_new_status_id'), $this->language->get('text_order_payment_link') . "\n" . $link, true);
					}

					$json['redirect'] = $link;
				}
			} catch (\Throwable $e) {
				$this->log->write('Bitcoin SV (BSV) checkout failed: ' . $e->getMessage());

				$json['error'] = $this->language->get('error_checkout_failed');
			} finally {
				$this->model_extension_bitcoinsv_payment_bitcoinsv->releaseOrderLock($order_id);
			}
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Pay: the payment page of one order, with its address, amount, QR code and countdown.
	 *
	 * @return void
	 */
	public function pay(): void {
		$this->load->language('extension/bitcoinsv/payment/bitcoinsv');
		$this->load->model('extension/bitcoinsv/payment/bitcoinsv');

		$order_id = (int)($this->request->get['order_id'] ?? 0);
		$key = (string)($this->request->get['key'] ?? '');
		$token = $order_id ? $this->model_extension_bitcoinsv_payment_bitcoinsv->getToken($order_id) : '';

		if ($token === '' || !hash_equals($token, $key)) {
			$this->response->redirect($this->url->link('error/not_found', 'language=' . $this->config->get('config_language'), true));

			return;
		}

		$engine = null;
		$view = null;

		try {
			$engine = $this->model_extension_bitcoinsv_payment_bitcoinsv->buildEngine();
			$view = $engine->pageView($order_id);
		} catch (\BsvData\Gateway\ConfigError $e) {
			$this->log->write('Bitcoin SV (BSV): ' . $e->getMessage());
		} catch (\Throwable $e) {
			$this->log->write('Bitcoin SV (BSV) payment page of order #' . $order_id . ': ' . $e->getMessage());
		}

		if ($view === null) {
			$view = [
				'v' => 1, 'state' => 'unavailable', 'delayed' => false, 'now' => time(), 'deadline' => null, 'address' => null,
				'currency' => null, 'fiat_total' => null, 'rate' => null, 'rate_currency' => null, 'quote_bsv' => null,
				'received_bsv' => '0.00000000', 'due_bsv' => null, 'uri' => null, 'qr' => null, 'qr_address' => null,
				'confirmations' => $engine ? $engine->confirmations() : 1, 'msg' => 'unavailable', 'retry_in' => 0,
				'can_requote' => false, 'refreshes' => false, 'dropped' => false, 'txid' => null, 'outcome' => null
			];
		}

		$this->document->setTitle($this->language->get('heading_pay'));

		$data['breadcrumbs'] = [];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/home', 'language=' . $this->config->get('config_language'))
		];

		$data['breadcrumbs'][] = [
			'text' => $this->language->get('heading_pay'),
			'href' => $this->payLink($order_id, $token)
		];

		$labels = $this->labels((int)($view['confirmations'] ?? 1));
		$poll = $this->url->link('extension/bitcoinsv/payment/bitcoinsv.status', 'language=' . $this->config->get('config_language'), true);

		$view['next'] = $this->nextLink($view);
		$state = (string)$view['state'];
		$msg = (string)$view['msg'];
		$counting = $view['deadline'] !== null && in_array($state, ['waiting', 'partial'], true);
		$clock = $counting ? sprintf('%02d:%02d', intdiv(max(0, (int)$view['deadline'] - (int)$view['now']), 60), max(0, (int)$view['deadline'] - (int)$view['now']) % 60) : '';
		$status_classes = [
			'waiting' => 'alert-secondary', 'seen' => 'alert-secondary', 'not_ready' => 'alert-secondary', 'unavailable' => 'alert-secondary',
			'expired' => 'alert-warning', 'partial' => 'alert-warning', 'paid' => 'alert-success', 'closed' => 'alert-info'
		];

		$payload = $view;
		$payload['labels'] = $labels;
		$payload['poll'] = $view['address'] !== null || in_array($state, ['not_ready', 'expired', 'seen'], true) ? $poll : '';
		$payload['poll_body'] = ['order_id' => $order_id, 'key' => $token];

		$data['view'] = $view;
		$data['labels'] = $labels;
		$data['order_id'] = $order_id;
		$data['status_class'] = $status_classes[$state] ?? 'alert-secondary';
		$data['status_text'] = $this->fillLabel((string)($labels[$msg] ?? ''), $view);
		$data['detail_text'] = $this->fillLabel((string)($labels[$msg . '_detail'] ?? ''), $view);
		$data['show_details'] = $view['address'] !== null && in_array($state, ['waiting', 'partial'], true);
		$data['show_amount'] = $view['due_bsv'] !== null;
		$data['show_switch'] = $view['uri'] !== null && $view['qr_address'] !== null;
		$data['qr_svg'] = $view['uri'] !== null ? \BsvData\Gateway\Qr::svg((string)$view['uri']) : '';
		$data['rate_line'] = $view['rate'] !== null ? strtr($labels['rate_line'], [':rate' => (string)$view['rate'], ':currency' => (string)($view['rate_currency'] ?: $view['currency'])]) : '';
		$data['countdown'] = $counting && empty($view['refreshes']) ? strtr($labels['time_left'], [':time' => $clock]) : '';
		$data['txid_short'] = $this->shortTxid((string)($view['txid'] ?? ''));
		$data['contact'] = $this->url->link('information/contact', 'language=' . $this->config->get('config_language'), true);
		$data['payload'] = json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);

		$data['column_left'] = $this->load->controller('common/column_left');
		$data['column_right'] = $this->load->controller('common/column_right');
		$data['content_top'] = $this->load->controller('common/content_top');
		$data['content_bottom'] = $this->load->controller('common/content_bottom');
		$data['footer'] = $this->load->controller('common/footer');
		$data['header'] = $this->load->controller('common/header');

		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput($this->load->view('extension/bitcoinsv/payment/bitcoinsv_pay', $data));
	}

	/**
	 * Status: the state of one order for the script of the payment page.
	 *
	 * @return void
	 */
	public function status(): void {
		$this->load->model('extension/bitcoinsv/payment/bitcoinsv');

		$body = json_decode((string)file_get_contents('php://input'), true);
		$order_id = is_array($body) ? (int)($body['order_id'] ?? 0) : 0;
		$key = is_array($body) ? (string)($body['key'] ?? '') : '';
		$action = is_array($body) && ($body['action'] ?? '') === 'requote' ? 'requote' : '';

		$token = $order_id ? $this->model_extension_bitcoinsv_payment_bitcoinsv->getToken($order_id) : '';

		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');

		if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST' || $token === '' || !hash_equals($token, $key)) {
			$this->response->setOutput(json_encode(['result' => ['stale' => true]]));

			return;
		}

		try {
			$result = $this->model_extension_bitcoinsv_payment_bitcoinsv->buildEngine()->pollView($order_id, $action);

			if (isset($result['state'])) {
				$result['next'] = $this->nextLink($result);
			}
		} catch (\Throwable $e) {
			$this->log->write('Bitcoin SV (BSV) status of order #' . $order_id . ': ' . $e->getMessage());

			$this->response->addHeader('HTTP/1.1 503 Service Unavailable');
			$this->response->setOutput(json_encode(['error' => 'unavailable']));

			return;
		}

		$this->response->setOutput(json_encode(['result' => $result], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES));
	}

	/**
	 * The reason the order cannot go to the payment page, or an empty string.
	 *
	 * @param array<string, mixed> $order_info
	 *
	 * @return string
	 */
	private function getCheckoutError(array $order_info): string {
		$this->load->model('extension/bitcoinsv/payment/bitcoinsv');

		$platform = $this->model_extension_bitcoinsv_payment_bitcoinsv->platform();

		$engine = $this->model_extension_bitcoinsv_payment_bitcoinsv->engine();

		if (!$this->config->get('payment_bitcoinsv_status') || !$engine) {
			return $this->language->get('error_payment_disabled');
		}

		if (!isset($this->session->data['payment_method']) || $platform::methodCode($this->session->data['payment_method']) !== self::METHOD_CODE) {
			return $this->language->get('error_payment_method');
		}

		if (!$order_info || $platform::methodCode($order_info['payment_method'] ?? null) !== self::METHOD_CODE) {
			return $this->language->get('error_payment_method');
		}

		$status = (int)($order_info['order_status_id'] ?? 0);

		if ($status && $platform->isPaidStatus($status)) {
			return $this->language->get('error_order_status');
		}

		// An order whose payment was dropped after the invoice expired is replaced, whatever its status is.
		if ($status && !in_array($status, $platform->waitingStatuses(), true) && !$engine->needsNewOrder((int)$order_info['order_id'])) {
			return $this->language->get('error_order_status');
		}

		return '';
	}

	/**
	 * Whether the customer chose this method after another one gave the order a status, and the order is not paid.
	 *
	 * @param array<string, mixed> $order_info
	 *
	 * @return bool
	 */
	private function isOpenedElsewhere(array $order_info): bool {
		$platform = $this->model_extension_bitcoinsv_payment_bitcoinsv->platform();

		$status = (int)($order_info['order_status_id'] ?? 0);

		return $this->config->get('payment_bitcoinsv_status')
			&& $platform::methodCode($this->session->data['payment_method'] ?? null) === self::METHOD_CODE
			&& $platform::methodCode($order_info['payment_method'] ?? null) !== self::METHOD_CODE
			&& $status && !$platform->isPaidStatus($status);
	}

	/**
	 * @param int    $order_id
	 * @param string $token
	 *
	 * @return string
	 */
	private function payLink(int $order_id, string $token): string {
		return $this->url->link('extension/bitcoinsv/payment/bitcoinsv.pay', 'language=' . $this->config->get('config_language') . '&order_id=' . $order_id . '&key=' . $token, true);
	}

	/**
	 * Where the button of the payment page leads: a paid order to the success page of the shop, an order that can be
	 * placed again to the checkout, any other order that is closed to the home page. An empty string: no button.
	 *
	 * @param array<string, mixed> $view
	 *
	 * @return string
	 */
	private function nextLink(array $view): string {
		if (in_array($view['state'], ['seen', 'paid'], true) || $view['msg'] === 'closed_paid') {
			$route = 'checkout/success';
		} elseif ($view['msg'] === 'invoice_expired') {
			$route = 'checkout/checkout';
		} elseif ($view['state'] === 'closed') {
			$route = 'common/home';
		} else {
			return '';
		}

		return $this->url->link($route, 'language=' . $this->config->get('config_language'), true);
	}

	/**
	 * The texts of the payment page.
	 *
	 * @param int $confirmations
	 *
	 * @return array<string, string>
	 */
	private function labels(int $confirmations): array {
		$keys = [
			'copy', 'copied', 'continue', 'stopped', 'offline', 'stale', 'time_left', 'rate_line', 'rate_line_refresh', 'order_label', 'txn_label',
			'dropped_banner', 'waiting', 'waiting_detail', 'expired', 'expired_detail', 'invoice_expired', 'invoice_expired_detail', 'seen', 'seen_detail',
			'finalizing', 'finalizing_detail', 'finalizing_late', 'finalizing_late_detail', 'partial', 'partial_detail', 'closed_short',
			'closed_short_detail', 'closed_late', 'closed_late_detail', 'closed_unconfirmed', 'closed_unconfirmed_detail', 'paid', 'paid_detail', 'closed_paid', 'closed_paid_detail', 'closed_other',
			'closed_other_detail', 'not_ready_chain', 'not_ready_rate', 'zero_total', 'unavailable', 'address_label', 'note_confirm', 'amount_label',
			'open_wallet', 'qr_address', 'qr_amount', 'qr_address_title', 'qr_amount_title', 'contact', 'noscript'
		];

		$confirm_text = sprintf($confirmations === 1 ? $this->language->get('text_confirmation') : $this->language->get('text_confirmations'), $confirmations);
		$minutes = (string)intdiv(\BsvData\Gateway\Engine::QUOTE_TTL, 60);
		$store = html_entity_decode((string)$this->config->get('config_name'), ENT_QUOTES, 'UTF-8');

		$labels = [];

		foreach ($keys as $key) {
			$labels[$key] = strtr($this->language->get('pay_' . $key), [':confirmations' => $confirm_text, ':minutes' => $minutes, ':store' => $store]);
		}

		return $labels;
	}

	/**
	 * @param string               $text
	 * @param array<string, mixed> $view
	 *
	 * @return string
	 */
	private function fillLabel(string $text, array $view): string {
		$received = (string)($view['received_bsv'] ?? '0.00000000');
		$due = $view['due_bsv'] ?? null;
		$total = $due !== null ? number_format(((int)round((float)$received * 1e8) + (int)round((float)$due * 1e8)) / 1e8, 8, '.', '') : '';
		$txid = (string)($view['txid'] ?? '');

		return strtr($text, [':received' => $received, ':total' => $total, ':due' => (string)$due, ':txid' => $txid === '' ? 'unavailable' : $this->shortTxid($txid)]);
	}

	/**
	 * The first 10 and the last 6 characters of a transaction id, with an ellipsis between.
	 *
	 * @param string $txid
	 *
	 * @return string
	 */
	private function shortTxid(string $txid): string {
		return strlen($txid) > 20 ? substr($txid, 0, 10) . "\u{2026}" . substr($txid, -6) : $txid;
	}
}
