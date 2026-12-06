# Local verification

Run the suites on disposable WordPress installations with synthetic orders. The test bootstrap checks for the `crw_b` database, a `127.0.0.1` site URL, a `synthetic_admin` operator, and `CRW_TEST_LOCAL=1`. The two-site multisite fixture also accepts the isolated `crw_net` database. Tests change WooCommerce storage and settings and can uninstall the plugin.

Use the release ZIP for acceptance tests. Set up one installation with WordPress 7.1.5 and WooCommerce 11.3.1, and one with WordPress 7.0 and WooCommerce 11.2.2. Use PHP with Intl and mbstring, MySQL or MariaDB, and an isolated Redis instance when testing the persistent object cache. Set a local test password for `synthetic_admin` that matches the Playwright fixtures. The isolated suite uses `synthetic-local`. Run WP-CLI where the local HTTP endpoints are reachable. The examples assume the source is mounted as `/crw` and WP-CLI is available as `wp`.

## Runtime and administration

The MU fixtures under `tests/http-fixture-*.php` are for the isolated sites. Mount or copy them into the test site's `wp-content/mu-plugins` before the suites that exercise limited capabilities, dependency failures, event extension registration, and test-only HTTP instrumentation. Install local WooCommerce catalogs for Polish, German, French, Spanish, Arabic and Japanese and the matching WordPress languages. Use native test URLs for each mode and switch `hpos` to `cpt` for the second run.

```sh
composer install
vendor/bin/phpcs --report=full
export CRW_TEST_LOCAL=1
wp eval-file /crw/tests/index.php hpos
wp eval-file /crw/tests/stage-c.php hpos locales
wp eval-file /crw/tests/admin-fixtures-d.php hpos > admin-fixture.json
wp eval-file /crw/tests/stage-e.php hpos
wp eval-file /crw/tests/stage-f2.php run hpos
wp eval-file /crw/tests/stage-f3.php run hpos
wp eval-file /crw/tests/locales-f3.php hpos
wp eval-file /crw/tests/stage-f4.php run hpos
wp eval-file /crw/tests/currency-g1.php hpos
```

For browser cases, install Playwright outside the release directory and set `CRW_PLAYWRIGHT` to its `playwright-core` path and `CRW_EDGE` to the Chromium-based browser executable. Run `node tests/admin-browser-d.mjs admin-fixture.json`. Run the F4 and G1 refund checks with a fixture from `wp eval-file /crw/tests/admin-fixtures-f4.php hpos g1`. The G1 capture also uses `CRW_G1_SCREENSHOTS=1` and `CRW_G1_SCREENSHOT_LAB` set to the name of its isolated Docker container, with WP-CLI at `/tmp/wp-cli.phar` inside it. The capture writes only to `docs/screenshots/g1/`.

For the WordPress.org capture, use an English sandbox with USD, a dollar sign on the left, a comma for thousands, a period for decimals and two decimal places. Generate the fixture with `wp eval-file /crw/tests/admin-fixtures-f4.php hpos g2 > admin-fixture.json`. Run `node tests/admin-browser-f4.mjs admin-fixture.json` with `CRW_G2_SCREENSHOTS=1` and the same Playwright and isolated Docker settings. This writes the eight numbered images to `wordpress-org/assets/`.

To exercise classic, block, REST and admin order creation, generate a fixture with `wp eval-file /crw/tests/commerce-e.php seed hpos`, use the resulting JSON with `tests/commerce-browser-e.mjs`, then run `wp eval-file /crw/tests/commerce-e.php check hpos`. Keep the credentials in that temporary fixture private. The check revokes the synthetic application password.

## Updates, privacy and uninstall

For the 0.4.3 upgrade, install and activate the archived ZIP, run `tests/stage-f4.php before-g1 hpos`, install the final ZIP over the active plugin, and run `tests/stage-f4.php after-g1 hpos`. The same procedure covers CPT. For direct paths from 0.4.0 and 0.4.1 use the `before` phases of `stage-f2.php` and `stage-f3.php`, respectively. After installing 1.0.0 use `stage-f2.php after-g1` or `stage-f3.php after hpos` as appropriate.

Run `tests/resume.php interrupt` and `continue` in separate WP-CLI processes. For concurrent erasure run `tests/privacy-race-c.php seed hpos`, then launch `publish hpos` and `erase hpos` in parallel. For the uninstall test run `tests/lifecycle.php before` on a site without CRW resources, install and activate the release ZIP, then use `seed`, `paused`, `resumed`, and `partial` at the matching points in the lifecycle. Use the actual WordPress uninstall command and run `after` on each site. Repeat with WooCommerce active, inactive, and absent. The network tests include `admin-multisite-d.php` for site-bound cursors and `uninstall-e.php lock` and `checkpoint` for interrupted cleanup.

For G4A, run `stage-f4.php before-g4a hpos` on the submitted 1.0.0 ZIP and `after-g4a hpos` after replacing it with 1.0.1. After fresh activation, use `review-g4a.php fresh` to check table collations, and `review-g4a.php description` to check typed inputs. The `restricted` and `missing-lock` cases require an installed, inactive CRW on a clean synthetic site. Install the Polish catalog using [the shared language directory](TRANSLATING.md) for localized browser cases.

## Measurements and release checks

Use the isolated `bench_` tables and port 8093. `benchmark-fixtures-e.php grow SIZE` prepares the native stores at the requested size. `benchmark-refunds-f4.php SIZE` adds native and reproducible bulk refunds. Run `benchmark-fixtures-e.php hpos SIZE` to confirm the store, data and worker state, then run `benchmark-d.php hpos SIZE standard stage-e stage-g1`. Repeat for CPT and with the `hot` dataset. Measure the same fixtures, PHP configuration and Redis mode on both released ZIPs. The G1 probe uses test-only WordPress capability and query instrumentation. For a full rebuild and a native incremental batch, run `benchmark-index-g1.php hpos` on the 1,000 order fixture and repeat with `cpt`.

Run official Plugin Check against the installed release, including runtime checks. Validate and audit the locked Composer dependencies, check PHP and JavaScript syntax, and compare the ZIP and every file against the generated manifest. Build instructions are in [BUILD.md](../BUILD.md).
