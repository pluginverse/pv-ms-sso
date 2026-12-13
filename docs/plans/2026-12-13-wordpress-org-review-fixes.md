---
title: "Plan: Address remaining WordPress.org pre-review findings"
description: Enqueue login/admin assets, bind SAML requests to the initiating browser, eliminate anonymous transient writes, guard single-site installs, enforce cross-network admin permissions, harden authorize headers, and clean release packaging and readme disclosures.
status: in-progress
date: 2026-12-13
size: architectural
specs: ["single-sign-on", "saml-sso"]
---

## Intent

The WordPress.org Plugin Directory pre-review of 0.3.1 (Dec 8) flagged inline `<style>`/`<script>` tags on the login screen, SAML login CSRF without browser binding, anonymous transient allocation in `LocalSessionBridge`, and SAML provisioning role validation. Three independent code reviews confirmed those defects and surfaced five additional directory blockers (single-site fatal on WordPress Playground, unguarded build/example files in the packaged `vendor/`, missing SAML external-services disclosure and broken relative link in `readme.txt`, ineffective cross-network super-admin checks on `SettingsPage`, and an inline `onsubmit` handler on key rotation) plus missing `no-store`/`no-referrer` headers on `/authorize` ticket redirects.

Role validation landed in `5cd7701` (decision 0017). This plan delivers every remaining fix cleanly in four focused commits so the next release ZIP is ready for WordPress.org re-submission and review reply.

## Acceptance criteria

