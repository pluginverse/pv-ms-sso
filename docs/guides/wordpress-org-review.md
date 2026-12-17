---
title: WordPress.org review notes
description: Reference guide for WordPress.org Plugin Directory submission notes and genuine Plugin Check false positives.
---

Reference document for submitting **PV Multisite Single-Sign-On** (`pv-ms-sso`) to the WordPress.org Plugin Directory and answering reviewer questions about Plugin Check (`vendor/` excluded).

## Summary for WordPress.org reviewers

You can include the following summary when uploading or replying to a directory review:

> PV Multisite Single-Sign-On is a network-activated multisite plugin that provides cross-domain single sign-on across a shared-database WordPress Multisite / multi-network installation, plus optional SAML 2.0 sign-in via bundled `onelogin/php-saml` (MIT). On single-site WordPress installations, `pv-ms-sso.php` returns early after an `is_multisite()` check and displays a warning notice to administrators instead of registering multisite hooks.
>
> Login styles (`assets/css/login.css`), session-probe script (`assets/js/login-probe.js`), and settings-page confirmation script (`assets/js/settings-page.js`) are enqueued through `wp_enqueue_style()` / `wp_enqueue_script()` only on the screens that need them, with zero inline `<style>`, `<script>`, or `onsubmit` attributes. Anonymous login-initiation requests write zero transients to the database or object cache (decision 0019).
>
> Plugin Check reports **0 errors**. The remaining warnings are genuine false positives required by the SSO/SAML protocols and our custom replay-protection table:
>
> 1. **Nonce verification warnings on `wp-login.php` SSO/SAML endpoints (`WordPress.Security.NonceVerification.*`)**: cross-domain redirects, anonymous `wp-login.php` renders, and external SAML 2.0 HTTP-POST ACS callbacks cannot carry WordPress nonces (they originate from another domain, an unauthenticated browser, or an external SAML IdP such as OneLogin/Okta). Instead, state-changing callbacks require matching 256-bit random `state` bound to a purpose-separated HMAC-SHA256 signed `HttpOnly` cookie, 60-second single-use HMAC-SHA256 tickets (atomically claimed in `JtiTable`), source-signed 60-second `bridge_start` initiation tokens, or strict SAML XML-DSig verification bound to a signed `HttpOnly` request cookie (`pv_wpms_sso_saml_req`, `SameSite=None; Secure` over HTTPS) with `InResponseTo` matching and atomic replay claiming. All admin form submissions verify `check_admin_referer()`, `current_user_can( 'manage_network_options' )`, explicit known `action` values, and target-network super-admin membership for cross-network identity sites in `SettingsPage::handlePost()` before reading `$_POST`.
> 2. **Direct database queries without caching (`WordPress.DB.DirectDatabaseQuery.*`)**: `JtiTable` manages a dedicated custom table (`{base_prefix}pv_wpms_sso_jti`) whose primary key makes ticket claiming atomic (`INSERT IGNORE`); caching would defeat single-use replay prevention. `uninstall.php` removes plugin-owned legacy/hint transient prefixes across all sites and drops that custom table using `$wpdb->prepare()` with `%i`/`%s` placeholders.
> 3. **Redirects and input handling**: all `wp-login.php` redirects go through `RedirectGuard` (`allowSiteRedirect()` / `allowUrlHostRedirect()`) and `wp_safe_redirect()`, while `AuthorizeEndpoint` returns REST 302 `WP_REST_Response` redirects to registered trusting client site URLs or the identity site's own login URL with `Cache-Control: no-store` and `Referrer-Policy: no-referrer`. All superglobal inputs are unslashed and sanitized (`sanitize_text_field()`, `sanitize_key()`, `sanitize_textarea_field()`, or `esc_url_raw()`).

## Creating users

Review notes may flag `wp_insert_user()` in `src/UserMapping.php`. The optional SAML sign-in needs it: a person whose account lives in the organization's identity provider has no WordPress account on their first sign-in. The safeguards to name in a reply:

