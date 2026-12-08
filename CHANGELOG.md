# Changelog

All notable changes to Stonewright are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and the project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

The public changelog keeps the five latest releases inline. Older public betas
remain available in their immutable versioned release notes. Pre-beta
development builds were never stable releases.

## [Unreleased]

## [1.0.0-beta.20] - 2026-12-09

### Fixed

- The default MCP server of the WordPress MCP Adapter is no longer created
  without its three tools. Where another plugin loads MCP Adapter 0.7 or newer,
  and on WordPress 6.7 and 6.8, every REST request wrote three "ability does not
  exist" lines to the PHP error log. The server is now created only when its
  tools can be registered, a server never lists an ability that is not
  registered, and nothing is logged per request.
- Stonewright's MCP servers keep their tools when another plugin builds the REST
  API while abilities are still being registered.
- An MCP adapter that Stonewright cannot use is written to the log once per
  cause, not on every request.
- While another plugin's MCP adapter is in use, Stonewright no longer reads the
  list of installed plugins on every REST request and every admin page.
- The warning about a disabled sandbox file is shown to administrators only,
  and its text can be translated.
- The warnings about a second installed copy and about the rescue helper are no
  longer folded into "Other WordPress notices" on Stonewright pages.
- A `wp plugin` or `wp theme` command run with WP-CLI 3.0 within a minute of
  Stonewright's first activation now does its work. WP-CLI 3.0 runs these
  commands as admin requests, and Stonewright's one-time redirect to the
  Overview ended them early, with exit status 0. WP-CLI commands are no longer
  redirected.

### Changed

- Troubleshoot shows the plugin and the version of the MCP adapter in use, says
  when that version is outside the range Stonewright is tested with, and lists
  tools a server had to leave out.
- Stonewright's warnings in wp-admin are shown on Stonewright's own pages
  only, no longer on the Plugins screen, the Dashboard or other screens. The
  Stonewright menu entry shows a count while a warning is waiting for you, so a
  problem is still noticed from any screen. The warnings shown while Stonewright
  cannot run (the PHP or WordPress requirements are not met, or a second copy
  is active) appear on the Plugins screen, where the plugin is listed. The
  rescue safe mode banner stays on every admin screen.

### Security

- Stonewright abilities now require the Stonewright MCP capability (`edit_posts`
  by default, set with the `stonewright_mcp_required_capability` filter) on
  every way they can be run by name, not only on Stonewright's own MCP servers.
  wp-admin, WP-CLI, cron and the plugin's own `/stonewright/v1` routes are
  unaffected.
- Companion: update the shipped dependencies that `npm audit` flagged
  (cross-spawn 7.1.2, hono 4.13.24, @hono/node-server 2.1.11; the advisory ids
  are in the companion changelog). The tool contracts and token budgets are
  unchanged.

## [1.0.0-beta.19.2] - 2026-11-20

### Fixed

- Setting display conditions on a popup, product or product-archive template
  (`stonewright-theme-builder-set-conditions`, and
  `stonewright-theme-builder-apply-template` on such a template) no longer
  breaks the other Theme Builder templates. The call removed Elementor Pro's
  cached list of display rules for every template, so headers, footers,
  singles, archives and popups stopped applying on the front end while their
  rules still looked right in the Elementor editor. Two calls at the same time
  could also drop each other's entries. Now:
  - with Elementor Pro or ProElements active, the call stores the rules and
    lets Elementor Pro rebuild its list from every template's stored rules, as
    its own editor does;
  - calls take turns, and a call that does not get its turn within two seconds
    stores no display rules and answers
    `stonewright_theme_builder_conditions_busy`;
  - without Elementor Pro, only that template's entry changes, a 404 template
    is listed under `single` (as Elementor Pro does), and a template type
    Stonewright does not know is refused before its rules are stored
    (`stonewright_theme_builder_location_unknown`).

  A site that was affected is repaired by saving any template's conditions in
  the Elementor editor, or by running `wp elementor-pro theme-builder
  clear-conditions`: both rebuild the list from the stored rules.

## [1.0.0-beta.19.1] - 2026-11-19

### Fixed

