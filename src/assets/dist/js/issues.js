// Error page buttons: "Create GitHub issue" opens an editable preview of the
// issue and posts it; "Copy for AI" fetches the prompt the server builds and
// puts it on the clipboard. Neither builds any error text itself. "Resolve
// with a note…" in the Resolve menu opens the note form in a modal.
(function() {
    'use strict';

    function t(message, params) {
        return Craft.t('hiccup', message, params);
    }

    function csrf() {
        return {
            name: (window.Craft && window.Craft.csrfTokenName) || window.csrfTokenName,
            value: (window.Craft && window.Craft.csrfTokenValue) || window.csrfTokenValue,
        };
    }

    // A refusal rejects with the server's message, and keeps the rest of its answer on `data`.
    function readJson(response) {
        return response
            .json()
            .catch(function() {
                return {};
            })
            .then(function(data) {
                if (!response.ok || !data.success) {
                    var error = new Error(data.error || data.message || t('Something went wrong. Try again.'));
                    error.data = data;
                    throw error;
                }

                return data;
            });
    }

    function getJson(action, params) {
        return fetch(Craft.getActionUrl(action, params), {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        }).then(readJson);
    }

    function postJson(action, fields) {
        var body = new FormData();
        var token = csrf();

        Object.keys(fields).forEach(function(name) {
            if (Array.isArray(fields[name])) {
                fields[name].forEach(function(value) {
                    body.append(name + '[]', value);
                });

                return;
            }

            body.append(name, fields[name]);
        });
        body.append(token.name, token.value);

        return fetch(Craft.getActionUrl(action), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            body: body,
        }).then(readJson);
    }

    function setBusy(button, busy) {
        button.disabled = busy;
        button.classList.toggle('loading', busy);
    }

    function openModal(container, trigger, onClose) {
        var modal = new Garnish.Modal(container, {
            triggerElement: trigger,
            onFadeOut: function() {
                try {
                    if (onClose) {
                        onClose();
                    }
                } finally {
                    modal.destroy();
                }
            },
        });

        return modal;
    }

    // Create GitHub issue
    // -------------------------------------------------------------------------

    var VISIBILITY_TEXT = {
        public: 'Public repository',
        private: 'Private repository',
        internal: 'Internal repository',
    };

    // The modal is cloned from a <template>. Craft's selectize and button
    // group macros set their fields up with inline JS that cannot reach
    // template content, so the template drops that JS. The Labels field is set
    // up here on the clone, with the options the template rendered and the
    // plugins, item markup and ARIA copying Craft's macro uses for a multi
    // field. The Write and Preview buttons keep the button group's markup and
    // `aria-pressed`, and are switched here.
    function labelHtml(data, isNew) {
        return '<div class="flex flex-nowrap"><span>' + Craft.escapeHtml(data.text) + '</span>'
            + (isNew ? ' <span class="light hc-issue-new-label">' + Craft.escapeHtml(t('new label')) + '</span>' : '')
            + '</div>';
    }

    function initLabels(select, isNew) {
        var options;

        try {
            options = JSON.parse(select.getAttribute('data-hc-selectize') || '{}');
        } catch (e) {
            options = {};
        }

        window.jQuery(select).selectize(Object.assign({
            dropdownParent: 'body',
            plugins: ['auto_position', 'selectize-plugin-a11y', 'remove_button'],
            searchField: ['text', 'value'],
            selectOnTab: false,
            render: {
                option: function(data) {
                    return '<div class="option" role="option">' + labelHtml(data, false) + '</div>';
                },
                item: function(data) {
                    return '<div class="item">' + labelHtml(data, isNew(data.value)) + '</div>';
                },
            },
            onInitialize: function() {
                var input = this.$control_input[0];

                Array.prototype.forEach.call(select.attributes, function(attr) {
                    if (attr.name.indexOf('aria-') === 0) {
                        input.setAttribute(attr.name, attr.value);
                    }
                });
            },
        }, options));

        return select.selectize;
    }

    function setLabels(selectize, list) {
        selectize.clear(true);
        list.split(',').map(function(label) {
            return label.trim();
        }).filter(Boolean).forEach(function(label) {
            selectize.addOption({ value: label, text: label });
            selectize.addItem(label, true);
        });
    }

    // The hint is its own element, so it reaches the accessible name without being shown or read as markup.
    function newTabHint() {
        var hint = document.createElement('span');
        hint.className = 'visually-hidden';
        hint.textContent = ' ' + t('(opens in a new tab)');

        return hint;
    }

    function issueLink(issue, button) {
        var link = document.createElement('a');
        var inner = document.createElement('div');
        var label = document.createElement('div');
        var icon = button.querySelector('.cp-icon');
        link.className = 'btn';
        link.href = issue.url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        inner.className = 'inline-flex gap-xs';
        label.className = 'label';
        label.textContent = t('View issue #{number}', { number: issue.number });
        label.appendChild(newTabHint());

        // The Create button already carries the GitHub icon.
        if (icon) {
            inner.appendChild(icon.cloneNode(true));
        }

        inner.appendChild(label);
        link.appendChild(inner);

        return link;
    }

    function noticeLink(issue) {
        var link = document.createElement('a');
        link.href = issue.url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.textContent = t('Open issue #{number} on GitHub', { number: issue.number });
        link.appendChild(newTabHint());

        return link;
    }

    function openIssueModal(button) {
        var template = document.getElementById('hc-issue-template');

        if (!template) {
            return;
        }

        var form = template.content.firstElementChild.cloneNode(true);
        var errorId = button.getAttribute('data-error-id');
        var title = form.querySelector('[name="title"]');
        var body = form.querySelector('[name="body"]');
        var labels = form.querySelector('#hc-issue-labels');
        // By id: Craft's checkbox macro puts a hidden input with the same name first.
        var includeFrames = form.querySelector('#hc-issue-frames');
        var includeMessage = form.querySelector('#hc-issue-message');
        var includeCode = form.querySelector('#hc-issue-code');
        var message = form.querySelector('[data-hc-issue-message]');
        var visibility = form.querySelector('[data-hc-issue-visibility]');
        var labelsNote = form.querySelector('[data-hc-issue-labels-note]');
        var stale = form.querySelector('[data-hc-issue-stale]');
        var regenerate = form.querySelector('[data-hc-issue-regenerate]');
        var preview = form.querySelector('[data-hc-issue-preview]');
        var modeButtons = Array.prototype.slice.call(form.querySelectorAll('[data-hc-issue-mode]'));
        var errorText = form.querySelector('[data-hc-issue-error]');
        var status = form.querySelector('[data-hc-issue-status]');
        var cancel = form.querySelector('[data-hc-issue-cancel]');
        var submit = form.querySelector('button[type="submit"]');
        var lastDraftBody = null;
        var labelsInput = null;
        var knownLabels = null;
        var submitting = false;
        var previewRequest = 0;

        function isNewLabel(label) {
            return Array.isArray(knownLabels) && knownLabels.indexOf(String(label).toLowerCase()) === -1;
        }

        function showError(text) {
            errorText.textContent = text;
            errorText.classList.remove('hidden');
        }

        function announce(text) {
            status.textContent = text;
        }

        function isEdited() {
            return lastDraftBody !== null && body.value !== lastDraftBody;
        }

        function updateLabelsNote() {
            var text = '';

            if (knownLabels === null) {
                text = t('Labels the repository doesn’t have will be created.');
            } else if (labelsInput.items.some(isNewLabel)) {
                text = t('Creating the issue adds the new labels to the repository.');
            }

            labelsNote.textContent = text;
            labelsNote.hidden = text === '';
        }

        function setMode(mode) {
            modeButtons.forEach(function(modeButton) {
                var active = modeButton.getAttribute('data-hc-issue-mode') === mode;
                modeButton.classList.toggle('active', active);
                modeButton.setAttribute('aria-pressed', active ? 'true' : 'false');
            });

            body.hidden = mode === 'preview';
            preview.hidden = mode !== 'preview';

            if (mode !== 'preview') {
                previewRequest++;

                return;
            }

            // The server renders the body exactly as a create would read it, with HTML, images and unsafe links made inert.
            var request = ++previewRequest;
            preview.textContent = t('Loading preview…');

            postJson('hiccup/issues/preview', { body: body.value })
                .then(function(data) {
                    if (request === previewRequest) {
                        preview.innerHTML = data.html || '<p class="light">' + Craft.escapeHtml(t('Nothing to preview.')) + '</p>';
                    }
                })
                .catch(function(e) {
                    if (request === previewRequest) {
                        preview.textContent = e.message;
                    }
                });
        }

        function loadDraft(replaceTitle) {
            errorText.classList.add('hidden');
            setBusy(submit, true);

            return getJson('hiccup/issues/draft', {
                id: errorId,
                includeFrames: includeFrames.checked ? 1 : 0,
                includeMessage: includeMessage.checked ? 1 : 0,
                includeCode: includeCode.checked ? 1 : 0,
            })
                .then(function(draft) {
                    if (replaceTitle) {
                        title.value = draft.title;
                        setLabels(labelsInput, draft.labels);
                        updateLabelsNote();
                    }

                    body.value = draft.body;
                    lastDraftBody = draft.body;
                    stale.hidden = true;
                    message.textContent = draft.message;
                    message.classList.toggle('hidden', draft.message === '');
                    setBusy(submit, false);

                    if (!replaceTitle) {
                        announce(t('Body updated.'));
                    }

                    if (!preview.hidden) {
                        setMode('preview');
                    }
                })
                .catch(function(e) {
                    showError(e.message);
                    setBusy(submit, false);
                });
        }

        function loadRepository() {
            getJson('hiccup/issues/repository')
                .catch(function() {
                    return { visibility: null, labels: null };
                })
                .then(function(info) {
                    visibility.textContent = t(VISIBILITY_TEXT[info.visibility] || 'Visibility unknown');
                    knownLabels = Array.isArray(info.labels)
                        ? info.labels.map(function(label) {
                            return String(label).toLowerCase();
                        })
                        : null;

                    if (!labelsInput) {
                        return;
                    }

                    labelsInput.clearCache();
                    labelsInput.items.slice().forEach(function(label) {
                        labelsInput.updateOption(label, labelsInput.options[label]);
                    });
                    updateLabelsNote();
                });
        }

        // An option rebuilds the body only while it is the body last drafted, so edits are never thrown away.
        function redraft() {
            if (isEdited()) {
                stale.hidden = false;
                announce(t('You’ve edited the body, so it wasn’t rebuilt for the options you changed.'));

                return;
            }

            loadDraft(false);
        }

        function setSubmitting(busy) {
            submitting = busy;
            setBusy(submit, busy);
            cancel.disabled = busy;
            regenerate.disabled = busy;
            modeButtons.forEach(function(modeButton) {
                modeButton.disabled = busy;
            });
        }

        function showIssue(issue) {
            // A tracker address that could not be stored comes back as null;
            // the reloaded page shows the issue by number instead.
            if (!issue.url) {
                window.location.reload();

                return false;
            }

            var link = issueLink(issue, button);
            button.replaceWith(link);
            modal.settings.triggerElement = link;
            modal.hide();

            return true;
        }

        includeFrames.addEventListener('change', redraft);
        includeMessage.addEventListener('change', redraft);
        includeCode.addEventListener('change', redraft);

        body.addEventListener('input', function() {
            if (!isEdited()) {
                stale.hidden = true;
            }
        });

        regenerate.addEventListener('click', function() {
            loadDraft(false);
        });

        modeButtons.forEach(function(modeButton) {
            modeButton.addEventListener('click', function() {
                if (modeButton.getAttribute('aria-pressed') !== 'true') {
                    setMode(modeButton.getAttribute('data-hc-issue-mode'));
                }
            });
        });

        cancel.addEventListener('click', function() {
            modal.hide();
        });

        form.addEventListener('submit', function(event) {
            event.preventDefault();

            if (submitting) {
                return;
            }

            errorText.classList.add('hidden');
            setSubmitting(true);
            announce(t('Creating the issue…'));

            postJson('hiccup/issues/create', {
                id: errorId,
                title: title.value,
                body: body.value,
                labels: labelsInput.items.slice(),
            })
                .then(function(issue) {
                    if (showIssue(issue)) {
                        Craft.cp.displaySuccess(issue.message, { details: noticeLink(issue) });
                    }
                })
                .catch(function(e) {
                    setSubmitting(false);
                    announce('');

                    if (e.data && e.data.number) {
                        if (showIssue(e.data)) {
                            Craft.cp.displayNotice(e.message, { details: noticeLink(e.data) });
                        }

                        return;
                    }

                    showError(e.message);
                });
        });

        // Destroying selectize takes its dropdown out of <body> and drops its document listeners.
        var modal = openModal(form, button, function() {
            labelsInput.destroy();
        });
        labelsInput = initLabels(labels, isNewLabel);
        labelsInput.on('change', updateLabelsNote);
        loadRepository();
        loadDraft(true);
    }

    // Copy for AI
    // -------------------------------------------------------------------------

    function showCopyFallback(text, trigger) {
        var form = document.createElement('div');
        form.className = 'modal hc-copy-modal';
        form.setAttribute('role', 'dialog');
        form.setAttribute('aria-labelledby', 'hc-copy-heading');

        var header = document.createElement('div');
        header.className = 'header';
        var heading = document.createElement('h1');
        heading.id = 'hc-copy-heading';
        heading.textContent = t('Copy for AI');
        header.appendChild(heading);

        var bodyEl = document.createElement('div');
        bodyEl.className = 'body';
        var note = document.createElement('p');
        note.id = 'hc-copy-note';
        note.textContent = t('Your browser would not copy it for you. Select the text below and copy it.');
        var textarea = document.createElement('textarea');
        textarea.className = 'text fullwidth code';
        textarea.rows = 16;
        textarea.readOnly = true;
        textarea.value = text;
        textarea.setAttribute('aria-describedby', 'hc-copy-note');
        textarea.setAttribute('aria-label', t('Prompt for an AI tool'));
        bodyEl.appendChild(note);
        bodyEl.appendChild(textarea);

        var footer = document.createElement('div');
        footer.className = 'footer';
        var buttons = document.createElement('div');
        buttons.className = 'buttons right';
        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn';
        close.textContent = t('Close');
        buttons.appendChild(close);
        footer.appendChild(buttons);

        form.appendChild(header);
        form.appendChild(bodyEl);
        form.appendChild(footer);

        var modal = openModal(form, trigger);
        close.addEventListener('click', function() {
            modal.hide();
        });
        textarea.focus();
        textarea.select();
    }

    // The part names come from the server in a fixed order; each is translated on its own.
    function copiedNotice(included) {
        if (!Array.isArray(included) || !included.length) {
            return t('Copied');
        }

        return t('Copied: {parts}', {
            parts: included
                .map(function(part) {
                    return t(part);
                })
                .join(', '),
        });
    }

    function copyForAi(button) {
        setBusy(button, true);

        var params = { id: button.getAttribute('data-error-id') };
        var occurrenceId = button.getAttribute('data-occurrence-id');

        if (occurrenceId) {
            params.occurrence = occurrenceId;
        }

        getJson('hiccup/issues/ai-prompt', params)
            .then(function(data) {
                setBusy(button, false);

                if (!navigator.clipboard || !window.isSecureContext) {
                    showCopyFallback(data.text, button);

                    return;
                }

                return navigator.clipboard.writeText(data.text).then(
                    function() {
                        Craft.cp.displayNotice(copiedNotice(data.included));
                    },
                    function() {
                        showCopyFallback(data.text, button);
                    }
                );
            })
            .catch(function(e) {
                setBusy(button, false);
                Craft.cp.displayError(e.message);
            });
    }

    // Resolve with a note
    // -------------------------------------------------------------------------

    // The note's limit is in its description from the start. The visible
    // count of characters left appears only once the note is near the limit,
    // and a screen reader hears the count once typing pauses rather than on
    // every key.
    var NOTE_STATUS_DELAY = 1000;

    function initNoteCounter(container) {
        var counter = container.querySelector('[data-hc-note-counter]');
        var status = container.querySelector('[data-hc-note-status]');
        var textarea = counter ? document.getElementById(counter.getAttribute('data-hc-note-counter')) : null;

        if (!counter || !textarea) {
            return;
        }

        var from = parseInt(counter.getAttribute('data-hc-note-from'), 10);
        var max = parseInt(textarea.getAttribute('maxlength'), 10);
        var timer = null;

        function update() {
            var length = textarea.value.length;
            var text = length > from ? t('Characters left: {count}', { count: Math.max(max - length, 0).toLocaleString() }) : '';

            counter.textContent = text;
            counter.hidden = text === '';
            window.clearTimeout(timer);
            timer = window.setTimeout(function() {
                if (status) {
                    status.textContent = text;
                }
            }, NOTE_STATUS_DELAY);
        }

        textarea.addEventListener('input', update);
        update();
    }

    // The menu item links to the page with the note form inline, which is what
    // a browser without JavaScript gets. Here the same form is cloned from a
    // <template> into a modal and posts as an ordinary form. The menu item is
    // the modal's trigger: once the menu has closed, Garnish returns focus to
    // the button that opens the menu.
    function openResolveModal(item) {
        var template = document.getElementById('hc-resolve-template');

        if (!template) {
            return false;
        }

        var form = template.content.firstElementChild.cloneNode(true);
        var submit = form.querySelector('button[type="submit"]');
        var modal = openModal(form, item);

        initNoteCounter(form);

        form.querySelector('[data-hc-resolve-cancel]').addEventListener('click', function() {
            modal.hide();
        });

        form.addEventListener('submit', function() {
            submit.classList.add('loading');
        });

        return true;
    }

    document.querySelectorAll('.hc-resolve-inline').forEach(initNoteCounter);

    document.addEventListener('click', function(event) {
        var resolveNote = event.target.closest('[data-hc-resolve-note]');

        if (resolveNote) {
            if (openResolveModal(resolveNote)) {
                event.preventDefault();
            }

            return;
        }

        var create = event.target.closest('[data-hc-create-issue]');

        if (create) {
            event.preventDefault();
            openIssueModal(create);

            return;
        }

        var copy = event.target.closest('[data-hc-copy-ai]');

        if (copy) {
            event.preventDefault();
            copyForAi(copy);
        }
    });
})();
