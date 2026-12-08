# Sandbox

**Stonewright → Custom code** is a file manager for PHP drafts stored in
`wp-content/stonewright-sandbox/`. Drafts are never auto-loaded — they only
run after an explicit admin activation step that writes the file into
`mu-plugins/` under a prefixed name.

Drafts and their backups are stored without a PHP extension, so no web server
can run them: a draft `slug.php` is the file `slug.draft`, and its backups are
`slug.<unix time>.bak`. Activation is the only step that produces executable
code.

The page has four tabs in its tab bar: Drafts, Library, Active (MU plugins) and Crash
recovery. Approvals (the custom-code approval page) is a separate page, linked from the band. The address is
`admin.php?page=stonewright-sandbox`, with `tab=drafts`, `library`, `mu-plugins` or
`crash-recovery`; the page was named Sandbox before, and the address did not change.

Sources:
- `plugin/includes/Admin/SandboxPage.php`
- `plugin/includes/Sandbox/SandboxFiles.php`
- `plugin/includes/Sandbox/StaticGuard.php`

Audit events are not duplicated inside Sandbox. Use the dedicated
**Stonewright → Activity → Audit log** page; old `?tab=audit` links show a short move
notice and a direct link there.

---

## File lifecycle

```
Draft (sandbox dir)
  │
  └──[Activate]──> Static analysis ──pass──> Active (mu-plugins copy)
                                   │
                                   └──fail──> Error displayed, draft untouched
Active
  ├──[Disable]──> Disabled (.disabled suffix on mu-plugins file)
  ├──[Deactivate]──> Draft only (mu-plugins copy removed)
  └──[Crash]──> Crashed (.crashed suffix via CrashRecovery shutdown handler)

Disabled
  └──[Enable]──> Active (suffix removed)

Crashed
  └──[Manual review required; file must be edited or deleted]
```

### Status meanings

| Status | Where the file lives | PHP loads it? |
|---|---|---|
| **Draft** | `wp-content/stonewright-sandbox/slug.draft` only | No |
| **Active** | Draft + `wp-content/mu-plugins/stonewright-sandbox-slug.php` | Yes, on every request |
| **Disabled** | Draft + `mu-plugins/stonewright-sandbox-slug.php.disabled` | No |
| **Crashed** | Draft + `mu-plugins/stonewright-sandbox-slug.php.crashed` | No |

### Filename rules

Filenames must match the pattern `^[a-z0-9_\-]+\.php$`; the file name field on
the page uses the same pattern. Uppercase letters, spaces, dots other than the
terminal `.php`, and path separators are all rejected. Maximum file size is
200 KB (204,800 bytes).

### Storage and web access

- Drafts are stored as `<name>.draft` and backups as `<name>.<unix time>.bak`.
  A backup is made before every write, edit, and rollback; the last ten are
  kept. Two backups made in the same second never share a name: the time of
  the later one moves on by a second. **Delete** removes the draft, all of its
  backups, and its `mu-plugins/` copies.
- Activation replaces the active copy in `mu-plugins/`. An active copy that is
  already there is first copied to `<name>.active.<unix time>.bak` in the
  sandbox folder (the last ten are kept, and **Delete** removes them with the
  draft); when that copy cannot be written the activation stops and the active
  copy stays as it is. These backups are not listed with the draft versions.
- The folder carries an `.htaccess` that denies every request on Apache 2.4
  (`Require all denied`) and 2.2 (`Order deny,allow` / `Deny from all`), a
  `web.config` that denies every request on IIS, and an `index.php` whose first
  statement is `defined( 'ABSPATH' ) || exit;`. The guard files are written again when one is missing
  and brought up to date the first time the folder is used after an update.
