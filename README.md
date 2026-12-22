# NOVA Publishing for TYPO3

Connects a TYPO3 site to **NOVA**, InSpace's AI content service. Editors decide inside TYPO3
how NOVA content fills an existing design. NOVA then delivers articles, which the extension
writes as news records (EXT:news) or pages: as hidden drafts, or published if you allow it.

Using this extension requires a NOVA subscription and a written license agreement with
LUNA B.V. NOVA issues the connection credentials during onboarding.

## Requirements

- TYPO3 **13.4 LTS** or **14**, PHP 8.2+, with the Scheduler system extension. Classic (ZIP) installs need
  TYPO3 13.4.31 / 14.3.3 or newer: older releases ship a typo3/html-sanitizer with known XSS bypasses, and
  the extension then refuses to save rich text
- EXT:news for news destinations (optional; pages work without it)
- The site must reach NOVA over HTTPS
- A way to run the delivery command every minute (Scheduler cron)
- Optional: a public `POST https://<site>/_nova/posting/ready` (the ready webhook). Without it, use
  [Polling only](#settings)

## Install

**Composer mode** ([Packagist](https://packagist.org/packages/inspace/nova-typo3)):

```bash
composer require inspace/nova-typo3
vendor/bin/typo3 extension:setup
```

**Classic mode:** download `nova_publishing_<version>.zip` from this repository's
[Releases](https://github.com/InSpace-GEO/nova-posting-typo3-extension/releases). In
**Admin Tools → Extensions** (TYPO3 asks you to confirm your password), click **Upload Extension**
and choose the ZIP. TYPO3 installs and activates it, together with the Scheduler if needed.

**Updates** come as new releases: `composer update inspace/nova-typo3` (Composer mode), or upload
the new ZIP in **Admin Tools → Extensions** with *Overwrite* ticked (classic mode). Then flush all
caches (**Admin Tools → Maintenance → Flush TYPO3 and PHP Cache**, or `typo3 cache:flush`). Until then,
TYPO3 keeps using its compiled copy of the old version and NOVA deliveries wait; nothing is lost.

## Set up

1. **Posting user.** NOVA writes as a normal backend user, so TYPO3's own permissions apply.
   Create it like this (admin rights are not needed):
   - **Backend group** "NOVA posting" (System → Backend Users → Backend user groups):
     - *Access Lists → Tables (listing and modify):* News, Page Content, Page, File Reference, Category.
     - *Access Lists → Allowed excludefields:* all fields of those five tables. At least *hidden* (Page,
       News) is required: without it NOVA can't save drafts and refuses the delivery.
     - *Mounts and Workspaces:* DB mount = the site's root page (never the page tree root, and nothing in
       another site); file mount = a mount on
       `fileadmin/nova/` (NOVA stores delivered images there) with read, add and write file rights.
   - **Page permissions** (Web → Access), for this group:
     - news storage folder: *Show page* + *Edit content*;
     - parent page for new pages (only if NOVA creates pages): *Show page* + *Edit page* + *Create pages* + *Edit content*.
   - **Backend user** `nova` in that group, with *Mount from groups* for DB and file mounts.
     TYPO3 creates new users **disabled**: untick *Disable*, or NOVA reports that the posting user is
     missing or disabled.
2. **NOVA → NOVA connection** (admins, or a setup user, see below):
   - Enter the service URL, NOVA site ID and API token you received from NOVA, and the webhook signing
     secret if you use the ready webhook.
   - Choose the posting user. Admins and system maintainers are never offered (see [Security](#security)
     for the full rules).
   - Draft or publish follows each article's setting in NOVA, like the WordPress plugin. NOVA's demo
     test articles always stay drafts. To keep everything a draft, turn on [Draft only](#settings).
   - Give NOVA the **ready webhook URL** shown on this screen, or turn on [Polling only](#settings).
   - With several sites in one install, set up one connection per TYPO3 site.
3. **Delivery job.** In **Scheduler**, add the task *Execute console commands* → `nova:deliveries:run`,
   running every minute. Make sure the Scheduler itself runs from cron:
   `* * * * * vendor/bin/typo3 scheduler:run` (classic mode: `typo3/sysext/core/bin/typo3 scheduler:run`).
4. **NOVA → Layouts → Start a layout:**
   1. Pick a NOVA content type and a destination (news article or page).
   2. Choose an existing record as the example design.
   3. For each field, choose: keep the example's content, let NOVA write it, or leave it empty.
      Kept values, such as the news category, are copied to every delivered item.
   4. Save, then **Sync**.
5. **Test.** Ask NOVA for a test article as a draft. It arrives as a hidden record; check it in
   the News or Page module and in **NOVA → NOVA connection → Delivery log**, then publish it.

## Letting someone else set it up (setup user)

An admin can let a normal, non-admin backend user (for example your NOVA contact) do steps 2, 4
and 5, so no admin account has to be shared. Installing, the posting user and the Scheduler stay
with the admin.

1. **Backend group** "NOVA setup":
   - *Modules:* NOVA Layouts and NOVA connection; plus List ("Records" in TYPO3 14) to check delivered drafts.
   - *Access Lists → Tables (listing):* News, Page, Page Content, Category.
   - *Mounts:* DB mount = the root page of each site to set up (this decides which sites they see),
     plus the news storage folder if it lies outside those sites.
2. **Page permissions** (Web → Access) on those pages: the setup user needs *Show page*. Give it
   through *Everybody → Show page* and keep the owner group "NOVA posting": a page has one owner
   group, and taking it away from "NOVA posting" stops deliveries.
3. **Backend user** in that group, with *Mount from groups*. Disable or delete it when setup is done.

The setup user only sees TYPO3 sites that contain one of their DB mounts, and only chooses example
records on pages they may show. News examples may come from any storage folder, so one folder shared
by several sites works. A setup user can't choose themselves as the posting user, and only chooses users
whose DB mounts lie inside their own DB mounts (see [Security](#security)). To limit the choice further, set
[Posting user groups](#settings).

## Settings

**Admin Tools → Settings → Extension Configuration → nova_publishing.** Only system maintainers can
change these, so a setup user cannot. They apply to every site in the installation.

| Setting | Default | Effect |
|---|---|---|
| **Draft only** | off | Every NOVA item is saved as a hidden draft, whatever NOVA asks for. An editor publishes it in TYPO3. |
| **Posting user groups** | empty | Comma-separated backend group UIDs (numbers, e.g. `4,7`). When set, only users directly in one of these groups can be posting users, chosen by anyone (admins too); deliveries check it again. Anything that is not a UID (a group name, a typo) allows nobody and shows an error on the connection screen. |
| **Polling only (webhook off)** | off | The ready webhook URL is switched off: TYPO3 answers it like any unknown page. The delivery job then asks NOVA for new content on every run (every minute with the Scheduler cron), and waits as long as NOVA asks when it is busy. Without this setting, the job relies on the webhook and checks NOVA on its own only every 15 minutes. The webhook signing secret is not needed. |

If these settings can't be read at all, the extension behaves as if *Draft only* and *Polling only* were on
and nobody can be a posting user, until they are fixed.

## When an item is not written

NOVA → NOVA connection → **Delivery log** shows every item NOVA sent. Items that TYPO3 refused are
marked **failed**, with TYPO3's own reason (for example missing permissions for the posting user, or
another extension that blocked the save). NOVA receives the same reason as *publication failed*.
**Site details** on the same screen lists the TYPO3 and PHP version and the installed extensions;
copy it when you contact NOVA support. It stays on your site and is not sent to NOVA.

## How it works

```
NOVA ──signed content.ready──▶ /_nova/posting/ready      (verified, recorded, 202)
Scheduler: nova:deliveries:run
  └─ fetch new deliveries, verify each snapshot (sha256 ETag over the exact bytes)
  └─ write the news record or page as the posting user, following the synced layout
  └─ report received / published / failed back to NOVA (persisted and retried)
```

## Security

- The webhook only accepts notifications signed with your site's secret, within a short time window,
  for your NOVA site. It is the only endpoint that works without a TYPO3 login, and it only
  records that new content is ready. Content is fetched by the extension itself. Without a stored
  secret it accepts nothing, and *Polling only* switches it off completely.
- The NOVA modules are for admins and for users an admin explicitly grants them to, limited to
  their own sites and pages.
- **Posting user.** It can never be an admin, a system maintainer, a CLI user, a disabled user or the
  user who chooses it, and never a user with a DB mount on the page tree root. A user who is not an admin
  can only choose users whose DB mounts (their own and, with *Mount from groups*, their groups') all lie
  inside their own DB mounts: the same pages or below them. *Posting user groups* limits the choice to
  members of those groups. The list on the connection screen and the save use the same check. Every
  delivery checks the posting user again: enabled, not an admin, system maintainer or CLI user, in
  *Posting user groups* if set, and no DB mount on the page tree root or in another TYPO3 site than the
  connection's. The connection screen shows when a delivery would be refused for one of these reasons.
- **Sites.** In an installation with several sites, a delivery only uses layouts of the TYPO3 site its
  connection belongs to, and a new page is only created inside that site. This is checked on every
  delivery, not only on the layout screens.
- **Imported content is cleaned before it is saved.** Rich text keeps only article markup: headings,
  paragraphs, lists, emphasis, quotes, code, tables, figures, links (http, https, mailto, tel or relative)
  and images (https only). Scripts, iframes, forms, SVG, `style` and `class` attributes, event handlers and
  `javascript:` or `data:` URLs are removed. This uses typo3/html-sanitizer, the library TYPO3 core uses,
  and does not depend on the site's RTE or frontend settings. Prefixed attributes (such as `xlink:href`)
  and namespace declarations are removed as well. Plain-text fields get no markup at all, including
  markup hidden in HTML entities; a plain "<" in text (as in "Kinder <6 Jahre") stays. Images are checked by their content, not only by the type the
  server declares, and must be a type TYPO3 accepts (`GFX/imagefile_ext`).
- **Publishing control.** *Draft only* keeps every item hidden until an editor publishes it in TYPO3.
  If the posting user may not edit the *hidden* field, a draft delivery is refused rather than saved
  visible, and after every save the extension checks that a draft really is hidden.
- After a change of service URL or NOVA site ID, the API token and secret must be entered again.
- **Outgoing requests.** The extension only talks to NOVA over **https**, and only to a service URL whose
  host resolves to public addresses (no "?" or "#" in it). Delivered images are downloaded only from public
  https addresses. Neither ever goes to the site's own network (localhost, private ranges, cloud metadata,
  including IPv6 forms of those addresses), and each connection is pinned to the address that was checked.
- Content is written as the posting user, so TYPO3's own access rights apply. Existing records are
  never overwritten. An occupied URL stops the delivery and is reported to NOVA.
- No credentials are part of this extension. They are entered per site and stored encrypted with
  the installation's encryption key.

## Development

A local demo with a fake NOVA service is in [poc/](poc/README.md). It runs NOVA on plain http inside Docker,
so its containers set `NOVA_PUBLISHING_ALLOW_PRIVATE_HOSTS=1`. Never set that variable on a real site.

## License

Proprietary. Copyright (c) 2026 LUNA B.V. All rights reserved. See [LICENSE.txt](LICENSE.txt).
