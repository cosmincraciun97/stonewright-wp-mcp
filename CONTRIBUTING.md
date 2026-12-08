# Contributing

## Setup

```bash
git clone https://github.com/<you>/stonewright-wp-mcp.git
cd stonewright-wp-mcp/plugin && composer install
cd ../companion && npm install
```

## Branches

- `main` - stable
- `phase/<n>-<short-name>` - feature work
- `review/<short-name>` - review branch

## Tests

```bash
cd plugin && composer test
cd ../companion && npm test
```

PHPStan level 5, PHPCS WordPress-Extra, PHPUnit, and Vitest for companion.

## Commit style

Use conventional commits without scopes that leak automated authorship.

```text
feat(abilities): add stonewright/wp-cli-run
fix(elementor): backup post meta before write
docs(security): clarify confirmation token TTL
```

## Admin UI

Stonewright admin pages are built from the shared `sw-ui` components and the control-size tokens in
`plugin/assets/admin/sw-ui.css` (the token table is in `DESIGN.md`, "Control size"). Use the `Ui\Button` and
`Ui\FormField` helpers and the `sw-ui-toolbar` / `sw-ui-control-row` rows.

- A page stylesheet places controls and never sets the height, padding or line-height of a button or an input.
- The controls of a row share one height and one centre line; a button beside a field with a label above it lines up
  with the input.
- Keep the familiar UI: do not redesign, remove visible elements or rename things as a side effect of a sizing fix, and
  attach before and after screenshots to the pull request when the visible UI changes.

Before a pull request that touches admin UI, run both checks:

```bash
node scripts/check-admin-control-sizing.mjs
cd e2e && npx playwright test admin-layout.spec.ts
```

The first fails when a page stylesheet sizes a button or an input (the `docs` CI job runs it). The second is the
layout check: it needs a test site with the plugin active (`WP_BASE_URL`, `WP_USERNAME` and `WP_PASSWORD` as in
`e2e/README.md`) and measures every page of the admin menu at 1440, 782 and 390px, so a new page is covered without
editing the test.

## MCP adapter matrix

The unit-test bootstrap cannot express the order in which WordPress and the MCP adapter ask whether to create the
adapter's default server. `scripts/mcp-adapter-matrix.php` boots the plugin on a real WordPress (SQLite, PHP's built-in
server and wp-cli) beside another plugin's copy of each adapter release in `scripts/mcp-adapter-matrix/tags.json`, makes
one request per case (REST, admin page, front end, command line) and checks the MCP servers and the PHP error log. Run
it when you touch `McpDefaultServerGuard`, `McpServerComponents`, `ServerRegistration` or the adapter preflight:

```bash
php scripts/mcp-adapter-matrix.php --zip=stonewright-ci.zip --wp=7.1.2
php scripts/mcp-adapter-matrix.php --plugin-dir=<prepared plugin dir> --wp=6.8.3
```

It needs PHP 8.1+ with `pdo_sqlite` (pass `--php-d=extension=pdo_sqlite` when the CLI does not load it) and network
access for the first run, which downloads WordPress, the SQLite drop-in, wp-cli and the adapter archives into a cache
(`--cache`, `--offline` to forbid downloads). A run takes about one to two minutes per WordPress version once the
archives are cached. The `mcp-adapter-matrix` CI job runs it on WordPress 7.1.2 and 6.8.3. When a new adapter release is
tested, add its tag and commit to `tags.json` and update `TESTED_ADAPTER_VERSIONS` in
`McpAbilitiesCompatibilityPreflight`; a unit test checks that they agree.

## Pull requests

Each PR must:

- pass CI
- include or update tests
- update docs if behavior changes
- pass `node scripts/check-docs-freshness.mjs`
- pass `node scripts/check-admin-control-sizing.mjs` when it touches an admin stylesheet
