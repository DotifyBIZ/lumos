// Lumos page editor (admin/pages/editor.php): the panel on the left, the page in a frame on the right.
// This script keeps the page's layout as JSON. The server draws it (POST …/render) and the frame
// shows the result: the HTML replaces the layout's element and the CSS goes into a constructed
// style sheet, which the page's Content-Security-Policy allows, unlike an inline style.
(() => {
  'use strict';

  const config = JSON.parse(document.getElementById('ed-config').textContent);
  const S = config.strings;
  const can = config.can;
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const DEVICES = ['desktop', 'tablet', 'mobile'];
  // Desktop styles start above 1024px, so a narrower screen shows the desktop page scaled down.
  const WIDTHS = { desktop: 1200, tablet: 768, mobile: 360 };
  const NUMBER = /^-?(\d{1,5}(\.\d{1,4})?|\.\d{1,4})$/;
  const COLOR = /^(#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|transparent|var\(--l-[a-z0-9-]{1,40}\))$/i;
  const UNITS = ['px', '%', 'em', 'rem', 'vh', 'vw'];

  let body = config.body;
  const page = {
    title: config.title, slug: config.slug, parent_id: config.parentId, status: config.status, frame: config.frame, show_title: config.showTitle,
    members_only: config.membersOnly, publish_at: config.publishAt, unpublish_at: config.unpublishAt, seo: { ...config.seo },
    // The values of the fields its type has, by input name.
    fields: { ...config.fields },
  };
  // The inputs of those fields: more once a repeater's row has something in it.
  let customInputs = config.inputs;
  // The social image's address, for its preview in the panel.
  let seoImage = config.seoImage;
  // How the saved page uses its focus keyword: each check, passed or not.
  let keywordChecks = config.keyword;
  let keywordList = null;
  const drawChecks = () => (keywordList ??= h('ul', { class: 'checks' })).replaceChildren(...Object.entries(keywordChecks).map(([check, passed]) => h('li', {
    class: passed ? 'checks__item checks__item--passed' : 'checks__item',
  }, icon(passed ? 'check-circle' : 'x-circle', undefined, 'icon icon--sm'), S.checks[check])));
  let updatedAt = config.updatedAt;
  // A change waiting for a reviewer: when it was sent and by whom. The editor shows the page as it would leave it.
  let review = config.review;
  // The page as it was stored when this editor last loaded or saved it. A save sends it along, so that if someone
  // else saved meanwhile, the server can tell what each of you changed and merge the two.
  let base = structuredClone({ ...page, body });
  // The parts both of you changed in a merge that came back to check, until the next save.
  let clashes = new Set();
  let preview = config.urls.preview;
  let selected = null;
  let device = 'desktop';
  let tab = 'content';
  let view = 'widgets';
  let version = 0;
  let savedVersion = 0;
  let saving = false;
  let saves = 0;
  let previewing = false;
  const past = [];
  const future = [];
  let typing = null;
  // Editing together (Live): the server's start and change number this editor has, the state it had then, and the
  // version of this editor's changes the server has seen.
  let liveEpoch = null;
  let liveSeq = -1;
  let liveBase = null;
  let liveVersion = 0;
  let liveTimer = 0;
  let lastSync = 0;
  let syncing = null;
  let travelling = false;
  // A copy of the unsaved changes on the server: how often, when the next goes, the version it holds, and the copies on
  // their way.
  const COPY_EVERY = 30 * 1000;
  let copyTimer = 0;
  let copied = 0;
  let copying = Promise.resolve();
  // The notice offering an earlier copy back, which is not written over until it is answered.
  let offered = null;
  // A part just added is shown once the page is drawn with it.
  let showNew = false;

  // ---- Small helpers --------------------------------------------------------------------------

  const $ = (selector, root = document) => root.querySelector(selector);
  const h = (tag, props = {}, ...children) => {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(props)) {
      if (value === null || value === undefined || value === false) continue;
      if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
      else if (key === 'class') node.className = value;
      else if (['value', 'checked', 'selected', 'disabled', 'hidden'].includes(key)) node[key] = value;
      else node.setAttribute(key, value === true ? '' : String(value));
    }
    node.append(...children.flat(Infinity).filter((child) => child !== null && child !== undefined && child !== false));
    return node;
  };
  const icon = (name, sprite = config.icons, className = 'icon') => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('class', className);
    svg.setAttribute('aria-hidden', 'true');
    const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
    use.setAttribute('href', `${sprite}#${name}`);
    svg.append(use);
    return svg;
  };
  const format = (text, ...args) => {
    let next = 0;
    return text.replace(/%[sd]/g, () => String(args[next++] ?? ''));
  };
  const escapeHtml = (text) => text.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
  const plainText = (html) => {
    const template = document.createElement('template');
    // A space before each tag, so list items and paragraphs do not run together.
    template.innerHTML = html.replace(/</g, ' <');
    return template.content.textContent.replace(/\s+/g, ' ').trim();
  };
  // Whatever order the keys come in, and empty lists and empty objects alike, as PHP sends both as [].
  const same = (a, b) => {
    const plain = (key, value) => {
      if (Array.isArray(value)) return value.length ? value : {};
      return value && typeof value === 'object' ? Object.fromEntries(Object.entries(value).sort(([x], [y]) => (x < y ? -1 : 1))) : value;
    };
    return JSON.stringify(a, plain) === JSON.stringify(b, plain);
  };
  const invalid = (input, bad) => (bad ? input.setAttribute('aria-invalid', 'true') : input.removeAttribute('aria-invalid'));
  let ids = 0;
  const uid = () => `ed-${++ids}`;

  const request = async (url, options) => {
    let response;
    try {
      response = await fetch(url, { credentials: 'same-origin', ...options });
    } catch {
      throw new Error(S.offline);
    }
    const result = await response.json().catch(() => ({}));
    if (!response.ok) throw Object.assign(new Error(result?.error?.message || S.failed), { status: response.status, details: result?.error?.details });
    return result;
  };
  const post = (url, data) => request(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf },
    body: JSON.stringify(data),
  });

  const toasts = $('[data-ed-toasts]');
  const toast = (message, tone = 'info', stay = tone === 'danger') => {
    const glyph = { danger: 'exclamation-triangle', success: 'check-circle', warning: 'exclamation-triangle' }[tone] || 'information-circle';
    const item = h('div', { class: `toast toast--${tone}`, role: tone === 'danger' ? 'alert' : 'status' },
      icon(glyph),
      h('div', {}, message),
      h('button', { type: 'button', class: 'button button--ghost button--small button--icon', 'aria-label': S.close, onclick: () => item.remove() }, icon('x-mark')));
    toasts.append(item);
    // Errors, and warnings that matter until they are read, stay until closed.
    if (!stay) setTimeout(() => item.remove(), 4000);
  };

  // ---- The layout ---------------------------------------------------------------------------

  // Every node, depth first, with the list it is in and the node that holds it.
  function* walk(nodes, parent = null) {
    for (const [index, node] of nodes.entries()) {
      yield { node, parent, list: nodes, index };
      yield* walk(node.children || [], node);
    }
  }
  const find = (id) => {
    for (const entry of walk(body.sections)) if (entry.node.id === id) return entry;
    return null;
  };
  const trail = (id) => {
    const nodes = [];
    for (let entry = find(id); entry; entry = entry.parent ? find(entry.parent.id) : null) nodes.unshift(entry.node);
    return nodes;
  };
  const isInner = (node) => node.type === 'section' && find(node.id)?.parent !== null;
  const takenIds = () => new Set(Array.from(walk(body.sections), (entry) => entry.node.id));
  const newId = (taken) => {
    let id = '';
    while (id === '' || taken.has(id)) id = Math.random().toString(36).slice(2, 10);
    taken.add(id);
    return id;
  };
  const CONTENT = {
    heading: () => ({ html: escapeHtml(S.newHeading), tag: 'h2' }),
    text: () => ({ html: `<p>${escapeHtml(S.newText)}</p>` }),
    image: () => ({ media: null, alt: '', url: '' }),
    button: () => ({ label: S.newButton, url: '', icon: '', position: 'left' }),
    spacer: () => ({}),
    divider: () => ({}),
    counter: () => ({ start: 0, end: 100, prefix: '', suffix: '', duration: 2000, separator: '', title: S.newCounter }),
    html: () => ({ html: '' }),
    posts: () => ({
      count: 3, category: null, look: 'card', image: true, date: true, excerpt: true, more: '', tag: 'h3', badge: false, author: false, format: 'short', order: 'newest', leave: [],
    }),
    menu: () => ({ menu: Object.keys(config.menus)[0] || '', layout: 'horizontal', toggle: 'tablet' }),
    'site-logo': () => ({}),
    languages: () => ({}),
    account: () => ({}),
    anchor: () => ({ anchor: '' }),
    social: () => ({ items: [{ network: 'facebook', url: '' }], site: true }),
    contact: () => ({ field: 'phone' }),
    module: (kind = config.moduleBlocks[0]) => ({ module: kind.module, item: kind.items[0]?.[0] ?? '' }),
    icon: () => ({ icon: 'star-solid', url: '' }),
    'icon-box': () => ({ icon: 'star-solid', url: '', title: escapeHtml(S.newHeading), text: escapeHtml(S.newText), tag: 'h3', position: 'top' }),
    'image-box': () => ({
      media: null, alt: '', url: '', title: escapeHtml(S.newHeading), text: escapeHtml(S.newText), tag: 'h3', position: 'top',
    }),
    'call-to-action': () => ({
      media: null, alt: '', url: '', title: escapeHtml(S.newHeading), text: escapeHtml(S.newText), tag: 'h2', position: 'top',
      button: S.newButton, link: 'button', skin: 'classic', ribbon: '', zoom: true,
    }),
    gallery: () => ({ images: [], lightbox: true }),
    carousel: () => ({ images: [], arrows: true, dots: true, autoplay: true, delay: 5000, loop: true }),
    video: () => ({ youtube: '', start: 0, media: null, alt: '', url: '' }),
    lottie: () => ({ media: null, loop: true, label: '' }),
    share: () => ({ networks: ['facebook', 'x', 'linkedin'], labels: true }),
    map: () => ({ address: '', zoom: 14 }),
    search: () => ({ placeholder: '', button: '', live: true }),
    toc: () => ({ title: '', levels: [2, 3, 4], numbers: true, scope: '' }),
    sitemap: () => ({ sections: [{ source: 'page', title: S.sitemapSources.page, order: 'newest', empty: false }], columns: 4, tag: 'h2' }),
    pricing: () => ({
      title: S.newHeading, tag: 'h2', price: '99', sale: '', currency: '$', after: false, period: '/mo', features: [{ text: S.newItem, off: false }],
      button: S.newButton, url: '', ribbon: '',
    }),
    calendar: () => ({ events: [] }),
    headline: () => ({ before: S.newHeading, words: [S.newItem], after: '', tag: 'h2', effect: 'typing', delay: 2500 }),
    accordion: () => ({
      items: [{ title: S.newHeading, text: `<p>${escapeHtml(S.newText)}</p>` }], single: true, open: true, icon: 'plus', active: 'minus',
      position: 'start', tag: 'span',
    }),
    tabs: () => ({ items: [1, 2].map(() => ({ title: S.newHeading, text: `<p>${escapeHtml(S.newText)}</p>` })), layout: 'horizontal' }),
    form: () => ({
      name: S.newForm, button: '', success: '', email: '', subject: '', labels: true, mark: true, redirect: '',
      fields: [
        { id: 'name', type: 'text', label: S.formFields.name, placeholder: '', required: true, options: [], width: 50 },
        { id: 'email', type: 'email', label: S.formFields.email, placeholder: '', required: true, options: [], width: 50 },
        { id: 'message', type: 'textarea', label: S.formFields.message, placeholder: '', required: true, options: [], width: 100 },
      ],
    }),
    'icon-list': () => ({ layout: 'vertical', items: [{ icon: 'check', text: escapeHtml(S.newItem), url: '' }] }),
    'post-title': () => ({ tag: 'h1' }),
    'post-content': () => ({}),
    'post-image': () => ({}),
    'post-excerpt': () => ({}),
    'post-date': () => ({}),
    'post-terms': () => ({}),
    'post-author': () => ({}),
    'post-comments': () => ({}),
    'post-info': () => ({ layout: 'horizontal', items: [{ type: 'author', icon: 'user-circle', before: '', taxonomy: 'category', text: '' },
      { type: 'date', icon: 'calendar', before: '', taxonomy: 'category', text: '' }] }),
    'post-navigation': () => ({ previous: S.previousPost, next: S.nextPost, titles: true, arrows: true, category: false }),
  };
  const column = (taken) => ({ id: newId(taken), type: 'column', children: [] });
  const section = (count, taken) => ({ id: newId(taken), type: 'section', children: Array.from({ length: count }, () => column(taken)) });
  const container = (taken, children = []) => ({ id: newId(taken), type: 'container', children });
  // What may hold what, as Layout.php keeps it: a page holds sections and containers; a section, columns; a column, blocks,
  // sections and containers; a container, blocks and containers.
  const holds = (holder, node) => ({
    root: ['section', 'synced', 'container'].includes(node.type),
    section: node.type === 'column',
    column: !['column', 'synced'].includes(node.type),
    container: !['column', 'section', 'synced'].includes(node.type),
  })[holder?.type ?? 'root'] ?? false;
  const copyOf = (node, taken) => {
    const copy = JSON.parse(JSON.stringify(node));
    for (const entry of walk([copy])) entry.node.id = newId(taken);
    return copy;
  };
  const label = (node) => {
    if (node.type === 'section' && isInner(node)) return S.types.inner;
    if (node.type === 'module') return config.moduleBlocks.find((kind) => kind.module === node.content.module)?.label ?? S.types.module;
    return S.types[node.type];
  };
  const snippet = (node) => {
    const content = node.content || {};
    if (node.type === 'heading' || node.type === 'text') return plainText(content.html || '');
    if (node.type === 'icon-box' || node.type === 'image-box' || node.type === 'call-to-action') return plainText(content.title || '');
    if (node.type === 'icon-list') return (content.items || []).map((item) => plainText(item.text)).join(', ');
    if (node.type === 'headline') return [content.before, ...(content.words || []), content.after].join(' ').trim();
    if (node.type === 'pricing' || node.type === 'form') return node.type === 'form' ? content.name : content.title;
    if (node.type === 'search') return content.placeholder;
    if (node.type === 'toc') return content.title;
    if (node.type === 'sitemap') return (content.sections || []).map((section) => section.title).join(', ');
    if (node.type === 'calendar') return (content.events || []).map((event) => event.title).join(', ');
    if (node.type === 'accordion' || node.type === 'tabs') return (content.items || []).map((item) => item.title).join(', ');
    if (node.type === 'synced') return config.sections.find((item) => item.id === content.entry)?.title ?? '';
    return node.type === 'button' ? content.label : node.type === 'counter' ? content.title : node.type === 'missing' ? content.widget : '';
  };

  // ---- Changes and history ------------------------------------------------------------------

  // Each step keeps the layout before it and, once it ends, after it. When others changed the page since, undo
  // takes back only this step, merged on the page as it is now (Live).
  const closeStep = () => {
    const step = past.at(-1);
    if (step && step.after === null) step.after = JSON.stringify(body);
  };
  // Called before a change. Typing into one field is one step, not one step per key.
  const remember = (key = null) => {
    if (key !== null && key === typing) return;
    closeStep();
    typing = key;
    past.push({ before: JSON.stringify(body), after: null });
    if (past.length > 100) past.shift();
    future.length = 0;
  };
  const changed = (panel = false) => {
    version++;
    updateBar();
    renderTree();
    if (panel) renderPanel();
    schedule();
    queue();
  };
  const travel = async (from, to) => {
    if (!from.length || travelling) return;
    closeStep();
    const step = from.at(-1);
    if (JSON.stringify(body) !== step.after) {
      travelling = true;
      try {
        const fields = stateOf(page, null).fields;
        if (!(await liveSend({ fields, body: JSON.parse(step.after) }, { fields, body: JSON.parse(step.before) }))) return;
      } finally {
        travelling = false;
      }
      from.pop();
      to.push({ before: step.after, after: step.before });
      return;
    }
    from.pop();
    to.push({ before: step.after, after: step.before });
    body = JSON.parse(step.before);
    typing = null;
    if (selected && !find(selected)) selected = null;
    if (!selected && view === 'element') view = 'widgets';
    changed(true);
  };

  // Where a new widget goes: into the selected column or container, after the selected widget, or into the last column
  // or container.
  const place = (taken) => {
    const entry = selected ? find(selected) : null;
    if (entry?.node.type === 'column') return { list: entry.node.children, index: entry.node.children.length, owner: entry.parent };
    if (entry?.node.type === 'container') return { list: entry.node.children, index: entry.node.children.length, owner: entry.node };
    if (entry && entry.parent?.type === 'column') return { list: entry.list, index: entry.index + 1, owner: find(entry.parent.id).parent };
    if (entry && entry.parent?.type === 'container') return { list: entry.list, index: entry.index + 1, owner: entry.parent };
    const holder = entry?.node.type === 'section' ? entry.node : body.sections.findLast((node) => node.type === 'section' || node.type === 'container');
    if (holder?.type === 'container') return { list: holder.children, index: holder.children.length, owner: holder };
    if (holder) {
      const last = holder.children.at(-1);
      return { list: last.children, index: last.children.length, owner: holder };
    }
    const fresh = section(1, taken);
    body.sections.push(fresh);
    return { list: fresh.children[0].children, index: 0, owner: fresh };
  };
  const addWidget = (type, kind) => {
    const redo = future.slice();
    remember();
    const taken = takenIds();
    const { list, index, owner } = place(taken);
    if (type === 'inner' && (owner.type === 'container' || isInner(owner))) {
      body = JSON.parse(past.pop().before);
      future.push(...redo);
      toast(S.noNesting, 'warning');
      return;
    }
    const node = type === 'inner' ? section(2, taken) : type === 'container' ? container(taken)
      : { id: newId(taken), type, content: CONTENT[type](kind) };
    list.splice(index, 0, node);
    selected = node.id;
    showNew = true;
    view = 'element';
    tab = 'content';
    changed(true);
  };
  const addSection = (count) => {
    remember();
    const taken = takenIds();
    const node = section(count, taken);
    let top = selected ? find(selected) : null;
    while (top?.parent) top = find(top.parent.id);
    body.sections.splice(top ? top.index + 1 : body.sections.length, 0, node);
    selected = node.children[0].id;
    showNew = true;
    view = 'element';
    tab = 'content';
    changed(true);
  };
  // A container on its own, or a row of containers side by side.
  const addContainer = (count) => {
    remember();
    const taken = takenIds();
    const node = container(taken, count > 1 ? Array.from({ length: count }, () => container(taken)) : []);
    // Side by side, and stacked on phones, as a section's columns are.
    if (count > 1) node.style = { desktop: { 'flex-direction': 'row' }, mobile: { 'flex-direction': 'column' } };
    let top = selected ? find(selected) : null;
    while (top?.parent) top = find(top.parent.id);
    body.sections.splice(top ? top.index + 1 : body.sections.length, 0, node);
    selected = count > 1 ? node.children[0].id : node.id;
    showNew = true;
    view = 'element';
    tab = 'content';
    changed(true);
  };
  // A synced section shows a template's sections wherever it is placed; it is changed in its own editor.
  // A theme's ready section is placed as a copy of its own.
  const addSynced = (entryId, ready = null) => {
    remember();
    const node = ready ? copyOf(ready, takenIds()) : { id: newId(takenIds()), type: 'synced', content: { entry: entryId } };
    let top = selected ? find(selected) : null;
    while (top?.parent) top = find(top.parent.id);
    body.sections.splice(top ? top.index + 1 : body.sections.length, 0, node);
    selected = node.id;
    view = 'element';
    tab = 'content';
    changed(true);
  };
  const saveSynced = async (node, title) => {
    try {
      const saved = await post(config.urls.sections, { title, section: node });
      config.sections.push(saved);
      const entry = find(node.id);
      if (!entry) return;
      remember();
      const synced = { id: newId(takenIds()), type: 'synced', content: { entry: saved.id } };
      entry.list.splice(entry.index, 1, synced);
      selected = synced.id;
      changed(true);
      toast(S.syncedSaved, 'success');
    } catch (error) {
      toast(error.message, 'danger');
    }
  };
  // Detaching puts a plain copy of a synced section's sections in its place, no longer changed with it.
  const detach = (node) => {
    const entry = find(node.id);
    const source = config.sections.find((item) => item.id === node.content.entry);
    if (!entry || !source) return;
    remember();
    const taken = takenIds();
    const copies = source.sections.filter((item) => ['section', 'container'].includes(item.type)).map((item) => copyOf(item, taken));
    entry.list.splice(entry.index, 1, ...copies);
    selected = copies[0]?.id ?? null;
    if (!selected) view = 'widgets';
    changed(true);
  };
  const addColumn = (node) => {
    if (node.children.length >= 10) {
      toast(S.tooManyColumns, 'warning');
      return;
    }
    remember();
    node.children.push(column(takenIds()));
    changed(true);
  };
  const removeNode = (id) => {
    const entry = find(id);
    if (!entry) return;
    remember();
    // A section keeps at least one column: removing the last one removes the section.
    const gone = entry.node.type === 'column' && entry.list.length === 1 ? find(entry.parent.id) : entry;
    gone.list.splice(gone.index, 1);
    selected = null;
    view = 'widgets';
    changed(true);
  };
  const moveNode = (id, step) => {
    const entry = find(id);
    const to = entry ? entry.index + step : -1;
    if (to < 0 || to >= entry.list.length) return;
    remember();
    entry.list.splice(to, 0, entry.list.splice(entry.index, 1)[0]);
    changed(true);
  };
  const duplicateNode = (id) => {
    const entry = find(id);
    if (!entry) return;
    if (entry.node.type === 'column' && entry.list.length >= 10) {
      toast(S.tooManyColumns, 'warning');
      return;
    }
    remember();
    const copy = copyOf(entry.node, takenIds());
    entry.list.splice(entry.index + 1, 0, copy);
    selected = copy.id;
    showNew = true;
    changed(true);
  };

  // Where a dragged part may go: before or after a part that sits in the same kind of place, or inside
  // a part that holds its kind. The list it lands in, or null. A section keeps at least one column and at
  // most ten, and a section inside a section holds no other section.
  const dropList = (id, targetId, where) => {
    const from = find(id);
    const to = find(targetId);
    if (!from || !to || id === targetId || trail(targetId).some((node) => node.id === id)) return null;
    const holder = where === 'inside' ? to.node : to.parent;
    if (!holds(holder, from.node)) return null;
    if (from.node.type === 'section' && holder && isInner(find(holder.id).parent)) return null;
    // A section that holds inner sections cannot become one.
    if (from.node.type === 'section' && holder && from.node.children.some((item) => item.children.some((node) => node.type === 'section'))) return null;
    if (from.node.type === 'column' && holder !== from.parent && (from.list.length === 1 || holder.children.length >= 10)) return null;
    // A column moved into an inner section would bring its own inner sections along.
    if (from.node.type === 'column' && isInner(holder) && from.node.children.some((node) => node.type === 'section')) return null;
    return holder ? holder.children : body.sections;
  };
  const dropNode = (id, targetId, where) => {
    const list = dropList(id, targetId, where);
    if (!list) return;
    const redo = future.slice();
    remember();
    const from = find(id);
    const [node] = from.list.splice(from.index, 1);
    list.splice(where === 'inside' ? list.length : find(targetId).index + (where === 'after' ? 1 : 0), 0, node);
    selected = id;
    // Dropped where it already was: nothing to undo or save.
    if (JSON.stringify(body) === past.at(-1).before) {
      past.pop();
      future.push(...redo);
      select(id);
      return;
    }
    changed(true);
  };

  // ---- Styles -------------------------------------------------------------------------------

  const styleOf = (node, at, key) => node.style?.[at]?.[key] ?? '';
  // What the current device shows when it sets nothing itself: the nearest larger device's value.
  const inherited = (node, key) => {
    let value = '';
    for (const at of DEVICES) {
      if (at === device) return value;
      value = styleOf(node, at, key) || value;
    }
    return value;
  };
  const writeStyle = (node, at, key, value) => {
    const style = node.style && !Array.isArray(node.style) ? node.style : {};
    const values = { ...(style[at] || {}) };
    if (value === '') delete values[key];
    else values[key] = value;
    if (Object.keys(values).length) style[at] = values;
    else delete style[at];
    if (Object.keys(style).length) node.style = style;
    else delete node.style;
  };
  const setStyle = (node, key, value) => {
    remember(`${node.id}:${device}:${key}`);
    writeStyle(node, device, key, value);
    changed();
  };

  const ALIGN = [['left', 'left'], ['center', 'center'], ['right', 'right'], ['justify', 'justify']];
  const SHAPES = [['auto', 'auto'], ...['1 / 1', '3 / 2', '4 / 3', '16 / 9', '2 / 3', '3 / 4', '9 / 16', '21 / 9'].map((ratio) => [ratio, ratio.replace(' / ', ':')])];
  const VERTICAL = [['flex-start', 'top'], ['center', 'middle'], ['flex-end', 'bottom']];
  const WEIGHTS = ['300', '400', '500', '600', '700', '800'].map((weight) => [weight, weight]);
  const CASE = ['none', 'uppercase', 'lowercase', 'capitalize'].map((value) => [value, value]);
  const LINES = ['solid', 'double', 'dotted', 'dashed', 'groove'].map((value) => [value, value]);
  const SIZES = ['auto', 'cover', 'contain'].map((value) => [value, value]);
  const POSITIONS = ['top left', 'top center', 'top right', 'center left', 'center center', 'center right', 'bottom left', 'bottom center', 'bottom right'];
  // [label, key, kind, options]: the key is [part][:hover].property, as Styles.php reads it.
  const STYLES = {
    section: [
      ['backgroundColor', 'background-color', 'color'],
      ['backgroundImage', 'background-image', 'image'],
      ['backgroundSize', 'background-size', 'select', SIZES],
      ['backgroundPosition', 'background-position', 'select', POSITIONS.map((value) => [value, value])],
      ['contentWidth', 'max-width', 'length'],
      ['minHeight', 'min-height', 'length'],
      ['columnGap', 'gap', 'length'],
      ['verticalAlign', 'align-items', 'select', [...VERTICAL, ['stretch', 'stretch']]],
      ['padding', 'padding', 'box'],
    ],
    container: [
      ['direction', 'flex-direction', 'select', [['row', 'row'], ['column', 'column'], ['row-reverse', 'rowReverse'], ['column-reverse', 'columnReverse']]],
      ['wrap', 'flex-wrap', 'select', [['nowrap', 'noWrap'], ['wrap', 'wrap']]],
      ['justify', 'justify-content', 'select', [['flex-start', 'start'], ['center', 'center'], ['flex-end', 'end'],
        ['space-between', 'spaceBetween'], ['space-around', 'spaceAround'], ['space-evenly', 'spaceEvenly']]],
      ['alignItems', 'align-items', 'select', [['flex-start', 'start'], ['center', 'center'], ['flex-end', 'end'], ['stretch', 'stretch']]],
      ['gridColumns', 'grid-template-columns', 'select', [1, 2, 3, 4, 5, 6].map((count) => [`repeat(${count},minmax(0,1fr))`, String(count)])],
      ['itemGap', 'gap', 'length'],
      ['contentWidth', 'max-width', 'length'],
      ['width', 'width', 'length'],
      ['flexSize', 'flex-grow', 'select', [['0', 'keep'], ['1', 'grow']]],
      ['minHeight', 'min-height', 'length'],
      ['backgroundColor', 'background-color', 'color'],
      ['backgroundImage', 'background-image', 'image'],
      ['backgroundSize', 'background-size', 'select', SIZES],
      ['backgroundPosition', 'background-position', 'select', POSITIONS.map((value) => [value, value])],
      ['padding', 'padding', 'box'],
      ['radius', 'border-radius', 'box'],
    ],
    column: [
      ['width', 'width', 'length'],
      ['backgroundColor', 'background-color', 'color'],
      ['verticalAlign', 'align-content', 'select', VERTICAL],
      ['padding', 'padding', 'box'],
      ['radius', 'border-radius', 'box'],
    ],
    heading: [
      ['align', 'text-align', 'select', ALIGN],
      ['color', 'title.color', 'color'],
      ['fontSize', 'title.font-size', 'length'],
      ['fontWeight', 'title.font-weight', 'select', WEIGHTS],
      ['lineHeight', 'title.line-height', 'lineHeight'],
      ['letterSpacing', 'title.letter-spacing', 'length'],
      ['textTransform', 'title.text-transform', 'select', CASE],
    ],
    text: [
      ['align', 'text-align', 'select', ALIGN],
      ['color', 'color', 'color'],
      ['fontSize', 'font-size', 'length'],
      ['lineHeight', 'line-height', 'lineHeight'],
    ],
    image: [
      ['align', 'text-align', 'select', ALIGN.slice(0, 3)],
      ['width', 'img.width', 'length'],
      ['maxWidth', 'img.max-width', 'length'],
      ['radius', 'img.border-radius', 'box'],
      ['opacity', 'img.opacity', 'number'],
    ],
    button: [
      ['align', 'text-align', 'select', ALIGN],
      ['textColor', 'link.color', 'color'],
      ['backgroundColor', 'link.background-color', 'color'],
      ['hoverTextColor', 'link:hover.color', 'color'],
      ['hoverBackgroundColor', 'link:hover.background-color', 'color'],
      ['fontSize', 'link.font-size', 'length'],
      ['padding', 'link.padding', 'box'],
      ['radius', 'link.border-radius', 'box'],
    ],
    spacer: [['height', 'height', 'length']],
    divider: [
      ['lineStyle', 'line.border-top-style', 'select', LINES],
      ['lineWidth', 'line.border-top-width', 'length'],
      ['color', 'line.border-top-color', 'color'],
      ['width', 'line.width', 'length'],
      ['gap', 'padding', 'box'],
    ],
    counter: [
      ['align', 'text-align', 'select', ALIGN.slice(0, 3)],
      ['numberColor', 'number.color', 'color'],
      ['numberSize', 'number.font-size', 'length'],
      ['numberWeight', 'number.font-weight', 'select', WEIGHTS],
      ['titleColor', 'title.color', 'color'],
      ['titleSize', 'title.font-size', 'length'],
    ],
    html: [],
    posts: [
      ['columns', 'grid.grid-template-columns', 'select', [1, 2, 3, 4, 5, 6].map((count) => [`repeat(${count},minmax(0,1fr))`, String(count)])],
      ['align', 'text-align', 'select', ALIGN],
      ['imageShape', 'image.aspect-ratio', 'select', SHAPES],
      ['titleColor', 'title.color', 'color'],
      ['titleSize', 'title.font-size', 'length'],
      ['backgroundColor', 'card.background-color', 'color'],
      ['padding', 'card.padding', 'box'],
      ['radius', 'card.border-radius', 'box'],
      ['badgeColor', 'badge.background-color', 'color'],
    ],
    'site-logo': [
      ['align', 'text-align', 'select', ALIGN.slice(0, 3)],
      ['width', 'img.width', 'length'],
      ['maxWidth', 'img.max-width', 'length'],
      ['color', 'name.color', 'color'],
      ['fontSize', 'name.font-size', 'length'],
    ],
    menu: [
      ['align', 'list.justify-content', 'select', [['flex-start', 'left'], ['center', 'center'], ['flex-end', 'right'], ['space-between', 'justify']]],
      ['textColor', 'link.color', 'color'],
      ['hoverTextColor', 'link:hover.color', 'color'],
      ['fontSize', 'link.font-size', 'length'],
      ['fontWeight', 'link.font-weight', 'select', WEIGHTS],
      ['padding', 'link.padding', 'box'],
      ['dropdownBackground', 'dropdown.background-color', 'color'],
      ['toggleColor', 'toggle.color', 'color'],
    ],
    account: [
      ['align', 'list.justify-content', 'select', [['flex-start', 'left'], ['center', 'center'], ['flex-end', 'right']]],
      ['itemGap', 'list.gap', 'length'],
      ['textColor', 'link.color', 'color'],
      ['fontSize', 'list.font-size', 'length'],
    ],
    languages: [
      ['align', 'list.justify-content', 'select', [['flex-start', 'left'], ['center', 'center'], ['flex-end', 'right']]],
      ['itemGap', 'list.gap', 'length'],
      ['textColor', 'link.color', 'color'],
      ['currentColor', 'current.color', 'color'],
      ['fontSize', 'list.font-size', 'length'],
      ['fontWeight', 'list.font-weight', 'select', WEIGHTS],
    ],
    anchor: [],
    module: [],
    contact: [
      ['align', 'text-align', 'select', ALIGN.slice(0, 3)],
      ['color', 'color', 'color'],
      ['linkColor', 'link.color', 'color'],
      ['fontSize', 'font-size', 'length'],
      ['lineHeight', 'line-height', 'lineHeight'],
    ],
    social: [
      ['align', 'list.justify-content', 'select', [['flex-start', 'left'], ['center', 'center'], ['flex-end', 'right']]],
      ['iconSize', 'icon.font-size', 'length'],
      ['iconColor', 'icon.color', 'color'],
      ['backgroundColor', 'icon.background-color', 'color'],
      ['hoverIconColor', 'icon:hover.color', 'color'],
      ['hoverBackgroundColor', 'icon:hover.background-color', 'color'],
      ['padding', 'icon.padding', 'length'],
      ['spacing', 'list.gap', 'length'],
      ['radius', 'icon.border-radius', 'box'],
    ],
    icon: [
      ['align', 'text-align', 'select', ALIGN.slice(0, 3)],
      ['iconSize', 'icon.font-size', 'length'],
      ['iconColor', 'icon.color', 'color'],
      ['backgroundColor', 'icon.background-color', 'color'],
      ['hoverIconColor', 'icon:hover.color', 'color'],
      ['hoverBackgroundColor', 'icon:hover.background-color', 'color'],
      ['padding', 'icon.padding', 'length'],
      ['radius', 'icon.border-radius', 'box'],
    ],
    'icon-box': [
      ['align', 'box.text-align', 'select', ALIGN.slice(0, 3)],
      ['textGap', 'box.gap', 'length'],
      ['iconSize', 'icon.font-size', 'length'],
      ['iconColor', 'icon.color', 'color'],
      ['backgroundColor', 'icon.background-color', 'color'],
      ['padding', 'icon.padding', 'length'],
      ['radius', 'icon.border-radius', 'box'],
      ['titleColor', 'title.color', 'color'],
      ['titleSize', 'title.font-size', 'length'],
      ['textColor', 'text.color', 'color'],
      ['textSize', 'text.font-size', 'length'],
    ],
    'image-box': [
      ['align', 'box.text-align', 'select', ALIGN.slice(0, 3)],
      ['textGap', 'box.gap', 'length'],
      ['imageWidth', 'media.width', 'length'],
      ['radius', 'img.border-radius', 'box'],
      ['titleColor', 'title.color', 'color'],
      ['titleSize', 'title.font-size', 'length'],
      ['textColor', 'text.color', 'color'],
      ['textSize', 'text.font-size', 'length'],
    ],
    'icon-list': [
      ['align', 'list.justify-content', 'select', [['flex-start', 'left'], ['center', 'center'], ['flex-end', 'right']]],
      ['itemGap', 'list.gap', 'length'],
      ['iconSize', 'icon.font-size', 'length'],
      ['iconColor', 'icon.color', 'color'],
      ['hoverIconColor', 'icon:hover.color', 'color'],
      ['textGap', 'item.gap', 'length'],
      ['textColor', 'text.color', 'color'],
      ['hoverTextColor', 'text:hover.color', 'color'],
      ['textSize', 'text.font-size', 'length'],
    ],
    'call-to-action': [
      ['align', 'content.text-align', 'select', ALIGN.slice(0, 3)],
      ['imageHeight', 'media.min-height', 'length'],
      ['imageWidth', 'media.width', 'length'],
      ['padding', 'content.padding', 'box'],
      ['backgroundColor', 'content.background-color', 'color'],
      ['titleColor', 'title.color', 'color'],
      ['titleSize', 'title.font-size', 'length'],
      ['textColor', 'text.color', 'color'],
      ['textSize', 'text.font-size', 'length'],
      ['buttonColor', 'button.color', 'color'],
      ['ribbonColor', 'ribbon.background-color', 'color'],
    ],
    accordion: [
      ['titleColor', 'title.color', 'color'],
      ['titleSize', 'title.font-size', 'length'],
      ['iconColor', 'icon.color', 'color'],
      ['iconSize', 'icon.font-size', 'length'],
      ['textColor', 'text.color', 'color'],
      ['textSize', 'text.font-size', 'length'],
      ['borderColor', 'item.border-color', 'color'],
      ['padding', 'title.padding', 'box'],
    ],
    tabs: [
      ['titleColor', 'title.color', 'color'],
      ['activeColor', 'current.color', 'color'],
      ['titleSize', 'bar.font-size', 'length'],
      ['textColor', 'panel.color', 'color'],
      ['textSize', 'panel.font-size', 'length'],
      ['borderColor', 'box.border-color', 'color'],
    ],
    share: [
      ['align', 'list.justify-content', 'select', [['flex-start', 'left'], ['center', 'center'], ['flex-end', 'right']]],
      ['iconColor', 'item.color', 'color'],
      ['backgroundColor', 'item.background-color', 'color'],
      ['hoverIconColor', 'item:hover.color', 'color'],
      ['hoverBackgroundColor', 'item:hover.background-color', 'color'],
      ['spacing', 'list.gap', 'length'],
      ['radius', 'item.border-radius', 'box'],
    ],
    headline: [
      ['align', 'text-align', 'select', ALIGN],
      ['color', 'title.color', 'color'],
      ['fontSize', 'title.font-size', 'length'],
      ['fontWeight', 'title.font-weight', 'select', WEIGHTS],
      ['wordsColor', 'words.color', 'color'],
      ['wordsWeight', 'words.font-weight', 'select', WEIGHTS],
    ],
    pricing: [
      ['backgroundColor', 'box.background-color', 'color'],
      ['radius', 'box.border-radius', 'box'],
      ['padding', 'box.padding', 'box'],
      ['color', 'title.color', 'color'],
      ['priceColor', 'price.color', 'color'],
      ['textColor', 'item.color', 'color'],
      ['buttonColor', 'button.background-color', 'color'],
      ['buttonTextColor', 'button.color', 'color'],
      ['ribbonColor', 'ribbon.background-color', 'color'],
    ],
    form: [
      ['itemGap', 'form.gap', 'length'],
      ['labelColor', 'label.color', 'color'],
      ['textColor', 'input.color', 'color'],
      ['backgroundColor', 'input.background-color', 'color'],
      ['radius', 'input.border-radius', 'box'],
      ['buttonColor', 'button.background-color', 'color'],
      ['buttonTextColor', 'button.color', 'color'],
    ],
    toc: [
      ['titleColor', 'title.color', 'color'],
      ['titleSize', 'title.font-size', 'length'],
      ['textColor', 'link.color', 'color'],
      ['fontSize', 'link.font-size', 'length'],
    ],
    search: [
      ['textColor', 'input.color', 'color'],
      ['backgroundColor', 'input.background-color', 'color'],
      ['radius', 'input.border-radius', 'box'],
      ['buttonColor', 'button.background-color', 'color'],
      ['buttonTextColor', 'button.color', 'color'],
    ],
    map: [
      ['height', 'frame.height', 'length'],
      ['radius', 'frame.border-radius', 'box'],
    ],
    video: [
      ['aspectRatio', 'frame.aspect-ratio', 'select', ['16 / 9', '21 / 9', '4 / 3', '3 / 2', '1 / 1', '9 / 16'].map((ratio) => [ratio, ratio.replace(' / ', ':')])],
      ['radius', 'frame.border-radius', 'box'],
    ],
    gallery: [
      ['columns', 'grid.grid-template-columns', 'select', [1, 2, 3, 4, 5, 6].map((count) => [`repeat(${count},minmax(0,1fr))`, String(count)])],
      ['itemGap', 'grid.gap', 'length'],
      ['imageShape', 'img.aspect-ratio', 'select', SHAPES],
      ['radius', 'img.border-radius', 'box'],
    ],
    carousel: [
      ['slidesShown', 'slide.width', 'select', [1, 2, 3, 4, 5, 6].map((count) => [`${Number((100 / count).toFixed(4))}%`, String(count)])],
      ['imageShape', 'img.aspect-ratio', 'select', SHAPES],
      ['radius', 'img.border-radius', 'box'],
      ['arrowColor', 'arrow.color', 'color'],
      ['arrowSize', 'arrow.font-size', 'length'],
      ['dotColor', 'dots.color', 'color'],
    ],
    'post-content': [
      ['align', 'text-align', 'select', ALIGN],
      ['color', 'color', 'color'],
      ['fontSize', 'font-size', 'length'],
      ['lineHeight', 'line-height', 'lineHeight'],
    ],
    'post-date': [
      ['align', 'text-align', 'select', ALIGN.slice(0, 3)],
      ['color', 'color', 'color'],
      ['fontSize', 'font-size', 'length'],
    ],
    'post-author': [
      ['textColor', 'name.color', 'color'],
      ['fontSize', 'name.font-size', 'length'],
      ['backgroundColor', 'avatar.background-color', 'color'],
      ['bioColor', 'bio.color', 'color'],
    ],
    'post-comments': [],
    'post-terms': [
      ['textColor', 'link.color', 'color'],
      ['fontSize', 'link.font-size', 'length'],
    ],
    'post-navigation': [
      ['arrowSize', 'arrow.font-size', 'length'],
      ['arrowColor', 'arrow.color', 'color'],
      ['hoverArrowColor', 'arrow:hover.color', 'color'],
      ['labelColor', 'label.color', 'color'],
      ['titleColor', 'title.color', 'color'],
      ['titleSize', 'title.font-size', 'length'],
      ['lineColor', 'separator.background-color', 'color'],
    ],
  };
  STYLES['post-title'] = STYLES.heading;
  STYLES['post-info'] = STYLES['icon-list'];
  STYLES['post-image'] = STYLES.image;
  STYLES['post-excerpt'] = STYLES['post-content'];
  // An entrance animation, its speed and its delay once in view (motion.css); the editor shows the element still.
  const MOTION = [
    ['animation', 'animation-name', 'select', ['none', 'l-fade-in', 'l-fade-in-up', 'l-fade-in-down', 'l-fade-in-left', 'l-fade-in-right', 'l-zoom-in',
      'l-slide-in-up', 'l-slide-in-down', 'l-slide-in-left', 'l-slide-in-right', 'l-bounce-in'].map((name) => [name, name])],
    ['animationSpeed', 'animation-duration', 'select', [['2s', 'slow'], ['1.25s', 'normal'], ['0.75s', 'fast']]],
    ['animationDelay', 'animation-delay', 'select', [200, 400, 600, 800, 1000, 1500, 2000].map((ms) => [`${ms}ms`, `${ms} ms`])],
  ];
  const BLOCK_ADVANCED = [['margin', 'margin', 'box'], ['padding', 'padding', 'box'], ['backgroundColor', 'background-color', 'color'],
    ['radius', 'border-radius', 'box'], ['zIndex', 'z-index', 'integer'], ...MOTION];
  const BOX_ADVANCED = [['margin', 'margin', 'box'], ['zIndex', 'z-index', 'integer'], ...MOTION];

  // ---- Fields -------------------------------------------------------------------------------

  const field = (text, control, target, responsive = false) => {
    if (target && !target.id) target.id = uid();
    return h('div', { class: 'field' },
      h(target ? 'label' : 'span', { class: 'field__label ed__label', for: target?.id },
        text, responsive && device !== 'desktop' ? h('span', { class: 'badge badge--neutral' }, S.devices[device]) : null),
      control);
  };
  const hint = (text) => h('p', { class: 'field__hint' }, text);
  const textInput = (text, value, apply, help) => {
    const input = h('input', { class: 'input', value: value ?? '', title: help ?? false, oninput: () => apply(input.value) });
    return field(text, input, input);
  };
  const numberInput = (text, value, apply, integer = false) => {
    const input = h('input', { class: 'input', type: 'number', step: integer ? '1' : 'any', value: String(value ?? '') });
    input.addEventListener('input', () => {
      const number = Number(input.value);
      const ok = input.value.trim() !== '' && Number.isFinite(number) && (!integer || Number.isInteger(number));
      invalid(input, !ok);
      if (ok) apply(number);
    });
    return field(text, input, input);
  };
  const choice = (value, placeholder, options, apply) => {
    const named = (option) => S.values[option] ?? option;
    const control = h('select', { class: 'select', onchange: () => apply(control.value) },
      h('option', { value: '' }, placeholder ? format(S.inherited, named(options.find(([v]) => v === placeholder)?.[1] ?? placeholder)) : S.default),
      options.map(([option, text]) => h('option', { value: option, selected: option === value }, named(text))));
    return [control, control];
  };
  // A number and its unit; no unit for 0 and for a line height that is a multiple of the font size.
  const split = (value) => {
    const match = /^(-?[\d.]+)(px|%|em|rem|vh|vw)?$/.exec(value || '');
    return match ? [match[1], match[2] || ''] : ['', ''];
  };
  const unitSelect = (chosen, onchange, units = UNITS) => h('select', { class: 'select ed__unit', 'aria-label': S.unit, onchange },
    units.map((unit) => h('option', { value: unit, selected: unit === chosen }, unit || '×')));
  const lengthControl = (value, placeholder, apply, units = UNITS) => {
    const [number, unit] = split(value);
    const [shown, shownUnit] = split(placeholder);
    const input = h('input', { class: 'input', type: 'number', step: 'any', value: number, placeholder: shown });
    const pick = (chosen) => (number !== '' || shown !== '' ? chosen : units[0]);
    const unitChoice = unitSelect(pick(number !== '' ? unit : shownUnit), () => update(), units);
    const update = () => {
      const raw = input.value.trim();
      const ok = raw === '' || NUMBER.test(raw);
      invalid(input, !ok);
      if (ok) apply(raw === '' ? '' : raw + unitChoice.value);
    };
    input.addEventListener('input', update);
    return [h('div', { class: 'ed__row' }, input, unitChoice), input];
  };
  const sides = (value) => {
    const parts = value ? value.split(' ') : [];
    const [top = '', right = top, bottom = top, left = right] = parts;
    return [top, right, bottom, left].map(split);
  };
  const boxControl = (value, placeholder, apply) => {
    const values = sides(value);
    const shown = sides(placeholder);
    const unit = values.find(([number, given]) => number !== '' && given)?.[1] || shown.find(([number, given]) => number !== '' && given)?.[1] || 'px';
    const inputs = values.map(([number], index) => h('input', {
      class: 'input', type: 'number', step: 'any', value: number, placeholder: shown[index][0], 'aria-label': S.sides[index],
    }));
    const units = unitSelect(unit, () => update());
    const update = () => {
      const raw = inputs.map((input) => input.value.trim());
      const bad = raw.map((number) => number !== '' && !NUMBER.test(number));
      inputs.forEach((input, index) => invalid(input, bad[index]));
      if (bad.some(Boolean)) return;
      apply(raw.every((number) => number === '') ? '' : raw.map((number) => (number === '' ? '0' : number) + units.value).join(' '));
    };
    inputs.forEach((input) => input.addEventListener('input', update));
    const control = h('div', { class: 'ed__box' },
      inputs.map((input, index) => h('label', { class: 'ed__side' }, input, h('span', {}, S.sides[index]))), units);
    return [control, inputs[0]];
  };
  const colorControl = (value, placeholder, apply) => {
    // A brand colour is used by its variable, so changing it in Brand changes it here too.
    const brand = (color) => config.palette.find((item) => `var(--l-c-${item.key})` === color)?.value ?? color;
    const hex = (color) => (/^#[0-9a-f]{6}$/i.test(brand(color)) ? brand(color) : '#000000');
    const text = h('input', { class: 'input', value, placeholder, spellcheck: 'false', maxlength: '9' });
    const swatch = h('input', { class: 'ed__swatch', type: 'color', value: hex(value || placeholder), 'aria-label': S.props.color });
    text.addEventListener('input', () => {
      const color = text.value.trim();
      const ok = color === '' || COLOR.test(color);
      invalid(text, !ok);
      if (!ok) return;
      swatch.value = hex(color);
      apply(color);
    });
    swatch.addEventListener('input', () => {
      text.value = swatch.value;
      invalid(text, false);
      apply(swatch.value);
    });
    const clear = h('button', {
      type: 'button', class: 'button button--ghost button--small button--icon', 'aria-label': S.clear, title: S.clear,
      onclick: () => { text.value = ''; invalid(text, false); apply(''); },
    }, icon('x-mark'));
    const chips = config.palette.map((item) => {
      const chip = h('button', {
        type: 'button', class: 'ed__chip', title: item.name, 'aria-label': item.name,
        onclick: () => { text.value = `var(--l-c-${item.key})`; invalid(text, false); swatch.value = hex(text.value); apply(text.value); },
      });
      // Set through the style object, which the editor's content security policy allows.
      chip.style.backgroundColor = item.value;
      return chip;
    });
    const row = h('div', { class: 'ed__row' }, swatch, text, clear);
    return [chips.length ? h('div', {}, row, h('div', { class: 'ed__palette' }, chips)) : row, text];
  };
  const numberControl = (value, placeholder, apply, integer) => {
    const input = h('input', { class: 'input', type: 'number', step: integer ? '1' : '0.1', value, placeholder });
    input.addEventListener('input', () => {
      const raw = input.value.trim();
      const ok = raw === '' || (integer ? /^-?\d{1,6}$/ : NUMBER).test(raw);
      invalid(input, !ok);
      if (ok) apply(raw);
    });
    return [input, input];
  };
  const imageControl = (value, apply) => {
    const path = /^url\((\/uploads\/[^)]+)\)$/.exec(value)?.[1];
    const control = h('div', { class: 'ed__image' },
      path ? h('img', { src: config.base + path, alt: '' }) : null,
      h('div', { class: 'ed__row' },
        h('button', {
          type: 'button', class: 'button button--secondary button--small',
          onclick: async () => {
            const item = await pickImage();
            if (item) { apply(`url(${item.path})`); renderPanel(); }
          },
        }, path ? S.change : S.choose),
        // A post template can draw the shown post's featured image.
        config.template ? h('button', {
          type: 'button', class: `button button--${value === 'post-image' ? 'primary' : 'secondary'} button--small`,
          'aria-pressed': String(value === 'post-image'), onclick: () => { apply('post-image'); renderPanel(); },
        }, S.postImage) : null,
        value ? h('button', { type: 'button', class: 'button button--ghost button--small', onclick: () => { apply(''); renderPanel(); } }, S.remove) : null));
    return [control, null];
  };
  const styleField = (node, [name, key, kind, options]) => {
    const value = styleOf(node, device, key);
    const placeholder = inherited(node, key);
    const apply = (next) => setStyle(node, key, next);
    const [control, target] = {
      color: () => colorControl(value, placeholder, apply),
      length: () => lengthControl(value, placeholder, apply),
      lineHeight: () => lengthControl(value, placeholder, apply, ['', 'em', 'px']),
      box: () => boxControl(value, placeholder, apply),
      select: () => choice(value, placeholder, options, apply),
      image: () => imageControl(value, apply),
      number: () => numberControl(value, placeholder, apply, false),
      integer: () => numberControl(value, placeholder, apply, true),
    }[kind]();
    return field(S.props[name], control, target, true);
  };
  // Hidden on a device is display:none there; the next device shows it again only if it is not hidden too.
  const hiding = (node) => {
    const shown = node.type === 'column' ? 'flex' : 'block';
    const hidden = {};
    let current = shown;
    for (const at of DEVICES) {
      current = styleOf(node, at, 'display') || current;
      hidden[at] = current === 'none';
    }
    const apply = () => {
      remember();
      let before = shown;
      for (const at of DEVICES) {
        const wanted = hidden[at] ? 'none' : shown;
        writeStyle(node, at, 'display', wanted === before ? '' : wanted);
        before = wanted;
      }
      changed();
    };
    return h('fieldset', { class: 'ed__hide' },
      h('legend', { class: 'field__label' }, S.hideOn),
      DEVICES.map((at) => h('label', { class: 'check' },
        h('input', { class: 'switch', type: 'checkbox', checked: hidden[at], onchange: (event) => { hidden[at] = event.target.checked; apply(); } }),
        h('span', {}, S.devices[at]))));
  };
  // Kept at the top or the bottom of the window while the page scrolls past, on this device and the smaller ones,
  // above what scrolls under it.
  const sticking = (node) => {
    const edge = (at) => (at('bottom') !== '' ? 'bottom' : 'top');
    const position = styleOf(node, device, 'position');
    const value = position === 'static' ? 'none' : position === 'sticky' ? edge((key) => styleOf(node, device, key)) : '';
    const before = inherited(node, 'position');
    const placeholder = before === 'static' ? 'none' : before === 'sticky' ? edge((key) => inherited(node, key)) : '';
    const [control] = choice(value, placeholder, [['none', S.stickNone], ['top', S.stickTop], ['bottom', S.stickBottom]], (next) => {
      remember();
      writeStyle(node, device, 'position', next === '' ? '' : next === 'none' ? 'static' : 'sticky');
      writeStyle(node, device, 'top', next === 'top' ? styleOf(node, device, 'top') || '0' : '');
      writeStyle(node, device, 'bottom', next === 'bottom' ? styleOf(node, device, 'bottom') || '0' : '');
      if ((next === 'top' || next === 'bottom') && !styleOf(node, 'desktop', 'z-index')) writeStyle(node, 'desktop', 'z-index', '99');
      changed(true);
    });
    return field(S.sticky, control, control, true);
  };

  // The id in a YouTube link: watch, youtu.be, embed, shorts or live; empty for anything else.
  const youtubeId = (link) => /(?:youtu\.be\/|[?&]v=|\/embed\/|\/shorts\/|\/live\/)([A-Za-z0-9_-]{11})/.exec(link)?.[1] ?? '';
  // A YouTube video behind a section. It plays where the site's settings allow YouTube; elsewhere the background shows.
  const videoField = (node) => {
    const input = h('input', {
      class: 'input', type: 'url', placeholder: 'https://youtu.be/…', value: node.video ? `https://youtu.be/${node.video.youtube}` : '',
      onchange: (event) => {
        const id = youtubeId(event.target.value);
        remember();
        if (id) node.video = { youtube: id, start: node.video?.youtube === id ? node.video.start : 0 };
        else delete node.video;
        changed(true);
      },
    });
    return field(S.backgroundVideo, input, input);
  };

  // ---- The panel ----------------------------------------------------------------------------

  const panel = $('[data-ed-panel]');
  const tabs = (items, current, choose) => h('div', { class: 'tabs ed__tabs', role: 'tablist' },
    items.map(([key, text]) => h('button', {
      class: 'tabs__tab', type: 'button', role: 'tab', 'aria-selected': String(key === current), onclick: () => choose(key),
    }, text)));
  const WIDGETS = [['heading', 'document-text'], ['text', 'bars-3'], ['image', 'photo'], ['button', 'link'], ['spacer', 'arrows-right-left'],
    ['divider', 'ellipsis-horizontal'], ['counter', 'chart-bar'], ['posts', 'newspaper'], ['site-logo', 'sparkles'], ['menu', 'bars-3'], ['languages', 'language'], ['account', 'user-circle'],
    ['icon', 'star'], ['icon-box', 'rectangle-group'], ['image-box', 'identification'], ['icon-list', 'list-bullet'],
    ['gallery', 'rectangle-stack'], ['carousel', 'arrow-path'], ['video', 'play-circle'], ['lottie', 'sparkles'], ['accordion', 'chevron-down'], ['tabs', 'folder'], ['share', 'share'], ['map', 'map-pin'], ['pricing', 'currency-dollar'], ['calendar', 'calendar'], ['headline', 'sparkles'], ['form', 'envelope'], ['search', 'magnifying-glass'], ['toc', 'queue-list'], ['sitemap', 'map'],
    ['call-to-action', 'megaphone'],
    ['social', 'users'], ['contact', 'building-office'], ['anchor', 'bars-arrow-down'], ['inner', 'squares-2x2'], ['container', 'rectangle-group'],
    ['html', 'puzzle-piece']];
  // A post template also places the parts of the post it draws.
  if (config.template) {
    WIDGETS.unshift(['post-title', 'document-text'], ['post-content', 'bars-3'], ['post-image', 'photo'], ['post-excerpt', 'queue-list'],
      ['post-date', 'calendar'], ['post-terms', 'tag'], ['post-author', 'user-circle'], ['post-comments', 'chat-bubble-left-right'], ['post-info', 'information-circle'], ['post-navigation', 'arrow-right']);
  }
  const widgetsPanel = () => h('div', { class: 'ed__section' },
    h('p', { class: 'ed__heading' }, S.addSection),
    h('div', { class: 'ed__layouts' }, [1, 2, 3, 4].map((count) => h('button', {
      type: 'button', class: 'ed__layout', title: S.layouts[count - 1], 'aria-label': S.layouts[count - 1], onclick: () => addSection(count),
    }, Array.from({ length: count }, () => h('span'))))),
    h('p', { class: 'ed__heading' }, S.addContainer),
    h('div', { class: 'ed__layouts' }, (can.design ? [1, 2, 3, 4] : [1]).map((count) => h('button', {
      type: 'button', class: 'ed__layout ed__layout--box', title: S.containers[count - 1], 'aria-label': S.containers[count - 1],
      onclick: () => addContainer(count),
    }, Array.from({ length: count }, () => h('span'))))),
    config.sections.length ? h('p', { class: 'ed__heading' }, S.syncedSections) : null,
    config.sections.length ? h('div', { class: 'ed__widgets' }, config.sections.map((item) => h('button', {
      type: 'button', class: 'ed__widget', onclick: () => addSynced(item.id),
    }, icon('link'), h('span', {}, item.title)))) : null,
    config.ready.length ? h('p', { class: 'ed__heading' }, S.readySections) : null,
    config.ready.length ? h('div', { class: 'ed__widgets' }, config.ready.map((item) => h('button', {
      type: 'button', class: 'ed__widget', onclick: () => addSynced(null, item.section),
    }, icon('sparkles'), h('span', {}, item.title)))) : null,
    h('p', { class: 'ed__heading' }, S.widgets),
    h('div', { class: 'ed__widgets' }, WIDGETS.filter(([type]) => type !== 'html' || can.html).map(([type, glyph]) => h('button', {
      type: 'button', class: 'ed__widget', onclick: () => addWidget(type),
    }, icon(glyph), h('span', {}, S.types[type])),
    ), config.moduleBlocks.map((kind) => h('button', {
      type: 'button', class: 'ed__widget', onclick: () => addWidget('module', kind),
    }, icon(kind.icon || 'puzzle-piece'), h('span', {}, kind.label)))),
  );
  // The fields its type has: the value of each by its input name, a group or a repeater's row under its name.
  const customFields = (settings) => {
    let group = '';
    return customInputs.flatMap((item) => {
      const set = (value) => {
        if (value === '') delete page.fields[item.name];
        else page.fields[item.name] = value;
        settings();
      };
      const value = page.fields[item.name] ?? '';
      let control;
      if (item.kind === 'image' || item.kind === 'file') {
        control = field(item.label, h('div', { class: 'ed__image' },
          value !== '' && item.src ? h('img', { src: config.base + item.src, alt: '' }) : null,
          h('div', { class: 'ed__row' },
            h('button', {
              type: 'button', class: 'button button--secondary button--small',
              onclick: async () => {
                const chosen = await pickImage();
                if (!chosen) return;
                item.src = chosen.path;
                set(String(chosen.id));
                renderPanel();
              },
            }, value === '' ? S.choose : S.change),
            value === '' ? null : h('button', {
              type: 'button', class: 'button button--ghost button--small', onclick: () => { set(''); renderPanel(); },
            }, S.remove))));
      } else if (item.kind === 'bool') {
        control = h('label', { class: 'check' }, h('input', {
          class: 'checkbox', type: 'checkbox', checked: value === '1', onchange: (event) => set(event.target.checked ? '1' : ''),
        }), item.label);
      } else if (item.kind === 'choice' || item.kind === 'entry') {
        const select = h('select', { class: 'select', onchange: () => set(select.value) },
          h('option', { value: '' }), item.options.map(([option, text]) => h('option', { value: option, selected: option === value }, text)));
        control = field(item.label, select, select);
      } else {
        const type = { number: 'number', date: 'date' }[item.kind] ?? 'text';
        const input = h('input', { class: 'input', type, step: type === 'number' ? 'any' : false, value, oninput: () => set(input.value.trim()) });
        control = field(item.label, input, input);
      }
      const heading = item.group !== '' && item.group !== group ? h('p', { class: 'ed__heading' }, item.group) : null;
      group = item.group;

      return [heading, control];
    });
  };
  const pagePanel = () => {
    const settings = () => { version++; updateBar(); };
    const parent = h('select', {
      class: 'select', onchange: () => { page.parent_id = parent.value === '' ? null : Number(parent.value); settings(); },
    }, h('option', { value: '' }, S.noParent), config.parents.map((item) => h('option', {
      value: item.id, selected: item.id === page.parent_id,
    }, '— '.repeat(item.depth) + item.title)));
    return h('div', { class: 'ed__section form' },
      textInput(S.title, page.title, (value) => { page.title = value; settings(); }),
      // A template has no address of its own.
      config.template ? null : textInput(S.address, page.slug, (value) => { page.slug = value; settings(); }, S.addressHint),
      config.template ? null : field(S.parent, parent, parent),
      config.template ? null : (() => {
        const select = h('select', { class: 'select', onchange: () => { page.frame = select.value; settings(); } },
          [['theme', S.frameTheme], ['full', S.frameFull], ['canvas', S.frameCanvas]].map(([value, text]) => h('option', {
            value, selected: page.frame === value,
          }, text)));
        return field(S.frame, select, select);
      })(),
      config.template ? null : h('label', { class: 'check' }, h('input', {
        class: 'checkbox', type: 'checkbox', checked: page.show_title, onchange: (event) => { page.show_title = event.target.checked; settings(); },
      }), S.showTitle),
      config.template ? null : h('label', { class: 'check' }, h('input', {
        class: 'checkbox', type: 'checkbox', checked: page.members_only, onchange: (event) => { page.members_only = event.target.checked; settings(); },
      }), S.membersOnly),
      ...(config.template ? [] : [['publish_at', S.publishOn, S.publishOnHint], ['unpublish_at', S.unpublishOn, S.unpublishOnHint]].map(([key, text, help]) => {
        const input = h('input', {
          class: 'input', type: 'datetime-local', value: page[key], title: help, onchange: () => { page[key] = input.value; settings(); },
        });
        return field(text, input, input);
      })),
      ...(config.template ? [] : customFields(settings)),
      // What search engines and link previews show: the page's own title, summary and image unless set here.
      config.template ? null : h('p', { class: 'ed__heading' }, S.search),
      ...(config.template ? [] : (() => {
        const seo = (key, value) => {
          page.seo = { ...page.seo, [key]: value };
          if (value === '' || value === false || value === null) delete page.seo[key];
          settings();
        };
        const title = h('input', { class: 'input', value: page.seo.title ?? '', placeholder: page.title, maxlength: 190, oninput: () => seo('title', title.value) });
        const description = h('textarea', {
          class: 'textarea', rows: 3, maxlength: 320, placeholder: config.excerpt, oninput: () => seo('description', description.value),
        }, page.seo.description ?? '');
        const keyword = h('input', { class: 'input', value: page.seo.keyword ?? '', maxlength: 100, oninput: () => seo('keyword', keyword.value) });
        drawChecks();
        return [
          field(S.keyword, h('div', {}, keyword, keywordList), keyword),
          field(S.searchTitle, title, title),
          field(S.searchDescription, description, description),
          field(S.socialImage, h('div', { class: 'ed__image' },
            page.seo.image && seoImage ? h('img', { src: config.base + seoImage, alt: '' }) : null,
            h('div', { class: 'ed__row' },
              h('button', {
                type: 'button', class: 'button button--secondary button--small',
                onclick: async () => {
                  const item = await pickImage();
                  if (!item) return;
                  seoImage = item.path;
                  seo('image', item.id);
                  renderPanel();
                },
              }, page.seo.image ? S.change : S.choose),
              page.seo.image ? h('button', {
                type: 'button', class: 'button button--ghost button--small', onclick: () => { seo('image', null); renderPanel(); },
              }, S.remove) : null))),
          h('label', { class: 'check' }, h('input', {
            class: 'checkbox', type: 'checkbox', checked: !!page.seo.noindex, onchange: (event) => seo('noindex', event.target.checked),
          }), S.noindex),
        ];
      })()),
      // Its versions in the site's other languages, linked at once, apart from the page's own saves.
      config.translations.length ? h('p', { class: 'ed__heading' }, S.translations) : null,
      ...config.translations.map((item) => {
        const select = h('select', {
          class: 'select',
          onchange: async () => {
            try {
              await post(config.urls.translations, { locale: item.locale, id: Number(select.value) });
              item.chosen = Number(select.value) || null;
              toast(S.translationSaved, 'success');
            } catch (error) {
              select.value = String(item.chosen ?? 0);
              toast(error.message, 'danger');
            }
          },
        }, h('option', { value: '0' }, '—'), Object.entries(item.choices).map(([id, title]) => h('option', {
          value: id, selected: Number(id) === item.chosen,
        }, title)));
        return field(item.locale.toUpperCase(), select, select);
      }));
  };
  const textTools = () => h('div', { class: 'ed__toolbar', role: 'toolbar', 'aria-label': S.formatting },
    [['bold', S.bold, h('strong', {}, 'B')], ['italic', S.italic, h('em', {}, 'I')], ['insertUnorderedList', S.bulletList, icon('list-bullet')],
      ['insertOrderedList', S.numberList, icon('numbered-list')], ['createLink', S.link, icon('link')]]
      .map(([command, text, glyph]) => h('button', {
        type: 'button', class: 'button button--secondary button--small button--icon', 'aria-label': text, title: text,
        // Keeps the focus, and with it the selected text, in the page.
        onmousedown: (event) => event.preventDefault(),
        onclick: () => runCommand(command),
      }, glyph)));
  // A box's title and text are inline HTML; their fields edit them as text, with line breaks.
  const plain = (html) => new DOMParser().parseFromString(html.replace(/<br\s*\/?>/gi, '\n'), 'text/html').body.textContent;
  const lines = (text) => escapeHtml(text).replace(/\n/g, '<br>');
  const contentFields = (node) => {
    const content = node.content;
    const set = (key) => (value) => {
      remember(`${node.id}:${key}`);
      content[key] = value;
      changed();
    };
    // The icon of the block, or of one item of a list: a preview, a button to choose it, and one to go without.
    const iconPicker = (owner, optional, key = 'icon') => h('div', { class: 'ed__row' },
      owner[key] === '' ? null : owner[key].startsWith('media:') ? h('span', { class: 'muted' }, S.uploadedIcon)
        : icon(owner[key], config.blockIcons, 'ed__icon-preview'),
      h('button', {
        type: 'button', class: 'button button--secondary button--small',
        onclick: async () => {
          const icon = await pickIcon();
          if (icon === null) return;
          remember();
          owner[key] = icon;
          changed(true);
        },
      }, owner[key] === '' ? S.chooseIcon : S.change),
      optional && owner[key] !== '' ? tool('x-mark', S.noIcon, () => { remember(); owner[key] = ''; changed(true); }) : null);
    const iconField = () => field(S.types.icon, iconPicker(content, node.type !== 'icon'));
    const tagField = () => field(S.tag, ...(() => {
      const control = h('select', { class: 'select', onchange: () => set('tag')(control.value) },
        ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div', 'span'].map((tag) => h('option', { value: tag, selected: tag === content.tag }, tag.toUpperCase())));
      return [control, control];
    })());
    const imageField = (text = S.types.image) => field(text, h('div', { class: 'ed__image' },
        content.src ? h('img', { src: config.base + content.src, alt: '' }) : null,
        h('button', {
          type: 'button', class: 'button button--secondary button--small',
          onclick: async () => {
            const item = await pickImage();
            if (!item) return;
            remember();
            Object.assign(content, { media: item.id, src: item.path, alt: content.alt || item.alt });
            changed(true);
          },
        }, content.media ? S.change : S.choose)));
    const choose = (key, options, text) => {
      const control = h('select', { class: 'select', onchange: () => set(key)(control.value) },
        options.map(([value, label]) => h('option', { value, selected: value === content[key] }, label)));
      return field(text, control, control);
    };
    const boxFields = () => {
      const text = h('textarea', { class: 'textarea', rows: '4', oninput: () => set('text')(lines(text.value)) });
      text.value = plain(content.text);
      const position = h('select', { class: 'select', onchange: () => set('position')(position.value) },
        ['top', 'left', 'right'].map((value) => h('option', { value, selected: value === content.position }, S.values[value])));
      return [
        textInput(S.title, plain(content.title), (value) => set('title')(lines(value))),
        field(S.types.text, text, text),
        textInput(S.link, content.url, set('url'), S.linkHint),
        tagField(),
        field(S.position, position, position),
      ];
    };
    switch (node.type) {
      case 'heading':
        return [hint(S.editOnPage), field(S.tag, ...(() => {
          const control = h('select', { class: 'select', onchange: () => set('tag')(control.value) },
            ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div', 'span'].map((tag) => h('option', { value: tag, selected: tag === content.tag }, tag.toUpperCase())));
          return [control, control];
        })())];
      case 'text':
        return [hint(S.editOnPage), textTools()];
      case 'share': {
        const networks = ['facebook', 'x', 'linkedin', 'email', 'print'];
        const pick = (network) => h('label', { class: 'check' }, h('input', {
          class: 'checkbox', type: 'checkbox', checked: content.networks.includes(network),
          onchange: (event) => set('networks')(networks.filter((each) => (each === network ? event.target.checked : content.networks.includes(each)))),
        }), S.shares[network]);
        return [
          field(S.shareTo, h('div', {}, networks.map(pick))),
          h('label', { class: 'check' }, h('input', {
            class: 'checkbox', type: 'checkbox', checked: content.labels, onchange: (event) => set('labels')(event.target.checked),
          }), S.showNames),
        ];
      }
      case 'headline': {
        const words = h('textarea', { class: 'textarea', rows: '4', oninput: () => set('words')(words.value.split('\n').map((word) => word.trim()).filter(Boolean)) });
        words.value = content.words.join('\n');
        return [
          textInput(S.textBefore, content.before, set('before')),
          field(S.headlineWords, words, words),
          textInput(S.textAfter, content.after, set('after')),
          field(S.tag, ...(() => {
            const control = h('select', { class: 'select', onchange: () => set('tag')(control.value) },
              ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div', 'span'].map((tag) => h('option', { value: tag, selected: tag === content.tag }, tag.toUpperCase())));
            return [control, control];
          })()),
          field(S.effect, ...(() => {
            const control = h('select', { class: 'select', onchange: () => set('effect')(control.value) },
              Object.entries(S.effects).map(([effect, text]) => h('option', { value: effect, selected: effect === content.effect }, text)));
            return [control, control];
          })()),
          numberInput(S.pause, content.delay, set('delay'), true),
        ];
      }
      case 'pricing': {
        const features = content.features;
        const edit = (apply, key = null) => { remember(key); apply(); changed(key === null); };
        return [
          textInput(S.title, content.title, set('title')),
          textInput(S.price, content.price, set('price')),
          textInput(S.salePrice, content.sale, set('sale')),
          textInput(S.currency, content.currency, set('currency')),
          h('label', { class: 'check' }, h('input', {
            class: 'checkbox', type: 'checkbox', checked: content.after, onchange: (event) => set('after')(event.target.checked),
          }), S.currencyAfter),
          textInput(S.period, content.period, set('period')),
          ...features.map((feature, index) => {
            const text = h('input', {
              class: 'input', value: feature.text, 'aria-label': S.types['icon-list'],
              oninput: () => edit(() => { feature.text = text.value; }, `${node.id}:feature:${index}`),
            });
            return h('div', { class: 'ed__social' },
              h('div', { class: 'ed__row' }, text, tool('trash', S.remove, () => edit(() => features.splice(index, 1)))),
              h('label', { class: 'check' }, h('input', {
                class: 'checkbox', type: 'checkbox', checked: feature.off, onchange: (event) => edit(() => { feature.off = event.target.checked; }),
              }), S.notIncluded));
          }),
          features.length < 50 ? h('button', {
            type: 'button', class: 'button button--secondary button--small',
            onclick: () => edit(() => features.push({ text: S.newItem, off: false })),
          }, icon('plus'), S.addItem) : null,
          textInput(S.types.button, content.button, set('button')),
          textInput(S.link, content.url, set('url'), S.linkHint),
          textInput(S.ribbon, content.ribbon, set('ribbon')),
          choose('tag', ['h2', 'h3', 'h4', 'h5', 'h6', 'p'].map((tag) => [tag, tag.toUpperCase()]), S.tag),
        ];
      }
      case 'calendar': {
        const events = content.events;
        const edit = (apply, key = null) => { remember(key); apply(); changed(key === null); };
        const today = new Date().toISOString().slice(0, 10);
        // A day, or a day and time: a date input shows no time, so an all-day event keeps only the day.
        const when = (event, key, text) => {
          const input = h('input', {
            class: 'input', type: event.all ? 'date' : 'datetime-local', value: event[key], 'aria-label': text,
            oninput: () => edit(() => { event[key] = input.value; }, `${node.id}:${key}:${events.indexOf(event)}`),
          });
          return field(text, input, input);
        };
        return [
          ...events.map((event, index) => {
            const title = h('input', {
              class: 'input', value: event.title, 'aria-label': S.title,
              oninput: () => edit(() => { event.title = title.value; }, `${node.id}:title:${index}`),
            });
            const text = h('textarea', {
              class: 'textarea', rows: '3', 'aria-label': S.eventText,
              oninput: () => edit(() => { event.text = text.value; }, `${node.id}:text:${index}`),
            });
            text.value = event.text;
            const url = h('input', {
              class: 'input', value: event.url, 'aria-label': S.link,
              oninput: () => edit(() => { event.url = url.value; }, `${node.id}:url:${index}`),
            });
            return h('div', { class: 'ed__social' },
              h('div', { class: 'ed__row' }, title, tool('trash', S.remove, () => edit(() => events.splice(index, 1)))),
              when(event, 'start', S.starts),
              when(event, 'end', S.ends),
              h('label', { class: 'check' }, h('input', {
                class: 'checkbox', type: 'checkbox', checked: event.all,
                onchange: (change) => edit(() => {
                  event.all = change.target.checked;
                  event.start = event.start.slice(0, event.all ? 10 : 16);
                  event.end = event.end.slice(0, event.all ? 10 : 16);
                }),
              }), S.allDay),
              url,
              text);
          }),
          events.length < 200 ? h('button', {
            type: 'button', class: 'button button--secondary button--small',
            onclick: () => edit(() => events.push({ title: S.newEvent, start: today, end: '', all: true, url: '', text: '' })),
          }, icon('plus'), S.addEvent) : null,
        ];
      }
      case 'toc': {
        const check = (text, checked, apply) => h('label', { class: 'check' }, h('input', {
          class: 'checkbox', type: 'checkbox', checked, onchange: (event) => apply(event.target.checked),
        }), text);
        return [
          textInput(S.title, content.title, set('title')),
          h('p', { class: 'field__label ed__label' }, S.headingLevels),
          ...[1, 2, 3, 4, 5, 6].map((level) => check(`H${level}`, content.levels.includes(level), (on) => set('levels')(
            [1, 2, 3, 4, 5, 6].filter((each) => (each === level ? on : content.levels.includes(each)))))),
          check(S.numberList, content.numbers, set('numbers')),
          check(S.postContentOnly, content.scope === 'content', (on) => set('scope')(on ? 'content' : '')),
        ];
      }
      case 'sitemap': {
        const sections = content.sections;
        const edit = (apply, key = null) => { remember(key); apply(); changed(key === null); };
        const select = (label, options, value, apply) => {
          const control = h('select', { class: 'select', 'aria-label': label, onchange: () => edit(() => apply(control.value)) },
            options.map(([key, text]) => h('option', { value: key, selected: key === value }, text)));
          return control;
        };
        return [
          field(S.columns, ...(() => {
            const control = select(S.columns, [1, 2, 3, 4, 5, 6].map((count) => [count, String(count)]), content.columns,
              (value) => { content.columns = Number(value); });
            return [control, control];
          })()),
          choose('tag', ['h2', 'h3', 'h4', 'h5', 'h6', 'p'].map((tag) => [tag, tag.toUpperCase()]), S.tag),
          ...sections.map((section, index) => {
            const title = h('input', {
              class: 'input', value: section.title, 'aria-label': S.title,
              oninput: () => edit(() => { section.title = title.value; }, `${node.id}:title:${index}`),
            });
            const terms = section.source === 'category' || section.source === 'tag';
            return h('div', { class: 'ed__social' },
              h('div', { class: 'ed__row' },
                select(S.listOf, Object.entries(S.sitemapSources), section.source, (value) => {
                  // A title left as the list's name follows it, and terms go by name.
                  if (section.title === S.sitemapSources[section.source]) section.title = S.sitemapSources[value];
                  if ((value === 'category' || value === 'tag') && !['az', 'za'].includes(section.order)) section.order = 'az';
                  section.source = value;
                }),
                tool('trash', S.remove, () => edit(() => sections.splice(index, 1)))),
              title,
              select(S.postOrder, Object.entries(S.sitemapOrders).filter(([key]) => !terms || key === 'az' || key === 'za'),
                section.order, (value) => { section.order = value; }),
              terms ? h('label', { class: 'check' }, h('input', {
                class: 'checkbox', type: 'checkbox', checked: section.empty, onchange: (event) => edit(() => { section.empty = event.target.checked; }),
              }), S.showEmpty) : null);
          }),
          sections.length < 10 ? h('button', {
            type: 'button', class: 'button button--secondary button--small',
            onclick: () => edit(() => sections.push({ source: 'page', title: S.sitemapSources.page, order: 'newest', empty: false })),
          }, icon('plus'), S.addList) : null,
        ];
      }
      case 'search':
        return [
          textInput(S.placeholder, content.placeholder, set('placeholder')),
          textInput(S.buttonLabel, content.button, set('button')),
          h('label', { class: 'check' }, h('input', {
            class: 'checkbox', type: 'checkbox', checked: content.live, onchange: (event) => set('live')(event.target.checked),
          }), S.liveResults),
        ];
      case 'map':
        return [
          textInput(S.mapAddress, content.address, set('address')),
          numberInput(S.mapZoom, content.zoom, set('zoom'), true),
        ];
      case 'video':
        return [
          textInput(S.youtubeLink, content.youtube ? `https://youtu.be/${content.youtube}` : '', (value) => set('youtube')(youtubeId(value))),
          imageField(S.cover),
        ];
      case 'lottie':
        return [
          field(S.types.lottie, h('div', { class: 'ed__image' },
            content.src ? h('span', { class: 'muted' }, content.src.split('/').pop()) : null,
            h('button', {
              type: 'button', class: 'button button--secondary button--small',
              onclick: async () => {
                const item = await pickImage(true);
                if (!item) return;
                remember();
                Object.assign(content, { media: item.id, src: item.path });
                changed(true);
              },
            }, content.media ? S.change : S.chooseAnimation))),
          textInput(S.animationAlt, content.label, set('label')),
          h('label', { class: 'check' }, h('input', {
            class: 'checkbox', type: 'checkbox', checked: content.loop, onchange: (event) => set('loop')(event.target.checked),
          }), S.repeat),
        ];
      case 'image':
        return [
          imageField(),
          textInput(S.alt, content.alt, set('alt')),
          textInput(S.link, content.url, set('url'), S.linkHint),
        ];
      case 'button': {
        const side = h('select', { class: 'select', onchange: () => set('position')(side.value) },
          ['left', 'right'].map((value) => h('option', { value, selected: value === (content.position || 'left') }, S.values[value])));
        content.icon ??= '';
        return [
          textInput(S.label, content.label, set('label')), textInput(S.link, content.url, set('url'), S.linkHint),
          iconField(), content.icon === '' ? null : field(S.iconPosition, side, side),
        ];
      }
      case 'counter':
        return [
          numberInput(S.start, content.start, set('start')),
          numberInput(S.end, content.end, set('end')),
          textInput(S.prefix, content.prefix, set('prefix')),
          textInput(S.suffix, content.suffix, set('suffix')),
          numberInput(S.duration, content.duration, set('duration'), true),
          field(S.separator, ...(() => {
            const control = h('select', { class: 'select', onchange: () => set('separator')(control.value) },
              ['', ',', '.', ' ', "'"].map((mark, index) => h('option', { value: mark, selected: mark === content.separator }, S.separators[index])));
            return [control, control];
          })()),
          textInput(S.counterTitle, content.title, set('title')),
        ];
      case 'post-title':
        return [field(S.tag, ...(() => {
          const control = h('select', { class: 'select', onchange: () => set('tag')(control.value) },
            ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div', 'span'].map((tag) => h('option', { value: tag, selected: tag === content.tag }, tag.toUpperCase())));
          return [control, control];
        })())];
      case 'posts': {
        const check = (key, text) => h('label', { class: 'check' }, h('input', {
          class: 'checkbox', type: 'checkbox', checked: content[key] !== false, onchange: (event) => set(key)(event.target.checked),
        }), text);
        const offByDefault = (key, text) => h('label', { class: 'check' }, h('input', {
          class: 'checkbox', type: 'checkbox', checked: content[key] === true, onchange: (event) => set(key)(event.target.checked),
        }), text);
        const category = h('select', { class: 'select', onchange: () => set('category')(category.value === '' ? null : Number(category.value)) },
          h('option', { value: '' }, S.allCategories),
          config.categories.map(([id, name]) => h('option', { value: String(id), selected: id === content.category }, name)));
        const leave = h('select', {
          class: 'select', multiple: true, size: Math.min(6, config.categories.length),
          onchange: () => set('leave')([...leave.selectedOptions].map((option) => Number(option.value))),
        }, config.categories.map(([id, name]) => h('option', { value: String(id), selected: (content.leave ?? []).includes(id) }, name)));
        const type = content.type ?? 'post';
        const kind = h('select', { class: 'select', onchange: () => { remember(); content.type = kind.value; changed(true); } },
          [['post', S.postsKind], ...config.contentTypes].map(([value, text]) => h('option', { value, selected: value === type }, text)));
        return [
          config.contentTypes.length > 0 ? field(S.listOf, kind, kind) : null,
          numberInput(S.postCount, content.count, (count) => set('count')(Math.min(12, Math.max(1, count))), true),
          type === 'post' ? field(S.postCategory, category, category) : null,
          type === 'post' && config.categories.length > 0 ? field(S.leaveOut, leave, leave) : null,
          choose('look', Object.entries(S.looks), S.look),
          choose('layout', Object.entries(S.postLayouts), S.layout),
          choose('order', Object.entries(S.postOrders), S.postOrder),
          check('image', S.showImage),
          check('date', S.showDate),
          content.date !== false ? choose('format', Object.entries(S.dateFormats), S.dateFormat) : null,
          offByDefault('author', S.showAuthor),
          type === 'post' ? offByDefault('badge', S.showBadge) : null,
          check('excerpt', S.showExcerpt),
          textInput(S.readMore, content.more ?? '', set('more')),
        ];
      }
      case 'site-logo':
      case 'languages':
      case 'account':
        return [];
      case 'menu': {
        const choose = (key, options) => {
          const control = h('select', { class: 'select', onchange: () => set(key)(control.value) },
            options.map(([value, text]) => h('option', { value, selected: value === content[key] }, text)));
          return control;
        };
        const menus = Object.entries(config.menus);
        const which = choose('menu', [['', S.chooseMenu], ...menus]);
        const layout = choose('layout', [['horizontal', S.horizontal], ['vertical', S.vertical]]);
        const toggle = choose('toggle', [['tablet', S.foldTablet], ['mobile', S.foldMobile], ['none', S.foldNever]]);
        return [
          field(S.types.menu, which, which),
          menus.length === 0 ? hint(S.noMenus) : null,
          field(S.menuLayout, layout, layout),
          field(S.fold, toggle, toggle),
        ];
      }
      case 'anchor': {
        const input = h('input', {
          class: 'input', value: content.anchor, spellcheck: 'false', maxlength: '64', title: S.anchorHint,
          oninput: () => {
            // Kept as the site keeps it: letters, digits, _ and -.
            const clean = input.value.replace(/[^A-Za-z0-9_-]/g, '');
            if (clean !== input.value) input.value = clean;
            set('anchor')(clean);
          },
        });
        return [field(S.anchorName, input, input)];
      }
      case 'module': {
        const kind = config.moduleBlocks.find((one) => one.module === content.module);
        if (!kind) return [];
        const which = h('select', { class: 'select', onchange: () => set('item')(which.value) },
          kind.items.map(([value, text]) => h('option', { value, selected: value === content.item }, text)));
        return [field(kind.label, which, which)];
      }
      case 'contact': {
        const which = h('select', { class: 'select', onchange: () => set('field')(which.value) },
          Object.entries(S.contactFields).map(([value, text]) => h('option', { value, selected: value === content.field }, text)));
        return [field(S.detail, which, which)];
      }
      case 'social': {
        const items = content.items;
        const edit = (apply, key = null) => { remember(key); apply(); changed(key === null); };
        const site = h('label', { class: 'check', title: S.siteProfilesHint }, h('input', {
          class: 'checkbox', type: 'checkbox', checked: content.site === true, onchange: (event) => edit(() => { content.site = event.target.checked; }),
        }), S.siteProfiles);
        if (content.site === true) return [site];
        return [
          site,
          ...items.map((item, index) => {
            const network = h('select', { class: 'select', 'aria-label': S.network, onchange: () => edit(() => { item.network = network.value; }) },
              Object.entries(S.networks).map(([value, text]) => h('option', { value, selected: value === item.network }, text)));
            const url = h('input', {
              class: 'input', value: item.url, spellcheck: 'false', placeholder: 'https://…', 'aria-label': S.link, title: S.linkHint,
              oninput: () => edit(() => { item.url = url.value; }, `${node.id}:url:${index}`),
            });
            return h('div', { class: 'ed__social' },
              h('div', { class: 'ed__row' }, network, tool('trash', S.remove, () => edit(() => items.splice(index, 1)))),
              url);
          }),
          items.length < 20 ? h('button', {
            type: 'button', class: 'button button--secondary button--small',
            onclick: () => edit(() => items.push({ network: 'facebook', url: '' })),
          }, icon('plus'), S.addIcon) : null,
        ];
      }
      case 'icon':
        return [iconField(), textInput(S.link, content.url, set('url'), S.linkHint)];
      case 'icon-list': {
        const items = content.items;
        const edit = (apply, key = null) => { remember(key); apply(); changed(key === null); };
        const layout = h('select', { class: 'select', onchange: () => set('layout')(layout.value) },
          [['vertical', S.vertical], ['horizontal', S.horizontal]].map(([value, text]) => h('option', { value, selected: value === content.layout }, text)));
        return [
          field(S.menuLayout, layout, layout),
          ...items.map((item, index) => {
            const text = h('input', {
              class: 'input', value: plain(item.text), 'aria-label': S.types.text,
              oninput: () => edit(() => { item.text = lines(text.value); }, `${node.id}:text:${index}`),
            });
            const url = h('input', {
              class: 'input', value: item.url, spellcheck: 'false', placeholder: S.link, 'aria-label': S.link, title: S.linkHint,
              oninput: () => edit(() => { item.url = url.value; }, `${node.id}:url:${index}`),
            });
            return h('div', { class: 'ed__social' },
              h('div', { class: 'ed__row' }, iconPicker(item, true), tool('trash', S.remove, () => edit(() => items.splice(index, 1)))),
              text, url);
          }),
          items.length < 50 ? h('button', {
            type: 'button', class: 'button button--secondary button--small',
            onclick: () => edit(() => items.push({ icon: 'check', text: escapeHtml(S.newItem), url: '' })),
          }, icon('plus'), S.addItem) : null,
        ];
      }
      case 'post-info': {
        const items = content.items;
        const edit = (apply, key = null) => { remember(key); apply(); changed(key === null); };
        return [
          choose('layout', [['horizontal', S.horizontal], ['vertical', S.vertical]], S.menuLayout),
          ...items.map((item, index) => {
            const kind = h('select', {
              class: 'select', 'aria-label': S.shows,
              onchange: () => edit(() => { [item.type, item.taxonomy] = kind.value === 'tag' || kind.value === 'category' ? ['terms', kind.value] : [kind.value, 'category']; }),
            }, Object.entries(S.facts).map(([value, text]) => h('option', {
              value, selected: value === (item.type === 'terms' ? item.taxonomy : item.type),
            }, text)));
            const before = h('input', {
              class: 'input', value: item.before, placeholder: S.textBefore, 'aria-label': S.textBefore,
              oninput: () => edit(() => { item.before = before.value; }, `${node.id}:before:${index}`),
            });
            const text = item.type === 'custom' ? h('input', {
              class: 'input', value: item.text, 'aria-label': S.facts.custom,
              oninput: () => edit(() => { item.text = text.value; }, `${node.id}:text:${index}`),
            }) : null;
            return h('div', { class: 'ed__social' },
              h('div', { class: 'ed__row' }, iconPicker(item, true), tool('trash', S.remove, () => edit(() => items.splice(index, 1)))),
              kind, before, text);
          }),
          items.length < 20 ? h('button', {
            type: 'button', class: 'button button--secondary button--small',
            onclick: () => edit(() => items.push({ type: 'date', icon: 'calendar', before: '', taxonomy: 'category', text: '' })),
          }, icon('plus'), S.addItem) : null,
        ];
      }
      case 'post-navigation': {
        const check = (key, text) => h('label', { class: 'check' }, h('input', {
          class: 'checkbox', type: 'checkbox', checked: content[key], onchange: (event) => set(key)(event.target.checked),
        }), text);
        return [
          textInput(S.previousPost, content.previous, set('previous')),
          textInput(S.nextPost, content.next, set('next')),
          check('titles', S.showTitles),
          check('arrows', S.showArrows),
          check('category', S.sameCategory),
        ];
      }
      case 'gallery':
      case 'carousel': {
        const images = content.images;
        const edit = (apply, key = null) => { remember(key); apply(); changed(key === null); };
        const check = (key, text) => h('label', { class: 'check' }, h('input', {
          class: 'checkbox', type: 'checkbox', checked: content[key], onchange: (event) => set(key)(event.target.checked),
        }), text);
        return [
          images.length ? h('div', { class: 'ed__gallery' }, images.map((image, index) => h('div', { class: 'ed__gallery-item' },
            h('img', { src: config.base + image.src, alt: '' }),
            tool('trash', S.remove, () => edit(() => images.splice(index, 1))),
            ...(node.type === 'carousel' ? ['url', 'caption'].map((key) => {
              const input = h('input', {
                class: 'input', value: image[key] ?? '', 'aria-label': key === 'url' ? S.link : S.caption,
                oninput: () => edit(() => { image[key] = input.value; }, `${node.id}:${key}:${index}`),
              });
              return input;
            }) : [])))) : null,
          images.length < 300 ? h('button', {
            type: 'button', class: 'button button--secondary button--small',
            onclick: async () => {
              const item = await pickImage();
              if (item) edit(() => images.push({ media: item.id, src: item.path, alt: item.alt || '' }));
            },
          }, icon('plus'), S.addImage) : null,
          ...(node.type === 'gallery' ? [check('lightbox', S.lightbox)] : [
            check('arrows', S.showArrows),
            check('dots', S.showDots),
            check('autoplay', S.autoplay),
            numberInput(S.pause, content.delay, set('delay'), true),
            check('loop', S.loop),
          ]),
        ];
      }
      case 'form': {
        const fields = content.fields;
        const edit = (apply, key = null) => { remember(key); apply(); changed(key === null); };
        const taken = () => new Set(fields.map((each) => each.id));
        const fresh = () => { let n = fields.length + 1; while (taken().has(`field-${n}`)) n += 1; return `field-${n}`; };
        return [
          textInput(S.formName, content.name, set('name')),
          ...fields.map((item, index) => {
            const text = h('input', {
              class: 'input', value: item.label, 'aria-label': S.fieldLabel,
              oninput: () => edit(() => { item.label = text.value; }, `${node.id}:label:${index}`),
            });
            const type = h('select', {
              class: 'select', 'aria-label': S.fieldType,
              onchange: () => edit(() => { item.type = type.value; }),
            }, Object.entries(S.fieldTypes).map(([value, name]) => h('option', { value, selected: value === item.type }, name)));
            const width = h('select', {
              class: 'select', 'aria-label': S.props.width,
              onchange: () => edit(() => { item.width = Number(width.value); }),
            }, [100, 50, 33].map((value) => h('option', { value: String(value), selected: value === item.width }, `${value}%`)));
            const placeholder = h('input', {
              class: 'input', value: item.placeholder, 'aria-label': S.placeholder, placeholder: S.placeholder,
              oninput: () => edit(() => { item.placeholder = placeholder.value; }, `${node.id}:placeholder:${index}`),
            });
            const options = h('textarea', {
              class: 'textarea', rows: '3', 'aria-label': S.fieldOptions, placeholder: S.fieldOptions,
              oninput: () => edit(() => { item.options = options.value.split('\n').map((line) => line.trim()).filter(Boolean); }, `${node.id}:options:${index}`),
            });
            options.value = item.options.join('\n');
            return h('div', { class: 'ed__social' },
              h('div', { class: 'ed__row' }, text,
                tool('chevron-up', S.moveUp, () => edit(() => fields.splice(index - 1, 0, ...fields.splice(index, 1))), index === 0),
                tool('trash', S.remove, () => edit(() => fields.splice(index, 1)))),
              h('div', { class: 'ed__row' }, type, width),
              ['select', 'radio', 'checkbox'].includes(item.type) ? options : null,
              ['radio', 'checkbox', 'acceptance'].includes(item.type) ? null : placeholder,
              h('label', { class: 'check' }, h('input', {
                class: 'checkbox', type: 'checkbox', checked: item.required, onchange: (event) => edit(() => { item.required = event.target.checked; }),
              }), S.requiredField));
          }),
          fields.length < 30 ? h('button', {
            type: 'button', class: 'button button--secondary button--small',
            onclick: () => edit(() => fields.push({ id: fresh(), type: 'text', label: S.formFields.new, placeholder: '', required: false, options: [], width: 100 })),
          }, icon('plus'), S.addField) : null,
          textInput(S.buttonLabel, content.button, set('button')),
          textInput(S.successMessage, content.success, set('success')),
          textInput(S.sendTo, content.email, set('email'), S.sendToHint),
          textInput(S.emailSubject, content.subject, set('subject')),
          h('label', { class: 'check' }, h('input', {
            class: 'checkbox', type: 'checkbox', checked: content.labels, onchange: (event) => set('labels')(event.target.checked),
          }), S.showLabels),
          content.labels ? h('label', { class: 'check' }, h('input', {
            class: 'checkbox', type: 'checkbox', checked: content.mark !== false, onchange: (event) => set('mark')(event.target.checked),
          }), S.markRequired) : null,
          textInput(S.redirectAfter, content.redirect, set('redirect'), S.linkHint),
        ];
      }
      case 'accordion':
      case 'tabs': {
        const items = content.items;
        const edit = (apply, key = null) => { remember(key); apply(); changed(key === null); };
        // The text as paragraphs, a blank line between them; editing it keeps line breaks but not links or bold.
        const paragraphs = (html) => [...new DOMParser().parseFromString(html, 'text/html').body.children].map((block) => plain(block.innerHTML)).join('\n\n');
        const check = (key, text) => h('label', { class: 'check' }, h('input', {
          class: 'checkbox', type: 'checkbox', checked: content[key], onchange: (event) => set(key)(event.target.checked),
        }), text);
        return [
          ...items.map((item, index) => {
            const title = h('input', {
              class: 'input', value: item.title, 'aria-label': S.title,
              oninput: () => edit(() => { item.title = title.value; }, `${node.id}:title:${index}`),
            });
            const text = h('textarea', {
              class: 'textarea', rows: '4', 'aria-label': S.types.text,
              oninput: () => edit(() => {
                item.text = text.value.split(/\n\s*\n/).filter((part) => part.trim()).map((part) => `<p>${lines(part.trim())}</p>`).join('');
              }, `${node.id}:text:${index}`),
            });
            text.value = paragraphs(item.text);
            return h('div', { class: 'ed__social' },
              h('div', { class: 'ed__row' }, title, tool('trash', S.remove, () => edit(() => items.splice(index, 1)))),
              text);
          }),
          items.length < 50 ? h('button', {
            type: 'button', class: 'button button--secondary button--small',
            onclick: () => edit(() => items.push({ title: S.newHeading, text: `<p>${escapeHtml(S.newText)}</p>` })),
          }, icon('plus'), S.addItem) : null,
          ...(node.type === 'tabs' ? [choose('layout', [['horizontal', S.titlesAbove], ['vertical', S.titlesBeside]])] : [
            check('single', S.oneOpen),
            check('open', S.firstOpen),
            field(S.iconClosed, iconPicker(content, true)),
            field(S.iconOpen, iconPicker(content, true, 'active')),
            choose('position', [['start', S.values.left], ['end', S.values.right]], S.iconPosition),
            choose('tag', ['span', 'h2', 'h3', 'h4', 'h5', 'h6'].map((tag) => [tag, tag === 'span' ? S.plainTag : tag.toUpperCase()]), S.tag),
          ]),
        ];
      }
      case 'icon-box':
        return [iconField(), ...boxFields()];
      case 'image-box':
        return [
          imageField(),
          textInput(S.alt, content.alt, set('alt')),
          ...boxFields(),
        ];
      case 'call-to-action':
        return [
          imageField(),
          textInput(S.alt, content.alt, set('alt')),
          ...boxFields(),
          textInput(S.types.button, content.button, set('button')),
          choose('link', [['button', S.types.button], ['box', S.wholeBox]], S.clickable),
          choose('skin', [['classic', S.imageAndText], ['cover', S.textOnImage]], S.look),
          textInput(S.ribbon, content.ribbon, set('ribbon')),
          h('label', { class: 'check' }, h('input', {
            class: 'checkbox', type: 'checkbox', checked: content.zoom, onchange: (event) => set('zoom')(event.target.checked),
          }), S.zoom),
        ];
      case 'html': {
        if (!can.html) return [hint(S.htmlLocked)];
        const area = h('textarea', { class: 'textarea ed__code', spellcheck: 'false', oninput: () => set('html')(area.value) });
        area.value = content.html;
        return [field(S.html, area, area)];
      }
      case 'section': {
        const add = h('button', { type: 'button', class: 'button button--secondary button--small', onclick: () => addColumn(node) }, icon('plus'), S.addColumn);
        if (!can.design || isInner(node)) return [add];
        const name = h('input', { class: 'input', maxlength: 300, placeholder: S.title, 'aria-label': S.title });
        return [add, name, h('button', {
          type: 'button', class: 'button button--secondary button--small', onclick: () => saveSynced(node, name.value),
        }, icon('link'), S.saveSynced)];
      }
      case 'container': {
        if (!can.design || find(node.id)?.parent) return [hint(S.containerHint)];
        const name = h('input', { class: 'input', maxlength: 300, placeholder: S.title, 'aria-label': S.title });
        return [hint(S.containerHint), name, h('button', {
          type: 'button', class: 'button button--secondary button--small', onclick: () => saveSynced(node, name.value),
        }, icon('link'), S.saveSynced)];
      }
      case 'synced':
        return [h('a', {
          class: 'button button--secondary button--small', href: `${config.urls.pages}/${node.content.entry}`, target: '_blank', rel: 'noopener',
        }, icon('pencil'), S.editSynced), can.design ? h('button', {
          type: 'button', class: 'button button--secondary button--small', title: S.detachHint, onclick: () => detach(node),
        }, S.detach) : null];
      default:
        return [hint(S.columnHint)];
    }
  };
  const tool = (glyph, text, action, disabled = false) => h('button', {
    type: 'button', class: 'button button--ghost button--small button--icon', 'aria-label': text, title: text, disabled, onclick: action,
  }, icon(glyph));
  const elementPanel = (entry) => {
    const node = entry.node;
    const path = trail(node.id);
    const kinds = [['content', S.tabContent]];
    if (node.type === 'synced') tab = 'content';
    else if (can.design) kinds.push(['style', S.tabStyle], ['advanced', S.tabAdvanced]);
    const fields = tab === 'style'
      ? [...STYLES[node.type].map((spec) => styleField(node, spec)), node.type === 'section' || node.type === 'container' ? videoField(node) : null]
      : tab === 'advanced'
        ? [...(['section', 'column', 'container'].includes(node.type) ? BOX_ADVANCED : BLOCK_ADVANCED).map((spec) => styleField(node, spec)), sticking(node), hiding(node)]
        : [...contentFields(node), can.design ? null : hint(S.designNote)];
    return [
      h('div', { class: 'ed__element' },
        h('nav', { class: 'ed__crumbs', 'aria-label': S.path },
          path.map((item, index) => [
            index ? h('span', { 'aria-hidden': 'true' }, '›') : null,
            index === path.length - 1
              ? h('strong', {}, label(item))
              : h('button', { type: 'button', class: 'ed__crumb', onclick: () => select(item.id) }, label(item)),
          ])),
        h('div', { class: 'ed__tools' },
          tool('plus', S.addHere, () => { view = 'widgets'; renderPanel(); }),
          tool('chevron-up', S.moveUp, () => moveNode(node.id, -1), entry.index === 0),
          tool('chevron-down', S.moveDown, () => moveNode(node.id, 1), entry.index === entry.list.length - 1),
          tool('document-duplicate', S.duplicate, () => duplicateNode(node.id)),
          tool('trash', S.remove, () => removeNode(node.id)),
          tool('x-mark', S.close, () => select(null)))),
      tabs(kinds, tab, (key) => { tab = key; renderPanel(); }),
      h('div', { class: 'ed__section form' }, fields),
    ];
  };
  // ---- History ------------------------------------------------------------------------------

  const when = (at) => new Date(`${at.replace(' ', 'T')}Z`).toLocaleString(document.documentElement.lang || undefined, {
    dateStyle: 'medium', timeStyle: 'short',
  });
  // A saved version comes back as a change: saving keeps it, undo takes the layout back.
  // ponytail: undo restores the layout but not the title; keep the title in the history snapshots if that confuses anyone.
  const restore = async (id) => {
    try {
      const revision = await request(`${config.urls.revisions}/${id}`);
      // Checked as saving would check it first: an older version may hold styles this person may not set,
      // or an image deleted since. Then it is not loaded at all, rather than left as a change that cannot be saved.
      await post(config.urls.render, { body: revision.body });
      remember();
      body = revision.body;
      page.title = revision.title;
      selected = null;
      changed(true);
      toast(S.restored, 'success');
    } catch (error) {
      toast(error.message, 'danger');
    }
  };
  // A saved version beside the page as saved now, before restoring it: what it would take back, word by word.
  const compareDialog = $('[data-ed-compare]');
  const marks = (words) => h('div', { class: 'ed__compare-side' },
    words.map(([mark, text]) => (mark === 'same' ? text : h(mark === 'gone' ? 'del' : 'ins', {}, text))));
  const pair = (text) => h('div', { class: 'ed__compare-pair' }, marks(text.old), marks(text.new));
  const tones = { added: 'success', removed: 'danger', changed: 'neutral' };
  const compare = async (id) => {
    try {
      const { title, changes } = await request(`${config.urls.revisions}/${id}/compare`);
      const rows = [
        title ? h('section', { class: 'ed__compare-change' }, h('h3', { class: 'ed__compare-name' }, S.title), pair(title)) : null,
        ...changes.map((item) => h('section', { class: 'ed__compare-change' },
          h('h3', { class: 'ed__compare-name' }, S.types[item.type] ?? item.type,
            h('span', { class: `badge badge--${tones[item.change]}` }, S.changes[item.change]),
            item.styled ? h('span', { class: 'badge badge--neutral' }, S.styleChanged) : null),
          item.texts.map(pair))),
      ].filter(Boolean);
      $('[data-ed-compare-body]', compareDialog).replaceChildren(...(rows.length
        ? [h('div', { class: 'ed__compare-pair ed__compare-heads' }, h('span', {}, S.thatVersion), h('span', {}, S.now)), ...rows]
        : [hint(S.noDifferences)]));
      $('[data-ed-compare-restore]', compareDialog).onclick = () => {
        compareDialog.close();
        restore(id);
      };
      compareDialog.showModal();
    } catch (error) {
      toast(error.message, 'danger');
    }
  };
  const historyPanel = () => {
    const box = h('div', { class: 'ed__section' }, hint(S.loading));
    request(config.urls.revisions).then(({ revisions }) => box.replaceChildren(
      revisions.length ? h('ul', { class: 'ed__tree' }, revisions.map((item, index) => h('li', {}, h('button', {
        type: 'button', class: 'ed__node ed__version', onclick: () => compare(item.id),
      }, h('span', {}, index === 0 ? `${when(item.created_at)} · ${S.current}` : when(item.created_at)),
      h('span', { class: 'ed__snippet' }, `${item.saved_by ?? S.someone} · ${item.title}`))))) : hint(S.noHistory),
    )).catch((error) => box.replaceChildren(hint(error.message)));
    return box;
  };

  const renderPanel = () => {
    const entry = view === 'element' && selected ? find(selected) : null;
    if (!entry && view === 'element') view = 'widgets';
    const views = { widgets: widgetsPanel, page: pagePanel, history: historyPanel };
    panel.replaceChildren(...(entry ? elementPanel(entry) : [
      tabs([['widgets', S.tabWidgets], ['page', S.tabPage], ['history', S.tabHistory]], view, (key) => { view = key; renderPanel(); }),
      views[view](),
    ]));
  };

  // ---- The structure ------------------------------------------------------------------------

  const tree = $('[data-ed-tree]');
  // A type of its own, so a part dragged out of the tree never drops its id into text, and other drags are ignored.
  const DRAG = 'application/x-lumos-node';
  let dragging = null;
  const ours = (event) => dragging !== null && event.dataTransfer.types.includes(DRAG);
  // The top or bottom quarter of a part puts the dragged part before or after it; the middle, inside it, if it can.
  const dropWhere = (event, node) => {
    const box = event.currentTarget.getBoundingClientRect();
    const at = (event.clientY - box.top) / box.height;
    const side = at < 0.5 ? 'before' : 'after';
    if (dropList(dragging, node.id, 'inside') && (at > 0.25 && at < 0.75 || !dropList(dragging, node.id, side))) return 'inside';
    return dropList(dragging, node.id, side) ? side : null;
  };
  const clearHint = () => tree.querySelectorAll('[data-drop]').forEach((item) => item.removeAttribute('data-drop'));
  const renderTree = () => {
    const items = (nodes) => nodes.map((node) => h('li', {},
      h('button', {
        type: 'button', class: 'ed__node', 'aria-current': node.id === selected ? 'true' : null, onclick: () => { select(node.id); reveal(); },
        'data-clash': clashes.has(node.id), title: clashes.has(node.id) ? S.clash : null,
        draggable: 'true',
        ondragstart: (event) => {
          dragging = node.id;
          event.dataTransfer.effectAllowed = 'move';
          event.dataTransfer.setData(DRAG, node.id);
        },
        ondragend: () => { dragging = null; clearHint(); },
        ondragover: (event) => {
          const where = ours(event) ? dropWhere(event, node) : null;
          if (event.currentTarget.dataset.drop !== where) clearHint();
          if (!where) return;
          event.preventDefault();
          event.currentTarget.dataset.drop = where;
        },
        ondragleave: (event) => event.currentTarget.removeAttribute('data-drop'),
        ondrop: (event) => {
          event.preventDefault();
          const where = ours(event) ? dropWhere(event, node) : null;
          const id = dragging;
          dragging = null;
          clearHint();
          if (where) dropNode(id, node.id, where);
        },
      }, h('span', {}, label(node)), h('span', { class: 'ed__snippet' }, (snippet(node) || '').slice(0, 40))),
      node.children?.length ? h('ul', {}, items(node.children)) : null));
    tree.replaceChildren(...(body.sections.length ? items(body.sections) : [h('li', { class: 'field__hint' }, S.treeEmpty)]));
  };

  // ---- The frame ----------------------------------------------------------------------------

  const frame = $('[data-ed-frame]');
  let frameDocument = null;
  let pageSheet = null;
  const FRAME_CSS = `
[data-l-body]{display:contents}
html:not([data-ed-preview]) [data-l-id]:hover{outline:1px dashed #d89412;outline-offset:-1px}
html:not([data-ed-preview]) .l-missing{min-height:56px;display:flex;align-items:center;justify-content:center;outline:1px dashed #b8ad9c;outline-offset:-1px;color:#6b6257;font:600 13px/1.4 system-ui,sans-serif}
html:not([data-ed-preview]) .l-missing::before{content:'Elementor: ' attr(data-widget)}
html:not([data-ed-preview]) .l-anchor__target{padding:2px 8px;outline:1px dashed #b8ad9c;outline-offset:-1px;color:#6b6257;font:600 12px/1.4 system-ui,sans-serif}
html:not([data-ed-preview]) .l-anchor__target::before{content:'#' attr(id)}
html:not([data-ed-preview]) [data-ed-clash]{outline:2px dashed #c2410c;outline-offset:-2px}
html:not([data-ed-preview]) .l-synced{display:block;min-height:56px;outline:1px dashed #6d5bd0;outline-offset:-1px}
html:not([data-ed-preview]) [data-ed-selected]{outline:2px solid #f2a81d;outline-offset:-2px}
html:not([data-ed-preview]) .l-wrap:empty{min-height:80px;outline:1px dashed #b8ad9c;outline-offset:-8px}
html:not([data-ed-preview]) .l-box__in:empty{min-height:80px;outline:1px dashed #b8ad9c;outline-offset:-8px}
[contenteditable]{cursor:text}
[contenteditable]:focus{outline:none}
html:not([data-ed-preview]) [data-l-body]:empty::before{content:${JSON.stringify(S.emptyPage.replace(/[\\"\n]/g, ''))};display:block;max-width:36rem;
margin:3rem auto;padding:3rem 1.5rem;border:2px dashed #b8ad9c;border-radius:12px;color:#6b6257;font:600 1rem/1.5 system-ui,sans-serif;
text-align:center;cursor:pointer}`;
  // The part of a block typed into on the page, if it has one.
  const EDITABLE = { heading: '.l-heading__title', text: '', button: '.l-button__link' };
  const typeOf = (element) => find(element.dataset.lId)?.node.type;
  const host = (element) => {
    const part = EDITABLE[typeOf(element)];
    return part === undefined ? null : part === '' ? element : element.querySelector(part);
  };
  // A frame keeps its active element after the focus moves to the editor, so it must still have the focus.
  const editing = () => !!frameDocument?.hasFocus() && !!frameDocument.activeElement?.isContentEditable;
  const mark = () => {
    if (!frameDocument) return;
    frameDocument.querySelectorAll('[data-ed-selected]').forEach((element) => element.removeAttribute('data-ed-selected'));
    frameDocument.querySelectorAll('[contenteditable]').forEach((element) => element.removeAttribute('contenteditable'));
    frameDocument.querySelectorAll('[data-l-id]').forEach((element) => element.toggleAttribute('data-ed-clash', clashes.has(element.dataset.lId)));
    const element = selected ? frameDocument.querySelector(`[data-l-id="${selected}"]`) : null;
    if (!element) return;
    element.setAttribute('data-ed-selected', '');
    const part = previewing ? null : host(element);
    part?.setAttribute('contenteditable', typeOf(element) === 'button' ? 'plaintext-only' : 'true');
  };
  const reveal = () => {
    frameDocument?.querySelector(`[data-l-id="${selected}"]`)?.scrollIntoView({ block: 'nearest', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
  };
  const select = (id) => {
    if (editing()) frameDocument.activeElement.blur();
    selected = id;
    typing = null;
    view = id ? 'element' : 'widgets';
    if (!can.design) tab = 'content';
    renderPanel();
    renderTree();
    mark();
  };

  let timer = 0;
  let drawn = 0;
  const schedule = () => {
    clearTimeout(timer);
    timer = setTimeout(draw, 150);
  };
  // Asks the server to draw the layout and shows the answer, unless a newer one was asked for meanwhile.
  const draw = async () => {
    // Replacing the page under the cursor would lose the place being typed at; it is drawn when the typing ends.
    if (!frameDocument || editing()) return;
    const ticket = ++drawn;
    try {
      const result = await post(config.urls.render, { body });
      // Typing that started meanwhile keeps its place; the page is drawn when it ends.
      if (ticket !== drawn || !frameDocument || editing()) return;
      frameDocument.querySelector('[data-l-body]').innerHTML = result.html;
      pageSheet.replaceSync(result.css);
      mark();
      if (showNew) {
        showNew = false;
        reveal();
      }
    } catch (error) {
      if (ticket === drawn) toast(error.message, 'danger');
    }
  };
  const syncTyped = (part) => {
    const element = part.closest('[data-l-id]');
    const entry = element ? find(element.dataset.lId) : null;
    if (!entry) return;
    remember(`${entry.node.id}:typed`);
    if (entry.node.type === 'button') entry.node.content.label = part.textContent;
    else entry.node.content.html = part.innerHTML;
    version++;
    updateBar();
    renderTree();
    queue();
    // The Label field would otherwise send back the old text with its next keystroke.
    if (entry.node.type === 'button') renderPanel();
  };
  // Runs a formatting command on the text being edited in the page.
  const runCommand = (command) => {
    const element = selected ? frameDocument?.querySelector(`[data-l-id="${selected}"]`) : null;
    const part = element ? host(element) : null;
    if (!part) return;
    let value = null;
    if (command === 'createLink') {
      value = window.prompt(S.linkPrompt, 'https://');
      if (!value) return;
    }
    frame.contentWindow.focus();
    if (!part.contains(frameDocument.getSelection().anchorNode)) part.focus();
    frameDocument.execCommand(command, false, value);
    syncTyped(part);
  };
  const listen = (doc) => {
    const partOf = (target) => (target?.nodeType === 1 ? target : target?.parentElement)?.closest('[contenteditable]');
    doc.addEventListener('click', (event) => {
      const target = event.target.nodeType === 1 ? event.target : event.target.parentElement;
      if (!target) return;
      // The page is for editing here: links and buttons do nothing.
      if (target.closest('a, button')) event.preventDefault();
      if (previewing || target.closest('[contenteditable]')) return;
      if (target.matches('[data-l-body]') && !body.sections.length) {
        addSection(1);
        return;
      }
      const node = target.closest('[data-l-id]');
      select(node ? node.dataset.lId : null);
    }, true);
    doc.addEventListener('submit', (event) => event.preventDefault(), true);
    doc.addEventListener('input', (event) => {
      const part = partOf(event.target);
      if (part) syncTyped(part);
    });
    doc.addEventListener('focusout', (event) => {
      if (partOf(event.target)) schedule();
    });
    doc.addEventListener('paste', (event) => {
      if (!partOf(event.target)) return;
      event.preventDefault();
      doc.execCommand('insertText', false, event.clipboardData.getData('text/plain'));
    });
    doc.addEventListener('keydown', (event) => {
      const part = partOf(event.target);
      // A heading and a button label are one line: Enter finishes the typing.
      if (part && event.key === 'Enter' && !event.shiftKey && ['heading', 'button'].includes(typeOf(part.closest('[data-l-id]')))) {
        event.preventDefault();
        part.blur();
        return;
      }
      shortcuts(event);
    });
  };
  frame.addEventListener('load', () => {
    const doc = frame.contentDocument;
    if (!doc?.querySelector('[data-l-body]')) {
      frameDocument = null;
      toast(S.previewFailed, 'danger');
      return;
    }
    frameDocument = doc;
    const win = frame.contentWindow;
    const original = doc.querySelector('style[data-l-css]');
    pageSheet = new win.CSSStyleSheet();
    pageSheet.replaceSync(original?.textContent ?? '');
    original?.remove();
    const tools = new win.CSSStyleSheet();
    tools.replaceSync(FRAME_CSS);
    doc.adoptedStyleSheets = [...doc.adoptedStyleSheets, pageSheet, tools];
    doc.documentElement.toggleAttribute('data-ed-preview', previewing);
    doc.execCommand('defaultParagraphSeparator', false, 'p');
    listen(doc);
    for (const type of ['pointerdown', 'keydown']) doc.addEventListener(type, touch);
    // The frame shows the saved page; anything changed since, or waiting for review, is drawn again.
    if (version !== savedVersion || past.length || review.at) draw();
    else mark();
  });

  // ---- Media --------------------------------------------------------------------------------

  const media = $('[data-ed-media]');
  const pickImage = (animation = false) => new Promise((resolve) => {
    const grid = $('[data-ed-media-grid]', media);
    const more = $('[data-ed-media-more]', media);
    const search = $('[data-ed-media-search]', media);
    let next = 1;
    let settled = false;
    let wait = 0;
    const finish = (item) => {
      if (settled) return;
      settled = true;
      if (media.open) media.close();
      resolve(item);
    };
    const load = async (fresh) => {
      if (fresh) {
        grid.replaceChildren();
        next = 1;
      }
      try {
        const result = await request(`${config.urls.library}?${new URLSearchParams({ q: search.value.trim(), page: String(next) })}`, {
          headers: { Accept: 'application/json' },
        });
        for (const item of result.items.filter((entry) => (animation ? entry.mime === 'application/json' : entry.mime.startsWith('image/')))) {
          grid.append(h('button', { type: 'button', class: 'media-tile', onclick: () => finish(item) },
            animation ? null : h('img', { class: 'media-tile__thumb', src: item.url, alt: '', loading: 'lazy' }),
            h('span', { class: 'media-tile__name' }, item.filename)));
        }
        next = result.next_page;
        more.hidden = !next;
        if (!grid.children.length) grid.append(h('p', { class: 'muted' }, animation ? S.noAnimations : S.noImages));
      } catch (error) {
        toast(error.message, 'danger');
      }
    };
    $('.dialog__title', media).textContent = animation ? S.chooseAnimation : S.choose;
    search.value = '';
    search.oninput = () => {
      clearTimeout(wait);
      wait = setTimeout(() => load(true), 300);
    };
    more.onclick = () => load(false);
    media.onclose = () => finish(null);
    media.showModal();
    load(true);
  });

  // An icon of the set, or an SVG of the media library as media:<id>; null when the dialog closes.
  const icons = $('[data-ed-icons]');
  const pickIcon = () => new Promise((resolve) => {
    const grid = $('[data-ed-icons-grid]', icons);
    const search = $('[data-ed-icons-search]', icons);
    let settled = false;
    const finish = (icon) => {
      if (settled) return;
      settled = true;
      if (icons.open) icons.close();
      resolve(icon);
    };
    if (!grid.children.length) {
      grid.append(...config.iconNames.map((name) => h('button', { type: 'button', class: 'ed__icon-tile', title: name, 'aria-label': name, 'data-name': name },
        icon(name, config.blockIcons, 'ed__icon-glyph'))));
    }
    grid.onclick = (event) => {
      const tile = event.target.closest('[data-name]');
      if (tile) finish(tile.dataset.name);
    };
    search.value = '';
    search.oninput = () => {
      const words = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
      for (const tile of grid.children) {
        tile.hidden = !words.every((word) => tile.dataset.name.includes(word));
        const name = tile.dataset.name.replace(/-solid$/, '');
        tile.style.order = name === words.join('-') ? -2 : words.length && name.startsWith(words[0]) ? -1 : 0;
      }
    };
    search.oninput();
    $('[data-ed-icons-library]', icons).onclick = async () => {
      settled = true;
      icons.close();
      const item = await pickImage();
      if (item && item.mime !== 'image/svg+xml') toast(S.svgOnly, 'danger');
      resolve(item && item.mime === 'image/svg+xml' ? `media:${item.id}` : null);
    };
    icons.onclose = () => finish(null);
    icons.showModal();
    search.focus();
  });

  // ---- The bar ------------------------------------------------------------------------------

  const saveButton = $('[data-ed-save]');
  const publishButton = $('[data-ed-publish]');
  const approveButton = $('[data-ed-approve]');
  const rejectButton = $('[data-ed-reject]');
  const updateBar = () => {
    const dirty = version !== savedVersion;
    $('[data-ed-name]').textContent = page.title || S.untitled;
    document.title = `${page.title || S.untitled} · ${document.title.split(' · ').pop()}`;
    const status = $('[data-ed-status]');
    const tone = review.at ? 'badge--warning' : page.status === 'published' ? 'badge--success' : 'badge--neutral';
    status.className = `badge ${tone}`;
    status.textContent = review.at ? S.awaitingReview : page.status === 'published' ? S.published : S.draft;
    status.title = review.at && review.by ? format(S.sentBy, review.by) : '';
    saveButton.textContent = dirty || saving ? S.save : S.saved;
    saveButton.disabled = saving || !dirty;
    saveButton.toggleAttribute('aria-busy', saving);
    if (publishButton) {
      // Those who may not publish send a draft for review; a live page they change goes for review as it is saved.
      publishButton.hidden = config.can.publish ? Boolean(review.at) : page.status !== 'draft';
      publishButton.textContent = !config.can.publish ? S.sendForReview : page.status === 'published' ? S.unpublish : S.publish;
      publishButton.disabled = saving;
    }
    for (const button of [approveButton, rejectButton]) {
      if (!button) continue;
      button.hidden = !review.at;
      button.disabled = saving || dirty;
    }
    $('[data-ed-undo]').disabled = !past.length;
    $('[data-ed-redo]').disabled = !future.length;
    // Every change shows here, so the next copy of the unsaved changes is timed from here.
    scheduleCopy();
  };
  const save = async (status = page.status) => {
    if (saving) return;
    if (editing()) frameDocument.activeElement.blur();
    saving = true;
    saves++;
    updateBar();
    // A copy of the unsaved changes on its way lands before the save, which removes it.
    clearTimeout(copyTimer);
    copyTimer = 0;
    await copying;
    const at = version;
    try {
      const result = await post(config.urls.save, {
        title: page.title, slug: page.slug, parent_id: page.parent_id, status, frame: page.frame, show_title: page.show_title, members_only: page.members_only,
        publish_at: page.publish_at, unpublish_at: page.unpublish_at, seo: page.seo, fields: page.fields, body, updated_at: updatedAt, base,
      });
      const before = page.status;
      // The frame and the title are drawn by the theme around the layout: the page shows them once saved.
      const framed = page.frame !== base.frame || page.show_title !== base.show_title;
      const { saved } = result;
      copied = -1;
      updatedAt = result.updatedAt;
      base = saved;
      customInputs = result.inputs;
      keywordChecks = result.keyword;
      drawChecks();
      stale = false;
      clashes = new Set();
      page.status = saved.status;
      page.slug = saved.slug;
      const sent = result.review.at && result.review.at !== review.at;
      review = result.review;
      if (result.merged) {
        // Someone else saved meanwhile: the page now holds both saves, and undo goes back to yours.
        load(saved, saved.body);
        savedVersion = version;
        toast(S.merged, 'success');
      } else {
        savedVersion = at;
        renderTree();
        mark();
        toast(sent ? S.sentMessage
          : before === page.status ? S.savedMessage : page.status === 'published' ? S.publishedMessage : S.unpublishedMessage, 'success');
      }
      if (result.preview !== preview || framed) {
        preview = result.preview;
        frame.src = preview;
      }
      // The address may have changed, and the history has a new current version.
      if (view === 'page' || view === 'history') renderPanel();
    } catch (error) {
      const merge = error.details?.merge;
      if (merge) hold(merge);
      toast(error.message, merge ? 'warning' : 'danger', true);
    } finally {
      saving = false;
      updateBar();
    }
  };
  // A reviewer approves the change waiting for review, which goes live, or rejects it, which brings back the page as stored.
  const decide = async (approve) => {
    if (saving) return;
    saving = true;
    updateBar();
    try {
      const result = await post(config.urls.review, { approve, at: review.at });
      review = result.review;
      updatedAt = result.updatedAt;
      base = result.saved;
      page.status = result.saved.status;
      load(result.saved, result.saved.body);
      savedVersion = version;
      preview = result.preview;
      frame.src = preview;
      toast(approve ? S.approvedMessage : S.rejectedMessage, 'success');
    } catch (error) {
      toast(error.message, 'danger', true);
    } finally {
      saving = false;
      updateBar();
    }
  };
  // Takes in a page that came from the server as a change undo can take back.
  const load = (fields, layout) => {
    remember();
    body = structuredClone(layout);
    page.title = fields.title;
    page.slug = fields.slug;
    page.parent_id = fields.parent_id;
    page.frame = fields.frame ?? page.frame;
    page.show_title = fields.show_title ?? page.show_title;
    page.members_only = fields.members_only ?? page.members_only;
    page.publish_at = fields.publish_at ?? page.publish_at;
    page.unpublish_at = fields.unpublish_at ?? page.unpublish_at;
    page.seo = { ...(fields.seo ?? page.seo) };
    page.fields = { ...(fields.fields ?? page.fields) };
    if (selected && !find(selected)) selected = null;
    changed(true);
  };
  // Someone else saved meanwhile and you both changed the same things, so nothing was saved. The merge comes
  // back with theirs in those places and marked; it is now built on their save, and saving it keeps it.
  const hold = (merge) => {
    const mine = { ...page };
    updatedAt = merge.updatedAt;
    base = merge.saved;
    stale = false;
    page.status = merge.saved.status;
    clashes = new Set(merge.conflicts.nodes);
    load(merge.page, merge.body);
    // Undo does not reach the page settings, so what you had there is shown instead.
    const parent = (id) => config.parents.find((item) => item.id === id)?.title ?? S.noParent;
    const labels = { title: [S.title, (value) => value], slug: [S.address, (value) => value], parent_id: [S.parent, parent] };
    for (const key of merge.conflicts.fields) {
      if (labels[key]) toast(format(S.yours, labels[key][0], labels[key][1](mine[key])), 'warning', true);
    }
  };
  saveButton.addEventListener('click', () => save());

  // ---- Who else is editing ------------------------------------------------------------------

  // While someone works here, the editor checks in every half minute and the server names who
  // else has the page open, and when it was last saved: saves merge, but where two people change
  // the same thing one of them has to choose, so both are worth knowing. An editor left alone
  // stops checking in, so it no longer shows as editing and does not keep the sign-in alive.
  const IDLE = 10 * 60 * 1000;
  const editorsBadge = $('[data-ed-editors]');
  let active = Date.now();
  let others = [];
  let stale = false;
  const checkIn = async () => {
    if (Date.now() - active > IDLE) return;
    const at = saves;
    let result;
    try {
      result = await post(config.urls.editing, {});
    } catch {
      return;
    }
    // A save of ours went out meanwhile: its time is the one to compare, at the next check.
    if (saving || at !== saves) return;
    showEditors(result.editors);
    if (!stale && result.updatedAt !== updatedAt) {
      stale = true;
      toast(S.stale);
    }
  };
  function showEditors(names) {
    const warning = S.alsoEditing.replace('%s', names.join(', '));
    if (names.some((name) => !others.includes(name))) toast(warning);
    others = names;
    editorsBadge.hidden = !names.length;
    editorsBadge.title = warning;
    editorsBadge.replaceChildren(icon('users'), ` ${S.editing.replace('%s', names.join(', '))}`);
  }
  function touch() {
    const idle = Date.now() - active > IDLE;
    active = Date.now();
    if (idle) checkIn();
  }
  for (const type of ['pointerdown', 'keydown']) document.addEventListener(type, touch);
  document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && checkIn());
  window.addEventListener('pagehide', () => {
    fetch(config.urls.editing, {
      method: 'POST',
      keepalive: true,
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify({ leave: true }),
    }).catch(() => {});
  });
  setInterval(checkIn, 30 * 1000);
  checkIn();

  // ---- Editing together ---------------------------------------------------------------------

  // Everyone with the page open sees the others' changes within seconds. This editor sends what it changed since
  // the state it last had from the server, and takes in what is new: the server merges changes in the order they
  // arrive, and where two people changed the same thing, the one who sent first keeps it. Saving stays a step of
  // its own; what is saved is what this editor shows.
  function stateOf(fields, layout) {
    return {
      fields: {
        title: fields.title, slug: fields.slug, parent_id: fields.parent_id, frame: fields.frame, show_title: fields.show_title,
        members_only: fields.members_only, seo: fields.seo,
      },
      body: layout,
    };
  }
  // Redraws the panel, and puts the cursor back where it was, so a change from someone else never takes it away.
  const keepFocus = (render) => {
    const FIELDS = 'input, select, textarea, [contenteditable="true"]';
    const active = document.activeElement;
    const at = panel.contains(active) ? [...panel.querySelectorAll(FIELDS)].indexOf(active) : -1;
    const range = at >= 0 && typeof active.selectionStart === 'number' ? [active.selectionStart, active.selectionEnd] : null;
    render();
    const again = at >= 0 ? panel.querySelectorAll(FIELDS)[at] : null;
    if (!again) return;
    again.focus();
    try {
      if (range) again.setSelectionRange(...range);
    } catch {
      // Not a field with a cursor.
    }
  };
  // Takes in the state from the server. It is not a step of this editor's own: undo does not take it back.
  const takeIn = (state) => {
    if (same(state, stateOf(page, body))) return;
    closeStep();
    typing = null;
    body = structuredClone(state.body);
    Object.assign(page, structuredClone(state.fields));
    if (selected && !find(selected)) selected = null;
    if (!selected && view === 'element') view = 'widgets';
    version++;
    if (same(state, stateOf(base, base.body))) savedVersion = version;
    updateBar();
    renderTree();
    keepFocus(renderPanel);
    schedule();
  };
  // Asks the server what is new and sends this editor's changes, or the given base and mine; one ask at a time.
  async function sync(send = null) {
    while (syncing) await syncing;
    const at = version;
    const mine = send ?? (liveEpoch !== null && at !== liveVersion ? [liveBase, stateOf(page, body)] : null);
    syncing = (async () => {
      lastSync = Date.now();
      let result;
      try {
        result = await post(config.urls.live, { epoch: liveEpoch, seq: liveSeq, ...(mine ? { base: mine[0], mine: mine[1] } : {}) });
      } catch {
        return false;
      }
      showEditors(result.editors);
      if (liveEpoch !== null && result.epoch !== liveEpoch) {
        // Everyone had left and the page started again from the saved one: this editor's changes go again.
        liveEpoch = result.epoch;
        liveSeq = result.seq;
        if (version !== savedVersion) {
          liveBase = stateOf(base, base.body);
          liveVersion = -1;
          queue();
          return false;
        }
      }
      liveEpoch = result.epoch;
      if (!result.state) {
        liveSeq = result.seq;
        return true;
      }
      // Changed again while the answer was on its way: sent again against the same base, so nothing is lost.
      if (version !== at || saving) {
        queue();
        return false;
      }
      takeIn(result.state);
      liveBase = result.state;
      liveSeq = result.seq;
      liveVersion = version;
      return true;
    })();
    const done = await syncing;
    syncing = null;
    return done;
  }
  // A change of a step of this editor's own, merged on the page as it is now: what is not sent yet goes first.
  async function liveSend(from, to) {
    if (version !== liveVersion && !(await sync())) return false;
    return sync([from, to]);
  }
  function queue() {
    if (liveTimer || liveEpoch === null) return;
    liveTimer = setTimeout(() => {
      liveTimer = 0;
      sync();
    }, 600);
  }
  liveBase = stateOf(base, base.body);
  // Every 2 seconds while others edit too, every 10 while alone; not while the tab is hidden or left alone.
  setInterval(() => {
    if (document.visibilityState !== 'visible' || Date.now() - active > IDLE) return;
    if (others.length || Date.now() - lastSync > 10000) sync();
  }, 2000);

  // ---- Unsaved changes kept -----------------------------------------------------------------

  // Half a minute after a change, and as the tab is hidden or closed, the unsaved page goes to the server as a copy
  // only this person sees; the page itself changes only when saved, which removes the copy. Reopened, the editor
  // offers it back, unless editing together already holds it. Restoring sends what the copy changed since the page
  // it was made from, merged on the page as it is now, so nothing saved or typed by others since is lost.
  // What only a save merges, as editing together leaves it out (stateOf).
  const ownFields = (fields) => [fields.publish_at, fields.unpublish_at, fields.fields];
  function keepCopy(keepalive = false) {
    clearTimeout(copyTimer);
    copyTimer = 0;
    if (version === savedVersion || version === copied || saving || offered) return;
    const at = version;
    copied = at;
    const data = JSON.stringify({
      updated_at: updatedAt,
      base,
      page: { ...stateOf(page, null).fields, publish_at: page.publish_at, unpublish_at: page.unpublish_at, fields: page.fields },
      body,
    });
    // A closing tab takes a small request along; a larger one goes as usual, as far as it gets.
    const send = (alive) => fetch(config.urls.draft, {
      method: 'POST',
      credentials: 'same-origin',
      keepalive: alive,
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf },
      body: data,
    });
    const sent = send(keepalive)
      .catch((error) => (keepalive ? send(false) : Promise.reject(error)))
      .then((response) => response.ok || Promise.reject(new Error(S.failed)))
      .catch(() => {
        if (copied === at) copied = -1;
      });
    copying = Promise.all([copying, sent]);
  }
  function scheduleCopy() {
    if (!copyTimer && version !== savedVersion) copyTimer = setTimeout(keepCopy, COPY_EVERY);
  }
  document.addEventListener('visibilitychange', () => document.visibilityState === 'hidden' && keepCopy(true));
  window.addEventListener('pagehide', () => keepCopy(true));
  const closeOffer = () => {
    offered?.remove();
    offered = null;
    scheduleCopy();
  };
  const restoreCopy = async () => {
    const copy = config.copy;
    for (const button of offered.querySelectorAll('button')) button.disabled = true;
    try {
      if (liveEpoch === null) {
        // Not editing together: the copy as it was, saved as if from the page it was made from, so a save made
        // since merges with it.
        load(copy.page, copy.body);
        base = copy.base;
        updatedAt = copy.updated_at;
      } else {
        if (version !== liveVersion && !(await sync())) throw new Error(S.failed);
        const before = JSON.stringify(body);
        if (!(await sync([stateOf(copy.base, copy.base.body), stateOf(copy.page, copy.body)]))) throw new Error(S.failed);
        // One step undo takes back, as remember() keeps it.
        closeStep();
        typing = null;
        past.push({ before, after: JSON.stringify(body) });
        if (past.length > 100) past.shift();
        future.length = 0;
        for (const [index, key] of ['publish_at', 'unpublish_at', 'fields'].entries()) {
          if (!same(ownFields(copy.page)[index], ownFields(copy.base)[index])) page[key] = structuredClone(copy.page[key]);
        }
        changed(true);
      }
    } catch (error) {
      for (const button of offered.querySelectorAll('button')) button.disabled = false;
      toast(error.message, 'danger');
      return;
    }
    closeOffer();
    toast(S.copyRestored, 'success');
  };
  const discardCopy = async () => {
    try {
      await post(config.urls.draft, { discard: true });
    } catch (error) {
      toast(error.message, 'danger');
      return;
    }
    closeOffer();
  };
  const offerCopy = () => {
    const copy = config.copy;
    const state = (fields, layout) => [stateOf(fields, layout), ownFields(fields)];
    // Nothing in it changed, or the editor already shows it, as editing together kept it.
    if (!copy || same(state(copy.page, copy.body), state(copy.base, copy.base.body)) || same(state(copy.page, copy.body), state(page, body))) return;
    offered = h('div', { class: 'toast toast--info', role: 'status' },
      icon('clock'),
      h('div', { class: 'stack stack--sm' },
        h('p', {}, format(S.copyFrom, when(copy.at)), copy.changed ? ` ${S.copyChanged}` : ''),
        h('div', { class: 'cluster' },
          h('button', { type: 'button', class: 'button button--primary button--small', onclick: restoreCopy }, S.copyRestore),
          h('button', { type: 'button', class: 'button button--ghost button--small', onclick: discardCopy }, S.copyDiscard))));
    toasts.append(offered);
  };
  sync().then(offerCopy);
  publishButton?.addEventListener('click', () => save(page.status === 'published' ? 'draft' : 'published'));
  approveButton?.addEventListener('click', () => decide(true));
  rejectButton?.addEventListener('click', () => decide(false));
  $('[data-ed-undo]').addEventListener('click', () => travel(past, future));
  $('[data-ed-redo]').addEventListener('click', () => travel(future, past));
  $('[data-ed-preview]').addEventListener('click', (event) => {
    previewing = !previewing;
    event.currentTarget.setAttribute('aria-pressed', String(previewing));
    document.body.classList.toggle('ed--preview', previewing);
    frameDocument?.documentElement.toggleAttribute('data-ed-preview', previewing);
    if (previewing && editing()) frameDocument.activeElement.blur();
    mark();
  });

  // ---- Devices ------------------------------------------------------------------------------

  const stage = $('[data-ed-stage]');
  const wrap = $('[data-ed-wrap]');
  const fit = () => {
    const space = stage.clientWidth - 32;
    const width = device === 'desktop' ? Math.max(space, WIDTHS.desktop) : WIDTHS[device];
    const scale = Math.min(1, space / width);
    wrap.style.width = `${width}px`;
    wrap.style.height = `${(stage.clientHeight - 32) / scale}px`;
    wrap.style.transform = scale < 1 ? `scale(${scale})` : '';
  };
  document.querySelectorAll('[data-ed-device]').forEach((button) => button.addEventListener('click', () => {
    device = button.dataset.edDevice;
    document.querySelectorAll('[data-ed-device]').forEach((other) => other.setAttribute('aria-pressed', String(other === button)));
    fit();
    renderPanel();
  }));
  new ResizeObserver(fit).observe(stage);

  // ---- Keys ---------------------------------------------------------------------------------

  const shortcuts = (event) => {
    const command = event.ctrlKey || event.metaKey;
    const key = event.key.toLowerCase();
    if (command && key === 's') {
      event.preventDefault();
      save();
      return;
    }
    const target = event.target;
    if (target?.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target?.tagName)) return;
    if (command && (key === 'y' || (key === 'z' && event.shiftKey))) {
      event.preventDefault();
      travel(future, past);
    } else if (command && key === 'z') {
      event.preventDefault();
      travel(past, future);
    } else if (event.key === 'Delete' && selected) {
      event.preventDefault();
      removeNode(selected);
    } else if (event.key === 'Escape' && selected && !media.open) {
      select(find(selected)?.parent?.id ?? null);
    }
  };
  document.addEventListener('keydown', shortcuts);
  window.addEventListener('beforeunload', (event) => {
    if (version === savedVersion) return;
    event.preventDefault();
    event.returnValue = '';
  });

  updateBar();
  renderPanel();
  renderTree();
  fit();
})();
