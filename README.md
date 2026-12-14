# Customer Reliability for WooCommerce

![Know your customers before you ship.](branding/github/readme-banner.png)

**Know your customers before you ship.**

Review earlier purchases from the WooCommerce order screen, including purchases placed as a guest. The panel shows the evidence behind each match, earlier private notes, and full or partial refunds. The order list summarizes positive and mixed purchase histories. Staff can record an observed issue and add a private description.

Customer Reliability works with HPOS and the legacy WooCommerce order store. It processes data locally without telemetry. Match quality depends on the available order details, and the panel shows when the history is incomplete.

Version 1.0.3 supports WordPress 7.0 or later with WooCommerce 11.2.2 or later.

**Updating from 1.0.2** works through the normal plugin update process. Leave the plugin installed to preserve its index, settings, private records, privacy exclusions and pending work. [Upgrade instructions](docs/UPGRADING.md)

> **Version 1.0.2 requires a fresh installation.** If you use 0.x, 1.0.0 or 1.0.1, back up your site and run the previous version’s own uninstaller before you install 1.0.2. Reapply your settings and let the plugin rebuild its index. Uninstalling removes the earlier plugin’s internal data, including recorded events, matching corrections and privacy exclusions. The original WooCommerce data stays in place. [Upgrade instructions](docs/UPGRADING.md)

- [Installation, compatibility, privacy and FAQ](readme.txt)
- [Download the 1.0.3 installation ZIP](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/releases/download/v1.0.3/customer-reliability-for-woocommerce-1.0.3.zip) · [Manifest and checksum](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/releases/tag/v1.0.3)
- [Build and dependency isolation](BUILD.md)
- [Translations and language packs](docs/TRANSLATING.md)
- [Run the local tests](docs/TESTING.md)
- [Public PHP event category contract](docs/EVENT-CATEGORIES.md)
- [Report a security issue](SECURITY.md)
- [Brand assets and reproduction](branding/README.md)
- [Screenshots from the WooCommerce admin](wordpress-org/assets/)
- [License](LICENSE)

The initial index uses WP-Cron. Open **WooCommerce > Settings > Customer history** to review indexing progress and retention. Use **WooCommerce > Orders** to open the history of an order. The order and its history remain subject to the store's WooCommerce permissions. Routine changes such as completing an order usually keep the history ready. A search that could miss a pending change displays a limited result until the index catches up. [Indexing and verification](docs/TESTING.md#incremental-indexing-in-103)

The GNU GPL version 3 or later covers this project. The distribution includes readable, namespaced libphonenumber code and numbering data with its Apache 2.0 license and attribution.

Created by [Piotr Pesta](https://profiles.wordpress.org/piotr-pesta/).
