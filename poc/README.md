# Local demo

A self-contained TYPO3 13.4 site with EXT:news, a delivery worker and a **fake NOVA**
service that follows the posting-service external API. Use it to develop and test the
extension without a NOVA account.

```bash
docker compose -f poc/docker-compose.yml up -d --build   # first start installs + seeds (~1 min)
```

| What | URL |
|---|---|
| TYPO3 backend | http://localhost:8080/typo3 · `admin` / `Nova-Poc-2026!` (local demo only) |
| Demo site ("Muster Reinigung GmbH") | http://localhost:8080/ |
| Fake NOVA (release test articles, see receipts) | http://localhost:4010/ |

The seed creates an example **service page** (`/leistungen/gebaeudereinigung`), an example
**news article** with image and category, and a NOVA connection pre-filled with the fake
NOVA credentials.

## Try it

1. **NOVA → Layouts → Start a layout.** Choose *Informative* + *News article* → pick
   "Fensterreinigung…" → in **Content rules**, hover or click the preview, adjust keep /
   NOVA writes / leave empty → **Save layout** → **Sync as informative default**.
2. Optionally do the same for *Service* + *Page with content elements* → "Gebäudereinigung".
3. In **fake NOVA**, release an article (type, draft/publish, image). It sends the signed
   webhook. The worker container picks it up within about 5 seconds.
4. Check the result in **NOVA → NOVA connection → Delivery log**, in fake NOVA's
   *Events received*, and on the site (drafts are hidden records and return 404 for guests).
5. **Re-announce** a delivery in fake NOVA: a new attempt is reported against the *same*
   TYPO3 record and no duplicate is created.

Reset everything: `docker compose -f poc/docker-compose.yml down -v`.

Browser smoke test of the editor flow (needs a fresh stack): `poc/e2e/run.sh`. Screenshots go to `poc/e2e/shots/`.

Setup-user checks (`poc/e2e/setup-user.mjs`): a non-admin user granted the NOVA modules, with a DB mount on the
news folder only, plus a second site it must not see. It checks what that user sees and that forged requests
(another site, an example outside its pages, an admin posting user, a changed service URL without secrets,
`storage_pid`) are refused. Seed the user, group and second site first (local test sites only), then run it in
the Playwright image like `run.sh`, with `TYPO3_PORT`, `TYPO3_HOST` and `OTHER_SITE_NEWS` (the other site's news uid).
`shared-news.mjs` checks (as admin) that a news layout for one site can use an example from a folder in another site's tree.
`group-modules.mjs` prints whether the NOVA modules appear in Backend user groups → Modules (`LIST_PATH=content/records` on TYPO3 14).

Unit tests: `composer install && vendor/bin/phpunit` in the repository root.

## Client-style install tests

`poc/install-test/` installs the **published** extension the way a client would, with no live-mounted source:

- **TYPO3 14 LTS, Composer:** `composer require inspace/nova-typo3` from Packagist.
  Backend http://localhost:8114/typo3, fake NOVA http://localhost:4114.
- **TYPO3 13.4, classic mode, MariaDB:** the release ZIP, uploaded in the Extension Manager by
  `upload-zip.mjs`. Backend http://localhost:8113/typo3, fake NOVA http://localhost:4113.

Both use a restricted, non-admin posting user (`nova`) seeded by `nova:poc:seed`.

```bash
docker compose -f poc/install-test/docker-compose.yml up -d --build
NOVA_SOURCE=local docker compose -f poc/install-test/docker-compose.yml up -d --build t14   # test the working copy on TYPO3 14
```

