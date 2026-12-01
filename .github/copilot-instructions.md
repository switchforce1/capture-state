# Copilot instructions

The shared, tool-agnostic repository guide is maintained in [`AGENTS.md`](../AGENTS.md). Read it together with this file; update both when changing project-wide development guidance.

## Project overview

This is a Symfony 8.2 application running PHP 8.5 with Doctrine ORM 3, PostgreSQL, EasyAdmin 5, and Webpack Encore 7. The normal development environment is Docker Compose:

- `php` is the application/container workspace.
- `db` is PostgreSQL 9.6, exposed locally on port `5498`.
- `nginx` serves the application on `http://localhost:8099`.

Use the PHP container for Symfony, Composer, PHPUnit, Codeception, and npm commands unless the local environment already provides equivalent dependencies.

## Build, test, and lint commands

Start the environment and install dependencies:

```bash
make start
make composer-install
make npm-install
npm ci
```

Build frontend assets:

```bash
make npm-dev       # development build
make npm-watch     # development watch mode
make npm-prod      # production build
npm run build       # direct production build
# Equivalent package script: docker-compose exec php npm run build
```

Run tests:

```bash
make all-test
make unit-test
make func-test
docker-compose exec php ./vendor/bin/codecept run acceptance
docker-compose exec php ./vendor/bin/codecept run functional
```

To run one Codeception Cest, pass the suite and file:

```bash
docker-compose exec php ./vendor/bin/codecept run acceptance tests/Acceptance/Admin/DashboardCest.php
docker-compose exec php ./vendor/bin/codecept run functional tests/Functional/Builder/SnapshotBuilderCest.php
```

The repository currently has a minimal test set. `make func-test` invokes PHPUnit with `tests/Func`, while the checked-in suite directory is `tests/Functional`; use the direct Codeception command above when targeting functional Cests.

Lint and configuration checks:

```bash
make linter
make linter-fix
make yaml-linter
docker-compose exec php composer validate --strict
```

`make linter` and `make linter-fix` reference `phpcs.xml`, which is not currently checked in. Do not invent a replacement standard without confirming the intended coding-standard configuration.

Useful application/database commands:

```bash
make cc
make cc-test
make clean-db
make clean-db-test
docker-compose exec php bin/console doctrine:migrations:migrate --no-interaction
```

`clean-db` and `clean-db-test` are destructive: they drop and recreate the configured database.

## Architecture and domain flow

The application captures external API state and compares versions of that state:

1. A `SourceGroup` owns configured `Source` endpoints.
2. `SnapshotBuilder` fetches a source URL through Symfony HttpClient and creates a `Snapshot` containing both decoded JSON (`data`) and the original response (`rawData`). Invalid URLs throw; HTTP/client exceptions return no snapshot, so callers must handle a `null` result.
3. A `SourceGroupSnapshot` groups one snapshot per source for a source group. Its EasyAdmin action creates snapshots for all group sources and skips sources whose capture failed.
4. `Comparison` compares two snapshots for one source. `ComparisonBuilder` recursively computes forward and reverse differences, capped at 11 nested levels.
5. Comparison data is intentionally refreshed by the EasyAdmin “Refresh compare data” action rather than necessarily at creation time.
6. `SourceGroupComparison` pairs two `SourceGroupSnapshot` records. Its EasyAdmin action matches snapshots by source and creates individual `Comparison` records.

Entities are in `src/Entity`, persistence queries in `src/Repository`, construction in `src/Factory`, capture/diff logic in `src/Builder`, and presentation-specific aggregation in `src/Formatter`. `src/Controller/Admin` contains EasyAdmin CRUD controllers and custom actions; the dashboard menu is the main entry point.

Services in `src/` are autowired and autoconfigured by `config/services.yaml`; entities and the kernel are explicitly excluded from automatic service registration. Doctrine maps `src/Entity` using PHP attributes, and migrations are stored in `src/Migrations`.

Frontend entries are configured in `webpack.config.js`: `app`, `admin`, and `admin_compare` compile to `public/build`. The comparison detail page loads `admin_compare` to format stored JSON comparison data.

## Repository-specific conventions

- Keep domain behavior in builders/factories/formatters rather than embedding reusable logic in EasyAdmin controllers. Controllers should coordinate the request, persistence, flash messages, and redirect.
- Preserve the distinction between a snapshot’s decoded `data` and its exact `rawData`; both are part of the stored capture.
- Treat a missing snapshot from `SnapshotBuilder` as an expected upstream/API failure. Do not persist a placeholder snapshot for a failed request.
- Group operations rely on matching snapshots by the `Source` identity/id. When adding group behavior, preserve the one-snapshot-per-source assumption.
- `Comparison` stores serialized JSON in `mainData` and `revertData`; the two directions represent the normal and reverse diff.
- Use Symfony/Doctrine entity relationships and their `add*`/`remove*` methods when changing associations so both sides remain synchronized.
- EasyAdmin custom actions are defined in the relevant `*CrudController`, then redirect back through `AdminUrlGenerator` after persistence.
- New services under `src/` normally need no manual service declaration because of autowiring/autoconfiguration. Configuration belongs in `config/`, not in entity classes.
- Routes use PHP attributes and route imports must use `Symfony\Component\Routing\Attribute\Route`; route resource files use `type: attribute`.
- Doctrine ORM 3 does not support `auto_generate_proxy_classes`; do not add that setting back to `config/packages/doctrine.yaml`.
- Encore 7 uses Babel 8. Configure Core JS polyfills with `babel-plugin-polyfill-corejs3` and explicit options rather than the removed `useBuiltIns`/`corejs` preset options.
- Follow the repository’s `.editorconfig`: two-space indentation for PHP, YAML, JSON, Twig, and frontend files.
