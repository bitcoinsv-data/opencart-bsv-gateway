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
 * All SQL of the engine. Two tables: one row per order and network (its address, price and state),
 * one row per payment output found at that address.
 */
class Store
{
    public const SCHEMA_VERSION = 1;

    private bool $schemaReady = false;

    private const INVOICE_INSERT = [
        'order_id', 'network', 'xpub_fp', 'addr_index', 'address', 'state', 'next_check_at', 'created_at', 'updated_at',
    ];
    private const INVOICE_UPDATE = [
        'state', 'issued_at', 'issued_height', 'baseline_txids', 'nomatch_txids', 'quote_sats', 'quote_fiat',
        'quote_currency', 'quote_rate', 'quote_source', 'quote_at', 'last_check_ok_at', 'next_check_at', 'check_errors',
        'last_error', 'received_sats', 'confirmed_sats', 'credited', 'paid_at', 'watch_until',
        'invalid_at', 'invalid_txid', 'paid_over', 'paid_over_fiat', 'outcome', 'dropped_at',
    ];
    private const OUTPUT_INSERT = [
        'bsv_invoice_id', 'txid', 'vout', 'sats', 'first_seen_at', 'prev_check_at', 'last_seen_at',
        'present', 'height', 'block_time', 'created_at', 'updated_at',
    ];
    private const OUTPUT_UPDATE = ['present', 'height', 'block_time', 'last_seen_at', 'missing_since', 'conf6_at', 'counted', 'noted'];

    public function __construct(private Host $host)
    {
    }

    private function t(string $name): string
    {
        return '`' . $this->host->table($name) . '`';
    }

