---
title: "Plan: Isolate the uninstall table test"
description: "Verify that uninstall removes the replay table within the WordPress test transaction."
status: in-progress
date: 2026-12-07
size: trivial
specs: []
---

## Intent

WordPress PHPUnit rewrites table drops inside a test to target temporary tables. The uninstall test claims a ticket against the shared replay table and checks permanent tables with `SHOW TABLES`. The claim and the final assertion therefore depend on state outside the fixture.

## Tasks

- Create a temporary fixture under the exact replay table name. After running uninstall, create it again to prove the name was released. Drop the fixture during cleanup.
- Keep the multisite option and transient assertions. Verify that omitting the uninstall drop fails the corrected assertion, then run the focused test, full PHPUnit suite and PHPStan.

## Rulings

Keep WordPress's transaction filters enabled so the deletion of fixture data stays isolated. The test exercises existing uninstall behavior and requires no product or spec change.
