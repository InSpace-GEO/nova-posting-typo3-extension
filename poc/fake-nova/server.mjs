// Fake NOVA posting-service for local PoC only. No dependencies (Node 20+).
// Implements the connector-facing subset of posting-service's external API
// closely enough to exercise a connector:
//   deliveries feed + snapshot (ETag over exact bytes, X-Nova-Attempt-Id), events,
//   templates (V1) and template-defaults with revision ETags, signed content.ready webhook.
// Plus a tiny admin UI at / to release test articles. State lives in /data/state.json.
import { createServer } from 'node:http';
import { createHash, createHmac, randomUUID, timingSafeEqual } from 'node:crypto';
import { existsSync, readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { deflateSync } from 'node:zlib';

const PORT = Number(process.env.PORT ?? 4010);
const SITE_ID = process.env.NOVA_SITE_ID ?? '5e1f0c2a-7b3d-4c8e-9f10-2a3b4c5d6e7f';
const TOKEN = process.env.NOVA_TOKEN ?? 'nova_pk_local_poc_token_do_not_use_elsewhere';
const SECRET = process.env.NOVA_WEBHOOK_SECRET ?? 'local-poc-webhook-secret';
const WEBHOOK_URL = process.env.NOVA_WEBHOOK_URL ?? 'http://typo3/_nova/posting/ready';
const PUBLIC_BASE = process.env.NOVA_PUBLIC_BASE ?? `http://fake-nova:${PORT}`; // as seen from TYPO3
const STATE_FILE = process.env.STATE_FILE ?? '/data/state.json';

const empty = () => ({ seq: 0, feed: [], deliveries: {}, events: {}, templates: {}, defaults: { revision: 0, defaults: {}, routes: [] }, webhooks: [] });
let state = existsSync(STATE_FILE) ? JSON.parse(readFileSync(STATE_FILE, 'utf8')) : empty();
const save = () => { mkdirSync(STATE_FILE.replace(/\/[^/]+$/, ''), { recursive: true }); writeFileSync(STATE_FILE, JSON.stringify(state, null, 1)); };
const now = () => new Date().toISOString();
const sha256 = (s) => createHash('sha256').update(s).digest('hex');

// ---------- helpers ----------
const send = (res, status, body, headers = {}) => {
  const bytes = typeof body === 'string' ? body : JSON.stringify(body);
  res.writeHead(status, { 'content-type': 'application/json', ...headers });
  res.end(bytes);
};
const error = (res, status, code, message) => send(res, status, { error: { code, message } });
const readBody = (req) => new Promise((resolve) => { const c = []; req.on('data', (d) => c.push(d)); req.on('end', () => resolve(Buffer.concat(c).toString('utf8'))); });
const authorized = (req) => {
  const got = Buffer.from(req.headers.authorization ?? '');
  const want = Buffer.from(`Bearer ${TOKEN}`);
  return got.length === want.length && timingSafeEqual(got, want);
};
const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
const cursorOf = (seq) => Buffer.from(`c:${seq}`).toString('base64url');
const seqOf = (cursor) => { const m = /^c:(\d+)$/.exec(Buffer.from(cursor, 'base64url').toString()); return m ? Number(m[1]) : null; };

// ---------- template helpers ----------
const SOURCE_FIELDS = ['title', 'meta_description', 'h1', 'content', 'top_content', 'bottom_content', 'image_url', 'image_urls', 'image_alt', 'url', 'page_type_frontend', 'language', 'author_name'];
function validateTemplateInput(t) {
  if (!t || typeof t !== 'object') return 'body must be an object';
  for (const k of ['name', 'page_type', 'definition', 'mapping', 'enabled']) if (!(k in t)) return `missing ${k}`;
  if (!/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/.test(t.page_type)) return 'invalid page_type';
  if (t.definition.version !== 1 || t.mapping.version !== 1) return 'this fake only supports V1 templates';
  const ids = new Set();
  for (const f of t.definition.fields ?? []) {
    if (!/^[a-z][a-z0-9_]*$/.test(f.id) || !['text', 'rich_text', 'image', 'list'].includes(f.kind) || typeof f.required !== 'boolean') return `invalid field ${JSON.stringify(f)}`;
    ids.add(f.id);
  }
  for (const m of t.mapping.fields ?? []) {
    if (!ids.has(m.field_id) || !SOURCE_FIELDS.includes(m.source_field)) return `invalid mapping ${JSON.stringify(m)}`;
  }
  return null;
}
const templateEtag = (t) => `"${t.revision}"`;

// ---------- release a delivery ----------
function release(form) {
  const h1 = form.h1 || 'Testartikel';
  const top = `<p>${esc(form.intro || 'Kurze Einleitung zum Artikel.')}</p>`;
  const bottom = form.body || '<h2>Zwischenüberschrift</h2><p>Erster Absatz mit <a href="/kontakt">einem Link</a>.</p><ul><li>Punkt eins</li><li>Punkt zwei</li></ul>';
  const slugify = (s) => s.toLowerCase().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss')
    .normalize('NFKD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
  const slug = form.url || '/blog/' + slugify(h1);
  const image = form.image === 'none' ? '' : `${PUBLIC_BASE}/images/sample-${Date.now()}.png`;
  const source = {
    title: form.title || `${h1} | SEO-Titel`,
    meta_description: form.meta_description || `Meta-Beschreibung für ${h1}.`,
    h1,
    content: `<h1>${esc(h1)}</h1>${top}${bottom}`,
    top_content: top,
    bottom_content: bottom,
    image_url: image,
    image_urls: image ? [image] : [],
    image_alt: image ? (form.image_alt || `Bild zu ${h1}`) : '',
    url: slug,
    author_name: form.author_name || 'NOVA Redaktion',
    page_type_frontend: form.page_type || 'informative',
    language: 'de',
  };
  const pageType = form.page_type || 'informative';
  const templateId = state.defaults.defaults[pageType];
  const template = templateId ? state.templates[templateId] : null;
  let configuration = null;
  let content = { ...source };
  delete content.page_type_frontend; delete content.language; // not part of the template-less content keys
  if (template && template.enabled && !template.retired_at) {
    configuration = {
      id: template.id, name: template.name, page_type: template.page_type, revision: template.revision,
      fields: template.definition.fields.map((f) => ({ id: f.id, label: f.label, value_type: f.kind, required: f.required })),
      groups: [],
    };
    content = {};
    for (const m of template.mapping.fields) {
      const v = source[m.source_field];
      if (v !== undefined && v !== '') content[m.field_id] = v;
    }
  }
  const contentItemId = String(10000 + state.seq + 1);
  const versionId = String(90000000 + state.seq + 1);
  const sourceSha = sha256(JSON.stringify(source));
  const delivery = {
    id: randomUUID(), site_id: SITE_ID, client_id: 'poc-client', domain_id: 'poc-domain',
    url_id: String(5000 + state.seq + 1), url: slug, page_type_frontend: pageType, language: 'de',
    content_item_id: contentItemId, content_item_version_id: versionId, version_number: 1, source_sha256: sourceSha,
    publication_status: form.publication_status === 'publish' ? 'publish' : 'draft',
    upload_date: now(), configuration, content,
  };
  // Pretty-printed on purpose: connectors must hash the exact bytes, not a re-serialization.
  const bytes = JSON.stringify(delivery, null, 2);
  state.deliveries[delivery.id] = { bytes, attempt_id: randomUUID(), released_at: now(), status: 'released' };
  announce(delivery.id);
  save();
  notify(contentItemId);
  return delivery;
}
function announce(deliveryId) {
  const d = JSON.parse(state.deliveries[deliveryId].bytes);
  state.seq += 1;
  state.feed.push({ seq: state.seq, id: deliveryId, content_item_version_id: d.content_item_version_id, source_sha256: d.source_sha256, created_at: now() });
}
async function notify(contentId) {
  const body = JSON.stringify({ event: 'content.ready', content_id: contentId, site: SITE_ID, version: 1 });
  const ts = String(Math.floor(Date.now() / 1000));
  const sig = 'sha256=' + createHmac('sha256', SECRET).update(`${ts}.${body}`).digest('hex');
  const entry = { at: now(), url: WEBHOOK_URL, status: null };
  try {
    const r = await fetch(WEBHOOK_URL, { method: 'POST', redirect: 'manual', signal: AbortSignal.timeout(10000), headers: { 'content-type': 'application/json', 'user-agent': 'NOVA-Posting-Service (fake)', 'x-nova-timestamp': ts, 'x-nova-signature': sig }, body });
    entry.status = `${r.status} ${(await r.text()).slice(0, 200)}`;
  } catch (e) { entry.status = `error: ${e.message}`; }
  state.webhooks.unshift(entry); state.webhooks = state.webhooks.slice(0, 20); save();
}

// ---------- events ----------
const EVENT_FIELDS = ['event_id', 'kind', 'site_id', 'delivery_id', 'content_item_version_id', 'version_number', 'source_sha256', 'attempt_id', 'delivery_etag'];
const EXTRA = { received_complete: [[], []], pull_failed: [['reason'], []], publication_failed: [['reason'], []], publication_succeeded: [['published_at', 'publication_ref'], ['publication']] };
function acceptEvent(deliveryId, raw) {
  let e; try { e = JSON.parse(raw); } catch { return [400, 'invalid_json', 'Body is not JSON']; }
  const stored = state.deliveries[deliveryId];
  if (!stored) return [404, 'not_found', 'Unknown delivery'];
  for (const f of EVENT_FIELDS) if (!(f in e)) return [400, 'validation', `missing ${f}`];
  const rule = EXTRA[e.kind]; if (!rule) return [400, 'validation', 'unknown kind'];
  const extra = Object.keys(e).filter((k) => !EVENT_FIELDS.includes(k));
  const unexpected = extra.filter((k) => !rule[0].includes(k) && !rule[1].includes(k));
  if (unexpected.length) return [400, 'validation', `unexpected ${unexpected.join(',')}`];
  for (const k of rule[0]) if (!(k in e)) return [400, 'validation', `missing ${k}`];
  const d = JSON.parse(stored.bytes);
  if (e.site_id !== SITE_ID || e.delivery_id !== deliveryId || e.content_item_version_id !== d.content_item_version_id || e.version_number !== d.version_number || e.source_sha256 !== d.source_sha256) return [409, 'identity_mismatch', 'Event identity does not match the delivery'];
  if (e.delivery_etag !== `"${sha256(stored.bytes)}"`) return [409, 'etag_mismatch', 'delivery_etag does not match'];
  if (e.attempt_id !== stored.attempt_id) return [409, 'attempt_mismatch', 'Not the current attempt'];
  const prior = state.events[e.event_id];
  if (prior) return prior.raw === raw ? [202, prior.accepted] : [409, 'event_conflict', 'event_id reused with a different body'];
  const terminal = ['publication_succeeded', 'publication_failed'];
  if (terminal.includes(e.kind) && Object.values(state.events).some((p) => p.delivery_id === deliveryId && p.attempt_id === e.attempt_id && terminal.includes(p.kind))) return [409, 'outcome_conflict', 'A terminal outcome already exists for this attempt'];
  const accepted = { event_id: e.event_id, kind: e.kind, site_id: SITE_ID, delivery_id: deliveryId, attempt_id: e.attempt_id, accepted_at: now(), status: 'pending' };
  state.events[e.event_id] = { raw, kind: e.kind, delivery_id: deliveryId, attempt_id: e.attempt_id, accepted, body: e };
  stored.status = e.kind === 'publication_succeeded' ? 'published' : e.kind === 'publication_failed' ? 'failed' : e.kind === 'received_complete' ? 'received' : 'pull_failed';
  save();
  return [202, accepted];
}

// ---------- tiny PNG ----------
function png(w, h, rgb) {
  const crcTable = Array.from({ length: 256 }, (_, n) => { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; return c >>> 0; });
  const crc = (buf) => { let c = 0xffffffff; for (const b of buf) c = crcTable[(c ^ b) & 0xff] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
  const chunk = (type, data) => { const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const td = Buffer.concat([Buffer.from(type), data]); const c = Buffer.alloc(4); c.writeUInt32BE(crc(td)); return Buffer.concat([len, td, c]); };
  const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = 2;
  const raw = Buffer.alloc((w * 3 + 1) * h);
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) { const o = y * (w * 3 + 1) + 1 + x * 3; const t = (x + y) / (w + h); raw[o] = rgb[0] * (1 - t) + 133 * t; raw[o + 1] = rgb[1] * (1 - t) + 17 * t; raw[o + 2] = rgb[2] * (1 - t) + 217 * t; }
  return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ihdr), chunk('IDAT', deflateSync(raw)), chunk('IEND', Buffer.alloc(0))]);
}
const SAMPLE_PNG = png(800, 450, [185, 239, 163]);

