# AutoERP

- **Author:** Kasun Vimarshana
- **Email:** <kasunvmail@gmail.com>
- **Phone:** +94713525253

AutoERP is a multi-tenant ERP for vehicle rental, automotive workshops, and trading businesses. A rental operator can track a vehicle from handover through daily usage and customer billing. A workshop can record a repair, issue parts from inventory, and invoice the job. Both workflows use the same invoicing, payment, and accounting modules.

The application runs as a Laravel 12 modular monolith with a React 19 and TypeScript frontend. Laravel serves the web application and the versioned API. Vite builds the frontend assets.

## Run locally

The default local configuration uses SQLite at `database/database.sqlite` and database-backed queues and cache. [Environment settings](.env.example)

### Prerequisites

- Git, Composer 2.2 or newer in the 2.x series, and PHP CLI. The project declares PHP `^8.2` and CI uses PHP 8.3. Enable BCMath and the PDO driver for your database (`pdo_sqlite` or `pdo_mysql`). From the checkout, run `composer check-platform-reqs --lock` to check PHP and extension compatibility. [PHP manifest](composer.json)
- Use Node.js 24.15 or newer in the 24.x series with npm. CI uses Node 24, and the locked frontend test dependencies require at least 24.15 on that line. [Node lockfile](package-lock.json) · [CI workflow](.github/workflows/laravel.yml)

### Install and build

```sh
git clone https://github.com/kasunvimarshana/AutoERP.git
cd AutoERP
php -r "file_exists('.env') || copy('.env.example', '.env');"
```

**Create `.env` before running Composer.** Its package discovery step boots Laravel and needs the local tenant host settings. Keep the SQLite defaults for a first run. For MySQL, set `DB_CONNECTION=mysql` and enter the host, port, database name, and credentials for an empty local development database. Setup runs migrations with `--force` against that connection.

```sh
composer setup
```

Setup installs PHP dependencies, ensures an application key, migrates the database, synchronizes platform permissions, and checks authentication readiness. It then installs JavaScript dependencies and builds the frontend. The seed step is separate. [Setup script](composer.json)

### Seed data and sign in

For a first local sign-in, set `AUTOERP_SEED_PLATFORM_OPERATOR=true` in `.env`. Set `AUTOERP_PLATFORM_ADMIN_EMAIL` to your email and `AUTOERP_PLATFORM_ADMIN_PASSWORD` to a unique local password. The default policy requires at least 12 characters, including uppercase and lowercase letters, a digit, and a symbol. If you only need the baseline data, leave the operator flag set to `false`. [Password policy](app/Modules/Auth/Security/PasswordPolicy.php)

```sh
php artisan db:seed
php artisan serve
```

