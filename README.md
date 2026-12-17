<img src="assets/icon.svg" width="64" height="64" alt="">

# Pluginverse Multisite Single-Sign-On

One identity site, one login — credentials **and two-factor** — then signed single-use tickets into every site of a domain-mapped WordPress Multisite install. Super admins stop re-typing their password and re-doing 2FA for every mapped domain. Works across networks of a [wp-multi-network](https://github.com/johnbillion/wp-multi-network) (same-database) install too.

## The problem it solves

WordPress auth cookies are host-scoped. On a network of domain-mapped sites, a session on the network's main site is invisible on every mapped domain: to work on `shop.example.net` after signing in at `network.example.com`, you re-enter credentials and pass two-factor again — per domain, every time.

## How it works

1. Opening a site's `wp-login.php` makes one invisible round trip to the network's **identity site** — its root site, or any designated site in the install — asking whether this browser already has a session there that may enter this site.
2. It does? A 60-second **HMAC-signed, single-use ticket** comes back and you are **signed in automatically**, no click. (Per network you can switch this to a **"Continue as {name}"** button; right after signing out you always get the button, so logging out stays logged out.)
3. It does not, or your account may not enter this site? You get the normal WordPress login form with **no SSO button** — nothing to click that could fail. Sign in on the site as usual.
4. The site verifies every ticket (signature, expiry, issuer/audience binding, state, single-use claim) and sets **its own** auth cookies for its own domain. No shared cookies, no third-party cookies, no iframes — it works in every browser.

Each network picks its own identity site, so one installation can run several independent sign-on domains: sessions never cross between networks that designate different identity sites.

Replay, login CSRF, and open redirects are closed by design — the [security guide](docs/guides/security.md) has the threat table.

For accounts that can reach another site — super admins, and members of more than one site when the scope allows members — a completed local login on a participating mapped site also establishes the identity-site session through a browser-bound hand-off, then returns you to your original site. Site-local users are never redirected: their login does not touch the identity site. Later, use the destination's SSO button without repeating that login. The hand-off preserves local password/2FA handling and never grants a site role. A conflicting account already signed into the identity site is refused rather than replaced.

For membership-limited access, configure **Who can use SSO** as **Members of the destination site** (`site_members`) on each network. One-site users stay local; multi-site users can reach their member sites; cross-network users need a role on the specific destination site. **Any account in the shared installation** (`network_users`) deliberately grants broader access and does not check network membership. The default remains super admins only.

Existing local sessions that predate a hand-off are not discovered across domains. Complete a participating local login or sign into the identity site first. Two-factor providers that bypass the final WordPress `login_redirect` filter need a provider-specific integration.

## Features

- **Root-site or designated-site identity** per network; designating another network's site gives cross-network SSO with zero extra registration.
- **Scopes**: super admins only (default), members of the destination site, or any account in the shared installation — enforced at mint *and* at redemption, filterable.
- **Login-page session check**: automatic sign-in or one-click "Continue as", and no button for anyone it would refuse.
- **External SSO via SAML 2.0** (OneLogin, Okta, any SAML IdP): one more button on every login screen, terminating at the identity site and continuing through the same ticket flow. Email-based user mapping, opt-in auto-provisioning, and roles from identity-provider groups. See [External SSO (SAML)](#external-sso-saml).
- **Network settings screen** (Settings → SSO) and **WP-CLI** (`wp pv-ms-sso status`, `wp pv-ms-sso rotate-key`).
- **Key management**: one HMAC key per identity site, lazily generated, rotatable from the UI or CLI, overridable via the `pv_ms_sso/signing_key` filter or a `PV_MS_SSO_KEY` wp-config constant.
- **Code-first configuration**: short-circuit filters (`pv_ms_sso/settings`, `pv_ms_sso/saml_settings`, `pv_ms_sso/signing_key`) supply configuration from code or secret vaults with zero database reads and hide the corresponding admin forms automatically.
- Bundled php-saml for external SSO; PHP 8.2+, WordPress 6.5+, network-activated. Test tooling is development-only.

## Installation

Upload `pv-ms-sso.zip` from a [release](https://github.com/pluginverse/pv-ms-sso/releases) (it bundles the SAML library) and **Network Activate**. Then open **Network Admin → Settings → SSO**.

With Composer, add the repository and require a tagged version:

```sh
composer config repositories.pv-ms-sso vcs https://github.com/pluginverse/pv-ms-sso
composer require pluginverse/pv-ms-sso:^0.3
```

Composer installs the SAML library into your project's `vendor/`; details and requirements are in [Releasing](docs/guides/releasing.md#composer). From a clone, run `composer install --no-dev` inside the plugin folder.

### Upgrade from PV WPMS SSO

Network-deactivate the old plugin, then install and network-activate `pv-ms-sso` on the same installation. Both versions read the same stored settings and signing keys. Take the old files out of the plugins directory through your deployment tooling. The WordPress **Delete** button runs uninstall cleanup and removes the shared SSO data.

Composer deployments replace `pluginverse/pv-wpms-sso` with `pluginverse/pv-ms-sso` in the same dependency update. In custom code, use the `pv_ms_sso/` hook prefix and the `wp pv-ms-sso` command. Existing SAML provider URLs and entity IDs still work. For a key supplied in `wp-config.php`, the new name is `PV_MS_SSO_KEY`. The old `PV_WPMS_SSO_KEY` constant remains valid when the new one is absent.

### Configuring

| Setting | Values | Default |
|---|---|---|
| Enable single sign-on | on / off | on |
| Identity site | root site of this network, or a designated site ID (any site of the install) | root site |
| Who can use SSO | super admins / destination-site members / any account in the shared installation | super admins |
| Automatic sign-in | on (sign in at once) / off (show "Continue as {name}") | on |
| Button label | free text | "Sign in with {network name}" |

### Several networks (WP Multi Network)

One installation can hold several networks, usually managed with [WP Multi Network](https://wordpress.org/plugins/wp-multi-network/). To sign in once for all of them:

1. **Network Activate this plugin on every network that takes part.** WordPress activates plugins per network, and a new network starts without this one.
2. On each network, under **Settings → SSO**, choose the same identity site: the ID of one site, which may belong to another network.
3. Set **Who can use single sign-on** on each network. A network's own setting controls access to its sites.

What the networks share, and what they do not:

| | Scope |
|---|---|
| User accounts | The whole installation. An account created on a first SAML sign-in exists for every network. |
| Roles | One site. [Roles from groups](#external-sso-saml) apply to the identity site; [code can set them on other sites](docs/guides/customizing.md#roles-on-other-sites-or-your-own-rule). |
| Super admins | One network. Someone counts as a super admin only for sites of the networks that list them. |
| SSO settings | One network. |
| SAML settings | The network the identity site belongs to. If you move that site to another network, enter them again there. |

After saving, sign in on the identity site and open another site's `wp-login.php` over HTTPS. With an eligible account, expect automatic sign-in or the **Continue as** button, depending on the destination network's settings. `wp pv-ms-sso status --url=https://client.example.com` shows the effective settings for that site.

If your platform keeps configuration or signing keys outside the database, use the `pv_ms_sso/settings`, `pv_ms_sso/saml_settings`, and `pv_ms_sso/signing_key` filters (or a stable secret for `PV_MS_SSO_KEY`). See [Code-based configuration and signing key setup](https://github.com/pluginverse/pv-ms-sso/blob/main/docs/guides/customizing.md#configure-settings-in-code-zero-database-reads).

## External SSO (SAML)

When your users live in OneLogin (or any SAML 2.0 IdP), the identity site becomes the SAML service provider — one IdP application per network, one button on every login screen. A user with a live OneLogin session clicks through with no prompt anywhere; the assertion terminates at the identity site and the ticket flow carries them into the site they asked for.

Setup, under **Network Admin → Settings → SSO → External single sign-on (SAML)**:

1. Enable it and paste the three IdP application values (entity ID, single sign-on URL, X.509 certificate).
2. Copy the shown **metadata URL** and **ACS URL** into the OneLogin application (SAML 2.0 connector). Set the NameID to email and keep the default *Sign SAML Response* (message-signed, RSA-SHA256).
3. Pick a button label (default "Sign in with OneLogin") and decide whether unknown emails may auto-provision network users (off by default). New accounts are Subscribers on the identity site.
4. Optional: under **Roles from groups**, list groups from your provider and the WordPress roles each one gives. Someone in several groups gets all of their roles. Once a group is listed, every SAML sign-in replaces the person's roles on the identity site, and anyone without a listed group becomes a Subscriber. Super admins of the identity site's network are never changed. See [provider notes and roles on other sites](docs/guides/customizing.md#give-people-roles-from-their-identity-provider-groups).

Users signing in through SAML pass the same destination-network scope as everyone else — set **Who can use single sign-on** to `network_users` or `site_members` when the IdP is the front door.

## Hooks

### Filters

- `pv_ms_sso/settings` (`?array $settings, int $network_id`) — short-circuit network SSO settings before reading the database. Return an array (omitted keys take defaults) to configure from code and hide **Network Admin → Settings → SSO** for that network, or `null` to use stored settings.
- `pv_ms_sso/saml_settings` (`?array $settings, int $network_id`) — short-circuit external SAML settings before reading the database. Return an array to configure from code (hiding the SAML form on **Settings → SSO**), or `null` to use stored settings.
- `pv_ms_sso/signing_key` (`?string $signing_key, int $idp_blog_id`) — short-circuit the HMAC signing key before checking `PV_MS_SSO_KEY` or reading the database. Return 64 lowercase hexadecimal characters (for secret-vault functions or per-IdP-site keys), or `null` to fall back.
- `pv_ms_sso/button_label` (string, $network_name) — filters the configured network button label or its default, "Sign in with {network name}".
- `pv_ms_sso/dark_mode` (bool, $blog_id) — return `true` to use dark-background styling for the network and SAML buttons and their divider. Defaults to `false` (light styling). `$blog_id` is the current login site's ID.
- `pv_ms_sso/user_may_sso` (bool, $user_id, $client_blog_id) — override the scope policy; applies at mint and redemption.
- `pv_ms_sso/check_session_on_login_page` (bool, $blog_id) — return `false` to skip the automatic login-page redirect and show the network button on eligible client login screens.
- `pv_ms_sso/hand_off_local_login` (bool, $user, $source_blog_id) — whether a completed local login is handed off to the identity site. Default: super admins of any network using that identity site, and multi-site members unless the scope is super admins only. Return true for staff your platform grants network reach some other way.
- `pv_ms_sso/allowed_redirect_hosts` — extra allowed redirect hosts (list of `host` / `host:port`), empty by default.

To enable dark styling across your install, add this to a must-use plugin or the code that styles your login page.

```php
add_filter( 'pv_ms_sso/dark_mode', '__return_true' );
```

See [Customization](https://github.com/pluginverse/pv-ms-sso/blob/main/docs/guides/customizing.md) for per-site styling, custom labels, and session-check examples.

### Actions

- `pv_ms_sso/sso_login` ($user_id, $blog_id, $ticket) — fires after a successful SSO login, before the final redirect.
- `pv_ms_sso/saml_login` ($user_id, $blog_id, $attributes) — fires after a successful SAML login on the identity site, once mapped roles are applied. `$attributes` holds the verified assertion's attributes.
- `pv_ms_sso/saml_validation_failed` ($reason, $current_user_id) — validation failure detail for admin logging; never shown to users.

## Development

```sh
composer install        # dev tooling
composer test-unit      # pure unit tests, no WordPress needed
composer env:start      # wp-env multisite environment (Docker)
composer test           # full suite (unit + integration) under wp-env
composer phpstan        # static analysis, level 9
composer test-bdd        # executable user journeys in wp-env
composer test-trace      # stable behavior ID validation
npm ci
npx playwright install chromium
npm run browser:start   # separate, disposable mapped-domain environment
npm run browser:seed
npm run test:browser     # real HTTPS cookies, network routing, local test IdP
npm run browser:stop
```

Suite boundaries and provider limitations are documented in [Testing](docs/guides/testing.md). Versions are cut as described in [Releasing](docs/guides/releasing.md). Expected Plugin Check false positives (nonce-less cross-domain SSO/SAML callbacks and uncached custom replay-table queries) are documented for directory submissions in [WordPress.org review notes](docs/guides/wordpress-org-review.md).

Design docs live in [`docs/`](docs/index.md): the living [spec](docs/specs/single-sign-on.md), [decision records](docs/decisions/), and the [security guide](docs/guides/security.md).

## Roadmap

- [x] Executable BDD plus HTTPS browser tests of mapped-domain and cross-network sign-in
- [ ] `roles:` scope values (e.g., editors of the destination site)
- [ ] Multiple SAML IdPs per network

## License

GPL-3.0-or-later — see [LICENSE.txt](LICENSE.txt). The built package bundles [onelogin/php-saml](https://github.com/SAML-Toolkits/php-saml) (MIT) and its dependencies.
