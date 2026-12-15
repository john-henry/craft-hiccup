// The "Editor link" preference and the editor URLs built from it, and the
// fields on the settings screen's "Your editor link" tab, the one place the
// preference is set.
//
// The preference belongs to the person, so it is kept on their user account.
// A site can also set a default in config/hiccup.php, which applies to
// anyone without their own. The page hands over the one in effect as
// window.Hiccup.editorConfig: {preference, source, saveAction, settingsUrl},
// where source is 'user', 'site' or null, preference is null when source is,
// and settingsUrl is the "Your editor link" tab.
//
// A preference is {kind, template, from, to, project, distro}: kind is none,
// phpstorm, phpstorm-toolbox, vscode, vscode-wsl, cursor, cursor-wsl or
// custom; template is the custom URL with {file} and {line}; from and to map
// the server's path prefix to the local one (DDEV, Docker, WSL); project is
// the PhpStorm project name that JetBrains Toolbox links open; distro is the
// WSL distribution the WSL links open in.
//
// A preference found in this browser's localStorage under hiccup.editor
// is moved to the account: when the account has none and the browser's copy
// is valid, it is saved to the account, ahead of any site default, and the
// browser's copy removed once that save succeeds; when the account has one,
// the account wins and the browser's copy is removed.
//
// The checks here are the ones the server's EditorPreference model makes.
(function() {
    'use strict';

    var LEGACY_STORAGE_KEY = 'hiccup.editor';
    var CHANGE_EVENT = 'hiccup:editor-change';
    var KINDS = ['none', 'phpstorm', 'phpstorm-toolbox', 'vscode', 'vscode-wsl', 'cursor', 'cursor-wsl', 'custom'];
    var TEMPLATES = {
        phpstorm: 'phpstorm://open?file={file}&line={line}',
        vscode: 'vscode://file/{file}:{line}',
        cursor: 'cursor://file/{file}:{line}',
    };
    // The editor opens the file inside the WSL distribution, so {file} is the
    // Linux path there and starts with a slash.
    var WSL_TEMPLATES = {
        'vscode-wsl': 'vscode://vscode-remote/wsl+{distro}{file}:{line}',
        'cursor-wsl': 'cursor://vscode-remote/wsl+{distro}{file}:{line}',
    };
    // The editor each kind opens, as named on its Open button. A custom URL
    // could open anything, so it has no name.
    var NAMES = {
        phpstorm: 'PhpStorm',
        'phpstorm-toolbox': 'PhpStorm',
        vscode: 'VS Code',
        'vscode-wsl': 'VS Code',
        cursor: 'Cursor',
        'cursor-wsl': 'Cursor',
    };
    var DISTRO_PATTERN = /^[A-Za-z0-9._-]+$/;
    // Toolbox hands a jetbrains:// link to the IDE it names. It takes the
    // project's name and a path inside that project, so the path mapping
    // does not apply.
    var TOOLBOX = 'phpstorm-toolbox';
    var TOOLBOX_TEMPLATE = 'jetbrains://php-storm/navigate/reference?project={project}&path={path}:{line}';
    var PROJECT_PATTERN = /^[A-Za-z0-9 ._-]+$/;
    var MAX_PATH_LENGTH = 500;
    var MAX_NAME_LENGTH = 100;
    // An editor link opens an app, never a web page, a socket, a message or a
    // Windows search or diagnostic handler, and must not run script. The same
    // list as EditorPreference::BLOCKED_SCHEMES.
    var BLOCKED_SCHEMES = [
        'javascript', 'data', 'vbscript', 'http', 'https', 'file', 'blob', 'view-source',
        'ms-msdt', 'search-ms', 'search', 'ftp', 'ws', 'wss', 'mailto', 'tel', 'sms',
    ];
    var FIELDS = ['kind', 'template', 'from', 'to', 'project', 'distro'];
    var current = null;

    function t(message, params) {
        return Craft.t('hiccup', message, params);
    }

    function config() {
        return (window.Hiccup && window.Hiccup.editorConfig) || null;
    }

    // Where the preference is set, or null when the page did not say.
    function settingsUrl() {
        var cfg = config();

        return cfg && typeof cfg.settingsUrl === 'string' && cfg.settingsUrl !== '' ? cfg.settingsUrl : null;
    }

    function defaults() {
        return { kind: 'none', template: '', from: '', to: '', project: '', distro: '' };
    }

    // Unknown kinds read as none, and values that are not strings as ''.
    function normalise(stored) {
        if (!stored || typeof stored !== 'object') {
            return defaults();
        }

        var pref = defaults();

        FIELDS.forEach(function(name) {
            pref[name] = typeof stored[name] === 'string' ? stored[name].trim() : '';
        });

        if (KINDS.indexOf(pref.kind) === -1) {
            pref.kind = 'none';
        }

        return pref;
    }

    function read() {
        if (current === null) {
            var cfg = config();
            current = normalise(cfg ? cfg.preference : null);
        }

        return normalise(current);
    }

    function isSafeTemplate(template) {
        var scheme = /^([a-z][a-z0-9+.-]*):/i.exec(template.trim());

        return scheme !== null && BLOCKED_SCHEMES.indexOf(scheme[1].toLowerCase()) === -1 && template.indexOf('{file}') !== -1;
    }

    function isProjectName(project) {
        return PROJECT_PATTERN.test(project);
    }

    function isDistro(distro) {
        return DISTRO_PATTERN.test(distro);
    }

    function isWsl(kind) {
        return Object.prototype.hasOwnProperty.call(WSL_TEMPLATES, kind);
    }

    // The editor's name, or null for none and for a custom URL.
    function name(preference) {
        var pref = preference || read();

        return Object.prototype.hasOwnProperty.call(NAMES, pref.kind) ? NAMES[pref.kind] : null;
    }

    // The first thing wrong with a preference, as {field, message}, or null.
    function problem(pref) {
        if (KINDS.indexOf(pref.kind) === -1) {
            return { field: 'kind', message: t('Choose an editor.') };
        }

        var long = ['template', 'from', 'to'].filter(function(name) {
            return pref[name].length > MAX_PATH_LENGTH;
        }).concat(['project', 'distro'].filter(function(name) {
            return pref[name].length > MAX_NAME_LENGTH;
        }))[0];

        if (long) {
            return { field: long, message: t('This is too long.') };
        }

        if (pref.kind === 'custom' && !isSafeTemplate(pref.template)) {
            return {
                field: 'template',
                message: t('Enter a URL that starts with the editor’s scheme, such as myeditor://, and has {file} in it.', { file: '{file}' }),
            };
        }

        if (pref.kind === TOOLBOX && pref.project === '') {
            return { field: 'project', message: t('Enter the project’s name.') };
        }

        if (pref.kind === TOOLBOX && !isProjectName(pref.project)) {
            return { field: 'project', message: t('Use letters, digits, spaces, dots, dashes and underscores only.') };
        }

        if (isWsl(pref.kind) && pref.distro === '') {
            return { field: 'distro', message: t('Enter the WSL distribution name.') };
        }

        if (isWsl(pref.kind) && !isDistro(pref.distro)) {
            return { field: 'distro', message: t('Use letters, digits, dots, dashes and underscores only.') };
        }

        if (isWsl(pref.kind) && pref.to !== '' && pref.to.charAt(0) !== '/') {
            return { field: 'to', message: t('Use the path inside WSL, starting with /.') };
        }

        return null;
    }

    // Forward slashes and no trailing slash, so \\wsl.localhost\Ubuntu\site\,
    // C:\Sites\site and /var/www/html/ all join to a path with one separator.
    function normalisePrefix(prefix) {
        return prefix.trim().replace(/\\/g, '/').replace(/\/+$/, '');
    }

    function mapPath(file, preference) {
        var pref = preference || read();
        var normalised = file.replace(/\\/g, '/');
        var from = normalisePrefix(pref.from);

        if (from === '' || normalised.indexOf(from) !== 0) {
            return normalised;
        }

        var rest = normalised.slice(from.length);

        // /var/www/html must not match /var/www/html2.
        if (rest !== '' && rest.charAt(0) !== '/') {
            return normalised;
        }

        return normalisePrefix(pref.to) + rest;
    }

    // Each segment of a forward-slash path encoded on its own, so #, ? and %
    // in a folder or file name can't end the path or start a query. The
    // slashes stay, and so does a drive letter's colon (C:).
    function encodePath(file) {
        return file.split('/').map(function(segment) {
            return /^[A-Za-z]:$/.test(segment) ? segment : encodeURIComponent(segment);
        }).join('/');
    }

    // file is already absolute and mapped, as from mapPath().
    function url(file, line, preference) {
        var pref = preference || read();
        var template = pref.kind === 'custom' ? pref.template : TEMPLATES[pref.kind];

        if (!template || !isSafeTemplate(template)) {
            return null;
        }

        // PhpStorm takes the file as one query value, so its slashes are encoded too.
        var encoded = pref.kind === 'phpstorm' ? encodeURIComponent(file) : encodePath(file);

        return template.trim().split('{file}').join(encoded).split('{line}').join(String(line || 1));
    }

    // relative is the file's path inside the project on this server, with
    // forward slashes. A path that leaves the project gets no link.
    function toolboxUrl(relative, line, pref) {
        var path = (relative || '').replace(/\\/g, '/');

        if (!isProjectName(pref.project) || path === '' || /^(\/|[A-Za-z]:\/)/.test(path) || path.split('/').indexOf('..') !== -1) {
            return null;
        }

        return TOOLBOX_TEMPLATE
            .split('{project}').join(encodeURIComponent(pref.project))
            .split('{path}').join(path.split('/').map(encodeURIComponent).join('/'))
            .split('{line}').join(String(line || 1));
    }

    // file is the mapped path, which must be the Linux path inside WSL.
    function wslUrl(file, line, pref) {
        if (!isDistro(pref.distro) || file.charAt(0) !== '/') {
            return null;
        }

        return WSL_TEMPLATES[pref.kind]
            .split('{distro}').join(encodeURIComponent(pref.distro))
            .split('{file}').join(encodePath(file))
            .split('{line}').join(String(line || 1));
    }

    // The link for a frame: serverFile is its absolute path on this server,
    // relative its path inside the project.
    function link(serverFile, relative, line, preference) {
        var pref = preference || read();

        if (pref.kind === TOOLBOX) {
            return toolboxUrl(relative, line, pref);
        }

        if (isWsl(pref.kind)) {
            return wslUrl(mapPath(serverFile, pref), line, pref);
        }

        return url(mapPath(serverFile, pref), line, pref);
    }

    // The last folder of the local path when one is set, since that is the
    // folder PhpStorm opened, else of the server root.
    function defaultProject(pref, root) {
        var candidates = [pref.to, root];

        for (var i = 0; i < candidates.length; i++) {
            var name = normalisePrefix(candidates[i] || '').split('/').pop() || '';

            if (isProjectName(name)) {
                return name;
            }
        }

        return '';
    }

    function changed() {
        document.dispatchEvent(new CustomEvent(CHANGE_EVENT));
    }

    // Posts to an action as JSON. Resolves with the response data when it
    // succeeds; rejects with {field, message} for a refused value, or with
    // null for anything else.
    function post(action, body) {
        body.append(
            (window.Craft && window.Craft.csrfTokenName) || window.csrfTokenName,
            (window.Craft && window.Craft.csrfTokenValue) || window.csrfTokenValue
        );

        return fetch(Craft.getActionUrl(action), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            body: body,
        }).then(function(response) {
            return response
                .json()
                .catch(function() {
                    return {};
                })
                .then(function(data) {
                    if (!response.ok || !data.success) {
                        var field = data.errors ? Object.keys(data.errors)[0] : null;

                        throw field ? { field: field, message: data.errors[field] } : null;
                    }

                    return data;
                });
        });
    }

    // Takes the preference in effect from a response and tells the page.
    function apply(cfg, preference, source) {
        cfg.preference = preference ? normalise(preference) : null;
        cfg.source = source;
        current = normalise(cfg.preference);
        changed();

        return read();
    }

    // Saves to the account. Resolves with the saved preference; rejects as
    // post() does.
    function save(pref) {
        var cfg = config();

        if (!cfg || !cfg.saveAction) {
            return Promise.reject(null);
        }

        var body = new FormData();
        FIELDS.forEach(function(name) {
            body.append('editor[' + name + ']', pref[name]);
        });

        return post(cfg.saveAction, body).then(function(data) {
            return apply(cfg, data.preference, 'user');
        });
    }

    function removeLegacy() {
        try {
            window.localStorage.removeItem(LEGACY_STORAGE_KEY);
        } catch (e) {
            // Storage that can't be reached holds nothing to move.
        }
    }

    function moveLegacy() {
        var cfg = config();
        var raw;

        try {
            raw = window.localStorage.getItem(LEGACY_STORAGE_KEY);
        } catch (e) {
            return;
        }

        if (!cfg || raw === null) {
            return;
        }

        if (cfg.source === 'user') {
            removeLegacy();

            return;
        }

        var stored;

        try {
            stored = JSON.parse(raw);
        } catch (e) {
            stored = null;
        }

        var pref = normalise(stored);

        if (!stored || typeof stored !== 'object' || KINDS.indexOf(stored.kind) === -1 || problem(pref)) {
            return;
        }

        save(pref).then(removeLegacy, function() {});
    }

    // Fields
    // -------------------------------------------------------------------------

    // Shows the fields the chosen kind uses, inside container: each field
    // carries data-hc-editor-field with its name.
    function syncFields(container, kind) {
        var toolbox = kind === TOOLBOX;
        var wsl = isWsl(kind);
        var shown = { template: kind === 'custom', project: toolbox, from: !toolbox, to: !toolbox, distro: wsl };

        Object.keys(shown).forEach(function(name) {
            var field = container.querySelector('[data-hc-editor-field="' + name + '"]');

            if (field) {
                field.hidden = !shown[name];
            }
        });

        var toInstructions = container.querySelector('[data-hc-editor-field="to"] .instructions');

        if (toInstructions) {
            var paragraph = toInstructions.querySelector('p') || toInstructions;
            paragraph.textContent = wsl
                ? t('The project’s path inside WSL, such as /home/you/Code/project.')
                : t('Where the same folder sits on your computer, such as \\\\wsl.localhost\\Ubuntu\\home\\you\\site or C:\\Sites\\site. Leave both paths blank to keep paths as they are.');
        }
    }

    // The settings screen's "Your editor link" tab.
    function initSettings() {
        var container = document.querySelector('[data-hc-editor-fields]');

        if (!container) {
            return;
        }

        var root = container.getAttribute('data-hc-root') || '';
        var kind = container.querySelector('[name="editor[kind]"]');
        var from = container.querySelector('[name="editor[from]"]');
        var to = container.querySelector('[name="editor[to]"]');
        var project = container.querySelector('[name="editor[project]"]');
        var useRoot = container.querySelector('[data-hc-use-root]');

        if (useRoot && from) {
            useRoot.hidden = false;
            useRoot.addEventListener('click', function() {
                from.value = root;
                from.focus();
            });
        }

        if (!kind) {
            return;
        }

        function sync() {
            if (kind.value === TOOLBOX && project && project.value.trim() === '') {
                project.value = defaultProject({ to: to ? to.value : '' }, root);
            }

            syncFields(container, kind.value);
        }

        kind.addEventListener('change', sync);
        sync();
    }

    window.Hiccup = window.Hiccup || {};
    // Each builder takes an optional preference in place of the account's.
    // A save, such as the move from localStorage, fires hiccup:editor-change
    // on document.
    window.Hiccup.editor = {
        read: read,
        name: name,
        mapPath: mapPath,
        url: url,
        link: link,
        problem: problem,
        blockedSchemes: BLOCKED_SCHEMES.slice(),
        save: save,
        settingsUrl: settingsUrl,
    };

    function init() {
        moveLegacy();
        initSettings();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
