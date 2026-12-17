=== PV Multisite Single-Sign-On ===
Tags: multisite, sso, single sign-on, saml, login
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.5.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Single sign-on for domain-mapped WordPress Multisite: sign in once, reach every site you belong to, across mapped domains and networks.

== Description ==

WordPress login cookies belong to one domain. On a multisite network with mapped domains, signing in on one site does nothing for the next: you type your password and pass two-factor again for every domain.

Pluginverse Multisite Single-Sign-On gives each network one identity site. When you open a site's login page, the page asks the identity site whether you already have a session there that may enter this site. If you do, you are signed in. If you do not, you see the normal WordPress login form.

* **Automatic sign-in** across mapped domains, or a one-click "Continue as {name}" button, per network.
* **No dead ends**: the single sign-on button appears only for people it will work for. Site-local users just see the WordPress login form.
* **Your login stays yours**: passwords and two-factor run on the site in front of you. Signing in on one site carries network staff to the others.
* **Access is never widened**: choose super admins only (default), members of the destination site, or any account. Carrying your session to another site never grants a role there.
* **Several networks, several identity sites**: works across the networks of a multi-network installation that shares one database. Networks with different identity sites stay separate.
* **External sign-in with SAML 2.0** (OneLogin, Okta, and other providers), with optional account creation on first sign-in. New accounts are Subscribers.
* **Roles from groups**: list groups from your SAML provider and the WordPress roles each one gives. Roles on the identity site follow the groups at every SAML sign-in.
* **Network settings screen and WP-CLI** commands for status and key rotation.

Sessions are handed over with signed, single-use, 60-second tickets. Each site sets its own cookies for its own domain. No third-party cookies or iframes are used, so it works in every current browser.

This plugin requires WordPress Multisite and is network-activated. The SAML feature uses the bundled [SAML PHP Toolkit](https://github.com/SAML-Toolkits/php-saml) (MIT licence).

== External services ==

Core multisite single sign-on communicates only between the sites of your own WordPress Multisite installation and makes no calls to external third-party services.

Optional SAML 2.0 external sign-in is disabled by default. When a network administrator explicitly enables and configures a SAML 2.0 identity provider (such as OneLogin, Okta, Microsoft Entra ID, or Google Workspace) in Network Admin > Settings > SSO or via the `pv_ms_sso/saml_settings` filter:

* **What is sent and when:** Clicking the external sign-in button redirects the user's browser to the administrator-configured IdP single sign-on URL with a standard SAML 2.0 `AuthnRequest` (containing the site's SP entity ID, ACS URL, and optional client site hand-off state). After authentication, the IdP posts a signed SAML 2.0 assertion back to the identity site's ACS URL containing the user's email address and any name and group attributes configured in that IdP. Group names are compared with the list a network administrator entered, and are not stored.
* **Service terms and privacy:** Because the plugin connects only to the SAML identity provider URL explicitly chosen and configured by your network administrator, data handling is governed by your organization's agreement and privacy policy with your chosen SAML identity provider.

== Installation ==

1. Upload the plugin ZIP under Network Admin > Plugins > Add New > Upload Plugin, or install it in `wp-content/plugins/`.
2. Network Activate PV Multisite Single-Sign-On.
3. Open Network Admin > Settings > SSO to choose the identity site and who may use single sign-on.
4. Test with an eligible account by signing in on the identity site, then opening another site's login page over HTTPS.

