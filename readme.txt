=== Customer Reliability for WooCommerce ===
Contributors: piotr-pesta
Tags: woocommerce, customer history, order history, refunds, order notes
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.0.3
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

See repeat purchases, private notes, refunds, and recorded issues in the WooCommerce order admin.

== Description ==

**Know your customers before you ship.**

Review a customer's earlier purchases without leaving the WooCommerce order screen. Customer Reliability helps you find returning customers, including people who checked out as guests, and shows the order details that support each match.

See positive or mixed purchase history from the order list. Open an order to read earlier private notes, review full or partial refunds recorded by WooCommerce, or look up subsequent orders. If a shipment or return needs follow-up, record what happened with an optional private description. Normal order processing requires no additional steps.

**What store staff can do**

* See positive and mixed purchase histories, with counts for checked orders.
* Review related orders and their private notes within their existing WooCommerce permissions.
* Record an observed issue and an optional private description. A return-related issue is available for recording concrete problems.
* Exclude an incorrect link between two orders and restore it later.
* Set history and retention periods and follow the progress of the background index.

**Indexing**

WooCommerce > Settings > Customer history shows the progress of the initial scan. WordPress runs the work in short batches and keeps its place between runs. Activity on the site and the host's WP-Cron setup affect how quickly it finishes. Subsequent changes enter the background index incrementally. The order screen indicates when the available history is incomplete.

**Privacy**

The plugin processes data within WordPress. It sends no order or customer information to external services. It keeps keyed hashes of normalized matching signals, order IDs and timestamps, index state, staff-recorded events, and manual link corrections. A separate key is generated for each site. WordPress privacy tools can export and erase eligible CRW records for account holders and guests with the exact billing email. Access to source order notes remains subject to WooCommerce order permissions.

Staff should record only the information needed to handle the order. Event descriptions and provenance markers follow the configured retention periods. The store's own backup policies still apply. Review these settings when describing the store's use of customer data in its privacy policy.

**Requirements and compatibility**

* WordPress 7.0 or later and WooCommerce 11.2.2 or later. Use current security updates for your WordPress branch.
* PHP 8.3 or later with intl and mbstring. Private history continuations use Sodium or the compatible API shipped with WordPress.
* MySQL or MariaDB with InnoDB and `GET_LOCK`. The release was tested with MySQL 8.4 and MariaDB 12.3.
* Tested through WordPress 7.2 and WooCommerce 11.3.2 with both High-Performance Order Storage (HPOS) and the legacy posts-based order storage.

**Source code and builds**

The [source tag for 1.0.3](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/tree/v1.0.3) is the reference for the release builder, locked dependencies and [instructions for reproducing the installation ZIP](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/blob/v1.0.3/BUILD.md).

**Translations**

WordPress loads available language packs from its shared plugin languages directory. The installation ZIP uses English source strings and distribution through WordPress.org language packs.

== Installation ==

**Updating from 1.0.2**

Update the active plugin normally. Your settings, index, private records and pending updates are preserved. Uninstalling deletes plugin data.

**Moving from 1.0.1 or earlier**

Back up the site and uninstall the earlier release using WordPress's Delete action while that release is still installed. This deletes the previous plugin's index, settings, recorded events, matching corrections and other plugin data. WordPress accounts and WooCommerce orders, refunds and notes are retained. Install the current release as a fresh plugin, configure it and let it build a new index. Replacing the earlier ZIP in place is unsupported.

1. Install and activate WooCommerce if it is not already active.
2. Install and activate Customer Reliability for WooCommerce. WordPress can also install the release ZIP through Plugins > Add New Plugin > Upload Plugin.
3. Open WooCommerce > Settings > Customer history to check indexing and review the retention settings.
4. Open WooCommerce > Orders. Use the Customer history column or open an order to view its history panel.

== Frequently Asked Questions ==

= Does it work with guest orders? =

