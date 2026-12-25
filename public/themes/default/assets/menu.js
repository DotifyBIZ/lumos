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
// Escape hides a submenu that hover or focus opened, until the pointer and focus leave its item (WCAG 1.4.13).
(function () {
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        document.querySelectorAll('.menu--primary .menu__item:hover, .menu--primary .menu__item:focus-within').forEach(function (item) {
            var list = item.querySelector('.menu__list');
            if (!list) return;
            if (list.contains(document.activeElement)) item.querySelector('.menu__link').focus();
            item.classList.add('is-closed');
        });
    });
    function reopen() {
        document.querySelectorAll('.menu__item.is-closed').forEach(function (item) {
            if (!item.matches(':hover, :focus-within')) item.classList.remove('is-closed');
        });
    }
    document.addEventListener('mouseover', reopen);
    document.addEventListener('focusin', reopen);
}());
// A submenu that would run past the right edge of the window opens leftwards instead.
(function () {
    function fit(e) {
        var item = e.target.closest && e.target.closest('.menu--primary .menu__item');
        var list = item && item.querySelector(':scope > .menu__list');
        if (!list) return;
        item.classList.remove('menu__item--flip');
        if (list.getBoundingClientRect().right > document.documentElement.clientWidth) item.classList.add('menu__item--flip');
    }
    document.addEventListener('mouseover', fit);
    document.addEventListener('focusin', fit);
}());