// ---------- admin UI ----------
function adminPage() {
  const deliveries = Object.entries(state.deliveries).reverse().map(([id, d]) => {
    const j = JSON.parse(d.bytes);
    const evs = Object.values(state.events).filter((e) => e.delivery_id === id).map((e) => `${e.kind}${e.body.publication_ref ? ' → ' + esc(e.body.publication_ref) : ''}${e.body.reason ? ' → ' + esc(e.body.reason) : ''}`).join('<br>');
    return `<tr><td><code>${id.slice(0, 8)}</code></td><td>${esc(j.content.h1 ?? Object.values(j.content)[0] ?? '')}<br><small>${esc(j.page_type_frontend)} · ${j.publication_status} · ${j.configuration ? 'template ' + esc(j.configuration.name) + ' r' + j.configuration.revision : 'no template'}</small></td><td>${esc(d.status)}</td><td>${evs || '—'}</td><td><form method="post" action="/admin/reannounce/${id}"><button>Re-announce (new attempt)</button></form></td></tr>`;
  }).join('');
  const templates = Object.values(state.templates).map((t) => `<tr><td><code>${t.id.slice(0, 8)}</code></td><td>${esc(t.name)}</td><td>${esc(t.page_type)}</td><td>r${t.revision}</td><td>${t.mapping.fields.map((m) => `${esc(m.field_id)} ← ${esc(m.source_field)}`).join('<br>')}</td></tr>`).join('');
  const defaults = Object.entries(state.defaults.defaults).map(([k, v]) => `${esc(k)} → ${esc(state.templates[v]?.name ?? v)}`).join(', ') || 'none';
  return `<!doctype html><meta charset="utf-8"><title>Fake NOVA</title>
<style>body{font:15px/1.45 system-ui;margin:24px;background:#f5f6f3;color:#0b0b0c}section{background:#fff;border:1px solid #0001;border-radius:12px;padding:16px 20px;margin:0 0 16px}table{border-collapse:collapse;width:100%}td,th{border-bottom:1px solid #0001;padding:6px;text-align:left;vertical-align:top}label{display:block;margin:6px 0 2px;font-weight:600}input,select,textarea{width:100%;padding:6px;box-sizing:border-box}button{background:#b9efa3;border:0;border-radius:999px;padding:8px 16px;font-weight:600;cursor:pointer}code{font-family:ui-monospace,monospace}.grid{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}</style>
<h1>Fake NOVA posting-service <small>(local PoC)</small></h1>
<section><h2>Connection values for TYPO3</h2><table>
<tr><th>Service URL</th><td><code>${esc(PUBLIC_BASE)}</code></td></tr>
<tr><th>NOVA site ID</th><td><code>${SITE_ID}</code></td></tr>
<tr><th>API token</th><td><code>${esc(TOKEN)}</code></td></tr>
<tr><th>Webhook signing secret</th><td><code>${esc(SECRET)}</code></td></tr>
<tr><th>Webhook target</th><td><code>${esc(WEBHOOK_URL)}</code></td></tr></table></section>
<section><h2>Release a test article</h2><form method="post" action="/admin/release"><div class="grid">
<div><label>NOVA page type</label><select name="page_type"><option>informative</option><option>service</option><option>category</option></select></div>
<div><label>Publication status</label><select name="publication_status"><option>draft</option><option>publish</option></select></div>
<div><label>H1</label><input name="h1" value="Gebäudereinigung im Winter: 5 Tipps"></div>
<div><label>SEO title</label><input name="title" placeholder="defaults from H1"></div>
<div><label>Meta description</label><input name="meta_description" placeholder="generated"></div>
<div><label>Author name</label><input name="author_name" value="NOVA Redaktion"></div>
<div><label>Intro</label><input name="intro" value="Im Winter brauchen Gebäude besondere Pflege."></div>
<div><label>Image</label><select name="image"><option value="sample">Sample PNG</option><option value="none">No image</option></select></div>
</div><label>Body HTML (after intro)</label><textarea name="body" rows="4"></textarea>
<p><button>Release + send webhook</button></p></form></section>
<section><h2>Deliveries</h2><table><tr><th>ID</th><th>Article</th><th>Status</th><th>Events received</th><th></th></tr>${deliveries || '<tr><td colspan=5>None yet</td></tr>'}</table></section>
<section><h2>Templates</h2><p>Defaults: ${defaults}</p><table><tr><th>ID</th><th>Name</th><th>Page type</th><th>Rev</th><th>Mapping</th></tr>${templates || '<tr><td colspan=5>None synced yet</td></tr>'}</table></section>
<section><h2>Recent webhooks</h2><table>${state.webhooks.map((w) => `<tr><td>${w.at}</td><td>${esc(w.status)}</td></tr>`).join('') || '<tr><td>None</td></tr>'}</table>
<form method="post" action="/admin/suspend"><p><button style="background:#eee">${state.suspended ? 'Resume site (API answers normally)' : 'Suspend site (API answers 403)'}</button></p></form>
<form method="post" action="/admin/reset" onsubmit="return confirm('Wipe fake NOVA state?')"><p><button style="background:#eee">Reset fake NOVA state</button></p></form></section>`;
}

