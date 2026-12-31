# Changelog

All notable changes to `laravel-filament-voight` will be documented in this file.

## Unreleased

### Added 2026-12-31
- Upgrade boards: comments on cards. Publish and run the new `create_voight_board_card_comments_table` migration, add `voight-board-card-comment` to a published `morph_map` and rebuild the panel theme.
- Upgrade boards: the owner adds, renames, orders and removes own columns between *In progress* and *Done*. Cards in a removed column go to *In progress*. Automatic moves treat an own column as *In progress*. Publish and run the new `add_custom_columns_to_voight_boards_table` migration and rebuild the panel theme. `BoardService::moveCard()` now takes the column as a string.
- Upgrade boards made from a vulnerability move their cards after a scan: to *Done* when every production environment is fixed, to *In progress* when only a part is fixed, and out of *Done* when the vulnerability comes back in production. Voight now keeps, per environment, when a vulnerability was first seen, last seen and fixed. It counts as fixed only after a newer lock file that was read in full. Cards show their history and the tags of the project. Publish and run the new `create_voight_environment_vulnerabilities_table` and `create_voight_board_card_moves_table` migrations, add the new models to a published `morph_map`, rebuild the panel theme and restart the queue workers.

### Fixed 2026-12-31
- A failed or running audit run no longer hides the findings of the last completed run (open findings, widgets, package page, boards, audit summaries, MCP). Queue workers no longer reuse the current audit runs of an earlier job.
- A corrupt `composer.lock`, `package-lock.json` or `yarn.lock` now gives a warning on the sync instead of reading as an empty lock file.

### Added 2026-12-30
- Upgrade boards: create a kanban board from the filtered installations of a package or from selected projects, share it with panel users, and move each project from *To do* to *Done*. Cards show the installed versions and whether the project is still affected. Boards can be archived (read-only) and restored; only the owner and the members can open one. Publish and run the new `create_voight_boards_table`, `create_voight_board_project_table` and `create_voight_board_user_table` migrations, and rebuild the panel theme.

### Added 2026-12-18
- MCP: search customers (`list_customers`) and create them (`create_customer`, refuses a name that exists). Customers are shared across teams, so every MCP user finds all of them; register a policy for the customer model (`viewAny`, `create`) to restrict this.

### Changed 2026-12-18
- MCP `create_project` takes a `customer_id` (from `list_customers`) instead of a `customer` name; passing `customer` is an error.

### Added 2026-12-11
- New-vulnerability alerts: an *Alert settings* tab on the vulnerabilities list holds alert settings (email or Slack, minimum severity, package types) that send one message for every vulnerability Voight sees for the first time, with the projects it affects, whether or not those projects have alert settings of their own. The alerts go out after the nightly scan, so the project list is complete; a vulnerability first found by a deploy scan waits for it. Muted projects are left out. Two new events: `NightlyScanCompleted`, fired when the nightly scan has recorded its results (the alerts hang on it), and `VulnerabilityDiscovered`, fired when a scan writes a new vulnerability (a hook for the host). Publish and run the new `add_scope_to_voight_alert_settings_table` and `add_alerted_at_to_voight_vulnerabilities_table` migrations; the latter marks the vulnerabilities already known as alerted.

### Added 2026-11-27
- Auto-tag rules: save a filtered list table as a rule on a tag, and the tag follows the query (added when records match, removed when they stop, hand-set tags untouched). Rules re-run after changes, syncs and scans (queued `RunTagRulesJob`) and nightly (`voight:run-tag-rules`); failing rules are flagged and stop running until retried. Manage them on the new tag page. `list_tags` reports `rule_count` and `auto_usage_count`. Publish and run the new `create_voight_tag_rules_table`, `create_voight_tag_rule_matches_table` and `add_is_manual_to_voight_taggables_table` migrations.

### Added 2026-11-26
- Tags: curated tag types (single or multi value, limited to some models or all) with their tags, on projects, environments, customers, packages and vulnerabilities. Assign them per record or in bulk, filter on them in every table (also through related models), and read and assign them over MCP (`list_tags`, `assign_tags`, `tags` filters). Requires `spatie/laravel-tags` (and `spatie/laravel-translatable`); publish and run the new `create_voight_tag_types_table`, `create_voight_tags_table` and `create_voight_taggables_table` migrations.

