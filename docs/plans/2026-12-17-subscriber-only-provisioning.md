---
title: "Plan: Create every SAML account as a Subscriber"
description: Remove the provisioning role setting so first sign-ins never grant more than Subscriber, and read SAML attribute names regardless of case.
status: approved
date: 2026-12-17
size: bounded
specs: ["saml-sso"]
---

## Intent

The WordPress.org review of 0.4.0 has one point left: with auto-provisioning on, a person the identity provider authenticates gets an account with any configured role, including Administrator, without individual approval. The owner agreed to create every account as a Subscriber ([decision 0020](../decisions/0020-create-every-saml-account-as-subscriber.md)).

Checking that code also turned up a defect. `UserMapping` looks attributes up by lowercase name only, but the identity provider's spelling reaches it unchanged. An assertion with `displayName`, `firstName`, and `lastName` creates an account named after the email address, although the spec promises `displayName`. An assertion with an opaque NameID and an `Email` attribute is refused as an unknown user.

Success: no first sign-in grants more than Subscriber, and the attributes the spec names work in any capitalization.

## Acceptance criteria

- A SAML sign-in for an unknown email creates a Subscriber, also when an earlier version stored another role or code returns `default_role` from `pv_ms_sso/saml_settings`.
- The SAML settings screen offers no role and says that new accounts are Subscribers.
- An existing account keeps its role when it signs in through SAML.
- A role granted on `pv_ms_sso/saml_login` is in place when the sign-in finishes.
- `displayName`, or `firstName` with `lastName`, sets the new account's display name.
- An `Email` attribute identifies the user when the NameID is not an email address.
- When an assertion carries both the lowercase name and another capitalization, the lowercase one is used, as before.

## Non-goals

- Mapping identity-provider groups to roles. It gets its own plan after the directory review.
- Changing the roles of existing accounts.
- Reading attribute names the spec does not list, such as Microsoft Entra ID's claim URIs.

## Design

`UserMapping::provisionUser()` loses its role parameter and passes the literal `'subscriber'` to `wp_insert_user()`, so the guarantee is visible at the call. `registeredRoles()` and the role checks around it have no caller left and go.

`SamlSettings` drops `default_role` from its defaults and `mergeWithDefaults()`. The merge only returns known keys, so a stored role stops having any effect without a migration. A role returned by `pv_ms_sso/saml_settings` is already covered by the unknown-key notice.

`SettingsPage` drops the role choice, its warning, and the role check on save. The checkbox description says what role new accounts get. `wp pv-ms-sso status` reports auto-provisioning as on or off.

`firstAttributeValue()` looks names up in the received attributes plus a copy with lowercase keys. The union keeps exact matches first, so an assertion that works today resolves to the same values.

Tests: `tests/Integration/SamlFlowTest.php` for accounts, roles, and attribute names, `tests/Integration/SettingsPageTest.php` for the screen, `tests/Unit/SamlSettingsTest.php` for the settings shape.

## Spec delta

- `docs/specs/saml-sso.md`: REMOVED the `default_role` setting, its choice on the screen, and its registration checks.
- `docs/specs/saml-sso.md`: ADDED every created account is a Subscriber on the identity site.
- `docs/specs/saml-sso.md`: MODIFIED attribute names match regardless of case, exact lowercase first.

## Docs impact

- `CHANGELOG.md`: Unreleased lines.
- `docs/guides/security.md`: the unauthorized provisioning row.
- `docs/guides/customizing.md`: the `pv_ms_sso/saml_settings` example loses `default_role`; new section on granting roles from code.
- `docs/guides/wordpress-org-review.md`: why the plugin creates users.
- `README.md`, `readme.txt`: new accounts are Subscribers.

## Decisions

- [0020: Create every SAML account as a Subscriber](../decisions/0020-create-every-saml-account-as-subscriber.md), supersedes 0017.

## Tasks

1. `src/UserMapping.php`, `src/SamlProvider.php`, `src/SamlSettings.php`, `src/SettingsPage.php`, `src/Commands.php`, their tests, and the docs above. Commit: `fix(saml): create every provisioned account as a Subscriber`.
2. `src/UserMapping.php`, `tests/Integration/SamlFlowTest.php`, spec, changelog. Commit: `fix(saml): match attribute names regardless of case`.

## Rulings

- [missing role] An identity site that no longer registers Subscriber still creates the account, which then has no capabilities. Refusing would lock out every new person, and the account holds less access than a Subscriber, not more. Cost if wrong: low.
- [removed key] No dedicated message for `default_role` from `pv_ms_sso/saml_settings`: the unknown-key notice already names the key. Cost if wrong: low, a developer reads the changelog.

## Deferred

- Group-to-role mapping, and updating roles at each sign-in.
