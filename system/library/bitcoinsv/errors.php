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
 * Temporary failure of a data source (rate limit, server error, timeout).
 */
class TemporaryError extends \RuntimeException
{
    public function __construct(string $message, private int $retryAfter = 0)
    {
        parent::__construct($message);
    }

    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }
}

/**
 * A setting that cannot work (a bad key, an address range used up). The message is for the merchant.
 */
class ConfigError extends \InvalidArgumentException
{
}
