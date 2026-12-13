---
title: "0019: Bind SAML requests and SSO flows with signed cookies and eliminate anonymous transient writes"
description: Replace anonymous-reachable database transients in SAML, client state, and local-session bridge with purpose-separated HMAC-SHA256 signed cookies and initiation tokens, binding SAML responses to the initiating browser.
status: accepted
date: 2026-12-13
decision-makers: "Spenser Hale"
---

## Context

The WordPress.org Plugin Directory pre-review of 0.3.1 (and three independent code reviews of its claims) identified two related defects across the plugin's login-initiation flows:

1. **SAML login CSRF (`src/SamlProvider.php`):** `SamlProvider::startRedirectUrl()` stored pending `AuthnRequest` IDs in a server transient (`pv_wpms_sso_saml_req_*`) without setting a browser-bound cookie on the identity site. An attacker with a valid IdP account could obtain a signed `SAMLResponse` for their own pending request and auto-POST it through a victim's browser to `action=pv_wpms_sso_saml_acs`, establishing the attacker's identity-site session on the victim's browser (even for client-initiated flows, where client-cookie verification happened only after the hub session was already set).
2. **Unauthenticated transient allocation (`src/LocalSessionBridge.php`, `src/StateStore.php`, `src/SamlProvider.php`):** Anonymous requests to `pv_wpms_sso=bridge_start`, `pv_wpms_sso=start`, `pv_wpms_sso=saml_start`, and `action=pv_wpms_sso_saml_start` each wrote distinct transients to `wp_options` / object cache without prior authentication, allowing database or object-cache exhaustion (and `bridge_start` additionally leaked eligible `(source_blog_id, user_id)` pairs via 302 vs 403).

[Decision 0012](0012-check-the-identity-session-before-offering-sso.md) already established the principle that anonymous traffic to `wp-login.php` must not write to the database by keeping session-check state in an `HttpOnly` cookie.

## Options considered

1. **Add rate limiting / cap transients while keeping DB transients and adding a separate SAML cookie:** Leaves anonymous DB writes in place and adds cache-dependent rate-limit complexity that varies across hosts.
2. **Use purpose-separated HMAC-SHA256 signed `HttpOnly` cookies (and a source-signed initiation token for `LocalSessionBridge`):** Eliminates all three anonymous `set_transient()` call sites completely, binds every SAML `AuthnRequest` to the initiating browser via a `SameSite=None; Secure; HttpOnly` cookie (falling back to `Lax` only when non-HTTPS), authenticates `bridge_start` before any user/site check, and preserves atomic single-use replay closure in `JtiTable` only after cryptographic verification succeeds.

## Decision

We will adopt option 2 because it fixes SAML login CSRF, anonymous transient exhaustion, and the `bridge_start` enumeration oracle with one consistent cryptographic model already proven by `TicketSigner`, `JtiTable`, and `SessionCheck`:

- **SAML browser binding (`SamlProvider`):** Replace `pv_wpms_sso_saml_req_*` transients with an `HttpOnly` cookie (`pv_wpms_sso_saml_req`, `SameSite=None; Secure` over HTTPS, `SameSite=Lax` otherwise) signed with an HMAC-SHA256 key derived from the identity site's `KeyStore` key (`pv-wpms-sso/saml-req/v1`). The cookie binds `{id, client_blog_id, state, expires_at}`. `processSamlResponse()` verifies the cookie signature, expiry, and `hash_equals( $cookieRequestId, $inResponseTo )` before XML-DSig validation and before claiming `saml-req:{$inResponseTo}` atomically in `JtiTable`. `consumeAcs()` clears the cookie on success.
- **Client SSO state (`StateStore`):** Replace `pv_wpms_sso_state_*` transients with an `HttpOnly`, `SameSite=Lax` cookie (`pv_wpms_sso_state`) signed with an HMAC-SHA256 key derived from the network's identity-site key (`pv-wpms-sso/client-state/v1`), binding `{state, redirect_to, expires_at}`. `ClientFlow::callback()` verifies the signed cookie against the query `state`, clears the cookie, and relies on `JtiTable::claimTicketId()` after ticket signature verification for atomic single-use replay closure.
- **Local-session bridge (`LocalSessionBridge`):** Have `filterLoginRedirect()` (which runs on the source site only after a real completed login) mint a 60-second HMAC-SHA256 `init` token (`pv-wpms-sso/local-session-init/v1`) binding `{source_blog_id, hub_blog_id, user_id, return_to, iat, exp}`. `bridge_start` rejects any request without a valid `init` token before reading user/site details. Replace `pv_wpms_sso_bridge_*` transients with an HMAC-SHA256 signed transaction token (`pv-wpms-sso/local-session-state/v1`) stored in the hub's `HttpOnly`, `SameSite=Lax` `pv_wpms_sso_bridge_state` cookie and passed as `challenge` to `bridge_prove`. `bridge_complete` verifies cookie, query state, and source-signed proof (`pv-wpms-sso/local-session/v1`) before atomically claiming `local-session:{$state}` in `JtiTable`.

## Consequences

- Zero database or object-cache writes occur on any anonymous request to `wp-login.php`. The only remaining transient in the plugin (`pv_wpms_sso_hint_*` in `SessionCheck`) is written strictly after redeeming an IdP-signed, atomically claimed ticket.
- SAML responses from an attacker's browser are rejected on both identity-site and client-site starts before `JtiTable` is touched and before any auth cookie is set.
- Because SAML 2.0 HTTP-POST ACS delivers a cross-site POST from the IdP, production SAML deployments require HTTPS (already required by the security guide) so browsers transmit the `SameSite=None; Secure` request cookie.
- Rotating the identity site's HMAC key invalidates in-flight SAML requests, client SSO states, and local-session bridge hand-offs in addition to tickets.
- `uninstall.php` retains cleanup of the legacy `pv_wpms_sso_state_*`, `pv_wpms_sso_bridge_*`, and `pv_wpms_sso_saml_req_*` transient prefixes so upgraded installations remove any pre-existing rows.

## Revisit when

A SAML deployment needs HTTP-only (non-HTTPS) cross-site IdP POSTs, or an IdP sends SAML responses larger than typical redirect/cookie limits require different transport state.

## Links

- Spec: [Single sign-on](../specs/single-sign-on.md)
- Spec: [SAML SSO](../specs/saml-sso.md)
- Guide: [Security policy](../guides/security.md)
- Plan: [WordPress.org review fixes](../plans/2026-12-13-wordpress-org-review-fixes.md)
