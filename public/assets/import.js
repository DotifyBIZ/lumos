// Lumos import (admin/import.php): runs the open import one step at a time, each a short request, so no
// request outlasts a shared host's time limit. It shows the counts as they grow, waits when another tab
// is running a step, and waits longer and longer when the site does not answer, as a shared host's
// firewall may refuse a while after many requests. Only then it stops, with a button to go on, and it
// reloads for the report at the end.
(() => {
  'use strict';

  const config = JSON.parse(document.getElementById('import-config').textContent);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const progress = document.querySelector('[data-import-progress]');
  const status = document.querySelector('[data-import-status]');
  const error = document.querySelector('[data-import-error]');
  const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
  // Seconds to wait before each try again, when the site does not answer.
  const PATIENCE = [5, 15, 30, 60, 120, 300];

  const show = (state) => {
    progress.value = Math.max(0, config.steps.indexOf(state.step));
    status.textContent = config.labels[state.step] ?? '';
    for (const [kind, counts] of Object.entries(state.counts ?? {})) {
      for (const [what, value] of Object.entries(counts)) {
        const cell = document.querySelector(`[data-kind="${kind}"] [data-count="${what}"]`);
        if (cell) cell.textContent = String(value);
      }
    }
  };

  const run = async () => {
    error.hidden = true;
    let failures = 0;
    for (;;) {
      let response;
      try {
        response = await fetch(config.step, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf },
          body: '{}',
        });
      } catch {
        response = null;
      }
      const result = response ? await response.json().catch(() => ({})) : {};
      if (response?.status === 409) {
        await wait(2000);
        continue;
      }
      if ((!response || response.status === 502) && failures < PATIENCE.length) {
        for (let left = PATIENCE[failures]; left > 0; left--) {
          status.textContent = config.strings.waiting.replace('%d', String(left));
          await wait(1000);
        }
        failures++;
        continue;
      }
      if (!response?.ok) {
        error.querySelector('p').replaceChildren(result?.error?.message ?? '',
          ' ', Object.assign(document.createElement('button'), {
            type: 'button', className: 'button button--secondary button--small', textContent: config.strings.retry, onclick: run,
          }));
        error.hidden = false;
        return;
      }
      if (!result.state || result.state.finished_at) {
        window.location.reload();
        return;
      }
      failures = 0;
      show(result.state);
    }
  };
  run();
})();
