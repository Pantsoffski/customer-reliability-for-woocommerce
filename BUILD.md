# Rebuild an installation ZIP

Use PHP 8.3 or later with intl, mbstring and Zip, and Composer 2. Run these commands from the source project. Use the source tag for the version you want to rebuild. [Source for 1.0.3](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/tree/v1.0.3) · [Source for 1.0.2](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/tree/v1.0.2) · [Source for 1.0.1](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/tree/v1.0.1)

```sh
composer install --no-dev --no-plugins --no-scripts --prefer-dist
mkdir -p build/rebuild
php scripts/build-release.php . . build/rebuild
```

The arguments are the source directory, the directory containing the locked Composer install, and the output directory. You can install Composer dependencies in a second directory by copying `composer.json` and `composer.lock` there before running Composer. The CLI builder checks the locked versions and source references against the installed packages. Use separate clean dependency and output directories for an independent rebuild.

The builder creates the installation ZIP, a SHA-256 file, and a JSON manifest with each archived path, size, and SHA-256. Paths are sorted and entry times and permissions are fixed. Git preserves checkout bytes across platforms. Use the same PHP Zip and compression libraries when comparing ZIP bytes across machines. The manifest also lets you compare the contents independently of compression. Compare the rebuilt ZIP with the checksum for the same version.

The 1.0.1 and 1.0.2 reference builds use PHP 8.4.28 with libzip 1.11.3 and zlib 1.3.1. Each GitHub release provides its installation ZIP and checksum. [Release 1.0.2](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/releases/tag/v1.0.2) · [Release 1.0.1](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/releases/tag/v1.0.1)

## Runtime and dependency isolation

For 1.0.3 use PHP 8.4.28, libzip 1.11.3 and zlib 1.3.1 to reproduce the reference archive. Compare the ZIP, JSON manifest and SHA-256 file with the [1.0.3 release assets](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/releases/tag/v1.0.3). Verify each extracted file against the manifest. The distribution includes the WordPress 7.2 compatibility header. It uses the same schema and signal format as 1.0.2. [Verification procedure](docs/TESTING.md#incremental-indexing-in-103)

| Source dependency | License | Purpose |
| --- | --- | --- |
| `giggsey/libphonenumber-for-php-lite` | Apache-2.0 | Phone normalization and numbering metadata. The current locked version and source reference are in `composer.lock`. |
| `symfony/polyfill-mbstring` | MIT | Composer dependency of the phone library. The distribution relies on the required native mbstring extension. |

The builder rewrites the library's namespace and the two CRW imports to a private namespace. The distribution has its own small autoloader for that namespace, so other plugins can load their versions independently. The bundled upstream source and metadata retain their attribution. The archive documents the exact upstream revision in `THIRD-PARTY.txt`. PHP CodeSniffer and WordPress Coding Standards are development dependencies installed by `composer install` from the source project.

The PHP, CSS and JavaScript in the release are readable source. The build uses no JavaScript bundler. The POT, PO and MO live in the source project, outside the installation ZIP. See [translations](docs/TRANSLATING.md) for catalog maintenance.
