// Plays Lottie animations: loads the player (lottie-web.min.js, beside this file) once, only when the page has one,
// plays an animation while it is in view, and shows only its first frame when the visitor asks for less motion.
(() => {
  'use strict';
  const boxes = document.querySelectorAll('.l-lottie');
  const origin = document.currentScript?.src;
  if (!boxes.length || !origin) {
    return;
  }
  const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const start = (box) => {
    const animation = window.lottie.loadAnimation({
      container: box.querySelector('.l-lottie__stage'),
      renderer: 'svg',
      loop: box.dataset.lLoop === '1',
      autoplay: false,
      path: box.dataset.lSrc,
    });
    let paused = still;
    let visible = false;
    const sync = () => (visible && !paused ? animation.play() : animation.pause());
    new IntersectionObserver((entries) => {
      visible = entries[entries.length - 1].isIntersecting;
      sync();
    }).observe(box);
    // A looping animation that runs on for more than five seconds can be stopped (WCAG 2.2.2).
    const button = box.querySelector('.l-lottie__pause');
    animation.addEventListener('DOMLoaded', () => {
      // A play() asked for before the file came is lost.
      sync();
      if (!button || still || animation.getDuration() <= 5) {
        return;
      }
      const labels = [button.getAttribute('aria-label'), button.dataset.lPlay];
      button.hidden = false;
      button.addEventListener('click', () => {
        paused = !paused;
        box.classList.toggle('is-paused', paused);
        button.setAttribute('aria-label', labels[paused ? 1 : 0]);
        sync();
      });
    });
  };
  const script = document.createElement('script');
  script.src = new URL('lottie-web.min.js', origin).href;
  script.onload = () => boxes.forEach(start);
  document.head.append(script);
})();
