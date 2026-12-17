---
title: "SAML SSO"
description: External single sign-on via SAML 2.0 (OneLogin, Okta, ...) terminating at the identity site and continuing through the ticket flow.
status: current
---

## Intent

Networks whose users live in an external identity provider need a way in without local WordPress passwords: an "Sign in with OneLogin" button on every login screen that carries a user with a live IdP session through to the site they wanted — across all mapped domains, with exactly one external prompt (and none at all when the IdP session already exists).

## Behavior

- The provider entity ID, ACS URL, and network settings key retain their original spellings after the plugin rename. An existing SAML application can continue using the same configuration.
- External SSO is a hub-and-spoke flow: the network's identity site is the only SAML service provider (decision 0005). One IdP application per network — entity ID `{identity site}/wp-json/pv-wpms-sso/v1/saml/metadata`, ACS `{identity site}/wp-login.php?action=pv_wpms_sso_saml_acs`.
- The identity site's network stores the IdP application in the network option `pv_wpms_sso_saml`: enabled (default false), idp_entity_id, idp_sso_url, idp_x509cert (PEM or base64 body, collapsed on save), button_label (default "Sign in with OneLogin"), auto_provision (default false), role_attribute (default `groups`), role_map (group value to list of role names, default empty). Partial saves merge over stored values, and boolean fields accept booleans and standard boolean strings (`'false'`, `'no'`, `'off'`, `'0'`, `''` evaluate to `false`). The `pv_ms_sso/saml_settings` filter (`?array $settings, int $networkId`, default `null`, decision 0018) runs before `get_network_option()`: returning an array merges over plugin defaults (including certificate collapsing; unknown keys emit `_doing_it_wrong()`) without reading the database; returning `null` falls back to the stored option; non-null, non-array returns emit `_doing_it_wrong()` and fail closed with SAML disabled and zero database reads. `SamlSettings::save()` refuses writes with `_doing_it_wrong()` while filtered. When only SAML settings are filtered and the **Settings → SSO** screen remains visible, the screen keeps the SP metadata/ACS URLs (and any invalid-filter error notice) visible, replaces the SAML form with a code-configured notice, and refuses SAML POST submissions. When a network uses another network's identity site, editing the SAML application requires super-admin membership on the identity site's own network (enforced in both UI and POST).
- Every account the plugin creates is a Subscriber on the identity site (decision 0020). There is no role setting, and the settings screen says so next to the auto-provisioning checkbox. A `default_role` stored by 0.4.0 or earlier is ignored and dropped on the next save; one returned by `pv_ms_sso/saml_settings` is ignored and emits the unknown-key `_doing_it_wrong()`. Higher roles come from the group map, from wp-admin, or from code on `pv_ms_sso/saml_login`.
- **Roles from groups** (decision 0021): when `role_map` has entries, every successful SAML sign-in makes the person's roles on the identity site match the map, for new and existing accounts.
  - Groups are all values of the attribute named by `role_attribute`, sent as several values of one attribute or as a repeated attribute. The attribute name matches in any capitalization, and groups sent under several spellings all count; a group value must match exactly.
  - Every matching group counts. Its roles are combined without duplicates, in the order of the map. Roles set by hand are replaced.
  - No matching group, or no group attribute at all, means Subscriber, or no role on an identity site that does not register Subscriber.
  - A mapped role the identity site does not register is skipped. The settings screen and `wp pv-ms-sso status` name it in a warning.
  - Super admins of the identity site's network are never changed. Roles on other sites, individually granted capabilities, and super-admin status are never changed for anyone.
  - An empty map changes no roles.
  - The session a SAML sign-in opens on the identity site lasts at most 12 hours while a map is configured, because roles are compared only at a sign-in. A shorter `auth_cookie_expiration` set by the site stays in force. Without a map the session length is WordPress's own.
