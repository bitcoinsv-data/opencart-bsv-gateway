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
 * One chain data provider: where it lives, how it is asked, how its answers are read.
 * The readers return the arrays the gateway already uses, so the payment rules
 * do not know which provider answered.
 */
abstract class Provider
{
    public function __construct(protected string $network)
    {
    }

    abstract public function name(): string;

    abstract public function label(): string;

    /** Base URL without a trailing slash. */
    abstract public function baseUrl(): string;

    /** Whether this provider can be asked on the network of this gateway. */
    public function supportsNetwork(): bool
    {
        return true;
    }

    abstract public function gap(): float;

    abstract public function perSecond(): int;

    public function perMinute(): int
    {
        return 50;
    }

    public function perDay(): int
    {
        return 0;
    }

    /** Seconds to leave this provider alone after a 429. */
    public function coolDown(int $retryAfter, string $body = ''): int
    {
        return max($retryAfter, 30);
    }

    public function isSuccess(int $status): bool
    {
        return $status === 200;
    }

    /** @return array{0: string, 1: string, 2: ?array} method, path, json body */
    abstract public function historyCall(array $addresses): array;

    abstract public function txsCall(array $txids): array;

    abstract public function tipCall(): array;

    /**
     * @param array<string, string> $headers lower case names
     * @return array<string, array{ok: bool, unconfirmed: list<string>, confirmed: array<string, int>, more: bool, complete: bool, source: string}>
     */
    abstract public function readHistory(mixed $data, array $headers, array $addresses): array;

    /** @return array<string, array> txid => transaction in the WhatsOnChain shape */
    abstract public function readTxs(mixed $data, array $txids): array;

    public function readTip(mixed $data): int
    {
        $blocks = is_array($data) ? ($data['blocks'] ?? null) : null;
        if (!is_int($blocks) || $blocks <= 0) {
            $this->fail('did not give the chain height.');
        }

        return $blocks;
    }

    protected function fail(string $what): never
    {
        throw new TemporaryError($this->label() . ' ' . $what);
    }
}

class WhatsOnChain extends Provider
{
    public function name(): string
    {
        return 'whatsonchain';
    }

    public function label(): string
    {
        return 'WhatsOnChain';
    }

    public function baseUrl(): string
    {
        return 'https://api.whatsonchain.com/v1/bsv/' . $this->network;
    }

    public function gap(): float
    {
        return 1.1;
    }

    public function perSecond(): int
    {
        return 1;
    }

    public function historyCall(array $addresses): array
    {
        return ['POST', '/addresses/history/all', ['addresses' => array_values($addresses)]];
    }

    public function txsCall(array $txids): array
    {
        return ['POST', '/txs', ['txids' => array_values($txids)]];
    }

    public function tipCall(): array
    {
        return ['GET', '/chain/info', null];
    }

