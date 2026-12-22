<?php

declare(strict_types=1);
/**
 * Bitcoin SV (BSV) payment engine by BSV Data. Platform neutral: the shop platform
 * gives it a database, a cache, HTTP and its orders through the Host and Platform interfaces.
 *
 * Each order gets its own P2PKH address derived from the merchant's account xpub. The server reads
 * the chain through WhatsOnChain, BananaBlocks or Bitails, adds up every output paid to the order
 * address since the address was issued, and settles the order once the amount, timing and
 * confirmation rules are met.
 *
 * @author    BSV Data
 * @link      https://github.com/bitcoinsv-data/opencart-bsv-gateway
 * @copyright 2026 BSV Data
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 */

namespace BsvData\Gateway;

/**
 * The payment lifecycle of one order: address, price, checks, settlement, and the watch after it.
 */
class Engine
{
    public const QUOTE_TTL = 900;
    private const SATOSHIS_PER_BSV = 100_000_000;
    private const DEFAULT_TOLERANCE_PCT = 0.0;
    private const MAX_TOLERANCE_PCT = 100.0;
    private const RECHECK_ACTIVE = 20;
    private const RECHECK_SEEN = 60;
    private const PAGE_RECHECK_MIN_AGE = 10;
    private const ACTION_RECHECK_MIN_AGE = 5;
    private const MAX_NEW_TXIDS_PER_CHECK = 20;
    private const BATCH_CHUNK = 20;
    private const BATCH_MIN_INTERVAL = 60;
    public const MONITOR = 86400;
    private const WATCH_INTERVAL = 1800;
    private const MISSING_AFTER = 120;
    /** A payment is tracked until it has six confirmations, whatever the Policy Speed. */
    private const SETTLED_CONFIRMATIONS = 6;
    /** The Paid late, Paid partial and Invalid records for the merchant. */
    private const LATE_TEXT = 'Paid late: the full payment arrived after the price expired. The order stays unpaid until you take action.';
    private const PARTIAL_TEXT = 'Paid partial: the detected payments total less than the requested amount.';
    private const INVALID_TEXT = 'Invalid: a fully paid order did not meet its settlement conditions within the monitoring period (24 hours). Verify the payment independently before changing the status or refunding it.';
    /** Policy Speed choice => confirmations. */
    public const POLICY_SPEEDS = ['SPEED_MEDIUM' => 1, 'SPEED_LOWMEDIUM' => 2, 'SPEED_LOW' => 6];

    private ?Store $store = null;
    /** @var array<string, Api> */
    private array $apis = [];
    private ?\Closure $clock = null;
    private ?\Closure $sleeper = null;
    /** @var array<string, array> history answers read while an address was chosen, by address */
    private array $scanned = [];

    private int $minConfirmations = 1;
    private float $tolerancePct = self::DEFAULT_TOLERANCE_PCT;
    private bool $testMode;
    private string $key;
    private string $apiBaseUrl;
    /** @var ?\Closure(string): int decimals of a currency */
    private ?\Closure $decimals;

    /**
     * @param array{xpub?: string, tpub?: string, test_mode?: bool, policy_speed?: string, tolerance?: string|float, api_base_url?: string, decimals?: \Closure} $config
     *
     * @throws ConfigError when a setting cannot work
     */
    public function __construct(private Host $host, private Platform $platform, array $config)
    {
        if (!extension_loaded('gmp')) {
            throw new ConfigError('Bitcoin SV (BSV) needs the PHP GMP extension.');
        }
        $this->testMode = !empty($config['test_mode']);
        $this->key = trim((string) ($config[$this->testMode ? 'tpub' : 'xpub'] ?? ''));
        if ($this->key === '') {
            throw new ConfigError($this->testMode ? 'Enter the Test account extended public key (tpub).' : 'Enter the Account extended public key (xpub).');
        }
        Keys::validateExtendedPublicKey($this->key, $this->testMode);

        $tol = trim((string) ($config['tolerance'] ?? ''));
        if ($tol === '') {
            $this->tolerancePct = self::DEFAULT_TOLERANCE_PCT;
        } elseif (is_numeric($tol) && (float) $tol >= 0.0 && (float) $tol <= self::MAX_TOLERANCE_PCT) {
            $this->tolerancePct = (float) $tol;
        } else {
            throw new ConfigError('Underpayment Tolerance (%) must be a number from 0 to 100.');
        }

        $speed = trim((string) ($config['policy_speed'] ?? ''));
        if ($speed === '') {
            $this->minConfirmations = self::POLICY_SPEEDS['SPEED_MEDIUM'];
        } elseif (isset(self::POLICY_SPEEDS[$speed])) {
            $this->minConfirmations = self::POLICY_SPEEDS[$speed];
        } else {
            throw new ConfigError('Choose a Policy Speed.');
        }
        $this->apiBaseUrl = (string) ($config['api_base_url'] ?? '');
        $this->decimals = $config['decimals'] ?? null;
    }

    /** Tests only: a fixed clock and no real waits. */
    public function useClock(\Closure $clock, ?\Closure $sleeper = null): void
    {
        $this->clock = $clock;
        $this->sleeper = $sleeper;
        $this->apis = [];
    }

    public function confirmations(): int
    {
        return $this->minConfirmations;
    }

    // ------------------------------------------------------------------
    // Small helpers
    // ------------------------------------------------------------------

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    private function network(): string
    {
        return $this->testMode ? 'test' : 'main';
    }

    private function xpubFingerprint(): string
    {
        return substr(hash('sha256', $this->key), 0, 16);
    }

    public function store(): Store
    {
        return $this->store ??= new Store($this->host);
    }

    private function api(): Api
    {
        return $this->apiFor($this->network());
    }

    /**
     * One API client for each network, so that every row is checked on its own chain.
     */
    private function apiFor(?string $network): Api
    {
        $network = $network === 'test' ? 'test' : 'main';
        if (!isset($this->apis[$network])) {
            $api = new Api($this->host, $network, $this->apiBaseUrl);
            if ($this->clock !== null) {
                $api->useClock($this->clock);
                if ($this->sleeper !== null) {
                    $api->useSleeper($this->sleeper);
                }
            }
            $this->apis[$network] = $api;
        }

        return $this->apis[$network];
    }

    private function log(string $level, string $message, string ...$args): void
    {
        try {
            $this->host->log($level, vsprintf($message, $args));
        } catch (\Throwable) {
            // A failed log write is ignored.
        }
    }

    private static function bsv(?int $sats): ?string
    {
        return $sats === null ? null : number_format($sats / self::SATOSHIS_PER_BSV, 8, '.', '');
    }

    /** A fiat amount with the decimals of its currency, 2 for a currency that is not known. */
    private function moneyFormat(float $amount, ?string $currency): string
    {
        $digits = 2;
        if ($this->decimals !== null && $currency !== null && $currency !== '') {
            try {
                $digits = max(0, min(8, (int) ($this->decimals)($currency)));
            } catch (\Throwable) {
                $digits = 2;
            }
        }

        return number_format($amount, $digits, '.', '');
    }

    private function orderLockName(int $orderId): string
    {
        return 'ord:' . $orderId;
    }

    /** The order of a row, as the platform sees it now. */
    private function order(int $orderId): ?array
    {
        try {
            return $this->platform->order($orderId);
        } catch (\Throwable $e) {
            $this->log('warning', 'Bitcoin SV (BSV): could not read order #%s: %s', (string) $orderId, $e->getMessage());

            return null;
        }
    }

    private static function payable(?array $order): bool
    {
        return $order !== null && ($order['state'] ?? '') === 'payable';
    }

    /** Tells the platform. Never throws. */
    private function event(array $row, string $event, string $text): bool
    {
        try {
            return $this->platform->event((int) $row['order_id'], $event, $text);
        } catch (\Throwable $e) {
            $this->log('warning', 'Bitcoin SV (BSV): could not update order #%s: %s', (string) $row['order_id'], $e->getMessage());

            return false;
        }
    }

    private function note(array $row, string $text): bool
    {
        return $this->event($row, 'note', $text);
    }

    // ------------------------------------------------------------------
    // Payment page
    // ------------------------------------------------------------------

    /**
     * The view of the payment page of an order: issues the address and sets the price when needed.
     */
    public function pageView(int $orderId): array
    {
        $this->store()->ensureSchema();
        $order = $this->order($orderId);
        $existing = $this->store()->findInvoiceRow($orderId, $this->network());
        if (!self::payable($order)) {
            if ($existing !== null) {
                return $this->viewForBrowser($this->viewFromStored($existing, $order));
            }

            return $this->plainView('closed', ($order['state'] ?? '') === 'paid' ? 'closed_paid' : 'closed_other');
        }
        if ((float) $order['total'] <= 0) {
            return $this->plainView('unavailable', 'zero_total');
        }

        $row = $existing ?? $this->issueAddress($orderId);
        if ($row === null) {
            return $this->plainView('not_ready', 'not_ready_chain');
        }

        $view = $this->checkRow($row, 'page');
        $row = $this->store()->findInvoiceRowById((int) $row['id']) ?? $row;
        if ($row['state'] === 'open') {
            $locked = $this->store()->lock($this->orderLockName($orderId), 0);
            if ($locked) {
                try {
                    if (count($this->store()->listOutputs((int) $row['id'])) === 0) {
                        $order = $this->order($orderId);
                        if (self::payable($order)) {
                            $before = $row['quote_at'] ?? null;
                            $row = $this->ensureQuote($row, $order, true);
                            if (($row['quote_at'] ?? null) !== $before) {
                                $view = $this->viewFromStored($row, $order, ['_history_ok' => true]);
                            }
                        }
                    }
                } finally {
                    $this->store()->unlock($this->orderLockName($orderId));
                }
            }
        }

        return $this->viewForBrowser($view);
    }

