---
title: "Single sign-on"
description: One identity site, one login (two-factor included), signed single-use tickets into every site of a network — including cross-network, same database.
status: current
---

## Intent

Network and super admins of domain-mapped multisite installs must re-enter credentials and re-pass two-factor on every mapped domain, because WordPress auth cookies are host-scoped. This feature gives each site's login screen a button that delegates authentication to one configured identity site (IdP) and turns its validated session into a fresh session on the site the user asked for.

## Behavior

- The installable slug, entry point, text domain, and WP-CLI command use `pv-ms-sso`. WordPress hooks use the `pv_ms_sso/` prefix. Storage keys and wire identifiers retain their original spellings so existing settings and in-flight login requests remain usable during a package replacement.
- The plugin is network-activated and multisite-only. Each network's configuration lives in the network option `pv_wpms_sso`: `enabled` (default true), `idp_blog_id` (0 = that network's main site; any blog ID of the install otherwise — pointing at another network's site is cross-network SSO), `scope`, `button_label`, `auto_sign_in` (default true).
- With the login-page session check on (the default, see below), the network button renders only as "Continue as {name}" after the identity site vouched for a session in scope. With the check turned off, a "Sign in with {network name}" button renders on `wp-login.php` of every site whose network has SSO enabled and that is not the IdP site itself. `pv_ms_sso/button_label` filters the label. When external SSO is configured, an additional SAML button renders next to it on every site, including the identity site (see the [SAML SSO spec](saml-sso.md)).
- `pv_ms_sso/dark_mode` (bool, current blog ID) defaults to `false` for light styling. Returning `true` selects a dark-background palette for both SSO buttons, including "Continue as {name}", and their shared divider. The filter runs when at least one SSO button renders. The plugin styles only its own controls.
- Clicking the button hits `wp-login.php?pv_wpms_sso=start&redirect_to=...`: the client stores a random 256-bit state in a 10-minute transient and an HttpOnly `pv_wpms_sso_state` cookie, then redirects to the IdP's `GET /wp-json/pv-wpms-sso/v1/authorize?client_blog_id=...&state=...`.
- The authorize endpoint honors a request only when the client blog's network is enabled and designates the current site as its IdP (`Settings::resolveIdpBlogId`). Anonymous users are redirected to the IdP login with the authorize URL in `redirect_to` — credentials and two-factor happen exactly once, there.
- A user in scope gets a 60-second HMAC-SHA256 ticket (claims: iss, aud, sub, login, email, display, avatar, state, jti, iat, exp) and a 302 back to the client's `wp-login.php?pv_wpms_sso=callback&state=...&ticket=...`. Out-of-scope users are redirected back with `error=access_denied`; unconfigured clients with `error=untrusted_client`.
- The client callback redeems the ticket: query state = cookie state = transient state (all three), signature and expiry verified, issuer/audience bound to the configured IdP and current blog, ticket state matching, user existing with unchanged login, and the jti claimed exactly once in the global `{base_prefix}pv_wpms_sso_jti` table. Any failure redirects to the login screen with a readable notice.
- On success the client sets its own auth cookies (`wp_set_auth_cookie`, remember-me true), fires `pv_ms_sso/sso_login`, and redirects to the validated `redirect_to` (default: the site's wp-admin). Redirect targets outside the site are rejected; extra hosts only via the `pv_ms_sso/allowed_redirect_hosts` filter.
- With the check turned off, the login screen probes the IdP's `GET /wp-json/pv-wpms-sso/v1/session` (via `rest_url()` with `client_blog_id`, credentialed fetch) and, when a session in scope exists, personalizes the button to "Continue as {display name}" with the user's avatar. The endpoint answers with data only for `Origin` values whose scheme, hostname, and port match a registered site URL and that resolve to a registered site whose network designates this site as IdP; when `client_blog_id` is supplied, `Origin` must match that site and scope is evaluated against it (when omitted, every trusting site sharing that origin is checked). It is `no-store`.
- Scope (`pv_wpms_sso.scope` of the destination network, decision 0004): `super_admins` (default — IdP checks `is_super_admin()` in the IdP network context; redemption re-checks the destination network's super-admin list), `site_members` (member of the destination site or super admin), `network_users` (any existing user). The `pv_ms_sso/user_may_sso` filter overrides the policy and applies at mint and redemption.
- The signing key is one HMAC key per IdP site: autoload-off blog option `pv_wpms_sso_key`, generated lazily, readable by every network of the database. A `PV_MS_SSO_KEY` wp-config constant (64 hex chars) overrides it everywhere. The legacy constant `PV_WPMS_SSO_KEY` is used when the new constant is absent.
- Network admins configure everything under **Settings → SSO** (`settings.php` submenu, capability `manage_network_options`): enable/disable, identity site (root of this network or a designated site ID — any site of the install, so another network's site enables cross-network SSO), scope, automatic sign-in, button label, and key rotation (with a confirmation; unavailable when the key comes from the constant).
- WP-CLI exposes `wp pv-ms-sso status [--network_id=]` (configuration, resolved IdP site, key fingerprint) and `wp pv-ms-sso rotate-key [--idp_blog_id=]`.

### Check the identity session before the login form

- An anonymous GET of a client site's default login form (no other `action`, not the session-expired iframe, not a flow callback, not already carrying a result) is redirected once to its network's identity site: `authorize` with `prompt=none` (decision 0012). POSTs and signed-in visitors are never redirected. `pv_ms_sso/check_session_on_login_page` (bool, blog ID) turns the check off.
- With `prompt=none` the identity site answers from its existing session only: a session in scope gets the usual ticket; no session and out-of-scope both return `error=no_session`, and nobody is sent to the identity-site login.
- The check's state is a two-minute HttpOnly, SameSite=Lax cookie `pv_wpms_sso_check` holding a random state, the validated `redirect_to`, and the mode. No transient is written for a visitor without a session. The returned ticket passes the same redemption checks as any other (state, issuer/audience, user, single use, scope).
- A redeemed ticket signs the visitor in immediately when the network's `auto_sign_in` setting is on and the visit is neither a logout landing (`loggedout`) nor a forced `reauth`. Otherwise the visitor returns to the login form with `pv_wpms_sso_checked={token}` and the form shows "Continue as {display name}" with the avatar; the token resolves a ten-minute hint transient, and clicking runs the ordinary button flow.
- Every other outcome returns to the login form with `pv_wpms_sso_checked=none`: no network button and no notice. The result travels in the URL, so reloading does not check again and opening the login page afresh does. The SAML button is unaffected.
- On `wp-login.php`'s default login form (`login_form_login`), when SSO is enabled for the network, the `login_post` form action appends the current request's validated `pv_wpms_sso_checked` (`none` or 32-hex hint token) and `redirect_to` (`RedirectGuard`-validated) query parameters without modifying or overwriting existing query parameters from other plugins. Failed password submissions therefore keep the session-check state (including any "Continue as" hint) and requested destination across retries. `loggedout`, `reauth`, and `pv_wpms_sso_error` are not carried onto `login_post`.
- Because each site asks only the identity site its own network designates, and that site's session cookie is scoped to its own host, networks with different identity sites never sign each other's visitors in.

### Reuse a completed local login

- Only accounts that can plausibly reach another site are handed off (decision 0011): a super admin of the source network or of any enabled network designating the same identity site, or — when the source network's scope is wider than `super_admins` — a member of more than one site, as `get_blogs_of_user()` counts them. Everyone else finishes the login on the source site and never contacts the identity site; the same eligibility rule is enforced at `bridge_start`, `bridge_prove`, and `bridge_complete` so ineligible accounts cannot open a hub session directly. `pv_ms_sso/hand_off_local_login` (bool, `WP_User`, source blog ID) overrides the result, for platforms that grant network reach their own way.
- For those accounts, a normal completed `wp-login.php` login on a participating client site starts a browser redirect through the identity site, back to the source, and back to the identity site before returning to the original local destination. Local password and two-factor handling remain with the source site. The return URL travels percent-encoded, so its own query arguments survive and cannot override hand-off parameters. For the default destination the return URL follows WordPress's own landing rules (members who cannot edit posts land on their profile); when that landing is on another host, such as the user admin for an account without any site, no hand-off starts and WordPress redirects as usual. Unexpected `login_redirect` values from other plugins pass through untouched.
- The identity site stores a ten-minute transaction binding the expected user, registered source site, validated return URL, and a fresh random state. An HttpOnly, SameSite=Lax cookie binds that state to the hub browser. Cookies use Secure on HTTPS.
- The source must validate its actual `logged_in` cookie and match the transaction's expected user. Merely setting a current user or posting a user ID is insufficient. The source signs a 60-second proof using an HMAC key derived from the hub key with the context `pv-wpms-sso/local-session/v1`, keeping local-session proofs distinct from destination tickets.
- Completion verifies cookie/state, source trust and availability, user/login, issuer/audience, expiry, and an atomic transaction claim in the existing replay registry. Only the HTTP completion handler sets the hub's own cookies. No roles are created. An existing different hub identity is refused; a matching identity continues.
- Hand-off failures leave the source login intact and show an explicit failure message. They do not retry automatically or silently replace a hub account. Existing sessions that were never handed off require another participating login or direct hub sign-in.
- `authorize` and the origin-gated session probe validate a logged-in cookie specifically for their own GET flows when WordPress REST has cleared nonce-less authentication. They do not restore cookie authentication to unrelated REST routes.
- `site_members` preserves destination roles for ordinary users: site-local, same-network, and cross-network access are determined by each destination membership. `network_users` deliberately permits any account in the shared database and is labelled accordingly. Source/destination networks must designate the same identity site for cross-network flows.

## Acceptance criteria

- Ticket round trip, tamper/wrong-key rejection, expiry, maximum 60-second lifetime, and future-iat rejection (`tests/Unit/TicketSignerTest.php`)
- Settings defaults, scope validation, idp clamp (`tests/Unit/SettingsTest.php`)
- Redirect targets: same-host ok, foreign host/port/scheme, protocol-relative (same or foreign host), query-only/fragment-only rejected, relative paths only when `/`-rooted, filter hosts honored (`tests/Unit/RedirectGuardTest.php`)
- Scope matrix for the three scopes (`tests/Unit/ScopePolicyTest.php`)
- Authorize mints an audience-bound ticket for a super admin, sends anonymous users to the IdP login, denies out-of-scope users, and rejects unconfigured clients (`tests/Integration/SsoFlowTest.php`)
- Session probe answers only for registered, trusting origins (`tests/Integration/SsoFlowTest.php`)
- Ticket redemption round trip, replay rejection, foreign audience rejection; state single-use and cookie binding; jti single-use claim (`tests/Integration/SsoFlowTest.php`)
- Key generation is lazy, stable, and rotatable; unusable designated IdP falls back to the network's main site (`tests/Integration/KeyStoreAndSettingsTest.php`)

- Executable scenarios: `tests/Behavior/features/local-login.feature` (`SSO-001`, `SSO-005`, `SSO-006`, `SSO-009`) and `site-access.feature` (`SSO-002`–`SSO-004`, `SSO-007`, `SSO-008`).
- Session check: `prompt=none` answers, start conditions, cookie binding, hints, login-screen rendering, and `login_post` query preservation alongside third-party query strings (`tests/Unit/SessionCheckTest.php`, `tests/Unit/LoginScreenTest.php`, `tests/Integration/SessionCheckFlowTest.php`); scenarios `SSO-010`–`SSO-012` in `site-access.feature`.
- Real HTTPS cookie and network-routing tests: `tests/Browser/journeys.spec.cjs`; security regressions: `tests/Integration/LocalSessionBridgeTest.php` and `MembershipJourneyTest.php`.

## Non-goals

- SAML/OIDC/OAuth server features or third-party clients.
- Cross-database or cross-install trust (one shared database assumed; see decision 0003).
- Logout propagation or session management across domains.
- Universal third-party two-factor compatibility: a provider that bypasses WordPress's final `login_redirect` needs its own integration and acceptance run.

## Constraints

- WordPress 6.5+, PHP 8.2+, network activation (`Network: true`).
- Tickets live at most 60 seconds; state at most 10 minutes; jti rows purged opportunistically on claim.
- The session probe relies on WordPress core's credentialed CORS handling for REST GETs; the origin allowlist gates the data. Browsers do not send the identity site's SameSite=Lax login cookie on that cross-site request, so the probe personalizes only when the sites share a registrable domain — the reason the redirect-based check is the default.

## Decisions

- [0002: Mint HMAC-signed, single-use SSO tickets](../decisions/0002-mint-hmac-signed-single-use-sso-tickets.md)
- [0003: Store trust against the IdP site](../decisions/0003-store-trust-against-the-idp-site.md)
- [0004: Super admins by default; destination network governs scope](../decisions/0004-super-admins-by-default-destination-network-governs-scope.md)

- [0009: Bridge completed local sessions](../decisions/0009-bridge-completed-local-sessions.md)
- [0012: Check the identity session by redirect before offering SSO](../decisions/0012-check-the-identity-session-before-offering-sso.md)
- [0011: Hand off only accounts that can reach another site](../decisions/0011-hand-off-only-accounts-that-can-reach-another-site.md)
