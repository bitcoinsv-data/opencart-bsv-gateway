<?php

declare(strict_types=1);

/**
 * A small stand-in for the parts of OpenCart that the payment engine uses: its database, cache, log, currencies and
 * storefront orders. It follows OpenCart 4.1.0.4. The payment code runs on it unchanged.
 *
 * The database is SQLite in memory. With BSV_TEST_DB (a MySQL or MariaDB database, as host:port:name:user:password)
 * the same tests run there.
 */

use BsvData\Gateway\Engine;
use BsvData\Gateway\Keys;
use BsvData\Gateway\OpenCart\OpenCartHost;
use BsvData\Gateway\OpenCart\OpenCartPlatform;

const OTHER_XPUB = 'xpub68Gmy5EdvgibQVfPdqkBBCHxA5htiqg55crXYuXoQRKfDBFA1WEjWgP6LHhwBZeNK1VTsfTFUHCdrfp1bgwQ9xv5ski8PX9rL2dZXvgGDnw';
const TEST_TPUB = 'tpubD8eQVK4Kdxg3gHrF62jGP7dKVCoYiEB8dFSpuTawkL5YxTus5j5pf83vaKnii4bc6v2NVEy81P2gYrJczYne3QNNwMTS53p5uzDyHvnw2jm';
const ADDRESS_0 = '1NuJN3KFU3L18DM4aH667FzYF81JzCAUYa';
/** 10.00 USD at 14 USD for 1 BSV, rounded up. */
const Q_SATS = 71_428_572;

const HOUR = 3600;

/** PHP was stopped here: nothing runs after it. */
class Stopped extends Error
{
}

/** The database class of OpenCart: query(), escape() and getLastId(). */
class ShopDb
{
    private static ?PDO $server = null;
    private PDO $pdo;
    public bool $sqlite;
    /** @var array<string, array{0: int, 1: int}> lock name => owner and count */
    public array $locks = [];
    /** @var array<string, bool> names that another visitor holds */
    public array $busy = [];
    /** Called before every statement. */
    public ?Closure $onQuery = null;
    /** PHP has stopped: no statement runs any more. */
    public bool $stopped = false;

    public function __construct()
    {
        $server = (string) getenv('BSV_TEST_DB');
        $this->sqlite = $server === '';
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        if ($this->sqlite) {
            $this->pdo = new PDO('sqlite::memory:', null, null, $options);
        } else {
            [$host, $port, $name, $user, $password] = explode(':', $server);
            // One connection for all tests.
            $this->pdo = self::$server ??= new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $password, $options);
            $this->unlockAll();
            // As OpenCart sets it.
            $this->pdo->exec("SET SESSION sql_mode = 'NO_ZERO_IN_DATE,NO_ENGINE_SUBSTITUTION'");
        }
    }

    public function escape(string $value): string
    {
        return $this->sqlite ? str_replace("'", "''", $value) : substr($this->pdo->quote($value), 1, -1);
    }

    public function getLastId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    public function query(string $sql): mixed
    {
        if ($this->onQuery !== null) {
            ($this->onQuery)($sql);
        }
        if ($this->stopped) {
            throw new Stopped('PHP was stopped');
        }
        if ($this->sqlite) {
            if (preg_match("/^SELECT GET_LOCK\('([^']+)', (\d+)\)/", $sql, $m) === 1) {
                return $this->result([['l' => $this->lock($m[1], (int) $m[2]) ? 1 : 0]]);
            }
            if (preg_match("/^SELECT RELEASE_LOCK\('([^']+)'\)/", $sql, $m) === 1) {
                $this->unlock($m[1]);

                return $this->result([['l' => 1]]);
            }
            $sql = $this->toSqlite($sql);
        }
        $st = $this->pdo->query($sql);

        return $st->columnCount() > 0 ? $this->result($st->fetchAll()) : true;
    }

    private function result(array $rows): object
    {
        return (object) ['num_rows' => count($rows), 'row' => $rows[0] ?? [], 'rows' => $rows];
    }

    private static function visitor(): int
    {
        return Fiber::getCurrent() === null ? 0 : spl_object_id(Fiber::getCurrent());
    }

    /** One second of waiting is one turn of the other visitors. */
    private function lock(string $name, int $timeout): bool
    {
        while (isset($this->busy[$name]) || (isset($this->locks[$name]) && $this->locks[$name][0] !== self::visitor())) {
            if (Fiber::getCurrent() === null || $timeout-- <= 0) {
                return false;
            }
            Fiber::suspend('wait');
        }
        $this->locks[$name] = [self::visitor(), ($this->locks[$name][1] ?? 0) + 1];

        return true;
    }

    private function unlock(string $name): void
    {
        if (isset($this->locks[$name]) && --$this->locks[$name][1] <= 0) {
            unset($this->locks[$name]);
        }
    }

    /** The locks end with the connection. */
    public function unlockAll(): void
    {
        $this->locks = [];
        if (!$this->sqlite) {
            $this->pdo->query('SELECT RELEASE_ALL_LOCKS()');
        }
    }

    private function toSqlite(string $sql): string
    {
        if (preg_match('/^\s*CREATE\b/i', $sql) !== 1) {
            return $sql;
        }
        $sql = (string) preg_replace('/\) ENGINE=[^;]*$/', ')', $sql);
        $sql = str_replace(['BIGINT UNSIGNED NOT NULL AUTO_INCREMENT', 'INT NOT NULL AUTO_INCREMENT'], 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
        $sql = (string) preg_replace('/,\s*PRIMARY KEY \(`(?:id|order_history_id)`\)/', '', $sql);
        $sql = (string) preg_replace('/UNIQUE KEY `\w+`/', 'UNIQUE', $sql);

        return (string) preg_replace('/,\s*KEY `\w+` \([^)]*\)/', '', $sql);
    }
}

