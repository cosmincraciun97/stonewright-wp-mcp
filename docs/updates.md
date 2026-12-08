# Updating Stonewright

The WordPress plugin and Node companion are separate release artifacts. Use
the same Stonewright version for both whenever local stdio connects to a site
with the plugin.

Local stdio means the AI client starts the companion on the user's computer and
communicates with that process through standard input/output. Remote HTTP
connects directly to the WordPress plugin over HTTPS, so there is no local
companion to update. Direct mode always uses the companion.

## Which component needs an update?

| Connection | Update the plugin | Update the companion |
|---|---:|---:|
| Local stdio to a site with Stonewright | Yes | Yes |
| Remote Streamable HTTP to the plugin | Yes | No local companion is running |
| Pluginless Direct mode | No plugin is installed | Yes |

Update when GitHub Releases or WordPress reports a newer version, Setup reports
a version mismatch or missing tools, or a release fixes a security,
activation, packaging, or compatibility issue that affects the site.

## Update the WordPress plugin

1. Take a normal site backup.
2. Download `stonewright-VERSION.zip` from the current GitHub release.
3. In WordPress, open **Dashboard → Updates**. Use the normal update when it is
   offered. Otherwise open **Plugins → Add Plugin → Upload Plugin**, upload the
   ZIP, and choose **Replace current with uploaded**.
4. Return to **Stonewright → Setup** and run **Verify connection**.

WordPress replaces the installed copy only when the uploaded ZIP unpacks into
the same folder. When the installed copy sits in another folder, the upload
installs a second copy beside it. Only one copy runs at a time, and a notice on
Stonewright's pages names each folder, its version and the copy that runs (when
both copies are active, the copy that does not run adds a notice on the Plugins
screen). Delete the copy you do not use on the Plugins
screen: the settings, the history and the connections are shared and stay with
the other copy. While another copy stays installed, deleting one removes
nothing else: the running copy keeps its list of registered widgets and its
rescue helper. When the copy you delete is a version older than
1.0.0-beta.16.2, delete it while the newer copy is the one that runs; the newer
copy makes the delete of an older one safe.

