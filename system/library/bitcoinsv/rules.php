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
 * Payment rules. Pure functions, no I/O.
 */
class Rules
{
    private const WINDOW = 900;

    /**
     * The price window is fixed: 15 minutes from the moment the price was set. A payment is late only when the
     * successful check made before the one that first saw it was already after the deadline
     * (prev_check_at > deadline). A payment found by the first successful check after a gap counts as on time,
     * and so does one with no earlier check. A late payment never pays the invoice. The price is locked once set:
     * the live rate is not used.
     *
     * The payments are judged against the quoted satoshis. When the invoice total changed in the same currency,
     * the amount is scaled at the locked rate.
     *
     * @param ?array{sats: int, fiat: float, currency: string, at: int} $quote
     * @param list<array{txid: string, vout: int, sats: int, first_seen_at: int, prev_check_at: ?int, height: ?int}> $outputs
     * @param ?int $lastCheckOkAt the time of the last successful check of the address
     *
     * over_sats is what a paid invoice received above the amount it asked for ("Paid over").
     * After a successful check past the deadline, state "late" means the payments made in time plus the payments
     * made after it reach the amount, and state "short" means they do not. Until that check the state is "partial".
     *
     * @return array{state: string, paid: bool, received_sats: int, confirmed_sats: int, on_time_sats: int, due_sats: ?int, deadline: ?int, quote_honored: bool, quote_valid: bool, classes: array<string, string>, counted: list<string>, over_sats: int, over_fiat: float, min_accept: ?int}
     */
    public static function evaluate(
        ?array $quote,
        float $total,
        string $currency,
        array $outputs,
        int $minConf,
        float $tolPct,
        int $now,
        ?int $tip = null,
        ?int $lastCheckOkAt = null
    ): array {
        $received = 0;
        $confirmed = 0;
        foreach ($outputs as $o) {
            $received += $o['sats'];
            if ($o['height'] !== null) {
                $confirmed += $o['sats'];
            }
        }
        $result = [
            'state' => 'not_ready', 'paid' => false, 'received_sats' => $received, 'confirmed_sats' => $confirmed,
            'target_sats' => null, 'on_time_sats' => 0, 'due_sats' => null, 'deadline' => null, 'quote_honored' => false, 'quote_valid' => false,
            'classes' => [], 'counted' => [], 'over_sats' => 0, 'over_fiat' => 0.0, 'min_accept' => null,
        ];
        if ($quote === null) {
            return $result;
        }

        $q = $quote['sats'];
        $deadline = $quote['at'] + self::WINDOW;
        $quoteValid = $quote['currency'] === $currency && abs($quote['fiat'] - round($total, 2)) < 0.005;
        // The payment is judged against the amount it was sent for, also when the invoice currency changed. The price
        // stays what it was when the amount was set, so a changed total in the same currency scales the amount by it.
        $target = $q;
        if (!$quoteValid && $quote['currency'] === $currency && $quote['fiat'] > 0) {
            $target = (int) ceil($total * $q / $quote['fiat'] - 1e-6);
        }

        usort($outputs, static fn (array $a, array $b): int => [$a['first_seen_at'], $a['txid'], $a['vout']] <=> [$b['first_seen_at'], $b['txid'], $b['vout']]);

        $classes = [];
        $onTime = 0;
        $late = 0;
        $counted = [];
        $eligible = 0;
        foreach ($outputs as $o) {
            $key = $o['txid'] . ':' . $o['vout'];
            $prevCheckAt = $o['prev_check_at'] ?? null;
            if ($prevCheckAt !== null && $prevCheckAt > $deadline) {
                $classes[$key] = 'late';
                $late += $o['sats'];
                continue;
            }
            $classes[$key] = 'on_time';
            $onTime += $o['sats'];
            // With 2 or 6 confirmations they are counted from the chain height.
            $ok = $o['height'] !== null && ($minConf <= 1 || ($tip !== null && $tip - $o['height'] + 1 >= $minConf));
            if ($ok) {
                $eligible += $o['sats'];
                $counted[] = $key;
            }
        }

        $minAccept = (int) floor($target * (1 - $tolPct / 100));
        $paid = $eligible >= $minAccept && $eligible > 0;
        if ($paid) {
            $state = 'paid';
        } elseif ($received === 0) {
            $state = $now <= $deadline ? 'waiting' : 'expired';
        } elseif ($onTime >= $minAccept && $onTime > 0) {
            $state = 'seen';
        } elseif ($lastCheckOkAt === null || $lastCheckOkAt <= $deadline) {
            // No successful check after the deadline yet: a payment made in time can still be found.
            $state = 'partial';
        } elseif ($onTime + $late >= $minAccept) {
            $state = 'late';
        } else {
            $state = 'short';
        }

        $over = $paid ? max(0, $eligible - (int) $target) : 0;

        return [
            'state' => $state,
            'paid' => $paid,
            'received_sats' => $received,
            'confirmed_sats' => $confirmed,
            'target_sats' => $target,
            'on_time_sats' => $onTime,
            'due_sats' => $paid ? 0 : max(0, $target - $onTime),
            'deadline' => $deadline,
            'quote_honored' => $quoteValid,
            'quote_valid' => $quoteValid,
            'classes' => $classes,
            'counted' => $counted,
            'over_sats' => $over,
            'over_fiat' => $over > 0 && $target > 0 ? round($total * $over / $target, 2) : 0.0,
            'min_accept' => $minAccept,
        ];
    }
}
