# Local verification

Run the suites on disposable WordPress installations with synthetic orders. The test bootstrap checks for the `crw_b` database, a `127.0.0.1` site URL, a `synthetic_admin` operator, and `CRW_TEST_LOCAL=1`. The two-site multisite fixture also accepts the isolated `crw_net` database. Tests change WooCommerce storage and settings and can uninstall the plugin.

Use the release ZIP for acceptance tests. Set up one installation with WordPress 7.2 and WooCommerce 11.3.2, and one with WordPress 7.0 and WooCommerce 11.2.2. Use PHP with Intl and mbstring, MySQL or MariaDB, and an isolated Redis instance when testing the persistent object cache. Set a local test password for `synthetic_admin` that matches the Playwright fixtures. The isolated suite uses `synthetic-local`. Run WP-CLI where the local HTTP endpoints are reachable. The examples assume the source is mounted as `/crw` and WP-CLI is available as `wp`.

## Incremental indexing in 1.0.3

Install the official 1.0.2 archive in each isolated store. Run `lifecycle.php before` before installation and `lifecycle.php seed` after activation. Save the [1.0.3 release ZIP](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/releases/tag/v1.0.3) in `build/rebuild/` and verify the checksum. Run the following sequence for HPOS and substitute `cpt` for the legacy store. Keep cron under test control.

```sh
wp eval-file /crw/tests/upgrade-g7a.php before hpos
wp plugin install /crw/build/rebuild/customer-reliability-for-woocommerce-1.0.3.zip --force
wp eval-file /crw/tests/upgrade-g7a.php after hpos
wp eval-file /crw/tests/stage-g7a.php hpos
wp eval-file /crw/tests/stage-e.php hpos
```

The update check compares the stored options, all four tables, note markers, schedule and unfinished queue before the first worker pass. The native save test covers both sides of the time boundary, identity changes, draft conversion, trash, restore, an interrupted workset and the monthly scan. The HTTP test checks the actual list and AJAX response with the queue still pending.

The order update callback compares an eligible live order with a ready projection in the active generation. It checks UTC timestamps and the exact set of typed HMACs. Live status, amount, currency, refunds and private records stay outside the index. Creation and uncertain saves invalidate a revision. The worker captures revisions before loading orders in batches of at most 16. The scheduled limit is 400 orders across both paths within a soft 2.5-second budget. A competing scan gets the first share of work. Maintenance and purge retain separate time reserves.

The worker's completion flag describes the whole site. A search checks up to eight distinct pending orders across a batch of at most 25 anchors or a detail request. It checks access, retention, direction, UTC timestamp and ID before comparing live signals. It repeats the bounded lookup at the end, reading candidate revisions, pending revisions and the relevant stored signals together. If the queue changes it allows one retry, reusing only unchanged pending snapshots. A second change, overflow, denied access or a failed worker prevents a complete result. Existing candidate limits and live authorization still apply.

Run `updates-g7a.php hpos` and `concurrency-g7b.php hpos` with the candidate active, and repeat with `cpt`. The latter starts independent local WP-CLI writers at a query boundary in the test process. It covers both empty-queue snapshots around a publication, changes to pending records, a primed order cache, a generation change, erasure, date edits, restoration and overflow. The writer must complete before the reader continues. Run only on a disposable test site with WP-CLI at `/tmp/wp-cli.phar`.

Use the dedicated 100,000-order synthetic fixture for `benchmark-g7a.php hpos bulk`, `benchmark-g7a.php hpos stream` and `benchmark-checkout-g7a.php hpos`. Repeat with CPT after native synchronization. The stream starts a second WP-CLI process and samples actual badge decisions. The checkout probe times order creation and the order hook separately. Its six intervals exercise the cron callback without waiting a minute between calls. Use the existing HTTP benchmark for paired list and panel measurements.

Use `target` for one 1,000-order series of each kind, `repeat` for a 100-order comparison and `profile` to requeue 1,000 existing projections for worker timing alone. Each series compares the final projection with the native orders. The local `trace-g7b.php` diagnostic is specific to the earlier G7A archive. It adds branch counters to a temporary copy in the test process and never edits the installed ZIP. The optional second argument `delayed` shifts sampling by 50 ms. For repeatable background traffic, run `parallel-g7b.php` with a unique run label. Wait for its ready signal, perform the measurements and create the matching stop file. It reads a page of 20 WooCommerce orders four times per second.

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

## Earlier releases, privacy and uninstall

Run `tests/resume.php interrupt` and `continue` in separate WP-CLI processes. For concurrent erasure run `tests/privacy-race-c.php seed hpos`, then launch `publish hpos` and `erase hpos` in parallel. For the uninstall test run `tests/lifecycle.php before` on a site without CRW resources, install and activate the release ZIP, then use `seed`, `paused`, `resumed`, and `partial` at the matching points in the lifecycle. Use the actual WordPress uninstall command and run `after` on each site. Repeat with WooCommerce active, inactive, and absent. The network tests include `admin-multisite-d.php` for site-bound cursors and `uninstall-e.php lock` and `checkpoint` for interrupted cleanup.

For fresh activation, use `review-g4a.php fresh` to check table collations and `review-g4a.php description` to check typed inputs. The `restricted` and `missing-lock` cases require an installed, inactive CRW on a clean synthetic site. Install the Polish catalog using [the shared language directory](TRANSLATING.md) for localized browser cases.

For 1.0.2, run `review-g4d-nonce.php hpos` and repeat in CPT. For the switch from an earlier package, use `lifecycle.php before legacy` before installing 1.0.0 or 1.0.1 and `lifecycle.php seed legacy` on the active earlier release. Uninstall that ZIP using WordPress and verify with `lifecycle.php after legacy`. Run the [read-only inventory](UPGRADING.md#check-for-an-earlier-installation) and confirm both namespaces are clean. Install 1.0.2 from scratch and run `lifecycle.php reinstalled` to check the new key and the reindex of the retained orders. Repeat the lifecycle checks with the default resource profile, then verify both namespaces after uninstall. Use WordPress 7.0.9 or later for the 1.0.0 starting package.

## Measurements and release checks

Use the isolated `bench_` tables and port 8093. `benchmark-fixtures-e.php grow SIZE` prepares the native stores at the requested size. `benchmark-refunds-f4.php SIZE` adds native and reproducible bulk refunds. Run `benchmark-fixtures-e.php hpos SIZE` to confirm the store, data and worker state, then run `benchmark-d.php hpos SIZE standard stage-e stage-g1`. Repeat for CPT and with the `hot` dataset. Measure the same fixtures, PHP configuration and Redis mode on both released ZIPs. The G1 probe uses test-only WordPress capability and query instrumentation. For a full rebuild and a native incremental batch, run `benchmark-index-g1.php hpos` on the 1,000 order fixture and repeat with `cpt`.

For the 1.0.1 versus 1.0.2 comparison, keep the same native 100,000-order synthetic dataset. In the 1.0.2 test installation, run `benchmark-fixtures-e.php reindex-existing 100000` to build and measure its fresh namespace before running the HTTP probes. The command creates the equivalent benchmark events after indexing.

Run official Plugin Check against the installed release, including runtime checks. Validate and audit the locked Composer dependencies, check PHP and JavaScript syntax, and compare the ZIP and every file against the generated manifest. Build instructions are in [BUILD.md](../BUILD.md).
