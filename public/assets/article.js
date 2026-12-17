// Lumos article editor (admin/posts/edit.php): the text toolbar and the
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
  });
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
    if (result.updatedAt !== config.updatedAt) say(S.stale, 'warning');
    else if (names.length) say(S.alsoEditing.replace('%s', names.join(', ')), 'warning');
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