- List and call every tool when another active plugin loads a newer
  `wordpress/mcp-adapter` (0.7 or later; Gravity Forms bundles 0.7.1, for
  example). From 0.7 the adapter hands its JSON-RPC answer to the REST layer as
  an object, and the `tools/list` pagination and the tool schema repair only
  read arrays. As a result:
  - a large `full` surface went out as one page over the companion's 1 MiB read
    cap, so the companion registered no WordPress tools
    (`tools_list_response_truncated`);
  - empty schemas reached clients as `[]`. A client that compiles tool output
    schemas as JSON Schema 2020-12, where `items: []` is not a schema, refused
    to call `stonewright-task-start`, `stonewright-context-bootstrap` and every
    other tool whose output schema holds a permissive list.

  Both now read arrays and objects. Objects stay objects, so an empty schema
  still encodes as `{}`, and a cursor names the same tools either way.
- Companion: connect on a `stonewright-reconnect` that brings the first site
  prompts after the AI client connected (the site was unreachable when the
  companion started). The MCP SDK sets up its prompt handlers on the first
  registered prompt and refuses to add the `prompts` capability once a transport
  is connected, so the reconnect answered `Cannot register capabilities after
  connecting to transport` and the status stayed `connected: false`, although the
  WordPress tools it had just registered worked. The companion now sets up the
  prompt handlers before any client connects.

## [1.0.0-beta.19] - 2026-11-06

### Added

- `stonewright/theme-file-patch`, and the `theme-file` provider of
  `stonewright-custom-code-provider`, take `mode: replace_string` with an
  `old_string` that occurs exactly once in the file. That text is replaced
  byte for byte, so a change inside one line no longer needs markers.
  - A missing, empty or repeated `old_string` is refused
    (`stonewright_theme_file_old_string_missing`, `_required`, or `_ambiguous`
    with `matches`). Overlapping occurrences count as repeats.
  - `old_string` is never written to the audit log.
- `placement: exact` makes the other patch modes write the content byte for
  byte. Nothing is added after the marker or before `end_marker`, trailing
  spaces are kept, and line endings stay as sent. As a result:
  - an edit inside one line works with `replace_between_markers`;
  - sending the current block back reports no change and needs no approval;
  - the approval page shows only the lines that change, instead of every
    following line shifted.

  `placement: block`, the default, keeps the bytes it produced before, so
  proposals and grants already issued stay valid.
- `stonewright-acf-field-group-get` returns the post IDs of the group and of its
  fields (`group.ID`, `fields[].ID`), whether ACF also keeps the group in a JSON
  file or in PHP code (`group.local`), and the other posts that hold the same key
  (`group.duplicate_post_ids`). `include_settings: true` returns the full group
  array and the full field arrays (`parent`, `sub_fields`, `layouts` and every
  setting), capped at 200 fields or 256 KiB; above the cap the answer is
  `truncated: true` with the compact fields and `field_keys`, and `field_key`
  returns one field in full.
- `stonewright-acf-field-group-save` answers with `post_id`, `created`,
  `fields_created`, `fields_removed`, `created_post_ids`, `duplicate_post_ids`
  and `local`, and the contract mirror it keeps stores the payload with the
  resolved post IDs.

### Changed

- Removing fields from an ACF field group needs `allow_field_removal: true` on
  `stonewright-acf-field-group-save`. ACF deletes a field the payload leaves out
  permanently, so such a save is refused with
  `stonewright_acf_fields_would_be_removed` (the field keys in the error) and
  nothing is written until the call allows it. The input and output schemas of
  `stonewright-acf-field-group-save` and the input schema of
  `stonewright-acf-field-group-get` changed; names, permission, backup, token,
  validation and audit gates are unchanged.

### Fixed

- The `theme-file-patch` schema described `replace_between_markers` as
  "inclusive", but both markers have always stayed in the file. The schema now
  says so and describes where block placement puts the content: a newline after
  `start_marker`, the content with one trailing newline, and another newline
  before `end_marker`.
