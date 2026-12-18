// The cookie banner (Consent): asks once, keeps the answer in this browser, and only then loads the outside tools
// the visitor allowed. Nothing outside loads before. A link to #cookie-settings, or the small button, asks again.
(() => {
  const script = document.currentScript;
  if (!script) return;
  const cfg = JSON.parse(script.dataset.config || '{}');
  const t = cfg.t || {};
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
  };
  // What a tool left behind, on this host and the domains above it.
  const forget = () => {
    const parts = location.hostname.split('.');
    document.cookie.split(';').map((c) => c.split('=')[0].trim())
      .filter((name) => /^(_ga|_gid|_gat|_gcl|_fbp|_fbc|_pk_|mtm_)/.test(name))
      .forEach((name) => {
        for (let i = 0; i < parts.length - 1; i++) {
          const domain = parts.slice(i).join('.');
          document.cookie = name + '=; Max-Age=0; path=/; domain=' + domain;
        }
        document.cookie = name + '=; Max-Age=0; path=/';
      });
  };
  const el = (tag, cls, text) => {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text) node.textContent = text;
    return node;
  };
  let banner = null;
  let opener = null;
  const choose = (c) => {
    const before = read();
    const choice = { v: cfg.v, s: c.s, m: c.m, id: (before && before.id) || [...crypto.getRandomValues(new Uint8Array(16))].map((b) => b.toString(16).padStart(2, '0')).join('') };
    write(choice);
    if (navigator.sendBeacon) {
      navigator.sendBeacon(cfg.url, new URLSearchParams({ id: choice.id, v: String(cfg.v), s: c.s ? '1' : '0', m: c.m ? '1' : '0' }));
    }
    banner.hidden = true;
    if (opener) opener.hidden = false;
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
  const show = (detailed) => {
    if (!banner) {
      banner = el('section', 'l-consent');
      banner.setAttribute('role', 'dialog');
      banner.setAttribute('aria-labelledby', 'l-consent-title');
      const title = el('h2', 'l-consent__title', t.title);
      title.id = 'l-consent-title';
      const text = el('p', 'l-consent__text', t.text);
      if (cfg.policy) {
        const link = el('a', 'l-consent__link', t.policy);
        link.href = cfg.policy;
        text.append(' ', link);
      }
      const options = el('div', 'l-consent__options');
      const box = (name, label) => {
        const wrap = el('label', 'l-consent__option');
        const input = el('input');
        input.type = 'checkbox';
        input.name = name;
        wrap.append(input, ' ', label);
        options.append(wrap);
        return input;
      };
      const stats = box('s', t.statistics);
      const marketing = box('m', t.marketing);
      const actions = el('div', 'l-consent__actions');
      const button = (label, onClick) => {
        const b = el('button', 'l-consent__button', label);
        b.type = 'button';
        b.addEventListener('click', onClick);
        actions.append(b);
        return b;
      };
      button(t.reject, () => choose({ s: false, m: false }));
      const custom = button(t.choose, () => {
        if (options.hidden) {
          options.hidden = false;
          custom.textContent = t.save;
          stats.focus();
        } else {
          choose({ s: stats.checked, m: marketing.checked });
        }
      });
      button(t.accept, () => choose({ s: true, m: true }));
      banner.append(title, text, options, actions);
      banner.sync = (open) => {
        const kept = read();
        stats.checked = !!(kept && kept.s);
        marketing.checked = !!(kept && kept.m);
        options.hidden = !open;
        custom.textContent = open ? t.save : t.choose;
      };
      document.body.append(banner);
    }
    banner.sync(detailed);
    banner.hidden = false;
    if (opener) opener.hidden = true;
  };
  const start = () => {
    const kept = read();
    if (cfg.button) {
      opener = el('button', 'l-consent__open', t.settings);
      opener.type = 'button';
      opener.hidden = !kept;
      opener.addEventListener('click', () => show(true));
      document.body.append(opener);
    }
    document.addEventListener('click', (event) => {
      const link = event.target instanceof Element ? event.target.closest('a[href$="#cookie-settings"], [data-consent-open]') : null;
      if (link) {
        event.preventDefault();
        show(true);
      }
    });
    if (kept) load(kept); else show(false);
  };
  if (document.body) start(); else document.addEventListener('DOMContentLoaded', start);
})();
