# Update Customer Reliability for WooCommerce

## From 1.0.2 to 1.0.3

Back up the site, then use the normal plugin update process. Keep the existing installation. Deleting it would remove the plugin's data. Version 1.0.3 uses the same schema, matching rules and site key. The current index, pending changes, settings, events, corrections, privacy exclusions and note markers stay in place. A running scan resumes from its saved checkpoint. Check **WooCommerce > Settings > Customer history** after updating.

## From versions earlier than 1.0.2

Moving from 0.x, 1.0.0 or 1.0.1 requires uninstalling the previous release before installing 1.0.2. Replacing the ZIP in place is unsupported. The previous uninstaller removes the plugin's index, HMAC key, settings, event descriptions, category assignments, matching corrections, privacy exclusions, note provenance and screen preferences. WordPress accounts and the original WooCommerce orders, order notes, refunds and customer data are kept by that uninstaller.

## Check for an earlier installation

Keep the plugin source package apart from the installed plugin folder. From the WordPress root, use the source checkout's read-only utility. Run it with an account that can inspect the database through WordPress. In multisite, target the relevant network with WP-CLI's `--url` option.

```sh
wp eval-file /path/to/checkout/scripts/check-installation.php --skip-plugins --skip-themes
```

The output shows the installed file's version and presence of registered resources under `legacy` and `current`. It includes tables, options, scheduled work, note markers, screen preferences and locks. It does not expose option values, user records or note text. Confirm that it ran successfully before using its result. An empty `sites` list and `network_checkpoint: false` indicate that it found no resources for that namespace.

If both namespaces contain resources or an earlier installation is present with unexpected plugin files, pause and verify the database backup and the version that created the resources. Use the matching version's own uninstall procedure after resolving the conflict. The diagnostic does not change or remove anything.

## Fresh installation

1. Verify the WordPress, WooCommerce, PHP and database requirements. Make a restorable backup of the database and plugin files. Record existing retention choices and extensions that register event categories. Keep backups private.
2. With the earlier plugin files still installed, deactivate and delete that version through WordPress. In multisite, use network administration if the plugin was activated across the network. The matching ZIP's own uninstaller must run. Deactivation alone preserves the old resources.
3. Rerun the diagnostic and confirm it finds no earlier resources. If it reports a worker lock, wait for the worker and retry. If uninstall failed, keep the old code in place and resolve or resume cleanup using that version before installing 1.0.2.
4. Verify the approved 1.0.2 ZIP against its SHA-256, then install and activate it. Open WooCommerce settings and reapply the recorded retention choices. Update custom extensions to the [new category hook](EVENT-CATEGORIES.md). The plugin issues a new HMAC key and builds its index from WooCommerce.
5. To retain a Polish interface from an installation that used the catalog bundled with 1.0.0, place the 1.0.2 MO in `WP_LANG_DIR/plugins/` if a matching native language pack is unavailable. Keep the site and operator language preferences. [Manual language catalog installation](TRANSLATING.md#install-a-polish-catalog-locally)
6. Check a previously known customer, native private notes and refund information after indexing. Records entered only in the previous plugin need to be recorded again if they are still needed. Review earlier privacy and matching exclusions before using the new index. An order whose identifying data remains in WooCommerce can be indexed again without its old CRW exclusion.

A rollback to the old plugin's internal state requires a matching, verified backup. A database restore also rolls back WooCommerce activity after the backup time. Coordinate any approved restore with the site's operator to preserve newer orders and payments.
