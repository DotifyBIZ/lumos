// Shows the first results of a search box as the visitor types, from the results page's JSON, and lets the arrow
// keys move through them. Without this script, the box sends the visitor to the results page.
(() => {
  'use strict';
  document.querySelectorAll('[data-l-search]').forEach((form) => {
    const input = form.querySelector('.l-search__input');
    const list = form.querySelector('.l-search__results');
    let timer = 0;
    let asked = '';
    const close = () => { list.hidden = true; input.setAttribute('aria-expanded', 'false'); };
    const show = (found) => {
      list.replaceChildren(...found.map((item) => {
        const row = document.createElement('li');
        const link = document.createElement('a');
        link.className = 'l-search__result';
        link.href = item.url;
        link.textContent = item.title;
        row.append(link);
        return row;
      }));
      list.hidden = found.length === 0;
      input.setAttribute('aria-expanded', String(found.length > 0));
    };
    input.addEventListener('input', () => {
      clearTimeout(timer);
      const query = input.value.trim();
      if (query.length < 2) {
        close();
        return;
      }
      timer = setTimeout(() => {
        asked = query;
        const url = new URL(form.action, location.href);
        url.search = new URLSearchParams({ s: query, suggest: '1' }).toString();
        fetch(url, { headers: { Accept: 'application/json' } })
          .then((response) => (response.ok ? response.json() : []))
          .then((found) => { if (asked === query) show(found); })
          .catch(close);
      }, 200);
    });
    form.addEventListener('keydown', (event) => {
      const links = [...list.querySelectorAll('a')];
      const index = links.indexOf(document.activeElement);
      if (event.key === 'Escape') {
        close();
        input.focus();
      } else if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && !list.hidden && links.length > 0) {
        event.preventDefault();
        const step = event.key === 'ArrowDown' ? 1 : -1;
        const next = index + step;
        if (next < 0) input.focus();
        else links[Math.min(next, links.length - 1)].focus();
      }
    });
    form.addEventListener('focusout', (event) => {
      if (!form.contains(event.relatedTarget)) close();
    });
  });
})();
