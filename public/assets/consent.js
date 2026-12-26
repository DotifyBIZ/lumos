// The cookie banner (Consent): asks once, keeps the answer in this browser, and only then loads the outside tools
// the visitor allowed. Nothing outside loads before. A link to #cookie-settings, or the small button, asks again.
// The banner is the page's own markup (template#l-consent), put first in the page so the keyboard reaches it first.
(() => {
  const script = document.currentScript;
  if (!script) return;
  const cfg = JSON.parse(script.dataset.config || '{}');
  const tools = cfg.tools || {};
  const KEY = 'lumos-consent';
  const read = () => {
    try {
      const kept = JSON.parse(localStorage.getItem(KEY) || 'null');
      return kept && kept.v === cfg.v ? kept : null;
    } catch {
      return null;
    }
  };
  const write = (choice) => {
    try {
      localStorage.setItem(KEY, JSON.stringify(choice));
    } catch {
      // Storage refused: the answer holds for this page only.
    }
  };
  const add = (src) => {
    const s = document.createElement('script');
    s.async = true;
    s.src = src;
    document.head.append(s);
  };
  let loaded = false;
  const load = (c) => {
    if (loaded || (!c.s && !c.m)) return;
    loaded = true;
    if (tools.ga4 || tools.gtm) {
      window.dataLayer = window.dataLayer || [];
      window.gtag = function gtag() { window.dataLayer.push(arguments); };
      const ads = c.m ? 'granted' : 'denied';
      window.gtag('consent', 'default', {
        analytics_storage: c.s ? 'granted' : 'denied', ad_storage: ads, ad_user_data: ads, ad_personalization: ads,
      });
      if (tools.gtm) {
        window.dataLayer.push({ 'gtm.start': Date.now(), event: 'gtm.js' });
        add('https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(tools.gtm));
      }
      if (tools.ga4 && c.s) {
        window.gtag('js', new Date());
        window.gtag('config', tools.ga4);
        add('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(tools.ga4));
      }
    }
    if (tools.matomo_url && c.s) {
      const paq = (window._paq = window._paq || []);
      paq.push(['trackPageView'], ['enableLinkTracking'], ['setTrackerUrl', tools.matomo_url + 'matomo.php'], ['setSiteId', tools.matomo_site]);
      add(tools.matomo_url + 'matomo.js');
    }
    if (tools.pixel && c.m) {
      const f = (window.fbq = function fbq() {
        if (f.callMethod) f.callMethod.apply(f, arguments); else f.queue.push(arguments);
      });
      window._fbq = window._fbq || f;
      Object.assign(f, { push: f, loaded: true, version: '2.0', queue: [] });
      f('init', tools.pixel);
      f('track', 'PageView');
      add('https://connect.facebook.net/en_US/fbevents.js');
    }
    // The site's own code for its category, each part in order: a script it loads runs before the code after it.
    (cfg.code || []).filter((own) => (own.c === 's' ? c.s : c.m)).forEach((own) => own.p.reduce((before, part) => before.then(() => new Promise((next) => {
      const s = document.createElement('script');
      if (part.src) {
        s.src = part.src;
        s.onload = s.onerror = next;
      } else {
        s.textContent = part.code;
      }
      document.head.append(s);
      if (!part.src) next();
    })), Promise.resolve()));
  };
  // What a tool left behind, on this host and the domains above it.
  const forget = () => {
    const parts = location.hostname.split('.');
    document.cookie.split(';').map((c) => c.split('=')[0].trim())
      .filter((name) => /^(_ga|_gid|_gat|_gcl|_fbp|_fbc|_pk_|mtm_|_hj|_clck|_clsk|_uet|li_|_ttp)/.test(name))
      .forEach((name) => {
        for (let i = 0; i < parts.length - 1; i++) {
          const domain = parts.slice(i).join('.');
          document.cookie = name + '=; Max-Age=0; path=/; domain=' + domain;
        }
        document.cookie = name + '=; Max-Age=0; path=/';
      });
  };
  let banner = null;
  let opener = null;
  const hide = () => {
    banner.close();
    if (opener) opener.hidden = false;
  };
  const choose = (c) => {
    const before = read();
    const choice = { v: cfg.v, s: c.s, m: c.m, id: (before && before.id) || [...crypto.getRandomValues(new Uint8Array(16))].map((b) => b.toString(16).padStart(2, '0')).join('') };
    write(choice);
    if (navigator.sendBeacon) {
      navigator.sendBeacon(cfg.url, new URLSearchParams({ id: choice.id, v: String(cfg.v), s: c.s ? '1' : '0', m: c.m ? '1' : '0' }));
    }
    hide();
    // Allowed less than before: what the tools left goes, and what this page loaded with it.
    if (before && ((before.s && !c.s) || (before.m && !c.m))) {
      forget();
      if (loaded) {
        location.reload();
        return;
      }
    }
    load(choice);
  };
  let sync = () => {};
  // The centred banner is modal: the page behind waits and focus stays in it. The others leave the page usable.
  const show = (detailed) => {
    sync(detailed);
    if (banner.open) return;
    if (banner.classList.contains('l-consent--center')) banner.showModal(); else banner.open = true;
    if (opener) opener.hidden = true;
  };
  const start = () => {
    const template = document.getElementById('l-consent');
    if (!template || typeof HTMLDialogElement !== 'function') return;
    document.body.prepend(template.content.cloneNode(true));
    banner = document.querySelector('dialog.l-consent');
    opener = document.querySelector('.l-consent__open');
    const options = banner.querySelector('.l-consent__options');
    const stats = banner.querySelector('input[name="s"]');
    const marketing = banner.querySelector('input[name="m"]');
    const custom = banner.querySelector('[data-consent="choose"]');
    const label = { choose: custom.textContent, save: custom.dataset.save };
    sync = (open) => {
      const kept = read();
      stats.checked = !!(kept && kept.s);
      marketing.checked = !!(kept && kept.m);
      options.hidden = !open;
      custom.textContent = open ? label.save : label.choose;
    };
    banner.querySelector('[data-consent="reject"]').addEventListener('click', () => choose({ s: false, m: false }));
    banner.querySelector('[data-consent="accept"]').addEventListener('click', () => choose({ s: true, m: true }));
    custom.addEventListener('click', () => {
      if (options.hidden) {
        sync(true);
        stats.focus();
      } else {
        choose({ s: stats.checked, m: marketing.checked });
      }
    });
    // Escape closes the banner only for someone who has answered; a first visit needs an answer, one click away.
    const escape = (event) => {
      event.preventDefault();
      if (read()) hide();
    };
    banner.addEventListener('cancel', escape);
    banner.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') escape(event);
    });
    if (opener) opener.addEventListener('click', () => show(true));
    document.addEventListener('click', (event) => {
      const link = event.target instanceof Element ? event.target.closest('a[href$="#cookie-settings"], [data-consent-open]') : null;
      if (link) {
        event.preventDefault();
        show(true);
      }
    });
    const kept = read();
    if (opener) opener.hidden = !kept;
    if (kept) load(kept); else show(false);
  };
  if (document.body) start(); else document.addEventListener('DOMContentLoaded', start);
})();
