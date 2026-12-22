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
 * Keys and addresses: BIP32 public derivation from an account xpub, P2PKH addresses, Base58Check.
 * GMP does the curve arithmetic. No private key is ever used.
 */
final class Keys
{
    private const BASE58_ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    private const SECP256K1_P = '0xFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEFFFFFC2F';
    private const SECP256K1_N = '0xFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEBAAEDCE6AF48A03BBFD25E8CD0364141';
    private const SECP256K1_GX = '0x79BE667EF9DCBBAC55A06295CE870B07029BFCDB2DCE28D959F2815B16F81798';
    private const SECP256K1_GY = '0x483ADA7726A3C4655DA4FBFC0E1108A8FD17B448A68554199C47D08FFB10D4B8';

    private const XPUB_VERSION_MAINNET = '0488b21e';
    private const TPUB_VERSION_TESTNET = '043587cf';
    private const XPRV_VERSIONS = ['0488ade4', '04358394', '049d7878', '04b2430c'];

    public const MAX_INDEX = 2147483647;

    /**
     * Validate an extended public key (xpub/tpub), rejecting private keys (xprv/tprv),
     * unknown versions, invalid public key prefixes, and off-curve secp256k1 points.
     *
     * @return array{0: string, 1: string} [chainCode, compressedPubKey]
     */
    public static function validateExtendedPublicKey(string $xpub, bool $testnet = false): array
    {
        $decoded = self::base58CheckDecode($xpub);
        if (strlen($decoded) !== 78) {
            throw new ConfigError('Invalid extended public key length.');
        }

        $versionHex = strtolower(bin2hex(substr($decoded, 0, 4)));
        if (in_array($versionHex, self::XPRV_VERSIONS, true)) {
            throw new ConfigError('Never paste an extended private key (xprv/tprv). Provide an extended public key (xpub/tpub).');
        }

        $expectedVersion = $testnet ? self::TPUB_VERSION_TESTNET : self::XPUB_VERSION_MAINNET;
        if ($versionHex !== $expectedVersion) {
            throw new ConfigError(sprintf(
                'Invalid extended public key version (%s). Expected %s for %s.',
                $versionHex,
                $expectedVersion,
                $testnet ? 'Testnet (tpub)' : 'Mainnet (xpub)'
            ));
        }

        $chainCode = substr($decoded, 13, 32);
        $pubKey = substr($decoded, 45, 33);
        $prefix = ord($pubKey[0]);
        if ($prefix !== 0x02 && $prefix !== 0x03) {
            throw new ConfigError('Invalid compressed public key prefix in extended key.');
        }

        // Verify the public key lies on the secp256k1 curve
        self::decompressPoint($pubKey);

        return [$chainCode, $pubKey];
    }

    /**
     * Derive a P2PKH BSV address from a BIP32/BIP44 account xpub/tpub along m/{change}/{index}.
     */
    public static function deriveAddressFromXpub(string $xpub, int $change, int $index, bool $testnet = false): string
    {
        [$chainCode, $pubKey] = self::validateExtendedPublicKey($xpub, $testnet);

        [$chainWallet, $pubWallet] = self::ckdPub($pubKey, $chainCode, $change);
        [, $pubChild] = self::ckdPub($pubWallet, $chainWallet, $index);

        return self::publicKeyToAddress($pubChild, $testnet);
    }

    /**
     * Convert a 33-byte compressed secp256k1 public key to a Base58Check P2PKH BSV address.
     */
    public static function publicKeyToAddress(string $compressedPubKey, bool $testnet = false): string
    {
        if (strlen($compressedPubKey) !== 33 || !in_array(ord($compressedPubKey[0]), [0x02, 0x03], true)) {
            throw new ConfigError('Invalid compressed secp256k1 public key.');
        }
        self::decompressPoint($compressedPubKey);

        $sha256 = hash('sha256', $compressedPubKey, true);
        $ripemd160 = hash('ripemd160', $sha256, true);
        $versionByte = $testnet ? "\x6f" : "\x00";

        return self::base58CheckEncode($versionByte . $ripemd160);
    }