/** The cache of OpenCart, with the clock of the test. */
class ShopCache
{
    private array $values = [];

    public function __construct(private ShopClock $clock)
    {
    }

    public function get(string $key): mixed
    {
        [$value, $until] = $this->values[$key] ?? [[], 0];

        return $until > $this->clock->time ? $value : [];
    }

    public function set(string $key, mixed $value, int $expire = 0): void
    {
        $this->values[$key] = [$value, $this->clock->time + $expire];
    }

    public function delete(string $key): void
    {
        unset($this->values[$key]);
    }
}

class ShopClock
{
    public int $time = 1_800_000_000;
}

class ShopLog
{
    /** @var list<string> */
    public array $lines = [];

    public function __construct(private ShopDb $db)
    {
    }

    public function write(string $message): void
    {
        if (!$this->db->stopped) {
            $this->lines[] = $message;
        }
    }
}

/** The storefront order model, with the steps of addHistory(): the email first, then the status, then the history line. */
class ShopOrders
{
    public const NAMES = [1 => 'Pending', 2 => 'Processing', 3 => 'Shipped', 5 => 'Complete', 7 => 'Canceled', 10 => 'Failed', 11 => 'Refunded', 14 => 'Expired', 15 => 'Paid'];
    /** Called where OpenCart sends the email of a status change. */
    public ?Closure $onMail = null;
    /** Called when the order was changed, where other extensions can act. */
    public ?Closure $onChanged = null;

    public function __construct(private ShopDb $db)
    {
    }

    public function getOrder(int $orderId): array
    {
        $row = $this->db->query("SELECT * FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $orderId . "'")->row;
        if ($row === []) {
            return [];
        }
        $row['payment_method'] = json_decode((string) $row['payment_method'], true);
        $row['order_status'] = self::NAMES[(int) $row['order_status_id']] ?? '';
        $row['language_id'] = 1;

        return $row;
    }

    public function addHistory(int $orderId, int $statusId, string $comment = '', bool $notify = false, bool $override = false): void
    {
        if ($notify && $this->onMail !== null) {
            ($this->onMail)($orderId, $statusId);
        }
        $this->db->query("UPDATE `" . DB_PREFIX . "order` SET `order_status_id` = '" . $statusId . "' WHERE `order_id` = '" . $orderId . "'");
        $this->db->query("INSERT INTO `" . DB_PREFIX . "order_history` (`order_id`, `order_status_id`, `notify`, `comment`) VALUES ('" . $orderId . "', '" . $statusId . "', '" . (int) $notify . "', '" . $this->db->escape($comment) . "')");
        if ($this->onChanged !== null) {
            ($this->onChanged)($orderId, $statusId);
        }
    }
}

/** The blockchain and the price services, with the answers of the real ones. */
class FakeChain
{
    public int $tip = 977_800;
    private int $seq = 0;
    /** @var array<string, array{outs: list<array{string, int}>, height: ?int, time: int, vin: list<array{string, int}>, dropped: bool}> */
    public array $txs = [];
    /** @var array<string, list<int>> call => HTTP statuses of the next answers (0: no answer) */
    public array $fail = [];
    /** A second data service answers too, with the same data. */
    public bool $second = false;
    /** No data service answers. */
    public bool $down = false;
    /** @var array<string, float> */
    public array $rates = ['USD' => 14.0, 'EUR' => 12.6, 'JPY' => 2100.0, 'KWD' => 4.3];
    /** @var list<string> */
    public array $log = [];
    /** Called before an answer is made. */
    public ?Closure $onCall = null;
    /** Called after an answer was made and before the engine gets it. */
    public ?Closure $onAnswer = null;

