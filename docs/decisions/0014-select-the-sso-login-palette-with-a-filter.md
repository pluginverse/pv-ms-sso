---
title: "0014: Select the SSO login palette with a filter"
description: "Expose a boolean WordPress filter to opt in to dark SSO button and divider styling per site."
status: accepted
date: 2026-12-17
decision-makers: "Spenser Hale (requested a filter), Codex (defined the filter contract)"
---

## Context

The plugin inherits WordPress's light login button colors. A site can customize the login background independently of the visitor's browser preference, producing poor contrast around the SSO controls.

## Options considered

1. A WordPress filter lets site code select the palette whenever it sets the login background.
2. A `prefers-color-scheme` media query follows the visitor's browser setting, which may differ from the login page's actual background.
3. A saved plugin setting gives administrators a UI and adds configuration to maintain alongside the code or plugin styling that sets the background.

## Decision

Use `pv_wpms_sso/dark_mode`, a boolean filter that defaults to `false` and receives the current blog ID as its second argument. Returning `true` enables the dark palette for the shared SSO buttons and separator.

## Consequences

The site code responsible for the login background can select the matching SSO palette for each site. Existing installations keep their current appearance by default.

## Revisit when

WordPress exposes a login-screen scheme that reliably reflects the configured page background.

## Links

- [Single sign-on](../specs/single-sign-on.md)
- [Dark login buttons plan](../plans/2026-12-17-dark-login-buttons.md)
