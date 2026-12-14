// Folds each menu block behind its button below the width the block names (menu.css). Without this
// script the menu stays open at every width, so nothing is out of reach.
(() => {
  'use strict';
  const buttons = document.querySelectorAll('.l-menu__toggle');
  const close = (button) => button.setAttribute('aria-expanded', 'false');
  buttons.forEach((button) => {
    button.parentElement.classList.add('l-menu__nav--ready');
    button.addEventListener('click', () => {
      button.setAttribute('aria-expanded', String(button.getAttribute('aria-expanded') !== 'true'));
    });
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    buttons.forEach((button) => {
      if (button.getAttribute('aria-expanded') === 'true') {
        close(button);
        button.focus();
      }
    });
  });
  document.addEventListener('click', (event) => {
    buttons.forEach((button) => {
      if (!button.parentElement.contains(event.target)) close(button);
    });
  });
})();