    /**
     * Extract the 20-byte hex hash160 from a Base58Check P2PKH BSV address.
     */
    public static function addressToPubKeyHashHex(string $address): string
    {
        $decoded = self::base58CheckDecode($address);
        if (strlen($decoded) !== 21 || !in_array(ord($decoded[0]), [0x00, 0x6f], true)) {
            throw new ConfigError('Invalid BSV P2PKH address.');
        }

        return strtolower(bin2hex(substr($decoded, 1, 20)));
    }

    /**
     * BIP32 non-hardened child public key derivation: CKDpub((K_par, c_par), i).
     *
     * @return array{0: string, 1: string} [childChainCode, childCompressedPubKey]
     */
    private static function ckdPub(string $parentPubKey, string $parentChainCode, int $index): array
    {
        if ($index < 0 || $index >= 0x80000000) {
            throw new ConfigError('Child index is out of range for non-hardened BIP32 derivation.');
        }

        $data = $parentPubKey . pack('N', $index);
        $i = hash_hmac('sha512', $data, $parentChainCode, true);
        $iL = substr($i, 0, 32);
        $iR = substr($i, 32, 32);

        $n = gmp_init(self::SECP256K1_N, 16);
        $scalar = gmp_init(bin2hex($iL), 16);
        if (gmp_cmp($scalar, $n) >= 0 || gmp_cmp($scalar, 0) === 0) {
            throw new ConfigError('Derived BIP32 child key scalar is out of secp256k1 bounds.');
        }

        $gPoint = [gmp_init(self::SECP256K1_GX, 16), gmp_init(self::SECP256K1_GY, 16)];
        $ilPoint = self::pointMul($gPoint, $scalar);
        $parentPoint = self::decompressPoint($parentPubKey);
        $childPoint = self::pointAdd($ilPoint, $parentPoint);

        if ($childPoint === null) {
            throw new ConfigError('Derived BIP32 child key resulted in point at infinity.');
        }

        $childPubKey = self::compressPoint($childPoint);
        return [$iR, $childPubKey];
    }

    /**
     * Decompress a 33-byte secp256k1 public key and verify that the point lies on the curve.
     *
     * @return array{0: \GMP, 1: \GMP}
     */
    private static function decompressPoint(string $compressed): array
    {
        if (strlen($compressed) !== 33) {
            throw new ConfigError('Invalid compressed public key length.');
        }
        $prefix = ord($compressed[0]);
        if ($prefix !== 0x02 && $prefix !== 0x03) {
            throw new ConfigError('Invalid compressed public key prefix.');
        }

        $p = gmp_init(self::SECP256K1_P, 16);
        $x = gmp_init(bin2hex(substr($compressed, 1, 32)), 16);
        if (gmp_cmp($x, 0) <= 0 || gmp_cmp($x, $p) >= 0) {
            throw new ConfigError('Public key X coordinate is out of field bounds.');
        }

        $ySq = gmp_mod(gmp_add(gmp_powm($x, 3, $p), 7), $p);
        $exp = gmp_div_q(gmp_add($p, 1), 4);
        $y = gmp_powm($ySq, $exp, $p);

        // Verify y^2 mod p == x^3 + 7 mod p (rejects off-curve X coordinates)
        if (gmp_cmp(gmp_powm($y, 2, $p), $ySq) !== 0) {
            throw new ConfigError('Public key point is not on the secp256k1 curve.');
        }

        $isOdd = gmp_intval(gmp_mod($y, 2)) === 1;
        $expectOdd = ($prefix === 0x03);
        if ($isOdd !== $expectOdd) {
            $y = gmp_sub($p, $y);
        }

        return [$x, $y];
    }

    /**
     * @param array{0: \GMP, 1: \GMP} $point
     */
    private static function compressPoint(array $point): string
    {
        [$x, $y] = $point;
        $prefix = gmp_intval(gmp_mod($y, 2)) === 0 ? "\x02" : "\x03";
        $xHex = str_pad(gmp_strval($x, 16), 64, '0', STR_PAD_LEFT);

        return $prefix . hex2bin($xHex);
    }

