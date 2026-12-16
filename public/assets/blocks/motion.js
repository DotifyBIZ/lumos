// Plays each entrance animation once, when its element first comes into view or is passed, as by a jump to an anchor.
// Until then the element waits hidden, without its animation, so a first frame moved out of the window neither widens
// the page nor stays out of view. Visitors who ask for less motion see everything at once: motion.css turns them off.
(() => {
  'use strict';
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  let waiting = [...document.querySelectorAll('.l-section,.l-column,.l-w')].filter((node) => getComputedStyle(node).animationName !== 'none');
  waiting.forEach((node) => node.classList.add('l-wait'));
  let queued = false;
  const check = () => {
    queued = false;
    waiting = waiting.filter((node) => {
      if (node.getBoundingClientRect().top >= window.innerHeight) return true;
      node.classList.replace('l-wait', 'l-in');
      return false;
    });
    if (waiting.length === 0) {
      window.removeEventListener('scroll', queue);
      window.removeEventListener('resize', queue);
    }
  };
  const queue = () => {
    if (!queued) {
      queued = true;
      window.requestAnimationFrame(check);
    }
  };
  window.addEventListener('scroll', queue, { passive: true });
  window.addEventListener('resize', queue);
  check();
})();
