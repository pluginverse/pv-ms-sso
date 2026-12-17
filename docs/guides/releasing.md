---
title: Releasing
description: Prepare a version, verify its archive, and publish a tagged GitHub release.
---

## Prepare

Release from `main`, on a commit whose CI run is green. Release notes are the `## [Unreleased]` section of `CHANGELOG.md`; every user-visible change already adds its line there.

```sh
python3 scripts/release.py prepare X.Y.Z   # moves the notes under the version, sets the plugin header
python3 scripts/release.py notes X.Y.Z     # prints what the GitHub release and the tag will say
```

`prepare` also sets `Stable tag` in `readme.txt` and adds the notes to its changelog. It refuses an empty `[Unreleased]`, a version that already has a section, and a version below the plugin header. Review the diff, run the checks in [Testing](testing.md), and commit as `chore(release): X.Y.Z`.

## Verify the archive

The archive bundles `vendor/` (onelogin/php-saml), so it must be built from a production install. The packager strips non-runtime `vendor/` files (`random_compat`'s `build-phar.sh`, `other/`, `dist/`, and `psalm*`; `php-saml`'s `_toolkit_loader.php`, `*settings_example.php`, and `phpunit.xml`; and `xmlseclibs`'s `phpunit.xml` and standalone `xmlseclibs.php`) and rejects any remaining shell scripts or archives with extensions blocked by the [WordPress.org upload handler](https://meta.svn.wordpress.org/sites/trunk/wordpress.org/public_html/wp-content/plugins/plugin-directory/shortcodes/class-upload-handler.php). Build it from a clean export so the development checkout keeps its tooling.

```sh
rm -rf /tmp/pv-ms-sso-release && mkdir /tmp/pv-ms-sso-release
git archive HEAD | tar -x -C /tmp/pv-ms-sso-release
cd /tmp/pv-ms-sso-release
composer install --no-dev --optimize-autoloader
python3 scripts/package.py --tag vX.Y.Z
python3 scripts/package.py --tag vX.Y.Z --verify dist/pv-ms-sso.zip
```

`package.py` writes `dist/pv-ms-sso.zip` with one top-level `pv-ms-sso/` folder holding `pv-ms-sso.php`, `uninstall.php`, `readme.txt`, `LICENSE.txt`, `README.md`, `CHANGELOG.md`, `composer.json`, `assets/css/`, `assets/js/`, `src/`, and `vendor/`. It fails when the tag or the readme's stable tag differs from the plugin header, when a runtime file is missing, or when `vendor/` holds development packages. Timestamps and modes are fixed. `--verify` compares every file byte for byte except Composer's generated `vendor/composer/` files, whose names must match but whose content varies per install. Install the archive on a multisite before tagging.

## Tag and publish

```sh
python3 scripts/release.py notes X.Y.Z > /tmp/pv-ms-sso-notes.txt
git tag -a vX.Y.Z -F /tmp/pv-ms-sso-notes.txt
git push origin vX.Y.Z
```

The **GitHub release** workflow runs on the tag: it checks the tag against the plugin header and changelog, runs static analysis, the script tests, the behavior trace, PHPUnit and the BDD journeys, reinstalls production dependencies, builds and verifies the archive, runs Plugin Check on it, and publishes a release with the changelog notes and `pv-ms-sso.zip`. The Playwright journeys run in CI on the branch push of the same commit, not again on the tag. Do not move a published tag; correct a release with a new version.

## WordPress.org

First publication needs steps only the owner can take:

1. Submit `pv-ms-sso.zip` from the GitHub release at [wordpress.org/plugins/developers/add](https://wordpress.org/plugins/developers/add/). WordPress.org initially derives the directory slug from the display name. Request `pv-ms-sso` through the submission page or the Plugins Team before approval if the form proposes another slug.
2. In the repository settings, create the environment `wordpress-org` and **configure required reviewers**. Naming the environment in the workflow does not by itself require approval.
3. Add the environment secrets `SVN_USERNAME` and `SVN_PASSWORD`. Never put credentials in the repository.

After that, each version is published by dispatching **Publish to WordPress.org** with its `vX.Y.Z` tag once the GitHub release exists. The workflow refuses drafts and prereleases, downloads the release archive, verifies it against the tag, and, on approval, replaces SVN `trunk` and `assets`, creates `tags/X.Y.Z`, and commits once. An existing SVN tag stops it: correct a release with a new version. Listing artwork comes from `.wordpress-org/` at the same tag and stays outside the archive; see [WordPress.org listing](listing.md).

## Composer

The package is `pluginverse/pv-ms-sso`, type `wordpress-plugin`; a pushed tag is a Composer version. It is not on Packagist, so consumers add the repository:

```json
{
    "repositories": [ { "type": "vcs", "url": "https://github.com/pluginverse/pv-ms-sso" } ],
    "require": { "pluginverse/pv-ms-sso": "^0.5" }
}
```

The repository is public, so no credentials are needed. Consumers also need `composer/installers` (allowed in `config.allow-plugins`) and an `extra.installer-paths` entry placing `type:wordpress-plugin` packages in the plugins directory. Installed this way the plugin has no `vendor/` of its own; the SAML library comes from the consumer's autoloader, which must be loaded before plugins (as Bedrock does).

## Plugin Check review notes

The packaged archive is checked with Plugin Check (`vendor/` excluded) on every release. It reports no errors. All redirects go through `RedirectGuard` and `wp_safe_redirect()`, all superglobal inputs are unslashed and sanitized, `SettingsPage::handlePost()` verifies `check_admin_referer()` before reading `$_POST`, and `uninstall.php` prepares all identifiers and values with `%i`/`%s`.

The remaining warnings are genuine false positives required by cross-domain SSO/SAML callbacks and the custom single-use replay table (`JtiTable` and `uninstall.php`). See [WordPress.org review notes](wordpress-org-review.md) for the complete file-by-file breakdown and copy-pasteable directory submission notes. Review the warnings again for each release.

## Built branches

CI still force-pushes `<branch>-built` for every branch push (`main-built` for deployments that track it). Those branches carry no version of their own; the tag and its archive are the release.
