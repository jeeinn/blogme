(function () {
    'use strict';
    var KEY = 'blogme.admin.colorScheme';
    var ALLOWED = ['auto', 'light', 'dark'];
    var buttons = document.querySelectorAll('[data-scheme]');
    var media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

    function readMode() {
        try {
            var value = localStorage.getItem(KEY);
            return ALLOWED.indexOf(value) !== -1 ? value : 'auto';
        } catch (e) {
            return 'auto';
        }
    }

    function writeMode(mode) {
        try { localStorage.setItem(KEY, mode); } catch (e) { /* 存储不可用时静默降级 */ }
    }

    function resolve(mode) {
        if (mode === 'dark') return 'dark';
        if (mode === 'light') return 'light';
        return (media && media.matches) ? 'dark' : 'light';
    }

    function apply(mode) {
        var resolved = resolve(mode);
        var root = document.documentElement;
        root.classList.remove('is-dark', 'is-light');
        root.classList.add(resolved === 'dark' ? 'is-dark' : 'is-light');
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].setAttribute('aria-pressed', buttons[i].getAttribute('data-scheme') === mode ? 'true' : 'false');
        }
    }

    for (var i = 0; i < buttons.length; i++) {
        buttons[i].addEventListener('click', function () {
            var mode = this.getAttribute('data-scheme');
            writeMode(mode);
            apply(mode);
        });
    }

    if (media && media.addEventListener) {
        media.addEventListener('change', function () {
            if (readMode() === 'auto') apply('auto');
        });
    }

    apply(readMode());
})();