- A theme-file write on a slow host is no longer rolled back, and its grant spent,
  for a check the host could not pass anyway. The health check after a write asks a
  check that passed before the write once more when it gets no answer; that one retry
  was skipped whenever a check that never passed (a wp-admin screen that times out on
  every request) had used up the time budget. Only the checks that can be judged count
  against it now, so a probe and its retries take at most 45 seconds instead of 30. A
  page that took longer than 5 seconds to answer before the write is a slow witness:
  its silence after the write is not held against the write, the evidence says so
  (`witness: slow` with `baseline_ms`), it is not asked a second time, and Check again
  no longer requires it; a failing answer still fails at once. The threshold is the
  filter `stonewright_rescue_probe_witness_ms` (1 to 30 seconds). The result of a write
  that was kept adds `verification_reason` and `warnings` for the checks that reached no
  verdict; a rolled back write adds `verification_reason`, `post_rollback_reason` and
  `attribution` (`attributed`, `unattributed` or `unknown`) to its error and its
  evidence. When a theme-file or `theme.json` write was rolled back and the lost check
  is still lost with the original file back (`unattributed`), the custom-code grant it
  ran under is given back once (`custom_code_grant_status` `reusable_once`): the same
  bytes can be applied once more with the same grant before it expires. Every other
  rollback spends the grant as before, and the repair hint no longer asks for a new
  grant when the same one still applies.
- Save an ACF field group by key as an update of the posts that already hold it.
  `stonewright-acf-field-group-save` handed the payload to ACF's importer as it
  came, and without the post ID of the group ACF inserted a second
  `acf-field-group` post with the same key and a second copy of every field, so
  the edit screen showed two metaboxes and a field name resolved to either
  field. The save now resolves the group and its fields by key, so IDs are
  optional; a payload ID that belongs to another group or field is refused
  (`stonewright_acf_group_id_mismatch`, `stonewright_acf_field_id_mismatch`), a
  key that two posts hold is refused until the call names one with `group.ID`
  (`stonewright_acf_group_key_ambiguous`), and a group registered in PHP is
  refused (`stonewright_acf_group_registered_in_code`), as is a group or a
  payload whose fields nest more than 11 levels deep
  (`stonewright_acf_group_too_deep`), where the save could not see which fields
  ACF would delete. A group that exists only in local JSON is created, and the
  answer says so (`local`).
- Record every post an ACF field group save inserts in the change ledger. The
  ledger compared ACF's answer before and after the import, which names one post
  per key, so a duplicate group and its fields had no created row and a rollback
  could not remove them. The save now listens to `wp_insert_post` during the
  import and records each group or field post it inserts.

## [1.0.0-beta.18.1] - 2026-11-06

### Fixed

- The companion sends `MCP-Protocol-Version` with the negotiated protocol
  version on every request after `initialize`, as MCP 2025-06-18 requires. On a
  site where another active plugin ships a newer `wordpress/mcp-adapter` (0.7
  or later, for example the copy in Gravity Forms 3.2.2), Jetpack Autoloader
  serves the Stonewright route with that copy, which refuses
  `notifications/initialized` without the header: the companion connected with
  no WordPress tools and reported `WordPress MCP HTTP 400 during initialize`.
- When the site answers HTTP 404 to a request that carried an `Mcp-Session-Id`
  (the session ended, for example after 24 hours without use or when one
  account holds more than 32 sessions), the companion opens a new session and
  sends that request once more, as the MCP Streamable HTTP transport requires.
  A WordPress `rest_no_route` 404 is not treated as an ended session, and a
  request is never sent a third time.
- The companion accepts the protocol version the site chooses at `initialize`
  when it speaks it (2025-06-18, 2025-11-25 or 2025-03-26) and otherwise stops
  with `protocol_version_unsupported` and an update hint.
- A plugin route that answers `initialize` but refuses the rest of the
  handshake is reported as `plugin_handshake_rejected` by
  `stonewright-wordpress-mcp-status` and `stonewright-connect-doctor`, with a
  next action that points to Stonewright > Troubleshoot > MCP runtime. It was
  reported as `plugin_unavailable`, and the doctor advised installing the
  plugin.

## Older releases

