---
title: "Plan: Fix six spec-audit gaps"
description: "Close six confirmed gaps between the specs and implementation across hand-off eligibility, ticket TTL, SAML ACS handling, shared-origin session probing, and redirect validation."
status: done
date: 2026-12-07
size: bounded
specs: ["single-sign-on", "saml-sso"]
---

## Intent

An audit of the plugin against `docs/specs/single-sign-on.md`, `docs/specs/saml-sso.md`, and the accepted decisions confirmed six behavioral gaps in a live wp-env test install:

1. A one-site member can bypass `login_redirect` and complete a hub hand-off by invoking `bridge_start` directly.
2. `TicketSigner::verify()` checks `exp < $now` and future `iat`, but does not enforce the 60-second maximum ticket lifetime (`exp - iat <= 60`).
3. `SamlProvider::processSamlResponse()` deletes the pending AuthnRequest transient before validating the response signature (so a wrong-key POST burns the legitimate request) and uses a non-atomic read-then-delete rather than an atomic replay claim.
4. `SamlProvider::processSamlResponse()` fires `pv_wpms_sso/saml_login` and then returns `user_id => 0` when destination scope denies access, leaving no identity-site session despite a valid SAML login.
5. `SessionEndpoint` stops at the first site matching the `Origin` header (often the main site on a subdirectory install) instead of checking the requested `client_blog_id` or evaluating other trusting sites on that origin; `LoginScreen::sessionProbeUrl()` also omits `client_blog_id` and hardcodes `/wp-json/`.
6. `RedirectGuard::destinationAllowed()` allows same-host protocol-relative URLs (`//shop.example.net/wp-admin/`) and query-only targets (`?x`), contrary to the spec and guard contract.

Success means all six gaps are closed, covered by unit and integration regressions, aligned with the specs/security guide/changelog, and passing PHPStan level 9, PHPUnit, Behat BDD, and trace checks.

## Acceptance criteria

- `LocalSessionBridge::begin()`, `prove()`, and `complete()` enforce the same hand-off eligibility rule (Decision 0011, including `pv_wpms_sso/hand_off_local_login`) as `filterLoginRedirect()`, evaluated in the source network's scope context; a one-site member cannot establish a hub session directly, and losing eligibility before `complete()` fails closed.
- `TicketSigner::verify()` rejects tickets whose lifetime exceeds `TicketSigner::TICKET_TTL_SECONDS` (60s) or where `exp < iat`.
- `SamlProvider::processSamlResponse()` validates `$response->isValid()` before consuming the AuthnRequest transient and claims `'saml-req:' . $inResponseTo` atomically via `JtiTable::claimTicketId()`, so a wrong-key or tampered POST cannot burn a pending request and concurrent valid replays cannot both succeed.
- On a valid SAML assertion whose destination client denies scope (or is untrusted), `SamlProvider::processSamlResponse()` still returns the authenticated `user_id` so `consumeAcs()` establishes the identity-site session matching `pv_wpms_sso/saml_login`, while still redirecting back to the client with `access_denied` (or `untrusted_client`) and no ticket.
- `LoginScreen::sessionProbeUrl()` uses `rest_url()` and includes `client_blog_id`; `SessionEndpoint` validates `Origin` against the specified `client_blog_id`'s `siteurl` (scheme, hostname, port) when given, and evaluates across all trusting sites matching `Origin` when `client_blog_id` is omitted.
- `RedirectGuard::destinationAllowed()` rejects protocol-relative URLs (including same-host `//host/path` and `/\host`), query-only (`?x`), fragment-only (`#x`), and relative non-`/`-rooted paths; `RedirectGuard::urlMatchesSiteHost()` requires an explicit `http` or `https` scheme.

## Non-goals

- Changing the URN `idp_entity_id` handling (verified working in WordPress 6.5+ because `urn` is in `wp_allowed_protocols()`).
- Changing trust boundaries, cookie attributes, or destination scope rules.
- Adding new public settings or WP-CLI commands.

## Design