- A server that ignores `.htaccess` (nginx, PHP's built-in server) does not run
  these files, but it can still serve their text by URL. Deny the folder in the
  server configuration as well, for example `location /wp-content/stonewright-sandbox/ { deny all; }`
  on nginx.
- Activation runs the static analysis gate and then writes
  `mu-plugins/stonewright-sandbox-slug.php` with `defined( 'ABSPATH' ) || exit;`
  as its first statement (after any leading `declare` and `namespace`
  statements, on the opening line, so line numbers do not move). The active file
  stops at once when a web server runs it outside WordPress. A draft that opens
  with a `declare(...) { }` block cannot take that statement and is not
  activated.
- Elementor widget files written by the widget abilities are stored the same
  way (`widget-slug.draft`, pending ones as `widget-slug.pending.draft`); the
  widget loader reads them only inside WordPress, after the static analysis gate.
- The first time the folder is used after an update, drafts and backups written
  by earlier versions (`slug.php`, `slug.php.<time>.bak.php`,
  `widget-slug.pending.php`) are renamed to the current names. A file that
  cannot take its new name because the name is taken, and any other file in the
  folder that a web server could run as PHP, is renamed to `<name>.quarantined`
  (its `.php` becomes `_php`). Nothing is overwritten or deleted. Backups whose
  draft no longer exists are kept under the new name; **Delete** on that name
  removes them.

---

## Static analysis gate

Before a draft is copied to `mu-plugins/`, and again when a disabled file is
enabled or an earlier active copy is restored from the change history,
`StaticGuard::scan()` checks the source for dangerous constructs. Any match
returns a human-readable error and aborts the step. The blocked patterns are:

| Pattern | Detection method |
|---|---|
| `eval` keyword | PHP tokenizer (`T_EVAL`) |
| `assert(string)` | Regex heuristic on `assert\s*\(\s*['"]` |
| `create_function`, `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen`, `pcntl_exec`, and any `pcntl_*` or `posix_*` function | Tokenizer: the name (also as `\name`) followed by `(` |
| `call_user_func`, `call_user_func_array` | Same as above |
| File changes: `file_put_contents`, `unlink`, `rename`, `copy`, `mkdir`, `rmdir`, `chmod`, `chown`, `symlink`, `link`, `tempnam`, `move_uploaded_file`, and `fopen` with a write mode | Same as above; the mode is read from a literal argument |
| Network, sockets and mail: `curl_exec`, `curl_init`, `curl_multi_exec`, `curl_multi_init`, `fsockopen`, `pfsockopen`, `stream_socket_client`, `stream_socket_server`, `socket_create`, `socket_connect`, `mail`, `imap_open` | Same as above |
| Short-echo tag `<?=` | Regex |
| Backtick execution operator | Regex: backtick following whitespace/operator |
| `include`/`require` of `http(s)://` URLs, or with a path that is not a literal | Tokenizer + lookahead |
| Dynamic dispatch: a variable or expression in call position (`$fn(`), variable variables (`$$name`), `new $class`, `Closure::bind`, `Closure::bindTo`, `Closure::fromCallable`, an explicit `__invoke()` call, any `Reflection*` class | Tokenizer |
| `base64_decode` combined with any blocked function | Tokenizer: 50-token lookahead |

A method call named like a blocked function, a string literal and a namespaced
function of the same name are not flagged.

Static analysis does not catch every possible obfuscation; it is one layer in
a defence-in-depth strategy that also includes crash recovery and the
confirmation token.

### Confirmation token in production-safe mode

When `stonewright_mode` is `production-safe`, the sandbox MCP abilities that
change files (write, edit, activate, deactivate, disable or enable, and delete)
require a `confirmation_token` obtained from the
`stonewright/security-issue-confirmation-token` ability. Attempting the
call without a valid token returns an error. This forces a deliberate decision
rather than an accidental call. The buttons on this page are a person's own
action: they need `manage_options` and the page nonce, not a token. The library
actions (**Edit**, **Diff**, **Roll back**) also need `edit_plugins`.

The sandbox MCP abilities need both `edit_plugins` and `manage_options`, and
they refuse to change files while `DISALLOW_FILE_MODS` is set in `wp-config.php`.

---

## The pages

- **Drafts** lists the files with a status badge, size and modified time. **New file**
  opens a form (`?tab=drafts&new=1`), **Edit** a code field for one file
  (`&edit=<name>`). Activate, Deactivate, Disable and Enable are forms, one per row;
  Delete asks first in a dialog, and without script the Delete button submits the
  form as before. With no files the page says what sandbox files are and offers
  **New file**.
- **Library** has one toolbar: the kind of file (snippets, Elementor widgets,
  generated plugins), a category, a status and **Filter**. The address is the same as
  before (`library_tab=`, `category=`, `status=`). **Edit**, **Diff** and
  **Roll back** open as cards; a diff prints each line that differs twice, with a
  minus for the current draft and a plus for the pending version. The old address
  `page=stonewright-sandbox-library` opens the same content inside the shell.
- **Active** and **Crash recovery** are tables, or an empty state that says what the
  tab will show.
- **Approvals** (`page=stonewright-custom-code-approval`) is the human approval step.
  The warning that only a person approves is on every view. A proposal (a change to
  code, or the rollback of a WPCode or Code Snippets snippet) is shown as
  the exact candidate (path, language, risk, changed bytes, SHA-256, native gap) and a
  bounded diff, with one action, **Issue one-time grant**. The grant is shown once in
  a copy field and is never masked. Agents stop at the proposal: they open or submit
  this page only when you ask them to perform the approval step.

## Inline editor

Clicking **Edit** for any file opens an inline textarea below the table,
pre-populated with the draft's current contents. Saving posts to
`admin-post.php?action=stonewright_sandbox_save` with a valid nonce. The
handler calls `SandboxFiles::write()` which enforces size and name rules.

### Creating a new file

The **New file** button opens the form (`?tab=drafts&new=1`). Enter a filename (e.g.
`my-hook.php`) and initial contents, then click **Create file**. The new
draft appears in the table with status **Draft**.

---

## Crash recovery

A `register_shutdown_function` handler fires on fatal errors. If the fatal
trace references a file matching `mu-plugins/stonewright-sandbox-*.php`, the
handler:

1. Renames the file to `mu-plugins/stonewright-sandbox-slug.php.crashed`.
2. Logs the error to the Stonewright audit log.
3. Schedules an admin notice, shown to administrators on Stonewright's pages from the next page load.

The file is no longer loaded on subsequent requests. To recover, open the
draft in the editor, fix the error, and re-activate (which re-runs static
analysis before copying back to `mu-plugins/`).

---

## Stonewright sandbox vs other plugin sandboxes

Some plugins auto-load every file placed in a designated directory. Stonewright
deliberately does not. A file in `wp-content/stonewright-sandbox/` never
executes until an admin explicitly clicks **Activate**, the static analysis
gate passes, and (for an agent in production-safe mode) a confirmation token is provided.
This separation between "draft storage" and "execution" is intentional.
