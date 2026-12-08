# Navigation and page layout

Two things list the Stonewright pages: the WordPress sidebar and the **band** at the top of
every Stonewright page. Under **Stonewright** in the sidebar the pages are grouped into six
hubs. A hub is a set of pages that share a landing page and a group of links in the band.

| Hub (sidebar name) | Pages |
| --- | --- |
| Overview | Overview |
| Setup | Setup, Troubleshoot |
| AI Abilities | AI Abilities |
| Knowledge | Skills, Memory, Context, Design, Prompt library |
| Custom code | Custom code (Drafts, Library, Active and Crash recovery tabs), Code approval |
| Activity | Audit log, Block queue, Changes (History, Rescue) |

Pages with their own guide: [Troubleshoot](troubleshoot.md), [Memory](memory.md),
[Context](context.md), [Design](design.md), [Audit log](audit-log.md) and [Changes](changes.md).

Page addresses did not change: every `page=stonewright-...` link and bookmark still
opens the same page. The Custom code tabs use the `tab` values the Sandbox page
already had (`drafts`, `library`, `mu-plugins`, `crash-recovery`); Code approval is its
own page.

Sources:
- `plugin/includes/Admin/MenuRegistry.php` (the hubs, tabs, titles and order)
- `plugin/includes/Admin/MenuOrder.php` (orders and names the sidebar entries, and adds the warning count)
- `plugin/includes/Admin/AdminScreens.php` (which screens are Stonewright's)
- `plugin/includes/Admin/AdminWarnings.php` (how many warnings the current user would see)
- `plugin/includes/Admin/AdminShell.php` (the frame every page is printed in)
- `plugin/includes/Admin/Ui/Band.php` (the band)

## The sidebar

The entries are ordered by hub. The first page of a hub carries the hub's name
(Overview, Setup, AI Abilities, Knowledge, Custom code, Activity) and the others keep
their own (Troubleshoot, Memory, Context, Design, Prompt library, Code approval,
Changes). The top-level **Stonewright** entry opens the Overview. **Rescue** has no entry of its own:
it is the second tab of **Changes** (History, Rescue), and it keeps its own address,
`page=stonewright-rescue`, which opens the same page with the Changes entry marked. The **Block queue** has
no sidebar entry: it is a page of the Activity hub that the band links to, and the link
from `stonewright-blocks-finalizer-url` opens it. Editors who can edit posts can open it.

A page that is still changing (Troubleshoot, Context, Design and Changes) shows a small **EXP**
marker after its name. The Changes entry also shows a count in WordPress's own bubble when changes
need attention, with the words "needing attention" for screen readers. While the pointer is over the marker, a tooltip to its right says
"This feature is experimental." It appears at once, and also in the folded sidebar's flyout
and in the mobile menu. The marker cannot be focused; screen readers read the same words as
part of the entry.

The top-level **Stonewright** entry shows the same bubble with a number while a warning is waiting for you, for
example "2", with the words "2 warnings" for screen readers. Stonewright's warnings show on its own pages only (see
Notices), so the number is how you notice one from another screen. It counts the warnings you would see on a
Stonewright page: a warning that needs a capability you do not have is not counted, and a blocked-MCP-route warning
you dismissed is not counted for you. There is no bubble when nothing is waiting, and none while the sidebar entry is
hidden by the **Show in admin menu** setting in Setup, Settings. The admin bar indicator stays either way.

## The band

The band is a dark panel across the top of every Stonewright page, above the page header.
It shows the Stonewright mark and name, then one link to every page, in the order of the
sidebar, in groups by hub. A hub with two or more links shows its name in capitals and a
thin rule in front of its links (Setup, Knowledge, Custom code, Activity); Overview and AI
Abilities are single links and have neither. Someone who cannot open a page does not see its
link.

- The link for the page that is open is highlighted and marked as the current page, on any
  of that page's tabs.
- A link shows a number when something needs attention: open incidents on Audit log, queued
  or failed block changes on Block queue, changes needing a rollback or a new health check on Changes
  (the same number is on its Rescue tab). Screen readers also read what the number counts.
