// Turns each animated headline's words in order: typed letter by letter, or faded one into the next. The first word
// is already on the page, so without this script, or for visitors who ask for less motion, nothing moves.
(() => {
  'use strict';
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
    return;
  }
  const wait = (ms) => new Promise((done) => { window.setTimeout(done, ms); });
  const type = async (element, word) => {
    element.classList.add('is-typing');
    for (let length = element.textContent.length; length > 0; length -= 1) {
      element.textContent = element.textContent.slice(0, -1);
      await wait(50);
    }
    for (const letter of word) {
      element.textContent += letter;
      await wait(90);
    }
    element.classList.remove('is-typing');
  };
  const fade = async (element, word) => {
    element.classList.add('is-hidden');
    await wait(400);
    element.textContent = word;
    element.classList.remove('is-hidden');
  };
  document.querySelectorAll('[data-l-words]').forEach(async (element) => {
    const words = JSON.parse(element.dataset.lWords);
    const change = element.dataset.lEffect === 'fade' ? fade : type;
    for (let index = 1; ; index = (index + 1) % words.length) {
      await wait(Number(element.dataset.lDelay) || 2500);
      await change(element, words[index]);
    }
  });
})();
