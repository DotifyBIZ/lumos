// Counts this page's view for the site's own statistics (Statistics): no cookie, nothing kept in the browser.
(() => {
  const script = document.currentScript;
  if (!script || navigator.webdriver || !navigator.sendBeacon) return;
  navigator.sendBeacon(script.dataset.url, new URLSearchParams({ p: location.pathname, r: document.referrer }));
})();
