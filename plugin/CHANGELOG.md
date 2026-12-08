# Changelog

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
- `CrashRecovery::admin_notice()` needs `manage_options` and its text is
  translatable.
- The second-copy and rescue-helper notices carry the `stonewright-notice`
  class, so the page shell keeps them in place on Stonewright pages.
- A `wp plugin` or `wp theme` command run with WP-CLI 3.0 within a minute of
  Stonewright's first activation now does its work. WP-CLI 3.0 runs these
  commands as admin requests, and Stonewright's one-time redirect to the
  Overview ended them early, with exit status 0. WP-CLI commands are no longer
  redirected.

### Changed

- Troubleshoot shows the plugin and the version of the MCP adapter in use, says
  when that version is outside the range Stonewright is tested with, and lists
  tools a server had to leave out.
- Every admin notice Stonewright prints (`AdminBootstrap`, `CrashRecovery`,
  `DuplicateCopies`, `KeyRecoveryNotice`, `McpRuntimeNotice`,
  `PluginRegistration`, `RescueInstaller`, `VendorGuard`) now checks the new
  `Admin\AdminScreens::is_stonewright_screen()` first. It matches the screen
  ids of the Stonewright menu, read from the registered sub-menu so a
  translated menu title is followed, and nothing else. `McpRuntimeNotice` loses
  its `WIDE_SCREENS` list (Plugins and Dashboard). The notices printed while
  Stonewright cannot run (`Requirements::render_notice()` and the notice of a
  second active copy in `stonewright.php`) check for the Plugins screen
  (`plugins`, `plugins-network`) directly and no longer print on the
  Dashboard. The rescue helper's safe mode banner is unchanged. The rescue
  helper notice is no longer hooked on `network_admin_notices`.
- `MenuOrder::apply()` appends a count to the top-level Stonewright entry: the
  new `Admin\AdminWarnings::count()` is the number of notices the current user
  would see on a Stonewright screen (production mode, sandbox crash, second
  installed copy, OAuth keys, blocked MCP route, domain mismatch, rescue
  helper). Each notice has a predicate the count shares with it
  (`AdminBootstrap::production_mode_mismatch()`,
  `CrashRecovery::crashed_files()`, `DuplicateCopies::has_duplicates()`,
  `AuthorizationLifecycle::keys_missing()`,
  `McpRuntimeNotice::is_active_for_current_user()`,
  `PluginRegistration::domain_mismatch_active()`,
  `RescueInstaller::has_notice()`). Nothing is counted while the sidebar entry
  is hidden, and the title passed to `add_menu_page()` is unchanged.

### Security

- `RegisteredAbility::has_permission()` (and `check_permissions()`, which calls
  it) now refuses a user who lacks the Stonewright MCP capability
  (`Permissions::can_use_mcp_transport()`: `edit_posts` by default, set with the
  `stonewright_mcp_required_capability` filter) with the 403
  `stonewright_mcp_capability_required` error, before the input is normalised or
  validated and before the ability's own permission callback runs. Only the
  runtimes that run an ability by name reach these methods, so every such path
  now needs the capability, not only Stonewright's own MCP servers. wp-admin,
  WP-CLI, cron and the plugin's own `/stonewright/v1` routes call the ability
  object directly and are unaffected.

## [1.0.0-beta.19.2] - 2026-11-20

### Fixed

