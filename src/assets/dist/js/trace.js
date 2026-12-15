// Error page: turns the stacked stack trace into a frame list beside a code
// viewer, and wires the Copy buttons, folded table rows, the exception panel's
// clamped message and SQL, and the Impact chart's readout. The stacked trace stays in the page as the no-JavaScript view; the
// two panes are built from its markup, with every stored value set through
// textContent. The highlighted code lines are the one exception: they are
// copied node for node from the server's markup, which escaped them.
//
// window.Hiccup.initTrace(root) sets up everything inside root and can be
// called again on a freshly inserted occurrence pane: elements already set up
// are skipped, every listener sits on an element inside root (apart from one
// document listener per trace for editor link changes, which removes itself
// once its trace has left the page, and the one window listener that keeps
// the header's height for in-page links), and generated IDs carry a per-call
// prefix so they never collide with an outgoing pane.
// window.Hiccup.refoldRows() folds the toggled rows again after the
// filtering row has moved.
(function() {
    'use strict';

    var instances = 0;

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

    function editor() {
        return (window.Hiccup && window.Hiccup.editor) || null;
    }

    function copyText(text, onFail) {
        if (!navigator.clipboard || !window.isSecureContext) {
            onFail();

            return;
        }

        navigator.clipboard.writeText(text).then(
            function() {
                Craft.cp.displayNotice(t('Copied'));
            },
            onFail
        );
    }

    // Trace
    // -------------------------------------------------------------------------

    function readFrame(node) {
        var lines = [];

        node.querySelectorAll('.hc-code-line').forEach(function(line) {
            lines.push({
                number: line.getAttribute('data-line'),
                text: line.querySelector('.hc-code-text'),
                current: line.classList.contains('hc-code-line--current'),
            });
        });

        return {
            index: Number(node.getAttribute('data-hc-frame')),
            file: node.getAttribute('data-file') || '',
            path: node.getAttribute('data-path') || '',
            line: Number(node.getAttribute('data-line')) || 0,
            location: node.getAttribute('data-location') || '',
            basename: node.getAttribute('data-basename') || '',
            caller: node.getAttribute('data-caller') || '',
            packageLabel: node.getAttribute('data-package-label') || '',
            inApp: node.getAttribute('data-in-app') === 'true',
            markers: Array.prototype.map.call(node.querySelectorAll('[data-hc-marker]'), function(marker) {
                return { kind: marker.getAttribute('data-hc-marker'), label: marker.textContent };
            }),
            missing: node.getAttribute('data-missing') === 'true',
            changed: node.getAttribute('data-changed') || '',
            lines: lines,
        };
    }

    function readGroups(fallback) {
        var groups = [];

        Array.prototype.forEach.call(fallback.children, function(child) {
            var inApp = child.hasAttribute('data-hc-frame-run');

            if (!inApp && !child.hasAttribute('data-hc-frame-group')) {
                return;
            }

            var packages = child.querySelector('[data-hc-packages]');

            groups.push({
                inApp: inApp,
                label: child.getAttribute('aria-label') || '',
                packages: packages ? packages.textContent : '',
                frames: Array.prototype.map.call(child.querySelectorAll('[data-hc-frame]'), readFrame),
            });
        });

        return groups;
    }

    function hasMarker(frame, kind) {
        return frame.markers.some(function(marker) {
            return marker.kind === kind;
        });
    }

    function markerChips(frame) {
        return frame.markers.map(function(marker) {
            var chip = el('span', 'hc-chip hc-chip--marker-' + marker.kind, marker.label);
            chip.setAttribute('data-hc-marker', marker.kind);

            return chip;
        });
    }

    function initTrace(section) {
        var fallback = section.querySelector('[data-hc-trace-fallback]');
        var expandAll = section.querySelector('[data-hc-trace-expand-all]');

        if (!fallback) {
            return;
        }

        var prefix = 'hc-trace-' + ++instances + '-';
        var root = section.getAttribute('data-hc-root') || '';
        var groups = readGroups(fallback);
        var framesByIndex = {};
        var options = [];
        var toggles = [];
        var selected = null;
        var currentActions = null;

        var panes = el('div', 'hc-trace-panes');
        var list = el('div', 'hc-trace-list');
        var viewer = el('div', 'hc-trace-viewer');
        viewer.id = prefix + 'viewer';
        panes.appendChild(list);
        panes.appendChild(viewer);

        groups.forEach(function(group, groupIndex) {
            var listbox = el('ul', 'hc-trace-frames');
            listbox.id = prefix + 'frames-' + groupIndex;
            listbox.setAttribute('role', 'listbox');
            listbox.setAttribute('aria-label', group.label || t('Stack frames'));

            if (!group.inApp) {
                var toggle = el('button', 'hc-trace-toggle');
                toggle.appendChild(
                    el(
                        'span',
                        'hc-trace-toggle-label',
                        t('{count, plural, =1{# vendor frame} other{# vendor frames}}', { count: group.frames.length })
                    )
                );

                // The spaces between the parts keep the button's name readable.
                // A folded run that holds the throw site says so on its toggle.
                group.frames.forEach(function(frame) {
                    frame.markers.forEach(function(marker) {
                        if (marker.kind === 'thrown') {
                            toggle.appendChild(document.createTextNode(' '));
                            toggle.appendChild(el('span', 'hc-chip hc-chip--marker-thrown', marker.label));
                        }
                    });
                });

                // The list is cut to one line, so the title carries all of it.
                if (group.packages) {
                    var packages = el('span', 'hc-trace-toggle-packages', group.packages);
                    packages.title = group.packages;
                    toggle.appendChild(document.createTextNode(' '));
                    toggle.appendChild(packages);
                }

                toggle.type = 'button';
                toggle.setAttribute('aria-expanded', 'false');
                toggle.setAttribute('aria-controls', listbox.id);
                toggle.addEventListener('click', function() {
                    setExpanded(toggle, listbox, toggle.getAttribute('aria-expanded') !== 'true');
                    syncExpandAll();
                });
                listbox.hidden = true;
                toggles.push({ button: toggle, listbox: listbox });
                list.appendChild(toggle);
            }

            group.frames.forEach(function(frame) {
                var option = el('li', 'hc-trace-frame' + (frame.inApp ? '' : ' hc-trace-frame--vendor'));
                option.id = prefix + 'frame-' + frame.index;
                option.setAttribute('data-hc-index', String(frame.index));
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', 'false');
                option.tabIndex = -1;

                var head = el('span', 'hc-trace-frame-head');
                var file = el(
                    frame.inApp ? 'strong' : 'span',
                    'hc-trace-frame-file',
                    (frame.basename || t('[internal]')) + (frame.line ? ':' + frame.line : '')
                );
                file.setAttribute('dir', 'ltr');
                head.appendChild(file);
                markerChips(frame).forEach(function(chip) {
                    head.appendChild(chip);
                });
                option.appendChild(head);

                if (frame.caller) {
                    option.appendChild(el('span', 'hc-trace-frame-caller', frame.caller));
                }

                if (frame.packageLabel) {
                    option.appendChild(el('span', 'hc-trace-frame-package', frame.packageLabel));
                }

                option.addEventListener('click', function() {
                    select(frame.index, true);
                });

                framesByIndex[frame.index] = { frame: frame, option: option, listbox: listbox };
                options.push(option);
                listbox.appendChild(option);
            });

            list.appendChild(listbox);
        });

        list.addEventListener('keydown', function(event) {
            var option = event.target.closest('[role="option"]');

            if (!option) {
                return;
            }

            var visible = options.filter(isVisible);
            var position = visible.indexOf(option);
            var target;

            switch (event.key) {
                case 'ArrowDown':
                    target = visible[Math.min(position + 1, visible.length - 1)];
                    break;
                case 'ArrowUp':
                    target = visible[Math.max(position - 1, 0)];
                    break;
                case 'Home':
                    target = visible[0];
                    break;
                case 'End':
                    target = visible[visible.length - 1];
                    break;
                case 'Enter':
                case ' ':
                    event.preventDefault();
                    select(Number(option.getAttribute('data-hc-index')), true);
                    return;
                default:
                    return;
            }

            event.preventDefault();

            if (target) {
                setTabStop(target);
                target.focus();
            }
        });

        if (expandAll) {
            expandAll.hidden = false;
            expandAll.setAttribute('aria-expanded', 'false');
            expandAll.setAttribute(
                'aria-controls',
                toggles.map(function(toggle) {
                    return toggle.listbox.id;
                }).join(' ')
            );
            expandAll.addEventListener('click', function() {
                var expand = expandAll.getAttribute('aria-expanded') !== 'true';

                toggles.forEach(function(toggle) {
                    setExpanded(toggle.button, toggle.listbox, expand);
                });
                syncExpandAll();
            });
        }

        function isVisible(option) {
            return !option.parentNode.hidden;
        }

        function setTabStop(option) {
            options.forEach(function(other) {
                other.tabIndex = other === option ? 0 : -1;
            });
        }

        function setExpanded(button, listbox, expanded) {
            button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            listbox.hidden = !expanded;

            // Keep one reachable tab stop when the selected frame's run folds away.
            if (!expanded && selected !== null && framesByIndex[selected].listbox === listbox) {
                var first = options.filter(isVisible)[0];

                if (first) {
                    setTabStop(first);
                }
            } else if (selected !== null && isVisible(framesByIndex[selected].option)) {
                setTabStop(framesByIndex[selected].option);
            }
        }

        function syncExpandAll() {
            if (!expandAll) {
                return;
            }

            var allExpanded = toggles.every(function(toggle) {
                return toggle.button.getAttribute('aria-expanded') === 'true';
            });

            // The label stays the same; aria-expanded carries the state.
            expandAll.setAttribute('aria-expanded', allExpanded ? 'true' : 'false');
        }

        function select(index, focus) {
            var entry = framesByIndex[index];

            if (!entry) {
                return;
            }

            options.forEach(function(option) {
                option.setAttribute('aria-selected', option === entry.option ? 'true' : 'false');
            });

            toggles.forEach(function(toggle) {
                if (toggle.listbox === entry.listbox && toggle.listbox.hidden) {
                    setExpanded(toggle.button, toggle.listbox, true);
                }
            });
            syncExpandAll();

            selected = index;
            setTabStop(entry.option);
            renderViewer(entry.frame);

            if (focus) {
                entry.option.focus();
            }
        }

        // The absolute file on this server. Null when the file has no place in
        // the project.
        function serverFile(frame) {
            var file = frame.path || (frame.file.indexOf('templates:') === 0 ? '' : frame.file);

            if (!file) {
                return null;
            }

            return /^(\/|[A-Za-z]:[\\/])/.test(file) ? file : root.replace(/[\\/]+$/, '') + '/' + file;
        }

        // The absolute file on this server, mapped to the local prefix when one
        // is set.
        function localFile(frame) {
            var absolute = serverFile(frame);

            return absolute && editor() ? editor().mapPath(absolute) : absolute;
        }

        // A small button with only an icon, named by its label, as Craft's
        // copytext field draws its copy button.
        function iconButton(icon, label) {
            var button = el('button', 'btn small');
            button.type = 'button';
            button.setAttribute('data-icon', icon);
            button.setAttribute('aria-label', label);
            button.title = label;

            return button;
        }

        function renderActions(frame) {
            var actions = el('div', 'hc-trace-viewer-actions');
            var fileActions = el('span', 'hc-trace-viewer-file-actions');
            actions.appendChild(fileActions);
            fillFileActions(fileActions, frame);
            currentActions = { container: fileActions, frame: frame };

            return actions;
        }

        // An editor link moved over from the browser after the page loaded
        // rebuilds the shown frame's links. One listener per trace, removed
        // once the trace has left the page.
        function onEditorChange() {
            if (!section.isConnected) {
                document.removeEventListener('hiccup:editor-change', onEditorChange);

                return;
            }

            if (!currentActions) {
                return;
            }

            while (currentActions.container.firstChild) {
                currentActions.container.removeChild(currentActions.container.firstChild);
            }

            fillFileActions(currentActions.container, currentActions.frame);
        }

        if (editor()) {
            document.addEventListener('hiccup:editor-change', onEditorChange);
        }

        // The mapped path in a read-only box under the header, selected, for
        // when the browser will not copy it.
        function showPathFallback(file) {
            var message = t('Your browser would not copy it for you. Select the text below and copy it.');
            var input = viewer.querySelector('.hc-copy-fallback');

            if (!input) {
                input = el('input', 'text fullwidth hc-copy-fallback');
                input.type = 'text';
                input.readOnly = true;
                input.setAttribute('aria-label', message);
                var head = viewer.querySelector('.hc-trace-viewer-head');
                head.parentNode.insertBefore(input, head.nextSibling);
            }

            input.value = file;
            input.focus();
            input.select();
            Craft.cp.displayError(message);
        }

        // Open goes only with code read from the file, so it is never offered
        // for a file that is missing or could not be read. With no editor set,
        // the same place links to the settings tab where one is chosen.
        function fillFileActions(actions, frame) {
            var file = localFile(frame);

            if (editor() && frame.path && !frame.missing && frame.lines.length) {
                var pref = editor().read();
                var href = editor().link(serverFile(frame), frame.path, frame.line, pref);
                var name = editor().name(pref);

                var settingsUrl = editor().settingsUrl();

                if (pref.kind === 'none') {
                    if (settingsUrl) {
                        var choose = el('a', 'btn small', t('Choose your editor in Settings'));
                        choose.href = settingsUrl;
                        actions.appendChild(choose);
                    }
                } else if (href) {
                    var open = el('a', 'btn small', name ? t('Open in {editor}', { editor: name }) : t('Open in editor'));
                    open.href = href;
                    actions.appendChild(open);
                }
            }

            if (file) {
                var copy = iconButton('clipboard', t('Copy path'));
                copy.addEventListener('click', function() {
                    copyText(file, function() {
                        showPathFallback(file);
                    });
                });
                actions.appendChild(copy);
            }
        }

        function renderViewer(frame) {
            while (viewer.firstChild) {
                viewer.removeChild(viewer.firstChild);
            }

            // Cut from the start so the file name stays in view; the title and
            // Copy path carry the whole path. A template is shown by the file it
            // resolved to, the same file Copy path copies.
            var head = el('div', 'hc-trace-viewer-head');
            var path = el('div', 'hc-trace-viewer-path');
            var shown = frame.path ? frame.path + (frame.line ? ':' + frame.line : '') : frame.location;
            path.id = viewer.id + '-path';
            path.title = shown;
            var pathText = el('bdi', null, shown);
            pathText.setAttribute('dir', 'ltr');
            path.appendChild(pathText);

            head.appendChild(path);
            head.appendChild(renderActions(frame));
            viewer.appendChild(head);

            if (frame.missing) {
                viewer.appendChild(
                    el(
                        'p',
                        'light hc-trace-viewer-empty',
                        t('{path} is not on this server. It may have been removed or renamed since, or the error came from another server.', {
                            path: frame.path || frame.file,
                        })
                    )
                );

                return;
            }

            if (!frame.lines.length) {
                viewer.appendChild(
                    el(
                        'p',
                        'light hc-trace-viewer-empty',
                        t('No code is shown for this frame. Code is read only from PHP files and templates inside the project.')
                    )
                );

                return;
            }

            // The code scrolls sideways, so it takes focus as a region named by its path.
            var pre = el('pre', 'hc-code');
            pre.tabIndex = 0;
            pre.setAttribute('role', 'region');
            pre.setAttribute('aria-labelledby', path.id);
            var code = el('code');

            frame.lines.forEach(function(line) {
                var row = el('span', 'hc-code-line' + (line.current ? ' hc-code-line--current' : ''));
                row.appendChild(el('span', 'hc-code-lineno', line.number));
                row.appendChild(line.text ? line.text.cloneNode(true) : el('span', 'hc-code-text'));
                code.appendChild(row);
            });

            pre.appendChild(code);
            viewer.appendChild(pre);
            viewer.appendChild(el('p', 'light hc-code-note', t('The current file on this server, not a copy from when the error happened.')));

            if (frame.changed) {
                viewer.appendChild(el('p', 'hc-code-warning', frame.changed));
            }
        }

        // A link elsewhere on the page asks for the frame at its file and line.
        section.addEventListener('hiccup:select-frame', function(event) {
            var detail = event.detail || {};
            var match = options
                .map(function(option) {
                    return framesByIndex[option.getAttribute('data-hc-index')].frame;
                })
                .filter(function(frame) {
                    return frame.file === detail.file && frame.line === detail.line;
                })[0];

            if (match) {
                select(match.index, false);
            }
        });

        fallback.hidden = true;
        fallback.parentNode.insertBefore(panes, fallback);

        select(defaultFrame(groups), false);
    }

    // The exception panel's file links open the trace on their frame; the
    // link's own jump then scrolls to the trace heading.
    function initTraceLink(link) {
        link.addEventListener('click', function() {
            var trace = document.querySelector('[data-hc-trace]');

            if (!trace) {
                return;
            }

            trace.dispatchEvent(
                new CustomEvent('hiccup:select-frame', {
                    detail: {
                        file: link.getAttribute('data-file') || '',
                        line: Number(link.getAttribute('data-line')) || 0,
                    },
                })
            );
        });
    }

    // Picked by marker only: the server puts the "first" marker on the
    // frame to open on whenever the trace has one. Else the throw site, else
    // the first frame.
    function defaultFrame(groups) {
        var all = [];

        groups.forEach(function(group) {
            all = all.concat(group.frames);
        });

        var pick =
            all.filter(function(frame) {
                return hasMarker(frame, 'first');
            })[0] ||
            all.filter(function(frame) {
                return hasMarker(frame, 'thrown');
            })[0] ||
            all[0];

        return pick ? pick.index : null;
    }

    // Copy buttons
    // -------------------------------------------------------------------------

    function showCopyFallback(button, text) {
        var existing = button.parentNode.parentNode.querySelector('.hc-copy-fallback');

        if (existing) {
            existing.select();

            return;
        }

        var textarea = el('textarea', 'text fullwidth hc-copy-fallback');
        textarea.readOnly = true;
        textarea.rows = 6;
        textarea.value = text;
        textarea.setAttribute('aria-label', t('Your browser would not copy it for you. Select the text below and copy it.'));
        button.parentNode.parentNode.insertBefore(textarea, button.parentNode.nextSibling);
        textarea.select();
        Craft.cp.displayError(t('Your browser would not copy it for you. Select the text below and copy it.'));
    }

    function initCopy(button) {
        var text = button.getAttribute('data-hc-copy-text') || '';

        button.hidden = false;
        button.addEventListener('click', function() {
            copyText(text, function() {
                showCopyFallback(button, text);
            });
        });
    }

    // Clamped text
    // -------------------------------------------------------------------------

    // The exception panel's message and SQL are rendered whole, so they stay
    // readable without JS. Here each is cut to its CSS height, and its toggle
    // appears, only when the cut hides something. The class goes on the
    // controlled element; the height can sit on a `[data-hc-clamp-box]`
    // inside it, which is then the part measured.
    function initClampToggle(button, root) {
        var id = button.getAttribute('aria-controls');
        var target = id ? root.querySelector('#' + CSS.escape(id)) : null;

        if (!target) {
            return;
        }

        var box = target.querySelector('[data-hc-clamp-box]') || target;

        function clamp(open) {
            target.classList.toggle('hc-clamped', !open);
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
            button.textContent = button.getAttribute(open ? 'data-hc-label-open' : 'data-hc-label-closed');
        }

        clamp(false);

        if (box.scrollHeight <= box.clientHeight + 1) {
            target.classList.remove('hc-clamped');

            return;
        }

        button.hidden = false;
        button.addEventListener('click', function() {
            clamp(button.getAttribute('aria-expanded') !== 'true');
        });
    }

    // Folded table rows
    // -------------------------------------------------------------------------

    // The rows are looked up inside root, so an outgoing pane's rows with the
    // same id are never picked up. The controlled element folds as a whole,
    // unless it holds `[data-hc-rows-more]` items, in which case only those
    // fold, and a marked row that holds the filtering row stays in view. A
    // toggle rendered hidden starts with every row shown, so the rows stay
    // readable without JS; here they fold and the button appears.
    var FILTERING = '[aria-current], .hc-filtering';
    var refolds = [];

    function holdsFilter(row) {
        return row.matches(FILTERING) || !!row.querySelector(FILTERING);
    }

    function initRowsToggle(button, root) {
        var id = button.getAttribute('aria-controls');
        var target = id ? root.querySelector('#' + CSS.escape(id)) : null;

        if (!target) {
            return;
        }

        var extra = Array.prototype.slice.call(target.querySelectorAll('[data-hc-rows-more]'));
        var rows = extra.length ? extra : [target];

        function fold(open) {
            rows.forEach(function(row) {
                row.hidden = !open && !(extra.length && holdsFilter(row));
            });
            button.setAttribute('aria-expanded', open ? 'true' : 'false');
            button.textContent = button.getAttribute(open ? 'data-hc-label-open' : 'data-hc-label-closed');
        }

        if (button.hidden) {
            fold(false);
            button.hidden = false;
        }

        button.addEventListener('click', function() {
            fold(button.getAttribute('aria-expanded') !== 'true');
        });

        refolds.push(function() {
            if (!document.contains(button)) {
                return false;
            }

            fold(button.getAttribute('aria-expanded') === 'true');

            return true;
        });
    }

    // Folds every toggle's rows again in its current state, after the
    // filtering row has moved; toggles no longer in the page are dropped.
    function refoldRows() {
        refolds = refolds.filter(function(refold) {
            return refold();
        });
    }

    // Impact chart
    // -------------------------------------------------------------------------

    // The chart is a single tab stop. Its columns stay aria-hidden and are never
    // focused themselves: the arrow keys and the pointer pick a column, the
    // readout line under the chart says its counts through a polite live
    // region, and the hidden table keeps the same data for screen readers.
    // The readout starts empty so nothing is announced on load; the key hint
    // is a separate line the chart is described by.
    function initChart(chart) {
        var figure = chart.closest('figure');
        var output = figure ? figure.querySelector('[data-hc-chart-output]') : null;
        var hint = figure ? figure.querySelector('[data-hc-chart-hint]') : null;
        var columns = Array.prototype.slice.call(chart.querySelectorAll('[data-hc-chart-readout]'));
        var active = -1;

        if (!output || columns.length === 0) {
            return;
        }

        output.hidden = false;
        chart.tabIndex = 0;

        if (hint) {
            hint.hidden = false;
            chart.setAttribute('aria-describedby', hint.id);
        }

        function show(index) {
            index = Math.max(0, Math.min(columns.length - 1, index));

            if (index === active) {
                return;
            }

            if (active !== -1) {
                columns[active].classList.remove('hc-chart-col--active');
            }

            active = index;
            columns[active].classList.add('hc-chart-col--active');
            output.textContent = columns[active].getAttribute('data-hc-chart-readout');
        }

        chart.addEventListener('focus', function() {
            if (active === -1) {
                show(columns.length - 1);
            }
        });

        chart.addEventListener('mouseover', function(event) {
            var column = event.target.closest('[data-hc-chart-readout]');

            if (column && chart.contains(column)) {
                show(columns.indexOf(column));
            }
        });

        chart.addEventListener('keydown', function(event) {
            // Alt, Ctrl and Meta with an arrow are browser and system shortcuts, such as Back.
            if (event.altKey || event.ctrlKey || event.metaKey) {
                return;
            }

            var step = getComputedStyle(chart).direction === 'rtl' ? -1 : 1;
            var current = active === -1 ? columns.length - 1 : active;

            switch (event.key) {
                case 'ArrowRight':
                    show(current + step);
                    break;
                case 'ArrowLeft':
                    show(current - step);
                    break;
                case 'Home':
                    show(0);
                    break;
                case 'End':
                    show(columns.length - 1);
                    break;
                default:
                    return;
            }

            event.preventDefault();
        });
    }

    // Set-up
    // -------------------------------------------------------------------------

    function within(root, selector) {
        var found = Array.prototype.slice.call(root.querySelectorAll(selector));

        if (root.matches && root.matches(selector)) {
            found.unshift(root);
        }

        return found;
    }

    function once(node, setUp, root) {
        if (node.hasAttribute('data-hc-ready')) {
            return;
        }

        node.setAttribute('data-hc-ready', '');
        setUp(node, root);
    }

    function initAll(root) {
        if (!root || !root.querySelectorAll) {
            return;
        }

        within(root, '[data-hc-trace]').forEach(function(node) {
            once(node, initTrace);
        });
        within(root, '[data-hc-copy-text]').forEach(function(node) {
            once(node, initCopy);
        });
        within(root, '[data-hc-rows-toggle]').forEach(function(node) {
            once(node, initRowsToggle, root);
        });
        within(root, '[data-hc-clamp-toggle]').forEach(function(node) {
            once(node, initClampToggle, root);
        });
        within(root, '[data-hc-chart]').forEach(function(node) {
            once(node, initChart);
        });
        within(root, '[data-hc-trace-link]').forEach(function(node) {
            once(node, initTraceLink);
        });
    }

    // Craft's header sticks to the top of the window and grows when the
    // heading or its buttons wrap, so in-page links stop under its measured
    // height rather than a fixed one.
    function initHeaderOffset() {
        var header = document.getElementById('header');

        if (!header) {
            return;
        }

        function update() {
            document.documentElement.style.setProperty('--hc-header-height', header.offsetHeight + 'px');
        }

        window.addEventListener('resize', update);
        update();
    }

    window.Hiccup = window.Hiccup || {};
    window.Hiccup.initTrace = initAll;
    window.Hiccup.refoldRows = refoldRows;

    function init() {
        initAll(document.body);
        initHeaderOffset();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
