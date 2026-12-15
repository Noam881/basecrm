# Awove Base CRM

An independent, newly created CRM foundation. Nothing is imported from, connected to, or migrated from any existing CRM. This repository root is the standalone application root.

The shared host/core and independent installations are retained. Local generic business-module implementation and checkpoint evidence are tracked in [module status](docs/module-status.md); all ten source modules and seven checkpoints are complete locally. Source-deferred features and production acceptance remain separate.

The optional [Signatures / חתימות module](packages/awove/signatures/README.md) provides versioned PDF templates, sequential verified recipients, private completed agreements and independently verifiable evidence. It is disabled by default. See its [installation and readiness guide](docs/signatures.md) and [PDF/key dependencies](docs/signatures-dependencies.md) before enabling real invitations.

## Canonical source

[Noam881/basecrm on GitHub](https://github.com/Noam881/basecrm) is the source of truth for this application. All CRM source and CI live in this standalone repository. See [source and release policy](docs/source-of-truth.md). Secrets and live installation data stay outside Git.

The optional [Vault / כספת module](packages/awove/vault/README.md) adds encrypted customer secrets and attachments with separate Vault enrollment, password/email/TOTP authentication and a fixed 300-second server unlock. It is disabled by default and remains for fictional-data review and security assessment; no customer activation or real-secret import is included. The runbook covers permissions, key management, recovery, rotation and the existing dependency advisories that must be addressed before real use.

The canonical [lead field schema](docs/lead-field-schema.json) maps the 42 supplied workbook headers to 41 distinct field meanings. It reuses existing contact, company, lead, follow-up, quotation and proposal storage; adds nullable lifecycle/consent fields and private signed-contract versions; and keeps attribution/qualification keys in the optional Marketing module. Existing fields, stage keys and saved table layouts are retained. This schema update does not import customer rows or activate integrations.

## Open the local examples

- Alpha: http://127.0.0.1:8091 — base CRM, charcoal brand, no enabled demonstration module.
- Beta: http://127.0.0.1:8092 — grey brand, Enquiries terminology, different pipeline labels, custom field, optional service-details panel.
- Development mail: http://127.0.0.1:8028 — Mailpit only; no real messages are sent.

Run `php scripts/seed-local.php` and `php scripts/seed-local.php beta` for fictional review records. The shared catalog uses Jewish/Hebrew names written in English, including Noa Levi and Daniel Cohen, with companies such as Rimon Studio, Carmel Supply and Shaked & Co, emails on `example.test`, and fictional `+1 202-555-01xx` phone numbers. Run `php scripts/localize-fixtures.php alpha` and `php scripts/localize-fixtures.php beta` to update existing synthetic examples in place without replacing login credentials, relationships or history. Private, randomly generated review credentials are saved in `.local-fixtures.json` (ignored, mode 0600). These are employee accounts, not an administrative bypass. Do not use synthetic fixtures in production.

To preview the separate 20-lead Israeli-style demonstration catalog, run `php scripts/seed-israeli-demo.php alpha`; add `--apply` to insert it into the existing local Alpha review account. It uses English-spelled Israeli names, invented businesses and addresses in Israeli cities, synthetic `+972` phone patterns, `demo.example.test` emails, varied stages/notes and dated follow-ups. The records carry stable `demo:israel:v1:*` references and an explicit fictional-data note. Repeating the command preserves existing records and does not duplicate leads. The command refuses production databases and never runs during deployment. Use `beta` only to explicitly seed that separate local example.

## Selected stack

PHP 8.5; Laravel 13.40.0; official Laravel Vue starter source pinned at `d282e817c6c2fa1bd475f7c42ea785ccfc67d0ab`; Vue 3 / TypeScript / Inertia 3.5.2; Tailwind 4 / official starter shadcn-vue components; Fortify 1.41.0; Spatie Permission 8.3.2; PostgreSQL 18.6; Pest 4; Playwright. Exact resolved PHP/JS dependencies are in `composer.lock` and `package-lock.json`.

The Composer-tagged starter is outdated. The current official starter was downloaded at the pinned revision above. Its bundled Vite Plus 0.3.0 dependency had audit findings; this build uses standard Vite 8 with Prettier instead. No prerelease dependency constraints were added. See [official starter documentation](https://laravel.com/starter-kits) and [Spatie compatibility](https://spatie.be/docs/laravel-permission/v8/prerequisites).

## Local setup (native PHP / Node, containerized PostgreSQL / Mailpit)

Requirements: PHP 8.5 with PDO PostgreSQL, intl, mbstring, XML and zip; Composer 2; Node 26; Docker and Compose; PostgreSQL 18 command-line tools; Python 3. On this Mac, PostgreSQL tools are at `/opt/homebrew/opt/libpq@18/bin`. Set `CRM_POSTGRES_BIN` for other locations.

From this directory:

```sh
composer install
npm ci
python3 scripts/configure-local.py
docker-compose up -d postgres mailpit
python3 scripts/provision-local.py
php artisan migrate --force
php artisan crm:install
php artisan --env=beta migrate --force
php artisan --env=beta crm:install
npm run build
php scripts/seed-local.php
php scripts/seed-local.php beta
php scripts/seed-table-e2e.php alpha
php scripts/seed-table-e2e.php beta
```

`configure-local.py` refuses to overwrite existing installation keys. `provision-local.py` provisions the fresh local example databases only. Do not repeat provisioning against an initialized volume. The database is bound to loopback; Alpha, Beta and tests use separate, non-superuser database roles.

Run these processes separately:

```sh
php artisan serve --host=127.0.0.1 --port=8091 --no-reload
APP_ENV=beta php artisan serve --host=127.0.0.1 --port=8092 --no-reload
php artisan queue:work --tries=3 --sleep=1
php artisan schedule:work
APP_ENV=beta php artisan queue:work --tries=3 --sleep=1
APP_ENV=beta php artisan schedule:work
```

**Beta web startup must propagate `APP_ENV=beta` to the PHP child process.** `artisan --env=beta serve` alone was found insufficient in this runtime. CLI one-shot commands can use `--env=beta`. The two env files contain separate database credentials, app keys, session cookie names, cache prefixes, and installation identities. Uploaded/private storage is rooted by installation. The full Compose profile additionally provides separate storage volumes per installation.

## First administrator

Sign-in uses email links only. Enter an active account email at `/login` and click **Sign in to CRM** in the email to open the dashboard immediately. Links expire after ten minutes and work once. Passwords and authenticator challenges are unavailable. See [email sign-in and security behavior](docs/authentication.md).

```sh
php artisan crm:bootstrap-admin owner@alpha.example.test --name="Avraham Levi"
php artisan --env=beta crm:bootstrap-admin owner@beta.example.test --name="Sarah Cohen"
```

These commands create only the first administrator and send a ten-minute email sign-in link. Open it in local Mailpit to enter the CRM directly. Administrator invitations send the same sign-in link. Request a fresh link from `/login` when needed. Public registration and account deletion are unavailable; see the [operations runbook](docs/installations-and-upgrades.md).

## Repeatable container build

```sh
docker-compose --profile full config --quiet
docker-compose --profile full build alpha
```

After native servers are stopped, the full local stack can run with:

```sh
docker-compose --profile full up -d
```

Run migrations and `crm:install` through deployment commands before opening a fresh installation. Worker/scheduler containers share their installation's private volume. This development image uses PHP's built-in server; deploy behind a tested production PHP web runtime before a real pilot. No infrastructure has been provisioned. [Production environment example](docs/production.env.example) keeps debug, Mailpit and fixtures out of production.

## Material tables

The application uses a neutral black/grey palette with scoped purple buttons, notices and badges, plus Material 3 Standard motion physics, shared elevation levels and animated outlined fields. See the [shared design system](docs/material-design.md). Deployment-controlled theme and locale presets also support green accents with a full Hebrew/RTL interface; purple and English remain the Base defaults. The fictional Hebrew profile demonstrates these shared capabilities without real client settings.

Leads and follow-ups share an advanced Material 3 table with selectable/reorderable/resizable/pinnable columns, typed server-side filters, multi-sort, full-result search, per-user layouts and named views. Configured custom fields and authorized module fields are available in the column chooser. Lead tables start with contact and company names. The enquiry title is optional and hidden in the default layout; add it through Columns when useful. See [table controls and query contracts](docs/advanced-tables.md).

## Customer details and shared controls

Use Add new contact from Leads to open the contact/company intake form. The intake has no records table or separate sidebar entry. Creation opens the saved profile; existing profiles and their edit actions are available from a lead's Customer card. Ordinary profile edits stay on the profile, and Back returns to Leads. Contacts include primary and labelled secondary phones, preferred contact method, multiple time windows and specific days, address/city/country, company and a prefilled source list. Initial notes are saved during creation; the contact profile shows the full summary and an immediate authored-notes composer and history. Missing details can be added and existing details cleared. Saving from a lead returns to that lead. Editing follows the existing creator and identity-management permissions.

Buttons, fields, cards and form spacing share `packages/awove/crm-core/resources/css/components.css`, including host account screens and extensions. Stacked forms use a 24px field-to-action gap. Follow the shared UI conventions in `AGENTS.md` for future changes.

## Lead workflow and proposals

Lead stages can be changed directly from the table or profile bubble, with permission and version checks. Profiles show a retained business entry date when available, otherwise the normal creation timestamp; the exact creation timestamp remains visible for audit. The Created and Proposal file columns are included in new default layouts. Existing saved layouts remain intact. PDF/DOC/DOCX proposals up to 10 MB are stored privately as immutable versions on each lead. Production PHP must allow at least 10 MB uploads and a larger total POST body. Generic source remains Core/Sales. Optional Marketing attribution captures/searches platform, campaign/ad IDs and names, originating page, referral and UTMs only with Marketing enabled, its grants and current Lead scope. The local additive extraction retains frozen Core storage and exact snapshots; it is not remotely deployed. See [the requested sales workflow, integration readiness and report definitions](docs/niva-sales-workflow.md).

## Browser fixture cleanup

Ordinary imported lead updates/replies can retain legacy authors, exact source timestamps and immutable revisions in the existing Activity store. The paginated reader shows safe plain text and distinguishes original attribution from the actual import operator. This shared capability has no source fetch/write endpoint and does not import Vault or financial content. See [legacy lead history](docs/legacy-lead-history.md).

Contact and company profiles also provide shared **Documents** storage, using the profile’s existing view/edit permissions. Files retain their original filenames and are downloaded privately as attachments; uploads are immutable, validated up to 100 MB and verified with SHA-256. This is separate from proposals, signed contracts and encrypted Vault files. Configure PHP/web-server upload and request limits for the allowed size; storage paths and checksums are never included in the profile API. See [profile documents](docs/profile-documents.md).

Browser tests clean their dedicated project accounts before and after each workflow/contact test, including failed tests. A later run also clears leftovers from an interrupted process. Names stay natural; only fictional email addresses carry unique run markers. See the [clean review demo](docs/screenshots/clean-review-demo.png).

`php scripts/clean-browser-fixtures.php alpha --legacy` previews recognized leftovers from older browser runs. Add `--apply` to remove only those synthetic rows and their dependent test records. The command checks the local database/role, refuses shared references, saves a private recovery copy before deleting, and verifies retained records are unchanged. Beta uses the same command with `beta`. Recovery copies are ignored under `storage/app/private/browser-fixture-recovery`; restore one with `php scripts/clean-browser-fixtures.php alpha --restore=/absolute/path/to/copy.json --apply`. Restore refuses to overwrite existing records.

## Verification

All backend integration tests use the isolated `base_test` PostgreSQL database. A test boot guard rejects any other database. Never point these tests at a customer database.

```sh
php artisan test --compact -d memory_limit=512M
vendor/bin/pint --test
vendor/bin/phpstan analyse --debug --no-progress --memory-limit=512M
npm run check
npm run typecheck
npm run build
npm run test:e2e
python3 scripts/core-only-build.py
python3 scripts/rehearse-upgrade.py
docker-compose --profile full config --quiet
```

`--debug` makes PHPStan run without a local worker socket, useful in restricted shells. Browser tests need the Alpha/Beta previews, every isolated module preview/manifest required by the selected specs, and dedicated synthetic fixture accounts. The full suite uses the [documented profile/origin map](docs/module-operations.md#full-desktopmobile-regression-profiles); two servers alone are insufficient. Chromium must be available (`npx playwright install chromium` if needed). Tests invoke the real reminder command and queue worker. Keep current screenshots/traces and fixture recovery evidence private; historical screenshots in `docs/screenshots/` are illustrative. Core-only and selected-package checks build temporary copies with unrelated optional code physically removed; they do not modify this installation. Upgrade/restore checks use new scratch databases, never reset Alpha or Beta, and clean up only databases created by that invocation.

Workflow and contact-edit browser tests use only the dedicated table account for their Playwright project (desktop/mobile), never the human review account. Strict `beforeEach` and `afterEach` cleanup must match reserved test ownership and exact fictional email/run identifiers while preserving canonical fixtures and unrelated records. Customer display names stay natural English spellings such as Noa Levi; device names, timestamps and run IDs belong only in fictional `example.test` email addresses. Keep local recovery snapshots private and Git-ignored; never publish backups or credentials.

See [architecture](docs/architecture.md), [extension contract](docs/extensions.md), [installation/update/recovery runbook](docs/installations-and-upgrades.md), and [checkpoint evidence and limitations](docs/checkpoint-1.md).

To check real overlapping reminder workers against synthetic local Alpha data:

```sh
python3 scripts/check-reminder-concurrency.py
```

The command uses the dedicated Alpha desktop table account created by `seed-table-e2e.php`, records a diagnostic result, and completes and archives its fictional probe record. It never writes to the human reviewer account or another CRM database.

## Generic business modules

The local modular implementation is tracked in [module status](docs/module-status.md), [requirements matrix](docs/requirements-matrix.md), [modular architecture](docs/modular-architecture.md), and [module operations](docs/module-operations.md). These record the completed seven checkpoints, exact verification, source-deferred features and separate production acceptance.
