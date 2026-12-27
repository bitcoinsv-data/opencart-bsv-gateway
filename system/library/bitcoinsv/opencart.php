<?php

declare(strict_types=1);
/**
 * The OpenCart side of the Bitcoin SV (BSV) payment engine: its database, cache, HTTP, log and orders.
 *
 * @author    BSV Data
 * @link      https://github.com/bitcoinsv-data/opencart-bsv-gateway
 * @copyright 2026 BSV Data
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 */

namespace BsvData\Gateway\OpenCart;

use BsvData\Gateway\Host;
use BsvData\Gateway\Platform;

/**
 * Database, cache, locks, HTTP and log of OpenCart.
 */
class OpenCartHost implements Host
{
    public function __construct(private \Opencart\System\Engine\Registry $registry)
    {
    }

    public function table(string $name): string
    {
        return DB_PREFIX . $name;
    }

    public function query(string $sql, array $params = []): array
    {
        $db = $this->registry->get('db');
        $bound = preg_replace_callback('/:([a-z_][a-z0-9_]*)/i', function (array $m) use ($params, $db): string {
            if (!array_key_exists($m[1], $params)) {
                throw new \InvalidArgumentException('Missing SQL parameter ' . $m[1]);
            }
            $v = $params[$m[1]];
            if ($v === null) {
                return 'NULL';
            }
            if (is_bool($v)) {
                return $v ? '1' : '0';
            }
            if (is_int($v)) {
                return (string) $v;
            }
            if (is_float($v)) {
                return "'" . $db->escape(rtrim(rtrim(number_format($v, 10, '.', ''), '0'), '.')) . "'";
            }

            return "'" . $db->escape((string) $v) . "'";
        }, $sql);
        $result = $db->query($bound);

        return is_object($result) && isset($result->rows) && is_array($result->rows) ? array_values($result->rows) : [];
    }

    public function lastInsertId(): int
    {
        return (int) $this->registry->get('db')->getLastId();
    }

    /** MySQL lock names are shared by every database of the server: the name carries this shop's database. */
    private function lockName(string $name): string
    {
        return 'bsv:' . substr(hash('sha256', DB_DATABASE . '|' . DB_PREFIX . '|' . $name), 0, 40);
    }

    public function lock(string $name, int $timeout): bool
    {
        $rows = $this->query('SELECT GET_LOCK(:name, :timeout) AS `l`', ['name' => $this->lockName($name), 'timeout' => max(0, $timeout)]);

        return isset($rows[0]['l']) && (int) $rows[0]['l'] === 1;
    }

    public function unlock(string $name): void
    {
        $this->query('SELECT RELEASE_LOCK(:name) AS `l`', ['name' => $this->lockName($name)]);
    }

    public function cacheGet(string $key): mixed
    {
        $value = $this->registry->get('cache')->get($key);

        return is_array($value) && array_key_exists('v', $value) ? $value['v'] : null;
    }

    public function cachePut(string $key, mixed $value, int $ttl): void
    {
        $this->registry->get('cache')->set($key, ['v' => $value], max(1, $ttl));
    }

    public function http(string $method, string $url, ?array $json, int $timeout, int $maxDuration): array
    {
        $fail = ['status' => 0, 'body' => '', 'headers' => []];
        if (!function_exists('curl_init')) {
            return $fail;
        }
        $headers = [];
        $ch = curl_init($url);
        if ($ch === false) {
            return $fail;
        }
        $send = ['Accept: application/json'];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $maxDuration,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_USERAGENT => 'BSV-Data-OpenCart-Gateway/' . BITCOINSV_EXTENSION_VERSION,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }

                return strlen($line);
            },
        ]);
        if ($json !== null) {
            $send[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($json));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $send);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (!is_string($body)) {
            return $fail;
        }

        return ['status' => $status, 'body' => $body, 'headers' => $headers];
    }

    public function log(string $level, string $message): void
    {
        $this->registry->get('log')->write(str_starts_with($message, 'Bitcoin SV (BSV)') ? $message : 'Bitcoin SV (BSV): ' . $message);
    }

    public function currencyCodes(): array
    {
        $rows = $this->query('SELECT `code` FROM `' . DB_PREFIX . 'currency` WHERE `status` = 1 ORDER BY `code`');
        $codes = [];
        foreach ($rows as $row) {
            $codes[] = strtoupper((string) $row['code']);
        }

        return $codes;
    }

    /** The decimals OpenCart shows for a currency. */
    public function decimals(string $code): int
    {
        $rows = $this->query('SELECT `decimal_place` FROM `' . DB_PREFIX . 'currency` WHERE `code` = :code', ['code' => $code]);

        return isset($rows[0]['decimal_place']) ? (int) $rows[0]['decimal_place'] : 2;
    }
}

