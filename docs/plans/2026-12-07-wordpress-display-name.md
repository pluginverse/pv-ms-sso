---
title: "Plan: Update the WordPress display name"
description: Shorten the WordPress display name while retaining the full product name in copy.
status: approved
date: 2026-12-07
size: trivial
specs: []
---

## Intent

Use the requested short name in the two fields flagged by Plugin Check while preserving Pluginverse branding in descriptions and artwork.

## Acceptance criteria

- The plugin header and WordPress.org listing title both read “PV Multisite Single-Sign-On.”
- The readme description retains “Pluginverse Multisite Single-Sign-On,” and installation steps use the name shown in WordPress.
- Plugin Check reports no naming warnings on the packaged archive.

## Design

Update the two metadata fields and the readme activation step. The package slug, version, and SSO behavior stay the same.

## Docs impact

Document both names in the WordPress.org listing guide and record the display-name change under Unreleased.

## Decisions

- [0016: Use PV in the WordPress display name](../decisions/0016-use-pv-in-wordpress-display-name.md)

## Tasks

1. Update `pv-ms-sso.php`, `readme.txt`, `docs/guides/listing.md`, and `CHANGELOG.md`.
2. Build and verify the production ZIP, install and scan it in Playground with `vendor/` excluded, and run `composer phpstan` and `composer test`.
