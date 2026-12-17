---
title: Customize Pluginverse Multisite Single-Sign-On
description: Configure SSO login button appearance, labels, session checks, and signing keys.
---

## Add site customizations

Put PHP snippets in an existing site-specific plugin or create `wp-content/mu-plugins/pv-ms-sso-customizations.php` with an opening `<?php` tag. A must-use plugin loads across the installation, so use the current site ID when a rule only applies to selected sites.

## Match a dark login background

Return `true` from `pv_ms_sso/dark_mode` to style the network button, the SAML button, and the divider for a dark login background. The default is `false`. Choose the value that matches the site's background. The setting applies to the SSO controls below the WordPress form.

If the same dark login design applies across the installation, use this filter.

```php
add_filter( 'pv_ms_sso/dark_mode', '__return_true' );
```

If only some sites use the dark design, use their site IDs. Replace `12` and `34` with the IDs from **Network Admin → Sites**.

```php
add_filter( 'pv_ms_sso/dark_mode', static function ( bool $darkMode, int $blogId ): bool {
    return in_array( $blogId, [ 12, 34 ], true ) ? true : $darkMode;
}, 10, 2 );
```

## Change button text

Use **Network Admin → Settings → SSO → Button label** for the standard network label. Use **External single sign-on (SAML)** in the identity site's network settings for the SAML label. The personalized network button uses **Continue as {name}** when an identity session is available.

Use `pv_ms_sso/button_label` when your network label comes from code. The filter receives the configured or default label and the network name.

```php
add_filter( 'pv_ms_sso/button_label', static function ( string $label ): string {
    return 12 === get_current_blog_id() ? 'Sign in with staff SSO' : $label;
} );
```

## Choose when to offer network sign-in

Turn off **Automatic sign-in** in the network settings to offer **Continue as {name}** after a successful identity-session check. To skip the redirect-based session check and offer the network button on participating client login screens, use `pv_ms_sso/check_session_on_login_page`.

```php
add_filter( 'pv_ms_sso/check_session_on_login_page', '__return_false' );
```

The destination site's SSO scope still governs access. See the [README hook reference](../../README.md#hooks) for access, hand-off, and redirect filters.

## Configure settings in code (zero database reads)

Enterprise and version-controlled installs can provide network SSO settings, SAML settings, and HMAC signing keys directly from a must-use plugin or secret vault instead of storing them in `wp_sitemeta` / `wp_options`. Each filter defaults to `null` and runs **before** any database read:

- Return an array (or 64-character lowercase hex signing key) to bypass the database completely. Omitted array keys take plugin defaults rather than stored database values, and unknown keys emit `_doing_it_wrong()`.
- Return `null` only when you intentionally want that network or identity site to fall back to stored settings (useful on multi-network installs where only some networks are configured in code).
- Any other non-null return (such as `false` or `''` on a secret-vault error) emits `_doing_it_wrong()` and **fails closed** with zero database reads or writes.

When `pv_ms_sso/settings` returns an array for the current network, the entire **Network Admin → Settings → SSO** screen is hidden for that network. After any other non-null return the screen stays, without forms, to show the error. If that network also uses SAML, configure SAML via `pv_ms_sso/saml_settings` as well; if its signing key still lives in the database, rotate it with `wp pv-ms-sso rotate-key` (or move the key to `pv_ms_sso/signing_key` / `PV_MS_SSO_KEY`). Use `wp pv-ms-sso status` to inspect active settings, sources, key fingerprints, warnings, and SAML SP metadata / ACS URLs.

```php
add_filter( 'pv_ms_sso/settings', static function ( $settings, int $networkId ) {
    // Scope to specific networks if this install has multiple networks.
    if ( 1 !== $networkId ) {
        return $settings;
    }

    return [
        'enabled'      => true,
        'idp_blog_id'  => 1,
        'scope'        => 'site_members',
        'auto_sign_in' => true,
        'button_label' => '',
    ];
}, 10, 2 );

add_filter( 'pv_ms_sso/saml_settings', static function ( $settings, int $networkId ) {
    // Only the identity site's network owns SAML settings; leave other networks on their existing fallback.
    if ( 1 !== $networkId ) {
        return $settings;
    }

    return [
        'enabled'        => true,
        'idp_entity_id'  => (string) getenv( 'PV_MS_SSO_SAML_ENTITY_ID' ),
        'idp_sso_url'    => (string) getenv( 'PV_MS_SSO_SAML_SSO_URL' ),
        'idp_x509cert'   => (string) getenv( 'PV_MS_SSO_SAML_X509CERT' ),
        'button_label'   => 'Sign in with OneLogin',
        'auto_provision' => false,
        'role_attribute' => 'groups',
        'role_map'       => [
            'Web Editors'       => [ 'editor' ],
            'Technical Support' => [ 'editor', 'dns_manager' ],
        ],
    ];
}, 10, 2 );
```

Because `Settings::forNetwork()` is called multiple times during a login request, memoize per request inside your callback if any of the three filters (`pv_ms_sso/settings`, `pv_ms_sso/saml_settings`, or `pv_ms_sso/signing_key`) performs remote vault or network I/O.

