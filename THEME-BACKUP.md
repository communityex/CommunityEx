# Theme data from an offline backup

## During a web import

**Administration → Import forums** converts supported Invision design settings alongside the forum. Preview the theme count and default. **Use the original default theme** activates one identifiable default after you apply. All other designs remain private. **Skip all theme imports** lets you defer design work. Enable GD and fileinfo in the worker and select the approved forum root for supported logo files. Review the artwork and any missing assets in **Appearance**. Unavailable templates, arbitrary CSS and executable code are excluded. A converted design may need visual adjustments.

### Custom branding from a SQL backup

The importer also recognizes a limited set of static color values, embedded logo and banner data and plain HTTPS links from a custom header. It reads data without running the old theme. Check the proposed header hostnames before applying. The destination may still belong to the original site. A header link can point to a payment service even with checkout disabled in CommunityEx.

Use the original default design in a [complete migration](MIGRATION.md#one-job-for-invision-4-and-5) or select it explicitly in Advanced settings. Review the name, colors, header links and enabled designs afterward. CommunityEx renders the result with its own templates. Scripts, arbitrary CSS rules and dynamic header components do not transfer.

## Standalone import

**Support heading link** in **Administration → Appearance** controls the clickable heart and caption. A matching imported store category opens the local Donate page with both available options. The one-time and yearly buttons open their respective products. Earlier imports with a missing heading URL use the category of a visible mapped donation button. Other valid HTTPS destinations open in a separate tab.

The optional `theme-backup` command creates disabled designs in **Administration → Appearance**. Your default theme and existing member choices remain unchanged. Use a private rehearsal installation and back up its database first.

```sh
php console.php theme-backup 5 /private/backup.sql.gz
php console.php theme-backup 5 /private/backup.sql.gz --logos /private/brand-images
php console.php theme-backup 5 /private/backup.sql.gz --logos /private/brand-images --apply
```

Use `4` for a version 4 source. Supply any SQL table prefix immediately after the filename. Keep `--apply` last. Each preview rolls back. Review the counts of supported designs, adjustments and missing logos before applying. Source theme IDs already staged in this database are skipped on subsequent runs. To repeat with different artwork or another source, use a restored copy.

## What transfers

The reader selects data from `core_themes`, `core_theme_settings_fields`, `core_theme_settings_values` and `core_theme_editor_settings`. It considers recognized JSON settings, theme-specific scalar defaults, matching field overrides and supported parent values. It discards an invalid inheritance chain and checks the theme's own settings instead.

Supported design choices include the light and dark page, card, text, link and button colors, standard font families, spacing presets, corner radius and layout width. A recognized default scheme selects the closest built-in layout. The regular CommunityEx palette converter fills missing swatches and adjusts contrast for readability. Designs with no supported settings or approved artwork are skipped.

The transfer excludes source templates, scripts, stylesheets, plugins, remote fonts, arbitrary style declarations, layout engines, visibility rules and default selections. Version-specific and custom theme fields may be unsupported. Review each design at different viewport sizes and in light and dark mode before offering it to members.

## Local logos

Without `--logos`, the importer reads no logo files. To include logos, give an absolute, dedicated local folder containing copies of approved raster assets in the relative layout named by the backup. Keep this separate from the database, backup and application directories. Never supply a broad directory containing private files. Select only artwork you intend to display.

The importer tries the front logo and alternate light, dark or mobile versions. It stores a single logo per design. It rejects URLs, links, traversal, unsupported file types and mismatched data. With GD and fileinfo enabled, JPEG, PNG, WebP and GIF inputs up to 2 MiB are decoded and normalized to a single static image. Metadata and animation frames are discarded. Original files remain unchanged.

After applying, use **Appearance** to preview each disabled theme, adjust colors or artwork and decide which designs to enable. Run `php ThemeBackupTests.php` for a synthetic check. With GD enabled the tests also verify logo normalization and its private preview.
