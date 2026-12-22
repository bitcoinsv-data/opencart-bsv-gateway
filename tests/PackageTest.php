<?php

declare(strict_types=1);

/**
 * Release ZIP: the file name and layout the OpenCart 4 extension installer needs, the version, and no stray files.
 */

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/bsv-pack-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);

$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/build-zip.php') . ' --out=' . escapeshellarg($tmp . '/out');
exec($cmd . ' 2>&1', $lines, $code);
assertEquals(0, $code, 'bin/build-zip.php succeeds');
$zipPath = $lines[0] ?? '';
assertTrue(is_file($zipPath) && basename($zipPath) === 'bitcoinsv.ocmod.zip', 'ZIP is written as bitcoinsv.ocmod.zip (OpenCart takes the extension code from it)');
assertEquals(hash_file('sha256', $zipPath), $lines[2] ?? '', 'The script prints the SHA-256');
assertTrue(filesize($zipPath) < 50 * 1024 * 1024, 'ZIP is under the 50 MB marketplace limit');

$zip = new ZipArchive();
$zip->open($zipPath);
$names = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $names[] = $zip->getNameIndex($i);
}
$rootFiles = array_values(array_filter($names, static fn (string $n): bool => !str_contains($n, '/')));
assertEquals(['CHANGELOG.md', 'LICENSE', 'LICENSE-BTCPAY.txt', 'README.md', 'install.json'], $rootFiles, 'Root files, in sorted order');
$folders = array_values(array_unique(array_map(static fn (string $n): string => explode('/', $n)[0], array_diff($names, $rootFiles))));
assertEquals(['admin', 'catalog', 'system'], $folders, 'Only admin, catalog and system folders');
assertTrue(!array_filter($names, static fn (string $n): bool => str_ends_with($n, '/')), 'No directory entries');
assertTrue(!array_filter($names, static fn (string $n): bool => (bool) preg_match('#(^|/)\.|tests/|bin/|tools/|dist/#', $n)), 'No hidden, test or build files');

foreach ([
    'admin/controller/payment/bitcoinsv.php', 'admin/model/payment/bitcoinsv.php', 'admin/view/template/payment/bitcoinsv.twig',
    'admin/language/en-gb/payment/bitcoinsv.php', 'admin/view/image/payment/bitcoinsv.png',
    'catalog/controller/payment/bitcoinsv.php', 'catalog/controller/cron/bitcoinsv.php', 'catalog/model/payment/bitcoinsv.php',
    'catalog/view/template/payment/bitcoinsv.twig', 'catalog/view/template/payment/bitcoinsv_pay.twig',
    'catalog/language/en-gb/payment/bitcoinsv.php', 'system/library/bitcoinsv/autoload.php',
] as $file) {
    assertTrue(in_array($file, $names, true), "ZIP has {$file}");
}

$install = json_decode((string) $zip->getFromName('install.json'), true);
assertEquals('Bitcoin SV (BSV)', $install['name'], 'install.json name');
assertTrue(preg_match('/^\d+\.\d+\.\d+$/', $install['version']) === 1, 'install.json version is semver');
assertEquals(BITCOINSV_EXTENSION_VERSION, $install['version'], 'install.json version equals the code version');
assertEquals('BSV Data', $install['author'], 'install.json author');
assertEquals('https://github.com/bitcoinsv-data/opencart-bsv-gateway', $install['link'], 'install.json link');
preg_match('/^## (\d+\.\d+\.\d+)/m', (string) $zip->getFromName('CHANGELOG.md'), $m);
assertEquals($install['version'], $m[1] ?? '', 'CHANGELOG starts with this version');

// OpenCart loads each controller by its route: the class name must match the path.
$classes = [
    'admin/controller/payment/bitcoinsv.php' => 'namespace Opencart\Admin\Controller\Extension\Bitcoinsv\Payment;',
    'admin/model/payment/bitcoinsv.php' => 'namespace Opencart\Admin\Model\Extension\Bitcoinsv\Payment;',
    'catalog/controller/payment/bitcoinsv.php' => 'namespace Opencart\Catalog\Controller\Extension\Bitcoinsv\Payment;',
    'catalog/controller/cron/bitcoinsv.php' => 'namespace Opencart\Catalog\Controller\Extension\Bitcoinsv\Cron;',
    'catalog/model/payment/bitcoinsv.php' => 'namespace Opencart\Catalog\Model\Extension\Bitcoinsv\Payment;',
];
foreach ($classes as $file => $namespace) {
    $code = (string) $zip->getFromName($file);
    assertTrue(str_contains($code, $namespace) && preg_match('/^class Bitcoinsv extends \\\\Opencart\\\\System\\\\Engine\\\\(Controller|Model) \{/m', $code) === 1, "{$file}: namespace and class Bitcoinsv");
}

// No developer settings or local addresses are shipped.
$all = '';
foreach ($names as $n) {
    $all .= (string) $zip->getFromName($n);
}
assertTrue(!preg_match("/define\(\s*'BITCOINSV_API_BASE_URL'/", $all), 'No test API address is defined in the release');
assertTrue(!preg_match('/127\.0\.0\.1|localhost:\d/', $all), 'No local addresses');

$logo = getimagesizefromstring((string) $zip->getFromName('admin/view/image/payment/bitcoinsv.png'));
assertTrue($logo !== false && $logo[2] === IMAGETYPE_PNG, 'Logo is a PNG');

// Same ZIP twice: byte for byte
exec($cmd . ' 2>&1', $again);
assertEquals($lines[2] ?? '', $again[2] ?? 'x', 'The build is reproducible');

$zip->close();
unlink($zipPath);
@rmdir($tmp . '/out');
@rmdir($tmp);