- A page that is itself the tab of another page (Rescue at `page=stonewright-rescue`) has no link of
  its own: the link of its parent (Changes) is the one marked as the current page, and its tab bar
  is the parent's, with the Rescue tab marked.
- A page that is still changing (Troubleshoot, Context, Design, Block queue and Changes) has a small
  raised **EXP** marker on its link. Pointing at the link, or moving the keyboard to it, shows
  the tooltip "This feature is experimental." above the link. **Escape** closes it. Screen
  readers read the same words as part of the link.
- On a narrow screen the links wrap onto more rows; at 400 pixels and below each group is
  a row and the group names and rules are hidden.

The band scrolls with the page; nothing about it is sticky. The Stonewright sign-in consent
screen has no band.

## The page frame

Every page starts the same way:

1. A **skip link**, the first stop for the keyboard, that jumps past the band and the
   header to the content.
2. The **band**, as above.
3. The **page header**: the page's one `h1`, a one-line explanation, and on the right the
   page's status and main action.
4. A **tab bar**, only on a page that has tabs of its own. Custom code has Drafts, Library,
   Active and Crash recovery; the current tab is marked. The tab bar does not list other pages:
   the band does. Setup's four views (Get started, Settings, Connections, Updates) are tabs
   inside the page.
5. The page's own content.

## Notices

- Stonewright's own warnings show on Stonewright's pages only: the **Stonewright** page and every page
  under its menu (the Rescue page included, in any language of the menu). They no longer show on the
  Plugins screen, the Dashboard or other WordPress screens. The pages that are not in the menu (the
  sandbox library and the block queue) are not counted as Stonewright pages for this. These warnings are:
  production environment with a mode that is not production-safe, a sandbox file that crashed, a second
  installed copy of Stonewright, missing OAuth keys, a blocked MCP route, a changed domain, and a rescue
  helper that could not be installed. The count on the sidebar entry (see above) tells you one is waiting.
- Two warnings are printed while Stonewright cannot run, so no Stonewright page exists: the requirements
  (PHP and WordPress version) are not met, and a second copy of Stonewright is active. They show on the
  Plugins screen. The rescue safe mode banner, with its **Leave safe mode** link, is part of the rescue
  helper and stays on every admin screen while safe mode is on.
- A notice a Stonewright page prints in its own content stays where the page printed
  it. Nothing moves it, folds it or removes it on a timer.
- Notices that WordPress and other plugins print stay where WordPress places them,
  directly under the page header, drawn the way WordPress draws them.
- When more than three of those arrive, they fold into one disclosure titled with
  what it holds, for example "Other WordPress notices: 1 error, 3 notices". It
  starts open whenever it holds an error or a warning.
- An error never disappears by itself.

## Help

Every Stonewright page has two tabs under the **Help** button at the top right:
**What is this page?** (what the page is for, which group it belongs to and its
neighbours) and **Glossary** (Abilities, Skills, Memory, Context, Design direction,
Sandbox).

## From the Plugins screen and after activation

- The Stonewright row on **Plugins** shows **Overview** and **Setup** links before
  **Deactivate**, and a **Docs** link among the row details.
- After the first activation on a site, WordPress opens the Overview once. It does
  not redirect after a bulk activation, in the network admin, for people who cannot
  manage options, or on a site that has already chosen whether Stonewright is on.
  A WP-CLI command is never redirected. After `wp plugin activate`, the first admin
  page opened in a browser within a minute goes to the Overview.

## For developers

A page registers itself once, from its own class, before the `admin_menu` hook
finishes:

```php
MenuRegistry::add( 'stonewright-example', __( 'Example', 'stonewright' ), 'activity', [
	'order'      => 40,
	'beta'       => true,
	'capability' => 'manage_options',
	'lede'       => __( 'One sentence about the page.', 'stonewright' ),
] );
```

and prints itself with `AdminShell::open( 'stonewright-example', [ 'actions' => $html ] )`
and `AdminShell::close()`. The title, the explanation, the band link and the tab bar come from
the registry unless the page passes its own. `beta` puts the EXP marker on the page's band
link and sidebar entry. A page that is a view of another registered page passes `current`, the
slug of the page whose band link is marked. A page must not print its own `h1`.
