# Translate Customer Reliability for WooCommerce

The text domain is `customer-reliability-for-woocommerce`. WordPress loads an installed language pack from its shared plugin languages directory. The plugin's JavaScript receives translated interface strings from PHP through `wp_localize_script()`. WordPress applies RTL for right-to-left locales, with logical CSS properties for layout.

## Maintain the Polish catalog

The files in `languages/` contain the POT template, Polish PO and compiled MO. Use the Polish PO for the Polish Stable project in GlotPress when WordPress.org makes that project available. Review its numbered placeholders, the three Polish plural forms and translator comments after changes.

```sh
wp i18n make-pot . languages/customer-reliability-for-woocommerce.pot --domain=customer-reliability-for-woocommerce --exclude=tests,scripts,branding,wordpress-org,docs,build,vendor
wp i18n update-po languages/customer-reliability-for-woocommerce.pot languages/customer-reliability-for-woocommerce-pl_PL.po
wp i18n make-mo languages/customer-reliability-for-woocommerce-pl_PL.po
```

Translate additions and clear any reviewed fuzzy entries in the PO before generating the MO.

## Install a Polish catalog locally

Use the MO generated for the same source version. On the target WordPress installation, locate `WP_LANG_DIR` with `wp eval 'echo WP_LANG_DIR, PHP_EOL;'` or check the site's configuration. The usual value is `wp-content/languages`.

1. If a Polish catalog already exists for this plugin, keep a backup outside the web root and verify its version.
2. With the site's normal filesystem permissions, put `customer-reliability-for-woocommerce-pl_PL.mo` in `WP_LANG_DIR/plugins/`. A production deployment requires its own approval.
3. If a same-domain `customer-reliability-for-woocommerce-pl_PL.l10n.php` is present, WordPress may prefer it. Replace it with a matching language pack or move the stale, same-domain file to the backup location before checking the MO. Leave other language packs in place.
4. Open WooCommerce with an operator whose WordPress locale is already Polish. Verify the history panel, settings and a JavaScript message. The installation ZIP is the same for every locale.

If a persistent object cache retains the old directory listing after a manual copy, clear the record for this directory only with `wp eval 'wp_cache_delete( md5( WP_LANG_DIR . "/plugins/" ), "translation_files" );'` and open a new request.

Language pack updates can replace a manually installed catalog. Administration of files under `WP_LANG_DIR` belongs to WordPress and the site operator. CRW's uninstall routine leaves those shared language resources in place. The WooCommerce note classifier continues to use WooCommerce's own local catalogs and provenance metadata.