// ---------- router ----------
createServer(async (req, res) => {
  const url = new URL(req.url, 'http://x');
  const p = url.pathname;
  try {
    if (req.method === 'GET' && p === '/') { res.writeHead(200, { 'content-type': 'text/html; charset=utf-8' }); return res.end(adminPage()); }
    if (req.method === 'GET' && p.startsWith('/images/')) { res.writeHead(200, { 'content-type': 'image/png' }); return res.end(SAMPLE_PNG); }
    if (req.method === 'POST' && p === '/admin/release') { release(Object.fromEntries(new URLSearchParams(await readBody(req)))); res.writeHead(303, { location: '/' }); return res.end(); }
    if (req.method === 'POST' && p.startsWith('/admin/reannounce/')) {
      const id = p.split('/').pop(); const d = state.deliveries[id];
      if (d) { d.attempt_id = randomUUID(); d.status = 'reannounced'; announce(id); save(); notify(JSON.parse(d.bytes).content_item_id); }
      res.writeHead(303, { location: '/' }); return res.end();
    }
    if (req.method === 'POST' && p === '/admin/reset') { state = empty(); save(); res.writeHead(303, { location: '/' }); return res.end(); }
    if (req.method === 'POST' && p === '/admin/suspend') { state.suspended = !state.suspended; save(); res.writeHead(303, { location: '/' }); return res.end(); }

    const m = /^\/v1\/sites\/([^/]+)(\/.*)$/.exec(p);
    if (!m) return error(res, 404, 'not_found', 'No such route');
    if (!authorized(req)) return error(res, 401, 'unauthorized', 'Missing or invalid bearer token');
    if (m[1] !== SITE_ID) return error(res, 403, 'site_scope', 'Token does not cover this site');
    if (state.suspended) return error(res, 403, 'site_suspended', 'This site is suspended in NOVA');
    const rest = m[2];
    const body = ['POST', 'PUT'].includes(req.method) ? await readBody(req) : '';

    if (req.method === 'GET' && rest === '/deliveries') {
      const limit = Math.max(1, Math.min(100, Number(url.searchParams.get('limit') ?? 100)));
      const cursor = url.searchParams.get('cursor');
      const after = cursor ? seqOf(cursor) : 0;
      if (after === null) return error(res, 400, 'invalid_cursor', 'Invalid cursor');
      const items = state.feed.filter((f) => f.seq > after).slice(0, limit);
      return send(res, 200, { items: items.map(({ seq, ...i }) => i), next_cursor: items.length ? cursorOf(items.at(-1).seq) : (cursor ?? null) });
    }
    let dm;
    if (req.method === 'GET' && (dm = /^\/deliveries\/([^/]+)$/.exec(rest))) {
      const d = state.deliveries[dm[1]]; if (!d) return error(res, 404, 'not_found', 'Unknown delivery');
      return send(res, 200, d.bytes, { etag: `"${sha256(d.bytes)}"`, 'x-nova-attempt-id': d.attempt_id });
    }
    if (req.method === 'POST' && (dm = /^\/deliveries\/([^/]+)\/events$/.exec(rest))) {
      const [status, a, b] = acceptEvent(dm[1], body);
      return status === 202 ? send(res, 202, a) : error(res, status, a, b);
    }
    if (rest === '/templates' && req.method === 'GET') return send(res, 200, Object.values(state.templates));
    if (rest === '/templates' && req.method === 'POST') {
      const input = JSON.parse(body); const bad = validateTemplateInput(input); if (bad) return error(res, 400, 'validation', bad);
      const t = { id: randomUUID(), ...input, revision: 1, created_at: now(), updated_at: now(), retired_at: null };
      state.templates[t.id] = t; save(); return send(res, 201, t, { etag: templateEtag(t) });
    }
    if ((dm = /^\/templates\/([^/]+)$/.exec(rest))) {
      const t = state.templates[dm[1]]; if (!t) return error(res, 404, 'not_found', 'Unknown template');
      if (req.method === 'GET') return send(res, 200, t, { etag: templateEtag(t) });
      if (req.method === 'PUT') {
        if (!req.headers['if-match']) return error(res, 428, 'precondition_required', 'If-Match required');
        if (req.headers['if-match'] !== templateEtag(t)) return error(res, 412, 'precondition_failed', 'Template revision changed');
        const input = JSON.parse(body); const bad = validateTemplateInput(input); if (bad) return error(res, 400, 'validation', bad);
        Object.assign(t, input, { revision: t.revision + 1, updated_at: now() }); save(); return send(res, 200, t, { etag: templateEtag(t) });
      }
    }
    if (rest === '/template-defaults') {
      if (req.method === 'GET') return send(res, 200, state.defaults, { etag: `"${state.defaults.revision}"` });
      if (req.method === 'PUT') {
        if (!req.headers['if-match']) return error(res, 428, 'precondition_required', 'If-Match required');
        if (req.headers['if-match'] !== `"${state.defaults.revision}"`) return error(res, 412, 'precondition_failed', 'Defaults revision changed');
        const input = JSON.parse(body);
        for (const id of Object.values(input.defaults ?? {})) if (!state.templates[id]) return error(res, 400, 'validation', `unknown template ${id}`);
        state.defaults = { revision: state.defaults.revision + 1, defaults: input.defaults ?? {}, routes: input.routes ?? [] }; save();
        return send(res, 200, state.defaults, { etag: `"${state.defaults.revision}"` });
      }
    }
    return error(res, 404, 'not_found', 'No such route');
  } catch (e) {
    console.error(e); return error(res, 500, 'internal', e.message);
  }
}).listen(PORT, () => console.log(`fake NOVA on :${PORT}, site ${SITE_ID}`));
