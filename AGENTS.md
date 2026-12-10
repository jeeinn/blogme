# Repository Guidelines

## Project Structure & Module Organization
`blogme` is a PHP 8.1+ MVC app with SQLite storage.

- `app/`: core application code (`Controllers/`, `Repositories/`, `Services/`, `Core/`, `Support/`).
- `bootstrap/`: startup wiring (`autoload.php`, app bootstrap).
- `public/`: web entrypoint (`index.php`) and published assets/uploads.
- `resources/`: source templates, locales, admin assets, and default theme files.
- `data/`: runtime theme and upload data (copied/served from here).
- `tests/`: PHPUnit tests (e.g., `RouterTest.php`, `PostRepositoryTest.php`).
- Root runtime/config files: `db.sqlite`, `config.json`, `phpunit.xml`, `cli.php`.

## Build, Test, and Development Commands
- `composer install`: install PHP dependencies.
- `php -S 127.0.0.1:8080 public/index.php`: run local dev server.
- `composer test`: run PHPUnit suite (alias of `phpunit` from `composer.json`).
- `php vendor/bin/phpunit --colors=never`: CI-friendly explicit test run.
- `php -l app/Controllers/PublicController.php`: syntax check a file before commit.
- `php cli.php reset-password <email>`: reset an account password from CLI.

## Coding Style & Naming Conventions
- Follow existing PHP style: `declare(strict_types=1);`, 4-space indentation, typed signatures, and early returns.
- Use PSR-4 namespaces: `Blogme\\...` under `app/`, `Blogme\\Tests\\...` under `tests/`.
- Class files use `PascalCase.php`; test classes end with `Test` and live in `tests/`.
- Keep controllers thin; place data access in repositories and shared logic in services/support.

## Testing Guidelines
- Framework: PHPUnit 10 (`phpunit.xml`, bootstrap `bootstrap/autoload.php`).
- Add/update tests for behavior changes in routing, repositories, and helpers.
- Name tests clearly by behavior, e.g., `testPatternMatchAndVars`.
- Run `composer test` before opening a PR. On Windows, `php vendor/bin/phpunit` is more stable than the `composer test` alias.

## Admin UI & Theme Conventions
- `Config.ColorScheme` is a site-wide setting shared by all visitors. The admin-area theme is the operator's own local preference (`localStorage`); never persist admin theme state into `Config.ColorScheme`, or switching the admin theme would change the public site for everyone.
- Use TocasUI's built-in `html.is-dark` / `html.is-light` classes rather than introducing a parallel dark-theme variable system.
- Primary actions use solid `ts-button` (dark background, white text); reserve `is-outlined` for secondary actions. Compact icon buttons use `is-small`.
- Admin stylesheets load from the document body after the `<head>` stylesheets, so editor dark-mode overrides need higher specificity (`html.is-dark .milkdown`) to beat `editor-crepe.css`.
- Every new UI string must be added to all four locale files (`zh-cn`, `zh-tw`, `en-us`, `fr-fr`); missing keys fall back to `en-us`.

## Backup & Restore Safety
- Produce SQLite snapshots with `VACUUM INTO` for a consistent image — never copy the live `db.sqlite` file directly.
- Validate archive/restore inputs: whitelist filenames, reject Zip Slip paths, and verify contents (SQLite magic bytes, JSON parse) before use.
- Every restore must create a restore point first, replace the database atomically, roll back on failure, and clear sessions to force re-login.

## Commit & Pull Request Guidelines
- Use Conventional Commit prefixes seen in history: `feat: ...`, `fix: ...`.
- Keep subject lines imperative and specific (what changed, not why only).
- PRs should include: concise summary, affected paths, test evidence (`composer test` output), and screenshots for template/admin UI updates.
- Link related issues/tasks and call out config/data impacts (`config.json`, `db.sqlite`, `data/`).
- Commit prefixes also include `chore(release):` for version bumps and `ci(release):` for release workflow changes.

## Release & Versioning
- Application version is a single hardcoded string in `app/Controllers/AdminController.php` (`'Version' => 'x.y.z-php'`); bump this one place when releasing.
- `CHANGELOG.md` follows Keep a Changelog + Semantic Versioning and records changes from v0.7.1 onward (no retroactive versions).
- Push a `v*` annotated tag to let CI create the GitHub Release with `zip` + `sha256` assets automatically; do not create the Release manually — `softprops/action-gh-release@v2` updates an existing Release for the same tag by default (with `overwrite_files: true` replacing assets), so manual creation would race with it. The removed `update_existing` input is not supported by v2 and must not be re-added.
- Release archives intentionally exclude runtime data (`config.json`, `db.sqlite`, `data/`, uploads, themes); deploy by overlaying code while preserving those paths.
- Backend admin assets are committed compiled files; no Node.js is required on the server. Anyone updating editor/Mermaid assets must rebuild locally and keep the whole asset directory in sync.
