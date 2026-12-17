---
title: Security policy
description: Trust model, key handling, and the specific attacks this plugin must resist, with the code that answers each.
---

## Trust model

- All sites share one database (single multisite network or wp-multi-network multi-network install). The HMAC key and replay registry are readable by every trusted party by construction.
- The destination network's settings authorize a flow (decision 0004). The IdP mints a ticket only for blogs whose network designates it; the destination redeems only tickets from its configured IdP. Code attaching `pv_ms_sso/*` filters (plugins and must-use plugins) is trusted configuration.
- Two-factor is enforced at the original login, either on the identity site or a participating source site. Local-session proof requires the source's actual authenticated cookie after login completes; no identity is accepted from an early authentication hook or an unverified user ID. The source's authentication plugins must withhold a usable login cookie until their challenges finish.
- Only super admins and multi-site members are handed off after a local login ([decision 0011](../decisions/0011-hand-off-only-accounts-that-can-reach-another-site.md)); site-local logins do not depend on the hub. Eligibility only decides who starts the flow — it authorizes nothing.
- A completed local login may establish hub identity through the [browser-bound hand-off](../decisions/0009-bridge-completed-local-sessions.md). After login succeeds, the source site mints a 60-second signed `init` token (`pv-wpms-sso/local-session-init/v1`); the hub verifies it before any user/site lookup, then issues an HMAC-signed transaction token (`pv-wpms-sso/local-session-state/v1`) stored in the hub's HttpOnly cookie and forwarded as `challenge` to the source; the source proves its current browser session with a 60-second proof (`pv-wpms-sso/local-session/v1`); the hub checks state, signed cookie, expected user, source trust/availability, issuer/audience, proof expiry, and atomic transaction single-use before setting cookies. Different existing hub identities are refused. Local authentication remains usable after a hand-off failure.
- Local-session initiation, transaction state, and proofs — as well as client state cookies and SAML request cookies — each use a purpose-separated derived HMAC key ([decision 0019](../decisions/0019-bind-sso-flows-with-signed-cookies-and-no-anonymous-transients.md)); tokens from one flow cannot be replayed in another, and ordinary SSO tickets cannot establish hub identity. Hub authentication never creates site memberships. Rotating the hub key immediately invalidates outstanding tickets, SAML requests, client states, and local-session hand-offs.
- The SSO authorize/probe GET endpoints explicitly validate a logged-in cookie after core REST's nonce-less cookie reset. Only these endpoint handlers read that identity; all other REST routes retain WordPress's normal nonce policy. Authorization/state binding still govern tickets, and origin/scope checks still gate probe data.

## Keys

- One HMAC-SHA256 key per IdP site: autoload-off blog option `pv_wpms_sso_key`, 64 hex chars from `random_bytes(32)`, generated lazily on first use.
- `pv_ms_sso/signing_key` (`?string, int $idpBlogId`) and `PV_MS_SSO_KEY` in `wp-config.php` override the stored key without reading the database (for platforms that fetch secrets from a vault function or forbid DB-stored secrets). The filter takes precedence over the constant. Non-null invalid filter returns (including `''` or `false` on a vault miss, wrong length, uppercase hex, or trailing newlines) emit `_doing_it_wrong()` and **fail closed** with an unpersisted ephemeral random key and zero database reads or writes; invalid constants emit `_doing_it_wrong()` and fall back. Delete any legacy `pv_wpms_sso_key` option from `wp_options` after migrating an identity site to a filter or constant.
- Rotation (settings page or WP-CLI) invalidates all outstanding tickets at once; outstanding lifetime is at most 60 seconds. Rotation is refused when the key comes from the filter or constant.
- Keys are never logged, never included in any response, and compared only with `hash_equals`.

## Attacks the protocol must resist