/**
 * The orders of the OpenCart storefront, and their order statuses as the merchant set them on the settings page.
 */
class OpenCartPlatform implements Platform
{
    public const METHOD_CODE = 'bitcoinsv.bitcoinsv';

    public function __construct(private \Opencart\System\Engine\Registry $registry)
    {
    }

    private function config(string $key): int
    {
        return (int) $this->registry->get('config')->get('payment_bitcoinsv_' . $key . '_status_id');
    }

    /** The code of a payment method as OpenCart stores it: an array, a JSON text or a plain code. */
    public static function methodCode(mixed $paymentMethod): string
    {
        if (is_array($paymentMethod)) {
            return isset($paymentMethod['code']) && is_string($paymentMethod['code']) ? $paymentMethod['code'] : '';
        }
        if (is_string($paymentMethod)) {
            $decoded = json_decode($paymentMethod, true);
            if (is_array($decoded) && isset($decoded['code']) && is_string($decoded['code'])) {
                return $decoded['code'];
            }

            return $paymentMethod;
        }

        return '';
    }

    /**
     * Whether an order in this status counts as paid: the Settled statuses of this payment method, the shop's
     * complete statuses, and its processing statuses other than the statuses of an order that waits for the
     * payment (OpenCart counts Pending as processing).
     */
    public function isPaidStatus(int $statusId): bool
    {
        if ($statusId <= 0) {
            return false;
        }
        if (in_array($statusId, [$this->config('settled'), $this->config('settled_paidover')], true)) {
            return true;
        }
        $config = $this->registry->get('config');
        if (in_array($statusId, array_map('intval', (array) $config->get('config_complete_status')), true)) {
            return true;
        }

        return in_array($statusId, array_map('intval', (array) $config->get('config_processing_status')), true)
            && !in_array($statusId, $this->waitingStatuses(), true);
    }

    /** The statuses of an order that waits for this payment. */
    public function waitingStatuses(): array
    {
        return array_values(array_unique(array_filter([$this->config('new'), $this->config('paid'), $this->config('expired')])));
    }

    private function orderModel(): object
    {
        $this->registry->get('load')->model('checkout/order');

        return $this->registry->get('model_checkout_order');
    }

    public function orderInfo(int $orderId): array
    {
        $info = $this->orderModel()->getOrder($orderId);

        return is_array($info) ? $info : [];
    }

    public function order(int $orderId): ?array
    {
        $info = $this->orderInfo($orderId);
        if ($info === []) {
            return null;
        }
        $status = (int) $info['order_status_id'];
        $ours = self::methodCode($info['payment_method'] ?? null) === self::METHOD_CODE;
        if ($ours && $status > 0 && in_array($status, $this->waitingStatuses(), true) && !$this->isPaidStatus($status)) {
            $state = 'payable';
        } elseif ($this->isPaidStatus($status)) {
            $state = 'paid';
        } else {
            $state = 'closed';
        }
        $total = (float) $this->registry->get('currency')->format(
            (float) $info['total'],
            (string) $info['currency_code'],
            (float) $info['currency_value'],
            false
        );

        return [
            'total' => $total,
            'currency' => strtoupper((string) $info['currency_code']),
            'state' => $state,
            'status' => (string) ($info['order_status'] ?? ''),
        ];
    }

