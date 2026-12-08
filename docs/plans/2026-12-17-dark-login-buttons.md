---
title: "Plan: Dark login buttons"
description: "Let site code select dark styling for the SSO buttons and divider on wp-login.php."
status: in-progress
date: 2026-12-17
size: trivial
specs: ["single-sign-on", "saml-sso"]
---

## Intent

Keep the SSO controls legible when a site customizes its login page with a dark background. The reported PBHS login screen uses a dark background with an outlined blue button and a light rectangle behind the divider label.

## Acceptance criteria

- The default SSO wrapper keeps its existing light appearance.
- Returning `true` from `pv_wpms_sso/dark_mode` selects a shared dark palette for the network and SAML buttons and the separator. The filter receives the current blog ID.
- Dark mode provides readable label and boundary colors, visible hover and keyboard focus states, and a separator label that sits directly on the page background.

## Non-goals

- Theme detection, a visitor-facing theme switch, and styling the WordPress login form.

## Design

Apply the filter once in `LoginScreen::render()` after determining that at least one SSO button will render. Add a fixed modifier class to the shared wrapper when the filter returns `true`. Scope the dark CSS to that wrapper. Both button types already share a CSS class, including the personalized network button.

## Spec delta

- `docs/specs/single-sign-on.md` documents the boolean filter, default, current blog ID, and shared dark palette.
- `docs/specs/saml-sso.md` states that the SAML button follows the shared palette even when it renders alone.

## Docs impact

- `README.md` documents the filter with a WordPress example.
- `CHANGELOG.md` records the opt-in dark styling under Unreleased.

## Decisions

- [0014: Select the SSO login palette with a filter](../decisions/0014-select-the-sso-login-palette-with-a-filter.md)

## Tasks

- [ ] Add integration coverage for the default wrapper in `tests/Integration/SessionCheckFlowTest.php` and opt-in styling with the current site ID and both buttons in `tests/Integration/SamlFlowTest.php`. Run `composer test -- --filter 'testLoginScreenOffersOneClickForAVouchedSession|testLoginScreenRendersBothSsoButtonsInDarkMode'` before and after the change.
- [ ] Add the filter and scoped stylesheet rules in `src/LoginScreen.php`. Set the dark button surface, text, border, hover and focus colors, and let the page background show between the two separator lines.
- [ ] Apply the spec delta and update the README and changelog. Run `composer phpstan`, `composer test`, and a Chromium contrast and interaction check before committing.