- `ThemeBuilder\TemplateStore::set_conditions()` no longer deletes the
  `elementor_pro_theme_builder_conditions` option. For a template type it did
  not map to a location (popup, product, product-archive), it deleted the whole
  option, so Elementor Pro found no template for any location and every Theme
  Builder template stopped applying on the front end. The read-modify-write was
  also unserialised, so parallel calls could drop each other's entries. Now:
  - with Elementor Pro or ProElements loaded, the rules are stored and
    Elementor Pro's own `Conditions_Cache::regenerate()` rebuilds the option
    from every template's stored rules, as its editor save does; a failing
    rebuild answers `stonewright_theme_builder_cache_rebuild_failed` and leaves
    the option alone;
  - the call runs under an option lock (`theme_builder_conditions`, 30 s, waits
    up to 2 s); without the lock nothing is stored and the answer is
    `stonewright_theme_builder_conditions_busy`;
  - without Elementor Pro only this template's entry changes, other entries and
    the option's autoload setting are kept, and an option value that is not a
    list is left as it is (`stonewright_theme_builder_cache_unreadable`);
  - `error-404` and `product` are listed under `single` and `product-archive`
    under `archive`, as Elementor Pro does; `popup` is listed under `popup`;
    `loop-item` is not listed, as Elementor Pro never lists it (an entry older
    versions wrote under `loop` is removed);
  - a type with no known location is refused before anything is written
    (`stonewright_theme_builder_location_unknown`); clearing rules never needs
    the location.

  `set_conditions()` now returns `true`, `false` (the stored rules differ from
  the request) or a `\WP_Error`; `SetConditions` adds `previous_conditions` to
  the error and `ApplyTemplate` adds `template_id` and `snapshot_id`. On a
  template it did not create, `ApplyTemplate` drops the retry hint and points
  to `stonewright/theme-builder-set-conditions` in `next_step`: the template is
  already saved, and running the call again would write it again (twice in
  `append` mode). A template it created is removed, as before. A site that was
  affected is repaired by saving any template's conditions in the Elementor
  editor, or by `wp elementor-pro theme-builder clear-conditions`.

## [1.0.0-beta.19.1] - 2026-11-19

### Fixed

- List and call every tool when another active plugin loads a newer
  `wordpress/mcp-adapter` (0.7 or later; Gravity Forms bundles 0.7.1, for
  example). From 0.7 the adapter hands its JSON-RPC answer to the REST layer as
  an object, and `Core\ToolsListPagination` and `Core\McpSchemaWire` only read
  arrays. As a result:
  - a large `full` surface went out as one page over the companion's 1 MiB read
    cap, so the companion registered no WordPress tools
    (`tools_list_response_truncated`);
  - empty schemas reached clients as `[]`. A client that compiles tool output
    schemas as JSON Schema 2020-12, where `items: []` is not a schema, refused
    to call `stonewright-task-start`, `stonewright-context-bootstrap` and every
    other tool whose output schema holds a permissive list.

  Both now read arrays, plain objects and schema records. Objects stay objects,
  so an empty schema still encodes as `{}`, and a cursor names the same tools
  either way.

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

### Changed

- Align the plugin version with the companion. No other plugin change.

## Older releases

- [1.0.0-beta.18](../docs/releases/1.0.0-beta.18.md)
- [1.0.0-beta.17.2](../docs/releases/1.0.0-beta.17.2.md)
- [1.0.0-beta.17.1](../docs/releases/1.0.0-beta.17.1.md)
- [1.0.0-beta.17](../docs/releases/1.0.0-beta.17.md)
- [1.0.0-beta.16.2](../docs/releases/1.0.0-beta.16.2.md)
- [1.0.0-beta.16.1](../docs/releases/1.0.0-beta.16.1.md)
- [1.0.0-beta.16](../docs/releases/1.0.0-beta.16.md)
- [1.0.0-beta.15](../docs/releases/1.0.0-beta.15.md)
- [1.0.0-beta.14](../docs/releases/1.0.0-beta.14.md)
- [1.0.0-beta.13.3](../docs/releases/1.0.0-beta.13.3.md)
- [1.0.0-beta.13.2](../docs/releases/1.0.0-beta.13.2.md)
- [1.0.0-beta.13.1](../docs/releases/1.0.0-beta.13.1.md)
- [1.0.0-beta.13](../docs/releases/1.0.0-beta.13.md)
- [1.0.0-beta.12](../docs/releases/1.0.0-beta.12.md)
- [1.0.0-beta.11.1](../docs/releases/1.0.0-beta.11.1.md)
- [1.0.0-beta.11](../docs/releases/1.0.0-beta.11.md)
- [1.0.0-beta.10](../docs/releases/1.0.0-beta.10.md)
- [1.0.0-beta.9](../docs/releases/1.0.0-beta.9.md)
- [1.0.0-beta.8](../docs/releases/1.0.0-beta.8.md)
- [1.0.0-beta.7](../docs/releases/1.0.0-beta.7.md)
- [1.0.0-beta.6](../docs/releases/1.0.0-beta.6.md)
- [1.0.0-beta.5](../docs/releases/1.0.0-beta.5.md)
- [1.0.0-beta.4](../docs/releases/1.0.0-beta.4.md)
- [1.0.0-beta.3](../docs/releases/1.0.0-beta.3.md)
- [1.0.0-beta.2](../docs/releases/1.0.0-beta.2.md)
- [1.0.0-beta.1](../docs/releases/1.0.0-beta.1.md)