    public function readHistory(mixed $data, array $headers, array $addresses): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            $this->fail('sent an unexpected history answer.');
        }
        $out = [];
        foreach ($data as $entry) {
            if (!is_array($entry) || !isset($entry['address']) || !is_string($entry['address']) || !in_array($entry['address'], $addresses, true)) {
                continue;
            }
            $unc = $entry['unconfirmed'] ?? null;
            $con = $entry['confirmed'] ?? null;
            $ok = is_array($unc) && is_array($con)
                && is_array($unc['result'] ?? null) && is_array($con['result'] ?? null)
                && ($unc['error'] ?? '') === '' && ($con['error'] ?? '') === '';
            $item = ['ok' => $ok, 'unconfirmed' => [], 'confirmed' => [], 'more' => false, 'complete' => $ok, 'source' => $this->name()];
            if ($ok) {
                foreach ($unc['result'] as $tx) {
                    $txid = is_array($tx) ? strtolower((string) ($tx['tx_hash'] ?? '')) : '';
                    if (preg_match('/^[0-9a-f]{64}$/', $txid) === 1) {
                        $item['unconfirmed'][] = $txid;
                    }
                }
                foreach ($con['result'] as $tx) {
                    $txid = is_array($tx) ? strtolower((string) ($tx['tx_hash'] ?? '')) : '';
                    $height = is_array($tx) ? ($tx['height'] ?? null) : null;
                    if (preg_match('/^[0-9a-f]{64}$/', $txid) === 1 && is_int($height) && $height > 0) {
                        $item['confirmed'][$txid] = $height;
                    }
                }
                $item['more'] = !empty($unc['nextPageToken']) || !empty($con['nextPageToken']);
            }
            $out[$entry['address']] = $item;
        }

        return $out;
    }

    public function readTxs(mixed $data, array $txids): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            $this->fail('sent an unexpected transaction answer.');
        }
        $out = [];
        foreach ($data as $tx) {
            $id = is_array($tx) && !isset($tx['error']) ? strtolower((string) ($tx['txid'] ?? '')) : '';
            if ($id !== '' && in_array($id, $txids, true)) {
                $out[$id] = $tx;
            }
        }

        return $out;
    }
}

/**
 * The GorillaPool mirror of the WhatsOnChain API: same paths, own host, own key header.
 */
class BananaBlocks extends WhatsOnChain
{
    public function name(): string
    {
        return 'bananablocks';
    }

    public function label(): string
    {
        return 'BananaBlocks';
    }

    public function baseUrl(): string
    {
        return 'https://bananablocks.com/api/v1/bsv/main';
    }

    public function supportsNetwork(): bool
    {
        return $this->network === 'main';
    }

    public function gap(): float
    {
        return 1.0;
    }

    public function perSecond(): int
    {
        return 1;
    }

    public function coolDown(int $retryAfter, string $body = ''): int
    {
        // "server busy, retry shortly" asks for the Retry-After wait only. Any other 429 waits at least a minute.
        $data = json_decode($body, true);
        $error = is_array($data) && is_string($data['error'] ?? null) ? strtolower($data['error']) : '';
        if (str_contains($error, 'server busy')) {
            return $retryAfter > 0 ? $retryAfter : 5;
        }

        return max($retryAfter, 60);
    }

    public function readHistory(mixed $data, array $headers, array $addresses): array
    {
        if (strtolower(trim($headers['x-bb-unconfirmed-reliable'] ?? '')) === 'false') {
            $this->fail('says its unconfirmed list is not reliable right now.');
        }

        return parent::readHistory($data, $headers, $addresses);
    }
}

/**
 * Bitails. It does not tell confirmed from unconfirmed, so it is used only to read
 * confirmed payments. Its history answers are marked incomplete.
 */
class Bitails extends Provider
{
    public function name(): string
    {
        return 'bitails';
    }

    public function label(): string
    {
        return 'Bitails';
    }

    public function baseUrl(): string
    {
        return 'https://api.bitails.io';
    }

    public function supportsNetwork(): bool
    {
        return $this->network === 'main';
    }

    public function gap(): float
    {
        return 0.2;
    }

    public function perSecond(): int
    {
        return 5;
    }

    public function perDay(): int
    {
        return 833;
    }

    public function isSuccess(int $status): bool
    {
        return $status === 200 || $status === 201;
    }

    public function historyCall(array $addresses): array
    {
        return ['POST', '/address/history/multi', ['addresses' => array_values($addresses)]];
    }

    public function txsCall(array $txids): array
    {
        return ['POST', '/tx/multi', ['txsIds' => array_values($txids)]];
    }

    public function tipCall(): array
    {
        return ['GET', '/network/info', null];
    }

