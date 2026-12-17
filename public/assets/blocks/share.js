// A share block's print button.
(() => {
  'use strict';
  document.addEventListener('click', (event) => {
    if (event.target.closest('[data-l-print]')) {
      window.print();
    }
  });
})();
