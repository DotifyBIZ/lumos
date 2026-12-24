// Lumos update (admin/update.php): runs an update as its steps, each a short request of its own, so none outlasts
// a shared host's time limit. The last step runs on the new code. It waits while another request holds the update,
// and when a step fails, it marks that step, says why and offers to try again from there.
(() => {
  'use strict';

  const config = JSON.parse(document.getElementById('update-config').textContent);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const root = document.querySelector('[data-update]');
  const find = (name) => root.querySelector(`[data-update-${name}]`);
  const start = find('start');
  const status = find('status');
  const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
  const STEPS = ['backup', 'download', 'install', 'database'];

  const mark = (step, state) => {
    const item = root.querySelector(`[data-step="${step}"]`);
    item.classList.toggle('step-list__item--done', state === 'done');
    item.classList.toggle('step-list__item--failed', state === 'failed');
    if (state === 'current') {
      item.setAttribute('aria-current', 'step');
      status.textContent = item.textContent.trim();
    } else {
      item.removeAttribute('aria-current');
    }
  };

  // The step's answer, or {error, detail}. Waits while the update or the database is busy elsewhere, and a little
  // while a host's gateway gives up on a long step.
  const post = async (step) => {
    for (let tries = 0; ; tries++) {
      let response = null;
      try {
        response = await fetch(`${config.url}/${step}`, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { Accept: 'application/json', 'X-CSRF-Token': csrf },
        });
      } catch {
        response = null;
      }
      if (response?.status === 403 && start) {
        // Confirming it is you has expired: the start form asks again, then runs the update anew.
        start.submit();
        return new Promise(() => {});
      }
      const busy = response?.status === 409 || response?.status === 503;
      if (busy || ((!response || response.status >= 502) && tries < 3)) {
        await wait(busy ? 1000 * (Number(response.headers.get('Retry-After')) || 2) : 5000);
        continue;
      }
      const result = response ? await response.json().catch(() => ({})) : {};
      if (response?.ok) return result;
      return { error: result?.error?.message || config.unanswered, detail: result?.error?.details?.detail || '' };
    }
  };

  const fail = (step, result) => {
    mark(step, 'failed');
    find('reason').textContent = result.error;
    find('kept').hidden = step === 'database';
    find('retrying').hidden = step !== 'database';
    find('detail').textContent = result.detail;
    find('detail').parentElement.hidden = !result.detail;
    find('error').hidden = false;
    find('again').onclick = () => run(step === 'install' ? 'download' : step);
  };

  const run = async (from) => {
    find('error').hidden = true;
    if (start) start.hidden = true;
    let version = '';
    for (const step of STEPS.slice(STEPS.indexOf(from))) {
      if (!root.querySelector(`[data-step="${step}"]`)) continue;
      mark(step, 'current');
      const result = await post(step);
      if (result.error) {
        fail(step, result);
        return;
      }
      mark(step, 'done');
      version = result.version || version;
    }
    mark('done', 'done');
    find('version').textContent = config.installed.replace('%s', version);
    status.textContent = find('version').textContent;
    find('done').hidden = false;
  };

  find('again').onclick = () => run('database');
  find('detail').parentElement.hidden = !find('detail').textContent;
  if (config.run) run('backup');
})();