- Login CSS and session-probe JS are enqueued through `login_enqueue_scripts` from static files (`assets/css/login.css`, `assets/js/login-probe.js`) with the same visibility rules as `LoginScreen::render()`, and `probe` JS enqueues only when the inline probe button renders; `LoginScreen::render()` emits no `<style>`, no `<script>`, and needs no `phpcs:ignore` annotations.
- Settings page key-rotation confirmation uses an enqueued script (`assets/js/settings-page.js`) hooked on `admin_enqueue_scripts` for the SSO settings screen only, with no inline `onsubmit` attribute.
- SAML `start` binds each `AuthnRequest` to an HMAC-signed `HttpOnly` cookie (`pv_wpms_sso_saml_req`, `SameSite=None; Secure` on HTTPS) with zero transient writes; `processSamlResponse()` rejects missing, tampered, expired, or mismatched cookies before XML-DSig validation and before claiming `JtiTable` (and does not burn a victim's request); `SamlFlow` also checks `Settings::isEnabled()` on identity-site SAML start/ACS.
- `StateStore` stores `{state, redirect_to, expires_at}` in an HMAC-signed `HttpOnly` cookie (`pv_wpms_sso_state`) with zero transient writes; `ClientFlow::callback()` verifies the signed cookie and clears it.
- `LocalSessionBridge::filterLoginRedirect()` signs a 60-second HMAC `init` token; `bridge_start` rejects unsigned/tampered/expired requests before reading user/site data and writes zero transients; `bridge_start` / `bridge_prove` / `bridge_complete` carry state via an HMAC-signed `HttpOnly` cookie + signed challenge token with zero transient writes and atomic `JtiTable` replay closure.
- `pv-ms-sso.php` guards runtime hooks and activation with `is_multisite()`, showing an admin notice on single-site installs instead of calling multisite-only functions.
- `SettingsPage` verifies super-admin membership on the **target** identity site's network (`site_admins` of `$idpNetworkId` or `$GLOBALS['super_admins']`) for cross-network SAML edits and key rotations (both UI and POST), and requires `action === 'save_settings'` rather than falling through on unknown actions.
- `AuthorizeEndpoint` sends `Cache-Control: no-store` and `Referrer-Policy: no-referrer` on all 302 redirect responses.
- `scripts/package.py` packages `assets/css/` and `assets/js/` (excluding `assets/icon.svg` and `assets/listing/`), strips non-runtime `vendor/` files (`build_phar.php`, `build-phar.sh`, `random_compat/dist/`, `psalm*`, `_toolkit_loader.php`, `*settings_example.php`, `phpunit.xml`), and verifies those paths are rejected if present.
- `readme.txt` discloses external SAML IdP communication under External Services and uses a full GitHub URL for `docs/guides/wordpress-org-review.md`; `docs/guides/wordpress-org-review.md` accurately documents the updated protections and `AuthorizeEndpoint` headers.
- PHPStan level 9, PHPUnit (unit + integration), Behat BDD, Python script tests, behavior trace, and Playwright HTTPS browser journeys (including `SAML-001` cross-site POST with `SameSite=None; Secure`) all pass.

## Non-goals

- Renaming the `PV\MsSso` PHP namespace (existing approved Pluginverse plugins use `PV\`, and renaming breaks existing Composer consumers).
- Changing persistent storage keys (`pv_wpms_sso`, `pv_wpms_sso_saml`, `pv_wpms_sso_key`) or SAML SP endpoints (Decision 0015).
- Adding single-site SSO support.

## Design

Four atomic commits, each shipping code, tests, specs, and docs together:

1. **Asset enqueueing (`feat(ui): enqueue login and settings assets`)**:
   - Extract `LoginScreen::buttonCss()` → `assets/css/login.css` and `LoginScreen::probeScript()` → `assets/js/login-probe.js`.
   - Add `assets/js/settings-page.js` for `form[data-pv-ms-sso-confirm]` submission confirmation.
   - Define `const PLUGIN_FILE = __FILE__;` in `pv-ms-sso.php` and hook `login_enqueue_scripts` (`LoginScreen::enqueueAssets`) and `admin_enqueue_scripts` (`SettingsPage::enqueueAssets`).
   - Print login buttons directly with escaped attributes/text in `LoginScreen::render()` to eliminate all `phpcs:ignore` lines in `src/LoginScreen.php`.
   - Include `assets/css` and `assets/js` in `scripts/package.py` in the same commit so the build never drops runtime assets.
2. **SAML browser binding & zero anonymous transients (`fix(security): bind SAML requests and remove anonymous transients`)**:
   - Implement [decision 0019](../decisions/0019-bind-sso-flows-with-signed-cookies-and-no-anonymous-transients.md) across `SamlProvider`, `SamlFlow`, `StateStore`, `ClientFlow`, and `LocalSessionBridge`.
   - Use compact HMAC-SHA256 base64url tokens (`payload.sig`) with purpose-separated keys derived from `KeyStore::getForBlog()`.
   - Update integration tests (`SamlFlowTest`, `SsoFlowTest`, `LocalSessionBridgeTest`), BDD (`JourneyContext`), and add regression tests for missing/mismatched SAML cookies, zero DB writes on anonymous starts, unsigned/tampered `bridge_start` requests, and client-state tampering.
3. **Multisite guard, cross-network permissions, and authorize headers (`fix(security): guard single-site installs and cross-network admin actions`)**:
   - Guard `pv-ms-sso.php` with `if ( ! is_multisite() )` + `single_site_notice()` on `admin_notices`.
   - Add `SettingsPage::currentUserIsSuperAdminOfNetwork( int $networkId )` and enforce it on cross-network `handleSamlPost()`, `rotate_key`, and UI rendering; require `'save_settings' === $postedAction` before saving network settings.
   - Add `Cache-Control: no-store` and `Referrer-Policy: no-referrer` to `AuthorizeEndpoint::redirectResponse()`.
4. **Packaging cleanup & WordPress.org docs (`chore(packaging): strip non-runtime vendor files and update directory docs`)**:
   - Exclude non-runtime `vendor/` build/test/example files in `scripts/package.py` and add unit tests in `scripts/tests/test_package.py`.
   - Update `readme.txt` (External Services section + absolute GitHub link for review notes) and `docs/guides/wordpress-org-review.md` (remove `LoginScreen` from `phpcs:ignore` list, document SAML cookie binding, zero anonymous transients, `AuthorizeEndpoint` headers, and guest nonce note).

## Spec delta

- `docs/specs/single-sign-on.md`: MODIFIED client state and local-session bridge use purpose-separated HMAC-signed cookies / initiation tokens with zero anonymous transient writes; login/admin assets are enqueued; single-site installs show an inactive notice instead of hooking runtime paths; cross-network key rotation and SAML edits require super-admin membership on the identity site's network; `/authorize` responses carry `Cache-Control: no-store` and `Referrer-Policy: no-referrer`.
- `docs/specs/saml-sso.md`: MODIFIED SAML requests bind to the initiating browser via an HMAC-signed `HttpOnly` cookie (`SameSite=None; Secure` over HTTPS) with zero transient writes; identity-site SAML start/ACS also respect `Settings::isEnabled()`.

## Docs impact

- `docs/guides/security.md`: update trust model and attack table for SAML browser binding, zero anonymous transient writes, cross-network admin isolation, and `/authorize` cache/referrer headers.
- `docs/guides/wordpress-org-review.md`: reflect enqueued assets, zero `phpcs:ignore` in `LoginScreen`, browser-bound SAML, zero anonymous DB writes, `AuthorizeEndpoint` REST redirect headers, and guest nonce explanation.
- `docs/guides/releasing.md`: note `assets/css/` and `assets/js/` in archive contents and expanded non-runtime `vendor/` exclusions.
- `readme.txt`: add External Services disclosure for optional SAML IdP communication and fix relative `docs/` link.
- `CHANGELOG.md`: add `## [Unreleased]` lines for each user-visible fix.

## Decisions

- [0019: Bind SAML requests and SSO flows with signed cookies and eliminate anonymous transient writes](../decisions/0019-bind-sso-flows-with-signed-cookies-and-no-anonymous-transients.md)

## Tasks

1. Enqueue login & settings assets (`assets/css/login.css`, `assets/js/login-probe.js`, `assets/js/settings-page.js`, `pv-ms-sso.php`, `src/LoginScreen.php`, `src/SettingsPage.php`, `scripts/package.py`, tests, docs). Commit: `feat(ui): enqueue login and settings page assets`.
2. SAML browser binding + zero anonymous transients (`src/SamlProvider.php`, `src/SamlFlow.php`, `src/StateStore.php`, `src/ClientFlow.php`, `src/LocalSessionBridge.php`, tests, BDD, specs, security guide, changelog). Commit: `fix(security): bind SAML requests to browser and remove anonymous transients`.
3. Multisite guard, cross-network admin authz, and authorize headers (`pv-ms-sso.php`, `src/SettingsPage.php`, `src/AuthorizeEndpoint.php`, tests, specs, security guide, changelog). Commit: `fix(security): guard single-site installs and cross-network admin actions`.
4. Vendor ZIP cleanup, `readme.txt` disclosures, and review notes (`scripts/package.py`, `scripts/tests/test_package.py`, `readme.txt`, `docs/guides/wordpress-org-review.md`, `docs/guides/releasing.md`, changelog, flip plan `status: done`). Commit: `chore(packaging): strip non-runtime vendor files and update directory docs`.

## Rulings

- [assets] Put runtime CSS/JS under `assets/css/` and `assets/js/` and package only those subdirectories in `scripts/package.py` so `assets/icon.svg` and `assets/listing/` remain excluded from the release ZIP — avoids moving brand artwork — cost if wrong: low.
- [namespace] Keep `PV\MsSso` rather than renaming to `Pluginverse\MsSso` — approved sibling plugin `PV Redirects` uses `PV\`, and renaming breaks Composer consumers without being requested directly — cost if wrong: low, can rename if a human reviewer explicitly requires it.
- [saml-cookie] Use `SameSite=None; Secure` when `is_ssl()` is true and `SameSite=Lax` when non-HTTPS — browsers require `SameSite=None; Secure` to send cookies on cross-site SAML HTTP-POST ACS, while rejecting `SameSite=None` without `Secure` on plain HTTP dev installs — cost if wrong: low.
- [bridge-init] Reject unsigned `bridge_start` requests before reading user/site data instead of falling back to unsigned parameters — closes both anonymous transient allocation and the user/site enumeration oracle — cost if wrong: low, `filterLoginRedirect()` always produces the signed `init` token.

## Deferred

- Ticket payload minimization (removing optional display/email claims from tickets) and php-saml `strict` destination-flag tweaks — optional hardening not flagged in the pre-review; evaluate separately if raised.
