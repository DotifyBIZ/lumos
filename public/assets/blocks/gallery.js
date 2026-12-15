// A gallery's lightbox: a click on an image shows it large on a dark backdrop, with the gallery's other images a
// button, an arrow key or a swipe away. Without this script, each image opens its file.
(() => {
  'use strict';
  const grids = document.querySelectorAll('[data-l-lightbox]');
  if (grids.length === 0 || typeof HTMLDialogElement !== 'function') {
    return;
  }
  const first = grids[0];
  // The grid ships the icons: previous, next and close.
  const [previousIcon, nextIcon, closeIcon] = first.querySelector('template').content.children;
  const button = (name, label, glyph) => {
    const element = document.createElement('button');
    element.type = 'button';
    element.className = 'l-lightbox__' + name;
    element.setAttribute('aria-label', label);
    element.append(glyph.cloneNode(true));
    return element;
  };
  const dialog = document.createElement('dialog');
  dialog.className = 'l-lightbox';
  const image = document.createElement('img');
  image.className = 'l-lightbox__img';
  const count = document.createElement('p');
  count.className = 'l-lightbox__count';
  const previous = button('previous', first.dataset.lPrevious, previousIcon);
  const next = button('next', first.dataset.lNext, nextIcon);
  const close = button('close', first.dataset.lClose, closeIcon);
  dialog.append(image, count, previous, next, close);
  document.body.append(dialog);

  let links = [];
  let index = 0;
  const show = (at) => {
    index = (at + links.length) % links.length;
    const thumb = links[index].querySelector('img');
    image.src = links[index].href;
    image.alt = thumb ? thumb.alt : '';
    count.textContent = (index + 1) + ' / ' + links.length;
    previous.hidden = links.length < 2;
    next.hidden = links.length < 2;
  };
  previous.addEventListener('click', () => show(index - 1));
  next.addEventListener('click', () => show(index + 1));
  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
      event.preventDefault();
      show(index + (event.key === 'ArrowLeft' ? -1 : 1));
    }
  });
  // A swipe moves to the next or previous image; a tap on the backdrop, not on the image, closes.
  let startX = null;
  let swiped = false;
  dialog.addEventListener('pointerdown', (event) => {
    startX = event.clientX;
  });
  dialog.addEventListener('pointerup', (event) => {
    swiped = startX !== null && Math.abs(event.clientX - startX) > 50;
    if (swiped && links.length > 1) {
      show(index + (event.clientX < startX ? 1 : -1));
    }
    startX = null;
  });
  dialog.addEventListener('click', (event) => {
    if (event.target === dialog && !swiped) {
      dialog.close();
    }
  });
  dialog.addEventListener('close', () => image.removeAttribute('src'));
  grids.forEach((grid) => {
    const own = [...grid.querySelectorAll('a.l-gallery__item')];
    own.forEach((link, at) => link.addEventListener('click', (event) => {
      event.preventDefault();
      links = own;
      show(at);
      dialog.showModal();
    }));
  });
})();