Yes. The plugin can match purchases made by guests using normalized order details. The panel separates stronger matches from possible matches and shows the evidence it used.

= Does it support HPOS? =

Yes. It supports both HPOS and the legacy posts-based WooCommerce order storage.

= Why can the initial scan take a while? =

The scan works in small batches to limit load on the store. A larger order history or infrequent WP-Cron runs can make it take longer. The settings screen shows the most recent progress.

= Does indexing affect checkout? =

Checkout uses the normal WooCommerce flow. The initial scan runs in the background. New orders and changes to matching signals, eligibility or order dates enter the update queue.

= Does the plugin block customers or change their payment options? =

No. Staff use the panel to review order information and record observations. WooCommerce continues to handle checkout, payments, and fulfilment.

= Who can read private order notes? =

Only staff who can use the order administration tools and edit the specific source order can see its private notes. Customer-facing notes stay in the native WooCommerce workflow.

= Does it send data outside the store? =

The plugin performs its work locally and uses translation files already installed on the site. It includes no telemetry or remote customer verification.

= How are full and partial refunds shown? =

The plugin sums recorded WooCommerce refunds for each order and compares them with the original total in that order's currency. A refund with inconsistent or missing data is marked as having an unknown scope. Staff can separately record an observed problem with a return.

= What does a green Returning badge mean? =

The checked earlier orders were completed with no recorded refunds or problems in the available history. The search depends on the data, permissions, and retention window of the store.

= What if a match is wrong? =

Use Exclude match in the order panel. You can restore the link later from Excluded matches. The correction applies to that pair of orders.

= Can it identify all historical system messages? =

Older order notes may lack origin metadata or use a translation that is no longer installed. Uncertain messages remain visible. Confirmed routine notes can be expanded from their group. Private note text stays in the language and form in which it was recorded.

= What happens on deactivation or uninstall? =

Deactivation pauses the index and keeps the plugin's data. Uninstalling removes the plugin's index, settings, event records, corrections, and note-origin markers. WooCommerce retains its original orders, notes, refunds, and customer data.

== Screenshots ==

1. The WooCommerce order list shows returning customers and orders that warrant a closer look.
2. The order panel summarizes completed earlier purchases and shows the evidence for each match.
3. Mixed purchase history shows full and partial refunds alongside completed orders.
4. An order with a recorded issue shows the staff description and a private note from an earlier order.
5. Staff can choose an issue category and add an optional private description.
6. Open subsequent orders from the history panel when you need them.
7. Follow the background index as WordPress checks existing orders.
8. Adjust the history period and retention settings from WooCommerce.

== Changelog ==

= 1.0.3 =
* Keep matching signals ready when an order update only changes operational data such as status or payment method.
* Keep unrelated histories available during small updates and flag searches that may be incomplete.
* Process queued changes in short batches within the existing WP-Cron time budget.

= 1.0.2 =

* Sanitize and validate request nonces before calling the WordPress verifier.
* Use the custrefo prefix throughout the plugin, including database resources, admin controls and the event category action.
* Moving from 1.0.1 or an earlier release requires uninstalling that version with its own uninstall procedure before installing 1.0.2. This removes old plugin data. WordPress and WooCommerce records are retained.

= 1.0.1 =

* Sanitize newly entered and edited issue descriptions as plain text while preserving their registration dates.
* Use WordPress table defaults on new installations and report blocked setup during activation.
* Declare the verified WordPress 7.0 minimum and limit dependency notices to related administration screens.
* Use the WordPress language-pack directory for translations.

= 1.0.0 =

* Prepare the first public release with the existing order history, note provenance, event registry, refund summaries, and privacy tools.
* Follow WooCommerce price formatting and show currency codes where symbols are ambiguous.
* Use WordPress translation loading and keep the Polish catalog usable in ZIP installations and multisite.
* Supply source build metadata and remove production hooks used only in benchmarks.
