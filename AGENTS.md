# Repository guide for AI coding assistants

Read this file before changing the repository. It is the shared project context for AI assistants; `.github/copilot-instructions.md` contains the same operational guidance for GitHub Copilot.

## Stack and local environment

This is a Symfony 8.2 application on PHP 8.5 using Doctrine ORM 3, PostgreSQL 9.6, EasyAdmin 5, Symfony HttpClient, and Webpack Encore 7. The supported local environment is Docker Compose:

- `php` is the application workspace and the container for Composer, Symfony, tests, and npm.
- `db` is PostgreSQL, exposed on host port `5498`.
- `nginx` serves the application on `http://localhost:8099`.

Run application commands in the `php` container unless dependencies are installed locally.

## Commands

```bash
# Start and install
make start
make composer-install
make npm-install
npm ci

# Frontend
make npm-dev
make npm-watch
make npm-prod
npm run build

# Tests
make all-test
make unit-test
docker-compose exec php ./vendor/bin/codecept run acceptance
docker-compose exec php ./vendor/bin/codecept run functional
docker-compose exec php ./vendor/bin/codecept run acceptance tests/Acceptance/Admin/DashboardCest.php
docker-compose exec php ./vendor/bin/codecept run functional tests/Functional/Builder/SnapshotBuilderCest.php

# Checks
make linter
make linter-fix
make yaml-linter
docker-compose exec php composer validate --strict
```

`make func-test` currently points PHPUnit at `tests/Func`, but the checked-in Codeception suite is `tests/Functional`; use the direct Codeception command for functional Cests. `make linter` and `make linter-fix` reference `phpcs.xml`, which is not currently tracked. Do not add a new coding standard without confirming the desired configuration.

`make clean-db` and `make clean-db-test` drop and recreate databases. Treat them as destructive commands.

## Domain model and execution flow

The application captures external API responses and compares successive versions:

1. `SourceGroup` contains configured `Source` endpoints.
2. `Source` stores optional HTTP request configuration (`headers`, `cookies`, `query`, `body`, and generic Symfony HttpClient `options`). Headers are edited through the `headerEntries` form collection and converted back to JSON for storage.
3. `SnapshotBuilder` calls a source URL with Symfony HttpClient and builds a `Snapshot` containing decoded JSON in `data` and the exact response in `rawData`.
4. `SourceGroupSnapshotCrudController` captures one snapshot per source in a group. A failed HTTP request returns no snapshot and is skipped.
5. `Source` can be duplicated from the EasyAdmin index; duplication preserves request configuration, group, and tags but creates a new entity.
6. The Source edit page provides a non-persisting endpoint test action that reports success or failure with a flash message.
7. `ComparisonBuilder` compares two snapshots recursively and writes directional JSON diffs to `Comparison.mainData` and `Comparison.revertData`, using `snapshot1` and `snapshot2` in the order being compared. Both projections retain changed JSON paths throughout the decoded document. Missing keys are omitted from the corresponding side; explicit nulls are retained.
8. Single comparison data is refreshed by the EasyAdmin “Refresh compare data” action.
9. `SourceGroupComparisonCrudController` matches snapshots from two group snapshots by source and creates individual `Comparison` records.

Important failure behavior: invalid source URLs throw an exception; HTTP/client failures return `null` from `SnapshotBuilder`. Never persist a placeholder snapshot for a failed request.

## Code organization and conventions

- `src/Entity`: Doctrine entities and relationships, mapped with PHP attributes.
- `src/Repository`: Doctrine query objects.
- `src/Factory`: entity creation with required initial relationships and timestamps.
- `src/Builder`: capture and comparison domain logic.
- `src/Formatter`: presentation-oriented aggregation, such as finding a source's snapshot within a group snapshot.
- `src/Controller/Admin`: EasyAdmin CRUD configuration and request orchestration.
- `src/Migrations`: Doctrine migrations.
- `assets` and `webpack.config.js`: frontend entries (`app`, `admin`, and `admin_compare`).

Keep reusable domain behavior in builders, factories, or formatters rather than in CRUD controllers. Controllers should coordinate input, persistence, flash messages, and redirects.

Preserve both snapshot representations: `data` is used for comparisons, while `rawData` preserves the original response. The Snapshot detail page formats valid JSON raw responses for display without changing stored data. Group operations assume one snapshot per source and match records using the source identity/id.

Comparison detail data is rendered by `assets/js/admin/compare.js`; keep the two directions distinct (`Snapshot 1 -> Snapshot 2` and `Snapshot 2 -> Snapshot 1`). Do not normalize directional differences into a single old/new meaning.

Use entity `add*`/`remove*` relationship methods when changing associations. New classes under `src/` are normally autowired and autoconfigured by `config/services.yaml`; entities and `Kernel` are excluded from service registration. Routes use PHP attributes and `config/routes/**` must use `type: attribute`. Doctrine ORM 3 no longer supports `auto_generate_proxy_classes`; do not reintroduce that setting. Follow `.editorconfig`, which uses two-space indentation for PHP, YAML, JSON, Twig, and frontend files.

The frontend uses Babel 8 through Encore 7. Keep Babel 8-compatible configuration: use `babel-plugin-polyfill-corejs3` with explicit options instead of the removed `useBuiltIns`/`corejs` preset options.

Use an application modal for every confirmation prompt. In EasyAdmin, prefer its built-in confirmation modal. Do not use native browser dialogs such as `window.confirm()`, or toasts for confirmations.

## Change workflow

Before editing, inspect the relevant entity, builder/factory, controller action, and test suite together. For persistence changes, inspect the related Doctrine mapping and migration history. For admin comparison changes, inspect the corresponding `admin_compare` asset as well as the CRUD controller.

After editing, run the smallest applicable Codeception or build command, then `git diff --check`. Do not modify unrelated worktree changes or use destructive database commands unless the task requires them.
