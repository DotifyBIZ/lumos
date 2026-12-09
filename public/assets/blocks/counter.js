// Counts each counter block up to its number when it first comes into view. The page already
// shows the final number, so without this script, or for visitors who ask for less motion,
// nothing moves and nothing is missing.
(() => {
  'use strict';
  const counters = document.querySelectorAll('[data-l-count]');
  if (counters.length === 0 || !('IntersectionObserver' in window) || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    return;
  }
  const show = (element, value) => {
    const decimals = (element.dataset.lCount.split('.')[1] || '').length;
    const [whole, fraction] = value.toFixed(decimals).split('.');
    const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, element.dataset.lSeparator || '');
    element.textContent = fraction === undefined ? grouped : grouped + '.' + fraction;
  };
  const run = (element) => {
    const from = Number(element.dataset.lFrom) || 0;
    const to = Number(element.dataset.lCount) || 0;
    const duration = Number(element.dataset.lDuration) || 0;
    const started = performance.now();
    const step = (now) => {
      const progress = duration > 0 ? Math.min(1, (now - started) / duration) : 1;
      show(element, from + (to - from) * (1 - (1 - progress) * (1 - progress)));
      if (progress < 1) {
        window.requestAnimationFrame(step);
      }
    };
    window.requestAnimationFrame(step);
  };
  const observer = new IntersectionObserver((entries) => {
    entries.forEach((entry) => {
      if (entry.isIntersecting) {
        observer.unobserve(entry.target);
        run(entry.target);
      }
    });
  });
  counters.forEach((element) => {
    show(element, Number(element.dataset.lFrom) || 0);
    observer.observe(element);
  });
})();