See the [setup and customization docs](https://github.com/pluginverse/pv-ms-sso#installation) for Composer, SAML, and multi-network setup.

== Frequently Asked Questions ==

= Does it work without Multisite? =

No. It solves a multisite problem: one set of users, many domains.

= Who can use single sign-on? =

Each network chooses: super admins only (the default), members of the destination site, or any account in the installation. The rule is checked when a ticket is issued and again when it is used.

= Will every visitor be redirected through the identity site? =

Opening a login page makes one quick round trip to the identity site to look for an existing session. After signing in locally, only accounts that can reach another site (super admins and members of several sites) are handed on to the identity site. Site-local users are not.

= Does signing out of one site sign me out everywhere? =

No. Sign-out is per site. Right after signing out, the login page offers "Continue as {name}" instead of signing you straight back in.

= Which role does someone get after a first SAML sign-in? =

Subscriber, unless a super admin has mapped one of their provider groups to other roles. With such a list, roles on the identity site are updated at every SAML sign-in, and someone in none of the listed groups is a Subscriber. Super admins of the identity site's network are never changed.

= Does it work with WP Multi Network? =

Yes. Network Activate this plugin on every network that takes part, because WordPress activates plugins per network, and choose the same identity site on each. User accounts are shared by all networks. Each network has its own super admins and decides who may use single sign-on on its sites.

= Can different networks use different identity sites? =

Yes. Each network designates its own identity site, and sign-in never crosses between networks that designate different ones.

= Which two-factor plugins work? =

Two-factor runs on the site where you sign in, before any hand-over. A two-factor plugin must finish through WordPress's standard `login_redirect` filter for the hand-over to the identity site to start.

= Can I use the SSO buttons on a dark login page? =

Yes. In the plugin that styles your login page or in a must-use plugin, add `add_filter( 'pv_ms_sso/dark_mode', '__return_true' );` to apply dark styling to the SSO buttons and divider. For sites with different login designs, see the [per-site customization example](https://github.com/pluginverse/pv-ms-sso/blob/main/docs/guides/customizing.md#match-a-dark-login-background).

== Screenshots ==

1. A login page that found your identity-site session offers one click.
2. Network settings: identity site, who may use single sign-on, automatic sign-in.
3. External single sign-on (SAML) settings.
4. Roles from groups: each group at your provider gives one or more roles.

== Changelog ==

= 0.5.0 =
Added:

* Give people roles on the identity site from their identity-provider groups. Under **Network Admin → Settings → SSO → Roles from groups**, or with `role_attribute` and `role_map` in `pv_ms_sso/saml_settings`, list groups and the roles each one gives. Every SAML sign-in then replaces the person's roles with those of all their listed groups, or with Subscriber when none is listed. Super admins of the identity site's network are never changed, and without a list no roles change. While a list exists, a SAML sign-in lasts at most 12 hours on the identity site.
* Pass the verified assertion's attributes to `pv_ms_sso/saml_login` as a third argument.

Changed:

* Create every account from a first SAML sign-in as a Subscriber. The role choice under **Network Admin → Settings → SSO** and the `default_role` key of `pv_ms_sso/saml_settings` are gone, and a previously saved role is ignored. Give higher roles through the group list, in wp-admin, or from code on `pv_ms_sso/saml_login`.

Security:

* Never give an account created on a first SAML sign-in the login name of a super admin. WordPress lists super admins by login name, and the list can hold a name that has no account. WP Multi Network puts `admin` on the list of every network it creates, so on an installation without an `admin` account, the first person to sign in as `admin@example.org` became a super admin of those networks. Such a name now gets a number, as names in use already did.
* Refuse single sign-on to accounts that a super admin marked as spam. WordPress refuses their password, but a SAML sign-in or an open identity-site session still let them in. Sessions that are already open last until they expire.

Fixed:

* Admit super admins of every network. On installations with several networks, the identity site compared people with its own network's super admins, so super admins of another network were refused on their own sites, and its own super admins were sent to networks that then refused them. The destination network's list now decides.
* Read SAML attribute names in any capitalization. `displayName`, `firstName`, and `lastName` were ignored, so new accounts were named after the email address, and a person identified only by an `Email` attribute was refused as unknown.
* Accept SAML responses that repeat an attribute name, as some providers do once per group. They ended in a fatal error.
* Return to the login screen with an error when a signed SAML response has no usable NameID. It ended in a fatal error.
* Hide the SAML button on networks whose identity site cannot run SAML, because the network that owns the site uses another identity site or has single sign-on turned off. The button led back to a login form. The settings screen and `wp pv-ms-sso status` now give the reason.
* Refuse network and site IDs that do not exist in `wp pv-ms-sso status` and `wp pv-ms-sso rotate-key`. They used the current network or site instead, and `rotate-key` replaced its key.
* Refuse an archived, deleted, or spam site as identity site on the settings screen. It was saved, and the main site was used without saying so.
* Use the settings and super admins of the site's own network during a sign-in, also when another plugin switched networks with WP Multi Network and did not switch back. The other network's settings and super admins applied until then.

= 0.4.0 =
Added:

* Add short-circuit configuration filters (`pv_ms_sso/settings`, `pv_ms_sso/saml_settings`, and `pv_ms_sso/signing_key`) so enterprise installs can configure SSO and load vault-backed signing keys from code with zero database reads. Invalid non-null returns fail closed with zero database access, boolean fields parse environment strings such as `'false'`/`'no'`/`'off'` safely, and unknown filtered keys emit `_doing_it_wrong()`. When `pv_ms_sso/settings` filters a network, **Network Admin → Settings → SSO** is hidden automatically; when only SAML settings or the signing key are filtered, only the corresponding form is replaced with a read-only notice and POST writes are refused.
* Report explicit configuration sources (`from filter`, `from wp-config constant`, `from database`, or `invalid filter — failing closed`), actionable warnings, and SAML SP metadata/ACS URLs in `wp pv-ms-sso status`.

Changed:

* Enqueue login button styles (`assets/css/login.css`), login session-probe JS (`assets/js/login-probe.js`), and settings-page key-rotation confirmation JS (`assets/js/settings-page.js`) through WordPress's script and style queues instead of inline `<style>`, `<script>`, and `onsubmit` markup.
* Strip non-runtime build scripts, example configs, standalone loaders, and test configs from the packaged `vendor/` directory, document optional external SAML IdP communication in `readme.txt`, and fix the WordPress.org review notes link.

Fixed:

* Bind SAML `AuthnRequest` flows to the initiating browser with an HMAC-SHA256 signed `HttpOnly` cookie (`pv_wpms_sso_saml_req`, `SameSite=None; Secure` over HTTPS), closing SAML login CSRF on both identity-site and client-site starts, and enforce `Settings::isEnabled()` on identity-site SAML start and ACS requests.
* Eliminate all anonymous transient writes across `SamlProvider`, `StateStore`, and `LocalSessionBridge` using purpose-separated HMAC-SHA256 signed `HttpOnly` cookies and a 60-second source-signed `bridge_start` initiation token (also closing unauthenticated `bridge_start` user/site enumeration).
* Guard activation, runtime, and WP-CLI hooks with `is_multisite()`, showing an admin warning notice on single-site installations instead of calling multisite-only APIs.
* Enforce super-admin membership on the target identity site's network for cross-network SAML edits and signing-key rotations (both UI and POST), and require an explicit known `action` value on settings POST requests.
* Send `Cache-Control: no-store` and `Referrer-Policy: no-referrer` on all `/authorize` redirect responses.
* Accept only roles registered on the identity site as the SAML provisioning role. The settings screen lists that site's roles and refuses any other value, and a sign-in creates no account when the stored role is no longer registered.

= 0.3.1 =
Changed:

* Use PV Multisite Single-Sign-On as the WordPress plugin and directory display name.

Fixed:

* Clean up the root site's `wp_options` signing key and transients during uninstall (previously skipped by the table-name `LIKE` pattern), flush signing keys via `delete_blog_option()`, and use `%i`/`%s` prepared SQL statements in `uninstall.php`.
* Route all remaining SSO and SAML redirects through `RedirectGuard` and `wp_safe_redirect()`.
* Unslash and sanitize all superglobal inputs across `SettingsPage`, `SamlProvider`, `SessionCheck`, `SamlFlow`, `ClientFlow`, `LocalSessionBridge`, and `LoginScreen` (including the SAML certificate textarea and `REQUEST_METHOD`).

Documentation:

* Add [WordPress.org review notes](https://github.com/pluginverse/pv-ms-sso/blob/main/docs/guides/wordpress-org-review.md) documenting genuine Plugin Check false positives for directory submissions.

= 0.3.0 =
Changed:

* Rename the plugin to Pluginverse Multisite Single-Sign-On (`pv-ms-sso`). Update the Composer package, command, and WordPress hook names. Preserve stored settings, signing keys, and existing SAML provider URLs.

= 0.2.1 =
Fixed:

* Omit a vendored PHAR build script from the release ZIP and catch blocked file types before WordPress.org submission.

= 0.2.0 =
Added:

* Add the `pv_ms_sso/dark_mode` filter for readable SSO buttons and divider on dark login backgrounds.

Documentation:

* Document multisite setup, per-site login styling, button labels, and session-check customization. Clarify that a configured signing key must use a stable secret.

= 0.1.1 =
Fixed:

* Enforce local-session hand-off eligibility in `bridge_start`, `bridge_prove`, and `bridge_complete` (not only `login_redirect`), preventing one-site accounts from opening a hub session directly.
* Enforce the 60-second maximum ticket lifetime (`exp - iat`) during ticket verification in `TicketSigner::verify()`.
* Validate SAML responses before claiming the pending `AuthnRequest` atomically in `pv_wpms_sso_jti`, so invalid or wrong-key POSTs cannot burn a live request and concurrent replays cannot both succeed.
* Establish the identity-site session when a valid SAML login is refused by a client site's destination scope, matching `pv_ms_sso/saml_login` while still denying client access.
* Pass `client_blog_id` through `rest_url()` in the session probe and evaluate shared-origin subdirectory sites against the requested site (or all matching trusting sites on that origin when omitted).
* Reject same-host protocol-relative URLs and query-only or fragment-only targets in `RedirectGuard`.
* Preserve validated `pv_wpms_sso_checked` and `redirect_to` query parameters on `wp-login.php`'s `login_post` form action without disturbing query parameters added by other plugins, so failed password submissions keep SSO state and the requested destination.

= 0.1.0 =
* Initial release.
