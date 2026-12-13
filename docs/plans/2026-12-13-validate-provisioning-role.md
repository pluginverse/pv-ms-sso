---
title: "Plan: Validate the SAML provisioning role"
description: Accept only roles registered on the identity site as the SAML provisioning role, at save and at account creation.
status: done
date: 2026-12-13
size: bounded
specs: ["saml-sso"]
---

## Intent

The WordPress.org pre-review of 0.3.1 flagged SAML account creation with a privileged role. The owner keeps Administrator available so a site's team can be onboarded quickly ([decision 0017](../decisions/0017-provision-with-any-registered-role.md)). The defect to fix is that the role is never checked: the save handler stores any posted value and account creation passes it to WordPress unchanged.

Success: the provisioning role is always a role the identity site registers, or no account is created.

## Acceptance criteria

- The role choice lists the roles registered on the identity site, including Administrator and roles registered by other plugins.
- Saving SAML settings with a role the identity site does not register saves nothing and shows an error.
- Saving with a registered role, including Administrator, stores it.
- A SAML sign-in for an unknown email creates no account when the stored role is not registered on the identity site, and the visitor gets `saml_unknown_user`.
- A SAML sign-in for an unknown email creates the account with the stored role when it is registered.
- The settings screen warns when provisioning is on and the stored role is no longer registered.

## Non-goals

- Limiting which registered roles may be chosen.
- Changing the role of accounts that already exist.
- The other points of the WordPress.org pre-review. Each gets its own plan.

## Design

`UserMapping` owns account creation, so it owns the role rule. It gains `registeredRoles()`, which returns the current site's roles as name and translated label, and `provisionUser()` returns 0 when its role is not among them. The assertion consumer service already runs on the identity site, so no site switch is needed there.

`SettingsPage` switches to the identity site to read the same list. It builds the role choice from it and `handleSamlPost()` refuses a posted role that is not in it, the way the screen already refuses an identity site ID that does not exist. The posted value is read with `sanitize_text_field()`, because `sanitize_key()` would alter a registered role name that contains capitals or spaces and make it unselectable.

`SamlSettings::mergeWithDefaults()` stays pure and keeps accepting any non-empty string. It has no site to check against.

Runner-up: fall back to Subscriber when the stored role is not registered. It keeps sign-in working, but it creates accounts with a role the super admin did not choose, and nobody would notice.

Tests: integration tests in `tests/Integration/SamlFlowTest.php` for account creation, and a new `tests/Integration/SettingsPageTest.php` that posts the SAML form through `SettingsPage::render()`.

## Spec delta

- `docs/specs/saml-sso.md`: MODIFIED the stored `default_role` is a role registered on the identity site, checked on save.
- `docs/specs/saml-sso.md`: MODIFIED provisioning creates no account when the stored role is not registered on the identity site.

## Docs impact

- `CHANGELOG.md`: Unreleased line.
- `docs/guides/security.md`: the unauthorized provisioning row names the role check.

## Decisions

- [0017: Provision SAML users with any role registered on the identity site](../decisions/0017-provision-with-any-registered-role.md)

## Tasks

1. `src/UserMapping.php`, `src/SettingsPage.php`, `tests/Integration/SamlFlowTest.php`, `tests/Integration/SettingsPageTest.php`, spec, security guide, changelog. Commit: `fix(saml): accept only registered roles for provisioning`.

## Rulings

- [use time] Refuse to create the account when the stored role is not registered, instead of falling back to Subscriber: an account with an unchosen role is a silent failure. Cost if wrong: low, new users cannot sign in until the role is chosen again.
- [list] Use the identity site's registered roles, not core's `get_editable_roles()`: that function only loads in the admin, and the same list must be read during sign-in. Cost if wrong: low, a site that filters `editable_roles` sees more choices here than on its user screens.
- [choice] When the stored role is not registered, the role choice shows an unselectable "Select a role" entry instead of letting the browser preselect the first listed role: saving another field must not pick a role by accident. Cost if wrong: low, one extra click.
- [input] A save that carries no role is refused instead of defaulting to Subscriber, so the entry above cannot be saved. Cost if wrong: low, the error says what to choose.
- [order] List roles least privileged first, the order of core's own role choice. Cost if wrong: low.
- [markup] Rename the role field ID from `pv-wpms-saml-role` to `pv-ms-sso-saml-role` while rewriting it, to match the other SAML fields. Cost if wrong: low.

## Deferred

- The remaining pre-review points: login-page assets, the SAML browser binding, database writes before authentication, and packaging.
