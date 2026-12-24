// Lumos import comparison (admin/import-compare-one.php): the width of both frames, and the fallback when a
// page will not be framed. A browser says nothing when a site forbids framing, so a frame that has not
// loaded in a few seconds shows the button that opens it in a tab instead.
(() => {
  'use strict';

  const root = document.querySelector('[data-compare]');
  if (!root) return;
  for (const button of document.querySelectorAll('[data-width]')) {
    button.addEventListener('click', () => {
      root.classList.toggle('compare--phone', button.dataset.width === 'phone');
      for (const other of document.querySelectorAll('[data-width]')) {
        other.setAttribute('aria-pressed', String(other === button));
      }
    });
  }
  for (const frame of root.querySelectorAll('[data-frame]')) {
    const blocked = frame.parentElement.querySelector('[data-blocked]');
    const giveUp = setTimeout(() => { blocked.hidden = false; }, 8000);
    frame.addEventListener('load', () => {
      clearTimeout(giveUp);
      blocked.hidden = true;
      // A blocked frame shows the browser's error page, whose address is not the one asked for.
      try {
        if (frame.contentWindow.location.href === 'about:blank') blocked.hidden = false;
      } catch {
        // Another site's page: it is showing.
      }
    });
  }
})();
