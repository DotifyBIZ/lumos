// Switches tabs by click, and by the arrow, Home and End keys from the chosen title, as the WAI-ARIA tabs pattern does.
(() => {
  'use strict';
  const choose = (tab) => {
    tab.parentElement.querySelectorAll('[role="tab"]').forEach((other) => {
      const chosen = other === tab;
      other.setAttribute('aria-selected', String(chosen));
      other.tabIndex = chosen ? 0 : -1;
      other.classList.toggle('l-tabs__current', chosen);
      other.classList.toggle('l-tabs__title', !chosen);
      document.getElementById(other.getAttribute('aria-controls')).hidden = !chosen;
    });
  };
  document.querySelectorAll('.l-tabs__bar').forEach((bar) => {
    const tabs = [...bar.querySelectorAll('[role="tab"]')];
    bar.addEventListener('click', (event) => {
      const tab = event.target.closest('[role="tab"]');
      if (tab) choose(tab);
    });
    bar.addEventListener('keydown', (event) => {
      const index = tabs.indexOf(event.target);
      const next = { ArrowRight: index + 1, ArrowDown: index + 1, ArrowLeft: index - 1, ArrowUp: index - 1, Home: 0, End: tabs.length - 1 }[event.key];
      if (index < 0 || next === undefined) return;
      event.preventDefault();
      const tab = tabs[(next + tabs.length) % tabs.length];
      tab.focus();
      choose(tab);
    });
  });
})();