    /**
     * The state of one order for the script of the payment page. Reads and checks the chain within the usual limits.
     *
     * @return array the page view, or ['stale' => true] when the order has no payment row on this network
     */
    public function pollView(int $orderId, string $action): array
    {
        $this->store()->ensureSchema();
        $row = $orderId > 0 ? $this->store()->findInvoiceRow($orderId, $this->network()) : null;
        if ($row === null) {
            return ['stale' => true];
        }
        $mode = $action === 'requote' ? 'requote' : 'poll';
        if ($action === 'requote' && !$this->requoteDue($row)) {
            // A new price is only possible for an open row without a payment, after the old one expired.
            return $this->viewForBrowser($this->viewFromStored($row));
        }
        $startedAt = $this->now();
        $view = $this->checkRow($row, $mode);
        if ($action === 'requote') {
            $view = $this->requoteIfAllowed($row, $view, $startedAt);
        }

        return $this->viewForBrowser($view);
    }

    /** Internal keys (they start with an underscore) never leave the server. */
    private function viewForBrowser(array $view): array
    {
        foreach (array_keys($view) as $k) {
            if (is_string($k) && str_starts_with($k, '_')) {
                unset($view[$k]);
            }
        }

        return $view;
    }

    private function plainView(string $state, string $msg): array
    {
        return [
            'v' => 1, 'state' => $state, 'delayed' => false, 'now' => $this->now(), 'deadline' => null,
            'address' => null, 'currency' => null, 'fiat_total' => null, 'rate' => null, 'rate_currency' => null, 'quote_bsv' => null,
            'received_bsv' => '0.00000000', 'due_bsv' => null, 'uri' => null, 'qr' => null, 'qr_address' => null,
            'confirmations' => $this->minConfirmations, 'msg' => $msg,
            'retry_in' => $state === 'not_ready' ? 60 : 0, 'can_requote' => false, 'refreshes' => false,
            'dropped' => false, 'txid' => null, 'outcome' => null,
        ];
    }

    // ------------------------------------------------------------------
    // Address issue, baseline, quote
    // ------------------------------------------------------------------

    private function issueAddress(int $orderId): ?array
    {
        $store = $this->store();
        $network = $this->network();
        $row = $store->findInvoiceRow($orderId, $network);
        if ($row !== null) {
            return $row;
        }

        $fp = $this->xpubFingerprint();
        $lockName = 'alloc:' . $fp;
        if (!$store->lock($lockName, 10)) {
            return null;
        }

        try {
            $row = $store->findInvoiceRow($orderId, $network);
            if ($row !== null) {
                return $row;
            }

            $max = $store->maxIndex($fp);
            try {
                $index = $this->firstUnusedIndex($fp, $max === null ? 0 : $max + 1);
            } catch (TemporaryError) {
                // The history of the next address cannot be read. No address is shown and the page waits.
                return null;
            }

            $address = Keys::deriveAddressFromXpub($this->key, 0, $index, $this->testMode);
            $stamp = date('Y-m-d H:i:s');
            try {
                $id = $store->insertInvoiceRow([
                    'order_id' => $orderId,
                    'network' => $network,
                    'xpub_fp' => $fp,
                    'addr_index' => $index,
                    'address' => $address,
                    'state' => 'new',
                    'next_check_at' => 0,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ]);
            } catch (\Throwable $e) {
                $existing = $store->findInvoiceRow($orderId, $network);
                if ($existing !== null) {
                    return $existing;
                }
                throw $e;
            }

            return $store->findInvoiceRowById($id);
        } finally {
            $store->unlock($lockName);
        }
    }

    /**
     * The first index from $start on whose address has no transaction at all. Used addresses are
     * skipped and never shown. At most 30 addresses are read in one call of this method, and the
     * place reached is kept, so a wallet with many used addresses is passed over a few calls.
     *
     * @throws TemporaryError when a history cannot be read in full
     */
    private function firstUnusedIndex(string $fp, int $start): int
    {
        $api = $this->api();
        $progressKey = 'bsv_gateway.next.' . $this->network() . '.' . $fp;
        $saved = $api->cacheGet($progressKey);
        if (is_numeric($saved) && (int) $saved > $start) {
            $start = (int) $saved;
        }
        $index = $start;
        for ($chunk = 0; $chunk < 3; $chunk++) {
            $addresses = [];
            for ($i = 0; $i < 10 && $index + $i <= Keys::MAX_INDEX; $i++) {
                $addresses[$index + $i] = Keys::deriveAddressFromXpub($this->key, 0, $index + $i, $this->testMode);
            }
            if ($addresses === []) {
                break;
            }
            $hist = $api->historyAll(array_values($addresses));
            foreach ($addresses as $at => $address) {
                $h = $hist[$address] ?? null;
                if ($h === null || empty($h['ok']) || !($h['complete'] ?? true)) {
                    throw new TemporaryError('The chain data provider returned no complete history for the address.');
                }
                if ($h['unconfirmed'] === [] && $h['confirmed'] === []) {
                    $this->scanned[$address] = $h;

                    return $at;
                }
                $index = $at + 1;
            }
            $api->cachePut($progressKey, $index, 30 * 86400);
        }
        if ($index > Keys::MAX_INDEX) {
            throw new ConfigError('The address range of this xpub is used up. Use a new xpub.');
        }

        throw new TemporaryError('Many addresses of this xpub are already used. The search goes on at the next try.');
    }

    /**
     * Records the chain height and the transactions already at the address.
     * The address is shown to nobody before this succeeds.
     *
     * @throws TemporaryError
     */
    private function ensureBaseline(array $row): array
    {
        $api = $this->apiFor((string) $row['network']);
        $address = (string) $row['address'];
        $hist = $this->scanned[$address] ?? null;
        unset($this->scanned[$address]);
        $hist ??= $api->historyAll([$address])[$address] ?? null;
        if ($hist === null || empty($hist['ok']) || !($hist['complete'] ?? true)) {
            // A provider that cannot see the mempool cannot set the baseline.
            throw new TemporaryError('The chain data provider returned no complete history for the address.');
        }
        $tip = $api->tipHeight();
        $txids = array_values(array_unique(array_merge($hist['unconfirmed'], array_map('strval', array_keys($hist['confirmed'])))));
        $now = $this->now();
        $this->store()->updateInvoiceRow((int) $row['id'], [
            'baseline_txids' => json_encode(array_slice($txids, 0, 1000)),
            'issued_height' => $tip,
            'issued_at' => $now,
            'last_check_ok_at' => $now,
            'next_check_at' => $now + self::RECHECK_ACTIVE,
            'check_errors' => 0,
            'last_error' => null,
            'state' => 'open',
        ]);

        return $this->store()->findInvoiceRowById((int) $row['id']);
    }

    private function ensureQuote(array $row, array $order, bool $allowRequote): array
    {
        $store = $this->store();
        $now = $this->now();
        $total = (float) $order['total'];
        $currency = strtoupper((string) $order['currency']);

        $need = $row['quote_sats'] === null;
        if (!$need && $allowRequote && count($store->listOutputs((int) $row['id'])) === 0) {
            $settled = (int) $row['quote_at'] + self::QUOTE_TTL;
            $need = ($now > $settled && (int) ($row['last_check_ok_at'] ?? 0) > $settled)
                || $currency !== (string) $row['quote_currency']
                || abs((float) $row['quote_fiat'] - $total) >= 0.005;
        }
        if (!$need) {
            return $row;
        }

        $quoted = $this->api()->rateQuote($currency);
        if ($quoted === null) {
            return $row;
        }
        $rate = $quoted['rate'];
        $hadQuote = $row['quote_sats'] !== null;

        $store->updateInvoiceRow((int) $row['id'], [
            'quote_sats' => max(1, (int) ceil($total / $rate * self::SATOSHIS_PER_BSV - 1e-6)),
            'quote_fiat' => number_format(round($total, 2), 2, '.', ''),
            'quote_currency' => $currency,
            'quote_rate' => rtrim(rtrim(number_format($rate, 10, '.', ''), '0'), '.'),
            'quote_source' => $quoted['source'],
            'quote_at' => $now,
            'dropped_at' => null,
        ]);
        $row = $store->findInvoiceRowById((int) $row['id']);
        if ($hadQuote) {
            // An order that was marked expired waits for payment again.
            $this->event($row, 'requoted', '');
        }

        return $row;
    }

    // ------------------------------------------------------------------
    // Checks
    // ------------------------------------------------------------------

    /**
     * Checks one order row under its lock. Returns the status view.
     * Modes: page, poll, requote, admin.
     */
    private function checkRow(array $row, string $mode): array
    {
        $store = $this->store();
        $lock = $this->orderLockName((int) $row['order_id']);
        if (!$store->lock($lock, 0)) {
            $fresh = $store->findInvoiceRowById((int) $row['id']) ?? $row;

            return $this->viewFromStored($fresh, null, ['retry_in' => 5]);
        }

        try {
            return $this->checkLocked($row, $mode);
        } finally {
            $store->unlock($lock);
        }
    }

