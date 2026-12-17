// A YouTube video loads only when the visitor plays it: until then the page shows its poster and asks YouTube for
// nothing. Without this script, the play button opens the video on YouTube.
(() => {
  'use strict';
  document.addEventListener('click', (event) => {
    const play = event.target.closest('[data-l-video]');
    if (!play) {
      return;
    }
    event.preventDefault();
    const player = document.createElement('iframe');
    player.className = 'l-video__player';
    player.src = play.dataset.lVideo;
    player.title = 'YouTube';
    player.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
    player.allowFullscreen = true;
    play.parentElement.replaceChildren(player);
  });
})();