    public function __construct(private ShopClock $clock)
    {
    }

    public function addTx(array $outs, ?int $height = null, array $vin = []): string
    {
        $txid = hash('sha256', 'fake-tx-' . ++$this->seq);
        $this->txs[$txid] = ['outs' => $outs, 'height' => $height, 'time' => $this->clock->time, 'vin' => $vin, 'dropped' => false];

        return $txid;
    }

    public function count(string $contains): int
    {
        return count(array_filter($this->log, static fn (string $url): bool => str_contains($url, $contains)));
    }

    public function failNext(string $call, int $status, int $count = 1): void
    {
        $this->fail[$call] = array_merge($this->fail[$call] ?? [], array_fill(0, $count, $status));
    }

    /** @return array{0: int, 1: mixed} status and JSON */
    public function answer(string $url, ?array $json): array
    {
        $this->log[] = $url;
        if ($this->onCall !== null) {
            ($this->onCall)($url);
        }
        $answer = $this->down ? [503, null] : $this->read($url, $json);
        if ($this->onAnswer !== null) {
            ($this->onAnswer)($url);
        }

        return $answer;
    }

    private function read(string $url, ?array $json): array
    {
        if (str_contains($url, 'coingecko.com')) {
            if (!empty($this->fail['rate'])) {
                return [array_shift($this->fail['rate']), null];
            }
            $list = preg_match('/vs_currencies=([a-zA-Z,%]+)/', $url, $m) ? explode(',', urldecode($m[1])) : ['usd'];
            $prices = [];
            foreach ($list as $code) {
                if (isset($this->rates[strtoupper($code)])) {
                    $prices[$code] = $this->rates[strtoupper($code)];
                }
            }

            return [200, $prices === [] ? new stdClass() : ['bitcoin-cash-sv' => $prices]];
        }
        if (!str_contains($url, 'whatsonchain.com') && !($this->second && str_contains($url, 'bananablocks.com'))) {
            return [503, null];
        }
        $call = match (true) {
            str_contains($url, '/addresses/history/all') => 'history',
            str_ends_with($url, '/txs') => 'txs',
            str_ends_with($url, '/chain/info') => 'chain',
            default => '',
        };
        if (!empty($this->fail[$call])) {
            return [array_shift($this->fail[$call]), null];
        }

        return match ($call) {
            'history' => [200, array_map($this->history(...), $json['addresses'])],
            'txs' => [200, array_values(array_filter(array_map($this->tx(...), $json['txids'])))],
            'chain' => [200, ['chain' => 'main', 'blocks' => $this->tip]],
            default => [404, null],
        };
    }

    private function history(string $address): array
    {
        $lists = ['unconfirmed' => [], 'confirmed' => []];
        foreach ($this->txs as $txid => $tx) {
            // "unlisted": the address history does not have it, although it is on the chain.
            if (!$tx['dropped'] && empty($tx['unlisted']) && in_array($address, array_column($tx['outs'], 0), true)) {
                $lists[$tx['height'] === null ? 'unconfirmed' : 'confirmed'][] = ['tx_hash' => $txid, 'height' => $tx['height'] ?? 0];
            }
        }

        return ['address' => $address, 'unconfirmed' => ['result' => $lists['unconfirmed'], 'error' => ''], 'confirmed' => ['result' => $lists['confirmed'], 'error' => '']];
    }

