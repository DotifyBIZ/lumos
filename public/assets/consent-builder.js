// The cookie banner's builder (admin/cookies.php): the site's own banner markup, for the language chosen, in a frame
// with the site's banner stylesheet, redrawn as the owner changes its fields. Colours under 4.5:1 show a warning.
(() => {
  'use strict';

  const root = document.querySelector('[data-consent-builder]');
  if (!root) return;
  const form = root.closest('form');
  const frame = root.querySelector('[data-preview]');
  const stage = frame.parentElement;
  const fonts = JSON.parse(root.dataset.fonts || '{}');
  const field = (name) => form.querySelector(`[data-field="${name}"]`);
  let language = root.querySelector('[data-banner]').dataset.banner;
  let loaded = new Set();

  // The relative luminance and contrast of #rrggbb colours, as WCAG 2 measures them (Consent::contrast).
  const luminance = (hex) => [0, 1, 2].reduce((sum, i) => {
    const c = parseInt(hex.slice(1 + 2 * i, 3 + 2 * i), 16) / 255;
    return sum + [0.2126, 0.7152, 0.0722][i] * (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4);
  }, 0);
  const contrast = (a, b) => {
    const [x, y] = [luminance(a), luminance(b)];
    return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
  };

  const font = (doc, family) => {
    if (family === '' || loaded.has(family)) return;
    loaded.add(family);
    for (const face of (fonts.families || []).filter((f) => f.family === family).flatMap((f) => f.faces)) {
      const loading = new frame.contentWindow.FontFace(family, `url("${face.src}") format("woff2")`, {
        style: face.style, weight: face.weight, unicodeRange: face.range,
      });
      doc.fonts.add(loading);
      loading.load().catch(() => {});
    }
  };

  const apply = () => {
    const doc = frame.contentDocument;
    const banner = doc && doc.querySelector('.l-consent');
    if (!banner) return;
    banner.className = `l-consent l-consent--${field('layout').value} l-consent--${field('buttons').value}`;
    const vars = { '--lc-bg': 'background', '--lc-fg': 'color', '--lc-btn': 'button_background', '--lc-btn-fg': 'button_color' };
    for (const [name, key] of Object.entries(vars)) banner.style.setProperty(name, field(key).value);
    const family = field('font').value;
    font(doc, family);
    if (family === '') banner.style.removeProperty('--lc-font');
    else banner.style.setProperty('--lc-font', (fonts.stacks || {})[family] || `"${family}",sans-serif`);
    const words = form.querySelector(`[data-words="${language}"]`) || form;
    const said = (name) => {
      const input = words.querySelector(`[data-field="${name}"]`);
      return input.value.trim() || input.placeholder;
    };
    banner.querySelector('.l-consent__title').textContent = said('title');
    banner.querySelector('.l-consent__text').firstChild.nodeValue = `${said('text')} `;
    banner.querySelector('.l-consent__link').hidden = field('page').value === '0';
    banner.setAttribute('open', '');

    const low = {
      text: contrast(field('color').value, field('background').value) < 4.5,
      buttons: field('buttons').value === 'outline'
        ? contrast(field('button_background').value, field('background').value) < 4.5
        : contrast(field('button_color').value, field('button_background').value) < 4.5,
    };
    for (const alert of form.querySelectorAll('[data-low]')) alert.hidden = !low[alert.dataset.low];
  };

  const draw = () => {
    loaded = new Set();
    const banner = root.querySelector(`[data-banner="${language}"]`).innerHTML;
    frame.srcdoc = `<!doctype html><html lang="${language}"><head><meta charset="utf-8">`
      + '<meta name="viewport" content="width=device-width,initial-scale=1">'
      + (root.dataset.theme ? `<link rel="stylesheet" href="${root.dataset.theme}">` : '')
      + `<link rel="stylesheet" href="${root.dataset.css}"></head><body inert>${banner}</body></html>`;
  };
  frame.addEventListener('load', apply);
  form.addEventListener('input', apply);
  form.addEventListener('change', apply);

  const press = (selector, chosen) => {
    for (const button of root.querySelectorAll(selector)) button.setAttribute('aria-pressed', String(button === chosen));
  };
  for (const button of root.querySelectorAll('[data-language]')) {
    button.addEventListener('click', () => {
      press('[data-language]', button);
      language = button.dataset.language;
      for (const words of form.querySelectorAll('[data-words]')) words.hidden = words.dataset.words !== language;
      draw();
    });
  }
  // A phone, or a screen at least as wide as the one where the bar lays out in a row, scaled down to fit the stage.
  let phone = false;
  const fit = () => {
    const width = phone ? 390 : Math.max(stage.clientWidth, 768);
    const scale = Math.min(1, stage.clientWidth / width);
    frame.style.width = `${width}px`;
    frame.style.height = `${stage.clientHeight / scale}px`;
    frame.style.transform = `translateX(-50%) scale(${scale})`;
  };
  new ResizeObserver(fit).observe(stage);
  for (const button of root.querySelectorAll('[data-width]')) {
    button.addEventListener('click', () => {
      press('[data-width]', button);
      phone = button.dataset.width === 'phone';
      fit();
    });
  }
  draw();
})();
