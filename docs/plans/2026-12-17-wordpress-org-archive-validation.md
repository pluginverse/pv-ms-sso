---
title: "Plan: Validate WordPress.org archive contents"
description: "Omit the vendored PHAR build script and catch file types blocked by the plugin directory upload form."
status: done
date: 2026-12-17
size: trivial
specs: []
---

## Intent

WordPress.org rejected the v0.2.0 release ZIP because it contained `vendor/paragonie/random_compat/build-phar.sh`. The build script is present in a production Composer install and is unnecessary at runtime.

## Tasks

- [x] Prove the packager includes the reported script and accepts other blocked file types with regression tests in `scripts/tests/test_package.py`.
- [x] Exclude the known build script and fail packaging or verification on any remaining shell scripts or archive formats that the directory upload handler rejects.
- [x] Document the archive rule in the release guide and changelog. Release the fix using the normal patch release process.
