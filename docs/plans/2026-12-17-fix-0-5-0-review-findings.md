---
title: "Plan: Fix what the 0.5.0 reviews found"
description: Close the gaps two independent reviews found in provisioning, group mapping, and support for several networks before 0.5.0 is released.
status: done
date: 2026-12-17
size: bounded
specs: ["saml-sso", "single-sign-on"]
---

## Intent

Two automated reviews, by CodeRabbit and by Gemini, read the whole unreleased 0.5.0 change and its support for several networks. Each finding was checked against this code, WordPress 7.2, and WP Multi Network 3.2.1. The confirmed ones are fixed here.

The serious one: [decision 0020](../decisions/0020-create-every-saml-account-as-subscriber.md) promises that a new account is only ever a Subscriber. WordPress lists super admins by login name, and a listed name does not need an account. WP Multi Network starts every new network with `admin` on its list, whoever creates it. If no account has that name, a person signing in as `admin@example.org` was given the login `admin`, and with it super-admin rights on those networks.

## Acceptance criteria

- A new account never gets a login name that any network lists as a super admin, in any capitalization, or that WordPress assumes for a network without a list.
- Nobody counts as a super admin of a network that does not exist.
- An account marked as spam gets no SAML session, no ticket, and no redemption ([decision 0023](../decisions/0023-refuse-sso-for-accounts-marked-as-spam.md)).
- The settings screen refuses a group or attribute name it cannot store unchanged, names it, and keeps it as typed. `Staff <Admins>` used to be saved as `Staff`.
- Groups count whichever capitalization of the attribute name carries them, also when a provider sends two.
- Any ignored part of a `role_map` from code is reported, not only a group without a list.
- On an identity site without the Subscriber role, a person without a mapped group has no role, and repeated sign-ins change nothing.
- A signed response without a usable NameID ends at the login screen with an error, not in a fatal error.
- The SAML button shows only when the identity site can run SAML: its own network uses it as identity site and has single sign-on enabled. The settings screen and `wp pv-ms-sso status` say why when it cannot.
- `wp pv-ms-sso` refuses networks and sites that do not exist. It used to report on, or rotate the key of, the current one.
- The settings screen refuses an archived, deleted, or spam site as identity site. It used to accept it and use the main site.
- Sign-ins, tickets, redemptions, and the group map use the network that the site belongs to, also when other code called WP Multi Network's `switch_to_network()` and did not switch back.

## Non-goals

- Ending another plugin's network switch. It may be in the middle of one on purpose, and its own `restore_current_network()` would then restore the wrong network.
- The settings screen and WP-CLI after a leftover switch. The screen's permission check (`manage_network_options`) is WordPress's own and answers for the current network, so the screen has to show and save that same network.
- Ending open sessions when an account is marked as spam.

## Design

`TrustPolicy` gets one private reader for a network's super-admin logins. `isSuperAdminOfNetwork()` uses it, and so does the new `isSuperAdminLogin()`, which looks at every network. `UserMapping::provisionUser()` treats such a name as taken, so the account becomes `admin-1`.

Runner-up for provisioning: refuse the sign-in. It would lock out a person whose only fault is their address, and a numbered name is what already happens when a name is in use.

`TrustPolicy::accountIsBlocked()` asks `wp_authenticate_spam_check()` and is called in the three places that admit someone.

For group names, the settings screen keeps `sanitize_text_field()` for what it stores and compares it with what was typed. Runner-up: store names unsanitized. Names that contain `<`, percent codes, or repeated spaces are rare, and code can still map them.

`UserMapping::attributeValues()` collects the values of every capitalization, exact spelling first. Attributes with one value keep taking the first, so the existing preference holds.

`Settings::networkIdOfThisSite()` reads the network from the site record, as `TrustPolicy::trustedClientNetworkId()` already does for the destination. Everything that runs during a sign-in uses it instead of `get_current_network_id()` and `is_super_admin()`, which answer for whatever network was switched to last. Without a leftover switch both give the same answer.

Each fix starts from a failing test. The release archive is then tested by hand on networks made with WP Multi Network, including the `admin@` sign-in before and after.

## Spec delta

- `docs/specs/saml-sso.md`: MODIFIED reserved login names, blocked accounts, attribute spelling, Subscriber fallback, when the button shows, unreadable NameID, refused names.
- `docs/specs/single-sign-on.md`: MODIFIED blocked accounts, WP-CLI, unusable identity site, which network applies.

## Docs impact

- `docs/guides/security.md`: provisioning and role rows, a row for blocked accounts, which super admins the map leaves alone, the rule for reading the network.
- `docs/guides/customizing.md`: the OneLogin output format, names the screen refuses, when the settings screen is hidden.
- `CHANGELOG.md`: one line per visible fix.

## Decisions

- [0023: Refuse single sign-on for accounts marked as spam](../decisions/0023-refuse-sso-for-accounts-marked-as-spam.md)

## Tasks

1. `fix(saml): never give a new account a super admin's login name`
2. `fix(sso): refuse accounts marked as spam`
3. `fix(saml): match provider groups exactly as they were entered`
4. `fix(saml): offer SAML only where the identity site can run it`
5. `fix(settings): refuse networks and sites that cannot be used`
6. `fix(sso): take the network from the site during a sign-in`

## Rulings

- [reserved names] The names of every network count, not only the identity site's, because accounts are shared by all networks. Cost if wrong: low, a login name gets a number.
- [group names] Refuse instead of storing unsanitized. Cost if wrong: low, such a group has to be mapped in code.
- [network of a sign-in] Read it from the site instead of undoing the switch. This first stood under non-goals, because WordPress's own checks are wrong after a leftover switch too. The sign-in decision can be right regardless, at no cost to other code. Cost if wrong: low, both sources agree on every ordinary request.
- [blocked accounts] Reuse the existing "no access" message rather than reveal the block. Cost if wrong: low, a support question.

## Deferred

- Nothing.
