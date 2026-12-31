/* Seletor de idioma PT (padrão) / EN / FR / LN / KG usando o Google Tradutor.
   - O Google só é carregado quando o visitante escolhe outro idioma além do português.
   - Marca, preços e códigos são protegidos para não serem alterados pela tradução.
   - Se a tradução não funcionar (script bloqueado, sem internet, demora), volta ao português. */
(function () {
    'use strict';
    var LANGS = ['pt', 'en', 'fr', 'ln', 'kg'];
    var TIMEOUT_MS = 25000;

    /* ---------- idioma / cookie ---------- */
    function currentLang() {
        var match = document.cookie.match(/(?:^|;\s*)googtrans=\/pt\/(en|fr|ln|kg)/);
        return match ? match[1] : 'pt';
    }

    // O Google grava o cookie também no domínio raiz; precisamos limpar/gravar todas as variantes
    function cookieDomains() {
        var host = location.hostname;
        var list = [null];
        if (/^\d+(\.\d+){3}$/.test(host) || host.indexOf('.') === -1) { return list; }
        var parts = host.split('.');
        for (var i = 0; i < parts.length - 1; i++) {
            var suffix = parts.slice(i).join('.');
            list.push(suffix, '.' + suffix);
        }
        return list;
    }

    function writeCookie(value, expires) {
        var base = 'googtrans=' + value + ';path=/' + (expires ? ';expires=Thu, 01 Jan 1970 00:00:00 GMT' : '');
        cookieDomains().forEach(function (domain) {
            document.cookie = base + (domain ? ';domain=' + domain : '');
        });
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

    /* ---------- proteção do que NÃO deve ser traduzido ---------- */
    var PROTECT_SELECTOR = '.avatar-stack, .mini-cylinder, .gas-cylinder, [data-no-translate]';
    var PROTECT_TEXT = /\s?(?:GÁS\s+FACIL|Kz\s*[\d.\s\u00a0\u202f]*\d,\d{2}|\b[0-9a-f]{32}\b)[.,;:!?]?\s?/g;
    var SKIP_TAGS = { SCRIPT: 1, STYLE: 1, TEXTAREA: 1, INPUT: 1, SELECT: 1, NOSCRIPT: 1 };

    function isProtected(node) {
        var el = node.nodeType === 1 ? node : node.parentElement;
        return !el || !!el.closest('[translate="no"], .notranslate');
    }

    function protectTextNode(textNode) {
        var parent = textNode.parentNode;
        if (!parent || SKIP_TAGS[parent.nodeName] || isProtected(textNode)) { return; }
        var text = textNode.nodeValue;
        PROTECT_TEXT.lastIndex = 0;
        if (!PROTECT_TEXT.test(text)) { return; }
        PROTECT_TEXT.lastIndex = 0;
        var fragment = document.createDocumentFragment();
        var last = 0;
        var m;
        while ((m = PROTECT_TEXT.exec(text)) !== null) {
            if (m.index > last) { fragment.appendChild(document.createTextNode(text.slice(last, m.index))); }
            var span = document.createElement('span');
            span.setAttribute('translate', 'no');
            span.className = 'notranslate';
            span.textContent = m[0];
            fragment.appendChild(span);
            last = m.index + m[0].length;
        }
        if (last < text.length) { fragment.appendChild(document.createTextNode(text.slice(last))); }
        parent.replaceChild(fragment, textNode);
    }

    function protect(root) {
        if (!root) { return; }
        if (root.nodeType === 3) { protectTextNode(root); return; }
        if (root.nodeType !== 1 || SKIP_TAGS[root.nodeName]) { return; }
        if (root.matches && root.matches(PROTECT_SELECTOR)) { root.setAttribute('translate', 'no'); }
        root.querySelectorAll(PROTECT_SELECTOR).forEach(function (el) { el.setAttribute('translate', 'no'); });
        // Elementos cujo texto completo é a marca (ex.: "GÁS<br>FACIL" ou "GÁS <span>FACIL</span>")
        root.querySelectorAll('span, i, b, strong, div, p, a, h1, h2, h3, small').forEach(function (el) {
            if (el.children.length < 4 && el.textContent.replace(/\s+/g, ' ').trim() === 'GÁS FACIL') {
                el.setAttribute('translate', 'no');
            }
        });
        var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, null);
        var nodes = [];
        while (walker.nextNode()) { nodes.push(walker.currentNode); }
        nodes.forEach(protectTextNode);
    }

    function watchDynamicContent() {
        if (!window.MutationObserver) { return; }
        var queue = [];
        var scheduled = false;
        function flush() {
            scheduled = false;
            var items = queue.splice(0);
            items.forEach(function (node) { if (node.isConnected) { protect(node); } });
        }
        new MutationObserver(function (mutations) {
            mutations.forEach(function (mutation) {
                mutation.addedNodes.forEach(function (node) {
                    if (node.nodeType === 1 || node.nodeType === 3) { queue.push(node); }
                });
            });
            if (queue.length && !scheduled) {
                scheduled = true;
                // Executa antes da tradução do Google (microtarefa), para o texto já chegar protegido
                Promise.resolve().then(flush);
            }
        }).observe(document.body, { childList: true, subtree: true });
    }

    /* ---------- fallback: se não traduzir, volta ao português ---------- */
    var fellBack = false;
    function setLoading(on) {
        var switcher = document.querySelector('.lang-switcher');
        if (switcher) { switcher.classList.toggle('is-loading', on); }
    }

    function showNotice(message) {
        var box = document.createElement('div');
        box.className = 'lang-notice';
        box.setAttribute('role', 'status');
        box.setAttribute('translate', 'no');
        box.textContent = message;
        document.body.appendChild(box);
        setTimeout(function () { box.classList.add('is-hidden'); }, 6000);
        setTimeout(function () { box.remove(); }, 6600);
    }

    function fallBackToPortuguese(reason) {
        if (fellBack) { return; }
        fellBack = true;
        setLoading(false);
        writeCookie('', true);
        markActive('pt');
        showNotice('A tradução está indisponível neste momento. Mantivemos o português; tente novamente em instantes.');
        if (window.console && console.warn) { console.warn('Tradução indisponível (' + reason + '); mantendo o português.'); }
    }

    function isTranslated() {
        var cls = document.documentElement.className;
        return /\btranslated-(ltr|rtl)\b/.test(cls);
    }

    function startTranslation(lang) {
        window.googleTranslateElementInit = function () {
            try {
                new google.translate.TranslateElement({
                    pageLanguage: 'pt',
                    includedLanguages: 'pt,en,fr,ln,kg',
                    autoDisplay: false
                }, 'google_translate_element');
            } catch (error) {
                fallBackToPortuguese('erro ao iniciar');
            }
        };
        var script = document.createElement('script');
        script.src = 'https://translate.google.com/translate_a/element.js?cb=googleTranslateElementInit';
        script.async = true;
        script.onerror = function () { fallBackToPortuguese('script bloqueado ou sem internet'); };
        document.head.appendChild(script);

        setLoading(true);
        var waited = 0;
        var timer = setInterval(function () {
            waited += 500;
            if (isTranslated()) {
                clearInterval(timer);
                setLoading(false);
                markActive(lang);
            } else if (waited >= TIMEOUT_MS) {
                clearInterval(timer);
                fallBackToPortuguese('sem resposta em ' + (TIMEOUT_MS / 1000) + 's');
            }
        }, 500);
    }

    /* ---------- inicialização ---------- */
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
            // O seletor não deve ser traduzido nem alterado
            if (switcher) { switcher.setAttribute('translate', 'no'); }
            protect(document.body);
            watchDynamicContent();
            startTranslation(lang);
        }
    });
})();