- **Hand-off eligibility (`src/LocalSessionBridge.php`)**: Generalize `userMayHandOff( WP_User $user, int $sourceBlogId, int $sourceNetworkId, int $hubBlogId )` so it reads `Settings::scope( $sourceNetworkId )` and checks super-admin status across `$sourceNetworkId` and enabled networks designating `$hubBlogId` regardless of whether it runs on the source site or the hub. Call it in `filterLoginRedirect()`, `begin()`, `prove()`, and `complete()`. Also capture `$issuedAt = time()` once in `prove()` so `expiresAt - issuedAt` is always exactly `TICKET_TTL_SECONDS`.
- **Ticket lifetime (`src/TicketSigner.php`)**: After checking `issuedAt > $now + CLOCK_SKEW_SECONDS` and `expiresAt < $now`, reject `$ticket->expiresAt < $ticket->issuedAt || $ticket->expiresAt > $ticket->issuedAt + self::TICKET_TTL_SECONDS` with `InvalidTicketException::REASON_MALFORMED`.
- **SAML ACS (`src/SamlProvider.php`)**:
  - Check `expires_at` on the stored request transient (without deleting first), then run `$response->isValid( $inResponseTo )`. Only after validation succeeds, atomically claim `'saml-req:' . $inResponseTo` in `JtiTable::claimTicketId()` and delete the transient.
  - After user mapping and `pv_wpms_sso/saml_login`, return `'user_id' => $userId` even when client trust or destination scope refuses a ticket, so `consumeAcs()` sets the identity-site session while still refusing client access with `untrusted_client` or `access_denied`.
- **Session probe (`src/SessionEndpoint.php`, `src/LoginScreen.php`)**:
  - `LoginScreen::sessionProbeUrl()` switches to the IdP blog, calls `rest_url( AuthorizeEndpoint::REST_NAMESPACE . SessionEndpoint::ROUTE )`, and adds `client_blog_id` for the current blog.
  - `SessionEndpoint` registers optional `client_blog_id` (`absint`, `minimum: 1`). When provided, it verifies that site's `siteurl` matches the `Origin` header (scheme, host, port; no path/query/fragment/userinfo), checks `TrustPolicy::trustedClientNetworkId()`, and evaluates `userPassesClientScope()` for that exact blog. When omitted, it iterates all sites matching the `Origin` and succeeds for the first site that trusts this IdP and passes scope for the signed-in user.
- **Redirect guard (`src/RedirectGuard.php`)**:
  - Allow `''` explicitly; reject strings starting with `//` or `/\`.
  - When no `host` is present, require no `scheme` and `str_starts_with( $path, '/' )` (which rejects `?x`, `#x`, `x/y`, `::::`).
  - When `host` is present (in both `destinationAllowed()` and `urlMatchesSiteHost()`), require `scheme` to be present and `http` or `https`.
  - Remove the dead `str_starts_with( $returnTo, '//' )` normalization branch in `LocalSessionBridge::begin()`.

## Spec delta

- `docs/specs/single-sign-on.md`: MODIFIED session probe behavior (optional `client_blog_id` bound to `Origin`, `rest_url()`), hand-off eligibility enforcement at hub entry/completion, and acceptance criteria.
- `docs/specs/saml-sso.md`: MODIFIED ACS replay consumption timing (after validation, atomic claim) and acceptance criteria.

## Docs impact

- `docs/guides/security.md`: update SAML replay row (validate before claim + atomic JTI claim), probe row (`client_blog_id` bound to `Origin`), and state size (`256-bit`).
- `CHANGELOG.md`: add `### Fixed` entries under `## [Unreleased]`.

## Decisions

None — every fix aligns the implementation with existing specs and accepted decisions (0002, 0004, 0005, 0009, 0011).

## Tasks

1. Update `src/LocalSessionBridge.php`, `src/TicketSigner.php`, `src/RedirectGuard.php`.
2. Update `src/SamlProvider.php`.
3. Update `src/SessionEndpoint.php` and `src/LoginScreen.php`.
4. Add unit and integration regression tests; update `docs/specs/`, `docs/guides/security.md`, `CHANGELOG.md`, and mark this plan `done`.
5. Run `composer phpstan`, `composer test`, `composer test-bdd`, `composer test-trace`.

## Rulings

- [session probe] Keep `client_blog_id` optional on `GET /wp-json/pv-wpms-sso/v1/session` and evaluate across all matching trusting sites on the `Origin` when omitted, while binding explicit `client_blog_id` to `Origin` — preserves backwards compatibility for existing callers/tests and handles both subdirectory login screens and direct origin probes — cost if wrong: low.
- [saml scope denial] Return the authenticated `user_id` on client scope denial (and `untrusted_client` when client trust was revoked) rather than `0` — matches `docs/specs/saml-sso.md` ("On success the ACS sets the identity site's cookies and fires `pv_wpms_sso/saml_login`. With a stored client, it applies the same mint-time policy as `authorize`") — cost if wrong: low.

## Deferred

- None.
