// Error page: moves between occurrences without a page load, remembers which
// request and environment sections are open, and adds the single-key shortcuts.
// The pane's links, the Show menu's included, stay real links; with
// JavaScript a click fetches the same query from the occurrence action and
// swaps the whole pane, so no part of the previous occurrence is left behind.
//
// window.Hiccup.loadOccurrence(url) loads the occurrence a page URL points
// at. A failed fetch falls back to following the URL.
//
// window.Hiccup.createShortcuts(options) builds a page's single-key
// shortcuts and their help dialog, which the inbox shares. One setting in
// this browser turns them all off.
(function() {
    'use strict';

    var STORAGE_KEY = 'hiccup.shortcuts';
    var SECTIONS_KEY = 'hiccup.sections';
    var HINT_KEY = 'hiccup.shortcutsHint';
    var PANE = '[data-hc-occurrence-pane]';
    // Garnish matches on key code and modifiers, so each shortcut also checks
    // the character it produced. `?` is listed with and without Shift because
    // some input methods report it without. j goes older and k newer, so
    // Shift+J goes to the oldest kept occurrence and Shift+K to the newest.
    var SHORTCUTS = [
        { keyCode: 74, shift: false, key: 'j', run: function() { step('older'); } },
        { keyCode: 75, shift: false, key: 'k', run: function() { step('newer'); } },
        { keyCode: 74, shift: true, key: 'j', run: function() { step('oldest'); } },
        { keyCode: 75, shift: true, key: 'k', run: function() { step('newest'); } },
        { keyCode: 219, shift: false, key: '[', run: function() { stepFrame(-1); } },
        { keyCode: 221, shift: false, key: ']', run: function() { stepFrame(1); } },
        { keyCode: 191, shift: true, key: '?', run: function() { openShortcuts(); } },
        { keyCode: 191, shift: false, key: '?', run: function() { openShortcuts(); } },
    ];

    var loading = null;
    var queued = [];
    var liveRegion = null;
    var dialogs = 0;
    var shortcuts = null;

    function t(message, params) {
        return Craft.t('hiccup', message, params);
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);

        if (className) {
            node.className = className;
        }

        if (text !== undefined && text !== null) {
            node.textContent = text;
        }

        return node;
    }

    function pane() {
        return document.querySelector(PANE);
    }

    // Cleared first so the same words are announced again.
    function announce(text) {
        if (!liveRegion || !text) {
            return;
        }

        liveRegion.textContent = '';
        window.setTimeout(function() {
            liveRegion.textContent = text;
        }, 100);
    }

    // Loading
    // -------------------------------------------------------------------------

    // The URL resolved against this page, or null unless it is http(s) on
    // this origin.
    function sameOrigin(value) {
        var url;

        try {
            url = new URL(value, window.location.href);
        } catch (e) {
            return null;
        }

        if (url.origin !== window.location.origin || (url.protocol !== 'http:' && url.protocol !== 'https:')) {
            return null;
        }

        return url;
    }

    function isThisPage(url) {
        return url.origin === window.location.origin && url.pathname === window.location.pathname;
    }

    function actionUrl(url, errorId) {
        var params = { id: errorId };

        ['occurrence', 'occurrences'].forEach(function(name) {
            var value = url.searchParams.get(name);

            if (value !== null) {
                params[name] = value;
            }
        });

        return Craft.getActionUrl('hiccup/errors/occurrence', params);
    }

    function syncCopyForAi(root) {
        var button = document.querySelector('[data-hc-copy-ai]');

        if (button && button.hasAttribute('data-occurrence-id')) {
            button.setAttribute('data-occurrence-id', root.getAttribute('data-occurrence-id') || '');
        }
    }

    function loadOccurrence(pageUrl, options) {
        var url = sameOrigin(pageUrl);
        var root = pane();
        var focus = (options && options.focus) || 'heading';

        if (!(options && options.queued)) {
            queued = [];
        }

        if (!url) {
            return Promise.resolve();
        }

        if (!root || !window.fetch || !window.AbortController) {
            window.location.href = url.href;

            return Promise.resolve();
        }

        if (loading) {
            loading.abort();
        }

        var controller = new AbortController();
        loading = controller;
        root.setAttribute('aria-busy', 'true');

        return fetch(actionUrl(url, root.getAttribute('data-error-id')), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: controller.signal,
        })
            .then(function(response) {
                return response.json().then(function(data) {
                    if (!response.ok || !data || data.success !== true || typeof data.html !== 'string') {
                        throw new Error('The occurrence could not be loaded.');
                    }

                    return data;
                });
            })
            .then(function(data) {
                if (loading !== controller) {
                    return;
                }

                var template = document.createElement('template');
                template.innerHTML = data.html.trim();
                var next = template.content.querySelector(PANE);

                if (!next) {
                    throw new Error('The response has no occurrence pane.');
                }

                loading = null;

                // The outgoing pane and its menus go first: both panes carry the same server-rendered IDs.
                closeMenus(pane());
                pane().replaceWith(next);
                initMenus(next);
                setUpSections(next);
                showHint(next);
                window.Hiccup.initTrace(next);
                syncCopyForAi(next);

                var newUrl = typeof data.url === 'string' ? sameOrigin(data.url) : null;

                if (newUrl) {
                    window.history.replaceState(window.history.state, '', newUrl.href);
                    syncFilterRows(newUrl);
                }

                // Moving focus to the heading reads the new position out. A
                // Show choice puts focus back on the Show button, as a menu
                // does, so the result is announced instead.
                var show = focus === 'show' ? next.querySelector('#hc-occurrence-show') : null;

                if (show) {
                    show.focus();
                    announce(data.announce);
                } else {
                    next.querySelector('#hc-occurrence-heading').focus();
                }

                if (queued.length) {
                    step(queued.shift(), true);
                }
            })
            .catch(function(error) {
                if (error && error.name === 'AbortError') {
                    return;
                }

                if (loading === controller) {
                    loading = null;
                }

                queued = [];
                var current = pane();

                if (current) {
                    current.removeAttribute('aria-busy');
                }

                window.location.href = url.href;
            });
    }

    function onClick(event) {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        var link = event.target.closest('a[href]');

        if (!link || (link.target && link.target !== '_self')) {
            return;
        }

        var url = sameOrigin(link.href);
        var inPane = link.closest(PANE) && link.hasAttribute('data-hc-occurrence-nav');

        if (!url || !isThisPage(url) || (!inPane && url.hash !== '#hc-occurrence')) {
            return;
        }

        event.preventDefault();

        // Garnish moves a disclosure menu to the end of the body, so a Show
        // choice is found by its menu rather than inside the pane.
        if (link.hasAttribute('data-hc-occurrence-show') && link.closest('.menu--disclosure')) {
            loadOccurrence(url.href, { focus: 'show' });

            return;
        }

        loadOccurrence(url.href);
    }

    // Menus
    // -------------------------------------------------------------------------

    // Each open menu sits on Garnish's layer stack, which would keep the
    // shortcuts off once its pane is gone, and its container sits in the body
    // under the ID the incoming pane's menu uses. So each is closed, destroyed
    // and removed before the swap.
    function closeMenus(root) {
        if (!root || !window.jQuery) {
            return;
        }

        Array.prototype.forEach.call(root.querySelectorAll('[data-disclosure-trigger]'), function(trigger) {
            var menu = jQuery(trigger).data('disclosureMenu');

            if (!menu) {
                return;
            }

            menu.hide();
            var container = menu.$container;
            menu.destroy();

            if (container) {
                container.remove();
            }
        });
    }

    function initMenus(root) {
        if (window.jQuery && jQuery.fn.disclosureMenu) {
            jQuery(root).find('[data-disclosure-trigger]').disclosureMenu();
        }
    }

    // Sections
    // -------------------------------------------------------------------------

    function storedSections() {
        try {
            var stored = JSON.parse(window.localStorage.getItem(SECTIONS_KEY) || '{}');

            return stored && typeof stored === 'object' ? stored : {};
        } catch (e) {
            return {};
        }
    }

    function storeSection(id, open) {
        var stored = storedSections();
        stored[id] = open;

        try {
            window.localStorage.setItem(SECTIONS_KEY, JSON.stringify(stored));
        } catch (e) {
            // The section still opens; it just isn't remembered in this browser.
        }
    }

    function markSection(section, open) {
        section.setAttribute('data-hc-section-set', open ? 'open' : 'closed');
    }

    // A section opened or closed from here is marked with the state it was
    // set to, and its toggle event, which fires later, is not remembered.
    // A toggle by the person always lands on the other state from the mark,
    // so only that is stored.
    function setSection(section, open) {
        if (section.open === open) {
            return;
        }

        markSection(section, open);
        section.open = open;
    }

    // Each section is a native disclosure, open or closed as the page sets it,
    // so it works without the script. Here each one opens as this browser
    // last left it. A section rendered open fires a toggle event of its own
    // once it is in the page, so each starts marked with its rendered state.
    function setUpSections(root) {
        var stored = storedSections();

        Array.prototype.forEach.call(root.querySelectorAll('details[data-hc-section]'), function(section) {
            markSection(section, section.open);

            if (typeof stored[section.id] === 'boolean') {
                setSection(section, stored[section.id]);
            }

            section.addEventListener('toggle', function() {
                var state = section.open ? 'open' : 'closed';
                var set = section.getAttribute('data-hc-section-set');
                section.removeAttribute('data-hc-section-set');

                if (set !== state) {
                    storeSection(section.id, section.open);
                }
            });
        });
    }

    // A malformed escape in the hash names no section.
    function currentHash() {
        try {
            return window.location.hash ? decodeURIComponent(window.location.hash.slice(1)) : null;
        } catch (e) {
            return null;
        }
    }

    // A link to a section, or to anything in one, opens it for this visit
    // without changing what is remembered, and brings it into view: the
    // control panel takes the hash off the address, so the browser doesn't.
    function openHashTarget(id) {
        var target = id ? document.getElementById(id) : null;
        var section = target ? target.closest('details[data-hc-section]') : null;

        if (!section) {
            return;
        }

        setSection(section, true);
        target.scrollIntoView({ block: 'nearest' });
    }

    function hintSeen() {
        try {
            return window.localStorage.getItem(HINT_KEY) === 'seen';
        } catch (e) {
            return true;
        }
    }

    // Dismissing the tip, or opening the shortcuts it points to, puts it away
    // for good in this browser.
    function dismissHint() {
        var hint = document.querySelector('[data-hc-shortcuts-hint]');

        try {
            window.localStorage.setItem(HINT_KEY, 'seen');
        } catch (e) {
            // It is put away for this page only.
        }

        if (hint) {
            hint.hidden = true;
        }
    }

    // The tip shows until it is dismissed, and only while the shortcuts are
    // on. Its dismiss button goes with it, so focus moves to the pane heading.
    function showHint(root) {
        var hint = root.querySelector('[data-hc-shortcuts-hint]');

        if (!hint || !shortcuts || !shortcuts.enabled() || hintSeen()) {
            return;
        }

        hint.hidden = false;

        var dismiss = hint.querySelector('[data-hc-shortcuts-hint-dismiss]');

        if (dismiss) {
            dismiss.addEventListener('click', function() {
                var heading = root.querySelector('#hc-occurrence-heading');

                dismissHint();

                if (heading) {
                    heading.focus();
                }
            });
        }
    }

    function openShortcuts() {
        dismissHint();
        shortcuts.openDialog(document.activeElement);
    }

    // Where and who
    // -------------------------------------------------------------------------

    // The Where and who rows sit outside the pane, so a swap leaves them as
    // they were. The row whose filter the new pane is on gets the mark, and its
    // link goes to the unfiltered pane so that choosing it again clears the
    // filter; every other row links to its own filter. The folded rows are
    // then folded again, so the marked row stays in view and the one that
    // lost the mark folds away.
    function syncFilterRows(url) {
        var filter = url.searchParams.get('occurrences') || 'all';

        Array.prototype.forEach.call(document.querySelectorAll('a[data-hc-filter-value]'), function(link) {
            var on = link.getAttribute('data-hc-filter-value') === filter;
            var row = link.closest('[data-hc-filter-row]') || link;
            var section = link.closest('[data-hc-clear-href]');
            var href = on && section ? section.getAttribute('data-hc-clear-href') : link.getAttribute('data-hc-filter-href');

            if (href) {
                link.setAttribute('href', href);
            }

            if (on) {
                link.setAttribute('aria-current', 'true');
            } else {
                link.removeAttribute('aria-current');
            }

            row.classList.toggle('hc-filtering', on);
            Array.prototype.forEach.call(row.querySelectorAll('[data-hc-filtering]'), function(tag) {
                tag.hidden = !on;
            });
        });

        if (window.Hiccup.refoldRows) {
            window.Hiccup.refoldRows();
        }
    }

    // Shortcuts
    // -------------------------------------------------------------------------

    // A step pressed while another is loading waits for it, so each press
    // moves one occurrence on from where the last one lands.
    function step(direction, fromQueue) {
        if (loading && !fromQueue) {
            queued.push(direction);

            return;
        }

        var href = target(pane(), direction);

        if (href) {
            loadOccurrence(href, { queued: true });
        } else {
            queued = [];
        }
    }

    // The URL a step goes to, or null at that end. Newer and older come from
    // the pane's buttons. The newest and oldest have no button, so the pane
    // carries their URLs, leaving one out when it already shows that end.
    function target(root, direction) {
        if (!root) {
            return null;
        }

        if (direction === 'newest' || direction === 'oldest') {
            var end = root.getAttribute('data-hc-occurrence-' + direction);

            return end ? new URL(end, window.location.href).href : null;
        }

        var link = root.querySelector('a[href][data-hc-occurrence-nav="' + direction + '"]');

        return link ? link.href : null;
    }

    // Moves among the frames the list shows, as the arrow keys do.
    function stepFrame(delta) {
        var root = pane();

        if (!root) {
            return;
        }

        var options = Array.prototype.filter.call(root.querySelectorAll('.hc-trace-frames [role="option"]'), function(option) {
            return !option.parentNode.hidden;
        });

        if (!options.length) {
            return;
        }

        var position = options.findIndex(function(option) {
            return option.getAttribute('aria-selected') === 'true';
        });
        var target = position === -1 ? options[0] : options[Math.max(0, Math.min(options.length - 1, position + delta))];

        target.click();
    }

    function enabled() {
        try {
            return window.localStorage.getItem(STORAGE_KEY) !== 'off';
        } catch (e) {
            return true;
        }
    }

    // Text fields, plus the widgets that take typed characters: ARIA text
    // boxes and comboboxes, and Garnish select menu buttons, which search
    // their options as you type. Checkboxes, radios and buttons take no text.
    var TYPING = 'input:not([type="checkbox"], [type="radio"], [type="button"], [type="submit"], [type="reset"]), '
        + 'select, textarea, [role="textbox"], [role="combobox"], [role="searchbox"], [aria-haspopup="listbox"], .menubtn';

    function isTyping(node) {
        return !!node && (node.isContentEditable || (node.matches && node.matches(TYPING)));
    }

    // Garnish compares Ctrl on Windows and Cmd on macOS only, so the other
    // modifier is checked here. A held key fires once. Shortcuts that share a
    // key code, such as `/` and `?`, are told apart by the character typed,
    // lower-cased so Caps Lock and Shift+J (which produces J) both match.
    function runShortcut(list, garnishEvent) {
        var event = garnishEvent.originalEvent || garnishEvent;
        var key = (event.key || '').toLowerCase();

        if (event.ctrlKey || event.metaKey || event.altKey || event.repeat) {
            return;
        }

        list.some(function(shortcut) {
            if (key !== shortcut.key) {
                return false;
            }

            shortcut.run(event);

            return true;
        });
    }

    // Builds a page's shortcuts. `options.shortcuts` lists each one's key
    // code, Shift, the character it types and what it runs; `options.rows`
    // lists the keys and wording for the help dialog; `options.active()` says
    // whether the page has what the shortcuts act on.
    //
    // Garnish cancels the key press before it calls a shortcut, so the
    // shortcuts are taken off the base layer while focus is in a field that
    // takes typing. Menus, HUDs and modals add their own layer, which keeps
    // them out of reach there too.
    function createShortcuts(options) {
        var registered = false;
        var combos = {};

        options.shortcuts.forEach(function(shortcut) {
            var id = shortcut.keyCode + (shortcut.shift ? '+shift' : '');

            combos[id] = combos[id] || { keyCode: shortcut.keyCode, shift: shortcut.shift, list: [] };
            combos[id].list.push(shortcut);
        });

        function sync() {
            var want = enabled() && options.active() && !isTyping(document.activeElement);

            if (want === registered || !window.Garnish || !Garnish.uiLayerManager) {
                return;
            }

            Object.keys(combos).forEach(function(id) {
                var combo = { keyCode: combos[id].keyCode, shift: combos[id].shift };

                if (want) {
                    Garnish.uiLayerManager.registerShortcut(combo, function(event) {
                        runShortcut(combos[id].list, event);
                    }, 0);
                } else {
                    Garnish.uiLayerManager.unregisterShortcut(combo, 0);
                }
            });

            registered = want;

            if (options.onChange) {
                options.onChange(want);
            }
        }

        function start() {
            document.addEventListener('focusin', sync);
            document.addEventListener('focusout', function() {
                window.setTimeout(sync, 0);
            });
            sync();
        }

        return {
            enabled: enabled,
            sync: sync,
            start: start,
            openDialog: function(trigger) {
                openDialog(trigger, options.rows, sync);
            },
        };
    }

    // Dialog
    // -------------------------------------------------------------------------

    function openDialog(trigger, rows, sync) {
        var prefix = 'hc-shortcuts-' + ++dialogs + '-';
        var container = el('div', 'modal fitted hc-shortcuts-modal');
        container.setAttribute('aria-labelledby', prefix + 'heading');

        var header = el('div', 'header');
        var heading = el('h1', null, t('Keyboard shortcuts'));
        heading.id = prefix + 'heading';
        header.appendChild(heading);

        var body = el('div', 'body');
        var list = el('dl', 'hc-shortcuts-list');
        rows.forEach(function(row) {
            var term = el('dt');
            row[0].forEach(function(key, index) {
                if (index > 0) {
                    term.appendChild(document.createTextNode(' + '));
                }

                term.appendChild(el('kbd', null, key));
            });
            list.appendChild(term);
            list.appendChild(el('dd', null, row[1]));
        });
        body.appendChild(list);

        var field = Craft.ui.createLightswitchField({
            id: prefix + 'enabled',
            label: t('Single-key shortcuts'),
            instructions: t('Turn these off if they get in the way of a screen reader or speech input. The setting is kept in this browser.'),
            on: enabled(),
            onChange: function() {
                var on = field.querySelector('.lightswitch').getAttribute('aria-checked') === 'true';

                try {
                    if (on) {
                        window.localStorage.removeItem(STORAGE_KEY);
                    } else {
                        window.localStorage.setItem(STORAGE_KEY, 'off');
                    }
                } catch (e) {
                    Craft.cp.displayError(t('This browser would not keep the setting.'));

                    return;
                }

                sync();
                Craft.cp.displayNotice(on ? t('Single-key shortcuts are on.') : t('Single-key shortcuts are off.'));
            },
        })[0];
        body.appendChild(field);

        var footer = el('div', 'footer');
        var buttons = el('div', 'buttons right');
        var close = el('button', 'btn', t('Close'));
        close.type = 'button';
        buttons.appendChild(close);
        footer.appendChild(buttons);

        container.appendChild(header);
        container.appendChild(body);
        container.appendChild(footer);

        var returnTo = trigger && trigger !== document.body ? trigger : null;

        // Garnish reads a function at hide time. Focus goes back to the element it came from,
        // or, when that was the page itself or has since been swapped out, to the content
        // container, Craft's own skip-link target.
        var modal = new Garnish.Modal(container, {
            triggerElement: function() {
                return returnTo && returnTo.isConnected ? returnTo : document.getElementById('content-container') || document.body;
            },
            onFadeOut: function() {
                modal.destroy();
                sync();
            },
        });

        close.addEventListener('click', function() {
            modal.hide();
        });
    }

    // Set-up
    // -------------------------------------------------------------------------

    window.Hiccup = window.Hiccup || {};
    window.Hiccup.loadOccurrence = function(url) {
        return loadOccurrence(url);
    };
    window.Hiccup.createShortcuts = createShortcuts;

    function init() {
        var root = pane();

        if (!root) {
            return;
        }

        liveRegion = el('div', 'visually-hidden');
        liveRegion.setAttribute('role', 'status');
        liveRegion.setAttribute('aria-live', 'polite');
        root.parentNode.insertBefore(liveRegion, root);

        shortcuts = createShortcuts({
            shortcuts: SHORTCUTS,
            rows: [
                [['j'], t('Older occurrence')],
                [['k'], t('Newer occurrence')],
                [['Shift', 'J'], t('Oldest occurrence')],
                [['Shift', 'K'], t('Newest occurrence')],
                [['['], t('Previous stack frame')],
                [[']'], t('Next stack frame')],
                [['?'], t('Show these shortcuts')],
            ],
            active: function() {
                return pane() !== null;
            },
        });

        setUpSections(root);
        // The control panel layout takes the hash off the address before the
        // page loads, keeping it in LOCATION_HASH.
        openHashTarget(window.LOCATION_HASH || currentHash());
        showHint(root);
        document.addEventListener('click', onClick);
        window.addEventListener('hashchange', function() {
            openHashTarget(currentHash());
        });
        shortcuts.start();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