The native updater offers a release only when exact plugin, companion, and
`SHA256SUMS.txt` assets are present on the trusted release URL. At WordPress's
install/update gate it fetches a bounded manifest, requires one exact ZIP
filename and SHA-256 digest, and verifies the downloaded package before
installation. Missing, malformed, forged, unavailable, empty, or mismatched
checksum evidence fails closed; do not bypass that failure with an unverified
package. The digest comes from the `SHA256SUMS.txt` of the same release as the
ZIP. Without a release signature (see [Release signature](#release-signature)),
that check catches a corrupt, truncated, or mismatched download; it does not
protect against a compromised release. The queued ZIP is also bound to its
exact release version, canonical package path, and manifest when the update
transient is created. A later cache
refresh, unavailable release feed, mismatched package, or query-string URL
variant cannot bypass that binding. Non-Stonewright plugin downloads, including
wordpress.org packages, are left unchanged; the gate fail-closes only for
official Stonewright ZIPs or the Stonewright plugin basename.

Plugins → Stonewright → **View details** shows the GitHub release notes as
readable WordPress HTML. Raw HTML in a release body is treated as text, and
only HTTPS links are clickable.

An update runs schema migrations in place. It does not delete or reset existing
memory, user-created skills, audit history, content, Elementor data, store data,
or Stonewright settings.

### Release signature

Releases are signed from Stonewright 1.0.0-beta.17 on, the first version that
ships release public keys. From that version on:

- Each release has a fourth asset, `SHA256SUMS.txt.sig`: an Ed25519 signature
  of the exact bytes of `SHA256SUMS.txt`, made with the maintainer's release
  key. The release workflow signs in its protected `release` environment and
  stops instead of publishing an unsigned release.
- The updater of a version that ships keys downloads the signature with the
  manifest and checks it against the keys of the installed version, the active
  release key and an offline backup key, before it reads the manifest or
  downloads the ZIP. Someone who can replace release assets but holds no
  release key cannot make it install another ZIP.
- A missing, unavailable, malformed, or non-matching signature stops the update
  with `stonewright_update_signature_missing`,
  `stonewright_update_signature_unavailable`,
  `stonewright_update_signature_malformed`, or
  `stonewright_update_signature_invalid`.
  `stonewright_update_signature_unsupported` means the server cannot check
  signatures; WordPress ships a fallback for servers without the PHP sodium
  extension, so it should not appear. The messages name no key, signature, or
  server detail.
- A site on 1.0.0-beta.16.2 or earlier has no keys, so it installs
  1.0.0-beta.17 with the checksum check only. Every update after that is
  verified.

To check a release by hand, run this next to the downloaded assets:

```bash
sha256sum -c SHA256SUMS.txt
```

On a signed release, also check the signature from a checkout of the release
tag, with the paths of the downloaded files:

```bash
node scripts/release-signature.mjs verify --manifest path/to/SHA256SUMS.txt --signature path/to/SHA256SUMS.txt.sig
```

Releases published by the current release workflow also carry a GitHub build
provenance attestation for the plugin ZIP and the companion package; older
releases have none. It adds no release asset:

```bash
gh attestation verify stonewright-VERSION.zip --repo cosmincraciun97/stonewright-wp-mcp
```

## Update the local companion

In **Stonewright → Setup → Updates**, click **Check latest
companion**. The result compares:

- the installed WordPress plugin;
- the latest trusted GitHub release;
- the optional configured HTTP bridge, when WordPress can reach it.

This explicit check refreshes the official release immediately. Automatic
background checks remain cached to avoid unnecessary GitHub requests.

Local stdio runs inside the AI client, so WordPress cannot inspect or replace
that process directly. Use **Copy update prompt** to hand a credential-free
update request to the agent, or use **Download official companion** and verify
the linked SHA-256 manifest.

1. Open the private MCP configuration for the AI client.
2. Replace the old `stonewright-companion-VERSION.tgz` release URL with the URL
   from the current release. Keep credentials private; never paste them into an
   issue, chat, repository, or command saved in shell history.
   Installer-managed TOML/JSONC entries must remain an exact `npx` or
   `npx.cmd` invocation with one `--package`, one exact Stonewright package,
   and the `stonewright-mcp` executable in that order. Shell wrappers, extra
   packages, duplicate flags, and unrelated package strings are rejected.
   Duplicate `command`/`args` assignments, non-string array members, and
   ambiguous command values are also rejected without changing the file. The
   complete Codex TOML document is parsed before and after replacement, so a
   missing comma, duplicate definition, or malformed unrelated section blocks
   both config mutation and restart-receipt persistence. A valid replacement
   changes only the exact package string and preserves every surrounding byte.
   `stonewright connect update` JSON reports the previous and new package/version
   plus prefix/suffix hashes proving unrelated bytes were unchanged. It does not
   print backup paths, credentials, or config text.
3. Fully restart the AI client so the old companion process and cached tool
   list are gone.
4. Call `stonewright-task-start`, then `stonewright-setup-profile`,
   `stonewright-wordpress-mcp-status`, and
   `stonewright-client-surface-check` in that exact successful order. Confirm
   `companion_version` matches the installed plugin when using stdio,
   `expected_companion_package` is current, and
   `refresh_required_tool_names` is empty. The surface check must also report
   the required tool as client-visible; an empty refresh list alone is not
   update proof.

For alias-based stdio installs, prefer the versioned repair command over
editing a generic MCP block:

```bash
npx -y --package https://github.com/cosmincraciun97/stonewright-wp-mcp/releases/download/vVERSION/stonewright-companion-VERSION.tgz stonewright connect repair <alias> --client <client> --mode plugin-only
```

This reuses the existing credential reference, refreshes only the named client
entry, and makes the alias authoritative over stale inherited WordPress
environment values. Restart the client, then run `connect verify`; another
alias or `active_mode=direct` is a failed plugin-mode update, not success.
An explicit unknown alias clears inherited WordPress credential variables and
stops startup; it never falls through to whichever site was left in the
environment.
`--credential-env STONEWRIGHT_WP_APP_PASSWORD` remains valid: the selected
alias resolves that one value from a protected pre-clear snapshot, then writes
only the selected site's URL, username, and password back to the runtime.
The repair receipt is content-free: it confirms the server name, change/backup
state, support tier, and browser consent without printing the surrounding
private client configuration or absolute config/backup paths.
The verification receipt includes the companion version, active alias, exact
successful gateway sequence, process/catalog evidence, and
`refresh_required_tool_names`. A non-empty refresh list, saved/effective
mode-or-surface mismatch, stale catalog, or failed client visibility check is a
failed update until the exact remediation is completed and verification is
repeated.
Config mutation and receipt persistence use one transaction lock. A failed
registry write rolls back only when the config still has the updater's own
hash, so it cannot overwrite a newer concurrent edit or receipt.
Each TOML/JSONC config also has its own exclusive lock and an immediate
pre-rename hash comparison. A concurrent edit is preserved and the Stonewright
write is rejected; rollback applies the same comparison.

The plugin task-start payload uses WorkflowPreflight schema version 2 and
reports `saved_wordpress_mode` plus `effective_wordpress_mode`. The companion
accepts those plugin values as authoritative. Unsupported schemas, malformed
mode fields, MCP errors, and plugin validation failures still block sequence
recording and keep `startup_ready` false. Relist, mismatch, and setup `ok`
warnings stay visible and do not prevent recording the required verification
sequence.

The plugin JSON client catalog is authoritative. The companion catalog is
generated from it and contract-tested for OAuth support, default profile, and
relist behavior.

Direct mode keeps its private state under `~/.stonewright/`. Replacing the
companion package does not reset its memory, user-created skills, site
configuration, backups, or audit history. Plugin reinstall of a prior beta
must not delete OAuth grants, memory, skills, audit history, or Direct state.
OAuth schema changes in this line are additive; the previous beta tolerates
extra columns.

## Roll back, reinstall, or remove the plugin

Deleting the plugin keeps its data. A reinstall, or a rollback to an earlier
release, finds OAuth grants and keys, memory, user-created skills, audit
history, and settings as they were. The rescue helper is not data: deleting
the plugin from **Plugins**, or with `wp plugin uninstall`, also removes
`wp-content/mu-plugins/stonewright-rescue.php`, the must-use file the plugin
installed. `wp plugin delete` skips the uninstall step and leaves it. Deactivating the plugin leaves it in
place, where it does nothing until the plugin is active again. To roll back:

1. Make sure `STONEWRIGHT_REMOVE_ALL_DATA` is not defined as `true` (see
   below).
2. Deactivate the plugin, then delete it from **Plugins**.
3. Upload the earlier release ZIP and activate it.

WordPress runs the uninstall handler when it deletes the plugin; removing the
plugin folder by hand skips it and keeps all data.

To remove everything the plugin owns, define the constant as `true`, for
example in `wp-config.php`, before deleting the plugin:

```php
define( 'STONEWRIGHT_REMOVE_ALL_DATA', true );
```

Deleting the plugin then removes:

- every Stonewright database table: the audit log, the change ledger, incidents, memory, skills
  and their revisions, design directions and their versions, expertise packs
  and scorecards, knowledge candidates, and the OAuth clients, consents,
  authorization codes, access and refresh credentials, grant families, and
  rate-limit counters;
- every option whose name starts with `stonewright_`: settings, schema
  versions, locks, snapshots, and the OAuth signing and encryption keys, so
  every connected client has to sign in again after a reinstall;
- every transient whose name starts with `stonewright_` or `sw_cc_`;
- the scheduled events `stonewright_oauth_gc`, `stonewright_audit_retention`
  and `stonewright_change_ledger_prune`;
- the change journal files, the change history blobs and the kept copies of
  `php-execute` code in `uploads/stonewright-state/` (a file in those folders
  that Stonewright did not write stays);
- all of the above on every site of a multisite network, because deleting the
  plugin removes it for all of them.

Only the boolean `true` turns removal on. Any other value, or no constant at
all, keeps the data. Pages, posts, media, and other content on the site, the
files the plugin wrote (such as `wp-content/stonewright-sandbox/`), and the
companion's private state under `~/.stonewright/` are not touched. Remove the
constant again afterwards if the plugin may be installed on the site again.

### Removing Stonewright on a host with resource limits

Some shared hosts cap the processes, memory or CPU of one account, and deleting a
plugin with several thousand files from wp-admin can hit that cap halfway. On such
a host remove the plugin in this order:

1. Deactivate it (**Plugins**, or `wp plugin deactivate stonewright`). A deactivated
   plugin runs no code, so the removal that follows cannot leave a request running
   code from a folder that is half gone.
2. Delete it from WP-CLI with `wp plugin uninstall stonewright`. WP-CLI runs outside
   the web server's limits. (`wp plugin uninstall stonewright --deactivate` does both
   steps.) If the host also stops WP-CLI, delete the plugin's folder over SFTP, then
   delete `wp-content/mu-plugins/stonewright-rescue.php` by hand.

There are three ways to remove the plugin, and they leave different things behind:

| What | **Plugins** screen, or `wp plugin uninstall` | Folder deleted over SFTP, or `wp plugin delete` | The same as the first, with `STONEWRIGHT_REMOVE_ALL_DATA` set to `true` |
| --- | --- | --- | --- |
| Database tables, settings, OAuth clients and keys, memory, skills, audit history | Stay | Stay | Removed |
| Runtime state: lock rows, schema back-offs, cached compatibility and widget verdicts, the rescue helper's remembered state, the loopback probe cool-down, the site pressure measurement, Elementor editor baselines and save counts | Removed on deactivation and again at uninstall | Removed on deactivation; stays if the plugin was never deactivated | Removed |
| Scheduled events (`stonewright_oauth_gc`, `stonewright_audit_retention`, `stonewright_change_ledger_prune`) | Unscheduled on deactivation and again at uninstall, on every site of a network | Unscheduled on deactivation | Unscheduled |
| `wp-content/mu-plugins/stonewright-rescue.php` | Removed | Stays: delete it by hand | Removed |
| Change journal files, change history blobs and kept copies of `php-execute` code in `uploads/stonewright-state/` | Stay | Stay | Removed |

Runtime state is what Stonewright rebuilds on its own, so it goes with deactivation and
with every uninstall. Everything else stays unless the constant, or the command below,
asks for its removal. A site with a persistent object cache (Redis, Memcached) keeps its
transients (editor baselines, save counts, back-offs, the loopback cool-down) in that cache and not in
`wp_options`: Stonewright cannot list them, and they expire on their own, the baselines
within seven days.

When wp-config.php cannot be edited, `wp stonewright cleanup` does the work from the
command line while the plugin is still active:

```bash
wp stonewright cleanup                  # runtime state only; safe on a live site
wp stonewright cleanup --all-data --yes # every table, option, transient, event and state file
wp stonewright cleanup --all-data --yes --network # the same on every site of a network
```

`--all-data` removes what `STONEWRIGHT_REMOVE_ALL_DATA` removes at uninstall. It never
asks a question and refuses to run without `--yes`. It deactivates the plugin first,
because an active plugin creates its tables and OAuth keys again on the next request,
and it does not delete the plugin's files or the rescue helper: uninstall the plugin
afterwards with `wp plugin uninstall stonewright`. On a network the command acts on the
site selected with `--url`; `--network` makes it act on every site, and a plugin that is
active for the whole network is refused without it. The OAuth signing and
encryption keys go with the data, so every connected client has to sign in again after a
reinstall.

A request that started before the files were deleted can still reach a hook that runs
late. The change journal import (the hook that failed in the field), the rescue helper
check and the retention and clean-up events now check that the classes they need are
still on disk and return when they are not, instead of asking the autoloader for a file
that is gone. Other hooks of the plugin still load their classes when they run, so a
request that started before the folder was deleted can still fail on one of them.
Deactivating the plugin first, as above, is what makes the removal safe.

## Fresh install versus update

A genuinely new plugin installation creates the database schema with:

- zero memory rows;
- zero user-created skills;
- zero audit events.

Generic built-in skills and native rules are product assets, not site memory or
customer data, so they are available immediately. In Direct mode, a new
`~/.stonewright` state directory likewise starts with no user memory,
user-created skills, or audit events; packaged generic built-ins remain
available.

On an update the plugin refreshes its built-in skills and playbooks to the text
of the installed release on the first request, keeping the site's enable choices
and never touching a skill created or imported on the site. The companion
refreshes the built-in skills it copied to `~/.stonewright/skills/_builtin/` when
it starts: a copy nobody edited is replaced with the current text, and a copy you
edited is left alone. See [Skill packs](skills.md).

The first real operation may create an audit event. Setup or learning actions
create state only after the user or agent performs them.

## Credential rules

- Prefer OAuth for supported remote HTTP clients.
- Keep Application Passwords in private client configuration or a
  permission-restricted `~/.stonewright/sites.json`.
- The wp-admin client snippet can contain a newly generated one-time
  Application Password for direct private saving. The paste-to-agent prompt is
  always credential-free and uses placeholders.
- Never store secrets in memory, skills, audit examples, screenshots,
  changelogs, release notes, public issues, or tracked files.
