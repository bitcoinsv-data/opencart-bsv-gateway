<?php

declare(strict_types=1);

/**
 * Builds the release file for OpenCart's Extension Installer: dist/bitcoinsv.ocmod.zip.
 *
 * Usage: php bin/build-zip.php [--out=<dir>]
 *
 * The ZIP root holds install.json and the admin, catalog and system folders, as OpenCart 4 expects.
 * OpenCart takes the extension code from the file name, so the name stays bitcoinsv.ocmod.zip.
 */

const ROOT_FILES = ['install.json', 'LICENSE', 'LICENSE-BTCPAY.txt', 'README.md', 'CHANGELOG.md'];
const FOLDERS = ['admin', 'catalog', 'system'];

function fail(string $message): never
{
    fwrite(STDERR, 'Error: ' . $message . "\n");
    exit(1);
}

$root = dirname(__DIR__);
$out = $root . '/dist';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $out = rtrim(substr($arg, 6), '/\\');
    } else {
        fail('Unknown option ' . $arg);
    }
}

$files = [];
foreach (ROOT_FILES as $name) {
    // scandir() keeps the check case-sensitive on every system.
    if (!in_array($name, scandir($root) ?: [], true)) {
        fail('Missing file (names are case-sensitive): ' . $name);
    }
    $files[] = $name;
}
foreach (FOLDERS as $folder) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    }
}
sort($files);

$install = json_decode((string) file_get_contents($root . '/install.json'), true);
if (!is_array($install)) {
    fail('install.json is not valid JSON.');
}
foreach (['name', 'version', 'author', 'link'] as $key) {
    if (!is_string($install[$key] ?? null) || $install[$key] === '') {
        fail('install.json needs ' . $key . '.');
    }
}
$version = $install['version'];
if (preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/', $version) !== 1) {
    fail('install.json version is not a semantic version.');
}
if (!str_contains((string) file_get_contents($root . '/system/library/bitcoinsv/autoload.php'), "define('BITCOINSV_EXTENSION_VERSION', '" . $version . "')")) {
    fail('BITCOINSV_EXTENSION_VERSION in system/library/bitcoinsv/autoload.php must equal the version in install.json.');
}
if (preg_match('/^## (\S+)/m', (string) file_get_contents($root . '/CHANGELOG.md'), $m) !== 1 || $m[1] !== $version) {
    fail('The first entry of CHANGELOG.md must be version ' . $version . '.');
}

foreach ($files as $name) {
    if (str_ends_with($name, '.png')) {
        continue;
    }
    $text = (string) file_get_contents($root . '/' . $name);
    if (str_contains($text, "\r\n")) {
        fail($name . ' has Windows line endings. Check out the files with LF line endings.');
    }
    if (str_ends_with($name, '.php') && !str_starts_with($text, '<?php')) {
        fail($name . ' must start with <?php.');
    }
}

$logo = @getimagesize($root . '/admin/view/image/payment/bitcoinsv.png');
if ($logo === false || $logo[2] !== IMAGETYPE_PNG) {
    fail('admin/view/image/payment/bitcoinsv.png must be a PNG.');
}

if (!is_dir($out) && !mkdir($out, 0775, true) && !is_dir($out)) {
    fail('Cannot create ' . $out);
}
$zipPath = $out . '/bitcoinsv.ocmod.zip';
if (is_file($zipPath)) {
    unlink($zipPath);
}

$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
    fail('Cannot write ' . $zipPath);
}
foreach ($files as $name) {
    $zip->addFile($root . '/' . $name, $name);
    $zip->setCompressionName($name, ZipArchive::CM_DEFLATE);
    $zip->setMtimeName($name, gmmktime(0, 0, 0, 1, 1, 2026));
    $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16);
}
if (!$zip->close()) {
    fail('Cannot finish ' . $zipPath);
}

echo $zipPath . "\n" . count($files) . " files\n" . hash_file('sha256', $zipPath) . "\n";