    public function readHistory(mixed $data, array $headers, array $addresses): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            $this->fail('sent an unexpected history answer.');
        }
        $out = [];
        foreach ($addresses as $address) {
            $out[$address] = ['ok' => true, 'unconfirmed' => [], 'confirmed' => [], 'more' => false, 'complete' => false, 'source' => $this->name()];
        }
        foreach ($data as $row) {
            $address = is_array($row) ? ($row['address'] ?? null) : null;
            $txid = is_array($row) ? strtolower((string) ($row['txid'] ?? '')) : '';
            $height = is_array($row) ? ($row['blockheight'] ?? null) : null;
            if (!is_string($address) || !isset($out[$address]) || preg_match('/^[0-9a-f]{64}$/', $txid) !== 1) {
                continue;
            }
            if (is_int($height) && $height > 0) {
                $out[$address]['confirmed'][$txid] = $height;
            }
        }

        return $out;
    }

    public function readTxs(mixed $data, array $txids): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            $this->fail('sent an unexpected transaction answer.');
        }
        $out = [];
        foreach ($data as $tx) {
            if (!is_array($tx)) {
                continue;
            }
            $id = strtolower((string) ($tx['txid'] ?? ''));
            if ($id === '' || !in_array($id, $txids, true)) {
                continue;
            }
            $mapped = self::mapTx($id, $tx);
            if ($mapped !== null) {
                $out[$id] = $mapped;
            }
        }

        return $out;
    }

    /**
     * One transaction in the WhatsOnChain shape, or null when the answer is cut or not readable.
     * A transaction that is left out stays unknown, so it is asked again on the next check.
     */
    private static function mapTx(string $id, array $tx): ?array
    {
        $outputs = $tx['outputs'] ?? null;
        $inputs = $tx['inputs'] ?? null;
        if (($tx['partialOutputs'] ?? false) === true || ($tx['partialInputs'] ?? false) === true
            || !is_array($outputs) || !array_is_list($outputs) || !is_array($inputs) || !array_is_list($inputs)
            || (is_int($tx['outputsCount'] ?? null) && $tx['outputsCount'] !== count($outputs))
            || (is_int($tx['inputsCount'] ?? null) && $tx['inputsCount'] !== count($inputs))) {
            return null;
        }
        $vout = [];
        foreach ($outputs as $o) {
            if (!is_array($o) || !is_int($o['index'] ?? null) || !is_int($o['satoshis'] ?? null) || $o['satoshis'] < 0
                || !is_string($o['script'] ?? null) || ($o['partialScript'] ?? false) === true) {
                return null;
            }
            $vout[] = [
                'n' => $o['index'],
                'value' => self::satoshisToBsvText($o['satoshis']),
                'scriptPubKey' => ['hex' => $o['script']],
            ];
        }
        $vin = [];
        foreach ($inputs as $i) {
            $src = is_array($i) ? ($i['source'] ?? null) : null;
            if (is_array($src) && isset($src['txid'], $src['index'])) {
                $entry = ['txid' => (string) $src['txid'], 'vout' => $src['index']];
                if (is_int($i['sequence'] ?? null)) {
                    $entry['sequence'] = $i['sequence'];
                }
                $vin[] = $entry;
            }
        }
        // The lock time and the input sequences are passed on only when the answer carries them as numbers.
        $locktime = $tx['locktime'] ?? $tx['lockTime'] ?? null;

        $mapped = [
            'txid' => $id,
            'vout' => $vout,
            'vin' => $vin,
            'confirmations' => $tx['confirmations'] ?? 0,
            'blockheight' => $tx['blockheight'] ?? 0,
            'blocktime' => $tx['blocktime'] ?? 0,
        ];
        if (is_int($locktime)) {
            $mapped['locktime'] = $locktime;
        }

        return $mapped;
    }

    /**
     * Whole satoshis as the 8 decimal text WhatsOnChain sends. Integer maths only.
     */
    public static function satoshisToBsvText(int $sats): string
    {
        return intdiv($sats, 100_000_000) . '.' . str_pad((string) ($sats % 100_000_000), 8, '0', STR_PAD_LEFT);
    }
}
