// Folds the primary menu behind its button on phones. Without this script the menu stays open.
(function () {
    var header = document.querySelector('.site-header');
    var button = header && header.querySelector('.site-header__toggle');
    if (!button) return;
    function set(open) {
        header.classList.toggle('is-open', open);
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    header.classList.add('site-header--fold');
    button.hidden = false;
    button.addEventListener('click', function () { set(button.getAttribute('aria-expanded') !== 'true'); });
    header.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && button.getAttribute('aria-expanded') === 'true') { set(false); button.focus(); }
    });
}());