- Auto-provisioning is off by default. Only a super admin of the identity site's network, or code on the server, can turn it on.
- An account is created only after the signed response from the configured identity provider has been verified, and only when no account has that email address.
- Every account is created as a Subscriber. The role is fixed in the `wp_insert_user()` call, with no setting to change it (decision 0020).
- Higher roles are a separate step with its own authorization (decision 0021). A super admin lists specific identity-provider groups and the roles each one gives. The list is empty by default. A person gets a listed role only while the verified response places them in that group, and is a Subscriber otherwise.
- The response can never name a role, and nothing here grants super-admin status.

## Genuine Plugin Check false positives

### 1. Nonce verification on cross-site SSO, SAML ACS, and anonymous login GETs

Plugin Check flags `$_GET` and `$_POST` reads without `wp_verify_nonce()` / `check_admin_referer()`. WordPress nonces are site- and session-bound (and guest nonces are static per 12-hour tick, not per-browser CSRF tokens) and cannot be issued to another mapped domain, an anonymous visitor opening `wp-login.php`, or an external SAML identity provider.

| File | Location | Warning code | Why a WordPress nonce cannot be used & what replaces it |
|---|---|---|---|
| `src/ClientFlow.php` | `queryTextParam()`, `queryUrlParam()` | `WordPress.Security.NonceVerification.Recommended` | Cross-domain SSO start and callback redirects on `wp-login.php`. Callbacks require exact match between query `state` and the HMAC-SHA256 signed `HttpOnly` cookie `pv_wpms_sso_state` (or `pv_wpms_sso_check`), plus a verified HMAC-SHA256 single-use ticket claimed atomically in `JtiTable`. `redirect_to` is validated through `RedirectGuard::destinationAllowed()`. Zero transients written on start. |
| `src/SamlFlow.php` | `queryTextParam()`, `queryUrlParam()` | `WordPress.Security.NonceVerification.Recommended` | Cross-domain SAML start redirects on `wp-login.php`. Client starts bind a 256-bit random `state` in an HMAC-signed `HttpOnly` cookie (`pv_wpms_sso_state`); `redirect_to` is validated through `RedirectGuard`. Zero transients written on start. |
| `src/SamlProvider.php` | `consumeAcs()` (`$_POST['SAMLResponse']`) | `WordPress.Security.NonceVerification.Missing` | SAML 2.0 HTTP-POST Assertion Consumer Service (ACS) receives a browser form POST generated by an external IdP (OneLogin, Okta, etc.). Protected by a browser-bound HMAC-SHA256 signed `HttpOnly` cookie (`pv_wpms_sso_saml_req`, `SameSite=None; Secure` over HTTPS) verified before XML-DSig and `JtiTable` access, strict-mode XML-DSig verification against the admin-configured X.509 certificate (RSA-SHA256, message-signed), `InResponseTo` matching, and atomic claiming in `JtiTable`. |
| `src/SessionCheck.php` | `handleRequest()` (`$_GET`) | `WordPress.Security.NonceVerification.Recommended` | Runs on `login_init` for anonymous GET requests to `wp-login.php`. Only reads fixed allowlisted login query flags (`action`, `loggedout`, `reauth`, etc.) and validates `redirect_to` through `RedirectGuard` (length-capped and host-checked) before storing it in an `HttpOnly` cookie with zero transient writes. |
| `src/LocalSessionBridge.php` | `queryText()` | `WordPress.Security.NonceVerification.Recommended` | Cross-domain local-session hand-off redirects (`bridge_start`, `bridge_prove`, `bridge_complete`). `bridge_start` requires a 60-second source-signed HMAC `init` token verified before any user/site lookup; `bridge_prove` verifies the signed `challenge` and real source `logged_in` cookie; `bridge_complete` requires the verified HMAC-signed `HttpOnly` state cookie, purpose-separated HMAC-SHA256 proof, trusted source check, and atomic JTI claim with zero transient writes. |
| `src/LoginScreen.php` | `queryTextParam()`, `queryUrlParam()` | `WordPress.Security.NonceVerification.Recommended` | Anonymous GET renders of `wp-login.php` (displaying error notices from a closed allowlist, preserving validated `pv_wpms_sso_checked` / `redirect_to` parameters on `login_post`). Performs no state mutation. |

