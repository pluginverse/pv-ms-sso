---
title: "0022: Check super admins against the destination network at both ends"
description: Whether someone counts as a super admin for single sign-on is decided by the destination network's own list, when the identity site issues a ticket and when the destination redeems it.
status: accepted
date: 2026-12-17
decision-makers: "Spenser Hale"
---

## Context

WordPress has one table of users for the whole installation, but a list of super admins per network (`site_admins` in that network's options). Installations with several networks, usually managed with [WP Multi Network](https://wordpress.org/plugins/wp-multi-network/), therefore have people who are super admins of one network and ordinary users of another.

[Decision 0004](0004-super-admins-by-default-destination-network-governs-scope.md) says the destination network's list is the authority for its sites. It also says the identity site checks `is_super_admin()` in its own network, and that function only ever reads the current network's list. Tested on two networks made with WP Multi Network, with the identity site on the first:

- A super admin of the second network only, signed in at the identity site, is refused on every site of the second network where they have no role. That includes going from one of their own sites to another. The default scope (`super_admins`) refuses them even where they have a role.
- A super admin of the first network only gets a ticket for the second network, which then refuses it. With the session check turned off, the login page offers a "Continue as" button that cannot work.

## Options considered

1. **Read the destination network's list at both ends**: both ends apply the same rule, so the identity site issues exactly the tickets the destination accepts. The identity site has to read another network's option, which all networks of one database can do.
2. **Accept super admins of either network at the identity site**: fixes the first case and keeps issuing tickets that are then refused.
3. **Leave it and recommend a wider scope**: no code change, but `network_users` admits every account, which is far more than the network asked for.

## Decision

We will check super admins against the destination network's list when a ticket is issued as well as when it is redeemed, because that network is the authority for its sites and both ends have to agree.

This amends decision 0004, which checked the identity site's network when issuing. The scopes, the default, the check at both ends, and the `pv_ms_sso/user_may_sso` filter stay as they are. A `$super_admins` override in `wp-config.php` still applies to every network, as in WordPress.

## Consequences

- Super admins of any network can use single sign-on for that network's sites, wherever the identity site is.
- Nobody reaches a site that refused them before on arrival: the destination's check is unchanged.
- The identity site no longer issues tickets to its own super admins for networks they do not administer, unless the scope admits them as members or as any account.
- Installations with one network behave as before.

## Revisit when

WordPress gets super admins for the whole installation, or a network's options move to another database (see [decision 0003](0003-store-trust-against-the-idp-site.md)).

## Links

- Spec: [Single sign-on](../specs/single-sign-on.md)
- Plan: [Support super admins of every network](../plans/2026-12-17-super-admins-of-every-network.md)
- Decision: [0004: Super admins by default; the destination network's settings govern scope](0004-super-admins-by-default-destination-network-governs-scope.md)
