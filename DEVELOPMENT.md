# Development

[![WordPress-Tests](https://github.com/silas229/wp-media-continuity/actions/workflows/tests.yml/badge.svg)](https://github.com/silas229/wp-media-continuity/actions/workflows/tests.yml)

## Automated WordPress tests

Install Node.js 22.13 or newer and start Docker. From the plugin directory, run:

```sh
npm ci
npm run env:start
npm test
npm run env:stop
```

Composer runs inside the test container, so no local PHP/Composer installation is required. Development dependencies are locked in `package-lock.json` and `composer.lock`.

The repository is explicitly mounted at `wp-content/plugins/media-continuity` in both wp-env installations, regardless of the checkout directory name. `npm run env:start` activates the mapped plugin in the HTTP test instance before installing the test dependencies.

The suite keeps the three standalone checks and adds:

- **Five PHPUnit integration tests:** real WordPress database queries, capabilities, files and image sizes; image and document replacement, identity preservation, ambiguous filenames and rollback.
- **Three HTTP upload tests:** authenticated multipart/raw REST uploads, AJAX bulk replacement, nonce rejection, anonymous access rejection and the HTML uploader, using Node's built-in test runner.

wp-env creates separate WordPress installations and databases. PHPUnit runs only in `tests-cli` against `tests-wordpress`; HTTP tests use the separate wp-env instance at `http://localhost:8899`, never the normal site. Both contain disposable test data. Each integration test uses its own upload directory; HTTP fixtures are deleted after each test.

**Never point these tests at a site with real media. Stop the containers after use.**

Run individual suites:

```sh
npm run test:standalone
npm run test:integration
npm run test:http
```

The standalone checks can also run directly with local PHP:

```sh
php tests/bootstrap.php
php tests/media-replacement.php
php tests/rest-upload.php
```

The test scripts are CLI-only and reject web requests with HTTP 403. WordPress compatibility has been tested up to 7.2; standalone tests alone do not establish WordPress compatibility.

### Versions and CI

The defaults are WordPress 7.2 and PHP 8.5. To select the minimum supported versions:

```sh
export WP_ENV_CORE=WordPress/WordPress#6.4
export WP_ENV_PHP_VERSION=8.1
npm run env:start
npm test
npm run env:stop
```

Keep those variables set for subsequent wp-env commands. Use fresh disposable wp-env data when switching to an older WordPress version: newer database schemas and password hashes are not downgrade-compatible.

[GitHub Actions](./.github/workflows/tests.yml) runs the suites on pushes, pull requests and manual dispatch, using WordPress 6.4/PHP 8.1 and WordPress 7.2/PHP 8.5. CI starts each matrix entry with fresh data. Failed runs retain test/setup and WordPress logs for seven days. The repository root must be this plugin directory.

The setup follows the [WordPress PHPUnit testing guide](https://developer.wordpress.org/news/2025/12/how-to-add-automated-unit-tests-to-your-wordpress-plugin/) and the official [wp-env documentation](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/). The HTTP layer deliberately uses no browser automation.

## Release packages and directory assets

Include only the main plugin PHP file, `readme.txt` and `includes/` in the plugin ZIP, inside a single `media-continuity/` directory. Do not include the local `languages/` directory.

Exclude development material: `tests/`, `.git/`, `assets/backup/`, `languages/`, `node_modules/`, `vendor/`, `.github/`, `.wp-env*.json`, `package*.json`, `composer.*`, `phpunit.xml.dist`, test reports and this guide.

Pushing a Git tag runs both WordPress test configurations. If both succeed, the workflow creates a GitHub release for that tag with an installable `media-continuity.zip` and generated release notes. The workflow does not create tags or update version numbers; set the plugin version and stable tag before tagging. If a release already exists for the tag, release creation fails instead of replacing it.

WordPress loads installed language packs for the `media-continuity` text domain. The local translation files are not loaded as a fallback. WordPress.org language packs require the plugin slug and text domain to match; confirm the reported slug `media-upload-replacer` before publishing because it differs from the current text domain.

For WordPress.org, publish the icon files from `assets/` in the SVN repository's top-level `assets` directory, alongside `trunk/`, not inside the plugin ZIP. The original `media` and `replace` icon design is preserved in `assets/backup/`.
