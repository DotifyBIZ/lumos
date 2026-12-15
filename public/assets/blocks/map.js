// A map loads only when the visitor opens it: until then the page asks Google for nothing. Without this script,
// the button opens the address on Google Maps.
(() => {
  'use strict';
  document.addEventListener('click', (event) => {
    const open = event.target.closest('[data-l-map]');
    if (!open) {
      return;
    }
    event.preventDefault();
    const map = document.createElement('iframe');
    map.className = 'l-map__player';
    map.src = open.dataset.lMap;
    map.title = open.querySelector('.l-map__address').textContent;
    map.referrerPolicy = 'no-referrer-when-downgrade';
    open.parentElement.replaceChildren(map);
  });
})();
