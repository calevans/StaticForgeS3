# staticforge-s3

External StaticForge feature (`calevans/staticforge-s3`, feature name `S3MediaOffload`) that offloads media to an S3 bucket or S3-compatible service. Namespace `Calevans\StaticForgeS3`, PSR-4 from `src/`.

## Hard constraints

- **StaticForge core is read-only.** Core lives at `../staticforge` (3.4.x). Never modify it, never modify `vendor/`. Everything works through the existing hook system. If a hook is missing, design around it and record the limitation; do not patch core.
- **PHP 8.5.** No Node, no Python, no frameworks, no database.
- **No new Composer packages without asking.** `aws/aws-sdk-php` is the only runtime dependency beyond core.
- Never commit `.env` or credentials. Secrets come from `.env` only, never from `siteconfig.yaml`.

## Design

`documents/plan_s3_media_offload.md` is the behaviour spec (manifest format, resolution table, deploy flow, failure semantics). Change it together with the code.

## The StaticForge 3.x feature contract

Read these in `../staticforge` before writing feature code; do not guess signatures:

- `src/Core/BaseFeature.php`, `FeatureInterface.php`, `ConfigurableFeatureInterface.php`, `FeatureFactory.php`, `FeatureManager.php`
- `src/Core/Events/*.php` (typed events)
- `src/Services/Upload/SiteUploader.php` (fires `UPLOAD_CHECK_FILE`)
- `../staticforge-podcast` is the reference for how a finished external feature looks (structure, tooling, tests, README).

What that contract means in practice:

- `register(EventManager $eventManager): void` only. No container argument.
- Listeners are public methods marked `#[EventListener('EVENT_NAME', priority: N)]` that take one typed event object and return void. The old `$eventListeners` array and `(Container, array): array` handlers are dead.
- Dependencies arrive through the constructor. `FeatureFactory` autowires `Container`, `Log`, and any concrete class it can build.
- `FeatureManager::loadFeatures()` runs on every CLI invocation, including `staticforge list`. Registration must do nothing but wire listeners. Build the S3 client lazily on first real use.
- Console commands are added in a `CONSOLE_INIT` listener with `$event->application->addCommand(...)` and named with `#[AsCommand]` (Symfony Console 8).
- Paths come from the container: `app_root`, `SOURCE_DIR`, `OUTPUT_DIR`, `SITE_BASE_URL`, `site_config`. There is no `public_path` or `content_path`.
- `UPLOAD_CHECK_FILE` (`UploadCheckFileEvent`) fires once per file during `site:upload`, for every file, changed or not, and also during `--test` dry runs. The event carries no dry-run flag and there is no hook for remote deletions.
- `site:upload` always re-renders the site into a temp directory in the same process before uploading, so render-time listeners run during a deploy.

## Commands

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpunit --filter testName tests/Unit/Path/ToTest.php
vendor/bin/phpstan analyse
vendor/bin/phpcs
```

`composer check` runs lint, phpstan, and tests once the tooling from the plan is in place.

## Code conventions

- `declare(strict_types=1);` first in every PHP file. PSR-12, 120 column limit.
- `final` classes, constructor property promotion, `readonly` where it applies. Typed value objects for configuration instead of passing arrays around.
- Inject collaborators (including `S3Client`); never reach into private properties with reflection in tests.
- Log through `EICC\Utils\Log`. A listener must never take the build down: catch, log, continue. A deploy-time failure that would leave the site inconsistent must fail loudly instead.
- Absolute paths only. Validate any path or object key that comes from outside (bucket listings, config) before it touches the filesystem.
- Comments explain non-obvious why, never what.

## Tests

- `tests/Unit/` mirrors `src/`. Extend `Calevans\StaticForgeS3\Tests\TestCase`.
- No network. Mock `S3Client` (`Aws\MockHandler` or a PHPUnit mock) and `Log`.
- Filesystem tests use temp directories and clean up in `tearDown()`.

## Process

The global pipeline applies with these trims: no database (skip dba), no REST endpoints (skip restafarian), no frontend. Security review is always required here: the feature handles credentials, remote object keys, and file writes. Done means tests green, phpstan clean, and the feature exercised against a real StaticForge 3.4 site.

Commit messages are imperative ("Add prune command").
