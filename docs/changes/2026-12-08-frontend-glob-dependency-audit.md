# Update the frontend glob dependency after the HR audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

The dependency audit found advisories affecting the `minimatch` version used by ESLint and TypeScript ESLint. `package.json` now requires at least 11.0.8 through the existing override. `package-lock.json` resolves 11.0.11 and updates its direct glob matcher dependency. [GitHub advisory GHSA-cf2h-pxjq-68xw](https://github.com/advisories/GHSA-cf2h-pxjq-68xw) · [GHSA-c859-jr93-m5j4](https://github.com/advisories/GHSA-c859-jr93-m5j4) · [GHSA-hqmv-qgp3-jx75](https://github.com/advisories/GHSA-hqmv-qgp3-jx75)

The refreshed npm lockfile audit reported zero vulnerabilities. The Composer lockfile audit also reported zero advisories. After installation, the tooling resolved `minimatch` 11.0.11. ESLint, the production Vite build, and 46 focused frontend tests passed.
