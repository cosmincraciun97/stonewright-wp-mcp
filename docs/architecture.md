# Architecture

Stonewright has two parts and two supported operating modes:

- `plugin/`: the WordPress source of truth for abilities, permissions, memory,
  skills, Design Spec validation, rendering, backups, and audit logs.
- `companion/`: a Node sidecar for stdio MCP, optional HTTP MCP transport,
  health checks, optional MCP proxying, tokenized WP-CLI, and first-class
  pluginless Direct mode.

Local stdio means the MCP client starts the companion on the user's computer
and communicates through the process's standard input/output streams. Direct
mode lives inside that companion. Remote Streamable HTTP bypasses the companion
and connects straight to the WordPress plugin over HTTPS.

At a glance, Stonewright stacks five layers:

```text
AI client
   ↕
Connection (stdio / HTTP)
   ↕
Stonewright safety + orchestration
   ↕
Native providers (Elementor, WordPress, WooCommerce, third-party)
   ↕
Verification · Audit · Restore
```

The diagram below expands each layer for plugin mode, Direct mode, and optional
browser-assisted verification.

```mermaid
flowchart TD
    Client["MCP client"]
    Browser["Optional user-approved browser provider"]

    subgraph Local["Local stdio and connection state"]
        ClientConfig["Transactional per-client MCP adapters"]
        Registry["Schema-v2 site registry<br/>alias, environment, mode, Step 1 expectations"]
        Credentials["OS credential store or explicit env reference"]
        Companion["Stonewright companion"]
        CompanionProfile["Companion profile<br/>bootstrap, essential-static, essential, low-tools, inspect, discover-execute, full"]
        Direct["Pluginless Direct adapters"]
        DirectState["Private per-site ~/.stonewright state<br/>memory, user skills, redacted audit, incidents"]
        DirectIncidents["Direct incident lifecycle"]
        DirectReceipt["Correlated verifier receipt<br/>or guidance-only"]
    end

    subgraph PluginMode["Plugin mode"]
        Auth["OAuth grant or Application Password"]
        Step1["Step 1 controls<br/>enabled, mode, surface, Elementor V4"]
        Surface["Plugin surface gate<br/>bootstrap, essential, full"]
        Session["Per-session task profile"]
        Revision["surface_revision<br/>tools/list_changed"]
        Plugin["Ability kernel"]
        Code["Typed custom-code providers"]
        Approval["Dry run, human grant, confirmation, snapshot, readback"]
        Elementor["Elementor V3, V4, and kit schema router"]
        Closure["Lease, snapshot, validation, write, readback, rollback, visual QA"]
        Audit["Coalesced audit and actor attribution"]
        Incidents["Incident lifecycle"]
        RepairReceipt["Verified repair receipt"]
        Learning["Promoted or stale learning"]
        PluginState["WordPress database<br/>memory, user skills, audit"]
    end

    WordPress["WordPress runtime<br/>REST, Gutenberg/FSE, content, WooCommerce"]
    Builtins["Packaged generic skills and native rules"]

    Client -->|"local stdio"| Companion
    Client -->|"remote Streamable HTTP"| Auth
    Client --> ClientConfig
    ClientConfig --> Registry --> Credentials
    Registry --> Companion --> CompanionProfile
    CompanionProfile -->|"Plugin mode"| Auth
    CompanionProfile -->|"Direct mode"| Direct
    Direct --> WordPress
    Direct --> DirectIncidents --> DirectReceipt --> DirectState
    Auth --> Plugin
    Step1 --> Surface --> Session --> Plugin
    Step1 --> Revision -. "re-list or restart" .-> Client
    Plugin --> WordPress
    Plugin --> Code --> Approval --> WordPress
    Plugin --> Elementor --> Closure --> WordPress
    Plugin --> Audit --> Incidents --> RepairReceipt --> Learning --> PluginState
    Builtins --> Plugin
    Builtins --> Direct
    Client -. "provider choice and separate scan/install consent" .-> Browser
    Browser -. "rendered verification or approved dashboard action" .-> WordPress
```

The registry enforces one alias per site and one `(canonical URL, environment)`
record. Client configs contain the alias, never the Application Password. At
startup the companion resolves only the bound alias, then loads that record's
credential. The explicit alias is authoritative: URL, username, and password
from that record replace inherited `STONEWRIGHT_WP_*` values before mode
resolution and plugin probing. If secret resolution fails, startup clears the
selected password and fails closed instead of pairing one site's URL with
another site's credential.

Legacy v1 registries may contain several aliases for one endpoint. Secure
migration collapses each duplicate group before schema v2 is written, retaining
the configured default alias for that group or its first stable alias. `connect
repair --mode` reuses the selected alias's credential while updating its mode,
fallback policy, plugin expectation, and client binding. Add, repair, and remove
operations snapshot client configuration;
if registry persistence fails, the exact previous file and newly written
credential state are restored. `connect verify --client` reads the saved entry,
spawns it through MCP stdio, lists tools, calls `stonewright-task-start` and
status, and stores a version/tool-surface receipt. Structural config validation
is reported separately and is never presented as live runtime proof. Codex
configuration updates parse the full TOML document before mutation and again
after the atomic write while replacing only the exact package-string bytes;
invalid unrelated TOML therefore cannot produce a config or restart receipt.

Client configuration receipts are content-free. They report the named server,
change/backup state, support tier, and browser-consent metadata, but never emit
the client configuration body, unrelated local settings, or absolute config and
backup paths.

Runtime verification receipts expose only the companion version, active alias,
ordered successful gateway evidence, refresh-required tool names, and digests
for the restarted process/catalog observation. A private registry key signs the
one-time receipt but is never exported. A non-empty refresh list, mismatched
authoritative mode/surface, stale relist state, or failed client visibility
check fails verification.