- The settings screen edits the map as a table with one row per group and a checkbox per registered role. Rows can be added and removed with JavaScript; without it, one empty row per save is available and a row is removed by clearing it. A group without a role, a role without a group, an unregistered role, or a group or attribute name that `sanitize_text_field()` would change saves nothing, shows an error, and keeps what was entered. Invalid parts of a `role_map` from `pv_ms_sso/saml_settings` (a group without a list, a role that is not text or repeats, two names that differ only in surrounding spaces) are ignored and emit `_doing_it_wrong()`.
- Every login screen of the network (client sites and the identity site itself) shows the external button when the library is present, network SSO is enabled, and the identity site's network has SAML configured, has network SSO enabled, and uses that site as its own identity site. SAML runs only on such a site, so when another network designates a different one, the button stays away and the settings screen and `wp pv-ms-sso status` say why. It renders alongside the network SSO button.
- The SAML button and divider follow `pv_ms_sso/dark_mode` even on pages where only the SAML button renders. See [Single sign-on](single-sign-on.md) for the filter contract.
- Client-site start (`wp-login.php?pv_wpms_sso=saml_start`): creates the same state binding as network SSO (10-minute HMAC-signed HttpOnly cookie on the client, zero transient writes), then hops to the identity site's entry carrying `client_blog_id` + `state`. Identity-site start (`action=pv_wpms_sso_saml_start`) and ACS (`action=pv_wpms_sso_saml_acs`) run only when network SSO is enabled and SAML is configured on the identity site.
- SP flow: a php-saml `AuthnRequest` (email NameID format) is deflated and sent to the IdP SSO URL via redirect binding; the request ID, identity blog ID, and optional `{client_blog_id, state}` are stored in a 10-minute HMAC-SHA256 signed HttpOnly cookie (`pv_wpms_sso_saml_req`, `SameSite=None; Secure` over HTTPS, `SameSite=Lax` otherwise; purpose-separated key `pv-wpms-sso/saml-req/v1`; zero transient writes, decision 0019). `RelayState` mirrors the client parameters for the IdP's benefit; redemption trusts only the verified signed cookie.
- ACS (POST): first verifies the signed `pv_wpms_sso_saml_req` cookie, expiry, and `InResponseTo` match before XML-DSig validation or replay table access, so missing, tampered, expired, or cross-browser POSTs cannot burn a live flow or set an attacker's identity-site session. Then runs `OneLogin\Saml2\Response` validation in strict mode — message signature against the configured certificate (RSA-SHA256, `wantMessagesSigned`), audience = this SP's entity ID, destination = the ACS URL, timestamp window — and only after validation succeeds atomically claims `saml-req:{InResponseTo}` in `pv_wpms_sso_jti` (and clears the request cookie on successful login).
- User mapping (decision 0007): email from NameID when it contains `@`, else the first of `email` / `mail` / `user.email` / `urn:oid:0.9.2342.19200300.100.1.3`; exact email match to an existing user; when `auto_provision` is on, unknown emails get a network user (username = sanitized local part, numbered when an account has it or any network lists it as a super admin; uncommunicated random password; Subscriber on the identity site; display name from `displayName` or first+last attributes). Attribute names match in any capitalization; when an assertion carries several spellings of a name, the first value under the lowercase one is used, or of another spelling when that has none. If the identity site does not register Subscriber, the account is created without capabilities. No match and no account created: `saml_unknown_user`. An account marked as spam: `access_denied`, with no session, role change, or `pv_ms_sso/saml_login` (decision 0023).
- On success the ACS applies the group map, fires `pv_ms_sso/saml_login` with the user ID, the identity site's ID, and the verified assertion's attributes (name to list of values, names as the provider spells them), and sets the identity site's cookies. Roles changed on that action are in place before the visitor continues. With a stored client, it applies the same mint-time policy as `authorize` (trust + destination-network scope) and redirects to the client callback with a ticket from `TicketIssuer` — everything after identity confirmation is the network SSO flow. Without a client, it redirects to the user's dashboard.
- The ACS permits the generated callback host only after checking it against the stored client site URL, then uses `wp_safe_redirect`. An empty final return path lands on the destination dashboard.
- Validation failures, including a signed response whose NameID is missing, empty, or encrypted, redirect to a login screen with `saml_invalid_response`; the reason is available to admins via the `pv_ms_sso/saml_validation_failed` action, never shown to the browser.
- The SP metadata endpoint (`GET /wp-json/pv-wpms-sso/v1/saml/metadata`) serves the SP entity descriptor; it responds 404 on sites that are not the network's identity site.
- SAML users are subject to the destination network's `pv_wpms_sso.scope` at mint and redemption like anyone else — with the default `super_admins` scope they are kept out of client sites until the network widens the scope.
- All SAML wiring no-ops when the bundled library is absent (`saml_library_available()`); network SSO is unaffected and the settings page shows a warning.

## Acceptance criteria

