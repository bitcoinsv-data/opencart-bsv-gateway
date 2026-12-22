<?php
/**
 * Loads the Bitcoin SV (BSV) payment engine by BSV Data.
 *
 * @license https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 * SPDX-License-Identifier: Apache-2.0
 */

if (!defined('BITCOINSV_EXTENSION_VERSION')) {
    define('BITCOINSV_EXTENSION_VERSION', '1.0.0');
}

if (!class_exists('BsvData\Gateway\Engine', false)) {
    foreach (['errors', 'host', 'platform', 'keys', 'qr', 'rules', 'providers', 'api', 'store', 'engine', 'opencart'] as $bitcoinsvFile) {
        require_once __DIR__ . '/' . $bitcoinsvFile . '.php';
    }
    unset($bitcoinsvFile);
}