    private function shouldCall(array $row, string $mode, int $now): bool
    {
        $last = (int) ($row['last_check_ok_at'] ?? 0);
        $errors = (int) $row['check_errors'];
        $due = $now >= (int) $row['next_check_at'];

        return match ($mode) {
            'page' => $errors === 0 ? $now - $last >= self::PAGE_RECHECK_MIN_AGE : $due,
            'poll' => $due,
            'requote' => $now - $last >= self::ACTION_RECHECK_MIN_AGE && ($errors === 0 || $due),
            default => true,
        };
    }

    private function checkLocked(array $row, string $mode): array
    {
        $store = $this->store();
        $now = $this->now();
        $row = $store->findInvoiceRowById((int) $row['id']) ?? $row;
        $order = $this->order((int) $row['order_id']);
        $state = (string) $row['state'];

        $payable = self::payable($order);
        if ($state === 'closed' && $payable && $this->presentOutputs((int) $row['id']) === []) {
            // The order can be paid again: open the row and start watching it.
            $store->updateInvoiceRow((int) $row['id'], ['state' => 'open', 'watch_until' => null, 'next_check_at' => 0]);
            $row = $store->findInvoiceRowById((int) $row['id']);
            $state = 'open';
        }
        if ($state === 'paid' || $state === 'closed') {
            return $this->viewFromStored($row, $order);
        }
        if ($state === 'review') {
            if (in_array($mode, ['admin', 'page'], true) && $payable && empty($row['outcome'])) {
                // The merchant set the order back to waiting for payment: the payments are judged again.
                $store->updateInvoiceRow((int) $row['id'], ['state' => 'open']);
                $row = $store->findInvoiceRowById((int) $row['id']);
            } else {
                return $this->viewFromStored($row, $order);
            }
        }
        if (!$payable) {
            $row = $this->refreshThenClose($row, $order, $mode);

            return $this->viewFromStored($row, $order);
        }
        if ($state === 'expired') {
            $store->updateInvoiceRow((int) $row['id'], ['state' => 'open']);
            $row = $store->findInvoiceRowById((int) $row['id']);
        }

        $flags = ['mode' => $mode, 'checked' => false, 'resolved' => null, 'delayed' => false, 'history_ok' => false];

        if ($row['state'] === 'new') {
            if ((int) $row['check_errors'] > 0 && $now < (int) $row['next_check_at'] && $mode !== 'admin') {
                return $this->notReadyView($row, 'not_ready_chain');
            }
            try {
                $row = $this->ensureBaseline($row);
                $flags['history_ok'] = true;
                $flags['baseline'] = true;
            } catch (TemporaryError $e) {
                $row = $this->noteTemporary($row, $e);

                return $this->notReadyView($row, 'not_ready_chain');
            }
        } elseif ($this->shouldCall($row, $mode, $now)) {
            try {
                $address = (string) $row['address'];
                $hist = $this->apiFor((string) $row['network'])->historyAll([$address])[$address] ?? null;
                if ($hist === null || empty($hist['ok'])) {
                    throw new TemporaryError('The chain data provider returned no history for the address.');
                }
                [$row, $resolved] = $this->processHistory($row, $hist, null);
                $complete = (bool) ($hist['complete'] ?? true);
                if (!$complete) {
                    // Only a confirmed-only provider answered: show the delay and ask again later.
                    $row = $this->noteTemporary($row, new TemporaryError('Only a provider that sees confirmed payments answered.'));
                    $flags['delayed'] = true;
                }
                // An incomplete answer keeps the wait that noteTemporary() set.
                $flags['checked'] = $complete;
                $flags['resolved'] = $resolved;
                $flags['history_ok'] = $resolved;
            } catch (TemporaryError $e) {
                $row = $this->noteTemporary($row, $e);
                $flags['delayed'] = true;
            }
        } elseif ((int) $row['check_errors'] > 0) {
            $flags['delayed'] = true;
        }

        return $this->evaluateAndSettle($row, $order, $flags);
    }

    private function noteTemporary(array $row, TemporaryError $e): array
    {
        $errors = (int) $row['check_errors'] + 1;
        $backoff = min(300, 15 * (2 ** min($errors, 10)));
        $backoff = max($backoff, min(300, $e->getRetryAfter()));
        $this->store()->updateInvoiceRow((int) $row['id'], [
            'check_errors' => $errors,
            'next_check_at' => $this->now() + $backoff,
            'last_error' => substr($e->getMessage(), 0, 255),
        ]);

        return $this->store()->findInvoiceRowById((int) $row['id']);
    }

    /**
     * Applies one successful history reply. $txs is a shared transaction
     * lookup from the batch, or null to fetch what is needed.
     *
     * @return array{0: array, 1: bool} [row, resolved]
     *
     * @throws TemporaryError
     */
    private function processHistory(array $row, array $hist, ?array $txs): array
    {
        $fetch = $this->txidsToFetch($row, $hist);
        if ($fetch !== [] && $txs === null) {
            $txs = $this->apiFor((string) $row['network'])->txDetails($fetch);
        }
        $resolved = $this->applyChainData($row, $hist, $txs ?? []) && ($hist['complete'] ?? true);

        return [$this->store()->findInvoiceRowById((int) $row['id']), $resolved];
    }

    /**
     * @return array<string, ?int> txid => height (null when unconfirmed)
     */
    private function candidates(array $row, array $hist): array
    {
        $baseline = array_flip(self::decodeList($row['baseline_txids'] ?? null));
        $floor = $row['issued_height'] === null ? 0 : (int) $row['issued_height'];
        $out = [];
        foreach ($hist['unconfirmed'] as $txid) {
            if (!isset($baseline[$txid])) {
                $out[$txid] = null;
            }
        }
        foreach ($hist['confirmed'] as $txid => $height) {
            $txid = (string) $txid;
            if (!isset($baseline[$txid]) && (int) $height > $floor) {
                $out[$txid] = (int) $height;
            }
        }

        return $out;
    }

    /**
     * @return list<array>
     */
    private function presentOutputs(int $rowId): array
    {
        return array_values(array_filter(
            $this->store()->listOutputs($rowId),
            static fn (array $o): bool => (int) $o['present'] === 1
        ));
    }

    private static function decodeList(?string $json): array
    {
        $list = $json === null || $json === '' ? [] : json_decode($json, true);

        return is_array($list) ? array_values($list) : [];
    }

    /**
     * Writes presence flags and returns the txids that need a lookup.
     *
     * @return list<string>
     */
    private function txidsToFetch(array $row, array $hist): array
    {
        $store = $this->store();
        $now = $this->now();
        $cand = $this->candidates($row, $hist);
        $known = array_flip(self::decodeList($row['nomatch_txids'] ?? null));
        $changed = [];

        $complete = (bool) ($hist['complete'] ?? true);
        $returned = false;
        $anyGone = false;
        foreach ($store->listOutputs((int) $row['id']) as $o) {
            $txid = (string) $o['txid'];
            $known[$txid] = true;
            $present = array_key_exists($txid, $cand) ? 1 : 0;
            if ($present === 1) {
                $fields = ['present' => 1, 'last_seen_at' => $now, 'missing_since' => null];
                if ((int) $o['present'] === 0) {
                    // The payment is on the chain again: its confirmations are counted again too.
                    $fields['conf6_at'] = null;
                    $returned = true;
                    $this->strayReturned($row, $o);
                }
                $store->updateOutput((int) $o['id'], $fields);
            } elseif (!$complete) {
                // An answer that cannot see the mempool never marks a payment as gone.
                $anyGone = $anyGone || (int) $o['present'] === 0;
                continue;
            } elseif ($o['missing_since'] === null) {
                // One answer without the payment is not enough to drop it.
                $store->updateOutput((int) $o['id'], ['missing_since' => $now]);
            } elseif ((int) $o['present'] === 1 && !empty($o['conf6_at'])) {
                // 6 confirmations were reached: the watch of this payment is over.
                continue;
            } elseif ((int) $o['present'] === 1 && $now - (int) $o['missing_since'] >= self::MISSING_AFTER) {
                if ((string) $row['state'] !== 'paid' && (int) $row['credited'] !== 1) {
                    // A payment that did not settle an order stops counting.
                    $store->updateOutput((int) $o['id'], ['present' => 0]);
                    $anyGone = true;
                    $this->outputDropped($row, $o);
                    continue;
                }
                // The provider that answered no longer lists a payment that settled an order. The providers are
                // asked for the transaction itself before it counts as gone.
                $onChain = $this->transactionOnChain($row, $txid, isset($hist['source']) ? (string) $hist['source'] : null);
                if ($onChain === true) {
                    $store->updateOutput((int) $o['id'], ['missing_since' => $now]);
                } elseif ($onChain === false) {
                    $store->updateOutput((int) $o['id'], ['present' => 0]);
                    $anyGone = true;
                    $this->outputGone($row, $txid);
                }
            }
            if ($present === 0 && (int) $o['present'] === 0) {
                $anyGone = true;
            }
            if ($present === 1) {
                $stored = $o['height'] === null ? null : (int) $o['height'];
                if ($stored !== $cand[$txid]) {
                    $changed[$txid] = true;
                }
            }
        }

        if ($returned && !$anyGone && !empty($row['invalid_at'])) {
            $this->clearInvalid($row);
        }

        $confirmed = [];
        $unconfirmed = [];
        foreach ($cand as $txid => $height) {
            if (isset($known[$txid])) {
                continue;
            }
            if ($height === null) {
                $unconfirmed[] = $txid;
            } else {
                $confirmed[$txid] = $height;
            }
        }
        asort($confirmed);
        sort($unconfirmed);
        $list = array_merge(array_map('strval', array_keys($confirmed)), $unconfirmed, array_map('strval', array_keys($changed)));

        return array_slice(array_values(array_unique($list)), 0, self::MAX_NEW_TXIDS_PER_CHECK);
    }