    public function event(int $orderId, string $event, string $text): bool
    {
        $info = $this->orderInfo($orderId);
        if ($info === []) {
            return false;
        }
        $current = (int) $info['order_status_id'];
        // [status setting, description, notify].
        $map = [
            'seen' => ['paid', 'Full payment received; waiting for settlement.', false],
            'settled' => ['settled', 'Fully paid and settled.', true],
            'settled_over' => ['settled_paidover', 'Overpaid and settled. Please check the transaction for the refund amount.', true],
            'expired' => ['expired', 'Invoice expired without payment.', false],
            'requoted' => ['new', '', false],
            'short' => ['expired_partialpayment', 'Invoice expired after receiving a partial payment. Manual review is required.', false],
            'late' => ['expired_paidlate', 'Invoice was fully paid after expiration. Manual review is recommended.', true],
            'unconfirmed' => ['invalid', 'Invoice payment is invalid.', false],
            'invalid' => ['invalid', 'Invoice payment is invalid.', false],
            'valid_again' => ['settled', 'Fully paid and settled.', false],
        ];
        if (!isset($map[$event])) {
            return $this->comment($orderId, $current, $text);
        }
        [$setting, $description, $notify] = $map[$event];
        $target = $this->config($setting);
        $comment = $description === '' ? $text : 'Payment status update: ' . $description . "\n" . $text;

        // These only move an order that still waits for the payment, or that this extension marked expired or invalid.
        $quiet = in_array($event, ['seen', 'expired', 'requoted'], true);
        $from = match ($event) {
            'seen' => [$this->config('new'), $this->config('expired')],
            'expired' => [$this->config('new'), $this->config('paid')],
            'requoted' => [$this->config('expired')],
            'valid_again' => [$this->config('invalid')],
            'settled', 'settled_over', 'short', 'late', 'unconfirmed' => [...$this->waitingStatuses(), $target],
            default => null,
        };
        if ($from !== null && !in_array($current, $from, true)) {
            // The merchant changed the order a moment ago: it is not settled over that.
            return !str_starts_with($event, 'settled') && ($quiet || $this->comment($orderId, $current, $text));
        }
        if ($event === 'expired' && $this->confirmedElsewhere($info)) {
            return true;
        }
        if ($target <= 0 || $target === $current) {
            // No status change: the record is still kept on the order.
            return $quiet || $this->comment($orderId, $current, $comment);
        }

        $this->orderModel()->addHistory($orderId, $target, $comment, $notify);

        return true;
    }

    /**
     * Whether the customer went back to the checkout and confirmed this order with cash on delivery, a bank transfer or
     * a cheque. OpenCart keeps the first method on the order; the other one adds its own line, which is empty or has
     * the bank or cheque details of the shop. A comment of the merchant is not such a line.
     */
    private function confirmedElsewhere(array $info): bool
    {
        $last = $this->registry->get('db')->query("SELECT `comment` FROM `" . DB_PREFIX . "order_history` WHERE `order_id` = '" . (int) $info['order_id'] . "' ORDER BY `order_history_id` DESC LIMIT 2")->rows;
        if (count($last) < 2) {
            return false;
        }
        $comment = trim((string) $last[0]['comment']);
        if ($comment === '') {
            return true;
        }
        $config = $this->registry->get('config');
        foreach (['payment_bank_transfer_bank_' . (int) ($info['language_id'] ?? 0), 'payment_cheque_payable'] as $key) {
            $details = trim((string) $config->get($key));
            if ($details !== '' && str_contains($comment, $details)) {
                return true;
            }
        }

        return false;
    }

    /** The last line of the order history that contains these words, or null. */
    public function lastRecordWith(int $orderId, string $words): ?string
    {
        $db = $this->registry->get('db');
        $last = $db->query("SELECT `comment` FROM `" . DB_PREFIX . "order_history` WHERE `order_id` = '" . (int) $orderId . "' AND `comment` LIKE '%" . $db->escape($words) . "%' ORDER BY `order_history_id` DESC LIMIT 1");

        return $last->num_rows > 0 ? (string) $last->row['comment'] : null;
    }

    /**
     * A comment on the order history that the customer does not see. Each text is added once; a text about a transaction
     * is added again when another line about that transaction came in between (dropped, back on the chain, dropped again).
     */
    private function comment(int $orderId, int $statusId, string $text): bool
    {
        if ($statusId <= 0) {
            return false;
        }
        $db = $this->registry->get('db');
        if (preg_match('/\b[0-9a-f]{64}\b/', $text, $m) === 1) {
            // The same words can be there with the status change in front of them.
            if (str_ends_with((string) $this->lastRecordWith($orderId, $m[0]), $text)) {
                return true;
            }
            $this->orderModel()->addHistory($orderId, $statusId, $text, false);

            return true;
        }
        $found = $db->query("SELECT `order_history_id` FROM `" . DB_PREFIX . "order_history` WHERE `order_id` = '" . (int) $orderId . "' AND `comment` = '" . $db->escape($text) . "' LIMIT 1");
        if ($found->num_rows) {
            return true;
        }
        $this->orderModel()->addHistory($orderId, $statusId, $text, false);

        return true;
    }
}

/**
 * For the admin area, where the engine only runs Test setup and creates its tables: it reads and changes no order.
 */
class NoOrders implements Platform
{
    public function order(int $orderId): ?array
    {
        return null;
    }

    public function event(int $orderId, string $event, string $text): bool
    {
        return false;
    }

    public function lastRecordWith(int $orderId, string $words): ?string
    {
        return null;
    }
}