- [1.0.0-beta.18](docs/releases/1.0.0-beta.18.md)
- [1.0.0-beta.17.2](docs/releases/1.0.0-beta.17.2.md)
- [1.0.0-beta.17.1](docs/releases/1.0.0-beta.17.1.md)
- [1.0.0-beta.17](docs/releases/1.0.0-beta.17.md)
- [1.0.0-beta.16.2](docs/releases/1.0.0-beta.16.2.md)
- [1.0.0-beta.16.1](docs/releases/1.0.0-beta.16.1.md)
- [1.0.0-beta.16](docs/releases/1.0.0-beta.16.md)
- [1.0.0-beta.15](docs/releases/1.0.0-beta.15.md)
- [1.0.0-beta.14](docs/releases/1.0.0-beta.14.md)
- [1.0.0-beta.13.3](docs/releases/1.0.0-beta.13.3.md)
- [1.0.0-beta.13.2](docs/releases/1.0.0-beta.13.2.md)
- [1.0.0-beta.13.1](docs/releases/1.0.0-beta.13.1.md)
- [1.0.0-beta.13](docs/releases/1.0.0-beta.13.md)
- [1.0.0-beta.12](docs/releases/1.0.0-beta.12.md)
- [1.0.0-beta.11.1](docs/releases/1.0.0-beta.11.1.md)
- [1.0.0-beta.11](docs/releases/1.0.0-beta.11.md)
- [1.0.0-beta.10](docs/releases/1.0.0-beta.10.md)
- [1.0.0-beta.9](docs/releases/1.0.0-beta.9.md)
- [1.0.0-beta.8](docs/releases/1.0.0-beta.8.md)
- [1.0.0-beta.7](docs/releases/1.0.0-beta.7.md)
- [1.0.0-beta.6](docs/releases/1.0.0-beta.6.md)
- [1.0.0-beta.5](docs/releases/1.0.0-beta.5.md)
- [1.0.0-beta.4](docs/releases/1.0.0-beta.4.md)
- [1.0.0-beta.3](docs/releases/1.0.0-beta.3.md)
- [1.0.0-beta.2](docs/releases/1.0.0-beta.2.md)
- [1.0.0-beta.1](docs/releases/1.0.0-beta.1.md)

### 1.0.0-beta.3 — 2026-07-31

### Added

- Add `stonewright/elementor-post-write-verify`, a bounded post-write closure
  ability that regenerates one post's CSS, warms Elementor's public frontend
  renderer, asserts requested element IDs or hashed content markers, and keeps
  browser verification explicitly required.
- Return maximal V3-only safe roots for mixed Elementor V3/V4 documents and
  publish a complete schema-evidence, cache, readback, measurement, and
  screenshot verification guide.

### Changed

- Define local stdio consistently in Setup and public docs: the AI client starts
  the companion locally; Direct mode and local WP-CLI require it, while Remote
  Streamable HTTP connects directly to the plugin.
- Require a human-issued, exact-candidate one-time grant for Customizer CSS as
  well as theme-file code writes. Dry-runs now return the approval URL, path,
  byte counts, summary, and an explicit stop signal.
- Block custom-code writes in pluginless Direct mode, which has no authenticated
  wp-admin approval boundary.
- Tell agents never to open or submit the code-approval page unless the user
  explicitly asks them to perform that approval step.
- Serialize Elementor writes per post, make the native write-closure rule
  immutable in Plugin and Direct modes, and require one reviewed dry-run/apply
  batch followed by frontend and browser verification.
- Keep Direct mode first-class: local Elementor writes invalidate target-post
  element/CSS metadata and report browser verification as required; remote
  Direct reports unavailable PHP cache/render checks as `not_checked`.

### Fixed

- Invalidate Elementor's official document cache, post-scoped CSS state,
  WordPress post cache, and atomic styles only after verified readback, and
  repeat invalidation after a successful snapshot restore.
- Remove the site-wide CSS-clear fallback from single-document writes.
- Accept documented batch-operation aliases while returning exact repair
  guidance instead of encouraging guessed Elementor controls.
- Clarify escaped-layout PHP parsing and refuse ambiguous heredoc, nowdoc,
  script, style, and interpolation candidates instead of corrupting snippets.

### 1.0.0-beta.2 — 2026-07-30

### Added

- A maintained `DESIGN.md` system and page-by-page admin surface checklist for
  the supported light interface.

### Changed