- Settings defaults, certificate collapsing, partial-save merge, short-circuit `pv_ms_sso/saml_settings` filter without DB reads, and SAML form suppression when filtered (`tests/Unit/SamlSettingsTest.php`, `tests/Integration/KeyStoreAndSettingsTest.php`, `tests/Integration/SettingsPageTest.php`)
- Email mapping NameID-first, attribute fallback, none; display, first, last name and email attributes in any capitalization, lowercase first (`tests/Integration/SamlFlowTest.php`)
- The button shows only when the identity site can run SAML (`tests/Integration/MembershipJourneyTest.php`); the settings screen and the status command say when it cannot (`tests/Integration/SettingsPageTest.php`, `tests/Integration/CommandsTest.php`)
- SP metadata served on the identity site with ACS and email NameID format (`tests/Integration/SamlFlowTest.php`)
- Start builds a deflated AuthnRequest redirect with a signed browser-binding cookie, RelayState, and zero transient writes (`tests/Integration/SamlFlowTest.php`)
- Full crypto round trip: response signed with a generated IdP keypair validates, provisions the user, and issues an audience-bound ticket to the client site (`tests/Integration/SamlFlowTest.php`)
- Missing, tampered, expired, wrong-key, or cross-browser SAML request cookies (on both client-site and identity-site starts), replayed response (including atomic claim), response to an unknown request, wrong signing key (without burning the pending request), foreign audience, unknown user without provisioning, a response without a NameID, and disabled network SSO on the identity site are all rejected; scope denial still establishes the identity-site user while refusing client access (`tests/Integration/SamlFlowTest.php`)

- A created account never gets the login name of a super admin of any network, whether or not an account has that name (`tests/Integration/SamlFlowTest.php`, `tests/Integration/MembershipJourneyTest.php`)
- An account marked as spam gets no identity-site session and keeps its roles (`tests/Integration/SamlFlowTest.php`)
- A created account is a Subscriber whatever role an earlier version stored or code returns; an existing account keeps its role; a role granted on `pv_ms_sso/saml_login` holds after sign-in; without a registered Subscriber role the account has no capabilities (`tests/Integration/SamlFlowTest.php`)
- The SAML form offers no role for new accounts, says they are Subscribers, and ignores a posted role (`tests/Integration/SettingsPageTest.php`)
- Roles of several groups combine once each in map order, under any spelling of the attribute; no match gives Subscriber, or no role where Subscriber is not registered; unregistered roles are skipped (`tests/Unit/RoleMappingTest.php`, `tests/Integration/SamlFlowTest.php`)
- With a map, a sign-in gives a new account its roles and replaces an existing account's; individually granted capabilities stay; super admins of the identity site's network keep their roles, those of other networks do not; an empty map changes nothing; multi-value and repeated group attributes both work; `pv_ms_sso/saml_login` runs afterwards with the attributes; the session is capped at 12 hours (`tests/Integration/SamlFlowTest.php`)
- The settings screen saves several roles per group, refuses incomplete rows, unregistered roles, and names it cannot store unchanged without losing what was typed, and warns about stored roles that are no longer registered (`tests/Integration/SettingsPageTest.php`)
- `role_attribute` and `role_map` are normalized from storage and from code (`tests/Unit/SamlSettingsTest.php`); every ignored part of a map from code is reported (`tests/Integration/SamlFlowTest.php`); the status command reports them (`tests/Integration/CommandsTest.php`)

- Executable OneLogin examples: `tests/Behavior/features/onelogin.feature` (`SAML-001`–`SAML-004`), using real signed SAML responses and the existing php-saml validation path.
- Browser acceptance uses a local test IdP and separate HTTPS domains. It proves the browser hand-off, not a production OneLogin application's configuration.

## Non-goals

- IdP-initiated (unsolicited) responses; SLO/logout propagation.
- Multiple IdPs per network; per-site SP topology; signed AuthnRequests.
- Role names taken straight from the assertion; matching groups by pattern; splitting one attribute value into several groups.
- Group-mapped roles on sites other than the identity site, individual capabilities, and super-admin status.
- Ending sessions or blocking local WordPress passwords when the provider removes someone.
- OIDC / OAuth providers.

## Constraints

- Requests and responses must complete within 10 minutes of the AuthnRequest.
- Message-signed responses required (RSA-SHA256); assertion-only signing is rejected — configure OneLogin/Okta to sign the response (the default).
- The plugin ships php-saml in `vendor/` via the built package; a source checkout without `composer install` has SAML inactive.

## Decisions

- [0005: Terminate external SSO at the identity site](../decisions/0005-terminate-external-sso-at-the-identity-site.md)
- [0006: Bundle onelogin/php-saml for the SAML client](../decisions/0006-bundle-onelogin-php-saml-for-the-saml-client.md)
- [0007: Map SAML users by email, provision on opt-in](../decisions/0007-map-saml-users-by-email-provision-on-opt-in.md)
- [0018: Configure SSO settings and signing keys from code via short-circuit filters](../decisions/0018-configure-sso-from-code-via-short-circuit-filters.md)
- [0019: Bind SAML requests and SSO flows with signed cookies and eliminate anonymous transient writes](../decisions/0019-bind-sso-flows-with-signed-cookies-and-no-anonymous-transients.md)
- [0020: Create every SAML account as a Subscriber](../decisions/0020-create-every-saml-account-as-subscriber.md)
- [0021: Map identity-provider groups to WordPress roles at every sign-in](../decisions/0021-map-identity-provider-groups-to-roles.md)