| Attack | Mitigation |
|---|---|
| Local-session replay / login CSRF / enumeration | Source-signed 60-second `init` token verified before user/site lookups (zero enumeration or DB writes), HMAC-signed expiring HttpOnly hub cookie + `challenge`, expected-user and source binding, purpose-separated signed proof, and an atomic transaction claim in `pv_wpms_sso_jti`; no cookie from a pending login is sufficient |
| Hub account substitution | A completed source login cannot silently replace another existing hub identity |
| Forced or forged sign-in through the login-page check | The check only ever signs a browser into the session it already holds at the identity site, in scope for that site; its state is a random value in an HttpOnly cookie that must match the callback and the ticket, and the ticket is single-use. `prompt=none` discloses nothing: no session and refusal look the same, and no display name reaches the client without a redeemed ticket |
| Ticket replay | 60-second `exp` (enforced as a maximum `exp - iat` lifetime on verification), atomic `INSERT` claim of `jti` in the global `pv_wpms_sso_jti` table (unique PK); a claimed ticket never verifies twice |
| Ticket forgery | HMAC-SHA256 over the payload with the IdP key; constant-time comparison |
| SAML assertion forgery | php-saml strict-mode XML-DSig validation against the configured IdP certificate (message-signed, RSA-SHA256); audience, destination, and timestamp windows enforced |
| SAML login CSRF & replay | Every AuthnRequest is bound to the initiating browser by a 10-minute HMAC-SHA256 signed HttpOnly cookie (`pv_wpms_sso_saml_req`, `SameSite=None; Secure` over HTTPS) verified before XML-DSig validation and before `JtiTable` access; a response is honored only when its `InResponseTo` matches the cookie, is cryptographically valid, and is atomically claimed in `pv_wpms_sso_jti` so invalid or cross-browser POSTs cannot burn a live request or establish an attacker's session |
| Login CSRF / session fixation | Random 256-bit `state` must match the destination's HMAC-SHA256 signed HttpOnly `pv_wpms_sso_state` cookie (bound to the destination blog and expiry); the SAML client hop reuses the same binding; a fresh session cookie is set after redemption (`wp_set_auth_cookie`), never copied from the IdP |
| Unauthenticated transient / DB exhaustion | Anonymous login-initiation requests (`pv_wpms_sso=start`, `saml_start`, `bridge_start`, `pv_wpms_sso_saml_start`, and session checks) write zero transients to the database or object cache (decision 0019) |
| Open redirect | Every redirect target (`redirect_to`, IdP callback URLs) is validated against the destination site's own URL host; extra hosts only via the `pv_ms_sso/allowed_redirect_hosts` filter; final hop is `wp_safe_redirect` |
| Privilege escalation | Scope checked at mint *and* at redemption, with the destination network's own list of super admins at both ends ([decision 0022](../decisions/0022-check-super-admins-against-the-destination-network.md)); `aud` must equal the destination blog ID and `iss` the configured IdP; the `user_may_sso` filter applies on both sides |
| Information leak via probe | `GET /wp-json/pv-wpms-sso/v1/session` answers `{authenticated:false}` unless the `Origin` matches a registered site URL's scheme, hostname, and port (and matches the specified `client_blog_id` when given); user details only for credentialed, in-scope, allowlisted origins; `Cache-Control: no-store` |
| Unauthorized provisioning | Auto-provisioning is off by default; only a super admin of the identity site's network (in the UI) or trusted code via `pv_ms_sso/saml_settings` can turn it on; every account is created as a Subscriber on the identity site, with no setting to change that (decision 0020); provisioned users still face the destination network's SSO scope |
| Unauthorized role assignment | Higher roles come only from groups that a super admin of the identity site's network (in the UI) or trusted code via `pv_ms_sso/saml_settings` mapped to them (decision 0021). The map is empty by default. Groups are read only from an assertion that passed signature, audience, and replay checks, and must match a mapped value exactly; the assertion can never name a role. No matching group means Subscriber, so removing someone from their last group takes the access away at the next sign-in. Only roles registered on the identity site apply, super-admin status is never granted, and super admins are never changed. A SAML sign-in lasts at most 12 hours on the identity site while a map is configured |
| Ticket / state caching & referrer leak | Every `/authorize` 302 redirect sends `Cache-Control: no-store` and `Referrer-Policy: no-referrer`; local-session bridge handlers send `nocache_headers()` and `Referrer-Policy: no-referrer`; SAML start/ACS send `nocache_headers()` |
| Cross-network admin escalation | Rotating another network's identity-site signing key or editing its SAML application requires super-admin membership on that target network (`site_admins` of `$idpNetworkId` or global `$super_admins`), enforced on both UI rendering and POST |
| Timing side channels | `hash_equals` for signatures; opaque errors ("access denied") on login screens rather than which check failed |

## Reporting

Security issues are reported privately via the GitHub repository's security advisories, not in public issues.

## Deployment acceptance

Use HTTPS on every participating domain and host-scoped WordPress cookies. The browser suite uses a disposable mapped-domain installation, an isolated test certificate, a deterministic test-only second factor, and a local signed-response IdP. Run the actual deployment's two-factor provider and OneLogin application through these journeys before claiming compatibility with that provider or tenant. A provider bypassing the final `login_redirect` filter will not automatically establish the hub session.