Plugin mode owns the broad guarded write surface. Direct mode is not a fallback:
it owns a documented pluginless surface, local task-start profiles, persistent
private state, and read-only WooCommerce access. Capability differences are
explicit rather than silently emulated. Direct mode writes through core REST
(and local WP-CLI for Elementor data) with companion-side protections only; it
has no change sets, no plugin confirmation tokens and no Rescue journal. A
destructive tool needs a `confirmation_id` bound to the call's arguments (a plain
`confirm: true` only on a local site). It saves a copy before whole-document
writes and restores it on request, reads every typed write back, and can check
the public page after a page, post or template write.
[Direct mode E2E](direct-mode-e2e.md#what-direct-mode-does-not-do-yet) lists what
it does not do yet.

Direct aliases are routing labels, not security identities. Task-start latches,
terminal idempotency, and incident partitions bind to the resolved canonical
target (plus immutable registry identity when available). Changing an alias's
target therefore requires a fresh task-start and creates a distinct audit and
incident identity. Interprocess state locks carry token, boot, process-start,
descriptor, and inode ownership. Every acquisition and release passes through
an exclusive recovery mutex; stale recovery revalidates ownership before atomic
quarantine, so a new canonical owner cannot be renamed or compare-deleted.

### Tool surface and Step 1 propagation

Setup Step 1 persists ability enablement, operating mode, MCP surface, and the
Elementor V4 switch immediately. A real change increments one monotonic
`surface_revision`. Remote HTTP clients see the new gate on their next
`tools/list`; active companion sessions refresh their callable registry at
task-start/profile activation and emit `tools/list_changed`. A client that does
not honor live list changes must follow the explicit re-list/restart receipt.

The plugin gate has three saved values: `bootstrap`, `essential`, and `full`.
The companion additionally understands `essential-static` as the bounded
fallback for an unknown or stale-list client, `low-tools` for a strict
external cap, opt-in `discover-execute` (compact catalog + bounded schema
+ gated execute; never auto-selected), and opt-in read-only `inspect`
(discovery, read, and verify tools only; never auto-selected). The normal
known-client working profile
is `essential`, `bootstrap` is only a startup diagnostic, and `full` is an
explicit specialist choice. `stonewright/php-execute` is on `full` only.
The operator's saved site surface remains the source of truth; a client
profile may narrow it but never silently broaden it.

### Connection status and recovery

Companion setup, doctor, task-start, status, and client-surface-check emit
connection status **schema version 3**. `connected` is a derived compatibility
field, not the source of truth. Authentication state is `authenticated`,
`refreshing`, `transient_failure`, `reauth_required`, or `unknown`.

When a session is degraded, `stonewright-task-start` reconnects once, preserves
the last good remote catalog, and either continues with the remote task-start
call or returns a truthful local gateway result. Plugin-only mode never
silently enables Direct writes on a transport failure.

In Plugin mode the companion sends each WordPress MCP request once and does not
repeat it after a timeout or network error. (Direct mode's REST client retries a
read once after a network error and never retries a write.) On OAuth connections an HTTP 401 refreshes the
access token and the request is sent once more with the new token, a tool call
included. An HTTP 404 to a request that carried an `Mcp-Session-Id` means the
server ended that session before running the request (MCP Streamable HTTP): the
companion opens a new session and sends that request once more, a tool call
included, and never a third time. A WordPress `rest_no_route` 404 is not an
ended session. After `initialize`, every request carries `MCP-Protocol-Version`
with the version the server chose.

Terminal OAuth results use `error_code: reauthentication_required` (never
`plugin_unavailable` and never a generic transport error). Companion-backed
clients must relay the returned `user_action` before more WordPress work.
Native HTTP hosts receive a standards-compliant `401` Bearer challenge;
Stonewright does not claim it can force every host to show model-visible prose.

OAuth access tokens remain one hour. Continuity for at least seven days is an
acceptance SLO from durable refresh, not a seven-day bearer token. Each refresh
credential expires after 30 days without use, and every refresh issues a new
one, so a connection that keeps refreshing stays signed in. A grant family ends
at most 90 days after it was authorized; the deadline is fixed when the family
is created, rotation does not extend it, and the client then signs in again.
A refresh credential presented again within 60 seconds of its use receives the
grant's current refresh credential, so two processes sharing one stored
credential, or a retry after a lost response, stay connected. A consumed
credential presented outside that window, or any older one, is a replay and
revokes the whole family. Refresh rotation and grant-family replay revocation
remain enabled. See [Authorization foundation](authorization-foundation.md#credential-lifetimes).

### Authentication and custom-code boundaries

Remote HTTP OAuth keeps grants, access tokens, refresh tokens, rotation, and
revocation inside the plugin. Application Passwords are one-time WordPress
credentials kept only in private client configuration or referenced from the
OS-backed registry; public prompts never contain them. The in-admin generator
holds a newly issued password only in current-tab memory, with a standalone
no-store response as the no-JavaScript fallback.

Plugin mode exposes typed providers for WPCode, Code Snippets, Customizer CSS,
and allowlisted theme files. A provider first returns a dry-run receipt and the
exact approval URL, then stops. Apply and rollback require the matching human
grant plus their normal permission, concurrency, backup, readback, audit, and
production confirmation gates. Direct mode refuses custom code: without the
plugin there is no authenticated wp-admin one-time-grant boundary. It has no
provider tools, and its global-styles, Elementor data, content, template,
blueprint, and widget writes refuse CSS, script, and HTML-type markup, and its
ACF, media, menu, comment, taxonomy-term, settings, user, and Application Password
writes refuse the same markup and `javascript:` URLs in the text they send.

Generic content create, update, duplicate, bulk create, and bulk upsert reject
provider-owned executable-code post types before sanitization with
`stonewright_custom_code_provider_required` and
`next_ability: stonewright-custom-code-provider`. They never skip KSES to
preserve PHP. WPCode active PHP uses the provider's public `save()` path, with
the code slashed as `wp_update_post()` expects. The dry run and the apply lint
the candidate and the assembled runtime when that contract is available; the
runtime holds the active snippets of WPCode's `php` code type, read from WPCode,
so CSS, JavaScript, HTML, universal, and text snippets stay out of it. The apply
then rebuilds the provider cache and rolls back on verification failure.
Inactive drafts must not appear in the execution cache.

Setup step 2 chooses OAuth or an Application Password, and step 3 shows the
panel of the chosen method. The OAuth panel has one guide per AI client, with
its commands, configuration entries, and how sign-in starts. The Application
Password panel has one client tablist with that client's snippets; a client that
does not support an Application Password stays visible but disabled. **Grok Build / CLI**
(`grok-build`, with `grok-cli` / `grok` aliases) is one catalog entry. OAuth
uses native HTTP to `~/.grok/config.toml`; Application Password uses the local
companion over stdio so the secret is not stored in TOML. Until a dated runtime
smoke report exists, the entry is `compatible`, not certified.

### Persistent state lifecycle

A fresh plugin installation creates schemas but no user memory, user-created
skills, or audit events. A fresh Direct state directory follows the same rule.
Packaged generic skills and native rules are immutable product assets, so they
are available on first use without becoming site or customer data.

Plugin upgrades run migrations in place. Companion upgrades and Direct restarts
reuse the existing private state directory. Neither path resets memory,
user-created skills, audit history, site configuration, backups, or settings.
Only an explicit user action may remove that state. Deleting the plugin from
WordPress keeps its data as well, so a reinstall or a rollback finds OAuth
grants and keys, memory, skills, audit history, and settings as they were. Only
defining `STONEWRIGHT_REMOVE_ALL_DATA` as `true` before deleting removes it:
every plugin table, every `stonewright_` option (the OAuth keys included),
every `stonewright_` and `sw_cc_` transient, and the scheduled OAuth clean-up,
audit retention and change history retention events, on every site of a network,
and the change journal files, change history blobs and kept copies of
`php-execute` code in `uploads/stonewright-state/`. See
[Updating Stonewright](updates.md#roll-back-reinstall-or-remove-the-plugin).
The rescue helper in `wp-content/mu-plugins/` is code, not data, and deleting the
plugin always removes it.

Memory, user-created skills, and audit payloads reject or redact credential
material before persistence. Plugin mode stores site state in WordPress. Direct
mode stores private state under `~/.stonewright/` with restrictive permissions
on supported POSIX systems. Release packages never include a runtime
`sites.json`, audit ledger, memory store, or generated customer state.

Incidents and lessons are separate state. The Plugin `IncidentStore` is the
only incident lifecycle authority. `stonewright/incident-repair-record` reads
the failure and verifier from persisted audit storage, creates a receipt only
for an exact correlated verified effect, then writes and reads back one
scrubbed lesson. A later matching failure reopens the incident and marks that
lesson stale instead of deleting history.
Repair validation returns a generation, update-time, and occurrence token.
Resolution and learning each compare that token atomically; a failure recorded
after validation wins and stale evidence cannot close or teach from the incident.

Direct mode stores incidents in a private file namespaced by the site
binding fingerprint. Terminal idempotency is site-bound, and its bounded marker
index is compacted under the audit interprocess lock. Malformed locks are
recovered only after bounded age and lease checks. Host, boot, and real
process-start identity are validated where the platform exposes them, so a
live decoy or reused PID cannot hold the store indefinitely. It stores bounded classifications and hashes, writes by atomic
replacement, and never copies runtime state into the companion package.
When Direct audit lacks independent resource/change-set proof, the recorder
returns guidance only and does not resolve or learn. No Direct tool writes that
proof today, so Direct incidents are not closed by a verified repair. See
[Verified learning](verified-learning.md).

## WordPress Writes

The plugin owns direct PHP runtime execution, permission checks,
production-safe confirmation tokens, backups, validation, and audit logging.
The companion can write by running tokenized WP-CLI commands requested by the
plugin or MCP client. In Plugin mode it does not call WordPress REST write
endpoints. In Direct mode, where there is no plugin, it writes through core REST
with the companion-side protections listed in
[Direct mode E2E](direct-mode-e2e.md#what-direct-mode-protects). It does so only
for the session's site, and not on a site where the Stonewright plugin is active.

Use `stonewright/php-execute` for PHP snippets inside WordPress. It is a
**full-profile** tool; no other profile lists it. WP-CLI execution is
tokenized and runs through `execFile`; WP-CLI PHP and shell entry points are
blocked. Runtime `$wpdb` writes to core tables, concatenated protected meta
keys, and Elementor document meta are intercepted. The install-time guard is a
real `wpdb` subclass (`ProtectedWpdbProxy extends wpdb`): it copies the live
connection and table prefix, intercepts `query()` as the write choke point, and
restores the original global in `finally`. Compatibility does not weaken the
guard. See [php-execute runtime guards](security.md#php-execute-runtime-guards).

### Rescue

Risky writes run inside a frame. `AbilityKernel` opens a `RescueGuard` frame around every audited ability and closes it before the audit row is written, so the row records the final outcome.

1. A write site arms a change set in `ChangeJournal` before it changes anything. Post and option snapshots arm themselves in `Backup`, and the plugin, sandbox, custom-code, and theme-file writes make one call each. A write made outside an ability call is not journaled, because nothing would settle it. A write whose post snapshot cannot be stored and read back stops before it changes anything.
2. When the ability returns, the guard checks whether the call changed what it guarded and runs one `HealthProbe` for everything the call changed. The probe's `admin` leg loads the Rescue page through `ProbeToken`, a single-use internal header token that signs the loopback request in for that request only. The post leg of a draft carries that login token. The post leg of a published post, which is requested as a visitor, carries a mark-only token that logs nobody in. Elementor does not print or download Google fonts while it renders a request marked by a valid token, so a slow first font download cannot fail the probe. A leg that answered before the write and gets no answer after it (a timeout or a refused connection) is asked once more, with the longest wait a probe request may have (15 seconds, inside the 30 second probe budget). A server error, the critical error page, and a PHP fatal fail at once.
3. Each entry settles as `verified`, stays `armed` when the probe is unavailable, or is rolled back through `RollbackRecipes`, probed again, and marked `rolled_back` (or `rollback_failed`, which is an open incident).
4. A failed check turns the result into a `WP_Error` (`stonewright_rescue_write_rolled_back` or `stonewright_rescue_rollback_failed`) whose message and data carry the compact evidence, because a client that only reads the message must still see it.
5. `ChangeJournal` keeps two copies in step under one critical section: a compact file in `uploads/stonewright-state/` that the rescue MU-plugin and WP-CLI read without the plugin, and a database option with the detail the file never holds. `AgentNotices` carries the open incident to agents as `pending_incident` on every ability response, and `AbilityRegistry` adds the two Rescue abilities to the tool list while one is open.
6. A verified change can be undone later, from the Rescue page or with `stonewright/rescue-rollback`, for any of the last 50 changes the journal keeps. The undo saves the current state first and probes the site before and after. When the undo makes a site that worked fail to load, the saved state is put back, the change stays verified with the note `undo_reverted`, and the call answers `stonewright_rescue_undo_reverted`. When the current state cannot be saved, the undo is refused with `stonewright_rescue_undo_capture_failed` before anything changes. A verified change to a theme file, custom code, a sandbox file, or the Customizer CSS is undone only from the Rescue page, by an administrator: the ability answers `stonewright_rescue_approval_required` with the approval URL and stops.
7. The change history is a second, longer record. Ability writes record the content before and after each change in the `stonewright_changes` table, with the content kept as hashed blobs in `uploads/stonewright-state/`, and the journal states are mirrored into it. **Stonewright > Activity > Changes** lists the history and shows a diff, and Undo and Redo restore a recorded change through the path of the original write, probe the site, and write a rollback or redo row. `ChangeRollback` is the one engine behind the page, `stonewright/change-rollback` and `wp stonewright changes rollback`; it writes one audit row per call, and an open Rescue entry is rolled back through the Rescue path. Code is undone only by an administrator at the page.

See [Rescue](rescue.md) for the journal format, the probe, the change history, and the limits.

### Audit error codes

The permanent event, incident, OAuth, write-receipt, and design-evidence
contracts are documented in [Permanent remediation contracts](permanent-remediation-contracts.md).

An audit row has to distinguish a client that authenticated badly from a server
that broke, because the two lead to opposite remediations. Two rules keep those
apart:

- OAuth protocol codes defined by RFC 6749 and RFC 8628 keep their **exact**
  spelling when the failure originates in the auth surface. Renaming them would
  make audit rows unmatchable against the specs, and against what the client saw.
- Every code Stonewright itself emits is namespaced (`stonewright_`, alongside the
  inherited `rest_`, `oauth_`, `http_` prefixes), so a Stonewright failure can
  never be read as a protocol error.

Origin is decided by the row's `status` when present, and falls back to the
ability name for rows recorded before the `auth` status existed. Calls to
`/stonewright/v1/oauth/*` are audited by the OAuth recorder inside each route,
and the generic REST audit hook leaves those routes alone, so a protocol
failure is recorded even when no ability ran.

Audit rendering resolves OAuth client names in one batched lookup, so pre-login
token events identify their registered client without an N+1 query. A token,
revocation, introspection, or authorization request names a client in its audit
row only once the site knows that client, so an identifier a caller made up
never becomes a row of its own. An ability call is recorded as one row: code the ability
delegates to adds bounded details to that row instead of recording a second row
under the same name, and maintenance a call can trigger, such as sweeping the
block-change queue, is recorded under its own event name
(`gutenberg.queue_prune`). Terminal
4xx client failures use a 24-hour aggregation window with sparse count
checkpoints; retryable 429 and server-side 5xx outcomes keep the short window so
operational incidents remain visible.

Audit events feed an explicit incident lifecycle (`observing`, `open`,
`resolved`, or `suppressed`). A generic success cannot close unrelated repair
debt: resolution requires correlated evidence for the same incident. Unresolved
incidents are reporting state, not active learning. Only a verified repair or an
explicit user correction may promote reusable guidance into memory; paginated
legacy reconciliation stays retryable if any eligible memory update fails.
The authoritative audit row establishes the terminal receipt before incident
observation. Incident persistence failure is one bounded secondary receipt
error and never triggers a fallback terminal row. Plugin denial aggregation is
serialized by a stale-recoverable option lease with compare-and-delete release.

### Release-channel update discovery

The native updater derives compatibility from the installed semantic version.
Stable builds inspect only complete, non-draft stable versions; prerelease
builds inspect only complete, non-draft prerelease versions. GitHub presentation
is a separate, explicit support decision: a supported public beta is a normal
`Latest` release, a limited preview is a `Pre-release`, and a stable version is
a normal `Latest` release. Each updater compatibility channel has an isolated
cache, and both the Plugin ZIP and companion package must use exact versioned
filenames under the trusted GitHub release-download origin. Invalid metadata,
missing assets, or a SemVer mismatch leave the installed version in place
instead of crossing compatibility channels.

The Connect update status consumes that same selected release, so Plugin and
companion recommendations cannot disagree. Versioned release notes declare
`supported`, `preview`, or `stable`; release automation validates the declared
support channel against SemVer before choosing GitHub's `Latest` or
`Pre-release` state.

At install time the updater compares the ZIP with the SHA-256 in its release's
`SHA256SUMS.txt`, through the binding made when the update was queued. A
version that lists release public keys in `ReleaseSignature::PUBLIC_KEYS` also
requires `SHA256SUMS.txt.sig`, an Ed25519 signature of the exact manifest by one
of those keys, and checks it before it reads the manifest or downloads the ZIP.
The list holds the active release key and an offline backup key;
[Updating Stonewright](updates.md#release-signature) says which versions are
signed.

### External browser consent boundary

Stonewright does not embed or silently install a browser provider. Before
browser work, the agent asks once per site/client whether to use Playwright
(recommended), another connected provider, or none. Permission to inspect the
visible client tool surface/private config and permission to install or
configure a missing provider are separate decisions. Browser automation may
verify rendered output or perform an explicitly approved dashboard interaction;
it does not replace custom-code dry-run/approval, backup, permission, audit, or
confirmation-token gates (Direct mode has no plugin confirmation tokens; its
destructive tools use a `confirmation_id` bound to the call).

### Elementor write closure

Elementor routing starts from the live runtime, document architecture, widget
registry, and control schema. V3 operations stay within reported V3-safe roots;
Atomic targets use the V4 tree abilities instead of being converted. Native
cover CTA, testimonial carousel, chip, and Button-icon output is selected only
when the live widget/control contract supports the requested settings. Catalog
presence alone is never availability proof.

The read-only Provider Router reports each live provider as `discovered`,
`rejected`, or `certified`. Ownership comes from the registered execution
callback and an active plugin main file; the main filename does not need to
match its folder, and metadata is read safely in REST/MCP requests without an
admin-only API. Generic ability wrappers, inactive plugins, and third-party
lookalikes or callbacks that self-declare `elementor-core` or `elementor-pro`
are never treated as official owners.
Third-party Atomic schemas remain inventory-only until they have an exact
Stonewright-owned certification, and every write consumer uses the same central
trust decision. The router caps output at 50 providers, 200 capabilities, 50
runtime classes per provider, and 20 diagnostics while reporting full provider,
capability, issue, blocker, and warning totals plus per-severity truncation.
Blockers are reserved ahead of warnings, so a late critical failure remains
visible in a capped response. Schemas are limited to eight
levels, 256 keys, and 32 KiB; rejected or untrusted schemas are summary-only.
Capability fingerprints are either canonical lowercase 64-character SHA-256
values or fixed-size invalid-fingerprint diagnostics. Rejected default-style
action enums retain at most 20 normalized values of 100 bytes each and report
the source total plus truncation state, including when the source schema itself
exceeds the schema cap.
Status, MCP, and Troubleshoot therefore share the same bounded response. The
official `elementor/manage-default-styles`, `elementor/manage-classes`, and
`elementor/manage-global-variable` abilities are native-preferred, and
`elementor/get-page-structure` is native-readback, only when the live ability
matches its contract file under `plugin/data/elementor-native-contracts/`: the
exact input, output, and description fingerprints for the observed Elementor
version, the registered runtime class, an official owner, the annotations, and
the runtime operation limit. For `manage-default-styles` the contract also
names probes for the update/delete and tag semantics, raw CSS responsive and
pseudo-state behavior, and patch/replace/null behavior. `elementor/build-composition`
is certifiable too, and its contract allows a native write (a change to a published
page lands in an autosave and is reported as `staged_in_autosave`);
`elementor/manage-elements` is `unsupported` with machine-readable reasons
(`upstream_global_clear_cache`, `staged_in_autosave`), and `manage-classes` and
`manage-global-variable` are certified with the native write refused. Any mismatch
rejects the ability and lists each exact reason; an Elementor version outside the
verified range (4.3.0 to 4.3.*) is a mismatch, reported as
`elementor_version_out_of_range` with the observed version and the certified range
in `native_elementor.version_issue` and `native_elementor.guidance`. Discovery
never runs a write; it reports which certified abilities are routable
(`routable_writes`, `writes_enabled`). A write runs only through
`stonewright/elementor-native-execute`, where permission, mode, confirmation
token, backup, validation, write lock, readback, frontend verification, rollback,
and audit gates all apply.

The router also reports `native_elementor`: the Elementor version, the
requirements of Elementor's MCP module (WordPress Abilities API, WordPress MCP
Adapter, Elementor's MCP Composer, the site switch, and the Atomic Editor), the
registered `elementor/*` abilities, their ownership and schema fingerprints, and
the certification result per contract. `stonewright/site-capabilities` and
`stonewright/elementor-v3-status` return the full block, and
`stonewright-task-start` returns its `state` and one short hint (`native_hint`).
Reading it calls no Elementor ability. Connect only Stonewright to the AI client
([Elementor MCP](elementor-mcp.md)): a write made through Elementor's own server
skips the tool's closure, so an
observer on core's `wp_before_execute_ability` and `wp_after_execute_ability`
snapshots the affected post or kit before the call and records a change-history
row and an audit row (`observed_native`) after it. It never blocks or changes the
call, and a call made through `stonewright/elementor-native-execute` is recorded
once, by that tool. See
[Elementor V4 engine](elementor-v4-engine.md#native-elementor-abilities).

`NativeElementorProvider` executes a certified ability in-process, but only for
a contract that allows a native write and only through
`stonewright/elementor-native-execute`. `NativeRoute` decides the route: the
ability must be certified for the live Elementor version, and the document is
routed per subtree (V3 subtrees to the Stonewright V3 writers, Atomic subtrees
native, never a conversion). The tool is available when the native state is
`available` and an ability is certified; it does not use the experimental V4 flag.
Reads and dry-run plans work in every mode, and a write needs a confirmation token
in `production-safe` mode like the other writers. The closure is permission, mode and token gates,
Atomic type exposure, `Backup::snapshot_post()` of the page or kit, the per-post
write lock, the Elementor ability, an independent readback compared recursively
by `AtomicReadbackVerifier`, rollback on any mismatch, post-scoped CSS only
through `stonewright/elementor-css-regenerate`, a `ChangeSetV1` through the kernel,
and the audit row. A write that clears generated CSS site-wide never runs, and a
change that lands in an autosave is reported as `staged_in_autosave`. The
Stonewright V4 writers apply the same nested readback (`AtomicWriteReadback`) to
their own writes. See
[Native execution](elementor-v4-engine.md#native-execution).

Before the MCP adapter is instantiated, the compatibility preflight inspects
Stonewright plus active-plugin Composer and Jetpack manifests. Inactive
manifests are ignored. Installed copies that Jetpack did not select are
reported as shadowed, not automatically incompatible. The tested runtime is
`wordpress/mcp-adapter` ^0.6.1 with Jetpack Autoloader ^5.0 and
`wordpress/php-mcp-schema`; the adapter versions tested are 0.6.1 up to, but
not including, 0.8.0, whose pre-releases are already outside it
(`McpAbilitiesCompatibilityPreflight::TESTED_ADAPTER_VERSIONS`
and `TESTED_ADAPTER_BELOW`, tied to `scripts/mcp-adapter-matrix/tags.json` by a
unit test). A working adapter outside that range is used and reported as
`untested_mcp_adapter_version`. WordPress 6.9 core Abilities and Stonewright's
guarded fallback are one compatible runtime, while two active/autoloadable
incompatible implementations still conflict. Exact class/namespace,
visibility/static modifiers, required and maximum arity, parameter/return
types including nullability and unions, constants, and versions are checked
before invocation. Stonewright registers `mcp_adapter_init` early and boots
`McpAdapter::instance()` on `plugins_loaded` 99 so another plugin can load a
supported adapter first; it does not call `init()` a second time.
When another plugin's copy of the adapter is the one loaded, the preflight judges it by the
server API Stonewright calls: version 0.5.0 or newer, the `instance()` and 13-argument
`create_server()` signatures, and the server, transport and handler classes the adapter builds a
server from (the `McpServer` constructor included). Such a copy is used without a Jetpack manifest
and is reported as `foreign_adapter`, and a mixed family (the adapter class from one copy, the rest
from another) is reported as a warning. A copy that fails the check leaves the route unregistered:
the owner and version are shown in an admin notice on Stonewright's screens (counted on the menu entry), on Troubleshoot, in `site-capabilities` and
`task-start`, and both MCP routes answer HTTP 503 with the same explanation.
The preflight judges the PHP server API, not the wire protocol. Jetpack Autoloader
selects the newest adapter among the active plugins that ship one, so a newer copy
can serve the Stonewright route with stricter MCP Streamable HTTP rules than the
bundled one: adapter 0.7 refuses a request after `initialize` that lacks
`MCP-Protocol-Version`. The companion therefore follows the transport rules
itself (the protocol version header with the version the server chose, a new
session after a 404 on a session) instead of relying on what the bundled adapter
tolerates. A route that answers `initialize` but refuses the rest of the handshake
is reported as `plugin_handshake_rejected`, and a protocol version the companion
does not speak as `protocol_version_unsupported`, both with a next action that
points to Troubleshoot > MCP runtime, which names the plugin that supplied the
adapter.
The same preflight runs again inside the actual `mcp_adapter_init` server
registration callback. Its target is the exact runtime adapter object's class;
the Ability and Registry targets remain the canonical runtime classes. Filters
may contribute diagnostic class observations and additive ownership candidates,
but cannot substitute a compatible decoy or remove a discovered owner, so a
late incompatible or hostile runtime cannot invoke server creation.
`create_server()` results are recorded in request-local
`McpRegistrationState`. A default upstream MCP server is never treated as
Stonewright. Troubleshoot renders every blocked symbol with its exact owners,
versions, reason, ABI issues, and safe remediation instead of flattening
owners or exposing filesystem paths. Do not disable unrelated business plugins
as the standard fix.

The adapter's default server (`mcp-adapter-default-server`) lists three tools by
name, and the adapter writes an error to the log for every name that is not a
registered ability, on every request that builds the server. Three rules keep
that out of the log:

- `McpDefaultServerGuard` answers the adapter's creation filter. It is false when
  the Abilities API has no `wp_has_ability()` (WordPress 6.7 and 6.8 load the older
  package, which has none), and otherwise true only while `wp_abilities_api_init` is
  running or has not fired, or when one of the three tools is registered. WordPress
  counts an action before it runs its callbacks, so `did_action()` is already 1
  inside them; the guard asks `doing_action()` first. Adapter 0.6 reads the filter
  once, adapter 0.7 reads it in three places, and the guard answers the same each
  time.
- `McpServerComponents` filters `mcp_adapter_default_server_config` after every other
  callback (`PHP_INT_MAX`) and drops the tools, resources and prompts that are not
  registered. A list that loses every entry stays in the configuration as an empty
  list, because the adapter merges the filtered array with its defaults and would
  fill a missing key with the three names. An absent `tools` key is filled with the
  three names first for the same reason. What was left out is kept in the autoloaded
  option `stonewright_mcp_dropped_components` (at most 5 fingerprints and 10 names
  each, 7 days, written when `mcp_adapter_init` ends and at most once per new
  fingerprint and once a day per stored one) for the Troubleshoot callout. Nothing
  is logged.
- `ServerRegistration` builds Stonewright's own servers from the abilities that are
  registered. When a request builds a REST server inside `wp_abilities_api_init` or
  `abilities_api_init`, before Stonewright's abilities were registered, it registers
  them first with `AbilityRegistry::register_all()`.

An adapter that cannot be used is written to the log once per cause: the option
`stonewright_mcp_conflict_logged` holds the last cause, which is the same token the
admin notice uses for its dismissal. `McpRuntimeStatus::state()` gives the state
without building its text, and `report_cause()` the token without reading the
headers of every installed plugin.
`scripts/mcp-adapter-matrix.php` boots the plugin on a real WordPress beside each
tested adapter release and checks all of this per request type; see
[CONTRIBUTING.md](../CONTRIBUTING.md#mcp-adapter-matrix).

All typed Elementor V3 document-tree writers converge on
`ElementorData::write()`. The write path acquires a per-post lease, validates
the document, persists it, and proves serialized readback before generated
state is touched. Only then does
`PostCacheInvalidator` deletes the official document cache key and cleans the
WordPress post cache. It preserves CSS metadata and never triggers a global
files or atomic-style clear. A failed readback restores the previous document
and invalidates only its HTML/object cache. `elementor-v3-update-page-settings`
takes the same per-post lease before it snapshots or writes; a busy page is
refused with `stonewright_elementor_write_busy` and nothing is written.
When an ability error reaches an MCP client, only the error message is shown, so
the message ends with a small JSON object holding `retryable` and
`retry_after` (seconds) for a busy or rate-limited call. Other error data stays
out of it.

Elementor kit globals use the separate typed
`stonewright/elementor-v3-kit-batch-mutate` transaction because kit settings
live in `_elementor_page_settings`, not the document tree. Apply and rollback
share the kit post lease. Apply performs a merge-only plan, verified snapshot,
single meta write, hash readback, and post-scoped cache invalidation; a mismatch
attempts snapshot restoration and can never be reported as success. An
identical plan is a verified no-op without a snapshot or write.

`stonewright/elementor-css-regenerate` is the only ability that mutates
generated Elementor CSS. It snapshots the post, acquires the post lock and CSS
directory lease, inventories direct Elementor CSS assets, probes existing
protected URLs, updates only the resolved post or loop target through
Elementor's `update()` (the file plus the stored CSS metadata), advances the
stylesheet version, and restores the bounded asset snapshot if collateral
changes or probes fail. The version is the `time` of `_elementor_css`, which
Elementor prints as the `?ver=` of the page's stylesheet link, so it always
moves past its previous value when a file is written. Local generation, HTTP
delivery, and frontend verification are separate statuses. The delivery probe
is anonymous, same-origin and bounded: it follows at most two same-origin
redirects (same scheme, host and port, never a login page) and counts delivery
as verified only when the chain ends in HTTP 200 `text/css` whose leading
bytes equal the written file. A cross-origin, downgraded or looping redirect
is refused before any write. A page whose anonymous request is redirected to a
login page or to another page that is not the CSS can still have verified
generation with `delivery_status: blocked`; the ability then answers `ok: true`
with a warning, because the file is written and the version changed. That is
not CSS health from a login or home page HTML body. After a regeneration that
wrote the file, did not roll back and moved the version, `PageCachePurger` calls
the post-scoped purge of the page cache plugins that are present (LiteSpeed
Cache, WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache, SiteGround
Optimizer, the Cloudflare plugin, then core's `clean_post_cache`) and the answer
reports them in `cache_purge`. The `stonewright_css_regenerate_purge` filter
turns it off or adds a site purger, and a purger that fails becomes a warning,
never a failed write. See
[Elementor write verification](elementor-write-verification.md#page-cache-purge).

`stonewright/elementor-post-write-verify` is the explicit frontend-observation
ability. It calls `get_builder_content_for_display( $post_id, false )` so the
render cannot start a CSS pass, then returns only bounded assertions and hashes.
It does not regenerate CSS, invalidate caches, or roll back files. Browser
measurement remains a separate required gate because a successful renderer
call cannot prove responsive geometry, visibility, carousel peeks, or asset
fidelity.

Mixed V3/V4 health responses expose maximal `v3_safe_roots`; V3 mutation stays
inside those subtrees. Local Direct writes invalidate the target post's cache
metadata and keep browser verification open. Remote Direct cannot run
Elementor's PHP cache or renderer APIs and reports that layer as `not_checked`.
See [Elementor write verification](elementor-write-verification.md).

### Section reuse

Section reuse copies a section from a saved page into the page being built. It is a small layer over the write engines that already exist; it adds no write path of its own.

1. **Setting.** `SectionReuse\SectionReuseSetting` owns the option `stonewright_section_reuse` (`ask` or `off`). A change is audited (`stonewright/section-reuse-setting`), bumps the tool-surface revision so a client that honors `tools/list_changed` lists the tools again, and pushes one `AgentNotices` line for fifteen minutes. `AbilityRegistry` leaves `section-reuse-find` and `section-reuse-extract` out of the MCP tool lists and `ToolProfile` out of its profiles while the value is `off`; because a client may keep an old list, every reuse ability and every insert operation reads the live option again when it runs. The refusal (`stonewright_section_reuse_off`) is a blocked, not retryable outcome: `ErrorPatterns` never counts it, never lists it as a recurring error (a row recorded earlier is hidden and removed when the setting changes) and never wraps it in repeat-failure advice, and the batch writers report it with `retryable: false` and `execution_status: blocked`; their failure message also says that section reuse is off, because an MCP client reads only the message. While the value is `off`, `ContextBuilder` does not match the bundled `stonewright-section-reuse` skill for `stonewright-task-start`.
2. **Find.** `SourceScanner` takes pages and posts of public post types in the status publish, draft, pending, future or private (`SectionSource::SOURCE_STATUSES`), Elementor saved section and container templates, Gutenberg patterns, and, for Gutenberg on a block theme, the customized `wp_template` and `wp_template_part` posts of the active theme (never trash, autosaves, or revisions; a template that exists only as a theme file has no post and is not a source), keeps only posts the current user may read and edit (before the limit is applied), and looks at the 200 most recent. `SectionSource` reads the top-level sections of each source in the builder's own format, and resolves an Elementor element id to a top-level element or to a container nested at any depth when that container is a valid copy root (`NestedContainers::root_problem()`: a V3 `container` or `section`, a V4 `e-div-block` or `e-flexbox`, one builder family below it); `NestedContainers::of()` lists at most six of them per section, down to the fourth level, for `find`; an Elementor section that mixes V3 and V4 nodes belongs to neither family and is left out. `LayoutSummary` reads node types, nesting, column and grid counts, and repeated children, ignores text, media, and style values except layout-defining settings, and gives a deterministic signature. `SignatureCache` keeps one compact entry per source in a non-autoloaded option, keyed by the post's modification time and the builder version; it never writes to a source post. Element and depth caps are the ones `ProviderRouter::element_limits()` reports for every Elementor route. `Similarity` scores a layout from 0 to 1 against the layout the caller asked for, or the role's profile.
3. **Extract.** `PortableSection` builds `SectionPortableV1`: the section in its own format with element ids (and V4 local style ids) replaced by placeholders, Gutenberg anchors listed, and `references` reported by `SectionInspector` and resolved by `ReferenceCatalog` (global colors, fonts, classes, variables, dynamic tags, media, forms, synced patterns, nested templates, global widgets, third-party widgets). A synced pattern stays a `core/block` reference. For Gutenberg, `LegacyBlockAttributes` first moves the `textAlign` attribute of the blocks whose core deprecations move it to `style.typography.textAlign` (only where the site registers the block with that support and no `textAlign` attribute), so a section saved by an older WordPress is not refused by the strict attribute check of the insert, and reports it as a `legacy_attributes` warning; `SourceWarnings` adds `draft_source`, `pending_source`, `scheduled_source`, `private_source` and `password_protected_source` when the source is not public. A locator that matches nothing answers `stonewright_section_not_found`, `stonewright_section_not_copyable` (the element exists and is not a copy root) or `stonewright_no_elementor_document`, each with a `reason`; `SectionSource::resolve()` tells them apart.
4. **Insert.** An `insert_section` operation of `elementor-v3-batch-mutate`, `elementor-v4-update-node` (`operations`), or `blocks-batch-mutate` validates the payload (shape and size only; it is untrusted), and `ElementorSectionInserter` or `GutenbergSectionInserter` builds the copy: fresh unique element ids, V4 local style ids that name their new element with every class list rewritten, existing global references kept and a missing one reported as the exact reference, dynamic tags kept and flagged, widget types never changed, settings never stripped (an Elementor V3 caller can approve removing exactly the settings the live schema rejects with `drop_settings`), duplicate Gutenberg anchors renamed with their `#links`, synced patterns kept as references unless `detach_patterns` (`true`, `false`, or a list of pattern ids) asks for a local copy, which gets the same legacy attribute move. The copy and the adaptations are applied to the document in memory, so one dry run and one apply cover them: one snapshot, one write lock, one write, the batch's readback (a recursive nested comparison for V4), post-scoped CSS only through `elementor-css-regenerate`, a ChangeSetV1 whose `reuse_source` names the source post and section locator, and the audit row. The custom CSS gate, the HTML widget policy, and the raw HTML gate see the copied content as they see content written by hand.

A raw Atomic tree cannot be carried by Elementor's native composition without losing settings it does not know, so a V4 insert always runs on the Stonewright V4 writer; the result's `route` says so and reports what the document would route to. V4 writes stay blocked in `production-safe`. An `elementor-v3-batch-mutate` insert needs a confirmation token in `production-safe` like every write of that ability that is not a dry run; a `blocks-batch-mutate` insert needs one as well, because every write of that ability that is not a dry run does.

What an Elementor copy is checked for, in the dry run as in the apply: a V3 section holding a setting the live Elementor schema does not list is refused with the exact setting, because the document write refuses an unknown setting on a new element and Stonewright never strips one on its own. `ElementorSectionInserter` checks each new element the way the write does, takes a rejected setting out of a working copy and checks again until nothing is rejected, so one refusal names every rejected setting (up to 25 in `violations`, five in the message) and the list that `drop_settings_proposal` offers is complete; the same pass reports CSS classes the site has not approved and custom CSS that needs a grant, by key. The `drop_settings` option of the operation is applied only when it equals that list: the copy is then made without exactly those settings and reports them as removed (`removed_settings`, the `settings_removed` warning, the write receipt and the audit row); a list that differs is refused with `stonewright_section_drop_settings_mismatch` and nothing is removed. The custom code gate of the batch does not read a setting the operation lists, and still refuses every other one. A stored select or choose value the live control no longer lists but still maps through its `selectors_dictionary` (a heading `align` of `left`) is accepted and kept as stored; any other unlisted value is refused naming the setting. A widget that Elementor registers as a placeholder because its plugin is not active (`WidgetAvailability::registration()` reads the live registry) is refused with `stonewright_section_placeholder_widget`, and a widget that is not registered with `stonewright_section_widget_unregistered`, with or without settings. CSS classes that are not in `stonewright_approved_css_classes`, custom CSS, and HTML widgets are refused as they are for a hand-written write, and `section-reuse-extract` warns about each (`ElementorInsertWarnings`) so the dead end shows before the question is asked. An id attribute the copy shares with the page or with another copy (`_element_id` in V3, `_cssid` in V4) is renamed `name-2`, `name-3` with the `#name` links of the copy and an `anchors_renamed` warning. A batch with a duplicate `op_id` is refused in the three batch writers, and the `insert_section` operations of one Elementor batch may add no more elements than the element cap of one write (`stonewright_section_batch_too_large`). V4 text (the title, paragraph and button text of the Atomic widgets) is written with the text prop type the live widget declares in its props schema; the bundled `html-v3` map applies only without a live schema, and the readback refuses text the live widget would render empty.

Other limits: A Gutenberg change to a copied static block may change its text, links, and images but not its tags (`markup_structure_changed`); structural changes use the browser finalizer. A scan beyond 200 sources is reported as truncated.

## Agent Context

Agents must call MCP tool `stonewright-task-start` at the beginning of every
Stonewright task. It issues the same write context token while returning a
compact, task-aware response that includes:

- current instructions, including **truncated site Context / custom
  instructions text** when those are enabled: the first 400 characters of the
  Context text followed by the custom instructions (`responseMode=full` and
  `stonewright-context-bootstrap` carry the first 1,200 characters of the Context
  text and up to 2,400 of the combined text)
- a **Design Direction pointer** (`context.design_direction_ref`) when a
  direction is active, plus `required_actions: read_design_direction_brief`
- **agent preferences** (`context.agent_preferences`), a compact object of
  scalar settings that providers add; it sits next to the Design Direction
  pointer and is omitted while no provider adds an entry
- matched skill playbooks
- relevant memory
- required followups
- a **learning trigger** (`context.learning`): call `stonewright-learning-record`
  when the user corrects the agent or a mistake repeats; a lesson counts only
  with `verified:true`
- MCP tool naming hints
- a **typed-tool hint** (`fast_path.routing_hint`) naming the typed ability for
  the post meta, option, Elementor data, or menu work the task mentions
- the **next tools for the task** (`fast_path.ordered_tools`), in call order,
  without the start tools: the task-start response is the start, so
  `stonewright-context-bootstrap`, `stonewright-task-start` and
  `stonewright-tool-profile` are not listed again for the same goal. An
  Elementor build lists the live schema and the design evidence plan before the
  write and the result check after it; an Elementor or WordPress text change
  reads a bounded outline or the one page and does not load the design flow;
  skills loading and the production-safe confirmation token stay in the list
  where they apply. A start tool returns to the list only when something is
  still unsettled: `stonewright-task-start` while the Elementor architecture
  blocks the write until a start names the post or target, and
  `stonewright-tool-profile` while a needed tool is not callable yet. A new
  goal, site, mode or sign-in is a new `stonewright-task-start` call. The rule
  bodies stay one call away through `hard_rules.tool`
- recommended external MCPs such as Playwright for browser work
- a short-lived context token for write abilities
- the native rule registry **digest** plus the tool that resolves it

Compact mode does not inline the full Design Direction contract. Call
`stonewright-design-direction-brief` (on the essential MCP surface) to load
tokens and guidance. `responseMode=full` returns the complete combined
instruction text.

The compact typed-tool hint is omitted when the task mentions none of those
patterns, and when adding it would push the compact payload past its size cap;
it never costs another field its place. The hint is advice: `php-execute` is
never blocked. After a snippet runs, the `php-execute` response carries a short
`routing_hint` when the snippet used one of those patterns. A pattern matches
only when the typed tool can do the job: an option call needs a literal option
name that `stonewright-settings-update` accepts, a post meta call needs a
literal public meta key, and a tool the operator disabled is never named. The
hint holds fixed tool names and never repeats the snippet.

### Connect-time instructions

The MCP server instructions that every client reads on connect carry the same
Design Direction pointer on one line (name, slug, id, a 12-character prefix of
the contract hash, and the brief tool) while a direction is active, so agents
read it before visual work. When providers add agent preferences, one more line
lists them. A fixed line tells the agent to call `stonewright-learning-record`
when the user corrects it or a mistake repeats, with the same wording as
`context.learning`. The instructions are built on each request, so they follow
the active direction. Providers add preferences through the
`stonewright_agent_preferences` filter, which receives and returns
`key => scalar` pairs; keys are lower snake case, values are booleans, integers,
or text of at most 48 characters, and at most eight entries are kept. The
plugin registers no preference itself.

Manual edits to skills, memory, Context, Design Direction, or custom
instructions persist in WordPress and are included in future task-start
responses. Pluginless Direct mode cannot see wp-admin Context or Design;
those stores are plugin-backed. `stonewright-context-bootstrap` and
`stonewright-workflow-preflight` remain compatibility paths.

If neither `stonewright-task-start` nor compatibility
`stonewright-context-bootstrap` is visible in the MCP tool list, the client has
not loaded Stonewright. Agents must stop WordPress work and ask for a client
reload or config fix instead of inspecting private client config files,
creating scratch helper scripts, creating helper JSON argument files, launching
the companion through ad hoc shell scripts, creating action scripts, inspecting
plugin/companion source to reverse-engineer tool schemas, hand-rolling
JSON-RPC, calling the REST ability runner from shell, or running shell `wp ...`
commands.

### Native rules

Operating rules that hold for every site are packaged as data rather than stored
per site. `plugin/data/global-rules.json` is the plugin's copy; the companion
ships an identical registry so Direct mode reports the same rules. Storing them
as data instead of per-site memory means they apply to every project, survive a
memory reset, stay testable, and stay readable by both runtimes.

Each record declares an id, a severity, a scope, the rule, why it exists, and an
`enforcement` block. Severity and enforcement are two different claims, and the
registry keeps them honest:

| Severity | Enforcement | Behaviour |
|---|---|---|
| `hard` | `runtime`, with a named guard | A violation fails. `RuleEnforcer` wires the guard. |
| `strong` | `instruction`, guard empty | Surfaced in every task payload; deviation must be justified. PHP cannot mechanically check these, so they never claim a guard. |
| `advisory` | `instruction` | Surfaced on matching tasks only. |

`GlobalRules` loads, validates, and caches the registry; a record with a missing
or extra key, or a duplicate id, is treated as a registry defect rather than
tolerated. Rule text may not name a host, a URL, or a site-local record id.

Task payloads carry the digest, not the bodies, because rule bodies would consume
most of a compact budget. `stonewright/rules-get` is the other half of that
trade: filter by `severity` or `scope` (a scoped request still includes the
globally scoped rules), cache by digest, and pass `knownDigest` to get
`unchanged: true` with the bodies omitted. The digest covers the **filtered** set,
so a client that cached only the hard rules is never told "unchanged" for a
different slice.

Payload text that restates a rule reads it from the registry rather than
duplicating it. `fast_path.batching_rule_id` is the pattern: compact mode carries
the rule id alone, full mode carries the registry's own sentence, and editing the
JSON changes both.

The registry also carries site-independent repairs learned during real
operations: sequential writes to one Elementor document, one semantic widget
per responsive field, content-model write/readback verification, source-faithful
asset import, non-reentrant query callbacks, temporary-code promotion,
preservation of dynamic templates, and rendered proof for native controls.
Customer names, domains, record IDs, and audit rows never belong in this
registry.

### Response size controls

Two mechanisms trim read cost without weakening any gate:

- **Field projection.** `AbilityRegistry::execute_with_context_guard()` is the
  single seam where a caller's `stonewright_fields` paths are read out of the
  current call's arguments, dropped before `execute()` runs, and applied to the
  result. `ResponseProjection` is pure and stateless because registry ability
  instances are reused across requests — a projection remembered on an instance
  would leak one caller's request into the next caller's response. Projection
  runs inside the execute callback: *after* the ability has produced its output,
  but *before* WordPress validates that output against the declared output
  schema, and an MCP client checks it against the tool's `outputSchema` as well.
  A write has committed by then, so a projected response that broke the schema
  would report a saved change as a failure. Projection therefore keeps the
  fields the output schema requires at the top level and in every object a path
  passes through (read through `properties`, `items`, `allOf`, `anyOf` and
  `oneOf`), and a projection that would still fail the schema check WordPress
  runs is dropped for the full response.
  Projection runs *before* the task-start nudge is attached, so the nudge cannot
  be projected away. Errors pass through unprojected: trimming a `WP_Error`
  would hide why the call failed. The parameter is advertised on every strict
  schema because `additionalProperties: false` would otherwise have the client
  reject it before it reached the seam.
- **Read short-circuit.** `stonewright/elementor-v3-get-page-structure` accepts
  the `hash` it previously returned as `knownHash`. On a match it answers before
  flattening the tree or building the outline. The hash is taken from the decoded
  tree, not the raw `_elementor_data` string, so a re-save that only reorders JSON
  keys or changes escaping does not read as a content change.


## Design Direction

A Design Direction is the persistent, versioned answer to "what should this
site look like". It is stored as a validated contract rather than prose, so
renderers, verification, and the admin UI all read the same locked shape:
identity, tokens, components, dials, guidance, provenance, waivers, and
readiness.

### Two tables

- `{prefix}stonewright_design_directions` holds one row per direction: its
  slug, lifecycle status, current contract, contract hash, source type and
  references, and current revision.
- `{prefix}stonewright_design_direction_versions` holds a complete immutable
  snapshot per revision, unique on `(direction_id, revision)`.

History is append-only. A contract change writes the next revision and its
snapshot; a byte-identical save writes neither, so history never fills with
no-op rows. Restoring an old revision writes a *new* revision carrying the old
contract instead of rewriting the row that was restored.

### Active is a pointer, not a status

Statuses are `draft`, `ready`, `stale`, and `archived`. "Active" is
deliberately not one of them: the active direction is the id held in the
`stonewright_active_design_direction_id` option. One option means exactly one
active direction with no second source of truth for the same fact. Compact
`stonewright-task-start` exposes that active row as
`context.design_direction_ref` (`id`, `slug`, `name`, `contract_hash`, and
the `stonewright-design-direction-brief` tool). The full contract stays
behind that brief.

Three invariants follow: only a contract whose `readiness.ready` is true can be
activated, the active direction cannot be archived — another direction must
be activated first — and a saved or restored revision that is not ready clears
the active pointer, so the active direction is always ready. The save, capture
and restore abilities and the Design page report that as `active_cleared`.

### Raw source versus trusted contract

An imported direction document has two halves, and they are trusted
differently.

- The `---` delimited front matter is a machine block: a JSON object that must
  pass `DirectionContractValidator`. Validation is allowlist-only and rejects
  unknown fields rather than stripping them, so nothing unrecognized reaches
  storage.
- The body is human prose and is never trusted. `DirectionImportSanitizer`
  scans it line by line for instruction-shaped content — credential requests,
  tool invocations, permission bypasses, embedded markup, encoded payloads —
  drops every flagged line, reports it as a trust finding, and reduces what
  survives to plain paragraphs.

Contract guidance comes only from the front matter. Imported prose never
becomes agent instructions. The verbatim document is kept in `raw_source` for
audit and export, and is the only field that carries unsanitized input.

### Layering

`DesignDirectionRepository` owns every SQL statement and no rules.
`DesignDirectionService` owns validation, contract hashing, revision decisions,
the active pointer, and the audit payload each write reports. Every write
result carries the contract hash before and after, so an audit trail can prove
what changed. Contracts are encoded in canonical key order, making the hash
depend on content alone rather than on the order a caller supplied.

### Ability surface

Eleven abilities expose the store and its verification loop to MCP clients, all in
the `design` category:

| Ability | R/W | Gates |
|---|---|---|
| `stonewright/design-direction-list` | Read | `can_view_design()` |
| `stonewright/design-direction-get` | Read | `can_view_design()` |
| `stonewright/design-direction-brief` | Read | `can_view_design()`, context token (list and get need none) |
| `stonewright/design-direction-save` | Write | `can_manage_design()`, context token, `DirectionContractValidator` |
| `stonewright/design-direction-capture` | Write | `can_manage_design()`, context token, `DirectionContractValidator` |
| `stonewright/design-direction-activate` | Write | `can_manage_design()`, context token, confirmation token |
| `stonewright/design-direction-restore` | Write | `can_manage_design()`, context token, confirmation token |
| `stonewright/design-direction-sync-plan` | Read | `can_manage_design()` and `edit_post()` on the kit, context token |
| `stonewright/design-direction-sync-apply` | Write | `can_manage_design()` and `edit_post()` on the kit, context token, confirmation token, `Backup::snapshot_post()` |
| `stonewright/design-quality-check` | Read, or Write with `persist` | `can_view_design()`; `can_manage_design()` to persist, context token, `QualityEvidenceValidator` |
| `stonewright/design-checkpoint-record` | Read | `can_manage_design()` and `edit_post()`, context token, live section and direction must both resolve |

Activation and restore replace the answer to "what should this site look like"
for every later render, so both carry the destructive envelope: in
production-safe mode the confirmation token must be issued for that exact
direction id — and, for restore, that exact revision — so a token minted for
one direction cannot move another.

Capture is the one path where a contract is produced by machine rather than
authored, so it is gated as a write even when it only previews: a single `save`
flag turns the same call into one. It reads nothing itself — the caller passes
evidence collected with the typed Elementor reads — and it maps that evidence
conservatively. Absent values stay absent, contradictory values keep the first
occurrence and surface a conflict, unsupported or unusable evidence is reported
in `unmapped`, and every mapped token carries provenance naming the kit it came
from. A stored capture is always a draft: capture proposes, and promotion stays
the separately gated decision it is for any other draft.

### Elementor kit synchronization

Sync is the only path where a stored contract changes what the site renders, so
it is split into a dry run and a guarded apply.

`ElementorKitSyncPlanner` is pure: given a contract and a normalized kit, it
returns the exact operations, the values the kit cannot store (`blocked`), and
the design intent the kit has no global for (`warnings`). It owns the CSS value
grammar, so `var(--brand)`, a unitless font size, or a `clamp()` expression is
refused rather than coerced into something Elementor would accept but nobody
asked for. Its `base_hash` fingerprints the live kit — not the contract — and is
order-sensitive, so any change to kit globals invalidates a reviewed plan.

`ElementorKitWriter` owns the kit meta shape, so no sync code handles the
serialized `_elementor_page_settings` array directly. Reads project the kit down
to the colors and typography groups sync understands, tagged with the bucket each
entry lives in. Writes merge: only the planned entry properties are set, and
unknown keys, unknown entry properties, and entry order are written back
untouched. `Backup::snapshot_post()` runs before the mutation, and a kit that
cannot be snapshotted is not written at all.

`sync-apply` requires the dry run's `base_hash`, re-reads and re-plans the kit
itself, and returns `stonewright_direction_sync_stale` when the kit moved since
the review. In production-safe mode its confirmation token is bound to both the
direction id and that `base_hash`, so a token cannot be replayed against a
different plan. Sync covers kit colors and typography; spacing, radii,
elevation, motion, and component styles are reported as warnings rather than
forced into unrelated kit fields.

Each write reads its own effect back before the receipt claims success: save
and restore re-read the stored contract hash, activate re-reads the active
pointer, and sync-apply re-plans the kit and fails when any operation is still
outstanding. A mismatch returns
`stonewright_direction_verification_failed` rather than a successful receipt.
Receipts report `before_sha256`, `after_sha256`, `operation_class`,
`resource_type`, and `verification_status`, which the ability kernel forwards
into the audit record.

The compact brief and the general direction reads ship in the
`elementor-design` tool profile ahead of the builders, because design intent is
read before anything renders. The writes are
intent-gated: they appear only when the task text names design-system work,
and then immediately after the startup tools rather than at the tail, so a low
`max_tools` cap cannot trim the tools the task exists for.

## Rendered design quality

`stonewright/design-quality-check` closes the loop the direction opens: the
direction states intent, the renderers apply it, and this ability reports what
the rendered page actually measures. The agent supplies the measurements; the
plugin owns what they mean.

There is no invented score. A report states how many checks ran, how many could
not run and why, and for each finding the numbers that produced it — `actual`,
`required`, the viewport, the element reference, and a repair hint. Evidence
that was never captured is reported as `not_checked` and counted separately, so
a thin browser session reads as unverified rather than clean. A report with
nothing checked returns `not_checked`; it can never return `pass`.

`QualityEvidenceValidator` holds the trust boundary, because evidence is the
least trusted input in the subsystem: allowlist-only keys, hard bounds on
viewports, elements, string length, and encoded size, and colors resolved to hex
exactly once through the same `BrandKit` math the rest of the plugin uses. A
color the plugin cannot measure — a CSS variable, a named keyword, a partially
transparent value — is refused rather than guessed, because a substituted
backdrop produces a confident wrong contrast ratio. A partially captured
`states` object is preserved rather than filled in: "focus was captured and is
missing" is a defect, while "states were never captured" is unknown, and the two
must not collapse into one another.

Rules split by what they can prove. Objective rules — text and focus contrast,
horizontal overflow, target size, clipped text, a missing focus state — are
errors, because they describe a page that is measurably broken. Rules that
compare the render against the active direction's own token scale are warnings,
because a direction is intent and a designer may deviate deliberately.
Promoting a guidance rule to a hard failure would need a direction field the
locked contract does not have, so guidance stays advisory in this release.
Waivers named by exact rule id downgrade their findings to `info` and carry the
stated reason into the report; the finding stays visible, because a waiver
records an accepted trade-off rather than deleting evidence.

Evaluating supplied evidence writes nothing and gates on
`Permissions::can_view_design()`. `persist: true` stores a compact report and
gates on `can_manage_design()`, is audited, and refuses when the report cannot
be tied to both a post and a direction revision — a stored report that names no
revision cannot be verified later. `QualityReportStore` keeps that ledger in one
post meta row per page, newest first, capped at 20 reports and 200 findings per
report, and accepts only numbers and rule ids: no screenshots, no markup, no
credentials. MCP returns the report id, coverage, the honest total, and the
first 20 findings; the full bounded report stays retrievable by id.

## First-section checkpoint

A build that establishes a new visual direction stops once, after the first
section, and asks. A build that maintains an existing page never stops. That is
the whole gate: `design_scope` declares which of the two is happening, and only
`new_identity`, `replacement`, and `rebrand` are gated. `preserve`, `repair`,
`content_only`, and `responsive_fix` pass straight through, so routine editing
gains no new blocker.

The scope is a caller claim, not a measurement, and Stonewright treats it as
one. An unknown scope fails closed and is gated. An omitted scope is read as
`preserve`, because refusing every build that declares nothing would put a
confirmation in front of ordinary work, and a gate that fires on everything is
a gate agents learn to route around. `stonewright/workflow-preflight` derives
the scope from the task text and returns the verdict in
`fast_path.visual_checkpoint` before the first write, so the agent learns it
will be stopped before it has built anything.

`stonewright/elementor-v3-build-page-from-spec` enforces it. The trigger is the
number of top-level sections the write would leave on the page, not the number
supplied: one section is always allowed, more than one needs a token. That
covers a first single-section write, a first multi-section write, a later append,
and a section replacement without a separate rule for each.

`stonewright/design-checkpoint-record` issues the token, and it refuses any
approval it cannot tie to real state. The section has to exist in the document
as it stands now, and a direction revision has to be in force, because an
approval that names neither cannot be verified afterwards. `approved` has to
arrive as boolean `true`; an omitted flag is not a yes, and neither is a truthy
string. Evidence is optional but linkable: a stored `report_id` from
`stonewright/design-quality-check` ties the approval to the measurements the
user was shown.

The token is an HMAC over the decision, signed with `wp_salt('auth')` plus a
per-site secret, and it binds four things: post, section, direction hash, and
the render hash of the approved section. Verification compares all four with
`hash_equals` and reports which one moved. Editing the approved section, or
activating a different direction, stops the token working — the approval
described a specific render, so it cannot authorize a page that no longer
matches it. It expires (two hours by default, one day maximum) and is bound to
the approving user, so it is not a credential another session can borrow.

It is deliberately not single-use. One approval authorizes the remaining
sections of one page, because the decision the user made was about the visual
direction, not about section two. `checkpoint_token` is in the kernel's default
redaction list, so no ability writes it into an audit row.

## Retained visual engine; admin host disabled

The Design Library admin group, including Visual Workspace, is not registered
in this release. Direct wp-admin URLs do not render its browser host and its
page-specific assets are not enqueued. The `visual/` package remains a tested
headless engine and release dependency for typed MCP workflows; its controller
still enforces read → preview → confirm → apply → verify when embedded by a
supported workflow. Design-direction storage is preserved for compatibility
and rollback, but no disabled admin surface is claimed as user-accessible.

The bundle is built from `visual/` and staged into `plugin/assets/visual/` at
packaging time; it is not committed. `scripts/package-verify.mjs` warns about a
missing bundle in a source checkout and fails on it under
`--require-visual-bundle`, which CI and the release workflow pass after staging.
The same check rejects Node build inputs and `.github` folders from the archive,
and the release job asserts the built zip actually contains the bundle and no
`.github` folder.

Plugin dependencies are also rebuilt from an empty `vendor/` with
`composer install --no-dev --classmap-authoritative`. Jetpack Autoloader is a
production dependency; the plugin loads `vendor/autoload_packages.php` first,
with normal Composer autoload as a compatibility fallback. Packaging fails when
any generated Jetpack manifest references a missing or out-of-root file. This
matters when WooCommerce or another plugin participates in the same package
autoload graph: one stale manifest must not break the entire WordPress runtime.
The CI compatibility job goes one step further: it creates the release ZIP,
extracts it, mounts that extracted plugin beside WooCommerce, and runs the
activation and native catalog gates against the packaged bytes.

### Where each part's authority ends

| Part | Supplies | Does not supply |
|---|---|---|
| Design Direction | Validated design intent, versioned, with provenance | Any claim about what a page currently looks like |
| DesignEvidence | Normalized observations of a source design | Permission to write anything |
| NativePlanner | A mapping from evidence to native Gutenberg/Elementor schemas | A guarantee the mapping is what the user wanted |
| `design-quality-check` | Measurements of a supplied render, with coverage | A score, or a pass for anything unmeasured |
| Browser measurement | Rendered evidence at requested breakpoints | Permission to write or correctness without measured coverage |
| Typed Elementor abilities | Guarded, backed-up, readback-verified writes | Visual judgement |

No part of this subsystem certifies that a page looks right. Together they make
the intent explicit, the observations measurable, the writes reversible, and the
unverified parts visible as unverified.

## Direct + plugin REST parity surfaces

Plugin abilities and Direct tools cover comments, users (including application passwords), widgets, allowlisted settings, themes, plugin lifecycle, revisions (with restore on the plugin), site health tests, search/oEmbed, and WooCommerce product/order/sales reads. Plugin mode additionally exposes native WooCommerce product, variation, catalog-term, global-attribute, and catalog-audit abilities. Direct mode remains read-only for WooCommerce.

The native rule registry is at parity too. The companion ships a copy of
`plugin/data/global-rules.json` (synced by `npm run sync:rules` at pack time) and
implements the same digest algorithm as `GlobalRules::digest_of()`, so a Direct
client and a plugin client can compare digests directly. Both expose
`stonewright-rules-get` with the same `severity`, `scope`, and `knownDigest`
inputs and return the same records.

The **rules** are at parity; **runtime enforcement** is not. `RuleEnforcer` lives
in the plugin, so a `hard` rule's `enforcement.guard` names a guard that only runs
on the plugin surface. Direct returns the registry record verbatim, guard name
included. On Direct, read `hard` as "this rule is enforceable where the plugin
runs", not as a guarantee the Direct runtime makes.

## MCP tool surface switching

Profile and surface switching is transport-specific. Agents should treat
`tools_changed` / `re_list_instruction` on ability results as the source of truth.

### HTTP MCP transport (plugin adapter)

- **Admin option** `stonewright_mcp_surface`: `bootstrap` | `essential` | `full`
  controls which abilities the plugin exposes on `tools/list`.
- Each `tools/list` request reads the saved site surface plus an optional,
  expiring profile bound to `Mcp-Session-Id`. Bootstrap task-start activates
  only that session; it never rewrites the site option or another session.
- `Core\McpSchemaWire` restores `{}` at every schema position of the listed tool
  schemas: the adapter rebuilds them from PHP arrays, which turns `{}` into `[]`,
  and a JSON Schema 2020-12 client refuses `items: []`. It and the pagination below
  read the answer as arrays or as objects, because from `mcp-adapter` 0.7, which any
  active plugin can load, the answer reaches the REST layer as a `stdClass` holding
  schema records.
- `Core\ToolsListPagination` pages the `tools/list` answer on both MCP routes at the
  REST boundary (`rest_post_dispatch`), by a 768 KiB byte budget, with MCP cursors
  (`nextCursor` / `params.cursor`); the vendored adapter is not forked. See
  [tools/list pagination](companion-contract.md#toolslist-pagination).
- The vendor initialize payload may not declare `tools.listChanged`. Clients
  must honor `re_list_instruction` in the ability response and call `tools/list`
  again even when no `notifications/tools/list_changed` arrives.
- **OAuth 2.1** is available on the dedicated
  `/wp-json/mcp/stonewright-oauth` resource. Authorization Code requires PKCE
  S256; authorization and refresh requests carry the canonical resource;
  access tokens are rejected on audience mismatch. Resource metadata exposes
  only the `mcp` scope. Refresh tokens rotate, and replay revokes the complete
  refresh family plus its access tokens; a refresh token presented again
  within 60 seconds of its use receives the current refresh token instead.
  Access-token TTL is one hour; a refresh token expires after 30 days without
  use and a grant family ends at most 90 days after authorization; seven-day
  continuity is the acceptance SLO.

### stdio companion transport

- For normal clients, the companion reads `stonewright_mcp_surface` from the
  plugin and treats the saved Setup value as its initial profile. Explicit
  specialist profiles and `low-tools` remain client overrides. Set
  `STONEWRIGHT_MCP_TOOL_PROFILE_LOCK=1` to force the environment profile.
- `bootstrap` is a real companion profile; it is not coerced to `essential`.
- When a proxied ability result includes `tools_changed: true`, a non-empty
  `re_list_instruction`, **or** a configured profile different from the active
  companion profile, the companion:
  1. Re-fetches `tools/list` from the plugin (schemas for newly visible tools).
  2. Diffs against registered proxy tools (register missing, disable dropped).
  3. Emits `notifications/tools/list_changed` via the MCP protocol server.
- Clients that ignore `list_changed` must still re-call `tools/list` using
  `re_list_instruction`. Older companions that only notify (or neither) need an
  MCP client / companion restart after a profile upgrade.

### Shared ability signals

- **`stonewright-tool-profile` activate**: expands `stonewright_mcp_surface`
  when leaving bootstrap and sets `tools_changed` + `re_list_instruction`.
- **`stonewright-task-start`**: surfaces `configured_mcp_surface` and
  `session_tool_profile`, binds the task profile to the current MCP session,
  and returns `tools_changed` + `re_list_instruction`. The saved Setup
  preference remains unchanged. When the admin surface is already
  essential/full (or the session profile is not bootstrap), task-start still
  sets `tools_changed` so stdio companions that started on env bootstrap
  re-register proxied tools. Companions must also parse ability JSON from
  `content[].text` when transports omit `structuredContent`.
- **Reconciliation authority:** plugin-returned saved WordPress mode/surface and
  effective session state are authoritative. Companion environment values are
  client expectations only. Mismatches return exact remediation and keep
  startup blocked; empty `refresh_required_tool_names` never overrides a stale
  client catalog or failed `client-surface-check` visibility attestation.
- **Instructions forwarding:** when the companion proxies the WordPress MCP
  server, it captures plugin `initialize.instructions` during remote handshake
  and merges them into the companion MCP server instructions under
  `--- WordPress plugin instructions ---`. Unreachable sites keep companion-only
  text. AI clients that read handshake instructions therefore see plugin
  task-start rules without a separate call.
- **Pre-session read nudge:** until task-start (or compatibility bootstrap /
  preflight) marks the MCP session, read-only ability results may include a
  non-blocking `task_start_hint` string. Writes still hard-require the context
  token; the hint never blocks discovery tools.
- **Bootstrap surface** includes confirmation token, content/Elementor reads,
  and `theme-file-read` — not only four startup tools. `php-execute` is
  **full-profile only**; an administrator chooses the Full surface in wp-admin
  (`stonewright-tool-profile` refuses `full` with `approval_required`).
- **`discover-execute`**: opt-in profile with `discover-abilities`,
  `get-ability-info`, and `execute-ability`. Auto routing never selects it.
  `execute-ability` uses the same permission, confirmation, backup, and audit
  gates as a direct MCP call, validates the arguments against the target's
  input schema, and runs an ability that runs or writes code (php-execute, the
  sandbox writers, the WP-CLI runners) only when the current profile lists it.
- **`inspect`**: opt-in read-only profile: the startup set plus discovery,
  read, and verify tools, within the 30-tool essential cap. It carries no `php-execute`,
  `execute-ability`, blueprint, direction-write, or other write tool, and auto
  routing never selects it. Activating it adds its tools to the session; it
  never changes the operator's saved surface (a `bootstrap` surface stays
  `bootstrap`) and cannot narrow a surface that already lists write tools.
  Switch to the profile that owns a write with `stonewright-tool-profile`. In
  the companion it also limits the local tools to status and WP-CLI discovery,
  and in Direct (pluginless) mode it maps to the Direct bootstrap surface.
- **Diagnosis**: companion local tool `stonewright-client-surface-check` and
  `stonewright doctor --client-surface` explain profile vs client mismatches
  without REST workarounds.

### Direct/pluginless transport

- Fresh sessions also start on Bootstrap (at most eight Direct tools).
- `stonewright-task-start` selects a compact Direct profile for Elementor,
  Gutenberg, content-model, site-admin, or general work; the companion enables
  only that profile and emits `tools/list_changed`.
- Direct write tools require a prior `stonewright-task-start` for the target
  site (30-minute TTL, re-arms after expiry). Opt out with
  `STONEWRIGHT_DIRECT_REQUIRE_TASK_START=off`.
- Pre-session Direct reads attach the same non-blocking `task_start_hint`.
- `stonewright-rules-get` is on the Direct bootstrap surface: Direct task start
  hands out a rule digest, so the tool that resolves it has to be reachable before
  profile expansion. `stonewright-skill-list` left the cold surface to keep it
  small — Direct task start already returns the matched skill slugs, and the tool
  returns as soon as the profile expands.
- Full remains an explicit diagnostic/specialist choice, never the default.
