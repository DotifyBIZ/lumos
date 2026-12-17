// Lumos menu editor (admin/menus.php). The menu is a flat list in which each item has a depth: 0 at the
// top, at most one more than the item above it, at most 2. An item and the items below it move together.
// Saving puts the list in the form as JSON; the server checks it again.
(() => {
  'use strict';

  const config = JSON.parse(document.getElementById('menu-config').textContent);
  const S = config.strings;
  const MAX_DEPTH = 2;
  const form = document.querySelector('[data-menu-form]');
  const list = form.querySelector('[data-menu-list]');
  const pages = new Map(config.pages.map((page) => [page.id, page]));
  // A page deleted since the menu was saved is no longer in it.
  let items = config.items.filter((item) => item.entry === null || pages.has(item.entry));
  // A menu sent back by a refused save holds changes that are not saved yet.
  let dirty = config.changed;
  // Each item keeps its id, so a save can merge with one someone else made meanwhile. A new item gets one here.
  const uid = () => Math.random().toString(36).slice(2, 10) || '0';
  items.forEach((item) => { item.id ??= uid(); });

  const h = (tag, attributes = {}, ...children) => {
    const element = document.createElement(tag);
    for (const [name, value] of Object.entries(attributes)) {
      if (name.startsWith('on')) element.addEventListener(name.slice(2), value);
      else if (value !== false && value !== null) element.setAttribute(name, value === true ? '' : value);
    }
    element.append(...children);
    return element;
  };
  const icon = (name) => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
    svg.setAttribute('class', 'icon');
    svg.setAttribute('aria-hidden', 'true');
    use.setAttribute('href', `${config.sprite}#${name}`);
    svg.append(use);
    return svg;
  };
  const tool = (glyph, label, enabled, action) => h('button', {
    type: 'button', class: 'button button--ghost button--small button--icon', 'aria-label': label, title: label, disabled: !enabled, onclick: action,
  }, icon(glyph));

  // Where the item at index ends: the first item after it that is not below it.
  const end = (index) => {
    let next = index + 1;
    while (next < items.length && items[next].depth > items[index].depth) next++;
    return next;
  };
  const tidy = () => items.forEach((item, index) => {
    item.depth = Math.max(0, Math.min(item.depth, index === 0 ? 0 : items[index - 1].depth + 1, MAX_DEPTH));
  });
  const change = (focus) => {
    tidy();
    dirty = true;
    render(focus);
  };

  const moveUp = (index) => {
    let to = index - 1;
    while (to > 0 && items[to].depth > items[index].depth) to--;
    const moved = items.splice(index, end(index) - index);
    items.splice(to, 0, ...moved);
    change(to);
  };
  const moveDown = (index) => {
    const after = end(index);
    if (after >= items.length) return;
    const to = end(after) - (after - index);
    const moved = items.splice(index, after - index);
    items.splice(to, 0, ...moved);
    change(to);
  };
  const shift = (index, step) => {
    for (let at = index, stop = end(index); at < stop; at++) items[at].depth += step;
    change(index);
  };
  const remove = (index) => {
    // The items below it move one level up, into its place.
    for (let at = index + 1, stop = end(index); at < stop; at++) items[at].depth--;
    items.splice(index, 1);
    change(Math.min(index, items.length - 1));
  };

  const row = (item, index) => {
    const page = item.entry === null ? null : pages.get(item.entry);
    const deepest = Math.max(...items.slice(index, end(index)).map((entry) => entry.depth));
    const label = h('input', {
      class: 'input', type: 'text', maxlength: '100', value: item.label, 'aria-label': S.label,
      placeholder: page ? page.title : S.label,
      oninput: (event) => { item.label = event.target.value; dirty = true; },
    });
    const target = page
      ? h('span', { class: 'menu-editor__target', title: S.page }, icon('document-text'), page.title,
        ...(page.draft ? [h('span', { class: 'badge badge--neutral', title: S.hidden }, S.draft)] : []))
      : h('input', {
        class: 'input', type: 'text', maxlength: '2000', value: item.url ?? '', 'aria-label': S.address, placeholder: S.addressExample,
        spellcheck: 'false', autocomplete: 'off', oninput: (event) => { item.url = event.target.value; dirty = true; },
      });
    // Changed on both sides by a save held back: theirs is shown, and what this person had is noted.
    const yours = config.yours[item.id];
    return h('li', {
      class: 'menu-editor__item', 'data-depth': String(item.depth), 'data-index': String(index),
      'data-clash': yours !== undefined, title: yours === undefined ? null : S.clash,
    },
      h('div', { class: 'menu-editor__fields' }, label, target),
      ...(yours === undefined ? [] : [h('p', { class: 'menu-editor__yours' }, S.yours.replace('%s', yours))]),
      h('div', { class: 'menu-editor__tools' },
        tool('chevron-up', S.moveUp, index > 0, () => moveUp(index)),
        tool('chevron-down', S.moveDown, end(index) < items.length, () => moveDown(index)),
        tool('chevron-left', S.outdent, item.depth > 0, () => shift(index, -1)),
        tool('chevron-right', S.indent, index > 0 && item.depth <= items[index - 1].depth && deepest < MAX_DEPTH, () => shift(index, 1)),
        tool('trash', S.remove, true, () => remove(index))));
  };

  // focus: the index of the item whose controls were used, so the keyboard stays where it was.
  function render(focus = null) {
    const active = document.activeElement?.getAttribute('aria-label');
    list.replaceChildren(...items.map(row));
    if (focus === null || !items.length) return;
    const item = list.querySelector(`[data-index="${focus}"]`);
    const same = [...item.querySelectorAll('button')].find((button) => button.getAttribute('aria-label') === active && !button.disabled);
    (same ?? item.querySelector('input')).focus();
  }

  const add = (item) => {
    items.push(item);
    change(items.length - 1);
    list.lastElementChild.querySelector('input').focus();
  };
  form.querySelector('[data-menu-add-page]').addEventListener('click', () => {
    const id = Number(form.querySelector('[data-menu-page]').value);
    if (pages.has(id)) add({ id: uid(), label: '', entry: id, url: null, depth: 0 });
  });
  form.querySelector('[data-menu-add-link]').addEventListener('click', () => add({ id: uid(), label: '', entry: null, url: '', depth: 0 }));
  form.addEventListener('submit', () => {
    form.querySelector('[data-menu-items]').value = JSON.stringify(items);
    dirty = false;
  });
  window.addEventListener('beforeunload', (event) => {
    if (!dirty) return;
    event.preventDefault();
    event.returnValue = '';
  });

  // Items that clashed and are no longer in the menu: what this person had in them.
  const gone = Object.keys(config.yours).filter((id) => !items.some((item) => item.id === id));
  list.before(...gone.map((id) => h('p', { class: 'menu-editor__yours' }, S.yours.replace('%s', config.yours[id]))));
  tidy();
  render();
})();
