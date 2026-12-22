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
 * What the engine needs from the server it runs on: MySQL or MariaDB, a cache shared by all PHP workers,
 * named locks, HTTP and a log. One implementation per shop platform.
 */
interface Host
{
    /** The table name with the platform's table prefix. */
    public function table(string $name): string;

    /**
     * Runs one statement. Named parameters (:name) are bound by the host.
     *
     * @param array<string, int|float|string|null> $params
     * @return list<array<string, mixed>> the rows of a SELECT, an empty list otherwise
     */
    public function query(string $sql, array $params = []): array;

    /** The id of the last INSERT. */
    public function lastInsertId(): int;

    /** A named database lock (GET_LOCK). Waits at most $timeout seconds. */
    public function lock(string $name, int $timeout): bool;

    public function unlock(string $name): void;

    /** A cached value, or null when there is none. */
    public function cacheGet(string $key): mixed;

    public function cachePut(string $key, mixed $value, int $ttl): void;

    /**
     * One HTTP request. Never throws: a request that fails returns status 0.
     *
     * @param ?array<mixed> $json body sent as JSON
     * @return array{status: int, body: string, headers: array<string, string>} header names in lower case
     */
    public function http(string $method, string $url, ?array $json, int $timeout, int $maxDuration): array;

    /** Writes one line to the platform's error log. $level is info, warning or error. */
    public function log(string $level, string $message): void;

    /**
     * The currency codes of the shop, upper case, for one price request that covers them all.
     *
     * @return list<string>
     */
    public function currencyCodes(): array;
}
