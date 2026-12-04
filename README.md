# NOVA Publishing for TYPO3

Connects a TYPO3 site to **NOVA**, InSpace's AI content service. Editors decide inside TYPO3
how NOVA content fills an existing design. NOVA then delivers articles, which the extension
writes as news records (EXT:news) or pages: as hidden drafts, or published if you allow it.

Using this extension requires a NOVA subscription and a written license agreement with
LUNA B.V. NOVA issues the connection credentials during onboarding.

## Requirements

- TYPO3 **13.4 LTS** or **14**, PHP 8.2+, with the Scheduler system extension
- EXT:news for news destinations (optional; pages work without it)
- The site must accept a public `POST https://<site>/_nova/posting/ready` and reach NOVA over HTTPS
- A way to run the delivery command every minute (Scheduler cron)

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
     - *Access Lists → Allowed excludefields:* all fields of those five tables.
     - *Mounts and Workspaces:* DB mount = the site's root page; file mount = a mount on
       `fileadmin/nova/` (NOVA stores delivered images there) with read, add and write file rights.
   - **Page permissions** (Web → Access), for this group:
     - news storage folder: *Show page* + *Edit content*;
     - parent page for new pages (only if NOVA creates pages): *Show page* + *Edit page* + *Create pages* + *Edit content*.
   - **Backend user** `nova` in that group, with *Mount from groups* for DB and file mounts.
     TYPO3 creates new users **disabled**: untick *Disable*, or NOVA reports that the posting user is
     missing or disabled.
2. **NOVA → NOVA connection** (admins):
   - Enter the service URL, NOVA site ID, API token and webhook signing secret you received from NOVA.
   - Choose the posting user. Draft or publish follows each article's setting in NOVA, like the
     WordPress plugin; NOVA's demo test articles always stay drafts.
   - Give NOVA the **ready webhook URL** shown on this screen.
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
  records that new content is ready. Content is fetched by the extension itself.
- Both NOVA modules (NOVA connection and Layouts) are for admins only.
- The extension only talks to NOVA over **https**, and it downloads delivered images only from public
  https addresses: never from the site's own network (localhost, private ranges, cloud metadata).
- Content is written as the posting user, so TYPO3's own access rights apply. Existing records are
  never overwritten. An occupied URL stops the delivery and is reported to NOVA.
- No credentials are part of this extension. They are entered per site and stored encrypted with
  the installation's encryption key.

## Development

A local demo with a fake NOVA service is in [poc/](poc/README.md). It runs NOVA on plain http inside Docker,
so its containers set `NOVA_PUBLISHING_ALLOW_PRIVATE_HOSTS=1`. Never set that variable on a real site.

## License

Proprietary. Copyright (c) 2026 LUNA B.V. All rights reserved. See [LICENSE.txt](LICENSE.txt).