    /**
     * Asks the other providers whether the transaction is still on the chain (mempool or block).
     * Null when no provider could be asked: the payment then stays as it is and is looked at again.
     */
    private function transactionOnChain(array $row, string $txid, ?string $except): ?bool
    {
        try {
            return $this->apiFor((string) $row['network'])->findTransaction($txid, $except);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A recorded output is no longer on the chain. A payment that settled the order flags the order invalid for
     * the merchant. Money that came after the payment only gets a note.
     */
    private function outputGone(array $row, string $txid): void
    {
        if ((string) $row['state'] !== 'paid' && (int) $row['credited'] !== 1) {
            return;
        }
        $outputs = array_values(array_filter(
            $this->store()->listOutputs((int) $row['id']),
            static fn (array $o): bool => (string) $o['txid'] === $txid
        ));
        $counted = array_filter($outputs, static fn (array $o): bool => (int) $o['counted'] === 1);
        if ($outputs !== [] && $counted === []) {
            $sats = array_sum(array_map(static fn (array $o): int => (int) $o['sats'], $outputs));
            $this->note($row, sprintf(
                'Bitcoin SV (BSV) transaction reverted or dropped: %s BSV to %s (tx %s). It came after the payment of this order.',
                self::bsv($sats),
                (string) $row['address'],
                $txid
            ));

            return;
        }
        try {
            $store = $this->store();
            $current = $store->findInvoiceRowById((int) $row['id']) ?? $row;
            if (!empty($current['invalid_at']) && (string) $current['invalid_txid'] === $txid) {
                // Another output of the same transaction was already reported.
                return;
            }
            $store->updateInvoiceRow((int) $row['id'], ['invalid_at' => $this->now(), 'invalid_txid' => $txid]);
            $row = $store->findInvoiceRowById((int) $row['id']) ?? $row;
            $this->log('error', 'Bitcoin SV (BSV) payment for order #%s is invalid: transaction %s is no longer on the chain.', (string) $row['order_id'], $txid);
            $this->event($row, 'invalid', self::invalidMessage($txid));
        } catch (\Throwable $e) {
            $this->log('warning', 'Could not record the invalid BSV payment: %s', $e->getMessage());
        }
    }

    /**
     * Money that came after the payment and was dropped is on the chain again.
     */
    private function strayReturned(array $row, array $o): void
    {
        if ((int) $o['counted'] === 1 || (int) $o['noted'] !== 1) {
            return;
        }
        $this->note($row, sprintf(
            'Bitcoin SV (BSV) transaction %s is on the chain again: %s BSV to %s.',
            (string) $o['txid'],
            self::bsv((int) $o['sats']),
            (string) $row['address']
        ));
    }

    /**
     * The transaction is back after it was marked invalid. The mark goes away.
     */
    private function clearInvalid(array $row): void
    {
        try {
            $txid = (string) ($row['invalid_txid'] ?? '');
            $this->store()->updateInvoiceRow((int) $row['id'], ['invalid_at' => null, 'invalid_txid' => null]);
            $this->log('info', 'Bitcoin SV (BSV) payment for order #%s is on the chain again (transaction %s). The invalid flag is cleared.', (string) $row['order_id'], $txid);
            $this->event($row, 'valid_again', 'Payment valid again: transaction ' . $txid . ' is back on the chain.');
        } catch (\Throwable $e) {
            $this->log('warning', 'Could not clear the invalid BSV payment flag: %s', $e->getMessage());
        }
    }

    private static function invalidMessage(string $txid): string
    {
        return 'Payment invalid: transaction ' . $txid . ' is no longer on the chain. Do not deliver until it is back on the chain.';
    }

    private static function paidOverMessage(int $sats, float $fiat, string $currency): string
    {
        return 'Paid over: ' . $sats . ' satoshis (' . number_format($fiat, 2, '.', '') . ' ' . $currency . ') more than due.';
    }

    /**
     * A payment that was seen and then dropped out of the answers of the data services while the order is unpaid:
     * the order gets a note, and the payment page shows a line about it.
     */
    private function outputDropped(array $row, array $o): void
    {
        try {
            $store = $this->store();
            $store->updateInvoiceRow((int) $row['id'], ['dropped_at' => $this->now()]);
            $row = $store->findInvoiceRowById((int) $row['id']) ?? $row;
            $this->note($row, sprintf(
                'Bitcoin SV (BSV) transaction reverted or dropped: %s BSV to %s (tx %s). Order remains unpaid.',
                self::bsv((int) $o['sats']),
                (string) $row['address'],
                (string) $o['txid']
            ));
        } catch (\Throwable $e) {
            $this->log('warning', 'Could not record the dropped BSV payment: %s', $e->getMessage());
        }
    }

    /**
     * Records new outputs. Returns true when every candidate txid is known.
     */
    private function applyChainData(array $row, array $hist, array $txs): bool
    {
        $store = $this->store();
        $now = $this->now();
        $cand = $this->candidates($row, $hist);
        $outputs = $store->listOutputs((int) $row['id']);
        $byKey = [];
        $knownTx = [];
        foreach ($outputs as $o) {
            $byKey[$o['txid'] . ':' . $o['vout']] = $o;
            $knownTx[(string) $o['txid']] = true;
        }
        $nomatch = self::decodeList($row['nomatch_txids'] ?? null);
        $nomatchSet = array_flip($nomatch);
        $nomatchChanged = false;
        $script = '76a914' . Keys::addressToPubKeyHashHex((string) $row['address']) . '88ac';

        foreach ($txs as $txid => $tx) {
            $txid = strtolower((string) ($tx['txid'] ?? $txid));
            if (!array_key_exists($txid, $cand) || !is_array($tx)) {
                continue;
            }

            $self = false;
            foreach ((array) ($tx['vin'] ?? []) as $in) {
                if (isset($in['txid'], $in['vout']) && isset($byKey[strtolower((string) $in['txid']) . ':' . (int) $in['vout']])) {
                    $self = true;
                    break;
                }
            }
            if ($self) {
                $nomatchSet[$txid] = true;
                $nomatchChanged = true;
                continue;
            }

            $confirmedTx = (int) ($tx['confirmations'] ?? 0) >= 1;
            $height = $confirmedTx ? (int) ($tx['blockheight'] ?? ($cand[$txid] ?? 0)) : null;
            if ($height === 0) {
                $height = $cand[$txid] ?? null;
            }
            $blockTime = $confirmedTx ? (int) ($tx['blocktime'] ?? $tx['time'] ?? 0) : null;
            if ($blockTime === 0) {
                $blockTime = null;
            }

            $matched = false;
            foreach ((array) ($tx['vout'] ?? []) as $idx => $out) {
                $hex = strtolower((string) ($out['scriptPubKey']['hex'] ?? ''));
                $value = $out['value'] ?? 0;
                if ($hex !== $script || !is_numeric($value) || (float) $value <= 0) {
                    continue;
                }
                $matched = true;
                $vout = (int) ($out['n'] ?? $idx);
                $sats = (int) round((float) $value * self::SATOSHIS_PER_BSV);
                $key = $txid . ':' . $vout;
                if (isset($byKey[$key])) {
                    $store->updateOutput((int) $byKey[$key]['id'], ['height' => $height, 'block_time' => $blockTime]);
                    continue;
                }
                $stamp = date('Y-m-d H:i:s');
                $inserted = $store->insertOutput([
                    'bsv_invoice_id' => (int) $row['id'],
                    'txid' => $txid,
                    'vout' => $vout,
                    'sats' => $sats,
                    'first_seen_at' => $now,
                    'prev_check_at' => $row['last_check_ok_at'] === null ? null : (int) $row['last_check_ok_at'],
                    'last_seen_at' => $now,
                    'present' => 1,
                    'height' => $height,
                    'block_time' => $blockTime,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ]);
                if ($inserted) {
                    $byKey[$key] = ['txid' => $txid, 'vout' => $vout];
                } else {
                    $this->log('warning', 'Bitcoin SV (BSV) output %s was already recorded for another order and is not counted again.', $key);
                }
            }
            $knownTx[$txid] = true;
            if (!$matched) {
                $nomatchSet[$txid] = true;
                $nomatchChanged = true;
            }
        }

        if ($nomatchChanged) {
            $list = array_slice(array_map('strval', array_keys($nomatchSet)), -200);
            $store->updateInvoiceRow((int) $row['id'], ['nomatch_txids' => json_encode($list)]);
        }
        if (!empty($hist['more']) && empty($row['last_error'])) {
            $this->log('warning', 'The chain data provider returned more history pages for address %s than were read.', (string) $row['address']);
        }
        foreach (array_keys($cand) as $txid) {
            if (!isset($knownTx[(string) $txid]) && !isset($nomatchSet[(string) $txid])) {
                return false;
            }
        }

        return true;
    }

    // ------------------------------------------------------------------
    // Evaluation, view, settlement
    // ------------------------------------------------------------------

    /**
     * $checkOkAt is the time of the check that just answered in full, or null when there was none.
     *
     * @return array{eval: array, outputs: list<array>, total: float, currency: string, quote: ?array, any_outputs: bool, tip: ?int}
     */
    private function evaluateRow(array $row, array $order, ?int $checkOkAt = null): array
    {
        $now = $this->now();
        $lastCheckOkAt = $row['last_check_ok_at'] === null ? null : (int) $row['last_check_ok_at'];
        if ($checkOkAt !== null) {
            $lastCheckOkAt = max($lastCheckOkAt ?? 0, $checkOkAt);
        }
        $total = (float) $order['total'];
        $currency = strtoupper((string) $order['currency']);
        $allOutputs = $this->store()->listOutputs((int) $row['id']);
        $outputs = array_values(array_filter($allOutputs, static fn (array $o): bool => (int) $o['present'] === 1));
        $quote = $row['quote_sats'] === null ? null : [
            'sats' => (int) $row['quote_sats'],
            'fiat' => (float) $row['quote_fiat'],
            'currency' => (string) $row['quote_currency'],
            'at' => (int) $row['quote_at'],
        ];
        $tip = null;
        if ($this->minConfirmations >= 2 && $outputs !== []) {
            try {
                $tip = $this->apiFor((string) $row['network'])->tipHeight();
            } catch (TemporaryError) {
                // Without the chain height no payment has enough confirmations yet.
            }
        }
        $eval = Rules::evaluate(
            $quote,
            $total,
            $currency,
            array_map(static fn (array $o): array => [
                'txid' => (string) $o['txid'],
                'vout' => (int) $o['vout'],
                'sats' => (int) $o['sats'],
                'first_seen_at' => (int) $o['first_seen_at'],
                'prev_check_at' => $o['prev_check_at'] === null ? null : (int) $o['prev_check_at'],
                'height' => $o['height'] === null ? null : (int) $o['height'],
            ], $outputs),
            $this->minConfirmations,
            $this->tolerancePct,
            $now,
            $tip,
            $lastCheckOkAt
        );

        return [
            'eval' => $eval, 'outputs' => $outputs, 'total' => $total, 'currency' => $currency, 'quote' => $quote,
            'any_outputs' => $allOutputs !== [], 'tip' => $tip,
        ];
    }

    private function evaluateAndSettle(array $row, array $order, array $flags): array
    {
        $store = $this->store();
        $now = $this->now();
        $mode = (string) $flags['mode'];

        if ($row['quote_sats'] === null && $mode !== 'batch') {
            $row = $this->ensureQuote($row, $order, false);
        }
        $checkOkAt = !empty($flags['checked']) && $flags['resolved'] ? $now : null;
        $ev = $this->evaluateRow($row, $order, $checkOkAt);
        $eval = $ev['eval'];
        $receivedBefore = (int) $row['received_sats'];

        $fields = [
            'received_sats' => (int) $eval['received_sats'],
            'confirmed_sats' => (int) $eval['confirmed_sats'],
        ];
        if (!empty($flags['checked'])) {
            if ($flags['resolved']) {
                $fields['last_check_ok_at'] = $now;
                $fields['check_errors'] = 0;
                $fields['last_error'] = null;
                $fields['next_check_at'] = $now + ($eval['state'] === 'seen' ? self::RECHECK_SEEN : self::RECHECK_ACTIVE);
            } else {
                $fields['next_check_at'] = $now + 5;
            }
        }
        $store->updateInvoiceRow((int) $row['id'], $fields);
        $row = $store->findInvoiceRowById((int) $row['id']);

        if (in_array($eval['state'], ['short', 'late'], true) && $row['state'] === 'open') {
            $row = $this->finishUnsettled($row, $ev, (string) $eval['state']);

            return $this->viewFromStored($row, $order, ['_history_ok' => false]);
        }
        if ($eval['state'] === 'seen' && $row['state'] === 'open' && $row['quote_at'] !== null
            && $now > (int) $row['quote_at'] + self::QUOTE_TTL + self::MONITOR) {
            // A full payment in time that did not get its confirmations within the monitoring period.
            $row = $this->finishUnsettled($row, $ev, 'unconfirmed');

            return $this->viewFromStored($row, $order, ['_history_ok' => false]);
        }
        if (!empty($eval['paid']) && $row['state'] === 'open') {
            $row = $this->settle($row, $ev);
            if (in_array($row['state'], ['paid', 'review', 'closed'], true)) {
                return $this->viewFromStored($row, $order, ['_history_ok' => !empty($flags['history_ok'])]);
            }
            $flags['delayed'] = true;
            $ev = $this->evaluateRow($row, $order, $checkOkAt);
        } elseif ($eval['state'] === 'seen' && $row['state'] === 'open' && (int) $eval['received_sats'] !== $receivedBefore) {
            // The full amount reached the address in time: the order waits for the confirmations.
            $this->event($row, 'seen', $this->recordNote($row, $ev));
        } elseif ($mode === 'batch' && $row['state'] === 'open' && $eval['state'] === 'expired' && empty($ev['any_outputs'])) {
            // The invoice expired with no payment and nobody has the payment page open.
            $this->event($row, 'expired', sprintf(
                'Bitcoin SV (BSV) price expired without payment to %s. The address is watched for 24 hours; the customer can open the payment page again for a new price.',
                (string) $row['address']
            ));
        }

        $row = $store->findInvoiceRowById((int) $row['id']);

        return $this->buildView($row, $ev, [
            'delayed' => !empty($flags['delayed']),
            '_history_ok' => !empty($flags['history_ok']),
        ]);
    }

    private function viewFromStored(array $row, ?array $order = null, array $flags = []): array
    {
        if ($order === null) {
            $order = $this->order((int) $row['order_id']);
        }
        $state = (string) $row['state'];
        if (in_array($state, ['paid', 'closed', 'review'], true) || !self::payable($order)) {
            $paid = $state === 'paid' || ($order !== null && ($order['state'] ?? '') === 'paid');
            $view = $this->plainView('closed', $paid ? 'closed_paid' : 'closed_other');
            if ($state === 'paid') {
                $view = $this->plainView('paid', 'paid');
                $view['received_bsv'] = self::bsv((int) $row['received_sats']);
            }
            // outcome: "short" (the invoice expired with a partial payment), "late" (the full amount
            // arrived, part of it after the invoice expired) or "unconfirmed" (a full payment in time that did not get
            // its confirmations within the monitoring period). The order stays unpaid in all three.
            $view['outcome'] = $row['outcome'] ?? null;
            if (!$paid && in_array($view['outcome'], ['short', 'late'], true)) {
                $view['msg'] = 'closed_' . $view['outcome'];
            } elseif (!$paid && $view['outcome'] === 'unconfirmed') {
                $view['msg'] = 'invoice_expired';
            }
            $view['txid'] = $this->firstTxid($row);

            return $view + ['_history_ok' => false];
        }
        if ($state === 'new') {
            return $this->notReadyView($row, 'not_ready_chain');
        }

        return $this->buildView($row, $this->evaluateRow($row, $order), $flags + ['delayed' => (int) $row['check_errors'] > 0]);
    }

    /** The transaction id of the first payment recorded for the row, or null. */
    private function firstTxid(array $row): ?string
    {
        $present = $this->presentOutputs((int) $row['id']);

        return $present === [] ? null : (string) $present[0]['txid'];
    }

    private function notReadyView(array $row, string $msg): array
    {
        $view = $this->plainView('not_ready', $msg);
        $errors = (int) $row['check_errors'];
        if ($errors > 0) {
            $view['retry_in'] = max(20, (int) $row['next_check_at'] - $this->now());
        }

        return $view + ['_history_ok' => false];
    }

    /**
     * @param array{eval: array, outputs: list<array>, total: float, currency: string, quote: ?array} $ev
     */
    private function buildView(array $row, array $ev, array $flags): array
    {
        $eval = $ev['eval'];
        $now = $this->now();
        $state = (string) $eval['state'];
        $hasOutputs = $ev['outputs'] !== [];

        if ($ev['quote'] === null) {
            return $this->notReadyView($row, 'not_ready_rate');
        }
        if (in_array($state, ['short', 'late'], true)) {
            // The row is finished by evaluateAndSettle(). Until then the page shows no address.
            $view = $this->plainView('closed', 'closed_' . $state);
            $view['outcome'] = $state;
            $view['txid'] = $this->firstTxid($row);

            return $view + ['_history_ok' => false];
        }
        if ($state === 'waiting' && !$hasOutputs && empty($eval['quote_valid'])) {
            $state = 'expired';
        }
        $finalizing = false;
        if ($state === 'paid') {
            // The order is marked paid only by settle(); until then the customer sees "finalizing".
            $state = 'seen';
            $finalizing = true;
        }

        $showAddress = in_array($state, ['waiting', 'partial', 'seen'], true);
        $due = $eval['due_sats'];
        if ($state === 'seen' && ($due === null || $due <= 0)) {
            $due = $ev['quote']['sats'];
        }
        $uri = null;
        $qr = null;
        $qrAddress = null;
        if ($showAddress && $due !== null && $due > 0) {
            $uri = 'bitcoin:' . $row['address'] . '?sv&amount=' . number_format($due / self::SATOSHIS_PER_BSV, 8, '.', '');
            $qr = Qr::bits($uri);
            $qrAddress = Qr::bits((string) $row['address']);
        }

        // Same rule as requoteDue(): no new price while any output is recorded, present or not. A new price is
        // possible from the first successful check after the invoice expired.
        $canRequote = $state === 'expired' && !$hasOutputs && empty($ev['any_outputs']) && $ev['quote'] !== null
            && $now > (int) $row['quote_at'] + self::QUOTE_TTL
            && (int) ($row['last_check_ok_at'] ?? 0) > (int) $row['quote_at'] + self::QUOTE_TTL;
        $msg = match ($state) {
            'seen' => $finalizing ? 'finalizing' : 'seen',
            // No new price is ever possible once an output was recorded: the order has expired.
            'expired' => empty($ev['any_outputs']) ? 'expired' : 'invoice_expired',
            default => $state,
        };

        $delayed = !empty($flags['delayed']);
        $retry = match ($state) {
            'waiting', 'partial', 'expired' => 20,
            'seen' => 60,
            'paid' => 0,
            default => 60,
        };
        if ($delayed && $state !== 'paid') {
            $retry = max(self::RECHECK_ACTIVE, (int) $row['next_check_at'] - $now);
        }
        if (isset($flags['retry_in'])) {
            $retry = (int) $flags['retry_in'];
        }

        return [
            'v' => 1,
            'state' => $state,
            'delayed' => $delayed,
            'now' => $now,
            'deadline' => in_array($state, ['waiting', 'partial'], true) ? $eval['deadline'] : null,
            'address' => $showAddress ? (string) $row['address'] : null,
            'currency' => $ev['currency'],
            'fiat_total' => $this->moneyFormat($ev['total'], $ev['currency']),
            'rate' => $showAddress && $row['quote_rate'] !== null ? $this->moneyFormat((float) $row['quote_rate'], (string) $row['quote_currency']) : null,
            'rate_currency' => (string) ($row['quote_currency'] ?? ''),
            'quote_bsv' => $showAddress ? self::bsv($ev['quote']['sats']) : null,
            'received_bsv' => self::bsv((int) $eval['received_sats']),
            'due_bsv' => $showAddress ? self::bsv($due) : null,
            'uri' => $uri,
            'qr' => $qr,
            'qr_address' => $qrAddress,
            'confirmations' => $this->minConfirmations,
            'msg' => $msg,
            'retry_in' => $retry,
            'can_requote' => $canRequote,
            // The price of a waiting row with no output ever recorded is set again when its countdown ends.
            'refreshes' => $state === 'waiting' && empty($ev['any_outputs']),
            'dropped' => !empty($row['dropped_at']) && !$hasOutputs,
            'txid' => $this->firstTxid($row),
            '_history_ok' => !empty($flags['_history_ok']),
        ];
    }

    /** The payment record for the merchant: address, amounts, price and outputs. */
    private function recordNote(array $row, array $ev): string
    {
        $required = $this->minConfirmations;
        $tip = $ev['tip'] ?? null;
        $note = sprintf(
            'Bitcoin SV (BSV) payment to %s. Received %s BSV of %s BSV.',
            $row['address'],
            self::bsv((int) $ev['eval']['received_sats']),
            self::bsv($ev['quote'] === null ? 0 : $ev['quote']['sats'])
        );
        if ($row['quote_rate'] !== null) {
            $note .= sprintf(
                ' Rate: 1 BSV = %s %s (%s, %s).',
                $this->moneyFormat((float) $row['quote_rate'], (string) $row['quote_currency']),
                (string) $row['quote_currency'],
                ($row['quote_source'] ?? null) === 'bananablocks' ? 'BananaBlocks' : 'CoinGecko',
                date('Y-m-d H:i:s', (int) $row['quote_at'])
            );
        }
        $note .= ' Outputs: ';
        $first = true;
        foreach ($ev['outputs'] as $o) {
            if ($o['height'] === null) {
                $state = 'unconfirmed, 0 / ' . $required . ' confirmations';
            } else {
                // The count stops at the confirmations required.
                $count = $tip === null ? 1 : max(1, (int) $tip - (int) $o['height'] + 1);
                $state = 'block ' . $o['height'] . ', ' . min($required, $count) . ' / ' . $required . ' confirmations';
            }
            $entry = ($first ? '' : '; ') . $o['txid'] . ':' . $o['vout'] . ' ' . $o['sats'] . ' sats (' . $state . ')';
            if (strlen($note) + strlen($entry) > 3000) {
                break;
            }
            $note .= $entry;
            $first = false;
        }

        return $note . $this->flagNotes($row);
    }

    /** The lines of the flags that are set on a row, for the end of the record. */
    private function flagNotes(array $row): string
    {
        $out = '';
        if (!empty($row['invalid_at']) && !empty($row['invalid_txid'])) {
            $out .= "\n" . self::invalidMessage((string) $row['invalid_txid']);
        }
        if ((int) ($row['paid_over'] ?? 0) > 0) {
            $out .= "\n" . self::paidOverMessage((int) $row['paid_over'], (float) ($row['paid_over_fiat'] ?? 0), (string) ($row['quote_currency'] ?? ''));
        }

        return $out;
    }

    /** What satoshis are worth in the order currency at the price of the row, 2 decimals. */
    private function fiatValue(array $row, int $sats): float
    {
        $quoted = (int) ($row['quote_sats'] ?? 0);
        if ($quoted <= 0 || $row['quote_fiat'] === null) {
            return 0.0;
        }

        return round($sats / $quoted * (float) $row['quote_fiat'], 2);
    }

    /**
     * The invoice expired and the order is still unpaid: the payments are short ("short"), the full amount arrived
     * with part of it after the invoice expired ("late"), or a full payment in time did not get its confirmations
     * within the monitoring period ("unconfirmed"). The order gets the matching status and record, and the
     * row stops asking the customer to pay.
     */
    private function finishUnsettled(array $row, array $ev, string $kind): array
    {
        $store = $this->store();
        $received = (int) $ev['eval']['received_sats'];
        $quoted = (int) $ev['quote']['sats'];
        $txid = (string) ($ev['outputs'][0]['txid'] ?? '');
        $store->updateInvoiceRow((int) $row['id'], [
            'state' => 'review',
            'outcome' => $kind,
            'watch_until' => $this->watchEnd($row),
            'next_check_at' => $this->now() + self::WATCH_INTERVAL,
        ]);
        $row = $store->findInvoiceRowById((int) $row['id']);
        if ($kind === 'unconfirmed') {
            $text = self::INVALID_TEXT . "\n" . $this->recordNote($row, $ev);
            $this->log('warning', 'Bitcoin SV (BSV) order #%s has payments that failed to confirm on time.', (string) $row['order_id']);
        } elseif ($kind === 'late') {
            $text = self::LATE_TEXT . "\n" . $this->recordNote($row, $ev);
        } else {
            $text = sprintf(
                'Bitcoin SV (BSV) underpayment: received %s BSV of %s BSV expected to %s (tx %s). The order remains unpaid. Settle it with the customer.',
                self::bsv($received),
                self::bsv($quoted),
                (string) $row['address'],
                $txid
            );
        }
        $this->event($row, $kind, $text);

        return $row;
    }

    /** The end of the monitoring of an address: 24 hours after the invoice expired, and at least a few more passes. */
    private function watchEnd(array $row): int
    {
        $base = $row['quote_at'] === null ? $this->now() + self::MONITOR : (int) $row['quote_at'] + self::QUOTE_TTL + self::MONITOR;

        return max($base, $this->now() + 2 * self::WATCH_INTERVAL);
    }

    /**
     * Marks the order paid. The order lock is held.
     */
    private function settle(array $row, array $ev): array
    {
        $store = $this->store();
        $fresh = $this->order((int) $row['order_id']);
        if (!self::payable($fresh)) {
            return $this->closeOrReview($row, $fresh);
        }

        // More satoshis than the price asked for: the order is paid as usual and the surplus is noted.
        $over = (int) ($ev['eval']['over_sats'] ?? 0);
        if ($over > 0 && (int) ($row['paid_over'] ?? 0) === 0) {
            $store->updateInvoiceRow((int) $row['id'], ['paid_over' => $over, 'paid_over_fiat' => number_format((float) $ev['eval']['over_fiat'], 2, '.', '')]);
            $row = $store->findInvoiceRowById((int) $row['id']);
        }
        $text = $this->recordNote($row, $ev);
        if (!$this->event($row, $over > 0 ? 'settled_over' : 'settled', $text)) {
            // The next check tries again.
            $this->log('warning', 'Bitcoin SV (BSV) settlement of order #%s failed. The next check tries again.', (string) $row['order_id']);

            return $store->findInvoiceRowById((int) $row['id']) ?? $row;
        }

        $store->updateInvoiceRow((int) $row['id'], [
            'credited' => 1,
            'state' => 'paid',
            'paid_at' => $this->now(),
            'watch_until' => $this->watchEnd($row),
            'next_check_at' => $this->now() + self::WATCH_INTERVAL,
        ]);
        $counted = array_flip((array) ($ev['eval']['counted'] ?? []));
        foreach ($ev['outputs'] as $o) {
            if (isset($counted[$o['txid'] . ':' . $o['vout']])) {
                $store->updateOutput((int) $o['id'], ['counted' => 1]);
            }
        }
        $this->log('info', 'Bitcoin SV (BSV) payment settled order #%s', (string) $row['order_id']);
        if ($over > 0) {
            $this->log('info', 'Bitcoin SV (BSV) payment for order #%s was over the amount due: %s', (string) $row['order_id'], self::paidOverMessage($over, (float) $ev['eval']['over_fiat'], (string) $ev['currency']));
        }
        // Money that arrived but was not part of the payment (late, or not confirmed enough) gets a note.
        $after = $this->order((int) $row['order_id']);
        $paidRow = $store->findInvoiceRowById((int) $row['id']) ?? $row;
        foreach ($store->listOutputs((int) $row['id']) as $o) {
            if ((int) $o['present'] === 1 && !isset($counted[$o['txid'] . ':' . $o['vout']])) {
                $this->recordStray($paidRow, $o, $after);
            }
        }

        return $store->findInvoiceRowById((int) $row['id']);
    }

    /**
     * Money that came in after the order was paid or closed: one note for each output.
     */
    private function recordStray(array $row, array $o, ?array $order): void
    {
        if ((int) $o['noted'] === 1 || (int) $o['counted'] === 1) {
            return;
        }
        $txid = (string) $o['txid'];
        $amount = self::bsv((int) $o['sats']) . ' BSV to ' . (string) $row['address'] . ' (tx ' . $txid . ', '
            . ($o['height'] === null ? 'unconfirmed' : 'block ' . $o['height']) . ')';
        $state = $order === null ? 'deleted' : (string) $order['state'];
        $paidByGateway = (string) $row['state'] === 'paid' || (int) $row['credited'] === 1;
        if ($state === 'paid' && !$paidByGateway) {
            $text = 'Bitcoin SV (BSV) payment of ' . $amount . ' arrived after the order was marked paid by hand. Check whether the customer also paid another way.';
        } elseif ($state === 'paid') {
            $text = 'Another Bitcoin SV (BSV) payment arrived after this order was paid: ' . $amount . '. It was not added to the order. Send it back from your wallet if the customer asks.';
        } else {
            $outcome = $row['outcome'] ?? null;
            if ($state === 'payable' && in_array($outcome, ['short', 'late'], true)) {
                // A payment after the invoice expired on an order that closed short or late.
                $text = ($outcome === 'late' ? self::LATE_TEXT : self::PARTIAL_TEXT) . ' Payment: ' . $amount . '.';
            } else {
                $status = $order === null ? 'deleted' : (string) ($order['status'] ?? $state);
                $text = 'Bitcoin SV (BSV) payment of ' . $amount . ' arrived while the order is "' . $status . '". It was not marked paid; please review.';
            }
        }
        if ($this->note($row, $text)) {
            $this->store()->updateOutput((int) $o['id'], ['noted' => 1]);
        }
    }

    /**
     * The order cannot be paid with this payment method any more. One last chain check
     * finds money that arrived before the order was closed, then the row is
     * closed (nothing received) or sent to review (money received).
     */
    private function refreshThenClose(array $row, ?array $order, string $mode): array
    {
        if ($row['state'] === 'open' && $this->shouldCall($row, $mode, $this->now())) {
            try {
                $address = (string) $row['address'];
                $hist = $this->apiFor((string) $row['network'])->historyAll([$address])[$address] ?? null;
                if ($hist === null || empty($hist['ok'])) {
                    throw new TemporaryError('The chain data provider returned no history for the address.');
                }
                [$row] = $this->processHistory($row, $hist, null);
                if (!($hist['complete'] ?? true)) {
                    // A confirmed-only answer can add a payment but cannot show there is none.
                    return $this->noteTemporary($row, new TemporaryError('Only a provider that sees confirmed payments answered.'));
                }
            } catch (TemporaryError $e) {
                return $this->noteTemporary($row, $e);
            }
        } elseif ($row['state'] === 'open') {
            return $row;
        }

        return $this->closeOrReview($row, $order);
    }

    /**
     * The order cannot be paid with this payment method any more.
     */
    private function closeOrReview(array $row, ?array $order): array
    {
        $store = $this->store();
        $present = $this->presentOutputs((int) $row['id']);
        if ($present === []) {
            if ($row['state'] !== 'closed') {
                $store->updateInvoiceRow((int) $row['id'], [
                    'state' => 'closed',
                    'watch_until' => $this->watchEnd($row),
                    'next_check_at' => $this->now() + self::WATCH_INTERVAL,
                ]);
            }

            return $store->findInvoiceRowById((int) $row['id']);
        }
        if ($row['state'] === 'paid') {
            return $row;
        }

        $store->updateInvoiceRow((int) $row['id'], ['state' => 'review']);
        $row = $store->findInvoiceRowById((int) $row['id']);
        foreach ($present as $o) {
            try {
                $this->recordStray($row, $o, $order);
            } catch (\Throwable $e) {
                $this->log('warning', 'Could not write the BSV payment record: %s', $e->getMessage());
            }
        }

        return $row;
    }

    private function requoteDue(array $row): bool
    {
        $row = $this->store()->findInvoiceRowById((int) $row['id']) ?? $row;

        return $row['state'] === 'open'
            && $row['quote_at'] !== null
            && $this->now() > (int) $row['quote_at'] + self::QUOTE_TTL
            && $this->store()->listOutputs((int) $row['id']) === [];
    }

    /**
     * A new price is set only when the check made for this request answered and found no payment.
     */
    private function requoteIfAllowed(array $row, array $view, int $startedAt): array
    {
        if (empty($view['can_requote'])) {
            return $view;
        }
        $store = $this->store();
        $lock = $this->orderLockName((int) $row['order_id']);
        if (!$store->lock($lock, 0)) {
            return $view;
        }
        try {
            $row = $store->findInvoiceRowById((int) $row['id']) ?? $row;
            $order = $this->order((int) $row['order_id']);
            if (self::payable($order) && $row['state'] === 'open'
                && (int) ($row['last_check_ok_at'] ?? 0) >= $startedAt - self::ACTION_RECHECK_MIN_AGE
                && $store->listOutputs((int) $row['id']) === []) {
                $row = $this->ensureQuote($row, $order, true);

                return $this->viewFromStored($row, $order, ['_history_ok' => true]);
            }
        } finally {
            $store->unlock($lock);
        }

        return $view;
    }

    // ------------------------------------------------------------------
    // Cron batch
    // ------------------------------------------------------------------

    /**
     * Runs one pass over the pending payments. The platform's cron calls it.
     */
    public function runBatch(): void
    {
        $this->store()->ensureSchema();
        $api = $this->api();
        $store = $this->store();
        $now = $this->now();
        if ($api->cacheGet('bsv_gateway.batch') !== null) {
            return;
        }
        $api->cachePut('bsv_gateway.batch', $now, self::BATCH_MIN_INTERVAL);

        $batchLock = 'batch';
        if (!$store->lock($batchLock, 0)) {
            return;
        }

        try {
            $this->expireDormant($now);
            $this->runBatchRows($store->listDueRows($now), false);
            $this->runBatchRows($store->listWatchRows($now), true);
        } finally {
            $store->unlock($batchLock);
        }
    }

    /**
     * Checks rows in groups of 20 addresses, one group per network.
     * Watched rows are paid or closed rows that are still checked for money that arrives late.
     *
     * @param list<array> $rows
     */
    private function runBatchRows(array $rows, bool $watch): void
    {
        $store = $this->store();
        $byNetwork = [];
        foreach ($rows as $row) {
            $byNetwork[(string) $row['network']][] = $row;
        }

        foreach ($byNetwork as $network => $networkRows) {
            $api = $this->apiFor((string) $network);
            foreach (array_chunk($networkRows, self::BATCH_CHUNK) as $chunk) {
                $locked = [];
                $work = [];
                try {
                    foreach ($chunk as $row) {
                        $name = $this->orderLockName((int) $row['order_id']);
                        if (!$store->lock($name, 0)) {
                            continue;
                        }
                        $locked[] = $name;
                        $row = $store->findInvoiceRowById((int) $row['id']);
                        if ($row === null) {
                            continue;
                        }
                        $order = $this->order((int) $row['order_id']);
                        if ($watch) {
                            if (in_array($row['state'], ['paid', 'closed'], true) || ($row['state'] === 'review' && !empty($row['outcome']))) {
                                $work[(string) $row['address']] = [$row, $order];
                            }
                            continue;
                        }
                        if ($row['state'] !== 'open') {
                            continue;
                        }
                        if (!self::payable($order)) {
                            $this->refreshThenClose($row, $order, 'admin');
                            continue;
                        }
                        $work[(string) $row['address']] = [$row, $order];
                    }
                    if ($work === []) {
                        continue;
                    }

                    try {
                        $histories = $api->historyAll(array_keys($work));
                    } catch (TemporaryError $e) {
                        foreach ($work as [$row]) {
                            $this->noteTemporary($row, $e);
                        }
                        $this->logNoProvider($api);
                        break;
                    }

                    $ready = [];
                    $merged = [];
                    foreach ($work as $address => [$row, $order]) {
                        $h = $histories[$address] ?? null;
                        if ($h === null || empty($h['ok'])) {
                            $this->noteTemporary($row, new TemporaryError('The chain data provider returned no history for the address.'));
                            continue;
                        }
                        $fetch = $this->txidsToFetch($row, $h);
                        $ready[$address] = [$row, $order, $h];
                        foreach ($fetch as $txid) {
                            $merged[$txid] = true;
                        }
                    }

                    $txs = [];
                    if ($merged !== []) {
                        try {
                            $txs = $api->txDetails(array_slice(array_map('strval', array_keys($merged)), 0, self::MAX_NEW_TXIDS_PER_CHECK));
                        } catch (TemporaryError $e) {
                            foreach ($ready as [$row]) {
                                $this->noteTemporary($row, $e);
                            }
                            break;
                        }
                    }

                    foreach ($ready as [$row, $order, $h]) {
                        $before = count($store->listOutputs((int) $row['id']));
                        $resolved = $this->applyChainData($row, $h, $txs) && ($h['complete'] ?? true);
                        $row = $store->findInvoiceRowById((int) $row['id']);
                        if ($watch) {
                            $this->afterWatch($row, $order, $before);
                            continue;
                        }
                        $delayed = !($h['complete'] ?? true);
                        if ($delayed) {
                            $row = $this->noteTemporary($row, new TemporaryError('Only a provider that sees confirmed payments answered.'));
                        }
                        // An incomplete answer keeps the wait that noteTemporary() set.
                        $this->evaluateAndSettle($row, $order, [
                            'mode' => 'batch', 'checked' => !$delayed, 'resolved' => $resolved,
                            'delayed' => $delayed, 'history_ok' => $resolved,
                        ]);
                    }
                } finally {
                    foreach ($locked as $name) {
                        $store->unlock($name);
                    }
                }
            }
        }
    }

    /**
     * One error line an hour in the log when no chain data provider answered a cron pass.
     */
    private function logNoProvider(Api $api): void
    {
        $key = 'bsv_gateway.noprovider';
        if ($api->cacheGet($key) !== null) {
            return;
        }
        $api->cachePut($key, 1, 3600);
        $this->log('error', 'Bitcoin SV (BSV): no chain data provider answered. Pending payments are checked again on the next cron run.');
    }

    /**
     * A paid or closed row was checked again. New money gets a note of its own.
     */
    private function afterWatch(array $row, ?array $order, int $outputsBefore): void
    {
        $store = $this->store();
        $now = $this->now();
        $store->updateInvoiceRow((int) $row['id'], [
            'next_check_at' => $now + self::WATCH_INTERVAL,
            'last_check_ok_at' => $now,
            'check_errors' => 0,
            'last_error' => null,
        ]);
        $waiting = $row['state'] === 'paid' && $this->trackConfirmations($row);
        $this->recordNewOutputs($row, $order, $outputsBefore);
        $fresh = $store->findInvoiceRowById((int) $row['id']) ?? $row;
        if ($waiting) {
            // Payments of a paid order are read until each has 6 confirmations.
            $store->updateInvoiceRow((int) $row['id'], ['watch_until' => max((int) ($fresh['watch_until'] ?? 0), $now + 2 * self::WATCH_INTERVAL)]);
        }
    }

    private function recordNewOutputs(array $row, ?array $order, int $outputsBefore): void
    {
        $store = $this->store();
        $all = $store->listOutputs((int) $row['id']);
        if (count($all) <= $outputsBefore) {
            return;
        }

        $present = $this->presentOutputs((int) $row['id']);
        if ($row['state'] === 'closed' && $outputsBefore === 0 && self::payable($order)) {
            // Money arrived and the order can be paid again: the normal checks take over.
            $store->updateInvoiceRow((int) $row['id'], ['state' => 'open', 'watch_until' => null, 'next_check_at' => 0]);

            return;
        }

        $received = array_sum(array_map(static fn (array $o): int => (int) $o['sats'], $present));
        $store->updateInvoiceRow((int) $row['id'], [
            'received_sats' => $received,
            'state' => $row['state'] === 'paid' ? 'paid' : 'review',
        ]);
        $row = $store->findInvoiceRowById((int) $row['id']);
        if (($row['outcome'] ?? null) === 'short' && $row['state'] === 'review' && self::payable($order) && $row['quote_sats'] !== null) {
            $row = $this->rejudgeShort($row, $order);
        }
        foreach (array_slice($all, $outputsBefore) as $o) {
            if ((int) $o['present'] !== 1) {
                continue;
            }
            try {
                $this->recordStray($row, $o, $order);
            } catch (\Throwable $e) {
                $this->log('warning', 'Could not write the BSV payment record: %s', $e->getMessage());
            }
        }
    }

    /**
     * New money reached a row that closed short: all its payments are judged again. When they now reach the amount,
     * the row is recorded as paid late. The order is never paid by this.
     */
    private function rejudgeShort(array $row, array $order): array
    {
        $ev = $this->evaluateRow($row, $order);
        $received = (int) $ev['eval']['received_sats'];
        $minAccept = $ev['eval']['min_accept'] ?? null;
        if ($minAccept === null || $received < (int) $minAccept) {
            return $row;
        }
        $store = $this->store();
        $store->updateInvoiceRow((int) $row['id'], ['outcome' => 'late']);
        $row = $store->findInvoiceRowById((int) $row['id']);
        $this->event($row, 'late', self::LATE_TEXT . "\n" . $this->recordNote($row, $ev));

        return $row;
    }

    /**
     * Every settling output of a paid order is read on each watch pass until it has 6 confirmations.
     * The time of the sixth confirmation is recorded, and the output is not counted again after that.
     *
     * @return bool true while an output still waits for its sixth confirmation
     */
    private function trackConfirmations(array $row): bool
    {
        $store = $this->store();
        $pending = array_values(array_filter(
            $this->presentOutputs((int) $row['id']),
            static fn (array $o): bool => empty($o['conf6_at'])
        ));
        if ($pending === []) {
            return false;
        }
        try {
            $tip = $this->apiFor((string) $row['network'])->tipHeight();
        } catch (TemporaryError) {
            return true;
        }
        $waiting = false;
        foreach ($pending as $o) {
            if ($o['height'] !== null && $tip - (int) $o['height'] + 1 >= self::SETTLED_CONFIRMATIONS) {
                $store->updateOutput((int) $o['id'], ['conf6_at' => $this->now()]);
            } else {
                $waiting = true;
            }
        }

        return $waiting;
    }

    /**
     * An address without any payment is monitored until 24 hours after the invoice expired. Then it is left alone.
     */
    private function expireDormant(int $now): void
    {
        $store = $this->store();
        $cutoff = $now - (self::QUOTE_TTL + self::MONITOR);
        foreach ($store->listStaleOpenRows($cutoff) as $row) {
            if ($this->presentOutputs((int) $row['id']) !== []) {
                continue;
            }
            $store->updateInvoiceRow((int) $row['id'], ['state' => 'expired']);
        }
    }

    // ------------------------------------------------------------------
    // Setup check
    // ------------------------------------------------------------------

    /**
     * The checks of the Test setup button: the key, an optional address of the merchant's wallet, the tables,
     * the chain data providers and the price of each shop currency.
     *
     * @return list<array{name: string, ok: ?bool, message: string, details?: list<string>, marks?: list<array{label: string, ok: bool}>}>
     */
    public function testSetup(string $sampleAddress = ''): array
    {
        $checks = [];
        $add = static function (string $name, ?bool $ok, string $message, array $extra = []) use (&$checks): void {
            $checks[] = ['name' => $name, 'ok' => $ok, 'message' => $message] + $extra;
        };

        $add($this->testMode ? 'tpub' : 'xpub', true, 'Valid for ' . ($this->testMode ? 'the test network' : 'the live network') . '.');

        $sample = trim($sampleAddress);
        if ($sample !== '') {
            $matches = false;
            for ($i = 0; $i < 10 && !$matches; $i++) {
                $matches = $sample === Keys::deriveAddressFromXpub($this->key, 0, $i, $this->testMode);
            }
            if ($matches) {
                $add('Your address', true, 'This address matches your xpub.');
            } else {
                $add('Your address', false, 'This address is not one of m/0/0 to m/0/9 of this xpub. Check that you pasted the account xpub of this wallet.');
            }
        }

        try {
            $this->store()->ensureSchema();
            $add('Tables', true, '');
        } catch (\Throwable $e) {
            // The data lines below still run.
            $add('Tables', false, $e->getMessage());
        }

        $api = $this->api();
        $answered = false;
        $details = [];
        foreach ($api->providers() as $p) {
            if (!$p->supportsNetwork()) {
                continue;
            }
            try {
                $api->probe($p->name());
                $answered = true;
            } catch (TemporaryError $e) {
                $text = $e->getMessage();
                $details[] = str_starts_with($text, $p->label()) ? $text : $p->label() . ': ' . $text;
            } catch (\Throwable) {
                $details[] = $p->label() . ': No answer.';
            }
        }
        $add('Blockchain data', $answered, '', ['details' => $details]);

        try {
            $codes = array_values(array_unique(array_filter(
                array_map(static fn ($c): string => strtoupper(trim((string) $c)), $this->host->currencyCodes()),
                static fn (string $c): bool => $c !== ''
            )));
            $marks = [];
            $details = [];
            $errors = [];
            $quotes = $codes === [] ? [] : $api->freshQuotes($codes, $errors);
            foreach ($codes as $code) {
                $quote = $quotes[$code] ?? null;
                $marks[] = ['label' => $code, 'ok' => $quote !== null];
                if ($quote === null) {
                    $details[] = $code . ': ' . implode(' ', $errors[$code] ?? []);
                }
            }
            $add('Price feed', $details === [] && $marks !== [], '', ['marks' => $marks, 'details' => $details]);
        } catch (\Throwable $e) {
            $add('Price feed', false, $e->getMessage());
        }

        return $checks;
    }
}
