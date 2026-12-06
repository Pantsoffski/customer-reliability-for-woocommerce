# Customer Reliability for WooCommerce

![Know your customers before you ship.](branding/github/readme-banner.png)

**Know your customers before you ship.**

Review earlier purchases from the WooCommerce order screen, including purchases placed as a guest. The panel shows the evidence behind each match, earlier private notes, and full or partial refunds. The order list summarizes positive and mixed purchase histories. Staff can record an observed issue and add a private description.

Customer Reliability works with HPOS and the legacy WooCommerce order store. It processes data locally without telemetry. Match quality depends on the available order details, and the panel shows when the history is incomplete.

Version 1.0.1 supports WordPress 7.0 or later with WooCommerce 11.2.2 or later.

- [Installation, compatibility, privacy and FAQ](readme.txt)
- [Download the 1.0.1 installation ZIP](https://github.com/Pantsoffski/customer-reliability-for-woocommerce/releases/tag/v1.0.1)
- [Build and dependency isolation](BUILD.md)
- [Translations and language packs](docs/TRANSLATING.md)
- [Run the local tests](docs/TESTING.md)
- [Public PHP event category contract](docs/EVENT-CATEGORIES.md)
- [Report a security issue](SECURITY.md)
- [Brand assets and reproduction](branding/README.md)
- [Screenshots from the WooCommerce admin](wordpress-org/assets/)
- [License](LICENSE)

The initial index uses WP-Cron. Open **WooCommerce > Settings > Customer history** to review indexing progress and retention. Use **WooCommerce > Orders** to open the history of an order. The order and its history remain subject to the store's WooCommerce permissions.

The GNU GPL version 3 or later covers this project. The distribution includes readable, namespaced libphonenumber code and numbering data with its Apache 2.0 license and attribution.

Created by [Piotr Pesta](https://profiles.wordpress.org/piotr-pesta/).