Open the [local sign-in page](http://127.0.0.1:8000/login). Choose **Platform operator** and use the credentials you configured. After seeding, set the operator flag back to `false` and remove the bootstrap password from `.env` to prevent a later seed from resetting the account credentials. [Platform operator seeder](app/Modules/User/Database/Seeders/PlatformOperatorSeeder.php)

The baseline creates a draft tenant with the code `AUTOERP` by default and populates reference and business data. For **Tenant workspace** access, complete onboarding and activation in platform administration, then sign in with a provisioned tenant account. The local fallback lets you use the workspace on a loopback host. [Database seeder](database/seeders/DatabaseSeeder.php) · [Tenant seeder](app/Modules/Tenant/Database/Seeders/TenantSeeder.php)

### Work on the application

The server above uses the assets built during setup. For live frontend updates on native Windows, keep the server running and start `npm run dev` in a second terminal. For workflows that dispatch background jobs, run `php artisan queue:listen --tries=1 --timeout=0` in another terminal. Open the Laravel URL to use the app.

On systems with PHP PCNTL, stop any individually started processes and run `composer dev` to start Laravel, the queue listener, Pail log streaming, and Vite together. [Composer scripts](composer.json) · [Laravel Pail requirements](https://laravel.com/docs/12.x/logging#tailing-log-messages-using-pail)

## Find the code

| Working on | Start here |
| --- | --- |
| Request routing | The [web routes](routes/web.php) serve the [Blade entry view](resources/views/welcome.blade.php). Module service providers register their API routes. See the [provider list](bootstrap/providers.php) and [rental API routes](app/Modules/VehicleRental/Routes/api.php). |
| Frontend | Start with the [SPA entry point](resources/js/app.tsx) and [React router](resources/js/app/router.tsx). Feature screens and API clients live in the [frontend modules](resources/js/modules/). |
| Fleet and workshop operations | VehicleRental owns agreements, handovers, replacements, and running charts. VehicleService owns workshop jobs. See the [rental module](app/Modules/VehicleRental/), [service module](app/Modules/VehicleService/), and [rental user guide](docs/user-guides/vehicle_rental_user_guide.md). |
| Stock and commercial documents | Purchase and Selling handle buying and sales. Inventory owns stock movements, Invoice owns billing documents, Payment handles receipts and disbursements, and Finance owns journals. Browse the [backend modules](app/Modules/) and [financial architecture](docs/architecture/financial-integrity-foundation.md). |
| Staffing and payroll | Hr manages employees, shifts, and attendance. Payroll manages salary structures, pay runs, and payslips. See [Hr](app/Modules/Hr/) and [Payroll](app/Modules/Payroll/). |
| Reports and exports | Reporting contains the shared HTML, PDF, and spreadsheet exporters. Printable layouts live in the [report views](resources/views/reports/). See the [exporters](app/Modules/Reporting/Exporters/). |
| Identity and tenancy | Platform operators administer tenants. Tenant users work within a workspace and its organization units. The two sign-in paths use separate sessions. See the [auth routes](app/Modules/Auth/Routes/api.php) and [tenant module](app/Modules/Tenant/). |
| Schema and tests | Find infrastructure migrations in [database/migrations](database/migrations/) and domain migrations under each module’s `Database/Migrations` directory where present. PHP tests live [under tests](tests/) and alongside modules. Frontend tests are colocated with the application code. |

For a versioned edit, send the record’s current `row_version` as `expected_version`. If a concurrent edit causes a conflict, reload the record before reapplying the change. Use linked adjustments or reversals to correct posted financial records. For accounting periods and historical reports, use the document’s business date. The server records `created_at` for the audit trail. [Engineering rules](AGENTS.md) · [Business dates and backdating](docs/architecture/dual-timestamp-and-backdated-crud-architecture.md)

For money calculations, use the shared BCMath service and the currency’s decimal precision when rounding settlement amounts. [DecimalMath](app/Modules/Core/Services/DecimalMath.php) · [Currency precision guide](docs/CURRENCY_PRECISION_ARCHITECTURE.md)

## Verify a change

Run commands from the repository root. The manually triggered CI workflow defines the backend and frontend jobs. [CI workflow](.github/workflows/laravel.yml)

| Check | Command |
| --- | --- |
| Backend unit, feature, and module suites (SQLite in memory) | `composer test` |
| One backend test, such as baseline seeding | `php artisan test --filter DatabaseSeederSmokeTest` |
| Same PHP suites on a disposable MySQL database | `composer test:mysql` |
| PHP formatting | `php vendor/bin/pint --test` |
| Frontend types and lint | `npm run typecheck` and `npm run lint` |
| Frontend tests and production build | `npm test` and `npm run build` |
| Dependency audits | `composer security:audit` and `npm run security:audit` |

**MySQL test setup.** Create a disposable database with a name ending in `_test`, such as `autoerp_test`. In the test process environment, set `DB_CONNECTION=mysql`, `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`. Set `DB_PORT` if needed and leave `DB_URL` empty. The test bootstrap checks the target before Laravel loads `.env`. CI uses MySQL 8.4. [MySQL bootstrap](tests/bootstrap/mysql.php) · [PHPUnit configuration](phpunit.mysql.xml)

## Troubleshooting

| Symptom | What to check |
| --- | --- |
| Setup reports “could not find driver” | Run `php --ini` to locate the CLI configuration. Enable the PDO driver selected by `DB_CONNECTION` and rerun setup. |
| Authentication readiness fails | Run `composer runtime:check` to clear cached configuration and see which check failed. Verify the database connection, migrations, cache store, and application key named in the output. |
| Login opens but credentials fail | Check the sign-in mode. Platform access needs a seeded or invited operator. Tenant access needs an active workspace and tenant credentials. |
| Laravel reports a missing Vite manifest | Run `npm run build` for compiled assets or keep `npm run dev` running during frontend work. |

To find a module endpoint or an administrative command, use `php artisan route:list --path=api/v1` or `php artisan list`. Inspect a command’s arguments with `php artisan help` followed by its name.

## Contributing

Read recent change records before starting work, make the change in the module that owns it, and run the relevant checks. Append a dated record of the change and its verification. [Change history](docs/changes/) · [Project rules](DURABLE_RULES.md) · [Documentation index](docs/README.md)

## Licensing

The project’s copyright notice describes AutoERP as proprietary and reserves all rights. The Composer package metadata lists MIT. Contact the maintainer to confirm the applicable terms for reuse or distribution. [Composer manifest](composer.json) · [Maintainer email](mailto:kasunvmail@gmail.com)
