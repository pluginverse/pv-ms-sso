---
title: "0017: Provision SAML users with any role registered on the identity site"
description: Keep every registered role, including Administrator, available as the SAML provisioning role, and reject roles the identity site does not register.
status: superseded
superseded-by: 0020
date: 2026-12-13
decision-makers: "Spenser Hale"
---

## Context

[Decision 0007](0007-map-saml-users-by-email-provision-on-opt-in.md) lets a network opt into creating accounts for unknown SAML users with a configured `default_role`. The WordPress.org pre-review of 0.3.1 flagged that the role choice includes Administrator, so a newly authenticated identity-provider user can receive that role without a privileged user creating the account.

Reading the code for that review also showed that the role was never checked. The settings screen listed five fixed roles, but the save handler stored any posted value and account creation passed it to WordPress as given.

## Options considered

1. **Subscriber only**: remove the choice. Safest for directory review and the least code. Every site that wants its team to arrive with working access must promote each person by hand.
2. **Cap at Editor**: keep the choice without Administrator. Bounds the worst case to content changes. Still blocks the onboarding case the feature exists for.
3. **Any role registered on the identity site**: keep Administrator and add roles other plugins register. Fastest onboarding. A super admin who picks a powerful role and assigns the provider application widely hands that role to everyone the provider admits.

## Decision

We will offer every role registered on the identity site, including Administrator, because provisioning exists to bring a site's team on quickly and a super admin makes that choice deliberately. Provisioning stays off by default, and only a user who can manage network options can turn it on or choose the role.

We will check the role against the identity site's registered roles when the setting is saved and again when an account is created. A role that is not registered is refused at both points.

## Consequences

- The settings screen lists the identity site's own roles, so roles added by other plugins become available and a role the site removed cannot be chosen.
- If a saved role is later unregistered, no accounts are created until a super admin chooses another role. The settings screen says so.
- The misconfiguration risk in option 3 is accepted. The answer to the directory review explains the opt-in and the super-admin decision.

## Revisit when

A site reports accounts created with more access than intended, or the directory review refuses the explanation.

## Links

- Spec: [SAML single sign-on](../specs/saml-sso.md)
- Plan: [Validate the SAML provisioning role](../plans/2026-12-13-validate-provisioning-role.md)
