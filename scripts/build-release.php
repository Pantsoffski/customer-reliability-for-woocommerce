<?php
/** Build a reproducible installation ZIP from the project and a locked Composer install. */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}
if ($argc !== 4) {
    exit("Usage: php build-release.php PROJECT COMPOSER_INSTALL OUTPUT\n");
}

[$script, $project, $deps, $output] = $argv;
$slug = 'customer-reliability-for-woocommerce';
$package = 'giggsey/libphonenumber-for-php-lite';
$prefix = 'CustomerReliabilityForWooCommerce\\Vendor\\';
$library = "vendor/$package";
$locked = json_decode(file_get_contents("$project/composer.lock"), true, 512, JSON_THROW_ON_ERROR);
$installed = json_decode(file_get_contents("$deps/vendor/composer/installed.json"), true, 512, JSON_THROW_ON_ERROR);
$packages = array_column($locked['packages'], null, 'name');
$resolved = array_column($installed['packages'], null, 'name');
if (array_keys($packages) !== array_keys($resolved) || count($packages) !== 2
    || !isset($packages[$package], $packages['symfony/polyfill-mbstring'])) {
    throw new RuntimeException('Review the production dependency set and its namespace rules before building.');
}
foreach ($packages as $name => $info) {
    if ($info['version'] !== $resolved[$name]['version'] || $info['source']['reference'] !== $resolved[$name]['source']['reference']) {
        throw new RuntimeException("Composer install does not match the lock for $name.");
    }
}

function scope_phone_library(string $source, string $prefix): string {
    $result = '';
    foreach (token_get_all($source, TOKEN_PARSE) as $token) {
        if (is_string($token)) {
            $result .= $token;
            continue;
        }
        [$kind, $value] = $token;
        if ($kind === T_STRING && $value === 'libphonenumber'
            || $kind === T_NAME_QUALIFIED && str_starts_with($value, 'libphonenumber\\')) {
            $value = $prefix . $value;
        } elseif ($kind === T_NAME_FULLY_QUALIFIED && str_starts_with($value, '\\libphonenumber\\')) {
            $value = '\\' . $prefix . substr($value, 1);
        } elseif ($kind === T_CONSTANT_ENCAPSED_STRING && stripos($value, 'libphonenumber\\') !== false) {
            throw new RuntimeException('Review the upstream dynamic namespace reference.');
        }
        $result .= $value;
    }
    return $result;
}

function add_tree(array &$files, string $base, string $directory): void {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$base/$directory", FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $entry) {
        if ($entry->isLink() || !$entry->isFile()) {
            throw new RuntimeException('Unexpected file in a release directory.');
        }
        $path = str_replace('\\', '/', substr($entry->getPathname(), strlen($base) + 1));
        $files[$path] = file_get_contents($entry->getPathname());
    }
}

$files = [];
foreach (["$slug.php", 'uninstall.php', 'readme.txt', 'LICENSE', 'composer.json', 'composer.lock'] as $name) {
    $files[$name] = file_get_contents("$project/$name");
}
foreach (['src', 'assets', 'languages'] as $directory) {
    add_tree($files, $project, $directory);
}
add_tree($files, $deps, "$library/src");
foreach (['LICENSE.txt', 'README.md', 'METADATA-VERSION.php'] as $name) {
    $files["$library/$name"] = file_get_contents("$deps/$library/$name");
}
$package_version = $packages[$package]['version'];
$metadata = require "$deps/$library/METADATA-VERSION.php";
if ($metadata !== "v$package_version") {
    throw new RuntimeException('Review the upstream numbering metadata revision.');
}
foreach ($files as $path => $contents) {
    if (str_starts_with($path, "$library/src/")) {
        if (!str_ends_with($path, '.php')) {
            throw new RuntimeException("Unexpected file in the phone library: $path.");
        }
        preg_match_all('/\bmb_[a-z_]+(?=\s*\()/i', $contents, $calls);
        if (array_diff($calls[0], ['mb_strlen', 'mb_strtoupper', 'mb_substr'])) {
            throw new RuntimeException('Review the native mbstring requirements before updating the phone library.');
        }
        $files[$path] = scope_phone_library($contents, $prefix);
    } elseif (in_array($path, ['src/class-plugin.php', 'src/Identity/class-normalizer.php'], true)) {
        $files[$path] = scope_phone_library($contents, $prefix);
    }
}

$files['vendor/autoload.php'] = <<<'PHP'
<?php
/** Load the packaged, private copy of libphonenumber. */

defined('ABSPATH') || exit;

spl_autoload_register(static function (string $class): void {
    $prefix = 'CustomerReliabilityForWooCommerce\\Vendor\\libphonenumber\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $name = substr($class, strlen($prefix));
    $parts = explode('\\', $name);
    foreach ($parts as $part) {
        if (!preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $part)) {
            return;
        }
    }
    $path = __DIR__ . '/giggsey/libphonenumber-for-php-lite/src/' . implode('/', $parts) . '.php';
    if (is_readable($path)) {
        require $path;
    }
}, true, true);

PHP;

$source = $packages[$package]['source']['url'];
$commit = $packages[$package]['source']['reference'];
$files['THIRD-PARTY.txt'] = <<<NOTICE
libphonenumber-for-php-lite $package_version
Upstream source: $source
Commit: $commit
Numbering metadata: $metadata (https://github.com/google/libphonenumber)
License: Apache-2.0 (vendor/giggsey/libphonenumber-for-php-lite/LICENSE.txt)

The package was installed from composer.lock with composer install --no-dev.
The release builder changes the library namespace and its two call sites to
CustomerReliabilityForWooCommerce\Vendor\libphonenumber. The bundled source
includes the numbering metadata. This build uses PHP's required mbstring
extension. The Composer fallback symfony/polyfill-mbstring is used for
development installs and is excluded from the release.

The archive includes composer.json and composer.lock. The source project
contains BUILD.md and scripts/build-release.php for reproducible builds.
NOTICE;

if (!preg_match('/^\s*\* Version: (\d+\.\d+\.\d+)$/m', $files["$slug.php"], $version)
    || !preg_match('/^Stable tag: ' . preg_quote($version[1], '/') . '$/m', $files['readme.txt'])) {
    throw new RuntimeException('The plugin header and readme release versions must match.');
}
$filename = "$slug-{$version[1]}.zip";
$zip = new ZipArchive();
if ($zip->open("$output/$filename", ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('Cannot open the release ZIP.');
}
ksort($files, SORT_STRING);
$manifest = [];
date_default_timezone_set('UTC');
foreach ($files as $path => $contents) {
    $name = "$slug/$path";
    if ($contents === false || !$zip->addFromString($name, $contents)
        || !$zip->setCompressionName($name, ZipArchive::CM_DEFLATE, 9)
        || !$zip->setMtimeName($name, 946684800)
        || !$zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16)) {
        throw new RuntimeException("Could not archive $name.");
    }
    $manifest[] = ['path' => $name, 'bytes' => strlen($contents), 'sha256' => hash('sha256', $contents)];
}
if (!$zip->close()) {
    throw new RuntimeException('Could not write the ZIP.');
}
$checksum = hash_file('sha256', "$output/$filename");
file_put_contents("$output/$filename.sha256", "$checksum  $filename\n");
file_put_contents("$output/$filename.manifest.json", json_encode([
    'file' => $filename,
    'bytes' => filesize("$output/$filename"),
    'sha256' => $checksum,
    'entries' => $manifest,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo $checksum . '  ' . $filename . "\n";
