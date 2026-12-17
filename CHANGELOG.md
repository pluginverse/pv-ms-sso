# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.5.0] - 2026-12-17

### Added

- Give people roles on the identity site from their identity-provider groups. Under **Network Admin → Settings → SSO → Roles from groups**, or with `role_attribute` and `role_map` in `pv_ms_sso/saml_settings`, list groups and the roles each one gives. Every SAML sign-in then replaces the person's roles with those of all their listed groups, or with Subscriber when none is listed. Super admins of the identity site's network are never changed, and without a list no roles change. While a list exists, a SAML sign-in lasts at most 12 hours on the identity site.
- Pass the verified assertion's attributes to `pv_ms_sso/saml_login` as a third argument.

### Changed

- Create every account from a first SAML sign-in as a Subscriber. The role choice under **Network Admin → Settings → SSO** and the `default_role` key of `pv_ms_sso/saml_settings` are gone, and a previously saved role is ignored. Give higher roles through the group list, in wp-admin, or from code on `pv_ms_sso/saml_login`.

### Security

- Never give an account created on a first SAML sign-in the login name of a super admin. WordPress lists super admins by login name, and the list can hold a name that has no account. WP Multi Network puts `admin` on the list of every network it creates, so on an installation without an `admin` account, the first person to sign in as `admin@example.org` became a super admin of those networks. Such a name now gets a number, as names in use already did.
- Refuse single sign-on to accounts that a super admin marked as spam. WordPress refuses their password, but a SAML sign-in or an open identity-site session still let them in. Sessions that are already open last until they expire.

### Fixed

- Admit super admins of every network. On installations with several networks, the identity site compared people with its own network's super admins, so super admins of another network were refused on their own sites, and its own super admins were sent to networks that then refused them. The destination network's list now decides.
- Read SAML attribute names in any capitalization. `displayName`, `firstName`, and `lastName` were ignored, so new accounts were named after the email address, and a person identified only by an `Email` attribute was refused as unknown.
- Accept SAML responses that repeat an attribute name, as some providers do once per group. They ended in a fatal error.
- Return to the login screen with an error when a signed SAML response has no usable NameID. It ended in a fatal error.
- Hide the SAML button on networks whose identity site cannot run SAML, because the network that owns the site uses another identity site or has single sign-on turned off. The button led back to a login form. The settings screen and `wp pv-ms-sso status` now give the reason.
- Refuse network and site IDs that do not exist in `wp pv-ms-sso status` and `wp pv-ms-sso rotate-key`. They used the current network or site instead, and `rotate-key` replaced its key.
- Refuse an archived, deleted, or spam site as identity site on the settings screen. It was saved, and the main site was used without saying so.
- Use the settings and super admins of the site's own network during a sign-in, also when another plugin switched networks with WP Multi Network and did not switch back. The other network's settings and super admins applied until then.

## [0.4.0] - 2026-12-13

### Added

- Add short-circuit configuration filters (`pv_ms_sso/settings`, `pv_ms_sso/saml_settings`, and `pv_ms_sso/signing_key`) so enterprise installs can configure SSO and load vault-backed signing keys from code with zero database reads. Invalid non-null returns fail closed with zero database access, boolean fields parse environment strings such as `'false'`/`'no'`/`'off'` safely, and unknown filtered keys emit `_doing_it_wrong()`. When `pv_ms_sso/settings` filters a network, **Network Admin → Settings → SSO** is hidden automatically; when only SAML settings or the signing key are filtered, only the corresponding form is replaced with a read-only notice and POST writes are refused.
- Report explicit configuration sources (`from filter`, `from wp-config constant`, `from database`, or `invalid filter — failing closed`), actionable warnings, and SAML SP metadata/ACS URLs in `wp pv-ms-sso status`.

### Changed

- Enqueue login button styles (`assets/css/login.css`), login session-probe JS (`assets/js/login-probe.js`), and settings-page key-rotation confirmation JS (`assets/js/settings-page.js`) through WordPress's script and style queues instead of inline `<style>`, `<script>`, and `onsubmit` markup.
- Strip non-runtime build scripts, example configs, standalone loaders, and test configs from the packaged `vendor/` directory, document optional external SAML IdP communication in `readme.txt`, and fix the WordPress.org review notes link.

### Fixed

- Bind SAML `AuthnRequest` flows to the initiating browser with an HMAC-SHA256 signed `HttpOnly` cookie (`pv_wpms_sso_saml_req`, `SameSite=None; Secure` over HTTPS), closing SAML login CSRF on both identity-site and client-site starts, and enforce `Settings::isEnabled()` on identity-site SAML start and ACS requests.
- Eliminate all anonymous transient writes across `SamlProvider`, `StateStore`, and `LocalSessionBridge` using purpose-separated HMAC-SHA256 signed `HttpOnly` cookies and a 60-second source-signed `bridge_start` initiation token (also closing unauthenticated `bridge_start` user/site enumeration).
- Guard activation, runtime, and WP-CLI hooks with `is_multisite()`, showing an admin warning notice on single-site installations instead of calling multisite-only APIs.
- Enforce super-admin membership on the target identity site's network for cross-network SAML edits and signing-key rotations (both UI and POST), and require an explicit known `action` value on settings POST requests.
- Send `Cache-Control: no-store` and `Referrer-Policy: no-referrer` on all `/authorize` redirect responses.
- Accept only roles registered on the identity site as the SAML provisioning role. The settings screen lists that site's roles and refuses any other value, and a sign-in creates no account when the stored role is no longer registered.

## [0.3.1] - 2026-12-07

