// Lumos admin: small enhancements on top of pages that work without them.
(() => {
  'use strict';

  const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
  const on = (selector, type, handler) => document.addEventListener(type, (event) => {
    const target = event.target instanceof Element ? event.target.closest(selector) : null;
    if (target) handler(event, target);
  });

  // Light or dark: remembered in a cookie, so the server renders the right one at once.
  on('[data-theme-toggle]', 'click', () => {
    const root = document.documentElement;
    const dark = root.dataset.theme ? root.dataset.theme === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches;
    root.dataset.theme = dark ? 'light' : 'dark';
    const secure = location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = `lumos_theme=${root.dataset.theme}; path=/; max-age=31536000; SameSite=Lax${secure}`;
  });

  // The menu drawer on small screens.
  const shell = document.querySelector('[data-shell]');
  const toggle = document.querySelector('[data-nav-toggle]');
  const setNav = (open) => {
    shell?.classList.toggle('shell--nav-open', open);
    toggle?.setAttribute('aria-expanded', String(open));
  };
  on('[data-nav-toggle]', 'click', () => setNav(!shell?.classList.contains('shell--nav-open')));
  on('[data-nav-close]', 'click', () => setNav(false));

  // Search on a phone: an icon in the bar opens the field in a row below it.
  const bar = document.querySelector('.topbar');
  bar?.classList.add('topbar--js');
  on('[data-search-toggle]', 'click', (event, button) => {
    const open = bar?.classList.toggle('topbar--search-open') ?? false;
    button.setAttribute('aria-expanded', String(open));
    if (open) document.getElementById('admin-find')?.focus();
  });

  // Menu sections fold; each remembers its state, except the one holding the current page, which stays open.
  const sections = document.querySelectorAll('details[data-nav-group]');
  let folded = {};
  try { folded = JSON.parse(localStorage.getItem('lumos.nav') ?? '{}') ?? {}; } catch { /* storage off: defaults */ }
  sections.forEach((section) => {
    const key = section.dataset.navGroup;
    if (key in folded && !section.querySelector('[aria-current]')) section.open = folded[key] === true;
    section.addEventListener('toggle', () => {
      folded[key] = section.open;
      try { localStorage.setItem('lumos.nav', JSON.stringify(folded)); } catch { /* ignore */ }
    });
  });

  // Dropdown menus close on a click elsewhere and on Escape.
  document.addEventListener('click', (event) => {
    document.querySelectorAll('details[data-menu][open]').forEach((menu) => {
      if (!menu.contains(event.target)) menu.open = false;
    });
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    setNav(false);
    document.querySelectorAll('details[data-menu][open]').forEach((menu) => { menu.open = false; });
  });

  // Copy the value of another field.
  on('[data-copy]', 'click', async (event, button) => {
    const field = document.getElementById(button.dataset.copy);
    if (!field) return;
    const text = 'value' in field ? field.value : field.textContent;
    try {
      await navigator.clipboard.writeText(text);
      const label = button.innerHTML;
      button.textContent = button.dataset.copied || '✓';
      setTimeout(() => { button.innerHTML = label; }, 1800);
    } catch {
      field.select?.();
    }
  });

  // Ask before forms that delete or switch something off.
  on('form[data-confirm]', 'submit', (event, form) => {
    if (!window.confirm(form.dataset.confirm)) event.preventDefault();
  });

  // The delete that asks first, among other buttons of one form (a list's actions on the chosen rows).
  on('button[data-confirm]', 'click', (event, button) => {
    if (!window.confirm(button.dataset.confirm)) event.preventDefault();
  });

  // A list with ticked rows: select all, a count, and actions that wait for a selection.
  const bulk = document.querySelector('[data-bulk]');
  if (bulk) {
    const boxes = () => [...document.querySelectorAll('input[name="ids[]"][form="bulk-form"]:not(:disabled)')];
    const all = document.querySelector('[data-bulk-all]');
    const count = bulk.querySelector('[data-bulk-count]');
    const sync = () => {
      const ticked = boxes().filter((box) => box.checked).length;
      // The actions show once a row is ticked, as a toolbar for the selection.
      bulk.hidden = ticked === 0;
      count.textContent = ticked === 0 ? '' : count.dataset.template.replace('%d', String(ticked));
      if (all) {
        all.checked = ticked > 0 && ticked === boxes().length;
        all.indeterminate = ticked > 0 && ticked < boxes().length;
      }
    };
    on('[data-bulk-all]', 'change', (event, box) => { boxes().forEach((one) => { one.checked = box.checked; }); sync(); });
    on('input[name="ids[]"]', 'change', sync);
    sync();
  }

  // Rows a form takes when ticked: one box ticks them all, and an unticked row's own fields wait.
  const pickSync = (form) => {
    const boxes = [...form.querySelectorAll('input[data-pick]')];
    const ticked = boxes.filter((box) => box.checked).length;
    boxes.forEach((box) => box.closest('tr')?.querySelectorAll('select').forEach((field) => { field.disabled = !box.checked; }));
    const all = form.querySelector('[data-pick-all]');
    if (all) {
      all.checked = ticked > 0 && ticked === boxes.length;
      all.indeterminate = ticked > 0 && ticked < boxes.length;
    }
  };
  on('[data-pick-all]', 'change', (event, all) => {
    all.form?.querySelectorAll('input[data-pick]').forEach((box) => { box.checked = all.checked; });
    if (all.form) pickSync(all.form);
  });
  on('input[data-pick]', 'change', (event, box) => { if (box.form) pickSync(box.form); });

  on('select[data-autosubmit], input[data-autosubmit]', 'change', (event, field) => field.form?.requestSubmit());

  // Forms that take a moment (the installer): the button shows it is working, and a second press sends nothing.
  on('form[data-busy]', 'submit', (event, form) => {
    if (form.dataset.sent) { event.preventDefault(); return; }
    form.dataset.sent = '1';
    form.querySelector('button[type="submit"]')?.setAttribute('aria-busy', 'true');
  });
  window.addEventListener('pageshow', (event) => {
    if (!event.persisted) return;
    document.querySelectorAll('form[data-busy][data-sent]').forEach((form) => {
      delete form.dataset.sent;
      form.querySelector('button[aria-busy]')?.removeAttribute('aria-busy');
    });
  });

  // Show or hide what is typed in a password field.
  on('[data-reveal]', 'click', (event, button) => {
    const field = document.getElementById(button.dataset.reveal);
    if (!field) return;
    const show = field.type === 'password';
    field.type = show ? 'text' : 'password';
    button.setAttribute('aria-pressed', String(show));
  });

  // An image from the media library (partials/image-field.php): chosen in a dialog, kept as its id.
  document.querySelectorAll('[data-image-field]').forEach((root) => {
    const dialog = root.querySelector('[data-image-picker]');
    const grid = dialog.querySelector('[data-image-grid]');
    const more = dialog.querySelector('[data-image-more]');
    const search = dialog.querySelector('[data-image-search]');
    const field = root.querySelector('[data-image-value]');
    const preview = root.querySelector('[data-image-preview]');
    const unset = root.querySelector('[data-image-unset]');
    const name = root.querySelector('[data-image-name]');
    const any = 'any' in root.dataset;
    let next = 1;
    let wait = 0;
    const choose = (item) => {
      field.value = item ? String(item.id) : '';
      field.dataset.alt = item?.alt ?? '';
      const image = !!item && item.mime.startsWith('image/');
      preview.hidden = !image;
      if (image) preview.src = item.url;
      if (name) name.textContent = item ? item.filename : '';
      unset.hidden = !item;
      // A form that notes unsaved changes sees this one too.
      field.dispatchEvent(new Event('input', { bubbles: true }));
      if (dialog.open) dialog.close();
    };
    const load = async (fresh) => {
      if (fresh) {
        grid.replaceChildren();
        next = 1;
      }
      const query = new URLSearchParams({ q: search.value.trim(), page: String(next) });
      const response = await fetch(`${root.dataset.library}?${query}`, { headers: { Accept: 'application/json' } });
      const result = await response.json();
      for (const item of result.items.filter((entry) => any || entry.mime.startsWith('image/'))) {
        const tile = document.createElement('button');
        tile.type = 'button';
        tile.className = 'media-tile';
        tile.title = item.alt || item.filename;
        if (item.mime.startsWith('image/')) {
          const image = document.createElement('img');
          image.src = item.url;
          image.alt = '';
          image.loading = 'lazy';
          tile.append(image);
        } else {
          tile.textContent = item.filename;
        }
        tile.addEventListener('click', () => choose(item));
        grid.append(tile);
      }
      if (!grid.children.length) grid.textContent = root.dataset.empty;
      next = result.next_page ?? next;
      more.hidden = result.next_page === null;
    };
    root.querySelector('[data-image-choose]').addEventListener('click', () => {
      dialog.showModal();
      load(true);
    });
    dialog.querySelector('[data-image-close]').addEventListener('click', () => dialog.close());
    unset.addEventListener('click', () => choose(null));
    more.addEventListener('click', () => load(false));
    // Inside the page's form: Enter searches, it does not send the form.
    search.addEventListener('keydown', (event) => { if (event.key === 'Enter') event.preventDefault(); });
    search.addEventListener('input', () => {
      clearTimeout(wait);
      wait = setTimeout(() => load(true), 250);
    });
  });

  // Passkeys: shown only where the browser can use them.
  const webAuthn = window.LumosWebAuthn;
  const passkeys = !!webAuthn?.supported();
  document.querySelectorAll('[data-passkey], [data-passkey-only]').forEach((element) => { element.hidden = !passkeys; });
  document.querySelectorAll('[data-passkey-unsupported]').forEach((element) => { element.hidden = passkeys; });

  const post = async (url, body) => {
    const response = await fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify(body),
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data?.error?.message || response.statusText);
    return data;
  };

  on('[data-passkey]', 'click', async (event, button) => {
    const error = document.getElementById(button.dataset.error);
    const show = (message) => {
      if (error) { error.textContent = message; error.hidden = !message; }
    };
    show('');
    button.setAttribute('aria-busy', 'true');
    button.disabled = true;
    try {
      const options = await post(button.dataset.options, {});
      const create = button.dataset.passkey === 'create';
      const credential = create ? await webAuthn.create(options) : await webAuthn.get(options);
      const name = document.getElementById(button.dataset.name || '')?.value ?? '';
      const result = await post(button.dataset.verify, create ? { ...credential, name } : credential);
      window.location.assign(result.redirect || window.location.href);
    } catch (problem) {
      const cancelled = problem?.name === 'NotAllowedError' || problem?.name === 'AbortError';
      show(cancelled ? button.dataset.cancelled : problem.message);
    } finally {
      button.removeAttribute('aria-busy');
      button.disabled = false;
    }
  });

  // File fields: show the chosen names in our own text, not the browser's.
  document.querySelectorAll('[data-file-pick]').forEach((input) => {
    input.addEventListener('change', () => {
      const name = input.closest('.file-pick')?.querySelector('[data-file-name]');
      if (name) name.textContent = [...input.files].map((file) => file.name).join(', ');
    });
  });

  // Media library: upload by dropping files or choosing them, then reload to show them.
  document.querySelectorAll('form[data-upload]').forEach((form) => {
    const zone = form.querySelector('[data-dropzone]');
    const input = form.querySelector('[data-upload-input]');
    const error = form.querySelector('[data-upload-error]');
    form.querySelector('[data-upload-submit]')?.setAttribute('hidden', '');
    input?.removeAttribute('required');
    // A HEIC photo, which most servers cannot read, goes as a JPEG where this browser can draw it (Safari), no
    // larger than the server keeps; elsewhere it goes as it is, and the server reads it or says why it cannot.
    const longest = Number(form.dataset.longest) || 2560;
    const asJpeg = async (file) => {
      if (!/\.hei[cf]$/i.test(file.name) && !/^image\/hei[cf]$/i.test(file.type)) return file;
      const url = URL.createObjectURL(file);
      try {
        const image = new Image();
        image.src = url;
        await image.decode();
        const scale = Math.min(1, longest / Math.max(image.naturalWidth, image.naturalHeight));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
        canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));
        canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((done) => canvas.toBlob(done, 'image/jpeg', 0.92));
        return blob ? new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }) : file;
      } catch {
        return file;
      } finally {
        URL.revokeObjectURL(url);
      }
    };
    // One file per request: a long list never runs into post_max_size or max_file_uploads.
    const sendOne = async (sent) => {
      const file = await asJpeg(sent);
      const data = new FormData();
      data.append('files[]', file);
      try {
        const response = await fetch(form.action, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { Accept: 'application/json', 'X-CSRF-Token': csrf },
          body: data,
        });
        const result = await response.json().catch(() => ({}));
        if (response.ok) return { uploaded: result.uploaded || 0, errors: result.errors || [] };
        return { uploaded: 0, errors: [result?.error?.message || `${file.name}: ${form.dataset.failed}`] };
      } catch {
        return { uploaded: 0, errors: [`${file.name}: ${form.dataset.failed}`] };
      }
    };
    const send = async (files) => {
      if (!files.length) return;
      error.hidden = true;
      zone.setAttribute('aria-busy', 'true');
      let uploaded = 0;
      const errors = [];
      const status = form.querySelector('[data-upload-status]');
      for (const [index, file] of files.entries()) {
        status.textContent = form.dataset.progress.replace('%d', index + 1).replace('%d', files.length);
        status.hidden = false;
        const result = await sendOne(file);
        uploaded += result.uploaded;
        errors.push(...result.errors);
      }
      if (uploaded > 0) {
        if (errors.length) sessionStorage.setItem('lumos_upload_errors', errors.join(' '));
        window.location.reload();
        return;
      }
      error.textContent = errors.join(' ');
      error.hidden = false;
      status.hidden = true;
      zone.removeAttribute('aria-busy');
      if (input) input.value = '';
    };
    const leftover = sessionStorage.getItem('lumos_upload_errors');
    if (leftover) {
      sessionStorage.removeItem('lumos_upload_errors');
      error.textContent = leftover;
      error.hidden = false;
    }
    input?.addEventListener('change', () => send([...input.files]));
    ['dragenter', 'dragover'].forEach((type) => zone.addEventListener(type, (event) => {
      event.preventDefault();
      zone.classList.add('dropzone--active');
    }));
    ['dragleave', 'drop'].forEach((type) => zone.addEventListener(type, () => zone.classList.remove('dropzone--active')));
    zone.addEventListener('drop', (event) => {
      event.preventDefault();
      send([...(event.dataTransfer?.files ?? [])]);
    });
  });

  // The language list in Settings: each row gets move and remove buttons, and the list a button to add a row.
  document.querySelectorAll('[data-language-list]').forEach((list) => {
    const rows = list.querySelector('[data-language-rows]');
    const labels = JSON.parse(list.dataset.languageList || '{}');
    const button = (name, icon, label) => {
      const el = document.createElement('button');
      el.type = 'button';
      el.className = 'button button--ghost button--small button--icon';
      el.dataset.languageAction = name;
      el.title = label;
      el.setAttribute('aria-label', label);
      el.innerHTML = `<svg class="icon icon--sm" aria-hidden="true"><use href="${labels.icons}#${icon}"/></svg>`;
      return el;
    };
    const refresh = () => {
      const all = [...rows.querySelectorAll('[data-language-row]')];
      all.forEach((row, i) => {
        row.querySelector('select').setAttribute('aria-label', labels.language.replace('%d', i + 1));
        row.querySelector('[data-language-action="up"]').disabled = i === 0;
        row.querySelector('[data-language-action="down"]').disabled = i === all.length - 1;
        row.querySelector('[data-language-action="remove"]').disabled = all.length === 1;
      });
    };
    const decorate = (row) => row.append(
      button('up', 'chevron-up', labels.up),
      button('down', 'chevron-down', labels.down),
      button('remove', 'x-mark', labels.remove),
    );
    rows.querySelectorAll('[data-language-row]').forEach(decorate);
    const add = document.createElement('button');
    add.type = 'button';
    add.className = 'button button--ghost button--small';
    add.innerHTML = `<svg class="icon icon--sm" aria-hidden="true"><use href="${labels.icons}#plus"/></svg> `;
    add.append(labels.add);
    add.addEventListener('click', () => {
      const row = rows.lastElementChild.cloneNode(true);
      row.querySelectorAll('[data-language-action]').forEach((el) => el.remove());
      row.querySelector('select').value = '';
      decorate(row);
      rows.append(row);
      refresh();
      row.querySelector('select').focus();
    });
    rows.after(add);
    rows.addEventListener('click', (event) => {
      const target = event.target instanceof Element ? event.target.closest('[data-language-action]') : null;
      const row = target?.closest('[data-language-row]');
      if (!target || !row) return;
      const action = target.dataset.languageAction;
      if (action === 'up') row.previousElementSibling?.before(row);
      if (action === 'down') row.nextElementSibling?.after(row);
      if (action === 'remove') row.remove();
      refresh();
      (rows.contains(target) ? target : rows.querySelector('select'))?.focus();
    });
    refresh();
  });
})();
