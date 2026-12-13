---
title: "0018: Configure SSO settings and signing keys from code via short-circuit filters"
description: Add short-circuit filters for network SSO settings, SAML settings, and HMAC signing keys, and hide admin forms whose configuration comes from code.
status: accepted
date: 2026-12-13
decision-makers: "Spenser Hale"
---

## Context

Enterprise WordPress Multisite installations often manage plugin configuration in code and load secrets from a secret vault function in must-use plugins — including managed environments where `wp-config.php` cannot be edited to define PHP constants like `PV_MS_SSO_KEY`.

Before this decision, `Settings::forNetwork()` and `SamlSettings::forNetwork()` always read network options (`pv_wpms_sso` and `pv_wpms_sso_saml`) from `wp_sitemeta`, and `KeyStore::getForBlog()` only supported a single global `wp-config.php` constant (`PV_MS_SSO_KEY`) before falling back to `wp_options`. Keeping configuration in the database adds unnecessary option reads on login and REST paths, risks copying production IdP settings into staging during database syncs, and cannot support function-backed secret vaults. Leaving editable admin forms visible when configuration comes from code also misleads administrators because submitted changes have no effect.

## Options considered

1. **Rely on WordPress core `pre_site_option_*` / `pre_option_*` filters and `PV_MS_SSO_KEY`**: Zero database reads and no new plugin hooks. Couples user code to legacy internal storage names (`pv_wpms_sso`, `pv_wpms_sso_saml`, `pv_wpms_sso_key`), cannot supply signing keys via a function/vault without editing `wp-config.php`, and leaves the `Settings → SSO` screen visible and editable.
2. **Post-load or per-setting filters**: Allows overriding individual fields, but still queries the database whenever any field is unfiltered, adds many hook dispatches per lookup, and creates confusing half-editable admin forms.
3. **Three short-circuit whole-config filters (`pv_ms_sso/settings`, `pv_ms_sso/saml_settings`, `pv_ms_sso/signing_key`) with lazy UI suppression**: Each filter defaults to `null` and runs before any option read. Returning an array (or valid 64-character hex signing key) bypasses database reads completely, while returning `null` falls back to database storage (or `PV_MS_SSO_KEY` for keys) per network or per identity site. Hides the entire `Settings → SSO` submenu screen when `pv_ms_sso/settings` filters the current network, and hides only the SAML form or key rotation form when only `pv_ms_sso/saml_settings` or `pv_ms_sso/signing_key` is active.

## Decision

We will adopt option 3 — three short-circuit filters in the `pv_ms_sso/` namespace with lazy UI suppression — because it eliminates database reads for code-configured installs, supports secret-vault functions without editing `wp-config.php`, works per network and per identity site, and removes misleading admin forms.

Specifically:

- `pv_ms_sso/settings` (`?array $settings, int $networkId`, default `null`): evaluated before `get_network_option()`. Returning an array merges over plugin defaults without reading `wp_sitemeta` (omitted keys take code defaults, never stored database values). Returning `null` falls back to the stored option. Non-null, non-array returns emit `_doing_it_wrong()` and fall back.
- `pv_ms_sso/saml_settings` (`?array $settings, int $networkId`, default `null`): same contract for SAML settings, evaluated before `get_network_option()`.
- `pv_ms_sso/signing_key` (`?string $signingKey, int $idpBlogId`, default `null`): evaluated before `PV_MS_SSO_KEY` (and legacy `PV_WPMS_SSO_KEY`) and before `get_blog_option()`. Returning a valid 64-character lowercase hexadecimal string supplies the HMAC key with no database read; returning `null` falls back to the constant, then the database. Invalid non-null returns emit `_doing_it_wrong()` and fall back.
- Writes are blocked while filtered: `Settings::save()`, `SamlSettings::save()`, and `KeyStore::rotateForBlog()` refuse to write to the database with `_doing_it_wrong()` when the target network or identity site is filtered, and `save()` always merges partial saves over raw stored options rather than filtered runtime values.
- `SettingsPage::register()` checks `has_filter( Settings::SETTINGS_FILTER )` on `network_admin_menu` and only evaluates the filter for the current network when a callback is attached. When `pv_ms_sso/settings` returns an array for that network, the `Settings → SSO` submenu page is not registered (hiding both the menu link and direct page access). When only `pv_ms_sso/saml_settings` or `pv_ms_sso/signing_key` is active, the screen remains available and replaces only the corresponding form with a read-only notice while refusing POSTs for that section.

## Consequences

- Enterprise installs can manage all SSO settings and secrets in code or secret vaults with zero configuration database queries and zero editable GUI forms.
- Unfiltered installs pay only a constant-time `has_filter()` lookup (~50 ns) with no callbacks executed and no behavior change.
- Multi-network installs can mix code-configured and database-configured networks and supply distinct signing keys per identity site.
- When the admin screen is hidden, `wp pv-ms-sso status` is the primary inspection tool and reports the source of settings, SAML settings, and the signing key (filter, wp-config constant, or database) alongside the SAML SP metadata and ACS URLs.
- Non-SAML installs that configure `pv_ms_sso/settings` in code and also want zero `pv_wpms_sso_saml` reads can attach `add_filter( 'pv_ms_sso/saml_settings', '__return_empty_array' )`.
- The plugin avoids redundant filter calls within single resolution, render, and CLI status paths without introducing process-lifetime static caches; callbacks that perform remote vault I/O remain responsible for request-scoped memoization suited to their runtime.

## Revisit when

A deployment needs to configure Network SSO via `pv_ms_sso/settings` while still editing SAML settings in the network admin UI, or WordPress introduces a standard read-only API for code-managed network options.

## Links

- Spec: [Single sign-on](../specs/single-sign-on.md)
- Spec: [SAML SSO](../specs/saml-sso.md)
- Plan: [Code-configured settings and signing key](../plans/2026-12-13-code-configured-settings-and-signing-key.md)
