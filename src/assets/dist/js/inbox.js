// Inbox: the filter panel, the band that holds the quick filters and the bulk
// bar, the single-key shortcuts, and the way back from an error to the inbox
// as it was left.
//
// Without JavaScript the panel sits under the search field with an Apply
// button, and the bulk bar shows under the quick filters. With it, the panel
// opens in a HUD from the Filters button, the way Craft's element index opens
// its filters, and closing the HUD reloads the inbox when the filters changed,
// so links, tabs and bulk actions carry the same parameters as before.
// Applying on close rather than on each change lets a keyboard user arrow
// through a select, which fires a change at every step on Windows. The
// controls in the panel name the toolbar form in their form attribute, so they
// still belong to it once the HUD has moved them to the end of the body.
//
// Opening an error keeps the inbox URL, scroll position and row in this tab's
// session storage. That error's page then points its inbox and status
// breadcrumbs and its Back to the inbox link at that URL, and the inbox puts
// the scroll and focus back. Resolving or snoozing a row from the keyboard
// keeps the same, so the reloaded inbox puts focus on the row now in that
// place. Without session storage the links lead to the plain inbox.
//
// Typing in the search fetches the inbox for the new text and swaps in its
// results region, so focus and the caret stay in the field. The handlers that
// work on rows find them when they run, or are set up again after a swap.
(function() {
    'use strict';

    var RETURN_KEY = 'hiccup.return';
    var RETURNING_KEY = 'hiccup.returning';
    var SEARCH_DELAY = 350;
    var SEARCH_MIN_LENGTH = 2;
    var SWAPPED_MENUS = ['hc-bulk-snooze-menu', 'hc-row-snooze-menu'];

    function t(message, params) {
        return Craft.t('hiccup', message, params);
    }

    function showScriptOnlyControls(garnish) {
        document.querySelectorAll('[data-hc-js-only]').forEach(function(node) {
            if (garnish || !node.closest('#hc-filters')) {
                node.classList.remove('hidden');
            }
        });
    }

    function serialize(form) {
        return new URLSearchParams(new FormData(form)).toString();
    }

    // Filters
    // -------------------------------------------------------------------------

    function initFilters(filters, garnish) {
        var button = filters.querySelector('[data-hc-filters-button]');
        var panel = filters.querySelector('[data-hc-filter-panel]');
        var sortInput = filters.querySelector('[data-hc-sort-input]');
        var sortSelect = filters.querySelector('[data-hc-sort-fallback] select');
        var hint = filters.querySelector('[data-hc-filter-hint]');

        // The Sort menu needs Garnish. With it, the toolbar's hidden sort input
        // carries the order; without it, the panel's sort select does, as it
        // does without JavaScript. Only one of the two is ever enabled, so the
        // order is sent once.
        if (sortInput) {
            sortInput.disabled = !garnish;
        }

        if (sortSelect) {
            sortSelect.disabled = garnish;
        }

        if (!panel) {
            return;
        }

        // Without Garnish there is no HUD, so the panel stays in the toolbar
        // with its Apply button and its sort select.
        if (!button || !garnish) {
            panel.classList.add('hc-filter-panel--inline');
            panel.classList.toggle('hc-filter-panel--sort', !garnish);
            return;
        }

        if (hint) {
            panel.setAttribute('aria-describedby', hint.id);
        }

        // Taken as the HUD opens, once the panel has moved into it: the HUD's own
        // form then holds the checkbox's hidden companion input, which no longer
        // counts towards the toolbar form.
        var serialized = null;
        var hud = new Garnish.HUD(window.jQuery(button), window.jQuery(panel), {
            hudClass: 'hud hc-filter-hud',
            showOnInit: false,
            onShow: function() {
                var first = panel.querySelector('select:enabled, input:enabled:not([type="hidden"])');

                serialized = serialize(filters);

                if (first) {
                    first.focus();
                }
            },
            onHide: function() {
                if (serialize(filters) !== serialized) {
                    filters.submit();
                }
            },
        });

        button.addEventListener('click', function() {
            hud.show();
        });
    }

    // Bulk bar
    // -------------------------------------------------------------------------

    function initBulk(form, bar, band) {
        var boxes = Array.prototype.slice.call(form.querySelectorAll('.hc-select'));
        var pageBox = document.getElementById('hc-select-page');
        var matching = document.getElementById('hc-select-matching');
        var capNote = document.getElementById('hc-cap-note');
        var allInput = document.getElementById('hc-bulk-all');
        var countLabel = document.getElementById('hc-bulk-count');
        var status = form.querySelector('[data-hc-bulk-status]');
        var clear = bar.querySelector('[data-hc-bulk-clear]');
        var selectedLabel = bar.getAttribute('data-hc-selected-label');
        var matchingLabel = bar.getAttribute('data-hc-matching-label');
        var clearedLabel = bar.getAttribute('data-hc-cleared-label');
        var shown = false;

        // Clear selection starts off in the markup, holding its place in the
        // bar so it wraps the same at first paint as after this runs, and shows
        // whenever the bar does.
        if (clear) {
            clear.classList.remove('hc-bulk-off');
        }

        function setMatching(on) {
            allInput.disabled = !on;
            allInput.value = on ? '1' : '';

            if (matching) {
                matching.setAttribute('aria-pressed', on ? 'true' : 'false');
            }

            if (capNote) {
                capNote.classList.toggle('hc-bulk-off', !on);
            }
        }

        function announce(text) {
            if (status && status.textContent !== text) {
                status.textContent = text;
            }
        }

        function refresh() {
            var checked = boxes.filter(function(box) { return box.checked; }).length;
            var everyOnPage = checked === boxes.length && boxes.length > 0;

            if (!everyOnPage) {
                setMatching(false);
            }

            if (pageBox) {
                pageBox.checked = everyOnPage;
                pageBox.indeterminate = checked > 0 && !everyOnPage;
            }

            if (matching) {
                matching.classList.toggle('hc-bulk-off', !everyOnPage);
            }

            band.classList.toggle('hc-band--selecting', checked > 0);
            countLabel.textContent = checked === 0 ? '' : (allInput.disabled ? selectedLabel.replace('__COUNT__', checked) : matchingLabel);

            if (checked > 0) {
                announce(countLabel.textContent);
            } else if (shown) {
                announce(clearedLabel);
            }

            shown = checked > 0;
        }

        boxes.forEach(function(box) {
            box.addEventListener('change', refresh);
        });

        if (pageBox) {
            pageBox.addEventListener('change', function() {
                boxes.forEach(function(box) {
                    box.checked = pageBox.checked;
                });
                refresh();
            });
        }

        // Turning Select all on asks first, naming how many errors and which
        // filters; the bulk form already carries those filters, as the page has them.
        if (matching) {
            matching.addEventListener('click', function() {
                var message = matching.getAttribute('data-hc-confirm');

                if (allInput.disabled && message && !window.confirm(message)) {
                    return;
                }

                setMatching(allInput.disabled);
                refresh();
            });
        }

        if (clear) {
            clear.addEventListener('click', function() {
                boxes.forEach(function(box) {
                    box.checked = false;
                });
                refresh();

                // The quick filters take the bar's place again, so focus moves
                // to the select-all box that starts a new selection.
                if (pageBox) {
                    pageBox.focus();
                }
            });
        }

        form.addEventListener('submit', function(event) {
            var submitter = event.submitter;
            var message = submitter ? submitter.getAttribute('data-hc-confirm') : null;

            if (message && !window.confirm(message)) {
                event.preventDefault();
            }
        });

        refresh();
    }

    // Keyboard
    // -------------------------------------------------------------------------

    // Posts a triage action for one error, returning to this page of the inbox.
    function post(form, action, params) {
        var target = document.createElement('form');
        var redirect = form.querySelector('input[name="redirect"]');
        var csrfName = (window.Craft && Craft.csrfTokenName) || window.csrfTokenName;
        var csrfValue = (window.Craft && Craft.csrfTokenValue) || window.csrfTokenValue;
        var fields = { action: action };

        if (redirect) {
            fields.redirect = redirect.value;
        }

        if (csrfName) {
            fields[csrfName] = csrfValue;
        }

        Object.keys(params).forEach(function(name) {
            fields[name] = params[name];
        });

        target.method = 'post';
        target.hidden = true;

        Object.keys(fields).forEach(function(name) {
            var input = document.createElement('input');

            input.type = 'hidden';
            input.name = name;
            input.value = String(fields[name]);
            target.appendChild(input);
        });

        document.body.appendChild(target);
        target.submit();
    }

    function currentTable() {
        return document.getElementById('hc-inbox-table');
    }

    function rowLinks() {
        var table = currentTable();

        return table ? Array.prototype.slice.call(table.querySelectorAll('[data-hc-row-link]')) : [];
    }

    // j and k move focus between the rows' heading links, which share one tab
    // stop while the shortcuts are on. x, e and s act on the row with focus;
    // Enter on its link opens it, as any link does. The shortcuts are set up
    // once, with the first rows; refresh() takes the rows a search swapped in.
    function createKeyboard() {
        var snoozeMenu = null;
        var snoozeMenuButton = null;
        var snoozeRow = null;
        var current = 0;
        var shortcuts = null;

        if (!rowLinks().length || !window.Hiccup || !window.Hiccup.createShortcuts) {
            return null;
        }

        function focusedRow() {
            var table = currentTable();
            var row = document.activeElement ? document.activeElement.closest('tr[data-hc-row]') : null;

            return row && table && table.contains(row) ? row : null;
        }

        function setRoving(on) {
            rowLinks().forEach(function(link, index) {
                if (on) {
                    link.tabIndex = index === current ? 0 : -1;
                } else {
                    link.removeAttribute('tabindex');
                }
            });
        }

        function focusLink(index) {
            var links = rowLinks();

            if (!links.length) {
                return;
            }

            current = Math.max(0, Math.min(links.length - 1, index));
            setRoving(true);
            links[current].focus();
        }

        function move(delta) {
            var row = focusedRow();

            if (!row) {
                focusLink(current);
                return;
            }

            focusLink(rowLinks().indexOf(row.querySelector('[data-hc-row-link]')) + delta);
        }

        function managedRow() {
            var row = focusedRow();

            return row && row.querySelector('.hc-select') ? row : null;
        }

        function toggle() {
            var row = managedRow();

            if (row) {
                row.querySelector('.hc-select').click();
            }
        }

        function resolve() {
            var row = managedRow();
            var form = document.getElementById('hc-bulk-form');

            if (row && form) {
                rememberForAction(row);
                post(form, 'hiccup/errors/resolve', { id: row.getAttribute('data-hc-row') });
            }
        }

        function snooze() {
            var row = managedRow();
            var snoozeButton = document.getElementById('hc-row-snooze-button');

            if (!row || !snoozeButton || !window.jQuery || !window.Garnish || !Garnish.DisclosureMenu) {
                return;
            }

            snoozeRow = row;
            row.querySelector('.hc-error-cell').appendChild(snoozeButton);
            snoozeButton.classList.remove('hidden');
            snoozeButton.classList.add('hc-row-snooze');

            if (snoozeMenuButton !== snoozeButton) {
                snoozeMenuButton = snoozeButton;
                snoozeMenu = new Garnish.DisclosureMenu(window.jQuery(snoozeButton));
                // The menu hands focus back to its unseen trigger as it closes,
                // so the row's link takes it after that.
                snoozeMenu.on('hide', function() {
                    window.setTimeout(function() {
                        var link = snoozeRow ? snoozeRow.querySelector('[data-hc-row-link]') : null;

                        if (link) {
                            link.focus();
                        }
                    }, 0);
                });
            }

            snoozeMenu.show();
        }

        function focusSearch() {
            var search = document.getElementById('hc-search');

            if (search) {
                search.focus();
                search.select();
            }
        }

        function help() {
            shortcuts.openDialog(document.activeElement);
        }

        function bindShortcutsButton() {
            var button = document.querySelector('[data-hc-inbox-shortcuts]');

            if (!button || !window.Garnish || button.hasAttribute('data-hc-bound')) {
                return;
            }

            button.setAttribute('data-hc-bound', '');
            button.hidden = false;
            button.addEventListener('click', function() {
                shortcuts.openDialog(button);
            });
        }

        // The rows carry select boxes only for a user who may manage errors,
        // so x, e and s are listed only for them.
        var canManage = !!currentTable().querySelector('.hc-select');

        shortcuts = window.Hiccup.createShortcuts({
            shortcuts: [
                { keyCode: 74, shift: false, key: 'j', run: function() { move(1); } },
                { keyCode: 75, shift: false, key: 'k', run: function() { move(-1); } },
                { keyCode: 88, shift: false, key: 'x', run: toggle },
                { keyCode: 69, shift: false, key: 'e', run: resolve },
                { keyCode: 83, shift: false, key: 's', run: snooze },
                { keyCode: 191, shift: false, key: '/', run: focusSearch },
                { keyCode: 191, shift: false, key: '?', run: help },
                { keyCode: 191, shift: true, key: '?', run: help },
            ],
            rows: [
                [['j'], t('Next error')],
                [['k'], t('Previous error')],
                canManage ? [['x'], t('Select or deselect the error')] : null,
                [['Enter'], t('Open the error')],
                canManage ? [['e'], t('Resolve the error')] : null,
                canManage ? [['s'], t('Snooze the error')] : null,
                [['/'], t('Search')],
                [['?'], t('Show these shortcuts')],
            ].filter(Boolean),
            active: function() {
                return !!currentTable();
            },
            onChange: function() {
                setRoving(shortcuts.enabled());
            },
        });

        // Garnish moves the open menu to the end of the body, and a search
        // swaps in a new one, so its items are found by a listener on the
        // document, which hears the click on its way down.
        document.addEventListener('click', function(event) {
            var item = event.target.closest ? event.target.closest('[data-hc-row-snooze-hours]') : null;
            var form = document.getElementById('hc-bulk-form');

            if (item && snoozeRow && form) {
                rememberForAction(snoozeRow);
                post(form, 'hiccup/errors/snooze', { id: snoozeRow.getAttribute('data-hc-row'), hours: item.getAttribute('data-hc-row-snooze-hours') });
            }
        }, true);

        document.addEventListener('focusin', function(event) {
            var index = rowLinks().indexOf(event.target);

            if (index !== -1) {
                current = index;
                setRoving(shortcuts.enabled());
            }
        });

        bindShortcutsButton();
        setRoving(shortcuts.enabled());
        shortcuts.start();

        return {
            refresh: function() {
                current = 0;
                snoozeRow = null;
                bindShortcutsButton();
                setRoving(shortcuts.enabled());
            },
        };
    }

    // Sticky header
    // -------------------------------------------------------------------------

    // Craft's header is fixed to the top of the window on some widths and
    // once the page scrolls on others, so the table's header row sticks under
    // it only while it is fixed. Returns the update, for a table a search
    // swapped in.
    function initStickyHeader() {
        var header = document.getElementById('header');

        if (!header) {
            return function() {};
        }

        function update() {
            var table = currentTable();

            if (!table) {
                return;
            }

            var fixed = window.getComputedStyle(header).position === 'fixed';
            var top = fixed ? Math.max(0, Math.round(header.getBoundingClientRect().bottom)) : 0;

            table.style.setProperty('--hc-sticky-top', top + 'px');
        }

        window.addEventListener('scroll', update, { passive: true });
        window.addEventListener('resize', update);
        update();

        return update;
    }

    // Return to context
    // -------------------------------------------------------------------------

    function storage() {
        try {
            return window.sessionStorage;
        } catch (e) {
            return null;
        }
    }

    // The inbox tab a URL's path shows, or null when it isn't an inbox URL.
    function tabOf(url) {
        var match;

        try {
            match = new URL(url, window.location.href).pathname.replace(/\/+$/, '').match(/\/hiccup(?:\/(unresolved|snoozed|resolved|all))?$/);
        } catch (e) {
            return null;
        }

        return match ? (match[1] || 'unresolved') : null;
    }

    // The inbox's path in the control panel, such as /admin/hiccup.
    function inboxBase() {
        if (!window.Craft || typeof Craft.getCpUrl !== 'function') {
            return null;
        }

        try {
            return new URL(Craft.getCpUrl('hiccup'), window.location.href).pathname.replace(/\/+$/, '');
        } catch (e) {
            return null;
        }
    }

    // The path and query of a URL when it is an inbox tab on this site, or
    // null for anything else. Only these two parts ever go into an href, so a
    // stored value can't lead to another origin or run script.
    function inboxPath(url) {
        var base = inboxBase();
        var parsed;

        if (base === null || typeof url !== 'string') {
            return null;
        }

        try {
            parsed = new URL(url, window.location.href);
        } catch (e) {
            return null;
        }

        var path = parsed.pathname.replace(/\/+$/, '');
        var onTab = path.indexOf(base) === 0 && /^(?:\/(?:unresolved|snoozed|resolved|all))?$/.test(path.slice(base.length));

        return parsed.origin === window.location.origin && onTab ? parsed.pathname + parsed.search : null;
    }

    function readReturn() {
        var store = storage();
        var stored;

        if (!store) {
            return null;
        }

        try {
            stored = JSON.parse(store.getItem(RETURN_KEY) || 'null');
        } catch (e) {
            return null;
        }

        var url = stored && typeof stored === 'object' ? inboxPath(stored.url) : null;

        if (url === null || !/^\d+$/.test(String(stored.id))) {
            return null;
        }

        return {
            url: url,
            id: String(stored.id),
            index: Math.max(0, Number(stored.index) || 0),
            scroll: Number(stored.scroll) || 0,
        };
    }

    function remember(row) {
        var store = storage();

        if (!store) {
            return;
        }

        try {
            store.setItem(RETURN_KEY, JSON.stringify({
                url: window.location.pathname + window.location.search,
                id: row.getAttribute('data-hc-row'),
                index: Array.prototype.indexOf.call(row.parentNode.children, row),
                scroll: Math.round(window.scrollY),
            }));
        } catch (e) {
            // Without room in session storage the error page links to the plain inbox.
        }
    }

    // `back` marks a return by a breadcrumb or the Back link, `action` a
    // reload after a row's resolve or snooze, and null clears the mark.
    function markReturning(mode) {
        var store = storage();

        if (!store) {
            return;
        }

        try {
            if (mode === null) {
                store.removeItem(RETURNING_KEY);
            } else {
                store.setItem(RETURNING_KEY, mode);
            }
        } catch (e) {
            // Without room in session storage the inbox opens at the top, as on a fresh visit.
        }
    }

    function rememberForAction(row) {
        remember(row);
        markReturning('action');
    }

    // A return by a link lands on the row that was opened. A reload after a
    // resolve or snooze lands on whichever row now holds the acted-on row's
    // place, the last one if the page got shorter, since that row may have
    // left the tab.
    function initInboxReturn(table) {
        var store = storage();
        var mode = store ? store.getItem(RETURNING_KEY) : null;

        document.addEventListener('click', function(event) {
            var link = event.target.closest ? event.target.closest('#hc-inbox-table [data-hc-row-link]') : null;

            if (link) {
                remember(link.closest('tr[data-hc-row]'));
            }
        });

        if (mode === null || !table) {
            return;
        }

        markReturning(null);
        var stored = readReturn();
        var here = window.location.pathname + window.location.search;

        if (!stored || (mode === 'action' ? stored.url.split('?')[0] !== window.location.pathname : stored.url !== here)) {
            return;
        }

        var rows = table.querySelectorAll('tr[data-hc-row]');
        var row = mode === 'action'
            ? rows[Math.min(stored.index, rows.length - 1)]
            : Array.prototype.find.call(rows, function(node) {
                return node.getAttribute('data-hc-row') === stored.id;
            });
        var link = row ? row.querySelector('[data-hc-row-link]') : null;

        window.scrollTo(0, stored.scroll);

        if (link) {
            link.focus({ preventScroll: true });
        }
    }

    // The links lead back only from the page of the error that was opened,
    // and the status breadcrumb only when it names the tab the inbox was left
    // on. Only a plain click marks the return: a link opened in another tab
    // or window clears the mark, so a later visit to the inbox in this tab
    // isn't taken for one.
    function initErrorReturn() {
        var stored = readReturn();
        var current = window.location.pathname.match(/\/hiccup\/errors\/(\d+)\/?$/);
        var links = document.querySelectorAll('#hc-crumb-inbox, #hc-crumb-status, [data-hc-inbox-link]');

        if (!stored || !current || current[1] !== stored.id) {
            return;
        }

        links.forEach(function(link) {
            if (link.id === 'hc-crumb-status' && tabOf(link.getAttribute('href')) !== tabOf(stored.url)) {
                return;
            }

            link.setAttribute('href', stored.url);
            link.addEventListener('click', function(event) {
                var plain = event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;

                markReturning(plain ? 'back' : null);
            });
            link.addEventListener('auxclick', function() {
                markReturning(null);
            });
        });
    }

    // Search as you type
    // -------------------------------------------------------------------------

    // A link's place in the page, named by its URL without the search: the
    // same link in the old page and in the fetched one shares a key.
    function linkKey(href) {
        var url;

        try {
            url = new URL(href, window.location.href);
        } catch (e) {
            return null;
        }

        url.searchParams.delete('search');
        url.searchParams.sort();

        return url.pathname + '?' + url.searchParams.toString();
    }

    // The inbox links outside the results region, the tabs, crumbs and Sort
    // menu among them, carry the search too, so each takes its counterpart's
    // address from the fetched page.
    function syncLinks(doc) {
        var next = {};

        doc.querySelectorAll('a[href]').forEach(function(link) {
            var key = link.closest('[data-hc-results]') ? null : linkKey(link.getAttribute('href'));

            if (key !== null && !(key in next)) {
                next[key] = link.getAttribute('href');
            }
        });

        document.querySelectorAll('a[href]').forEach(function(link) {
            var href = link.getAttribute('href');
            var key = link.closest('[data-hc-results]') || tabOf(href) === null ? null : linkKey(href);

            if (key !== null && key in next) {
                link.setAttribute('href', next[key]);
            }
        });
    }

    // Swaps the fetched page's results region in for this one. Garnish moves
    // an open menu to the end of the body, so a menu left there from the old
    // region goes too, before Craft sets up the new region's widgets.
    function swapResults(doc, next) {
        var region = document.querySelector('[data-hc-results]');

        region.replaceWith(next);

        SWAPPED_MENUS.forEach(function(id) {
            document.querySelectorAll('[id="' + id + '"]').forEach(function(menu) {
                if (!next.contains(menu)) {
                    menu.remove();
                }
            });
        });

        syncLinks(doc);

        if (window.Craft && typeof Craft.initUiElements === 'function' && window.jQuery) {
            Craft.initUiElements(window.jQuery(next));
        }
    }

    // Searches 350ms after the last keystroke, from two characters, or at
    // once when the field is cleared. Each search fetches the inbox at this
    // address with the new text and no page, swaps in its results, and puts
    // the new address in the history entry. A newer search aborts the one in
    // flight, and a response that arrives after a newer search started is
    // dropped. When a fetch fails the results stay as they are and the
    // search goes back to submitting the form.
    function initSearch(filters, onSwap) {
        var input = document.getElementById('hc-search');
        var status = filters.querySelector('[data-hc-search-status]');
        var panel = filters.querySelector('[data-hc-filter-panel]');
        var timer = null;
        var controller = null;
        var sequence = 0;
        var failed = false;
        var searched = input ? input.value.trim() : '';

        if (!input || !status || !document.querySelector('[data-hc-results]') || !window.fetch || !window.DOMParser) {
            return;
        }

        function announce(text) {
            status.textContent = '';
            window.setTimeout(function() {
                status.textContent = text;
            }, 50);
        }

        function run(value) {
            var url = new URL(window.location.href);
            var request = ++sequence;

            window.clearTimeout(timer);
            searched = value;

            if (value === '') {
                url.searchParams.delete('search');
            } else {
                url.searchParams.set('search', value);
            }

            url.searchParams.delete('page');

            if (controller) {
                controller.abort();
            }

            controller = typeof window.AbortController === 'function' ? new AbortController() : null;

            window.fetch(url.toString(), {
                credentials: 'same-origin',
                headers: { Accept: 'text/html' },
                signal: controller ? controller.signal : undefined,
            }).then(function(response) {
                if (!response.ok) {
                    throw new Error('The inbox answered ' + response.status);
                }

                return response.text();
            }).then(function(html) {
                if (request !== sequence) {
                    return;
                }

                var doc = new DOMParser().parseFromString(html, 'text/html');
                var next = doc.querySelector('[data-hc-results]');

                if (!next) {
                    throw new Error('The inbox page has no results.');
                }

                swapResults(doc, next);
                window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
                announce(next.getAttribute('data-hc-announce') || '');
                onSwap();
            }).catch(function(error) {
                if (request === sequence && !(error && error.name === 'AbortError')) {
                    failed = true;
                }
            });
        }

        input.addEventListener('input', function() {
            var value = input.value.trim();

            window.clearTimeout(timer);

            if (failed || value === searched || (value !== '' && value.length < SEARCH_MIN_LENGTH)) {
                return;
            }

            if (value === '') {
                run(value);
                return;
            }

            timer = window.setTimeout(function() {
                run(value);
            }, SEARCH_DELAY);
        });

        // Enter in the field searches at once, in place of the reload. With
        // the panel inline its changes go with the next submit, so there, as
        // after a failed fetch, Enter submits the form as it always has.
        filters.addEventListener('submit', function(event) {
            var inline = panel && panel.classList.contains('hc-filter-panel--inline');

            if (failed || inline || document.activeElement !== input) {
                return;
            }

            event.preventDefault();

            if (input.value.trim() !== searched) {
                run(input.value.trim());
            }
        });
    }

    // Set-up
    // -------------------------------------------------------------------------

    function init() {
        var filters = document.getElementById('hc-filters');
        var form = document.getElementById('hc-bulk-form');
        var bar = document.getElementById('hc-bulk-bar');
        var band = document.getElementById('hc-band');
        var table = currentTable();
        var keyboard = null;
        var updateStickyHeader = null;

        var garnish = !!(window.Garnish && window.jQuery);

        showScriptOnlyControls(garnish);

        if (filters) {
            initFilters(filters, garnish);
        }

        if (form && bar && band) {
            initBulk(form, bar, band);
        }

        if (table && form) {
            keyboard = createKeyboard();
        }

        if (filters || (table && form)) {
            updateStickyHeader = initStickyHeader();
            initInboxReturn(table && form ? table : null);
        }

        if (filters) {
            initSearch(filters, function() {
                var nextForm = document.getElementById('hc-bulk-form');
                var nextBar = document.getElementById('hc-bulk-bar');
                var nextBand = document.getElementById('hc-band');

                if (nextForm && nextBar && nextBand) {
                    initBulk(nextForm, nextBar, nextBand);
                }

                if (!currentTable()) {
                    return;
                }

                if (keyboard) {
                    keyboard.refresh();
                } else {
                    keyboard = createKeyboard();
                }

                updateStickyHeader();
            });
        }

        initErrorReturn();

        // Set once every handler above is in place, for anything that has to wait on them.
        window.Hiccup = window.Hiccup || {};
        window.Hiccup.inboxReady = true;
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
