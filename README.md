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

**Composer mode:** add this repository to the project's `composer.json` once:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/InSpace-GEO/nova-typo3-extension" }
]
```

Then install it:

```bash
composer require inspace/nova-typo3
vendor/bin/typo3 extension:setup
```

**Classic mode:** download `nova_publishing_<version>.zip` from this repository's
[Releases](https://github.com/InSpace-GEO/nova-typo3-extension/releases), then upload it in
**Admin Tools → Extensions → Upload Extension** and activate *NOVA Publishing*.

**Updates** come as new releases: `composer update inspace/nova-typo3` (Composer mode), or upload
the new ZIP and overwrite the existing extension (classic mode).

## Set up

1. **Posting user.** Create a backend user, for example `nova`, with access to:
   - the page or news storage folder where NOVA content goes,
   - a file storage folder for images.
   All content is written through TYPO3's DataHandler as this user, so its permissions apply.
2. **NOVA → NOVA connection** (admins):
   - Enter the service URL, NOVA site ID, API token and webhook signing secret you received from NOVA.
   - Choose the posting user, and draft-only or draft-and-publish.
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
- The NOVA connection screen is for admins only. The Layouts module needs explicit module access.
- Content is written as the posting user, so TYPO3's own access rights apply. Existing records are
  never overwritten. An occupied URL stops the delivery and is reported to NOVA.
- No credentials are part of this extension. They are entered per site and stored encrypted with
  the installation's encryption key.

## Development

A local demo with a fake NOVA service is in [poc/](poc/README.md).

## License

Proprietary. Copyright (c) 2026 LUNA B.V. All rights reserved. See [LICENSE.txt](LICENSE.txt).