**Admin settings screen (`src/SettingsPage.php`)**: Every network admin POST verifies `check_admin_referer( self::NONCE_ACTION )`, `current_user_can( 'manage_network_options' )`, explicit known `action` values, and target-network super-admin membership for cross-network identity sites in `SettingsPage::handlePost()` before mutating stored options or signing keys.

### 2. Direct database queries without caching

Plugin Check flags every direct `$wpdb->query()` / `$wpdb->get_col()` call and schema drop. All queries use `$wpdb->prepare()` with `%i` (WordPress 6.2+ identifier placeholder; plugin floor is WordPress 6.5) and `%s`/`%d` value placeholders.

| File | Location | Warning code | Justification |
|---|---|---|---|
| `src/JtiTable.php` | `claimTicketId()`, `purgeExpired()`, `ensureTableExists()` | `WordPress.DB.DirectDatabaseQuery.DirectQuery`, `NoCaching` | Manages the plugin's custom single-use ticket replay registry (`{base_prefix}pv_wpms_sso_jti`). WordPress has no core API for custom tables, and caching reads/writes would break the atomic `INSERT IGNORE` primary-key guarantee that blocks concurrent replay attacks. Table existence checks are memoized per request in `$tableVerified`. |
| `uninstall.php` | Per-site transient prefix `DELETE`, JTI table `DROP TABLE IF EXISTS` | `WordPress.DB.DirectDatabaseQuery.DirectQuery`, `NoCaching`, `SchemaChange` | During uninstall, `delete_network_option()` and `delete_blog_option()` remove stored settings and signing keys cleanly; direct prepared queries are only used to bulk-delete plugin-owned hint and legacy transient prefixes across every site (WordPress has no prefix-delete transient API) and to drop the plugin's own JTI table. |

## Existing single-line `phpcs:ignore` annotations

No check or file is disabled wholesale. Single-line `phpcs:ignore` comments in `src/` are limited to:

- `src/RedirectGuard.php` (`WordPress.WP.AlternativeFunctions.parse_url_parse_url`): pure URL validation unit-tested without WordPress; PHP 8.2+ `parse_url()` behaves consistently.
- `src/Ticket.php` and `src/TicketSigner.php` (`WordPress.Security.EscapeOutput.ExceptionNotEscaped`): internal exception messages that are never rendered directly to browsers and are escaped at output boundaries.

## Release archive notes

- `vendor/` bundles `onelogin/php-saml` (MIT) and its runtime dependencies from `composer install --no-dev --optimize-autoloader`.
- `scripts/package.py` packages `assets/css/` and `assets/js/` (omitting brand/listing artwork under `assets/icon.svg` and `assets/listing/`), strips non-runtime build scripts, example configs, standalone loaders, and test configs from `vendor/` (`random_compat/build-phar.sh`, `random_compat/other/`, `random_compat/dist/`, `random_compat/psalm*`, `php-saml/_toolkit_loader.php`, `php-saml/*settings_example.php`, `php-saml/phpunit.xml`, `xmlseclibs/phpunit.xml`, `xmlseclibs/xmlseclibs.php`), and rejects any remaining blocked archive/script extensions (`.phar`, `.sh`, `.zip`, `.gz`, `.tgz`, `.rar`, `.tar`, `.7z`) before submission.
- Development tooling (`tests/`, `docs/`, `scripts/`, `.wordpress-org/`, Node/PHPUnit/Behat/PHPStan files) stays outside `dist/pv-ms-sso.zip`.
- Run Plugin Check against the extracted release archive with `--exclude-directories=vendor` before every WordPress.org upload.