### Changed 2026-11-27
- Version filters, counts, paging and sorting run in SQL on new sortable version key columns (`voight_environment_packages.version_sort`, `voight_audit_findings.installed_version_sort`, `voight_environment_system_details.php_version_sort`). Publish and run the three new migrations; they fill the keys of existing rows.
- New `php artisan voight:rebuild-version-keys` recomputes the keys. Run it after any release that changes the version key rules.
- Custom model classes for installed packages, audit findings or system details must use the new `HasVersionKeys` trait.
- `1.0` now equals `1.0.0` in version filters (was lower).
- Composer branch aliases such as `7.4.x-dev` fall inside `>=7.4 <7.5`. `dev-main` and git dependencies never match a version range and sort last.
- Pre-releases follow semver order (`beta.2 < beta.10`, `RC2 < RC10`); Composer `-p1` patches sort after the release.
- Version filters on bounds that are not versions (e.g. `dev-main`) are rejected.
- MCP `find_package_usage` groups, counts and pages in SQL.
- Project table: the Laravel/Filament and PHP version columns sort by full version (was major.minor).

### Changed 2026-11-26
- Every icon is configurable. Icons are cases of the new `VoightIcon` enum, exposed as Filament icon aliases (`voight::…`) and overridable via the new `icons` config key or `FilamentIcon::register()`. `php artisan voight:icons [--json]` lists them with a description of each.
- **Breaking:** the package enums' `icon()` / `getIcon()` return `string | BackedEnum | Htmlable` instead of `string`; `McpClient::$icon` is widened the same way.
- **Breaking:** package resources and relation managers no longer declare `$navigationIcon` / `$icon`; subclasses override `getNavigationIcon()` / `getIcon()` instead.

### Changed 2026-10-15
- Environments can receive a server snapshot (PHP, OS, database, Laravel `about`) via `POST /api/voight/system-details`. The snapshot is stored in the new `voight_environment_system_details` table with indexed PHP / Laravel / Filament / Livewire versions; publish and run the `create_voight_environment_system_details_table` migration.
- `voight:push-system-details` collects PHP/server values through a signed loopback request to the app's own web server (`push.loopback_url` / `VOIGHT_PUSH_LOOPBACK_URL`), falling back to the CLI, and reports richer server data (limits, php.ini, Xdebug/OPcache, load, CPU cores, commit, PHP user).
- New environment detail page (nested under the project) and a global Environments list with version filters. The page shows stat cards, Laravel / Server / Extensions tabs and a Copy as Markdown action.
- New `voight:push-system-details` command (scheduled daily when `VOIGHT_API_BASE_URL` is set) pushes that snapshot from the monitored app, using the new `push` config section.
### Changed
- **Breaking:** OSV scans are asynchronous. Requires the matching
  `voight-osv-scanner-lambda` release; `VOIGHT_SCANNER_URL` must point to the
  lambda's `ScansUrl` output (`…/scans`) and `VOIGHT_SCANNER_PACKAGES_URL` is removed.
  A queue worker is required.
- A failed nightly batch is retried on its own instead of re-running the whole sweep.
- A failing scan records one failed audit run instead of one per attempt.

### Added
- Bun `bun.lock` files (Bun 1.2+) are parsed and sent to the OSV scan instead of being
  skipped with an "unsupported lockfile" warning. Run `php artisan voight:reprocess-lockfiles`
  after upgrading to import the stored ones. The binary `bun.lockb` is not supported.
  **Requires the `voight-osv-scanner-lambda` release that accepts `bun.lock`; deploy the
  lambda first.** Environments with a git or tarball dependency in `bun.lock` are scanned
  nightly via `/locks` instead of the deduplicated `/packages` sweep. If you published the
  config, add `bun.lock` to `lockfiles.allowed_names` for `voight:sync-lockfile`.
- Yarn Berry (v2+) `yarn.lock` files are parsed: their packages, dependency graph and
  vulnerabilities are stored instead of being skipped with a "Yarn Berry lockfile"
  warning. Run `php artisan voight:reprocess-lockfiles` after upgrading to import the
  Berry lockfiles already stored. `symfony/yaml` is now a direct dependency.
- `lockfile_unreadable` sync warning for a lockfile that cannot be parsed; only that
  file is skipped.
- `voight_osv_scans` and `voight_nightly_sweeps` tables (publish and run migrations).
- Signed scanner callback route `voight.scans.callback`
  (`VOIGHT_SCANNER_CALLBACK_SECRET` must equal the lambda's `CALLBACK_SECRET`, min 32
  characters; `VOIGHT_SCANNER_CALLBACK_URL` optional, non-https URLs disable callbacks).

## 1.0.0 - 202X-XX-XX

- initial release
