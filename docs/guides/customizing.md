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

## Configure a signing key

By default, the plugin generates and stores one signing key per identity site. If your platform stores secrets outside the database, generate a key once from a private terminal.

```sh
php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
```

Store the result in your secret manager and set the `PV_MS_SSO_KEY` constant in `wp-config.php` to that same 64-character lowercase hexadecimal value on every server that serves this installation. A configured key overrides the stored keys for the installation. When you rotate the configured key, deploy the replacement consistently across servers. Rotation invalidates outstanding SSO tickets and local-session proofs. See the [security guide](security.md#keys).
