---
title: "0015: Rename to PV MS SSO"
description: "Use Pluginverse Multisite Single-Sign-On for distribution while preserving existing SSO data and protocol compatibility."
status: accepted
date: 2026-12-17
decision-makers: "Spenser Hale"
---

## Context

The WordPress.org submission encountered a trademark restriction. The plugin needs a new display name and distribution slug. Existing installations may already have stored SSO settings, a private signing key, or SAML provider configuration.

## Decision

Use Pluginverse Multisite Single-Sign-On as the display name and `pv-ms-sso` for distribution. Preserve the existing database keys, SAML URLs and entity ID, and signed protocol identifiers so installed settings and provider registrations survive a plugin replacement. Make the new filter and action prefixes and command name the documented integration surface. Accept the legacy signing-key constant when the new constant is absent.

## Consequences

Existing deployments install and network-activate the renamed package in place of the old plugin. Custom integrations update their hook names and command invocations. Existing release tags retain their original artifacts.
