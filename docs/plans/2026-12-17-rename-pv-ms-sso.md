---
title: "Plan: Rename to PV MS SSO"
description: "Use Pluginverse Multisite Single-Sign-On and pv-ms-sso across distribution and tooling after the WordPress.org trademark rejection."
status: in-progress
date: 2026-12-17
size: bounded
specs: ["single-sign-on", "saml-sso"]
---

## Tasks

- Update the plugin display name, entry point, text domain, package, PHP namespace, public hooks, CLI, markup, release tooling, tests, and listing assets.
- Retain existing durable storage and authentication protocol identifiers. Support the previous signing-key constant alongside the new constant.
- Verify the ZIP and supported upgrade path. Rename the GitHub repository and existing SECode project and move the checkout.
