---
title: "Plan: Preserve SSO query parameters on login form POST"
description: "Keep validated pv_wpms_sso_checked and redirect_to query parameters on wp-login.php's login_post form action without disturbing other plugins' query strings."
status: done
date: 2026-12-07
size: bounded
specs: ["single-sign-on"]
---

## Intent

When a visitor lands on `wp-login.php` after the login-page session check (for example, `wp-login.php?pv_wpms_sso_checked=none&redirect_to=...` or `wp-login.php?pv_wpms_sso_checked=<hint>&redirect_to=...`) and submits a bad password (or fails a local login step), WordPress posts to `site_url( 'wp-login.php', 'login_post' )` and re-renders the form at that URL. Because the `login_post` action omits the current query string:

- The address bar loses `pv_wpms_sso_checked` and `redirect_to`.
- A `pv_wpms_sso_checked` hint token is lost, hiding the "Continue as {name}" button on the re-rendered form.
- Plugins that inspect `$_GET['redirect_to']` during `login_form` (and the plugin's own SSO/SAML buttons) lose the requested destination.

Success means `wp-login.php`'s `login_post` form action appends the current request's validated `pv_wpms_sso_checked` and `redirect_to` parameters while preserving any query parameters added by other plugins (before or after our filter), so failed local submissions retain both SSO state and the redirect destination across retries.

## Acceptance criteria

- On `wp-login.php`'s default login form (`login_form_login`), when SSO is enabled for the network, `site_url( 'wp-login.php', 'login_post' )` appends `pv_wpms_sso_checked` (when `'none'` or a valid 32-character lowercase hex hint token) and `redirect_to` (when non-empty and allowed by `RedirectGuard::destinationAllowed()`) from the current request's query string.
- Existing query parameters on the `login_post` URL from other plugins (key/value pairs, valueless keys such as login tokens, trailing `?`, dots/brackets/encoded values, and URL fragments) are preserved verbatim; any parameter already present on the URL (including `redirect_to` or `pv_wpms_sso_checked`) is not overwritten.
- Untrusted `redirect_to` targets (foreign hosts, protocol-relative URLs, non-HTTP schemes, query-only values) and malformed `pv_wpms_sso_checked` values are ignored and never echoed into the form action.
- `loggedout`, `reauth`, `pv_wpms_sso_error`, `pv_wpms_sso`, and unrelated query parameters are not appended to `login_post`.
- Other `site_url` calls — non-`login_post` schemes, other paths (`action=register`, `action=confirm_admin_email`, `action=postpass`), other blog IDs, front-end `wp_login_form()` outside `wp-login.php`, and networks with SSO disabled — are untouched, and `site_url` is never hooked outside `login_form_login`.
- Re-rendering `LoginScreen::render()` after a failed POST with a preserved `pv_wpms_sso_checked` hint token and `redirect_to` still shows the "Continue as {name}" button targeting that destination.

## Non-goals

- Preserving arbitrary third-party query parameters from `$_GET` (only `pv_wpms_sso_checked` and validated `redirect_to`).
- Preserving `loggedout` or `reauth` across POST (WordPress core clears login errors when `loggedout` is set and blocks sign-in when `reauth` is set).
- Preserving `pv_wpms_sso_error` across a subsequent local password POST (a stale SSO refusal notice should not persist beside a password error).
- Modifying `wp_login_form()` rendered on front-end pages outside `wp-login.php`.

## Design

- **Lazy hook registration (`pv-wpms-sso.php`, `src/LoginScreen.php`)**: Register `add_action( 'login_form_login', [ LoginScreen::class, 'registerLoginPostUrlFilter' ] );` in `pv-wpms-sso.php`. That hook fires only on `wp-login.php`'s default login action (never on front-end pages, admin, REST, cron, CLI, or `lostpassword`/`register`/`confirm_admin_email`/`postpass`), keeping boot cost zero outside `wp-login.php`. When `Settings::isEnabled()` is true, it hooks `LoginScreen::filterLoginPostUrl` onto `site_url` at priority `20` with 4 arguments.
- **Result validation (`src/SessionCheck.php`)**: Extract `SessionCheck::isValidResult( string $value ): bool`, returning true only for `RESULT_NONE` (`'none'`) or a 32-character lowercase hex hint token (`/^[a-f0-9]{32}$/D`).
- **Parameter selection (`src/LoginScreen.php`)**: Pure `LoginScreen::preservedLoginPostParameters( array $query, string $siteUrl, array $extraAllowedHosts = [] ): array` validates `pv_wpms_sso_checked` via `SessionCheck::isValidResult()` and `redirect_to` via `RedirectGuard::destinationAllowed()`. `filterLoginPostUrl()` reads only `$_GET` (via `wp_unslash`) so a plain login without `?redirect_to=` does not manufacture one from `$_POST['redirect_to']` on retries.
- **Non-destructive query append (`src/LoginScreen.php`)**: Pure `LoginScreen::appendMissingQueryParameters( string $url, array $parameters ): string` splits any fragment and existing query string, inspects existing parameter names without mutating or re-parsing through `parse_str()` (which mangles dots and spaces in third-party keys), skips keys already present on `$url`, and appends missing pairs with `rawurlencode()` (handling plain URLs, trailing `?`, valueless keys, and existing query strings cleanly). Runner-up: `add_query_arg()`; rejected because it runs `wp_parse_str()`/`build_query()` over other plugins' query strings (mangling dotted keys and overwriting existing keys).

## Spec delta

- `docs/specs/single-sign-on.md`: ADDED behavior statement for preserving validated `pv_wpms_sso_checked` and `redirect_to` query parameters on `wp-login.php`'s `login_post` form action without altering other plugins' query strings, and added the corresponding acceptance criterion.

## Docs impact

- `CHANGELOG.md`: Add an `## [Unreleased]` entry under `### Fixed`.

## Decisions

None — stays within accepted decisions 0004 and 0012 and the existing `RedirectGuard` security boundary.

## Tasks

1. Add `SessionCheck::isValidResult()`, `LoginScreen::registerLoginPostUrlFilter()`, `LoginScreen::filterLoginPostUrl()`, `LoginScreen::preservedLoginPostParameters()`, `LoginScreen::appendMissingQueryParameters()`, and the `login_form_login` hook in `pv-wpms-sso.php`.
2. Add unit tests in `tests/Unit/LoginScreenTest.php` and integration tests in `tests/Integration/SessionCheckFlowTest.php`.
3. Update `docs/specs/single-sign-on.md` and `CHANGELOG.md`.
4. Run `composer phpstan`, `composer test-unit`, `composer test`, `composer test-bdd`, and `composer test-trace`.

## Rulings

- [login-post] Read `redirect_to` only from `$_GET`, not `$_POST` — on a plain `wp-login.php` visit with no query `redirect_to`, core's hidden input still posts `redirect_to`; copying it into the query string on retry would break plugins that intentionally default `$redirect_to` when `$_GET['redirect_to']` is absent — cost if wrong: low, easy to change.
- [login-post] Do not carry `loggedout`, `reauth`, or `pv_wpms_sso_error` onto `login_post` — WordPress core clears `$errors` when `loggedout` is set and refuses sign-in when `reauth` is set, and a prior SSO notice is stale after a local password attempt — cost if wrong: high, breaks password error reporting and sign-in.
- [login-post] Hook `site_url` from `login_form_login` at priority `20` — avoids loading `LoginScreen` or running a filter on non-login requests, skips other `wp-login.php` actions and front-end `wp_login_form()`, and runs after default-priority (10) `site_url` filters so existing keys and trailing `?` are seen cleanly — cost if wrong: low, priority is trivial to adjust.
- [login-post] Preserve existing query strings verbatim instead of routing `$url` through `add_query_arg()` — `add_query_arg()` runs `wp_parse_str()` which rewrites dots/spaces in third-party keys and overwrites duplicate keys — cost if wrong: low, unit-tested helper.

## Deferred

- None.