    private function tx(string $txid): ?array
    {
        $tx = $this->txs[$txid] ?? null;
        // "unread": the address history lists it, but the transaction itself cannot be read.
        if ($tx === null || $tx['dropped'] || !empty($tx['unread'])) {
            return null;
        }
        $vout = [];
        foreach ($tx['outs'] as $n => [$address, $sats]) {
            $vout[] = ['value' => $sats / 1e8, 'n' => $n, 'scriptPubKey' => ['hex' => '76a914' . Keys::addressToPubKeyHashHex($address) . '88ac']];
        }
        $out = [
            'txid' => $txid, 'locktime' => 0, 'vout' => $vout,
            'vin' => array_map(static fn (array $v): array => ['txid' => $v[0], 'vout' => $v[1], 'sequence' => 0xFFFFFFFF], $tx['vin']),
        ];
        if ($tx['height'] !== null) {
            $out += ['confirmations' => max(1, $this->tip - $tx['height'] + 1), 'blockheight' => $tx['height'], 'blocktime' => $tx['time'], 'time' => $tx['time']];
        }

        return $out;
    }
}

/** The host of the extension, with the fake chain instead of the network. */
class ShopHost extends OpenCartHost
{
    public function __construct(\Opencart\System\Engine\Registry $registry, private FakeChain $chain)
    {
        parent::__construct($registry);
    }

    public function http(string $method, string $url, ?array $json, int $timeout, int $maxDuration): array
    {
        [$status, $body] = $this->chain->answer($url, $json);

        return ['status' => $status, 'body' => $body === null ? '' : (string) json_encode($body), 'headers' => []];
    }
}

/** One shop with the extension, a chain and a clock. */
class Shop
{
    public ShopClock $clock;
    public ShopDb $db;
    public ShopLog $log;
    public ShopOrders $orders;
    public FakeChain $chain;
    public FakeConfig $config;
    public ShopHost $host;
    public Engine $engine;
    private \Opencart\System\Engine\Registry $registry;

    public function __construct(private array $settings = [], array $statuses = [])
    {
        $this->clock = new ShopClock();
        $this->db = new ShopDb();
        $this->log = new ShopLog($this->db);
        $this->orders = new ShopOrders($this->db);
        $this->chain = new FakeChain($this->clock);
        $this->config = new FakeConfig();
        $this->config->values = array_merge($this->config->values, $statuses);
        $this->registry = new \Opencart\System\Engine\Registry();
        foreach ([
            'db' => $this->db, 'log' => $this->log, 'config' => $this->config, 'cache' => new ShopCache($this->clock),
            'load' => new FakeLoader(), 'currency' => new FakeCurrency(), 'model_checkout_order' => $this->orders,
        ] as $key => $object) {
            $this->registry->set($key, $object);
        }
        foreach (['bitcoinsv_invoice', 'bitcoinsv_output', 'order', 'order_history', 'currency'] as $table) {
            $this->db->query('DROP TABLE IF EXISTS `' . DB_PREFIX . $table . '`');
        }
        $engine = ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $this->db->query('CREATE TABLE `' . DB_PREFIX . 'order` (`order_id` INT NOT NULL, `order_status_id` INT NOT NULL, `total` DECIMAL(15,4) NOT NULL, `currency_code` VARCHAR(3) NOT NULL, `currency_value` DECIMAL(15,8) NOT NULL, `payment_method` TEXT NOT NULL, PRIMARY KEY (`order_id`)' . $engine);
        $this->db->query('CREATE TABLE `' . DB_PREFIX . 'order_history` (`order_history_id` INT NOT NULL AUTO_INCREMENT, `order_id` INT NOT NULL, `order_status_id` INT NOT NULL, `notify` INT NOT NULL, `comment` TEXT NOT NULL, PRIMARY KEY (`order_history_id`)' . $engine);
        $this->db->query('CREATE TABLE `' . DB_PREFIX . 'currency` (`code` VARCHAR(3) NOT NULL, `decimal_place` INT NOT NULL, `status` INT NOT NULL, PRIMARY KEY (`code`)' . $engine);
        $this->db->query("INSERT INTO `" . DB_PREFIX . "currency` (`code`, `decimal_place`, `status`) VALUES ('USD', 2, 1), ('EUR', 2, 1), ('JPY', 0, 1), ('KWD', 3, 1)");
        $this->host = new ShopHost($this->registry, $this->chain);
        $this->restart();
    }

    /** A new engine, as every request makes one. */
    public function restart(array $settings = []): Engine
    {
        $this->settings = $settings + $this->settings;
        $this->engine = new Engine($this->host, new OpenCartPlatform($this->registry), $this->settings + ['xpub' => TEST_XPUB, 'decimals' => $this->host->decimals(...)]);
        $this->engine->useClock(fn (): int => $this->clock->time, fn (int $micro) => $this->clock->time++);

        return $this->engine;
    }