### 1.0.0-beta.3 — 2026-07-31

### Added

- Add `stonewright/elementor-post-write-verify` for post-scoped CSS
  regeneration, official frontend warming, bounded HTML assertions, and an
  explicit desktop/tablet/mobile browser recipe.
- Expose V3-safe subtree roots in mixed V3/V4 document health responses.

### Changed

- Clarify local stdio versus Remote Streamable HTTP throughout Setup and public
  installation guidance.
- Approval-gate Customizer CSS with the same native-gap dry-run, human-issued
  one-time grant, backup, exact-hash binding, readback, and audit contract used
  by theme-file code writes.
- Return an explicit human handoff (`approval_url`, target path, byte counts,
  summary, and `agent_must_stop`) and forbid agents from opening or submitting
  the approval page without an explicit user request.
- Enforce one per-post Elementor write lease across typed writers and require
  live schema evidence, consolidated mutation, post-write closure, and browser
  proof through the native rule registry.

### Fixed

- Invalidate the official Elementor document-cache key, post CSS, WordPress
  object cache, and atomic styles after verified writes and restored snapshots.
- Remove a global Elementor CSS-clear fallback from post-scoped regeneration.
- Return exact batch-mutation repair hints, guarded escaped-layout decoding,
  and stable receipts for the new post-write closure.

### 1.0.0-beta.2 — 2026-07-30

### Added

- A maintained light-mode design system and page-by-page admin release
  checklist.

### Changed

- Replace oversized Dashboard metric cards with a compact grouped overview.
- Align all wp-admin surfaces on the same typography, spacing, border, focus,
  badge, and status language.

### Fixed

- Force explicit companion release checks past stale WordPress and browser
  caches without disabling background caching.
- Keep required output-schema fields in projected responses, including the
  compact task-start handshake.
- Center Domain Lock controls, restore Sandbox file-type contrast, remove an
  inline category-action click handler, and correct setup code contrast and
  Visual Workspace focus outlines.

### 1.0.0-beta.1 — 2026-07-30

### Added

- Seventeen native WooCommerce abilities covering runtime status, products,
  variations, catalog terms, global attributes, orders, sales, and bounded
  catalog audits.
- Explicit runtime integration discovery for supported and discovery-only
  builders, themes, blocks, forms, field plugins, add-ons, dynamic-data
  plugins, code tools, and SEO suites.
- Shared native rules, bounded memory generalization, response projection,
  Elementor unchanged-hash reads, and guarded escaped-layout decoding.
- Credential-free agent setup, mode-aware Prompt Library entries, and a
  step-by-step plugin/companion update guide in wp-admin.
- A trusted latest-release companion check with version status, direct package
  and checksum links, and a credential-free agent update prompt.
- Fresh-install and upgrade lifecycle tests for memory, skills, and audit data.

### Changed

- WooCommerce catalog mutations now preview by default, use allowlisted native
  object APIs, enforce task context and permissions, require production
  confirmations where applicable, record audit entries, and verify readback.
- Production packages bootstrap through Jetpack's package-aware Composer
  loader and verify every generated manifest path.
- Persistent memory and skill writes reject high-confidence credential
  material. Existing user state and audit history remain intact on upgrade.
- Site-independent Elementor, content-model, asset, query, custom-code, dynamic
  architecture, and visual-proof rules apply from the immutable native
  registry instead of customer memory.
- Audit incidents render on one responsive page with readable error causes,
  contained payloads, and copy actions.

### Fixed

- Clean production dependency builds keep root dev autoload metadata out of
  Jetpack's optimized classmap and remove development-only paths that could
  make activation fail beside WooCommerce.
- Packaged generic skills seed through a release-scanned trusted path, while
  user-created skills cannot bypass credential guards by claiming built-in
  provenance.
- CI stages the plugin with the real release exclusions and rejects any
  resulting Jetpack manifest path that is absent from that staged package.
- The WooCommerce runtime gate boots the extracted release archive, Sandbox
  primary buttons keep readable text, and custom-code approval tokens have a
  functional copy control.
