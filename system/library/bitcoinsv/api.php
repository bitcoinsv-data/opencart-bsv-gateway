<?php

declare(strict_types=1);
/**
 * Bitcoin SV (BSV) payment engine by BSV Data. Platform neutral: the shop platform
 * gives it a database, a cache, HTTP and its orders through the Host and Platform interfaces.
 *
 * @author    BSV Data
 * @link      https://github.com/bitcoinsv-data/opencart-bsv-gateway
 * @copyright 2026 BSV Data
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 */

namespace BsvData\Gateway;

/**
 * HTTP access to the chain data providers and the exchange rate sources.
 */
class Api
{
    public const PROVIDERS = ['whatsonchain', 'bananablocks', 'bitails'];

    /** Currencies BananaBlocks documents for its exchange rate. */
    public const BANANABLOCKS_CURRENCIES = ['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'JPY', 'CNY'];
    private const RATE_SOURCES = ['coingecko', 'bananablocks'];
    /** A BananaBlocks rate older than this many seconds is not used. */
    private const RATE_MAX_AGE = 600;
    private const RATE_MAX_AHEAD = 300;

    private const TIMEOUT = 4;
    private const MAX_DURATION = 6;

    private ?\Closure $clock = null;
    private ?\Closure $sleeper = null;
    private string $baseUrl = '';
    /** @var array<string, Provider> */
    private array $providerObjects = [];

    public function __construct(private Host $host, private string $network, string $baseUrl = '')
    {
        $baseUrl = trim($baseUrl);
        if ($baseUrl !== '' && preg_match('#^https?://\S+$#', $baseUrl) === 1) {
            $this->baseUrl = rtrim($baseUrl, '/');
        }
        $this->network = $network === 'test' ? 'test' : 'main';
        $this->providerObjects = [
            'whatsonchain' => new WhatsOnChain($this->network),
            'bananablocks' => new BananaBlocks($this->network),
            'bitails' => new Bitails($this->network),
        ];
    }

    public function useClock(\Closure $clock): void
    {
        $this->clock = $clock;
    }

    public function useSleeper(\Closure $sleeper): void
    {
        $this->sleeper = $sleeper;
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    /**
     * The providers that are asked, in the fixed order: WhatsOnChain, BananaBlocks, Bitails.
     * Test Mode asks WhatsOnChain only.
     *
     * @return list<Provider>
     */
    public function providers(): array
    {
        if ($this->network === 'test') {
            return [$this->providerObjects['whatsonchain']];
        }

        return array_values($this->providerObjects);
    }

    /**
     * All three providers in the fixed order, for the setup check.
     *
     * @return list<Provider>
     */
    public function allProviders(): array
    {
        return array_values($this->providerObjects);
    }

    // ------------------------------------------------------------------
    // Cache of the host
    // ------------------------------------------------------------------

    public function cacheGet(string $key): mixed
    {
        try {
            return $this->host->cacheGet($key);
        } catch (\Throwable) {
            return null;
        }
    }

    public function cachePut(string $key, mixed $value, int $ttl): void
    {
        try {
            $this->host->cachePut($key, $value, $ttl);
        } catch (\Throwable) {
            // The cache is optional.
        }
    }

    // ------------------------------------------------------------------
    // HTTP
    // ------------------------------------------------------------------

    private function mapUrl(string $url): string
    {
        if ($this->baseUrl === '' || preg_match('#^https://([^/]+)(/.*)?$#', $url, $m) !== 1) {
            return $url;
        }

        return $this->baseUrl . '/' . $m[1] . ($m[2] ?? '');
    }

    /**
     * @return array{status: int, body: string, retry_after: int, headers: array<string, string>}
     */
    private function request(string $method, string $url, ?array $json): array
    {
        try {
            $r = $this->host->http($method, $this->mapUrl($url), $json, self::TIMEOUT, self::MAX_DURATION);
        } catch (\Throwable) {
            return ['status' => 0, 'body' => '', 'retry_after' => 0, 'headers' => []];
        }
        $flat = [];
        foreach ((array) ($r['headers'] ?? []) as $name => $value) {
            $flat[strtolower((string) $name)] = (string) $value;
        }

        $retry = 0;
        $raw = $flat['retry-after'] ?? null;
        if (is_string($raw) && ctype_digit(trim($raw))) {
            $retry = (int) trim($raw);
        }

        return ['status' => (int) ($r['status'] ?? 0), 'body' => (string) ($r['body'] ?? ''), 'retry_after' => $retry, 'headers' => $flat];
    }

    // ------------------------------------------------------------------
    // Call budget, one for each provider
    // ------------------------------------------------------------------

    private function counter(string $key): int
    {
        $v = $this->cacheGet($key);

        return is_numeric($v) ? (int) $v : 0;
    }

    private function logError(string $message, string ...$args): void
    {
        try {
            $this->host->log('error', vsprintf($message, $args));
        } catch (\Throwable) {
            // A failed log write is ignored.
        }
    }

    /**
     * @return ?bool true when the shared budget lock is held, false when it could not be taken,
     *               null when there is no database connection to lock with
     */
    private function budgetLock(string $provider): ?bool
    {
        try {
            return $this->host->lock('budget:' . $provider, 3);
        } catch (\Throwable) {
            return null;
        }
    }

    private function budgetUnlock(string $provider): void
    {
        try {
            $this->host->unlock('budget:' . $provider);
        } catch (\Throwable) {
            // The lock ends with the connection.
        }
    }

    /**
     * Counts one call to one provider. A database lock makes the check, the wait and
     * the count one step for all PHP workers, and calls start at least one gap apart.
     */
    private function spend(string $provider): void
    {
        $locked = $this->budgetLock($provider);
        if ($locked === false) {
            throw new TemporaryError($this->providerObjects[$provider]->label() . ' is busy.', 2);
        }

        try {
            $this->spendLocked($provider);
        } finally {
            if ($locked === true) {
                $this->budgetUnlock($provider);
            }
        }
    }

    /** Seconds left of a pause after a 429, or null. Spends nothing. */
    private function cooling(string $provider): ?int
    {
        $now = $this->now();
        $cool = $this->cacheGet('bsv_gateway.' . $provider . '.cool');
        if (is_numeric($cool) && (int) $cool > $now) {
            return (int) $cool - $now;
        }

        return null;
    }

    private function spendLocked(string $provider): void
    {
        $p = $this->providerObjects[$provider];
        $label = $p->label();
        $now = $this->now();
        $left = $this->cooling($provider);
        if ($left !== null) {
            throw new TemporaryError($label . ' asked for a pause.', $left);
        }

        $perSecond = $p->perSecond();
        $perMinute = $p->perMinute();
        $prefix = 'bsv_gateway.budget.' . $provider . '.';

        if ($p->perDay() > 0 && $this->counter($prefix . 'd.' . gmdate('Ymd', $now)) >= $p->perDay()) {
            throw new TemporaryError('The ' . $label . ' call budget for today is used up.', 86400 - $now % 86400);
        }
        if ($this->counter($prefix . 'm.' . intdiv($now, 60)) >= $perMinute) {
            throw new TemporaryError('The ' . $label . ' call budget for this minute is used up.', 60 - $now % 60);
        }
        if ($this->clock === null) {
            $last = $this->cacheGet('bsv_gateway.' . $provider . '.last');
            if (is_numeric($last)) {
                $wait = (float) $last + $p->gap() - microtime(true);
                if ($wait > 0) {
                    usleep((int) (min($wait, 1.2) * 1000000));
                }
            }
            $now = $this->now();
        }
        if ($this->counter($prefix . 's.' . $now) >= $perSecond) {
            $micro = $this->clock !== null ? 1000000 : 1000000 - (int) ((microtime(true) - floor(microtime(true))) * 1000000) + 20000;
            if ($this->sleeper !== null) {
                ($this->sleeper)($micro);
            } else {
                usleep(min($micro, 1100000));
            }
            $now = $this->now();
            if ($this->counter($prefix . 's.' . $now) >= $perSecond) {
                throw new TemporaryError($label . ' is busy.', 5);
            }
        }

        $this->cachePut($prefix . 's.' . $now, $this->counter($prefix . 's.' . $now) + 1, 2);
        $minuteKey = $prefix . 'm.' . intdiv($now, 60);
        $this->cachePut($minuteKey, $this->counter($minuteKey) + 1, 120);
        if ($p->perDay() > 0) {
            $dayKey = $prefix . 'd.' . gmdate('Ymd', $now);
            $this->cachePut($dayKey, $this->counter($dayKey) + 1, 90000);
        }
        if ($this->clock === null) {
            $this->cachePut('bsv_gateway.' . $provider . '.last', microtime(true), 10);
        }
    }

    /**
     * One call to one provider. Returns status 200 with data, or status 404.
     * Everything else is a temporary error. A key that the provider refuses is
     * logged once an hour, and the call is repeated once without the key.
     *
     * @return array{status: int, data: mixed, headers: array<string, string>}
     */
    private function callProvider(Provider $p, array $call): array
    {
        [$method, $path, $json] = $call;

        return $this->callProviderUrl($p, $method, $p->baseUrl() . $path, $json);
    }

    /**
     * Same as callProvider() for a full URL on the provider's own host. It shares the call
     * budget and the pause after a 429.
     *
     * @return array{status: int, data: mixed, headers: array<string, string>}
     */
    private function callProviderUrl(Provider $p, string $method, string $url, ?array $json): array
    {
        $name = $p->name();
        $label = $p->label();
        $this->spend($name);
        $r = $this->request($method, $url, $json);
        $status = $r['status'];

        if ($status === 429) {
            $wait = $p->coolDown($r['retry_after'], $r['body']);
            $this->cachePut('bsv_gateway.' . $name . '.cool', $this->now() + $wait, $wait);
            throw new TemporaryError($label . ' is limiting requests.', $wait);
        }
        if (in_array($status, [400, 401, 403], true)) {
            throw new TemporaryError($label . ' refused the request (HTTP ' . $status . ').');
        }
        if ($status === 404) {
            return ['status' => 404, 'data' => null, 'headers' => $r['headers']];
        }
        if (!$p->isSuccess($status)) {
            throw new TemporaryError($label . ' is not available (HTTP ' . $status . ').', $r['retry_after']);
        }
        $data = json_decode($r['body'], true);
        if (!is_array($data)) {
            throw new TemporaryError($label . ' sent an answer that could not be read.');
        }

        return ['status' => 200, 'data' => $data, 'headers' => $r['headers']];
    }

    /**
     * Asks the providers in order until one gives a good answer. A whole call is
     * answered by one provider, answers are never mixed. When none answers, the
     * error says so and carries the shortest wait.
     *
     * @param callable(Provider): mixed $one
     * @throws TemporaryError
     */
    private function ask(callable $one): mixed
    {
        $errors = [];
        foreach ($this->providers() as $p) {
            if (!$p->supportsNetwork()) {
                continue;
            }
            if (($left = $this->cooling($p->name())) !== null) {
                $errors[] = new TemporaryError($p->label() . ' asked for a pause.', $left);
                continue;
            }
            try {
                return $one($p);
            } catch (TemporaryError $e) {
                $errors[] = $e;
            }
        }
        $retry = 0;
        foreach ($errors as $e) {
            if ($e->getRetryAfter() > 0 && ($retry === 0 || $e->getRetryAfter() < $retry)) {
                $retry = $e->getRetryAfter();
            }
        }
        if (count($errors) === 1) {
            throw new TemporaryError($errors[0]->getMessage(), $retry);
        }
        if ($errors === []) {
            throw new TemporaryError('No chain data provider could be asked.');
        }

        throw new TemporaryError(
            'No chain data provider answered. ' . implode(' ', array_map(fn ($e) => $e->getMessage(), $errors)),
            $retry
        );
    }

    /**
     * One tip call to one provider, for the setup check. Returns the block height.
     *
     * @throws TemporaryError
     */
    public function probe(string $provider): int
    {
        $p = $this->providerObjects[$provider] ?? null;
        if ($p === null || !$p->supportsNetwork()) {
            throw new TemporaryError('Not available on this network.');
        }
        $reply = $this->callProvider($p, $p->tipCall());
        if ($reply['status'] !== 200) {
            throw new TemporaryError($p->label() . ' did not give the chain height.');
        }

        return $p->readTip($reply['data']);
    }

    /**
     * @param list<string> $addresses 1 to 20 addresses
     * @return array<string, array{ok: bool, unconfirmed: list<string>, confirmed: array<string, int>, more: bool, complete: bool, source: string}>
     *
     * @throws TemporaryError
     */
    public function historyAll(array $addresses): array
    {
        $addresses = array_values($addresses);
        if ($addresses === [] || count($addresses) > 20) {
            throw new \InvalidArgumentException('History lookups take 1 to 20 addresses.');
        }

        return $this->ask(function (Provider $p) use ($addresses): array {
            $reply = $this->callProvider($p, $p->historyCall($addresses));
            if ($reply['status'] === 404) {
                // An address with no history gets a normal answer, so a 404 is a gap in the service.
                throw new TemporaryError($p->label() . ' answered 404 for the history lookup.');
            }

            return $p->readHistory($reply['data'], $reply['headers'], $addresses);
        });
    }

    /**
     * @param list<string> $txids 1 to 20 transaction ids
     * @return array<string, array> txid => transaction; unknown ids are absent
     *
     * @throws TemporaryError
     */
    public function txDetails(array $txids): array
    {
        $txids = array_values(array_map('strtolower', $txids));
        if ($txids === [] || count($txids) > 20) {
            throw new \InvalidArgumentException('Transaction lookups take 1 to 20 ids.');
        }

        return $this->ask(function (Provider $p) use ($txids): array {
            $reply = $this->callProvider($p, $p->txsCall($txids));
            if ($reply['status'] === 404) {
                return [];
            }

            return $p->readTxs($reply['data'], $txids);
        });
    }

    /**
     * Looks one transaction up by its id (mempool or block) on every provider, the one that stopped
     * listing it included. True: any provider returns it, even in an answer that is too cut to read in full.
     * False: at least one provider other than $exceptProvider answered that it does not have it, and none
     * returned it. Null: anything else (for example the others could not be asked), so the caller keeps
     * the payment as it is and asks again later.
     */
    public function findTransaction(string $txid, ?string $exceptProvider): ?bool
    {
        $txid = strtolower($txid);
        $candidates = [];
        foreach ($this->providerObjects as $p) {
            if ($p->supportsNetwork() && $p->name() !== $exceptProvider) {
                $candidates[] = $p;
            }
        }
        if ($exceptProvider !== null && isset($this->providerObjects[$exceptProvider]) && $this->providerObjects[$exceptProvider]->supportsNetwork()) {
            $candidates[] = $this->providerObjects[$exceptProvider];
        }

        $deniedByOther = false;
        foreach ($candidates as $p) {
            if ($this->cooling($p->name()) !== null) {
                continue;
            }
            try {
                $reply = $this->callProvider($p, $p->txsCall([$txid]));
                $found = $reply['status'] === 404 ? [] : $p->readTxs($reply['data'], [$txid]);
            } catch (TemporaryError) {
                continue;
            }
            if (isset($found[$txid]) || self::answerMentions($reply['data'], $txid)) {
                return true;
            }
            if ($p->name() !== $exceptProvider) {
                $deniedByOther = true;
            }
        }

        return $deniedByOther ? false : null;
    }

    /** True when a list answer holds an entry for the id, whether or not the entry can be read in full. */
    private static function answerMentions(mixed $data, string $txid): bool
    {
        if (!is_array($data) || !array_is_list($data)) {
            return false;
        }
        foreach ($data as $tx) {
            if (is_array($tx) && !isset($tx['error']) && strtolower((string) ($tx['txid'] ?? '')) === $txid) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws TemporaryError
     */
    public function tipHeight(): int
    {
        $key = 'bsv_gateway.tip.' . $this->network;
        $cached = $this->cacheGet($key);
        if (is_numeric($cached) && (int) $cached > 0) {
            return (int) $cached;
        }
        $blocks = $this->ask(function (Provider $p): int {
            $reply = $this->callProvider($p, $p->tipCall());
            if ($reply['status'] !== 200) {
                throw new TemporaryError($p->label() . ' did not give the chain height.');
            }

            return $p->readTip($reply['data']);
        });
        $this->cachePut($key, $blocks, 60);

        return $blocks;
    }


    // ------------------------------------------------------------------
    // Exchange rates
    // ------------------------------------------------------------------

    private static function validRate(mixed $value): ?float
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        $value = (float) $value;

        return is_finite($value) && $value > 0 && $value < 1e9 ? $value : null;
    }

    /**
     * @return array{status: int, data: ?array, retry_after: int}
     */
    private function jsonFull(string $url): array
    {
        $r = $this->request('GET', $url, null);
        $data = null;
        if ($r['status'] === 200) {
            $decoded = json_decode($r['body'], true);
            $data = is_array($decoded) ? $decoded : null;
        }

        return ['status' => $r['status'], 'data' => $data, 'retry_after' => $r['retry_after']];
    }

    /**
     * The prices of several currencies in one CoinGecko request.
     * Each price found is saved under its own currency for 2 minutes. CoinGecko is skipped for at least 2 minutes
     * after it answered 429, 5xx or nothing.
     *
     * @param list<string> $codes upper case currency codes
     * @return array<string, float> the currencies CoinGecko priced
     */
    private function coingeckoRates(array $codes): array
    {
        if ($codes === [] || $this->cacheGet('bsv_gateway.rate.cg.cool') !== null) {
            return [];
        }
        $r = $this->jsonFull('https://api.coingecko.com/api/v3/simple/price?ids=bitcoin-cash-sv&vs_currencies='
            . implode(',', array_map('strtolower', $codes)) . '&precision=full');
        if ($r['status'] === 429 || $r['status'] === 0 || $r['status'] >= 500) {
            $this->cachePut('bsv_gateway.rate.cg.cool', 1, max(120, $r['retry_after']));
        }
        $rates = [];
        foreach ($codes as $code) {
            $rate = self::validRate($r['data']['bitcoin-cash-sv'][strtolower($code)] ?? null);
            if ($rate !== null) {
                $rates[$code] = $rate;
                $this->cachePut('bsv_gateway.rate.' . $code, ['rate' => $rate, 'source' => 'coingecko'], 120);
            }
        }

        return $rates;
    }

    /**
     * The currencies of the shop, with $cur added when it is missing.
     *
     * @return list<string>
     */
    private function currencyCodes(string $cur): array
    {
        $codes = [];
        try {
            $rows = $this->host->currencyCodes();
            foreach ((array) $rows as $code) {
                $code = strtoupper(trim((string) $code));
                if (preg_match('/^[A-Z]{3,10}$/', $code) === 1 && !in_array($code, $codes, true)) {
                    $codes[] = $code;
                }
            }
        } catch (\Throwable) {
            $codes = [];
        }
        if (!in_array($cur, $codes, true)) {
            $codes[] = $cur;
        }

        return $codes;
    }

    /**
     * BananaBlocks rate for the seven currencies it documents. The answer is used only when it
     * names the currency asked for and is at most 10 minutes old, because the service keeps
     * serving its last good rate when its own price feed is down.
     */
    private function bananablocksRate(string $cur): ?float
    {
        $r = $this->callProviderUrl(
            $this->providerObjects['bananablocks'],
            'GET',
            'https://bananablocks.com/api/v1/exchangerate?currency=' . strtolower($cur),
            null
        );
        $data = $r['data'];
        if ($r['status'] !== 200 || !is_array($data) || ($data['currency'] ?? null) !== $cur) {
            return null;
        }
        $at = $data['updated_at'] ?? null;
        if (!is_string($at)) {
            return null;
        }
        try {
            $when = (new \DateTimeImmutable($at))->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $at) !== 1) {
            return null;
        }
        $now = $this->now();
        if ($when < $now - self::RATE_MAX_AGE || $when > $now + self::RATE_MAX_AHEAD) {
            return null;
        }

        return self::validRate($data['rate'] ?? null);
    }

    /**
     * Fiat per 1 BSV, or null when no source answers. Never throws.
     */
    public function rate(string $currency): ?float
    {
        return $this->rateQuote($currency)['rate'] ?? null;
    }

    /**
     * Fiat per 1 BSV and the service that set it, or null when no source has a price.
     * CoinGecko is asked first. BananaBlocks is asked only when CoinGecko gives no price and
     * BananaBlocks has the currency. Never throws.
     *
     * With $fresh the saved answers are skipped, and $errors gets one line for each source that
     * gave no price.
     *
     * @param list<string> $errors
     * @return ?array{rate: float, source: string}
     */
    public function rateQuote(string $currency, bool $fresh = false, array &$errors = []): ?array
    {
        $cur = strtoupper(trim($currency));
        if (preg_match('/^[A-Z]{3,10}$/', $cur) !== 1) {
            return null;
        }
        $key = 'bsv_gateway.rate.' . $cur;
        $cached = $fresh ? null : $this->cacheGet($key);
        if (is_array($cached) && in_array($cached['source'] ?? null, self::RATE_SOURCES, true)
            && self::validRate($cached['rate'] ?? null) !== null) {
            return ['rate' => (float) $cached['rate'], 'source' => (string) $cached['source']];
        }
        if (!$fresh && $this->cacheGet('bsv_gateway.rate.fail.' . $cur) !== null) {
            return null;
        }

        try {
            $rates = $this->coingeckoRates($fresh ? [$cur] : $this->currencyCodes($cur));
        } catch (\Throwable) {
            $rates = [];
        }

        return $this->finishQuote($cur, $rates[$cur] ?? null, $errors);
    }

    /**
     * Fresh prices for Test setup: one CoinGecko request for all the currencies, then BananaBlocks for each
     * currency CoinGecko did not price. Saved answers are not read; every price found is saved.
     *
     * @param list<string> $codes
     * @param array<string, list<string>> $errors one list of lines for each currency with no price
     * @return array<string, array{rate: float, source: string}>
     */
    public function freshQuotes(array $codes, array &$errors = []): array
    {
        $list = [];
        foreach ($codes as $code) {
            $code = strtoupper(trim((string) $code));
            if (preg_match('/^[A-Z]{3,10}$/', $code) === 1 && !in_array($code, $list, true)) {
                $list[] = $code;
            }
        }
        try {
            $rates = $this->coingeckoRates($list);
        } catch (\Throwable) {
            $rates = [];
        }
        $quotes = [];
        foreach ($list as $code) {
            $lines = [];
            $quote = $this->finishQuote($code, $rates[$code] ?? null, $lines);
            if ($quote !== null) {
                $quotes[$code] = $quote;
            } else {
                $errors[$code] = $lines;
            }
        }

        return $quotes;
    }

    /**
     * The quote of one currency from the CoinGecko price, or from BananaBlocks when CoinGecko gave none.
     *
     * @param list<string> $errors
     * @return ?array{rate: float, source: string}
     */
    private function finishQuote(string $cur, ?float $coingecko, array &$errors): ?array
    {
        $found = $coingecko === null ? null : ['rate' => $coingecko, 'source' => 'coingecko'];
        if ($found === null) {
            $errors[] = 'CoinGecko gave no price.';
            if (!in_array($cur, self::BANANABLOCKS_CURRENCIES, true)) {
                $errors[] = 'BananaBlocks does not have ' . $cur . '.';
            } else {
                try {
                    $rate = $this->bananablocksRate($cur);
                } catch (\Throwable) {
                    $rate = null;
                }
                if ($rate !== null) {
                    $found = ['rate' => $rate, 'source' => 'bananablocks'];
                } else {
                    $errors[] = 'BananaBlocks gave no price.';
                }
            }
        }

        if ($found === null) {
            $this->cachePut('bsv_gateway.rate.fail.' . $cur, 1, 15);
            if ($this->cacheGet('bsv_gateway.rate.nolog.' . $cur) === null) {
                $this->cachePut('bsv_gateway.rate.nolog.' . $cur, 1, 3600);
                $this->logError('Bitcoin SV (BSV): no exchange rate source has a BSV price in %s right now. Payment pages in this currency wait until one answers.', $cur);
            }

            return null;
        }
        $errors = [];
        $this->cachePut('bsv_gateway.rate.' . $cur, $found, 120);

        return $found;
    }
}
