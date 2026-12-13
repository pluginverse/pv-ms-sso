---
title: "Plan: Code-configured settings and signing key"
description: Add zero-DB short-circuit filters for network SSO settings, SAML settings, and HMAC signing keys, hide code-managed admin forms, and surface config sources in WP-CLI.
status: in-progress
date: 2026-12-13
size: bounded
specs: ["single-sign-on", "saml-sso"]
---

## Intent

Enterprise multisite deployments want to configure SSO in code (making settings dynamic, version-controlled, and environment-safe across DB syncs), avoid database queries for configuration, and load secrets from vault functions on platforms where `wp-config.php` cannot be customized ([decision 0018](../decisions/0018-configure-sso-from-code-via-short-circuit-filters.md)). When configuration is managed in code, showing an editable `Settings → SSO` admin screen confuses operators because saving has no effect.

Success: `pv_ms_sso/settings`, `pv_ms_sso/saml_settings`, and `pv_ms_sso/signing_key` short-circuit before any option lookup, writes never persist filtered values to the database, `Settings → SSO` is not registered when `pv_ms_sso/settings` filters the current network, partial SAML/key code configuration hides only those forms, and `wp pv-ms-sso status` reports configuration sources and SAML SP URLs.

## Acceptance criteria

- Returning an array from `pv_ms_sso/settings` merges over defaults without calling `get_network_option()` or querying the database; returning `null` falls back to stored options (per network).
- Returning an array from `pv_ms_sso/saml_settings` merges over defaults (including certificate collapsing) without calling `get_network_option()` or querying the database; returning `null` falls back to stored options.
- Returning a valid 64-character lowercase hexadecimal string from `pv_ms_sso/signing_key` supplies the HMAC key for that identity site without checking `PV_MS_SSO_KEY` or calling `get_blog_option()`; returning `null` falls back to `PV_MS_SSO_KEY` / legacy constant, then the database.
- Invalid non-null returns from any of the three filters emit `_doing_it_wrong()` and fall back safely (never accepting malformed keys or non-arrays).
- `Settings::save()`, `SamlSettings::save()`, and `KeyStore::rotateForBlog()` refuse database writes with `_doing_it_wrong()` when the target network or identity site is filtered; `save()` merges partial updates over raw stored options, never filtered runtime values.
- `SettingsPage::register()` skips `add_submenu_page()` when `pv_ms_sso/settings` returns an array for the current network, and registers the page when no filter is attached or the filter returns `null` for that network.
- Direct calls to `SettingsPage::render()` when `pv_ms_sso/settings` is active render no editable forms and refuse POST submissions without modifying the database.
- When only `pv_ms_sso/saml_settings` filters the identity site's network, `SettingsPage::render()` stays available, keeps the SP metadata and ACS URLs visible, warns if a filtered auto-provision role is unregistered, hides the SAML form behind a "configured in code" notice, and refuses `save_saml_settings` POSTs.
- When `pv_ms_sso/signing_key` supplies the key (or `PV_MS_SSO_KEY` is defined), `SettingsPage::render()` shows the key fingerprint, hides the Rotate key form with a source-accurate notice, refuses `rotate_key` POSTs, and invokes the signing key filter only once during render.
- `wp pv-ms-sso status` reports `(from filter)` / `(from wp-config constant)` sources and SP metadata/ACS URLs; `wp pv-ms-sso rotate-key` refuses rotation with an accurate message when the key comes from a filter or constant.

## Non-goals

- Per-field settings filters (whole-config short-circuit arrays avoid partial DB reads and ambiguous UI states).
- Process-lifetime static caching inside `Settings`, `SamlSettings`, or `KeyStore` (unsafe across `switch_to_blog()`, WP-CLI loops, worker runtimes, and dynamic filters).
- Hiding `Settings → SSO` when only behavioral/cosmetic filters such as `pv_ms_sso/dark_mode` or `pv_ms_sso/button_label` are attached.

## Design