- The Dashboard uses one compact summary band and balanced evidence panels
  instead of a wall of oversized metric cards.
- Setup, Sandbox, Audit, Abilities, Design Studio, Visual Workspace, Blueprints,
  Memory, and Skills now share tighter typography, spacing, focus, status,
  border, and contrast contracts.

### Fixed

- Make an explicit **Check latest companion** action bypass the 12-hour release
  cache and browser caches, while retaining the cache for automatic background
  checks.
- Preserve every top-level field required by an ability output schema when
  `stonewright_fields` projects a smaller response. Compact `task-start`
  responses can no longer lose required handshake fields.
- Center the complete Domain Lock control group, keep Sandbox file-type badges
  readable, remove inline click handling from category actions, and correct
  low-contrast setup code blocks and focus rings.

### 1.0.0-beta.1 — 2026-07-30

### Added

- Native WooCommerce catalog abilities for status, product and variation
  reads/writes, catalog terms, global attributes, safe deletes, and bounded
  catalog audits. Plugin mode now exposes 346 abilities; Direct mode remains
  read-only for WooCommerce.
- Runtime discovery for common builders, themes, block libraries, forms, field
  plugins, add-ons, dynamic-data plugins, code tools, and SEO suites. Detected
  integrations without typed adapters are reported as discovery-only.
- Public-repository hygiene checks for private project identifiers in source,
  staged release archives, and optionally commit history.
- A credential-free paste-to-agent prompt, Plugin/Direct badges in the Prompt
  Library, and an in-product update guide for the plugin and companion.
- A release-aware companion check in Setup with trusted package/checksum links
  and a credential-free update prompt for the AI client.
- Persistent-data lifecycle contracts proving that fresh installs start with
  no user memory, user-created skills, or audit events.

### Changed

- WordPress release archives now come from a clean production Composer install.
  The Jetpack Autoloader is a production dependency, its package loader is the
  primary bootstrap, and every manifest path is verified before publication.
- WooCommerce catalog writes use native WooCommerce objects and allowlisted
  setters, preview by default, enforce permissions and production
  confirmations, record audit entries, and verify readback.
- Storefront guidance routes Elementor through live Woo widget schemas and
  Gutenberg/FSE through registered `woocommerce/*` block schemas.
- Direct mode remains first-class: it accepts the canonical `appPassword`
  sites key plus the legacy key, writes private state with restrictive file
  permissions, prints a secret-free client configuration, starts with
  `stonewright-task-start`, and no longer labels local memory as plugin-only.
- Setup diagnostics never return a supplied password or authorization value;
  copyable environment blocks use private placeholders.
- Plugin and Direct memory/skill writes reject high-confidence credential
  material. Direct audit errors redact authorization headers, tokens, and
  Application Passwords before persistence.
- Updates preserve existing plugin memory, user skills, audit history, admin
  settings, and Direct state under `~/.stonewright/`.
- The native rule registry, bounded memory generalization, response field
  projection, Elementor `knownHash` reads, and conservative escaped-layout
  decoding are part of the first supported beta baseline.
- Eight site-independent operating rules now cover Elementor transaction
  discipline, responsive semantic widgets, verified content models, source
  asset integrity, non-reentrant queries, temporary-code lifecycle, dynamic
  architecture preservation, and rendered proof in both Plugin and Direct
  modes.
- Audit incidents use a single responsive page with readable causes, contained
  payloads, and copy controls. Legacy Sandbox audit links point to that page.

### Fixed

- Prevent activation fatals when WooCommerce and Stonewright share Jetpack
  Autoloader by keeping root dev autoload metadata out of Jetpack's optimized
  classmap and eliminating development-only paths from release archives.
- Release checks now test WooCommerce co-activation and reject archives with
  missing Composer-manifest targets, including after release-only exclusions
  are applied.
- The WooCommerce compatibility gate now installs the extracted release archive
  rather than the source tree.
- Preserve every packaged generic skill during fresh-install seeding without
  weakening the credential guard for user-created skills.
- Keep Sandbox primary-action labels readable and expose a working copy action
  for one-time custom-code approval tokens.
- Publish the supported public beta as GitHub's latest release so repository
  release links and the native update checker can discover it.
