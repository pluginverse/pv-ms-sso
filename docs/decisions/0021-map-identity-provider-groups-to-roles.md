---
title: "0021: Map identity-provider groups to WordPress roles at every sign-in"
description: A super admin maps groups to roles; every SAML sign-in makes the person's identity-site roles match the map, and people without a mapped group are Subscribers.
status: accepted
date: 2026-12-17
decision-makers: "Spenser Hale"
---

## Context

[Decision 0020](0020-create-every-saml-account-as-subscriber.md) makes every new account a Subscriber. Networks that use SAML keep their people and their access rights in the identity provider, and promoting each person again in WordPress defeats that. [Decision 0007](0007-map-saml-users-by-email-provision-on-opt-in.md) named attribute-driven roles as its revisit signal.

The assertion already carries whatever groups the provider is configured to send, and it is verified before any of it is read. What is missing is a rule for turning groups into roles.

Forces:

- WordPress users can hold several roles, and networks compose access from them: an editor who also manages DNS holds two roles.
- People change jobs. A role given once at account creation drifts away from what the provider says.
- The provider's groups belong to the whole organization. Their names and number must not decide access unless a super admin said so.

## Options considered

1. **A super admin maps groups to roles; applied at every sign-in**: the provider says who is in a group, WordPress says what a group may do. Roles follow the provider. Roles given by hand to someone who signs in through SAML do not last.
2. **The same map, applied only when an account is created**: never touches existing accounts. Access given once is never taken back, so someone who left a team keeps its role.
3. **Take role names straight from the assertion**: no map to maintain. Whoever can edit a directory attribute could name `administrator`, and the super admin would have no say.
4. **An on/off switch for updating roles at sign-in**: serves both 1 and 2. The owner rejected it: the update is the point of the map, and a network that switches it off has unnoticed drift.

## Decision

We will let a super admin of the identity site's network map group values to one or more roles registered on that site, and make the person's roles there match the map at every SAML sign-in, because roles that follow the provider are the only ones that stay correct.

- All mapped groups a person is in count. Their roles are combined, in the order of the map.
- No mapped group means Subscriber, also when the provider sends no groups at all. Keeping the old roles instead would let someone removed from their last group stay an administrator.
- An empty map changes nothing: roles stay managed in WordPress.
- Super admins of the identity site's network are never changed, so a wrong map cannot lock everyone out, and no group can make a super admin.
- Group values match exactly. Roles that are not registered are skipped, never created.
- While a map is configured, a SAML sign-in opens a session of at most 12 hours on the identity site instead of WordPress's 14 days, because roles are only compared at a sign-in.

## Consequences

- Turning the map on replaces the roles of existing accounts as they sign in. A map that forgets a group turns its people into Subscribers until it is corrected and they sign in again. The settings screen says so.
- If the provider stops sending groups, people become Subscribers as they sign in, and recover the same way.
- Only roles on the identity site follow the map. Roles on other sites, individually granted capabilities, and super-admin status do not. Code can handle those on `pv_ms_sso/saml_login`, which now also receives the assertion's attributes.
- Signing in with a local WordPress password does not consult the provider, so it does not update roles.
- WordPress merges the capabilities of several roles in order. A role that explicitly denies a capability removes it from the roles before it.

## Revisit when

Networks ask for roles on other sites from the same map, or for access to end as soon as the provider removes someone rather than at their next sign-in.

## Links

- Spec: [SAML SSO](../specs/saml-sso.md)
- Plan: [Map identity-provider groups to roles](../plans/2026-12-17-saml-group-role-mapping.md)
- Decision: [0020: Create every SAML account as a Subscriber](0020-create-every-saml-account-as-subscriber.md)
