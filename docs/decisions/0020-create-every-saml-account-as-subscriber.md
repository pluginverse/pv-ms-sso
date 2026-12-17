---
title: "0020: Create every SAML account as a Subscriber"
description: Accounts created on a first SAML sign-in are always Subscribers; the role setting is removed and higher roles are granted separately.
status: accepted
date: 2026-12-17
decision-makers: "Spenser Hale"
supersedes: 0017
---

## Context

[Decision 0017](0017-provision-with-any-registered-role.md) let a super admin choose one role for every account the plugin creates on a first SAML sign-in, Administrator included. It named its own revisit signal: the directory review refuses the explanation.

The WordPress.org review of 0.4.0 did. Its one remaining point is that an authenticated identity-provider user can receive any configured role, including Administrator, without individual privileged approval.

The objection is sound apart from the review. One role for everyone cannot tell a support agent from an editor, so a network that needs a few administrators has to make everyone an administrator or promote people by hand.

## Options considered

1. **Always Subscriber**: remove the setting. Least code, and nobody gains access by signing in. Higher roles come from mapped identity-provider groups ([decision 0021](0021-map-identity-provider-groups-to-roles.md)), by hand, or from the site's own code.
2. **Keep the setting without privileged roles**: needs a definition of "privileged" that holds for roles other plugins register, and WordPress has none. A role with one dangerous capability would slip through.
3. **Map identity-provider groups to roles and keep the setting as the fallback**: a person without a mapped group would still get whatever role the setting names, which is the objection again.

## Decision

We will create every account as a Subscriber and remove the `default_role` setting, its field, and its `pv_ms_sso/saml_settings` key, because an account's first sign-in must not grant access that nobody assigned to that person. Decision 0021 adds the assignment: a role for a group the organization put the person in.

This amends [decision 0007](0007-map-saml-users-by-email-provision-on-opt-in.md), which applied a configurable `default_role`. The rest of 0007 stands: exact email match first, and account creation only when a network opts in.

## Consequences

- A role stored by 0.4.0 or earlier is ignored, and disappears the next time the SAML settings are saved. Accounts that already exist keep their roles.
- Code that returns `default_role` from `pv_ms_sso/saml_settings` gets the existing unknown-key notice, and the value has no effect.
- A network that relied on a higher role for new accounts maps a group to it, grants it in wp-admin, or from code on the `pv_ms_sso/saml_login` action, which fires on the identity site before the visitor continues.

## Revisit when

Networks without groups in their identity provider report that granting roles by hand does not scale.

## Links

- Spec: [SAML SSO](../specs/saml-sso.md)
- Plan: [Create every SAML account as a Subscriber](../plans/2026-12-17-subscriber-only-provisioning.md)
- Decision: [0007: Map SAML users by email, provision on opt-in](0007-map-saml-users-by-email-provision-on-opt-in.md)
