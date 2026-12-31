/* Seletor de idioma PT (padrão) / EN / FR usando o Google Tradutor.
   O Google só é carregado quando o visitante escolhe outro idioma além do português. */
(function () {
    'use strict';
    var LANGS = ['pt', 'en', 'fr', 'ln', 'kg'];

    function currentLang() {
        var match = document.cookie.match(/(?:^|;\s*)googtrans=\/pt\/(en|fr|ln|kg)/);
        return match ? match[1] : 'pt';
    }

    function writeCookie(value, expires) {
        var host = location.hostname;
        var base = 'googtrans=' + value + ';path=/' + (expires ? ';expires=Thu, 01 Jan 1970 00:00:00 GMT' : '');
        document.cookie = base;
        document.cookie = base + ';domain=' + host;
        document.cookie = base + ';domain=.' + host;
    }

    function setLang(lang) {
        if (LANGS.indexOf(lang) === -1) { return; }
        if (lang === 'pt') {
            writeCookie('', true);
        } else {
            writeCookie('/pt/' + lang, false);
        }
        location.reload();
    }

    function markActive(lang) {
        document.documentElement.setAttribute('data-lang', lang);
        document.querySelectorAll('.lang-list button').forEach(function (button) {
            var active = button.getAttribute('data-lang') === lang;
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    }

    window.googleTranslateElementInit = function () {
        new google.translate.TranslateElement({
            pageLanguage: 'pt',
            includedLanguages: 'pt,en,fr,ln,kg',
            autoDisplay: false
        }, 'google_translate_element');
    };

    document.addEventListener('DOMContentLoaded', function () {
        var lang = currentLang();
        markActive(lang);
        document.querySelectorAll('.lang-list button').forEach(function (button) {
            button.addEventListener('click', function () { setLang(button.getAttribute('data-lang')); });
        });
        var switcher = document.querySelector('.lang-switcher');
        var toggle = document.querySelector('.lang-toggle');
        if (switcher && window.matchMedia) {
            // Celular: o seletor sobe para o cabeçalho; desktop: fica flutuante na lateral
            var mobile = window.matchMedia('(max-width: 760px)');
            var place = function () {
                var host = document.querySelector('.header-actions, .header-right');
                if (mobile.matches && host) {
                    host.insertBefore(switcher, host.querySelector('.cart-button') || host.firstChild);
                } else if (switcher.parentNode !== document.body) {
                    document.body.appendChild(switcher);
                }
                switcher.classList.remove('is-open');
            };
            place();
            if (mobile.addEventListener) { mobile.addEventListener('change', place); }
        }
        if (switcher && toggle) {
            toggle.addEventListener('click', function (event) {
                event.stopPropagation();
                var open = switcher.classList.toggle('is-open');
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
            document.addEventListener('click', function (event) {
                if (!switcher.contains(event.target)) {
                    switcher.classList.remove('is-open');
                    toggle.setAttribute('aria-expanded', 'false');
                }
            });
        }
        if (lang !== 'pt') {
            var script = document.createElement('script');
            script.src = 'https://translate.google.com/translate_a/element.js?cb=googleTranslateElementInit';
            script.async = true;
            document.head.appendChild(script);
        }
    });
})();