    /**
     * Creates the tables when they are missing. Safe to call on every request: a cache flag skips the work.
     */
    public function ensureSchema(): void
    {
        if ($this->schemaReady) {
            return;
        }
        $flag = 'bsv_gateway.schema.v' . self::SCHEMA_VERSION;
        try {
            if ($this->host->cacheGet($flag) !== null) {
                $this->schemaReady = true;

                return;
            }
        } catch (\Throwable) {
            // A broken cache only means the statements run again.
        }

        $locked = $this->lock('schema', 10);
        try {
            $this->host->query('CREATE TABLE IF NOT EXISTS ' . $this->t('bitcoinsv_invoice') . " (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `network` VARCHAR(4) NOT NULL,
  `xpub_fp` CHAR(16) NOT NULL,
  `addr_index` INT UNSIGNED NOT NULL,
  `address` VARCHAR(40) NOT NULL,
  `state` VARCHAR(16) NOT NULL DEFAULT 'new',
  `issued_at` INT UNSIGNED NULL,
  `issued_height` INT UNSIGNED NULL,
  `baseline_txids` MEDIUMTEXT NULL,
  `nomatch_txids` MEDIUMTEXT NULL,
  `quote_sats` BIGINT UNSIGNED NULL,
  `quote_fiat` DECIMAL(18,2) NULL,
  `quote_currency` VARCHAR(10) NULL,
  `quote_rate` VARCHAR(40) NULL,
  `quote_source` VARCHAR(20) NULL,
  `quote_at` INT UNSIGNED NULL,
  `last_check_ok_at` INT UNSIGNED NULL,
  `next_check_at` INT UNSIGNED NOT NULL DEFAULT 0,
  `check_errors` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_error` VARCHAR(255) NULL,
  `received_sats` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `confirmed_sats` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `credited` TINYINT(1) NOT NULL DEFAULT 0,
  `paid_at` INT UNSIGNED NULL,
  `watch_until` INT UNSIGNED NULL,
  `invalid_at` INT UNSIGNED NULL,
  `invalid_txid` CHAR(64) NULL,
  `paid_over` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `paid_over_fiat` DECIMAL(18,2) NULL,
  `outcome` VARCHAR(12) NULL,
  `dropped_at` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bsv_inv_order` (`order_id`, `network`),
  UNIQUE KEY `bsv_inv_key_index` (`xpub_fp`, `addr_index`),
  UNIQUE KEY `bsv_inv_address` (`address`),
  KEY `bsv_inv_due` (`state`, `next_check_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $this->host->query('CREATE TABLE IF NOT EXISTS ' . $this->t('bitcoinsv_output') . ' (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `bsv_invoice_id` BIGINT UNSIGNED NOT NULL,
  `txid` CHAR(64) NOT NULL,
  `vout` INT UNSIGNED NOT NULL,
  `sats` BIGINT UNSIGNED NOT NULL,
  `first_seen_at` INT UNSIGNED NOT NULL,
  `prev_check_at` INT UNSIGNED NULL,
  `last_seen_at` INT UNSIGNED NOT NULL,
  `present` TINYINT(1) NOT NULL DEFAULT 1,
  `missing_since` INT UNSIGNED NULL,
  `height` INT UNSIGNED NULL,
  `block_time` INT UNSIGNED NULL,
  `conf6_at` INT UNSIGNED NULL,
  `counted` TINYINT(1) NOT NULL DEFAULT 0,
  `noted` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `bsv_out_txid_vout` (`txid`, `vout`),
  KEY `bsv_out_invoice` (`bsv_invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            try {
                $this->host->cachePut($flag, 1, 86400);
            } catch (\Throwable) {
                // Optional.
            }
            $this->schemaReady = true;
        } finally {
            if ($locked) {
                $this->unlock('schema');
            }
        }
    }

    public function lock(string $name, int $timeout): bool
    {
        return $this->host->lock($name, $timeout);
    }

    public function unlock(string $name): void
    {
        try {
            $this->host->unlock($name);
        } catch (\Throwable) {
            // The lock ends with the connection.
        }
    }

    private function one(string $sql, array $params): ?array
    {
        $rows = $this->host->query($sql, $params);

        return $rows[0] ?? null;
    }

    public function findInvoiceRow(int $orderId, string $network): ?array
    {
        return $this->one(
            'SELECT * FROM ' . $this->t('bitcoinsv_invoice') . ' WHERE `order_id` = :ord AND `network` = :net',
            ['ord' => $orderId, 'net' => $network]
        );
    }

    public function findInvoiceRowById(int $id): ?array
    {
        return $this->one('SELECT * FROM ' . $this->t('bitcoinsv_invoice') . ' WHERE `id` = :id', ['id' => $id]);
    }

    /**
     * The rows of an order on every network, newest first.
     *
     * @return list<array>
     */
    public function listOrderRows(int $orderId): array
    {
        return $this->host->query(
            'SELECT * FROM ' . $this->t('bitcoinsv_invoice') . ' WHERE `order_id` = :ord ORDER BY `id` DESC',
            ['ord' => $orderId]
        );
    }

    public function maxIndex(string $fp): ?int
    {
        $row = $this->one('SELECT MAX(`addr_index`) AS `m` FROM ' . $this->t('bitcoinsv_invoice') . ' WHERE `xpub_fp` = :fp', ['fp' => $fp]);
        $max = $row['m'] ?? null;

        return $max === null ? null : (int) $max;
    }

    public function insertInvoiceRow(array $fields): int
    {
        $cols = array_values(array_intersect(self::INVOICE_INSERT, array_keys($fields)));
        $params = [];
        foreach ($cols as $c) {
            $params[$c] = $fields[$c];
        }
        $this->host->query(
            'INSERT INTO ' . $this->t('bitcoinsv_invoice') . ' (`' . implode('`, `', $cols) . '`) VALUES (:' . implode(', :', $cols) . ')',
            $params
        );

        return $this->host->lastInsertId();
    }

    public function updateInvoiceRow(int $id, array $fields): void
    {
        $this->update('bitcoinsv_invoice', self::INVOICE_UPDATE, $id, $fields, true);
    }

    private function update(string $table, array $allowed, int $id, array $fields, bool $touch): void
    {
        $cols = array_values(array_intersect($allowed, array_keys($fields)));
        if ($cols === [] && !$touch) {
            return;
        }
        $set = [];
        $params = ['id' => $id];
        foreach ($cols as $c) {
            $set[] = '`' . $c . '` = :' . $c;
            $params[$c] = $fields[$c];
        }
        if ($touch) {
            $set[] = '`updated_at` = :updated_at';
            $params['updated_at'] = date('Y-m-d H:i:s');
        }
        $this->host->query('UPDATE ' . $this->t($table) . ' SET ' . implode(', ', $set) . ' WHERE `id` = :id', $params);
    }

    public function listOutputs(int $rowId): array
    {
        return $this->host->query(
            'SELECT * FROM ' . $this->t('bitcoinsv_output') . ' WHERE `bsv_invoice_id` = :id ORDER BY `first_seen_at`, `txid`, `vout`',
            ['id' => $rowId]
        );
    }

    /**
     * Records the outputs of one transaction with one statement: all of them are stored, or none.
     *
     * @param list<array> $outputs
     *
     * @return list<string> the outputs (txid:vout) that were recorded before and are left as they are
     */
    public function insertOutputs(array $outputs): array
    {
        if ($outputs === []) {
            return [];
        }
        $values = [];
        $params = [];
        foreach ($outputs as $i => $fields) {
            $names = [];
            foreach (self::OUTPUT_INSERT as $c) {
                $names[] = ':' . $c . $i;
                $params[$c . $i] = $fields[$c];
            }
            $values[] = '(' . implode(', ', $names) . ')';
        }
        try {
            $this->host->query(
                'INSERT INTO ' . $this->t('bitcoinsv_output') . ' (`' . implode('`, `', self::OUTPUT_INSERT) . '`) VALUES ' . implode(', ', $values),
                $params
            );

            return [];
        } catch (\Throwable $e) {
            $taken = [];
            $free = [];
            foreach ($outputs as $fields) {
                $existing = $this->one(
                    'SELECT `bsv_invoice_id` FROM ' . $this->t('bitcoinsv_output') . ' WHERE `txid` = :t AND `vout` = :v',
                    ['t' => $fields['txid'], 'v' => $fields['vout']]
                );
                if ($existing === null) {
                    $free[] = $fields;
                } else {
                    $taken[] = $fields['txid'] . ':' . $fields['vout'];
                }
            }
            if ($taken === []) {
                throw $e;
            }

            return array_merge($taken, $this->insertOutputs($free));
        }
    }

    public function updateOutput(int $id, array $fields): void
    {
        $fields['updated_at'] = date('Y-m-d H:i:s');
        $this->update('bitcoinsv_output', array_merge(self::OUTPUT_UPDATE, ['updated_at']), $id, $fields, false);
    }

    public function listDueRows(int $now): array
    {
        return $this->host->query(
            'SELECT * FROM ' . $this->t('bitcoinsv_invoice') . " WHERE `state` = 'open' AND `next_check_at` <= :now ORDER BY `next_check_at`, `id` LIMIT 100",
            ['now' => $now]
        );
    }

    /**
     * Paid and closed rows that are still watched for money that arrives late. The last check of a row is made after
     * its watch time.
     */
    public function listWatchRows(int $now): array
    {
        return $this->host->query(
            'SELECT * FROM ' . $this->t('bitcoinsv_invoice') . " WHERE `state` IN ('paid', 'closed', 'review') AND `watch_until` IS NOT NULL AND (`watch_until` > :now OR `last_check_ok_at` < `watch_until`) AND `next_check_at` <= :now2 ORDER BY `next_check_at`, `id` LIMIT 100",
            ['now' => $now, 'now2' => $now]
        );
    }

    /**
     * Rows that version 1.0.0 left behind: it closed orders with a payment without watching them, and it expired orders
     * without a last check. This version leaves no such rows.
     */
    public function listOldRows(int $monitored): array
    {
        return $this->host->query(
            'SELECT * FROM ' . $this->t('bitcoinsv_invoice') . " WHERE `quote_at` IS NOT NULL AND ((`state` = 'review' AND `watch_until` IS NULL) OR (`state` = 'expired' AND `last_check_ok_at` <= `quote_at` + :monitored)) ORDER BY `id` LIMIT 100",
            ['monitored' => $monitored]
        );
    }

    /**
     * Open rows whose monitoring is over. After a time without checks (the cron did not run, or no data service
     * answered) a row stays until one more check has answered: a payment can have arrived in between.
     */
    public function listStaleOpenRows(int $cutoff, int $monitored): array
    {
        return $this->host->query(
            'SELECT * FROM ' . $this->t('bitcoinsv_invoice') . " WHERE `state` = 'open' AND ((`quote_at` IS NOT NULL AND `quote_at` < :cutoff AND `last_check_ok_at` > `quote_at` + :monitored) OR (`quote_at` IS NULL AND `issued_at` < :cutoff2)) LIMIT 100",
            ['cutoff' => $cutoff, 'monitored' => $monitored, 'cutoff2' => $cutoff]
        );
    }
}