### Changed

- Use PV Multisite Single-Sign-On as the WordPress plugin and directory display name.

### Fixed

- Clean up the root site's `wp_options` signing key and transients during uninstall (previously skipped by the table-name `LIKE` pattern), flush signing keys via `delete_blog_option()`, and use `%i`/`%s` prepared SQL statements in `uninstall.php`.
- Route all remaining SSO and SAML redirects through `RedirectGuard` and `wp_safe_redirect()`.
- Unslash and sanitize all superglobal inputs across `SettingsPage`, `SamlProvider`, `SessionCheck`, `SamlFlow`, `ClientFlow`, `LocalSessionBridge`, and `LoginScreen` (including the SAML certificate textarea and `REQUEST_METHOD`).

### Documentation

- Add [WordPress.org review notes](docs/guides/wordpress-org-review.md) documenting genuine Plugin Check false positives for directory submissions.

## [0.3.0] - 2026-12-17

### Changed

- Rename the plugin to Pluginverse Multisite Single-Sign-On (`pv-ms-sso`). Update the Composer package, command, and WordPress hook names. Preserve stored settings, signing keys, and existing SAML provider URLs.

## [0.2.1] - 2026-12-17

### Fixed

- Omit a vendored PHAR build script from the release ZIP and catch blocked file types before WordPress.org submission.

## [0.2.0] - 2026-12-17

### Added

- Add the `pv_wpms_sso/dark_mode` filter for readable SSO buttons and divider on dark login backgrounds.

### Documentation

- Document multisite setup, per-site login styling, button labels, and session-check customization. Clarify that a configured signing key must use a stable secret.

## [0.1.1] - 2026-12-07

### Fixed

- Enforce local-session hand-off eligibility in `bridge_start`, `bridge_prove`, and `bridge_complete` (not only `login_redirect`), preventing one-site accounts from opening a hub session directly.
- Enforce the 60-second maximum ticket lifetime (`exp - iat`) during ticket verification in `TicketSigner::verify()`.
- Validate SAML responses before claiming the pending `AuthnRequest` atomically in `pv_wpms_sso_jti`, so invalid or wrong-key POSTs cannot burn a live request and concurrent replays cannot both succeed.
- Establish the identity-site session when a valid SAML login is refused by a client site's destination scope, matching `pv_wpms_sso/saml_login` while still denying client access.
- Pass `client_blog_id` through `rest_url()` in the session probe and evaluate shared-origin subdirectory sites against the requested site (or all matching trusting sites on that origin when omitted).
- Reject same-host protocol-relative URLs and query-only or fragment-only targets in `RedirectGuard`.
- Preserve validated `pv_wpms_sso_checked` and `redirect_to` query parameters on `wp-login.php`'s `login_post` form action without disturbing query parameters added by other plugins, so failed password submissions keep SSO state and the requested destination.

## [0.1.0] - 2026-11-10

### Added

- Reuse completed local sign-ins across mapped HTTPS domains through a browser-bound, single-use hand-off to the identity site. Preserve local password/two-factor login and destination-site membership; refuse conflicting hub identities.
- Hand off only accounts that can reach another site — super admins of any network using the identity site, and members of several sites when the scope allows members. Site-local users are never redirected. The `pv_wpms_sso/hand_off_local_login` filter overrides the rule.
- Executable BDD for local, network, cross-network, and OneLogin journeys, with stable behavior IDs and isolated HTTPS browser checks.
- Login-page session check: opening a site's login page asks the network's root or designated identity site, by one redirect, whether this browser already has a session that may enter the site. If so you are signed in automatically with a signed single-use ticket (or, per network, offered "Continue as {name}"); if not, the normal login form appears with no SSO button. Works in every browser, across mapped domains and across networks of a wp-multi-network (same-database) install; networks with different identity sites stay separate. Super-admin-default scope, configurable per network. The `pv_wpms_sso/check_session_on_login_page` filter restores the always-visible button.
- Network admin settings screen (Settings → SSO): enable/disable, identity site selection (root or designated, cross-network capable), scope, automatic sign-in, button label, signing-key rotation.
- Distribution: versioned release archives, Composer metadata for requiring tagged versions, and a WordPress.org `readme.txt` with listing artwork.
- WP-CLI commands: `wp pv-wpms-sso status`, `wp pv-wpms-sso rotate-key`.
- External single sign-on via SAML 2.0 (OneLogin, Okta, any SAML IdP): an additional login button, SP metadata endpoint, strict signature/audience/replay validation at the identity site, email-based user mapping with opt-in auto-provisioning, and the same ticket hand-off into every site of the network. Powered by bundled onelogin/php-saml (MIT).

### Fixed

- Keep every query argument of the post-login destination through the identity-site hand-off, and stop a crafted destination from overriding hand-off parameters.
- Keep WordPress's default landing page after a local login: members who cannot edit posts reach their profile, and accounts without a role on the site are redirected by WordPress as before.
- Tolerate unexpected `login_redirect` values from other plugins instead of failing the login.
- Remove local-session hand-off transients on uninstall.
- Preserve root-relative return paths on subdirectory sites and match session-probe origins by scheme, hostname, and port.
- Return SAML users to their registered mapped-domain destination instead of the hub fallback; use the destination dashboard when no return path was requested.
- Recognize the hub's valid login cookie during nonce-less SSO REST redirects and session probes, without changing authentication on other REST routes.
- Enforce destination scope inside ticket redemption and reject archived/deleted/spam sites as trusted SSO sources or clients.
- Describe the broad `network_users` scope as any account in the shared installation, rather than implying network membership.
