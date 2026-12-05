# Rebuild an installation ZIP

Use PHP 8.3 or later with intl, mbstring and Zip, and Composer 2. Run these commands from the source project. To reproduce version 1.0.0, use the [tagged source](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/tree/v1.0.0).

```sh
composer install --no-dev --no-plugins --no-scripts --prefer-dist
mkdir -p build/rebuild
php scripts/build-release.php . . build/rebuild
```

The arguments are the source directory, the directory containing the locked Composer install, and the output directory. You can install Composer dependencies in a second directory by copying `composer.json` and `composer.lock` there before running Composer. The CLI builder checks the locked versions and source references against the installed packages. Use separate clean dependency and output directories for an independent rebuild.

The builder creates the installation ZIP, a SHA-256 file, and a JSON manifest with each archived path, size, and SHA-256. Paths are sorted and entry times and permissions are fixed. Git preserves checkout bytes across platforms. Use the same PHP Zip and compression libraries when comparing ZIP bytes across machines. The manifest also lets you compare the contents independently of compression. Compare the rebuilt ZIP with the checksum on the [1.0.0 release page](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/releases/tag/v1.0.0).

The 1.0.0 reference build used PHP 8.4.28 with libzip 1.11.3 and zlib 1.3.1.

## Runtime and dependency isolation

| Source dependency | License | Purpose |
| --- | --- | --- |
| `giggsey/libphonenumber-for-php-lite` | Apache-2.0 | Phone normalization and numbering metadata. The current locked version and source reference are in `composer.lock`. |
| `symfony/polyfill-mbstring` | MIT | Composer dependency of the phone library. The distribution relies on the required native mbstring extension. |

The builder rewrites the library's namespace and the two CRW imports to a private namespace. The distribution has its own small autoloader for that namespace, so other plugins can load their versions independently. The bundled upstream source and metadata retain their attribution. The archive documents the exact upstream revision in `THIRD-PARTY.txt`. PHP CodeSniffer and WordPress Coding Standards are development dependencies installed by `composer install` from the source project.

The PHP, CSS, JavaScript and translation files in the release are readable source. The build uses no JavaScript bundler. Edit the PO catalog and regenerate the MO file with WP-CLI i18n commands when translations change.
