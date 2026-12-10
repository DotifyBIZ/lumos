// Lumos article editor (admin/posts/edit.php): the text toolbar, the main image picker, and the
// check-ins that show who else has the post open. The text goes back to the form as HTML, which
// the server cleans as it does every text block.
(() => {
  'use strict';

  const config = JSON.parse(document.getElementById('post-config').textContent);
  const S = config.strings;
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const form = document.querySelector('[data-post-form]');
  const text = form.querySelector('[data-post-text]');
  let dirty = false;

  // ---- Text --------------------------------------------------------------------------------

  document.execCommand('defaultParagraphSeparator', false, 'p');
  if (text.innerHTML.trim() === '') text.innerHTML = '<p><br></p>';
  for (const button of form.querySelectorAll('[data-command]')) {
    // Keeps the selection in the text.
    button.addEventListener('mousedown', (event) => event.preventDefault());
    button.addEventListener('click', () => {
      text.focus();
      const { command, argument } = button.dataset;
      if (command === 'createLink') {
        const url = window.prompt(S.linkPrompt, 'https://');
        if (url) document.execCommand('createLink', false, url);
      } else if (command === 'formatBlock') {
        document.execCommand('formatBlock', false, argument);
      } else {
        document.execCommand(command);
      }
      dirty = true;
    });
  }
  form.addEventListener('input', () => { dirty = true; });
  form.addEventListener('submit', () => {
    form.querySelector('[data-post-body]').value = text.innerHTML;
    dirty = false;
  });
  window.addEventListener('beforeunload', (event) => {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = '';
  });

  // ---- Main image --------------------------------------------------------------------------

  const picker = document.querySelector('[data-post-picker]');
  const grid = picker.querySelector('[data-post-grid]');
  const more = picker.querySelector('[data-post-more]');
  const search = picker.querySelector('[data-post-search]');
  const field = form.querySelector('[data-post-image]');
  const preview = form.querySelector('[data-post-preview]');
  const unset = form.querySelector('[data-post-unset]');
  let next = 1;
  let wait = 0;
  const choose = (item) => {
    field.value = item ? String(item.id) : '';
    preview.hidden = !item;
    if (item) preview.src = item.url;
    unset.hidden = !item;
    dirty = true;
    if (picker.open) picker.close();
  };
  const load = async (fresh) => {
    if (fresh) {
      grid.replaceChildren();
      next = 1;
    }
    const response = await fetch(`${config.library}?${new URLSearchParams({ q: search.value.trim(), page: String(next) })}`, { headers: { Accept: 'application/json' } });
    const result = await response.json();
    for (const item of result.items.filter((entry) => entry.mime.startsWith('image/'))) {
      const tile = document.createElement('button');
      tile.type = 'button';
      tile.className = 'media-tile';
      tile.title = item.alt || item.filename;
      const image = document.createElement('img');
      image.src = item.url;
      image.alt = '';
      image.loading = 'lazy';
      tile.append(image);
      tile.addEventListener('click', () => choose(item));
      grid.append(tile);
    }
    if (!grid.children.length) grid.textContent = S.noImages;
    next = result.next_page ?? next;
    more.hidden = result.next_page === null;
  };
  form.querySelector('[data-post-choose]').addEventListener('click', () => {
    picker.showModal();
    load(true);
  });
  unset.addEventListener('click', () => choose(null));
  more.addEventListener('click', () => load(false));
  search.addEventListener('input', () => {
    clearTimeout(wait);
    wait = setTimeout(() => load(true), 250);
  });

  // ---- Who else is editing -----------------------------------------------------------------

  // As in the page editor: a check-in every half minute while someone works here, none once they
  // have left it alone for ten minutes, and a note to the server when the page closes.
  if (!config.editing) return;
  const IDLE = 10 * 60 * 1000;
  const badge = document.querySelector('[data-post-editors]');
  const warning = document.querySelector('[data-post-warning]');
  let active = Date.now();
  let saving = false;
  const send = (body, keepalive = false) => fetch(config.editing, {
    method: 'POST',
    keepalive,
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf },
    body: JSON.stringify(body),
  });
  const say = (message, tone) => {
    warning.className = `alert alert--${tone}`;
    warning.querySelector('p').textContent = message;
    warning.hidden = false;
  };
  const checkIn = async () => {
    if (Date.now() - active > IDLE || saving) return;
    let result;
    try {
      result = await (await send({})).json();
    } catch {
      return;
    }
    const names = result.editors ?? [];
    badge.hidden = !names.length;
    badge.textContent = S.editing.replace('%s', names.join(', '));
    if (result.updatedAt !== config.updatedAt) say(S.stale, 'danger');
    else if (names.length) say(S.firstSaveWins.replace('%s', names.join(', ')), 'warning');
    else warning.hidden = true;
  };
  const touch = () => {
    const idle = Date.now() - active > IDLE;
    active = Date.now();
    if (idle) checkIn();
  };
  for (const type of ['pointerdown', 'keydown']) document.addEventListener(type, touch);
  document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && checkIn());
  form.addEventListener('submit', () => { saving = true; });
  window.addEventListener('pagehide', () => { if (!saving) send({ leave: true }, true).catch(() => {}); });
  setInterval(checkIn, 30 * 1000);
  checkIn();
})();
