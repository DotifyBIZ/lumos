// Lumos article editor (admin/posts/edit.php): the text toolbar, the
// check-ins that show who else has the post open, and editing together. The text goes back to the form as HTML, which
// the server cleans as it does every text block.
(() => {
  'use strict';

  const config = JSON.parse(document.getElementById('post-config').textContent);
  const S = config.strings;
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const form = document.querySelector('[data-post-form]');
  const text = form.querySelector('[data-post-text]');
  // A copy of unsaved changes brought back (draft copy) is unsaved from the start.
  let dirty = Boolean(config.restored);
  // Each change here counts, so editing together can tell what it has sent (Live).
  let version = 0;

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
      } else if (command === 'insertImage') {
        chooseImage();
        return;
      } else if (command === 'formatBlock') {
        document.execCommand('formatBlock', false, argument);
      } else {
        document.execCommand(command);
      }
      dirty = true;
    });
  }
  // An image of the media library, placed where the cursor was: the library's picker of a hidden image field
  // (partials/image-field.php) chooses it, and the server copies its address and size when the post is saved.
  const picker = form.querySelector('[data-post-image]');
  const chosen = picker.querySelector('[data-image-value]');
  let place = null;
  const chooseImage = () => {
    const selection = window.getSelection();
    place = selection.rangeCount && text.contains(selection.anchorNode) ? selection.getRangeAt(0).cloneRange() : null;
    picker.querySelector('[data-image-choose]').click();
  };
  chosen.addEventListener('input', (event) => {
    event.stopPropagation();
    const id = chosen.value;
    const src = picker.querySelector('[data-image-preview]').src;
    if (!id) return;
    const image = document.createElement('img');
    image.src = src;
    image.alt = chosen.dataset.alt ?? '';
    image.dataset.media = id;
    text.focus();
    const range = place ?? document.createRange();
    if (!place) range.selectNodeContents(text.lastElementChild ?? text);
    if (!place) range.collapse(false);
    range.deleteContents();
    range.insertNode(image);
    range.setStartAfter(image);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    chosen.value = '';
    dirty = true;
    version++;
    queue();
  });
  form.addEventListener('input', () => {
    dirty = true;
    version++;
    queue();
  });
  form.addEventListener('change', () => {
    version++;
    queue();
  });
  form.addEventListener('submit', () => {
    form.querySelector('[data-post-body]').value = text.innerHTML;
    dirty = false;
  });
  window.addEventListener('beforeunload', (event) => {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = '';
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
  const send = (body, keepalive = false, url = config.editing) => fetch(url, {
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
    const names = showEditors(result.editors);
    if (result.updatedAt !== config.updatedAt) say(S.stale, 'warning');
    else if (names.length) say(S.alsoEditing.replace('%s', names.join(', ')), 'warning');
    else warning.hidden = true;
  };
  function showEditors(list) {
    const names = list ?? [];
    badge.hidden = !names.length;
    badge.textContent = S.editing.replace('%s', names.join(', '));
    others = names;
    return names;
  }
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

  // ---- Editing together --------------------------------------------------------------------

  // As in the page editor: everyone with the post open sees the others' changes within seconds. This editor sends
  // what it changed since the state it last had from the server, and takes in what changed there; the text merges
  // by its paragraphs. Pictures and the type's own fields merge when saved.
  let others = [];
  let liveEpoch = null;
  let liveSeq = -1;
  let liveBase = null;
  let liveVersion = 0;
  let liveTimer = 0;
  let lastSync = 0;
  let syncing = null;
  const field = (name) => form.querySelector(`[name="${name}"]:not([type=hidden])`);
  const switches = { comments: 'comments', members_only: 'members_only', seo_noindex: 'seo[noindex]' };
  const texts = {
    title: 'title', slug: 'slug', excerpt: 'excerpt', published_at: 'published_at', tags: 'tags',
    seo_title: 'seo[title]', seo_description: 'seo[description]', seo_keyword: 'seo[keyword]',
  };
  const read = () => {
    const state = {};
    for (const [key, name] of Object.entries(texts)) state[key] = field(name)?.value ?? '';
    for (const [key, name] of Object.entries(switches)) state[key] = field(name)?.checked ? '1' : '';
    state.categories = [...form.querySelectorAll('[name="categories[]"]:checked')].map((box) => box.value).sort();
    state.body = text.innerHTML;
    return state;
  };
  // Where the cursor is in the text, counted in characters, and back there after the text is replaced.
  const caret = () => {
    const selection = window.getSelection();
    if (!selection.rangeCount || !text.contains(selection.anchorNode)) return null;
    const range = document.createRange();
    range.selectNodeContents(text);
    range.setEnd(selection.anchorNode, selection.anchorOffset);
    return range.toString().length;
  };
  const placeCaret = (at) => {
    const walker = document.createTreeWalker(text, NodeFilter.SHOW_TEXT);
    let left = at;
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      if (left <= node.length) {
        window.getSelection().collapse(node, left);
        return;
      }
      left -= node.length;
    }
  };
  const takeIn = (state, keys) => {
    for (const key of keys) {
      if (key === 'body') {
        const at = caret();
        text.innerHTML = state.body || '<p><br></p>';
        if (at !== null) placeCaret(at);
      } else if (key === 'categories') {
        for (const box of form.querySelectorAll('[name="categories[]"]')) box.checked = state.categories.includes(box.value);
      } else if (switches[key]) {
        const box = field(switches[key]);
        if (box) box.checked = state[key] === '1';
      } else if (texts[key]) {
        const input = field(texts[key]);
        if (!input || input.value === state[key]) continue;
        const range = document.activeElement === input && typeof input.selectionStart === 'number' ? [input.selectionStart, input.selectionEnd] : null;
        input.value = state[key];
        if (range) input.setSelectionRange(...range);
      }
    }
  };
  async function sync() {
    while (syncing) await syncing;
    const at = version;
    const mine = liveEpoch !== null && at !== liveVersion ? read() : null;
    syncing = (async () => {
      lastSync = Date.now();
      let result;
      try {
        const response = await send({ epoch: liveEpoch, seq: liveSeq, ...(mine ? { base: liveBase, mine } : {}) }, false, config.live);
        if (!response.ok) return;
        result = await response.json();
      } catch {
        return;
      }
      showEditors(result.editors);
      // Everyone had left and the post started again from the saved one, or a copy was brought back: this editor's
      // changes go again.
      if ((liveEpoch !== null || config.restored) && result.epoch !== liveEpoch) {
        liveEpoch = result.epoch;
        liveSeq = result.seq;
        if (dirty) {
          liveBase = saved;
          liveVersion = -1;
          queue();
          return;
        }
      }
      liveEpoch = result.epoch;
      if (!result.state) {
        liveSeq = result.seq;
        return;
      }
      // Changed again while the answer was on its way: sent again against the same base, so nothing is lost.
      if (version !== at || saving) {
        queue();
        return;
      }
      // What differs from what was sent; after a plain ask, from what it had, or at first from the form.
      const had = liveBase ?? read();
      takeIn(result.state, result.changed ?? Object.keys(result.state).filter((key) => JSON.stringify(result.state[key]) !== JSON.stringify(had[key])));
      liveBase = result.state;
      liveSeq = result.seq;
      liveVersion = version;
    })();
    await syncing;
    syncing = null;
  }
  function queue() {
    if (!config.live) return;
    scheduleCopy();
    if (liveTimer || liveEpoch === null) return;
    liveTimer = setTimeout(() => {
      liveTimer = 0;
      sync();
    }, 600);
  }
  // The post as saved, or as the copy brought back was made on: what this editor sends its changes against when
  // everything starts again.
  const saved = config.restored ?? read();
  // What was typed but not sent goes before the save, so the post as reopened after it still has it.
  form.addEventListener('submit', async (event) => {
    if (version === liveVersion || liveEpoch === null || form.dataset.sent) return;
    event.preventDefault();
    clearTimeout(liveTimer);
    liveTimer = 0;
    await sync();
    form.dataset.sent = '1';
    form.requestSubmit(event.submitter);
  });
  setInterval(() => {
    if (document.visibilityState !== 'visible' || Date.now() - active > IDLE) return;
    if (others.length || Date.now() - lastSync > 10000) sync();
  }, 2000);

  // ---- Unsaved changes kept ----------------------------------------------------------------

  // As in the page editor: half a minute after a change, and as the tab is hidden or closed, the unsaved form goes to
  // the server as a copy only this person sees, with the post it was made on; saving removes it. An earlier copy
  // waiting for a choice above the form is not written over.
  const COPY_EVERY = 30 * 1000;
  let copyTimer = 0;
  let copied = 0;
  function keepCopy(keepalive = false) {
    clearTimeout(copyTimer);
    copyTimer = 0;
    if (saving || config.offered || version === copied) return;
    const at = version;
    copied = at;
    form.querySelector('[data-post-body]').value = text.innerHTML;
    const fields = new URLSearchParams(new FormData(form));
    fields.delete('_csrf');
    const copy = { form: fields.toString(), live: saved };
    // A closing tab takes a small request along; a larger one goes as usual, as far as it gets.
    send(copy, keepalive, config.draft)
      .catch((error) => (keepalive ? send(copy, false, config.draft) : Promise.reject(error)))
      .then((response) => response.ok || Promise.reject(new Error(response.statusText)))
      .catch(() => {
        if (copied === at) copied = -1;
      });
  }
  function scheduleCopy() {
    if (!copyTimer) copyTimer = setTimeout(keepCopy, COPY_EVERY);
  }
  document.addEventListener('visibilitychange', () => document.visibilityState === 'hidden' && keepCopy(true));
  window.addEventListener('pagehide', () => keepCopy(true));
  // Brought back: reloading offers the copy again rather than bringing it back once more.
  if (config.restored) history.replaceState(null, '', window.location.pathname);
  sync();
})();