- **`Settings`**: Add `SETTINGS_FILTER = 'pv_ms_sso/settings'`, `resolveForNetwork( int $networkId )` returning `array{settings, filtered}`, `isFilteredForNetwork( int $networkId )`, and `resolveIdpBlogIdFromConfigured( int $networkId, int $configuredIdpBlogId )`. Check `has_filter()` before `apply_filters()` so unfiltered calls cost one hash lookup. Update `save()` to refuse writes when filtered and merge over raw stored options.
- **`SamlSettings`**: Mirror `Settings` with `SETTINGS_FILTER = 'pv_ms_sso/saml_settings'`, `resolveForNetwork( int $networkId )`, `isFilteredForNetwork( int $networkId )`, and pure `settingsAreConfigured( array $settings )`. Update `save()` to refuse writes when filtered and merge over raw stored options.
- **`KeyStore`**: Add `SIGNING_KEY_FILTER = 'pv_ms_sso/signing_key'` and source constants (`SOURCE_FILTER`, `SOURCE_CONSTANT`, `SOURCE_DATABASE`). Add `resolveForBlog( int $idpBlogId )` returning `array{key, source}` in a single evaluation (so callers like `SettingsPage::render()` and `Commands::status()` invoke a vault-backed filter once, not twice), plus `configuredKeySource( int $idpBlogId )`. Keep `hasConfiguredKey( ?int $idpBlogId = null )` backward-compatible. Tighten hex validation regex to `/^[0-9a-f]{64}$/D` to reject trailing newlines from vault/file reads.
- **`SettingsPage`**: In `register()`, return early when `Settings::isFilteredForNetwork( get_current_network_id() )`. In `render()` and `handlePost()`, refuse all POSTs and omit forms if `Settings` is filtered, omit the SAML form and refuse `save_saml_settings` POSTs if `SamlSettings` is filtered for the IdP network, and omit the Rotate key form and refuse `rotate_key` POSTs if `KeyStore` has a filtered or constant key. Use `resolveForBlog()` and `resolveForNetwork()` so each filter runs at most once per render.
- **`Commands`**: Update `status()` to use `resolveForNetwork()` and `resolveForBlog()`, label filtered/constant sources, and display SP metadata and ACS URLs. Update `rotate_key()` to check `KeyStore::configuredKeySource( $idpBlogId )`.
- **`LoginScreen`**: Collapse the duplicate `hasCustomLabel()` + `customLabel()` call in `render()` into one `Settings::forNetwork()` lookup.

Runner-up: checking `has_filter()` alone in `SettingsPage::register()` without invoking the filter. It saves one callback on Network Admin when a filter is attached, but hides the settings page on networks for which a conditional/multi-network filter returns `null`. Checking `has_filter()` first and evaluating only when attached preserves zero cost for unfiltered installs while remaining accurate per network.

Tests: unit tests for pure `SamlSettings::settingsAreConfigured()`, integration tests in `tests/Integration/KeyStoreAndSettingsTest.php` (zero-DB query verification, precedence, invalid returns, blocked saves/rotations, ticket signing with filtered keys, SAML config with filtered settings) and `tests/Integration/SettingsPageTest.php` (menu registration hiding, per-network fallback, partial SAML/key UI suppression, single vault invocation per render, blocked POSTs).

## Spec delta

- `docs/specs/single-sign-on.md`: ADDED `pv_ms_sso/settings` and `pv_ms_sso/signing_key` short-circuit filters, menu suppression on `network_admin_menu` when `pv_ms_sso/settings` filters the network, source-accurate signing key notices and blocked saves/rotations, and WP-CLI source/URL reporting.
- `docs/specs/saml-sso.md`: ADDED `pv_ms_sso/saml_settings` short-circuit filter, SAML form suppression when filtered, and blocked saves.

## Docs impact

- `docs/guides/customizing.md`: document code-based configuration for network SSO, SAML settings, and filter/vault-backed signing keys (including returning `[]` from `pv_ms_sso/saml_settings` to skip SAML DB reads on non-SAML installs).
- `docs/guides/security.md`: document `pv_ms_sso/signing_key` alongside `PV_MS_SSO_KEY` under Keys.
- `README.md`: list `pv_ms_sso/settings`, `pv_ms_sso/saml_settings`, and `pv_ms_sso/signing_key` in the Hooks → Filters section and note code-based configuration.
- `CHANGELOG.md`: add `## [Unreleased]` Added entries.

## Decisions

- [0018: Configure SSO settings and signing keys from code via short-circuit filters](../decisions/0018-configure-sso-from-code-via-short-circuit-filters.md)

## Tasks

1. `src/Settings.php`, `src/SamlSettings.php`, `src/KeyStore.php`, `src/SettingsPage.php`, `src/Commands.php`, `src/LoginScreen.php`, unit + integration tests, specs, guides, README, and changelog. Commit: `feat(config): support code-configured settings and signing keys via filters`.

## Rulings

- [regex] Use `/^[0-9a-f]{64}$/D` in `KeyStore` so a 64-hex key with a trailing newline from a vault or secret file is rejected rather than silently accepted as a 65-byte key — matches `SessionCheck` — cost if wrong: low, misconfigured keys with trailing newlines emit `_doing_it_wrong()` until trimmed by the caller.
- [validation] Return `null` and emit `_doing_it_wrong()` when a filter returns an invalid non-null type/key, matching existing `PV_MS_SSO_KEY` behavior — avoids fatal errors while surfacing misconfiguration — cost if wrong: low, falls back to constant or database until fixed.
- [saml-ui] When `pv_ms_sso/saml_settings` is filtered and `auto_provision` is off, skip switching blogs to load identity-site roles on `SettingsPage` — avoids an unused `switch_to_blog()` when the role dropdown is not rendered — cost if wrong: low, role warning still runs when `auto_provision` is on.
- [cli] Include SP metadata and ACS URLs in `wp pv-ms-sso status` — operators hiding the settings screen still need those URLs when registering the SAML application — cost if wrong: low, extra log lines.

## Deferred

- None.
