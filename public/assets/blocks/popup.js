// Opens popups: on a link to #popup-<id>, or when the page loads if the popup says so, at most as many times as it
// allows. A link to #popup-close closes the popup it is in; #popup-never closes it and keeps it from opening on load
// again. Without this script the popups stay closed.
(() => {
  'use strict';
  // ponytail: counts in localStorage, which a private window may refuse; then the popup simply opens each time.
  const key = (dialog) => 'lumos-' + dialog.id;
  const count = (dialog) => { try { return Number(localStorage.getItem(key(dialog))) || 0; } catch { return 0; } };
  const remember = (dialog, value) => { try { localStorage.setItem(key(dialog), String(value)); } catch { /* not kept */ } };
  // Without a backdrop it opens beside the page, which stays in use.
  const open = (dialog) => {
    if (!dialog.open) {
      if (JSON.parse(dialog.dataset.lPopup || '{}').backdrop === false) dialog.show(); else dialog.showModal();
    }
  };
  document.addEventListener('click', (event) => {
    const link = event.target.closest('a[href^="#popup-"]');
    const dialog = event.target.closest('.l-popup');
    if (link && /^#popup-\d+$/.test(link.getAttribute('href'))) {
      const target = document.getElementById(link.getAttribute('href').slice(1));
      if (target instanceof HTMLDialogElement) {
        event.preventDefault();
        open(target);
      }
    } else if (dialog && (event.target.closest('[data-l-popup-close]') || link?.getAttribute('href') === '#popup-close')) {
      event.preventDefault();
      dialog.close();
    } else if (dialog && link?.getAttribute('href') === '#popup-never') {
      event.preventDefault();
      remember(dialog, -1);
      dialog.close();
    } else if (event.target === dialog && dialog.open && !dialog.classList.contains('l-popup--editing')) {
      // A click on the backdrop lands on the dialog itself.
      dialog.close();
    }
  });
  // A popup without a backdrop closes on Escape too, as one with it does by itself.
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      document.querySelectorAll('.l-popup[open]:not(.l-popup--editing)').forEach((dialog) => dialog.close());
    }
  });
  document.querySelectorAll('.l-popup[data-l-popup]:not([open])').forEach((dialog) => {
    const settings = JSON.parse(dialog.dataset.lPopup);
    const seen = count(dialog);
    if (settings.trigger !== 'load' || seen < 0 || (settings.times > 0 && seen >= settings.times)) {
      return;
    }
    window.setTimeout(() => {
      remember(dialog, seen + 1);
      open(dialog);
    }, settings.delay * 1000);
  });
})();
