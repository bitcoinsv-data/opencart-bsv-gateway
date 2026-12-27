<?php

declare(strict_types=1);

/**
 * Test helpers and stubs. Nothing here needs a network, a database or an OpenCart install.
 * Stubs are only defined when the real classes are not loaded.
 */

if (!class_exists('Opencart\System\Engine\Registry')) {
    eval('namespace Opencart\System\Engine; class Registry { private array $data = []; public function get(string $key): mixed { return $this->data[$key] ?? null; } public function set(string $key, mixed $value): void { $this->data[$key] = $value; } }');
}
if (!defined('DB_PREFIX')) {
    define('DB_PREFIX', 'oc_');
}
if (!defined('DB_DATABASE')) {
    define('DB_DATABASE', explode(':', (string) getenv('BSV_TEST_DB'))[2] ?? 'test');
}

require_once __DIR__ . '/../system/library/bitcoinsv/autoload.php';

const TEST_XPUB = 'xpub6DSnuwAMMBJWm4XLXkTedi9j3yWFC7SNrD8AqNcgrCa79pZYYjGjSRJ1KTj9XqpCJt7JEfzaioWenqahJus47TCpxZvKtQK17GDMyFV44dM';

$GLOBALS['bsv_test'] = ['passed' => 0, 'failed' => 0, 'name' => ''];

function assertTrue(bool $condition, string $label): void
{
    if ($condition) {
        $GLOBALS['bsv_test']['passed']++;
        echo "[PASS] {$label}\n";
    } else {
        $GLOBALS['bsv_test']['failed']++;
        echo "[FAIL] {$label}\n";
    }
}

function assertEquals(mixed $expected, mixed $actual, string $label): void
{
    assertTrue($expected === $actual, sprintf('%s (expected: %s, got: %s)', $label, var_export($expected, true), var_export($actual, true)));
}

function assertThrows(callable $fn, string $expectedSubstring, string $label, ?int $code = null): void
{
    try {
        $fn();
        assertTrue(false, $label . ' (no exception thrown)');
    } catch (Throwable $e) {
        $ok = str_contains($e->getMessage(), $expectedSubstring) && ($code === null || $e->getCode() === $code);
        assertTrue($ok, sprintf('%s (got message: %s, code %d)', $label, $e->getMessage(), $e->getCode()));
    }
}

function callPrivate(object|string $target, string $method, mixed ...$args): mixed
{
    $ref = new ReflectionMethod($target, $method);

    return $ref->isStatic() ? $ref->invoke(null, ...$args) : $ref->invoke($target, ...$args);
}

/** OpenCart's settings, with the defaults of OpenCart 4.1.0.4 and of this extension. */
class FakeConfig
{
    public array $values = [
        'config_processing_status' => ['5', '1', '2', '12', '3'],
        'config_complete_status' => ['5', '3'],
        'payment_bitcoinsv_new_status_id' => 1,
        'payment_bitcoinsv_paid_status_id' => 1,
        'payment_bitcoinsv_settled_status_id' => 2,
        'payment_bitcoinsv_settled_paidover_status_id' => 2,
        'payment_bitcoinsv_invalid_status_id' => 10,
        'payment_bitcoinsv_expired_status_id' => 14,
        'payment_bitcoinsv_expired_partialpayment_status_id' => 10,
        'payment_bitcoinsv_expired_paidlate_status_id' => 14,
    ];

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }
}

/** The storefront order model: one order, and the history lines added to it. */
class FakeOrderModel
{
    public array $order = [];
    /** @var list<array{status: int, comment: string, notify: bool}> */
    public array $history = [];

    public function getOrder(int $orderId): array
    {
        return $this->order !== [] && $orderId === (int) $this->order['order_id'] ? $this->order : [];
    }

    public function addHistory(int $orderId, int $statusId, string $comment = '', bool $notify = false, bool $override = false): void
    {
        $this->history[] = ['status' => $statusId, 'comment' => $comment, 'notify' => $notify];
        $this->order['order_status_id'] = $statusId;
    }
}

/** The database, for the one query the platform makes itself: is this comment already on the order? */
class FakeDb
{
    public function __construct(private FakeOrderModel $model)
    {
    }

    public function escape(string $value): string
    {
        return addslashes($value);
    }

    public function query(string $sql): object
    {
        preg_match("/`comment` = '((?:[^'\\\\]|\\\\.)*)'/s", $sql, $m);
        $text = stripslashes($m[1] ?? '');
        $found = array_filter($this->model->history, static fn (array $h): bool => $h['comment'] === $text);

        return (object) ['num_rows' => count($found), 'rows' => [], 'row' => []];
    }
}

class FakeLoader
{
    public function model(string $route): void
    {
    }
}

class FakeCurrency
{
    public function format(float $number, string $currency, float $value = 0, bool $format = true): float|string
    {
        return round($number * ($value ?: 1.0), $currency === 'KWD' ? 3 : 2);
    }
}

/** A registry with an order in a status, paid with a payment method. */
function shop(int $status, string $method = 'bitcoinsv.bitcoinsv'): array
{
    $model = new FakeOrderModel();
    $model->order = [
        'order_id' => 7, 'order_status_id' => $status, 'order_status' => 'Status ' . $status, 'total' => 10.0,
        'currency_code' => 'usd', 'currency_value' => 1.0, 'payment_method' => ['name' => 'Some name', 'code' => $method],
    ];
    $registry = new \Opencart\System\Engine\Registry();
    $config = new FakeConfig();
    $registry->set('config', $config);
    $registry->set('load', new FakeLoader());
    $registry->set('model_checkout_order', $model);
    $registry->set('db', new FakeDb($model));
    $registry->set('currency', new FakeCurrency());

    return [new \BsvData\Gateway\OpenCart\OpenCartPlatform($registry), $model, $config];
}

require_once __DIR__ . '/shop.php';