    /**
     * @param array{0: \GMP, 1: \GMP}|null $p1
     * @param array{0: \GMP, 1: \GMP}|null $p2
     * @return array{0: \GMP, 1: \GMP}|null
     */
    private static function pointAdd(?array $p1, ?array $p2): ?array
    {
        if ($p1 === null) {
            return $p2;
        }
        if ($p2 === null) {
            return $p1;
        }

        $p = gmp_init(self::SECP256K1_P, 16);
        [$x1, $y1] = $p1;
        [$x2, $y2] = $p2;

        if (gmp_cmp($x1, $x2) === 0) {
            if (gmp_cmp($y1, $y2) !== 0 || gmp_cmp($y1, 0) === 0) {
                return null;
            }
            $num = gmp_mod(gmp_mul(3, gmp_mul($x1, $x1)), $p);
            $den = gmp_invert(gmp_mod(gmp_mul(2, $y1), $p), $p);
        } else {
            $num = gmp_mod(gmp_sub($y2, $y1), $p);
            $dx = gmp_mod(gmp_sub($x2, $x1), $p);
            $den = gmp_invert($dx, $p);
        }

        if ($den === false) {
            return null;
        }

        $lambda = gmp_mod(gmp_mul($num, $den), $p);
        $x3 = gmp_mod(gmp_sub(gmp_sub(gmp_mul($lambda, $lambda), $x1), $x2), $p);
        $y3 = gmp_mod(gmp_sub(gmp_mul($lambda, gmp_sub($x1, $x3)), $y1), $p);

        return [$x3, $y3];
    }

    /**
     * @param array{0: \GMP, 1: \GMP} $point
     * @return array{0: \GMP, 1: \GMP}|null
     */
    private static function pointMul(array $point, \GMP $scalar): ?array
    {
        $result = null;
        $addend = $point;
        $k = $scalar;

        while (gmp_cmp($k, 0) > 0) {
            if (gmp_intval(gmp_mod($k, 2)) === 1) {
                $result = self::pointAdd($result, $addend);
            }
            $addend = self::pointAdd($addend, $addend);
            $k = gmp_div_q($k, 2);
        }

        return $result;
    }

    public static function base58CheckEncode(string $payload): string
    {
        $checksum = substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);
        $bytes = $payload . $checksum;

        $leadingZeros = 0;
        $len = strlen($bytes);
        while ($leadingZeros < $len && $bytes[$leadingZeros] === "\x00") {
            $leadingZeros++;
        }

        $num = gmp_init(bin2hex($bytes), 16);
        $encoded = '';
        while (gmp_cmp($num, 0) > 0) {
            [$num, $rem] = gmp_div_qr($num, 58);
            $encoded = self::BASE58_ALPHABET[gmp_intval($rem)] . $encoded;
        }

        return str_repeat('1', $leadingZeros) . $encoded;
    }

    public static function base58CheckDecode(string $base58): string
    {
        $base58 = trim($base58);
        if ($base58 === '') {
            throw new ConfigError('Empty Base58 string.');
        }

        $leadingOnes = 0;
        $len = strlen($base58);
        while ($leadingOnes < $len && $base58[$leadingOnes] === '1') {
            $leadingOnes++;
        }

        $num = gmp_init(0);
        for ($i = 0; $i < $len; $i++) {
            $pos = strpos(self::BASE58_ALPHABET, $base58[$i]);
            if ($pos === false) {
                throw new ConfigError('Invalid Base58 character encountered.');
            }
            $num = gmp_add(gmp_mul($num, 58), $pos);
        }

        $hex = gmp_cmp($num, 0) === 0 ? '' : gmp_strval($num, 16);
        if (strlen($hex) % 2 !== 0) {
            $hex = '0' . $hex;
        }

        $raw = str_repeat("\x00", $leadingOnes) . ($hex !== '' ? hex2bin($hex) : '');
        if (strlen($raw) < 5) {
            throw new ConfigError('Base58Check string too short.');
        }

        $payload = substr($raw, 0, -4);
        $checksum = substr($raw, -4);
        $expectedChecksum = substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);

        if (!hash_equals($expectedChecksum, $checksum)) {
            throw new ConfigError('Base58Check checksum verification failed.');
        }

        return $payload;
    }
}
