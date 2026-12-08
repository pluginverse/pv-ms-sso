---
title: "0016: Use PV in the WordPress display name"
description: Use PV Multisite Single-Sign-On in WordPress metadata and retain the full Pluginverse name in descriptive copy.
status: accepted
date: 2026-12-07
decision-makers: "Spenser Hale"
---

## Context

Plugin Check flagged the word “plugin” inside “Pluginverse” in two places, the plugin header and the listing title. The full name remains useful in explanatory copy and matches the branding used for PV Redirects.

## Decision

Use **PV Multisite Single-Sign-On** in the PHP `Plugin Name` header and the `readme.txt` listing title. Use **Pluginverse Multisite Single-Sign-On** in descriptive copy and branding. This supersedes the display-name choice in [Decision 0015](0015-rename-to-pv-ms-sso.md). Its distribution and compatibility decisions still apply.

## Consequences

WordPress and the directory show the short name. Installation steps use that name so administrators can find the plugin in their Plugins screen.

## Links

- Plan: [Update the WordPress display name](../plans/2026-12-07-wordpress-display-name.md)
