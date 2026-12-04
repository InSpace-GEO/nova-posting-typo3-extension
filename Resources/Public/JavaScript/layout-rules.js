/**
 * Content rules workspace (standard §3): the example preview is the mapping surface.
 *  - Hover identifies, click selects: preview elements are matched to fields by
 *    content element id (#c{uid}) + exact text, or by image file name.
 *  - Selecting a field in the list highlights and scrolls to its element.
 *  - Mapped / omitted / kept states show in both places, with text, not only colour.
 *  - Unsaved changes are guarded.
 * The preview is same-origin (TYPO3 frontend), so the iframe DOM is readable.
 */
// TYPO3 can run this module while the document is still parsing; wait for the full field list.
function initNovaRules() {
const root = document.querySelector('[data-nova-rules]');
if (root) {
  const iframe = root.querySelector('[data-nova-preview]');
  const form = root.querySelector('[data-nova-form]');
  const status = root.querySelector('[data-nova-status]');
  const rows = [...root.querySelectorAll('[data-nova-field]')];
  const targets = new Map(); // row -> element in preview
  let dirty = false;

  const norm = (s) => (s || '').replace(/\s+/g, ' ').trim();
  const STATE_TEXT = { map: 'NOVA writes', keep: 'Kept', omit: 'Left empty' };

  function modeOf(row) { return row.querySelector('[data-nova-mode]').value; }

  function refreshRow(row) {
    const mode = modeOf(row);
    row.classList.remove('is-map', 'is-keep', 'is-omit');
    row.classList.add('is-' + mode);
    const purpose = row.querySelector('[data-nova-purpose]');
    if (purpose) {
      purpose.hidden = mode !== 'map';
      purpose.required = mode === 'map';
    }
    const state = row.querySelector('[data-nova-state]');
    const purposeLabel = purpose && mode === 'map' && purpose.value ? ': ' + purpose.selectedOptions[0].text : '';
    state.textContent = STATE_TEXT[mode] + purposeLabel;
    const el = targets.get(row);
    if (el) {
      el.dataset.novaState = mode;
      el.dataset.novaLabel = STATE_TEXT[mode] + purposeLabel;
    }
  }

  function select(row, scrollPreview) {
    rows.forEach((r) => r.classList.remove('is-selected'));
    targets.forEach((el) => el.removeAttribute('data-nova-selected'));
    row.classList.add('is-selected');
    row.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    const el = targets.get(row);
    if (el) {
      el.setAttribute('data-nova-selected', '');
      if (scrollPreview) el.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }
  }

  // ----- preview matching -----
  function findTarget(doc, row) {
    const { sample, element, type, column } = row.dataset;
    if (!sample) return null;
    const scope = (element && doc.getElementById('c' + element)) || doc.querySelector('.news-single') || doc.body;
    if (type === 'image') {
      const stem = sample.replace(/\.[a-z0-9]+$/i, '').toLowerCase();
      return [...scope.querySelectorAll('img')].find((img) => decodeURIComponent(img.src).toLowerCase().includes(stem)) || null;
    }
    if (!['text', 'rich_text'].includes(type)) return null;
    const want = norm(sample);
    if (want.length < 4) return null;
    const candidates = [...scope.querySelectorAll('h1,h2,h3,h4,h5,h6,p,li,div,span,a,header,section,figcaption')];
    if (type === 'rich_text') {
      // Smallest element that contains the start of the text block.
      const head = want.slice(0, 40);
      const hits = candidates.filter((el) => norm(el.textContent).startsWith(head));
      return hits.sort((a, b) => a.textContent.length - b.textContent.length)[0]?.parentElement?.closest('.ce-bodytext, .news-text-wrap, .teaser-text') || hits[0] || null;
    }
    const exact = candidates.filter((el) => norm(el.textContent) === want);
    if (column === 'teaser') return scope.querySelector('.teaser-text') || exact[0] || null;
    return exact.sort((a, b) => a.textContent.length - b.textContent.length)[0] || null;
  }

  const note = root.querySelector('[data-nova-preview-note]');
  let previewReady = false;
  // Builds the note from text and link parts, so URLs from the site configuration are never parsed as HTML.
  function explain(...parts) {
    if (!note) return;
    note.replaceChildren(...parts.map((part) => {
      if (typeof part === 'string') return document.createTextNode(part);
      const el = document.createElement(part.href ? 'a' : 'code');
      el.textContent = part.text;
      if (part.href) { el.href = part.href; el.target = part.target || '_blank'; el.rel = 'noopener'; }
      return el;
    }));
    note.hidden = false;
  }

  function bindPreview() {
    let doc = null;
    try { doc = iframe.contentDocument; } catch (e) { doc = null; }
    const origin = new URL(iframe.src, location.href).origin;
    if (!doc) {
      // Cross-origin (backend opened on another address than the site) or blocked by the browser.
      previewReady = true;
      explain('The preview comes from ', { text: origin }, ', a different address than this backend, so click-to-select is off. '
        + 'Use the field list, or open the backend at ', { text: `${origin}/typo3/`, href: `${origin}/typo3/`, target: '_top' }, ' for the interactive preview.');
      rows.forEach((row) => refreshRow(row));
      return;
    }
    if (!doc.body || doc.location.href === 'about:blank') return;
    previewReady = true;
    note && (note.hidden = true);
    const style = doc.createElement('style');
    style.textContent = `
      [data-nova-key]{cursor:pointer;outline:1px dashed rgba(133,17,217,.35);outline-offset:3px;position:relative}
      [data-nova-key]:hover{outline:2px solid #8511d9}
      [data-nova-state="map"]{outline:2px solid rgba(46,158,80,.8)}
      [data-nova-state="omit"]{outline:2px dashed #b42318;opacity:.55}
      [data-nova-selected]{outline:3px solid #8511d9 !important;outline-offset:4px;box-shadow:0 0 0 8px rgba(133,17,217,.12)}
      [data-nova-key]:hover::after,[data-nova-selected]::after{content:attr(data-nova-label);position:absolute;left:0;top:-1.6em;font:12px/1.4 system-ui,sans-serif;background:#8511d9;color:#fff;padding:1px 6px;border-radius:4px;white-space:nowrap;z-index:9999;opacity:1}
      a{pointer-events:auto}`;
    doc.head.appendChild(style);
    targets.clear();
    rows.forEach((row) => {
      const el = findTarget(doc, row);
      if (!el || el.dataset.novaKey) return; // ambiguous or already taken: stays selectable in the list
      el.dataset.novaKey = row.dataset.key;
      targets.set(row, el);
      refreshRow(row);
    });
    doc.addEventListener('click', (event) => {
      const el = event.target.closest('[data-nova-key]');
      event.preventDefault(); // keep preview clicks inside the mapping task
      if (!el) return;
      const row = rows.find((r) => r.dataset.key === el.dataset.novaKey);
      if (row) {
        select(row, false);
        row.querySelector('[data-nova-mode]').focus({ preventScroll: true });
      }
    }, true);
    rows.forEach((row) => row.classList.toggle('has-target', targets.has(row)));
  }

  if (iframe) {
    iframe.addEventListener('load', bindPreview);
    try { if (iframe.contentDocument?.readyState === 'complete' && iframe.contentDocument.location.href !== 'about:blank') bindPreview(); } catch (e) { /* cross-origin: load handler explains */ }
    setTimeout(() => {
      if (!previewReady) {
        explain('The example page did not load in the preview. ', { text: 'Open it in a new tab', href: iframe.src }, ' to check it is reachable; the field list still works.');
      }
    }, 10000);
    root.querySelectorAll('[data-nova-viewport]').forEach((button) => button.addEventListener('click', () => {
      root.querySelectorAll('[data-nova-viewport]').forEach((b) => b.classList.toggle('is-active', b === button));
      iframe.closest('.nova-preview__frame-wrap').dataset.viewport = button.dataset.novaViewport;
    }));
  }

  // ----- inspector -----
  rows.forEach((row) => {
    refreshRow(row);
    row.addEventListener('focusin', () => select(row, true));
    row.addEventListener('click', (e) => { if (!e.target.closest('select')) select(row, true); });
    row.querySelectorAll('select').forEach((s) => s.addEventListener('change', () => {
      refreshRow(row);
      dirty = true;
      status.textContent = 'Unsaved changes';
    }));
  });

  const filter = root.querySelector('[data-nova-filter]');
  filter?.addEventListener('input', () => {
    const q = filter.value.toLowerCase();
    rows.forEach((row) => { row.hidden = q !== '' && !row.textContent.toLowerCase().includes(q); });
  });

  form.addEventListener('input', (e) => { if (e.target.name === 'name') { dirty = true; status.textContent = 'Unsaved changes'; } });
  form.addEventListener('submit', () => { dirty = false; });
  window.addEventListener('beforeunload', (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
}
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initNovaRules, { once: true });
} else {
  initNovaRules();
}
