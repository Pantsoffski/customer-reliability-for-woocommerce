# Visual identity

Customer Reliability for WooCommerce uses a white shield and customer silhouette on a rounded navy square, with a circular green check. Use the supplied mark with its original proportions. The wordmark can wrap to two lines with “for WooCommerce” on the second line.

**Know your customers before you ship.**

| Role | Color |
| --- | --- |
| Deep navy | `#091824` |
| Lighter navy | `#193A54` |
| Text on navy | `#F7FAFC` |
| Tagline | `#D7E5EF` |
| Confirmation accent | `#29DC83` |

Use the mark without lettering for icons. Leave its rounded corners transparent. Let the title and tagline sit beside the icon with clear space. The decorative line and frame in the banners stay secondary to the title. The lockup uses Segoe UI.

## Reproduce the exports

The [reference rasters](reference/) preserve the supplied artwork's pixels. The banner reference informs the composition. The renderer crops the approved icon, removes the outside margin and shadow, and creates the banners from a shared layout. Both WordPress.org banner sizes use the same CSS composition at device scales 1 and 2. The layout and the source rasters stay available in the repository.

Use Node.js, Playwright Core 1.58.2 and Chromium-based Microsoft Edge. The reference render used Edge 158.0.4370.45 on Windows with Segoe UI. Point `CRW_PLAYWRIGHT` to the installed `playwright-core` module and `CRW_EDGE` to the browser executable.

```sh
node branding/render.mjs
node branding/render.mjs --preview
```

The first command writes the icons and banners. For the second command, retain the eight catalog screenshots in [wordpress-org/assets](../wordpress-org/assets/) or regenerate them with the [local WooCommerce test](../docs/TESTING.md). The second command also generates the visual review sheet.
