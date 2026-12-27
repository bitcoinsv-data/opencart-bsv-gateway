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
 * The orders (or invoices) of the shop platform, as the engine sees them.
 */
interface Platform
{
    /**
     * One order, or null when it does not exist (any more).
     *
     * state: "payable" while the order waits for this payment method, "paid" once it is paid (by this
     * engine or by hand), "closed" for anything else (cancelled, refunded, another payment method).
     *
     * @return ?array{total: float, currency: string, state: string, status: string}
     */
    public function order(int $orderId): ?array;

    /**
     * Something happened to the payment of an order. $event is one of:
     * seen, settled, settled_over, expired, requoted, short, late, unconfirmed, invalid, valid_again, note.
     * $text is the record for the merchant. Returns false when the order could not be updated: the engine
     * then tries again on the next check.
     */
    public function event(int $orderId, string $event, string $text): bool;

    /** The last record of an order that contains these words (a transaction id, for example), or null. */
    public function lastRecordWith(int $orderId, string $words): ?string;
}