If you configure `pv_ms_sso/settings` in code and do **not** use SAML, also return an empty array from `pv_ms_sso/saml_settings` so login screens skip reading `pv_wpms_sso_saml` from the database:

```php
add_filter( 'pv_ms_sso/saml_settings', '__return_empty_array' );
```

If you only filter `pv_ms_sso/saml_settings` (for example, to keep SAML IdP config in environment variables while still managing network SSO in the admin UI), **Settings → SSO** stays visible and only the SAML form is replaced with a read-only notice.

## Give people roles from their identity-provider groups

Accounts created on a first SAML sign-in are Subscribers on the identity site ([decision 0020](../decisions/0020-create-every-saml-account-as-subscriber.md)). To give people more, map their groups to roles under **Network Admin → Settings → SSO → Roles from groups**, or in code with `role_attribute` and `role_map` as shown above ([decision 0021](../decisions/0021-map-identity-provider-groups-to-roles.md)).

1. Configure the provider to send each person's groups as a SAML attribute, one value per group.
2. Enter the attribute's name, then each group exactly as the provider sends it, with one or more roles. The screen refuses a name that WordPress would change on saving, such as one with `<` or repeated spaces; rename the group or map it in code.
3. Check the map before you save it. From then on every SAML sign-in replaces the person's roles on the identity site, including roles given by hand. Anyone in none of the listed groups becomes a Subscriber.

Someone in several listed groups gets all of their roles. WordPress adds up the capabilities of those roles, with one exception: a role that sets a capability to `false` removes it from the roles before it.

Super admins of the identity site's network are never changed, so a wrong map cannot lock you out. An empty map leaves all roles to WordPress.

### Provider notes

- **OneLogin**: add a parameter with **Include in SAML assertion** and **Multi-value parameter** selected, then choose the source, such as **User Roles**, with **Semicolon Delimited Input (Multi-value output)**. Each role then arrives as its own value. Without that option, OneLogin can send one value such as `Editors;Support`, which is read as one group with that name.
- **Okta**: add a group attribute statement and filter it to the groups you map.
- **Microsoft Entra ID**: the group claim's name is a URL, `http://schemas.microsoft.com/ws/2008/06/identity/claims/groups`, and its values are object IDs unless you choose another source attribute. Entra leaves the groups out for someone in more than 150 of them, which makes that person a Subscriber here; send only the groups assigned to the application. Set the signing option to include the response, because this plugin refuses responses where only the assertion is signed.

### Roles on other sites, or your own rule

The map covers the identity site. For anything else, use `pv_ms_sso/saml_login`. It fires on the identity site on every successful SAML sign-in, for new and existing accounts, after the map is applied and before the visitor continues. Its third argument holds the attributes of the verified assertion.

```php
add_action( 'pv_ms_sso/saml_login', static function ( int $userId, int $blogId, array $attributes ): void {
    $groups   = $attributes['groups'] ?? [];
    $shopSite = 12;

    if ( in_array( 'Shop Managers', $groups, true ) ) {
        add_user_to_blog( $shopSite, $userId, 'editor' );
    } elseif ( is_user_member_of_blog( $userId, $shopSite ) ) {
        remove_user_from_blog( $userId, $shopSite );
    }
}, 10, 3 );
```

Attribute names in this array are spelled the way the provider sends them. Take access away in the same place you give it, as the example does, or it outlasts the group.

## Configure a signing key

By default, the plugin generates and stores one signing key per identity site. If your platform stores secrets outside the database, generate a key once from a private terminal.

```sh
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

### Via a filter (recommended for secret vaults or managed hosts)

On platforms where `wp-config.php` cannot be edited or secrets are read through a vault function (such as `vip_get_env_var()`), supply the 64-character lowercase hexadecimal key via `pv_ms_sso/signing_key`. The filter runs before `PV_MS_SSO_KEY` and before any database read, and receives the identity site's blog ID so multi-network installs with separate identity sites can return different keys.

```php
add_filter( 'pv_ms_sso/signing_key', static function ( $key, int $idpBlogId ) {
    $vaultKey = vip_get_env_var( 'PV_MS_SSO_KEY', '' );

    // Return '' (not null) on a vault miss so SSO fails closed instead of falling back to the database.
    return is_string( $vaultKey ) ? trim( $vaultKey ) : '';
}, 10, 2 );
```

Return `null` only for identity sites you intentionally leave on `PV_MS_SSO_KEY` or database storage. After moving an existing identity site to `pv_ms_sso/signing_key`, delete any old `pv_wpms_sso_key` option from that site's `wp_options` table so no stale key remains in the database:

```sh
wp option delete pv_wpms_sso_key --url=https://identity.example.com
```

### Via a `wp-config.php` constant

When `wp-config.php` is under your control, store the result in your secret manager and set the `PV_MS_SSO_KEY` constant in `wp-config.php` to that same 64-character lowercase hexadecimal value on every server that serves this installation. A configured key overrides the stored keys for the installation. When you rotate the configured key, deploy the replacement consistently across servers. Rotation invalidates outstanding SSO tickets and local-session proofs. See the [security guide](security.md#keys).
