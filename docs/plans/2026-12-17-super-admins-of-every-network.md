---
title: "Plan: Support super admins of every network"
description: Issue tickets by the destination network's super-admin list, and document how the plugin works with WP Multi Network.
status: done
date: 2026-12-17
size: bounded
specs: ["single-sign-on", "saml-sso"]
---

## Intent

The plugin promises to work across the networks of one installation. An acceptance run on networks created with WP Multi Network 3.2.1 on WordPress 7.2 found that it refuses super admins of any network other than the identity site's ([decision 0022](../decisions/0022-check-super-admins-against-the-destination-network.md)).

The same run confirmed what does work: accounts and roles across networks, all three scopes for ordinary users, networks told apart by domain and by path, local sign-in hand-off, SAML sign-in with group roles, and WP Multi Network's optional `WPMN_SYNC_NETWORK_ON_BLOG_SWITCH`.

It also showed two things an administrator has to know and that no document says:

- WordPress activates plugins per network, and a network created with WP Multi Network starts without this plugin.
- SAML settings belong to the identity site's network. They do not move along when that site is moved to another network.

## Acceptance criteria

- A super admin of the destination network only, without a role there, gets a ticket and the destination accepts it, with scope `super_admins` and with `site_members`.
- A super admin of the identity site's network only gets no ticket for another network under those scopes.
- A `$super_admins` override counts for every network.
- The hand-off after a local login and the settings screen's check for another network's super admins keep their results.
- The README and the directory listing say how to set the plugin up with several networks.

## Non-goals

- Group-mapped roles on sites of other networks ([decision 0021](../decisions/0021-map-identity-provider-groups-to-roles.md)).
- Activating the plugin on new networks automatically, or moving SAML settings with a site.

## Design

`TrustPolicy::isSuperAdminOfNetwork()` answers for any network what `is_super_admin()` answers for the current one: the `$super_admins` override when set, otherwise that network's `site_admins`, with WordPress's own default when the option is missing. `TrustPolicy::userPassesClientScope()` calls it with the destination network, which covers the authorize endpoint, the session probe, and the SAML hand-over. `LocalSessionBridge` and `SettingsPage` each have their own copy of the same lookup and use the shared method instead.

Runner-up: switching `$current_site` to the destination network around `is_super_admin()`, as WP Multi Network's `switch_to_network()` does. It changes a global that other plugins listen to, for one option read.

Redemption keeps calling `is_super_admin()`: it runs on the destination, where the current network is the right one.

Texts that say "Super admins are never changed" about group roles get the missing half: super admins of the identity site's network.

Tests: membership journeys for both kinds of super admin under both scopes, the override, and scenarios `SSO-013` and `SSO-014`. The run on WP Multi Network is repeated by hand against the release archive.

## Spec delta

- `docs/specs/single-sign-on.md`: MODIFIED the scope rule and its acceptance criteria.

## Docs impact

- `README.md`: a section on several networks. `readme.txt`: a question about WP Multi Network.
- `docs/guides/customizing.md`, `.wordpress-org/screenshot-4.png`: name which super admins the group map leaves alone.
- `docs/guides/security.md`: the privilege escalation row.
- `CHANGELOG.md`: one line.

## Decisions

- [0022: Check super admins against the destination network at both ends](../decisions/0022-check-super-admins-against-the-destination-network.md)

## Tasks

1. Everything above in one commit: `fix(sso): admit super admins of the destination network`.

## Rulings

- [missing list] A network without a `site_admins` option counts the user `admin`, as WordPress does. The two older copies counted nobody. Cost if wrong: low, WordPress already treats that user as its super admin.

## Deferred

- Nothing.