    /** A confirmed order of this payment method that waits for the payment. */
    public function order(int $id, float $total = 10.0, string $currency = 'USD', string $method = 'bitcoinsv.bitcoinsv'): void
    {
        $this->db->query("INSERT INTO `" . DB_PREFIX . "order` (`order_id`, `order_status_id`, `total`, `currency_code`, `currency_value`, `payment_method`) VALUES ('{$id}', '1', '{$total}', '{$currency}', '1', '" . $this->db->escape((string) json_encode(['name' => 'Bitcoin SV (BSV)', 'code' => $method])) . "')");
    }

    /** A new order whose payment page was opened. Returns the address. */
    public function open(int $id, float $total = 10.0, string $currency = 'USD'): string
    {
        $this->order($id, $total, $currency);

        return (string) $this->page($id)['address'];
    }

    public function page(int $id): array
    {
        return $this->restart()->pageView($id);
    }

    public function poll(int $id, int $wait = 61, string $action = ''): array
    {
        $this->clock->time += $wait;

        return $this->restart()->pollView($id, $action);
    }

    public function cron(int $wait = 61): void
    {
        $this->clock->time += $wait;
        $this->restart()->runBatch();
    }

    /** Runs a request that PHP stops before the first statement that contains this text. */
    public function stopAt(callable $request, string $text): bool
    {
        return $this->stop($request, $text, false);
    }

    /** Runs a request that PHP stops after the first statement that contains this text. */
    public function stopAfter(callable $request, string $text): bool
    {
        return $this->stop($request, $text, true);
    }

    private function stop(callable $request, string $text, bool $after): bool
    {
        $seen = false;
        $this->db->onQuery = function (string $sql) use ($text, $after, &$seen): void {
            $found = str_contains($sql, $text);
            $this->db->stopped = $this->db->stopped || ($after ? $seen : $found);
            $seen = $seen || $found;
        };
        try {
            $request();
        } catch (Stopped) {
            // Nobody hears about it.
        }
        $stopped = $this->db->stopped;
        $this->db->onQuery = null;
        $this->db->stopped = false;
        $this->db->unlockAll();

        return $stopped;
    }

    /** The merchant sets an order status. */
    public function setStatus(int $id, int $status): void
    {
        $this->orders->addHistory($id, $status);
    }

    /** The merchant edits the order: its total changes. */
    public function setTotal(int $id, float $total): void
    {
        $this->db->query('UPDATE `' . DB_PREFIX . "order` SET `total` = '{$total}' WHERE `order_id` = '{$id}'");
    }

    public function status(int $id): ?string
    {
        return $this->orders->getOrder($id)['order_status'] ?? null;
    }

    public function row(int $id, string $network = 'main'): ?array
    {
        return $this->engine->store()->findInvoiceRow($id, $network);
    }

    public function outputs(int $id): array
    {
        return $this->engine->store()->listOutputs((int) $this->row($id)['id']);
    }

    public function pay(string $address, int $sats, bool $confirm = false): string
    {
        $txid = $this->chain->addTx([[$address, $sats]]);
        if ($confirm) {
            $this->confirm($txid);
        }

        return $txid;
    }

    public function confirm(string $txid, int $blocks = 1): void
    {
        $this->chain->txs[$txid]['height'] = $this->chain->tip + 1;
        $this->chain->txs[$txid]['time'] = $this->clock->time;
        $this->blocks($blocks);
    }

    public function blocks(int $count): void
    {
        $this->chain->tip += $count;
        $this->registry->get('cache')->delete('bsv_gateway.tip.main');
    }

    public function setRate(float $rate): void
    {
        $this->chain->rates['USD'] = $rate;
        $this->registry->get('cache')->delete('bsv_gateway.rate.USD');
    }

    /** @return list<string> the lines of the order history */
    public function history(int $id): array
    {
        return array_column($this->db->query("SELECT `comment` FROM `" . DB_PREFIX . "order_history` WHERE `order_id` = '{$id}' ORDER BY `order_history_id`")->rows, 'comment');
    }

    /** How many lines of the order history contain a text. */
    public function told(int $id, string $text): int
    {
        return count(array_filter($this->history($id), static fn (string $line): bool => str_contains($line, $text)));
    }

    public function logged(string $text): int
    {
        return count(array_filter($this->log->lines, static fn (string $line): bool => str_contains($line, $text)));
    }
}
