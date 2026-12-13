# Repository guide for coding assistants

Read this guide before editing. Capture State uses Symfony 8.2, PHP 8.5, Doctrine ORM 3, PostgreSQL 9.6, EasyAdmin 5, and Encore 7. Use the Docker Compose `php` service for application commands unless equivalent dependencies are installed locally. The app is at http://localhost:8099. PostgreSQL uses `db:5432` inside Compose and host port `5498`. See [README.md](README.md) for local services and application workflows.

## Capture and comparison

- Business vocabulary, to use in every text. French is the reference: a `SourceGroup` is a « collection de sources », a `SourceGroupSnapshot` a « collection de captures » (never « capture de collection »), a `Snapshot` a « capture », a `SourceGroupComparison` a « comparaison de collections », a `CaptureSchedule` a « planification ». A `SourceGroupSnapshot` is a capture collection in English, « colección de capturas » in Spanish and « coleção de capturas » in Portuguese.
- `SourceGroup` holds API endpoints. `Source` stores headers, cookies, query, body, and Symfony HttpClient options. The `headerEntries` form collection maps headers back to JSON. Duplicating a source creates a new entity with the same request configuration, group, and tags. Testing an endpoint flashes the result without persisting a capture.
- `Source::typeCode` stores an uppercase `SourceType` code (`JSON_URL`, `HTML_URL`, `XML_URL`); the admin displays its label. `SnapshotBuilder` sends the type's `Accept` header unless one is configured, stores the exact response in `rawData` and the parsed content in `data`. `SourceContentNormalizer` turns HTML and XML into a tree keyed `name[n]`, `@attribute` and `#text` that comparisons diff like JSON. The detail page formats valid JSON for display only. Invalid URLs throw. HTTP client failures return `null`. Group capture skips failures and stores at most one snapshot per source.
- `CaptureSchedule` captures a collection or a single source (`targetType`) on a cron expression (`dragonmantank/cron-expression`), in its own time zone, then optionally compares it (`comparisonMode`) with the previous capture or with a chosen reference: a `SourceGroupSnapshot` for a collection, a `Snapshot` for a source. `normalize()` clears what the target does not use. Its form has one `cs-wizard-step` fieldset per step, which `assets/js/admin/schedule.js` shows one at a time with a summary before saving; `ReferenceCaptureLister` lists the references of the chosen target. `App\Scheduler\CaptureScheduleProvider` ticks every minute: `DispatchDueSchedulesHandler` locks the due rows (`FOR UPDATE SKIP LOCKED`), plans their next run and calls `CaptureScheduleLauncher`, the only place that queues `RunCaptureSchedule` (on the Doctrine `async` transport), also used by **Run now**. It refuses a run while another is active and above `MAX_RUNS_PER_HOUR` (4); expressions must also leave 15 minutes between runs. Each run is a `CaptureScheduleRun`, outside the `capture_access` filter: reach it through its schedule. `CronExpressionBuilder` converts the form's frequencies to cron. Status badges with `data-cs-live` make the list and detail pages refresh. `RunCaptureScheduleHandler` uses `SourceGroupCaptureBuilder` (skips failing sources) and `SourceGroupComparisonBuilder` (shared with the admin action), and records the outcome on the schedule rather than throwing, since a retry would capture again. The `worker` Compose service runs `messenger:consume scheduler_default async`; the worker has no `capture_access` filter, the schedule is scoped by its collection or source in the admin. Tests use `in-memory://` transports.
- Group comparison matches snapshots by source identity and creates individual comparisons. `ComparisonBuilder` writes two directional projections in `mainData` and `revertData`. Preserve changed paths at every depth, omit missing keys on their corresponding side, and retain explicit nulls. **Refresh compare data** recomputes both directions. Keep their order distinct in `assets/js/admin/compare.js`.

## Conventions

- Keep reusable behavior in `src/Builder`, `src/Factory`, or `src/Formatter`. CRUD controllers coordinate requests, persistence, flashes, and redirects.
- Update associations through entity `add*` and `remove*` methods. Doctrine maps entities with PHP attributes. Services under `src/` are normally autowired, with entities and `Kernel` excluded. Keep the removed `auto_generate_proxy_classes` option out of Doctrine configuration.
- Use PHP attributes for routes and `type: attribute` for route imports. Follow the two-space indentation in `.editorconfig`.
- Encore entries are `app`, `admin`, and `admin_compare`. Configure Babel 8 polyfills with explicit options for `babel-plugin-polyfill-corejs3`.
- The interface is translated into French (default), English, Spanish and Portuguese. Add every user-facing text as a key in all four ICU catalogs of one group: `translations/technical/` for interface mechanics (buttons, navigation, themes, filters, forms, account screens, generic errors) or `translations/functional/` for business vocabulary (sources, captures, comparisons, organizations, analyses). Both groups share the `messages` domain; `CatalogsCest` checks the languages match and that a key lives in one group only. EasyAdmin labels take keys directly. Controllers use the `TranslatesMessages` trait for flashes, and user-facing errors throw `UserMessageException` or `UserRuntimeException` with a key. Admin scripts read their texts through `assets/js/admin/i18n.js`. `LocaleSubscriber` picks the language from `?_locale=`, its cookie, then `Accept-Language`.
- Every CRUD list is dynamic: `assets/js/admin/datatable.js` fetches the page for sorting, search, filters and paging, then replaces the table and its footer. The URL holds the whole state and links keep working without the script. A CRUD controller uses the `InlineFilters` trait for its filters form; with its own `configureResponseParameters()`, it returns `addInlineFilters()`. Filters on entities outside the `capture_access` SQL filter, such as organizations, must restrict their choices to the user. Bind row behavior by delegation, since rows are replaced.
- Use application modals for all confirmations. Prefer EasyAdmin’s built-in confirmation modal in the admin.

## Workflow and checks

Before editing, inspect the related domain code, controller action, and tests. Include the mapping and `src/Migrations` for persistence changes, and the `admin_compare` asset for comparison UI changes. Preserve unrelated worktree changes.

Run the smallest applicable check, then `git diff --check`.

```bash
docker compose exec -T php ./vendor/bin/codecept run unit
docker compose exec -T php ./vendor/bin/codecept run functional
docker compose exec -T php ./vendor/bin/codecept run acceptance
docker compose exec -T php composer validate --strict
docker compose exec -T php npm run build
```

Append a Cest path to target one test. Use Codeception for functional Cests in `tests/Functional`. `make func-test` rebuilds the test database and points at the absent `tests/Func`. Both `clean-db` and `clean-db-test` drop and recreate databases. The PHPCS targets require the untracked `phpcs.xml`. Confirm the intended standard before adding one.
