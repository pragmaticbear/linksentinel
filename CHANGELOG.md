# Changelog

All notable changes to LinkSentinel are documented here. This project adheres to
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and uses
[Semantic Versioning](https://semver.org/spec/v2.0.0.html). The canonical
WordPress.org changelog lives in [`readme.txt`](readme.txt).

## [Unreleased]

### Fixed
- Links that work are no longer rewritten. Query strings, page numbers and URLs
  that merely end in a category slug were being treated as permanent redirects.
- Redirects to another site keep their full address and are always queued for
  review instead of being applied automatically.
- A redirect chain is only fixed automatically if every hop is permanent.
- `http` to `https` redirects are followed instead of being reported as loops.
- Root-relative links on subdirectory installs are checked at the right address.
- Scheduled scans no longer strip embeds, forms or scripts from posts they fix,
  or overwrite an edit made while the scan was running.
- Links are marked resolved only once the post has been saved.
- Resolve All finishes when a queued link belongs to a deleted post.
- Only the `href` of links is replaced. Scripts, inline handlers, comments, code
  samples, other attributes and URLs that differ in letter case or a trailing
  slash are left alone.
- Links are found however their `href` is written: unquoted, padded with spaces
  or with `&#038;`. One that still cannot be updated stays pending instead of
  being marked resolved, and no longer blocks the rest of Resolve All.
- Resolve Now and Change update every copy of the link in the post. Only the
  first was changed before, and the others were never shown again.
- `/page` and `/page/` are tracked as separate links.
- Links inside HTML comments are no longer reported.
- Relative and protocol-relative redirect targets are followed correctly.
- Redirects that loop or never end no longer offer a destination to apply.

### Changed
- Fixed posts keep a revision from before and after the change, keep their
  modified date, and no longer trigger `save_post`. The "before" copy needs
  WordPress to keep at least two revisions for that post type. Use the
  `link_sentinel_post_content_updated` action to react to a fix.
- Upgrading clears the Pending Redirects list, since it may contain wrong
  destinations. Run a scan to rebuild it. Broken and resolved links are kept.

### Removed
- `Link_Sentinel_Scanner::canonical_internal_url()` and
  `normalize_url_for_replacement()`, and the `$limit` argument of
  `replace_href_value()`.

### Added
- Integration tests in `tests/run.php`.

## [5.8]

### Changed
- Renamed every stored option, transient, custom database table, cron event,
  AJAX/admin-post action, nonce, and the localized admin script object to the
  unique `link_sentinel_` / `LinkSentinel` prefix, replacing the short legacy
  prefix. Existing installs start with a fresh scan history; re-run a scan to
  repopulate.

### Removed
- Legacy hook aliases retained in 5.6. Use the `link_sentinel_*` names.
- Runtime `error_reporting()` adjustments in the scanner; PCRE failures are
  still detected via `preg_last_error()`.
- Dead migration and cleanup code for the pre-consolidation per-scan options and
  the retired nightly-scan cron hook; the consolidated scan-state option is now
  the only persisted scan progress.

## [5.7]

### Changed
- Renamed the plugin to "LinkSentinel - Internal Link and Broken Link Scanner"
  for a clearer, more descriptive listing. No functional changes.

## [5.6]

### Changed
- Public hooks renamed to the `link_sentinel_*` prefix (e.g.
  `link_sentinel_follow_external_redirects`); legacy aliases were retained for
  back-compat (removed in 5.8).
- Global bootstrap and uninstall functions renamed to the `link_sentinel_`
  prefix.
- Debug logging is now gated behind `WP_DEBUG`.
- Removed the manual `load_plugin_textdomain()` call; WordPress ≥ 4.6 loads
  translations automatically.

### Fixed
- WordPress Plugin Check compliance: escaped remaining admin output, added
  translators comments and ordered i18n placeholders, unslashed and sanitized
  all request input, and documented/justified direct custom-table queries.
- Declared compatibility with WordPress 7.0 in `readme.txt`.

## [5.4]

### Added
- First public, open-source release under GPL-2.0-or-later.
- Translation template (`languages/link-sentinel.pot`) and tidied translatable
  strings for full internationalization support.

### Changed
- Improved inline documentation across the codebase.

### Security
- Reviewed and hardened AJAX handlers and database queries.
- Added direct-access guards to all PHP files.

## [5.2.2]

### Fixed
- Race condition where manually fixed broken links would become "stuck" in the
  pending queue during subsequent scans.
- Infinite redirect loops, via improved URL normalization.

### Changed
- Enhanced scanner logic to prevent re-logging manually resolved links regardless
  of resolution status.
- Optimized duplicate-detection queries for better performance.

## [5.0.1]

### Added
- Batch processing for manual scans.
- Auto-fix for permanently redirected links (301/308).
- Review queue for temporary redirects and broken links.
- Scheduled scans with timezone-aware cron control.
- Dashboard with progress indicators and CSV export.

## [4.6] - 2025-11-17

### Added
- Resolve All batching controls in settings (checkbox gating, custom
  links-per-batch, and cooldown inputs) to prevent rate limits.
- Shared preference helper so PHP and JavaScript stay in sync when honoring user
  pacing choices.

### Changed
- Resolve All localization, timers, and AJAX handler now respect saved
  batch/cooldown limits.

## [4.4] - 2025-11-17

### Added
- A throttled mode for hosts with strict rate limits — single-item batches,
  longer pacing, and tighter server-side throttles to prevent 429 errors.
- Resolve All diagnostics in the browser console.

### Changed
- Resolve All batching now self-tunes based on step durations and memory ceilings;
  logging hardened with safer output buffering.

## [3.5] - 2025-11-12

### Added
- Timezone-aware scheduled scans with daily/twice-daily/weekly frequency controls.
- Progress indicators, scan history, and concurrency protection between manual and
  scheduled runs.

## [1.9] - 2025-10-22

### Added
- "Resolved By" tracking for manual actions, plus table wrapping fixes and
  accountability improvements.
