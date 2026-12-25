// Gives each carousel its arrows, its dots and its autoplay, which waits while the pointer or focus is on it and
// stays off for visitors who ask for less motion. Without this script the track still scrolls and swipes.
// ponytail: left to right only; a right-to-left site needs scrollLeft read the other way.
(() => {
  'use strict';
  const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  document.querySelectorAll('[data-l-carousel]').forEach((box) => {
    const options = JSON.parse(box.dataset.lCarousel);
    const track = box.querySelector('.l-carousel__track');
    const width = () => track.firstElementChild.getBoundingClientRect().width || 1;
    const index = () => Math.round(track.scrollLeft / width());
    const last = () => Math.max(0, track.children.length - Math.round(track.clientWidth / width()));
    const go = (to) => {
      const target = to > last() ? (options.loop ? 0 : last()) : to < 0 ? (options.loop ? last() : 0) : to;
      track.scrollTo({ left: target * width(), behavior: still ? 'auto' : 'smooth' });
    };
    box.querySelectorAll('.l-carousel__arrow').forEach((arrow) => {
      arrow.hidden = false;
      arrow.addEventListener('click', () => go(index() + Number(arrow.dataset.lStep)));
    });
    const dots = box.querySelector('.l-carousel__dots');
    const mark = () => dots && [...dots.children].forEach((dot, at) => dot.setAttribute('aria-current', String(at === index())));
    const build = () => {
      if (!dots) return;
      dots.replaceChildren(...Array.from({ length: last() + 1 }, (_, at) => {
        const dot = document.createElement('button');
        dot.type = 'button';
        dot.className = 'l-carousel__dot';
        dot.setAttribute('aria-label', `${dots.dataset.lLabel} ${at + 1}`);
        dot.addEventListener('click', () => go(at));
        return dot;
      }));
      dots.hidden = last() === 0;
      mark();
    };
    build();
    window.addEventListener('resize', build);
    track.addEventListener('scroll', mark, { passive: true });
    if (options.autoplay && !still) {
      let timer = 0;
      let paused = false;
      const start = () => { window.clearInterval(timer); if (!paused) timer = window.setInterval(() => go(index() + 1), options.delay); };
      const stop = () => window.clearInterval(timer);
      // A visible way to stop the movement for good (WCAG 2.2.2), not only while pointing at it.
      const pause = box.querySelector('.l-carousel__pause');
      if (pause) {
        const labels = [pause.getAttribute('aria-label'), pause.dataset.lPlay];
        pause.hidden = false;
        pause.addEventListener('click', () => {
          paused = !paused;
          box.classList.toggle('is-paused', paused);
          pause.setAttribute('aria-label', labels[paused ? 1 : 0]);
        });
      }
      box.addEventListener('pointerenter', stop);
      box.addEventListener('pointerleave', start);
      box.addEventListener('focusin', stop);
      box.addEventListener('focusout', start);
      start();
    }
  });
})();
