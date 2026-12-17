---
title: "0023: Refuse single sign-on for accounts marked as spam"
description: An account a super admin marked as spam gets no SAML session, no ticket, and no redemption, as WordPress refuses its password.
status: accepted
date: 2026-12-17
decision-makers: "Spenser Hale"
---

## Context

In a multisite network, marking an account as spam is how a super admin blocks a person without deleting their content. WordPress enforces it in one place: `wp_authenticate_spam_check()` refuses the account's password on `wp-login.php`.

Single sign-on never passes that check. A blocked person could sign in through the SAML provider, and an identity-site session opened before the block kept producing tickets for other sites.

## Options considered

1. **Refuse blocked accounts wherever single sign-on admits someone**: the block means the same on every way in. A person who is active at the identity provider but blocked in WordPress stays out until a super admin lifts the block.
2. **Let the identity provider decide**: the provider manages the accounts, so an active account there would be enough. A super admin who blocks someone in WordPress would be overruled without being told.
3. **Recommend the `pv_ms_sso/user_may_sso` filter**: no change here, but every network would have to know that its block does not work. The filter also does not cover the identity-site session that a SAML sign-in opens.

## Decision

We will refuse accounts that WordPress considers spam when a SAML response is accepted, when a ticket is issued, and when it is redeemed, because a block that covers only the password form is not a block.

The plugin asks WordPress's own check, so the `check_is_user_spammed` filter keeps working. `pv_ms_sso/user_may_sso` cannot admit a blocked account.

## Consequences

- Marking an account as spam stops new single sign-on sessions on every site of the installation at once, because accounts are shared by all networks.
- Sessions that are already open stay open until they expire or are ended, as in WordPress itself.
- The person sees the same message as anyone without access.

## Revisit when

WordPress gets another way to block an account, or ends the spam flag.

## Links

- Spec: [Single sign-on](../specs/single-sign-on.md), [SAML SSO](../specs/saml-sso.md)
- Plan: [Fix what the 0.5.0 reviews found](../plans/2026-12-17-fix-0-5-0-review-findings.md)
