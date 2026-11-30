# README audit and developer onboarding

- **Author:** Kasun Vimarshana
- **Email:** <kasunvmail@gmail.com>
- **Phone:** +94713525253

## Context and objectives

The previous README buried installation after a long architecture overview. Several instructions failed on a fresh clone, and the test badges presented historical totals as current results. This review used source revision `fa3417a1c`, the dependency lockfiles, runtime configuration, module routes and seeders, and a disposable local checkout.

| Finding | Resolution |
| --- | --- |
| `composer setup` invokes package discovery before its own environment-copy step. In a fresh clone this stopped with `TENANT_CENTRAL_HOSTS must contain at least one trusted platform host in production.` | Create the local environment before Composer runs and identify the database that setup will migrate. Use SQLite as the default and describe MySQL as an option. |
| The quick start stopped before seeding, left the first login unexplained, and described the default tenant as ready for use. | Document the optional operator bootstrap, password policy, sign-in mode, and draft tenant onboarding. Verify the operator can sign in after the bootstrap password is removed from the environment. |
| Node 20 was listed as sufficient. The locked test dependencies have stricter engine requirements. Native Windows also lacks the PCNTL extension used by Pail in `composer dev`. | Recommend a compatible Node 24 release matching the CI major version. Give native Windows users separate server, Vite, and queue commands. |
| The architecture diagram included React Query and placed separately registered services under Core. The text presented auth readiness as a Passport key check and described isolation guarantees, tax rates, and two-decimal settlement as universal. | Use module and route links for ownership, document the checks performed by authentication readiness, and point financial calculations to the currency precision and business-date guides. |
| The page duplicated command signatures, governance rules, migration counts, report catalogs, and test totals. It used machine-specific links and included a database reset among routine maintenance commands. | Link to tracked source, task guides, and engineering rules. Give executable checks, including the disposable MySQL test requirements, and keep the local setup non-destructive. |
| The proprietary notice conflicts with the MIT value in the Composer manifest. | Preserve both facts and refer licensing questions to the maintainer. |

The structure follows GitHub’s guidance on getting started and using repository-relative links. The process instructions also account for Laravel’s documented Pail requirements. [GitHub README guidance](https://docs.github.com/en/repositories/managing-your-repositorys-settings-and-features/customizing-your-repository/about-readmes) · [Laravel logging](https://laravel.com/docs/12.x/logging#tailing-log-messages-using-pail)

## Files changed

| File | Change |
| --- | --- |
| [README.md](../../README.md) | Reorganized the root guide around setup, sign-in, code navigation, testing, and troubleshooting. |
| [Change record](2026-11-30-readme-developer-onboarding.md) | Recorded the discrepancies, source review, and verification results. |

## Verification

The local rehearsal used PHP 8.2.12, Composer 2.9.7, Node 24.22.3, npm 12.0.0, and SQLite on Windows. The default application database and credentials in the developer’s checkout were left in place.

| Check | Observed result |
| --- | --- |
| `composer check-platform-reqs --lock` | All listed platform requirements reported `success`. |
| Environment copy followed by `composer setup` in the disposable checkout | Exited 0. Output included `Auth readiness passed.` and `built in 3.13s`. |
| `php artisan db:seed` and `php artisan serve` | Seeding passed with a policy-compliant operator password. The login page and its compiled JavaScript each returned HTTP 200. The platform login endpoint returned HTTP 200 with the operator profile. |
| `composer runtime:check` and `npm run dev` | `Auth readiness passed.` The Vite development client returned HTTP 200. |
| `php artisan test --filter 'DatabaseSeederSmokeTest\|PlatformOperatorSeederConfigurationTest\|DecimalMathTest\|ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest' --compact` | `21 passed (104 assertions)`. |
| `php artisan test --filter DatabaseSeederSmokeTest --compact` in the disposable checkout | `1 passed (13 assertions)`. |
| `npm test -- resources/js/modules/auth/platformHost.test.ts` | `Test Files 1 passed (1)`, `Tests 4 passed (4)`. |
| README reference checks against tracked paths, manifests, Artisan registration, and configuration | 37 distinct repository links matched tracked casing, 12 Composer/npm scripts resolved, 7 Artisan commands were registered, and 10 environment variable references matched their definitions. |
| `npx markdownlint-cli2 --no-globs README.md docs/changes/2026-11-30-readme-developer-onboarding.md` | `Linting: 2 files` and `Summary: 0 issues in 0 files`. |
| `git diff --check` and whitespace check on the new record | No diagnostics. |

## Maintainer

Kasun Vimarshana, Lead Architect & Developer · +94713525253 · [Email](mailto:kasunvmail@gmail.com) · [AutoERP repository](https://github.com/kasunvimarshana/AutoERP)
