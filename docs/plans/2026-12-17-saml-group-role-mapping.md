---
title: "Plan: Map identity-provider groups to roles"
description: Let a super admin map SAML group values to WordPress roles, and make identity-site roles match the map at every SAML sign-in.
status: done
date: 2026-12-17
size: architectural
specs: ["saml-sso"]
---

## Intent

New SAML accounts are Subscribers ([decision 0020](../decisions/0020-create-every-saml-account-as-subscriber.md)). Organizations that manage people in an identity provider already know who should have more, and want that to decide WordPress roles without promoting each person by hand ([decision 0021](../decisions/0021-map-identity-provider-groups-to-roles.md)).

Success: a super admin lists groups and their roles once, and each person has exactly the roles their groups give them after every SAML sign-in.

## Acceptance criteria

- A person in one mapped group gets that group's roles, one or several. A person in several mapped groups gets all of their roles once each, in map order.
- A new account gets its mapped roles during its first sign-in.
- An existing account's roles are replaced at sign-in, including roles set by hand.
- A person in no mapped group, or whose assertion carries no groups, becomes a Subscriber.
- With an empty map, no existing account's roles change.
- A super admin of the identity site's network keeps their roles.
- A group value that differs in capitals does not match. A mapped role that is not registered is skipped.
- Groups sent as several values of one attribute and as a repeated attribute both work.
- `pv_ms_sso/saml_login` runs after the roles are applied and receives the attributes.
- The settings screen edits the map: registered roles only, several roles per group, and an incomplete row saves nothing, shows an error, and keeps what was typed.
- `pv_ms_sso/saml_settings` accepts `role_attribute` and `role_map`. Invalid entries are ignored and reported.
- `wp pv-ms-sso status` shows whether groups are mapped, and warns about mapped roles that are not registered. The settings screen shows the same warning.
- With a map, a SAML sign-in opens an identity-site session of at most 12 hours. Without one, the session length does not change.

## Non-goals

- Roles on other sites, individual capabilities, and super-admin status.
- Blocking or ending local WordPress passwords and sessions when the provider removes someone.
- Splitting one attribute value into several groups. Providers can send separate values.
- Matching groups by pattern.

## Design

`SamlSettings` gains `role_attribute` (default `groups`) and `role_map` (group value to list of role names, default empty). `mergeWithDefaults()` normalizes both without WordPress calls: it trims, removes duplicates, and drops groups without roles. The settings shape becomes one named PHPStan type instead of eight copies.

A new `RoleMapping` class owns the rule. `rolesForGroups()` is pure and combines the mapped roles. `apply()` skips an empty map and super admins, drops unregistered roles, falls back to Subscriber, and writes only when the result differs: `set_role()` for the first role, `add_role()` for the rest. `registeredRoles()` lists the current site's roles for the screen and the status command.

`SamlProvider::processSamlResponse()` calls it after the account is known and before `pv_ms_sso/saml_login`, so code on that action has the last word. It runs on the identity site already. php-saml gets `allowRepeatAttributeName`, because some providers repeat the attribute once per group and the library otherwise throws.

`consumeAcs()` sets the session through a small method that caps `auth_cookie_expiration` at 12 hours when a map exists. It uses the lower of the two values, so a site with shorter sessions keeps them.

`SettingsPage` adds the attribute name and a table with one row per group: the group value and a checkbox per registered role. One empty row is always there, so the table works without JavaScript; the existing settings script adds and removes rows. Incomplete rows are refused with the posted values shown again.

Runner-up for the table: one row per group and role pair with a select. It is less markup, but a group with three roles needs three rows and the combination is harder to read.

Tests: `tests/Unit/RoleMappingTest.php` and `tests/Unit/SamlSettingsTest.php` for the pure parts, `tests/Integration/SamlFlowTest.php` with signed responses, `tests/Integration/SettingsPageTest.php`, `tests/Integration/CommandsTest.php`, and behavior scenario `SAML-004`.

## Spec delta

- `docs/specs/saml-sso.md`: ADDED group-to-role mapping, its settings, its fallback, its exceptions, and the 12-hour session.
- `docs/specs/saml-sso.md`: MODIFIED `pv_ms_sso/saml_login` passes the attributes.
- `docs/specs/saml-sso.md`: REMOVED the non-goal on attribute-driven role assignment.

## Docs impact

- `CHANGELOG.md`, `README.md`, `readme.txt`: the feature, the hook argument, and the group data a provider sends.
- `docs/guides/security.md`: a row for role assignment.
- `docs/guides/customizing.md`: map in code, provider notes, roles on other sites.
- `docs/guides/wordpress-org-review.md`: how higher roles are assigned.
- `docs/guides/listing.md`, `.wordpress-org/`: recapture screenshot 3, add screenshot 4 for the group table.

## Decisions

- [0021: Map identity-provider groups to WordPress roles at every sign-in](../decisions/0021-map-identity-provider-groups-to-roles.md)

## Tasks

1. Everything above in one commit: `feat(saml): map identity-provider groups to roles at every sign-in`.

## Rulings

- [case] Group values match exactly, attribute names do not need to: the attribute name is plumbing, the group value grants access. Cost if wrong: low, the screen says so.
- [order] Roles apply in map order and, within a group, in the order listed. It only matters for roles that deny a capability. Cost if wrong: low.
- [unregistered] A mapped role the site no longer registers is skipped instead of refusing the sign-in, and the screen and status command warn. Cost if wrong: low, the person has less access than intended, not more.
- [map shape] Refuse an incomplete row instead of dropping it: a dropped row turns its group into Subscribers. Cost if wrong: low.

## Deferred

- Nothing.
