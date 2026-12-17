<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use Closure;
use Craft;
use craft\base\PluginInterface;
use craft\web\View;
use ReflectionClass;
use Throwable;
use yii\base\Module;

/**
 * Works out which plugin or module an error belongs to.
 *
 * Plugins are matched by the folder their code lives in, so a plugin installed
 * under `vendor/` and one linked in from `plugins/` are both found. Both the
 * path as written and its symlink-resolved form are matched, because PHP
 * reports the resolved path in stack traces. Craft lists a plugin only once
 * its `init()` has returned, so while plugins are loading, the enabled
 * plugins it has not listed yet are found from its Composer plugin info,
 * and an error raised in a plugin's own `init()` is still that plugin's.
 * Modules are matched by the
 * folder of every configured module, loaded or not, the deepest first, so a
 * module whose class is `modules/Module.php` owns `modules/services/` too,
 * while one in `modules/site-logic/` keeps its own folder. A
 * `modules/<name>/` folder that no configured module claims as closely is
 * `module:<name>` only when it holds a module class of its own. Which
 * modules a request happened to load never changes the answer, so the
 * control panel and the console agree. A path's `.` and `..` segments
 * are collapsed before it is matched, so `..` cannot step out of a plugin's
 * folder while the path still starts with it; a path whose `..` climbs above
 * its own start belongs to nobody.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class PluginAttribution
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int The most PHP files read from one `modules/<name>/` folder when looking for a module class.
     */
    private const MAX_MODULE_FILES = 50;

    /**
     * @var int The most bytes read from each of those files.
     */
    private const MAX_MODULE_FILE_BYTES = 65536;

    // =========================================================================
    // Static Properties
    // =========================================================================

    /**
     * @var array<int, array{string, string}>|null Folder prefix and plugin handle pairs, built on first use.
     */
    private static ?array $_folders = null;

    /**
     * @var array<string, bool> Whether each `modules/<name>` folder holds a module class, keyed by name.
     */
    private static array $_moduleClassFolders = [];

    /**
     * @var array<int, array{string, string}>|null Folder prefix and `module:<id>` pairs, built on first use.
     */
    private static ?array $_modules = null;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the owner of the first stack frame that sits in a plugin or module.
     *
     * Frames are read from the innermost out. Frames with no file are skipped.
     *
     * @param array<int, array<string, mixed>> $frames The frames, each with a `file` key.
     * @return string|null A plugin handle, `module:<name>`, or null when no frame belongs to either.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function forFrames(array $frames): ?string
    {
        return self::firstOwned($frames)['owner'] ?? null;
    }

    /**
     * Returns the first stack frame that sits in a plugin or module, with its owner.
     *
     * Frames are read from the innermost out. Frames with no file are
     * skipped. A `templates:<name>` frame is owned by the plugin whose
     * template the name resolves to, as [[resolveTemplate()]] finds it. A
     * template that does not resolve, or fails to, belongs to nobody.
     *
     * @param array<int, array<string, mixed>> $frames The frames, each with a `file` key.
     * @return array{owner: string, index: int}|null The owner and the frame's key, or null when no frame belongs to a plugin or module.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function firstOwned(array $frames): ?array
    {
        try {
            $root = self::_normalise((string)Craft::getAlias('@root'));
            $realRoot = self::_normalise((string)realpath($root));
            $modules = self::_moduleFolders($root, $realRoot);

            foreach ($frames as $index => $frame) {
                $owner = self::_ownerOfFrame(self::_normalise((string)($frame['file'] ?? '')), $root, $realRoot, $modules);

                if ($owner !== null) {
                    return ['owner' => $owner, 'index' => (int)$index];
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Returns the owner of one file, when it sits in a plugin or module.
     *
     * A `templates:<name>` file is resolved as [[firstOwned()]] describes.
     *
     * @param string $file The file, relative to the project root or absolute, or `templates:<name>`.
     * @return string|null A plugin handle, `module:<name>`, or null when the file belongs to neither.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function forFile(string $file): ?string
    {
        try {
            $root = self::_normalise((string)Craft::getAlias('@root'));
            $realRoot = self::_normalise((string)realpath($root));

            return self::_ownerOfFrame(self::_normalise($file), $root, $realRoot, self::_moduleFolders($root, $realRoot));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Returns the handle of the plugin a log category belongs to, if it is an installed plugin.
     *
     * A category is a plugin's handle, or the name of a class or method in its
     * namespace, as `__METHOD__` gives. The longest namespace wins, so
     * `craft\commerce\stripe\…` is not put down to Commerce.
     *
     * @param string $category The log category.
     * @return string|null The handle, or null when it belongs to no installed plugin.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function forLogCategory(string $category): ?string
    {
        if (in_array($category, self::pluginHandles(), true)) {
            return $category;
        }

        $owner = null;
        $length = 0;

        foreach (self::pluginNamespaces() as $handle => $namespace) {
            if (strlen($namespace) > $length && str_starts_with($category, $namespace)) {
                $owner = (string)$handle;
                $length = strlen($namespace);
            }
        }

        return $owner;
    }

    /**
     * Returns the handle of every enabled plugin, including any still being loaded.
     *
     * @return string[]
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function pluginHandles(): array
    {
        try {
            return array_map('strval', array_keys(self::_pluginBases()));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Returns the namespace of every enabled plugin's main class, by handle, including any still being loaded.
     *
     * Each one ends in a backslash. A plugin whose class has no namespace is left out.
     *
     * @return array<string, string>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function pluginNamespaces(): array
    {
        try {
            $plugins = Craft::$app->getPlugins();
            $loaded = $plugins->getAllPlugins();
            $info = $plugins->getComposerPluginInfo() ?? [];
            $namespaces = [];

            foreach (self::pluginHandles() as $handle) {
                $class = isset($loaded[$handle]) ? $loaded[$handle]::class : ($info[$handle]['class'] ?? null);
                $end = is_string($class) ? strrpos($class, '\\') : false;

                if ($end !== false) {
                    $namespaces[$handle] = substr($class, 0, $end + 1);
                }
            }

            return $namespaces;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Returns every installed plugin's folder, relative to the project root, as written and symlink-resolved.
     *
     * Folders outside the project stay absolute.
     *
     * @return string[]
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function pluginPaths(): array
    {
        try {
            $root = self::_normalise((string)Craft::getAlias('@root'));
            $realRoot = self::_normalise((string)realpath($root));

            return array_values(array_unique(array_column(self::_pluginFolders($root, $realRoot), 0)));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Forgets the plugin and module folders, so the next lookup reads them again.
     *
     * @return void
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function reset(): void
    {
        self::$_folders = null;
        self::$_modules = null;
        self::$_moduleClassFolders = [];
    }

    /**
     * Returns the file a template name resolves to, as a site template first, then a control panel one.
     *
     * Each mode is tried from its own templates folder, so the answer does not
     * depend on the folder the view happens to be rendering from. The view's
     * template mode and templates path are put back afterwards. Resolving can
     * run inside error handling, so any failure counts as no file.
     *
     * @param string $name The template name.
     * @return string|null The normalised path, or null when the name does not resolve.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function resolveTemplate(string $name): ?string
    {
        if ($name === '' || str_contains($name, '..')) {
            return null;
        }

        try {
            $view = Craft::$app->getView();
            $paths = Craft::$app->getPath();
            $mode = $view->getTemplateMode();
            $templatesPath = $view->getTemplatesPath();
        } catch (Throwable) {
            return null;
        }

        try {
            foreach ([View::TEMPLATE_MODE_SITE => $paths->getSiteTemplatesPath(), View::TEMPLATE_MODE_CP => $paths->getCpTemplatesPath()] as $tryMode => $tryPath) {
                try {
                    $view->setTemplateMode($tryMode);
                    $view->setTemplatesPath($tryPath);
                    $path = $view->resolveTemplate($name);
                } catch (Throwable) {
                    $path = false;
                }

                if (is_string($path)) {
                    return self::_normalise($path);
                }
            }
        } catch (Throwable) {
            return null;
        } finally {
            try {
                $view->setTemplateMode($mode);
                $view->setTemplatesPath($templatesPath);
            } catch (Throwable) {
                // The view is left as the last mode tried; nothing more can be done inside error handling.
            }
        }

        return null;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Collapses the `.` and `..` segments of a normalised path, without looking at the disk.
     *
     * A leading `/` or drive letter is kept.
     *
     * @param string $path The normalised path.
     * @return string|null The collapsed path, or null when a `..` climbs above the path's start.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _collapse(string $path): ?string
    {
        $prefix = preg_match('#^(?:[A-Za-z]:)?/#', $path, $matches) === 1 ? $matches[0] : '';
        $segments = [];

        foreach (explode('/', substr($path, strlen($prefix))) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment !== '..') {
                $segments[] = $segment;

                continue;
            }

            if ($segments === []) {
                return null;
            }

            array_pop($segments);
        }

        return $prefix . implode('/', $segments);
    }

    /**
     * Returns whether a `modules/<name>` folder holds a module class of its own.
     *
     * The PHP files directly in the folder are read, up to a limit, for a
     * class that extends a class whose name ends in `Module`. Subfolders are
     * not read, so a folder whose module class sits deeper belongs to the
     * configured module around it, if any. The folder's files are listed, not
     * matched by a pattern, so a name holding `*`, `?` or `[` is read as
     * written. The answer is kept for the rest of the request.
     *
     * @param string $root The normalised project root.
     * @param string $name The folder name under `modules/`.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _holdsModuleClass(string $root, string $name): bool
    {
        if (isset(self::$_moduleClassFolders[$name])) {
            return self::$_moduleClassFolders[$name];
        }

        $found = false;
        $folder = $root . '/modules/' . $name;
        $names = is_dir($folder) ? scandir($folder) : false;
        $files = array_filter($names ?: [], fn(string $file) => str_ends_with($file, '.php') && is_file($folder . '/' . $file));

        foreach (array_slice($files, 0, self::MAX_MODULE_FILES) as $file) {
            $code = file_get_contents($folder . '/' . $file, false, null, 0, self::MAX_MODULE_FILE_BYTES);

            if (is_string($code) && preg_match('/\bclass\s+\w+\s+extends\s+[\\\\\w]*Module\b/', $code) === 1) {
                $found = true;

                break;
            }
        }

        return self::$_moduleClassFolders[$name] = $found;
    }

    /**
     * Returns the folder a module's config entry points at, without creating the module.
     *
     * A loaded module gives its base path. A config array gives its
     * `basePath`, when set, or else the folder of its `class`, as Yii's
     * default base path is; a class name does the same.
     *
     * @param mixed $entry The entry from the application's module list.
     * @return string|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _moduleBase(mixed $entry): ?string
    {
        if ($entry instanceof Module) {
            return $entry->getBasePath();
        }

        if ($entry instanceof Closure) {
            return null;
        }

        if (is_array($entry) && is_string($entry['basePath'] ?? null)) {
            $base = Craft::getAlias($entry['basePath'], false);

            return is_string($base) ? $base : null;
        }

        $class = is_array($entry) ? ($entry['class'] ?? null) : $entry;

        if (!is_string($class) || !class_exists($class) || !is_subclass_of($class, Module::class) || is_subclass_of($class, PluginInterface::class)) {
            return null;
        }

        $file = (new ReflectionClass($class))->getFileName();

        return $file === false ? null : dirname($file);
    }

    /**
     * Returns the folder of every configured module that is the site's own code, longest first.
     *
     * Modules are read from the application's module list, loaded or only
     * configured, and none is created here. Plugins, and modules whose folder
     * is under `vendor/`, outside the project or the project root itself, are
     * left out. Each folder is listed as written and symlink-resolved. The
     * list is built once per request.
     *
     * @param string $root The normalised project root.
     * @param string $realRoot The project root with symlinks resolved.
     * @return array<int, array{string, string}> Folder prefix and `module:<id>` pairs.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _moduleFolders(string $root, string $realRoot): array
    {
        if (self::$_modules !== null) {
            return self::$_modules;
        }

        $folders = [];

        foreach (Craft::$app->getModules() as $id => $entry) {
            if (!is_string($id) || $id === '' || $entry instanceof PluginInterface) {
                continue;
            }

            try {
                $base = self::_moduleBase($entry);
            } catch (Throwable) {
                $base = null;
            }

            if ($base === null) {
                continue;
            }

            $real = realpath($base);
            $candidates = [self::_relativeTo(self::_normalise($base), $root)];

            if ($real !== false) {
                $candidates[] = self::_relativeTo(self::_normalise($real), $realRoot);
            }

            foreach (array_unique($candidates) as $folder) {
                if ($folder === '' || str_starts_with($folder, 'vendor/') || str_starts_with($folder, '/') || preg_match('#^[A-Za-z]:/#', $folder) === 1) {
                    continue;
                }

                $folders[] = [$folder, 'module:' . $id];
            }
        }

        usort($folders, fn(array $a, array $b) => strlen($b[0]) <=> strlen($a[0]));

        return self::$_modules = $folders;
    }

    /**
     * Finds the owner of one file, after collapsing its `.` and `..` segments.
     *
     * Plugin folders are matched first, then the folders of configured
     * modules, the longest first. A `modules/<name>/` folder that holds its
     * own module class wins over a configured module folder above it.
     *
     * @param string $file The normalised file path, relative to the project or absolute.
     * @param string $root The normalised project root.
     * @param string $realRoot The project root with symlinks resolved.
     * @param array<int, array{string, string}> $modules Module folders, from [[_moduleFolders()]].
     * @return string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _ownerOf(string $file, string $root, string $realRoot, array $modules): ?string
    {
        $file = self::_collapse($file);

        if ($file === null || $file === '') {
            return null;
        }

        $candidates = [self::_relativeTo($file, $root)];

        $absolute = str_starts_with($file, '/') || preg_match('#^[A-Za-z]:/#', $file) === 1
            ? $file
            : $root . '/' . $file;
        $real = realpath($absolute);

        if ($real !== false) {
            $candidates[] = self::_relativeTo(self::_normalise($real), $realRoot);
        }

        foreach (array_unique($candidates) as $candidate) {
            foreach (self::_pluginFolders($root, $realRoot) as [$folder, $owner]) {
                if (str_starts_with($candidate, $folder . '/')) {
                    return $owner;
                }
            }

            $owner = self::_moduleOwnerOf($candidate, $root, $modules);

            if ($owner !== null) {
                return $owner;
            }
        }

        return null;
    }

    /**
     * Finds the module that owns a project-relative path, as [[_ownerOf()]] describes.
     *
     * @param string $candidate The path, relative to the project root.
     * @param string $root The normalised project root.
     * @param array<int, array{string, string}> $modules Module folders, from [[_moduleFolders()]].
     * @return string|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _moduleOwnerOf(string $candidate, string $root, array $modules): ?string
    {
        $match = null;

        foreach ($modules as $module) {
            if (str_starts_with($candidate, $module[0] . '/')) {
                $match = $module;

                break;
            }
        }

        if (
            preg_match('#^(modules/([^/]+))/#', $candidate, $matches) === 1
            && strlen($matches[1]) > strlen($match[0] ?? '')
            && self::_holdsModuleClass($root, $matches[2])
        ) {
            return 'module:' . $matches[2];
        }

        return $match[1] ?? null;
    }

    /**
     * Finds the owner of one frame's file, resolving a `templates:<name>` file to the template it names.
     *
     * @param string $file The normalised file, or `templates:<name>`.
     * @param string $root The normalised project root.
     * @param string $realRoot The project root with symlinks resolved.
     * @param array<int, array{string, string}> $modules Module folders, from [[_moduleFolders()]].
     * @return string|null
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _ownerOfFrame(string $file, string $root, string $realRoot, array $modules): ?string
    {
        if (str_starts_with($file, 'templates:')) {
            $file = self::resolveTemplate(substr($file, strlen('templates:')));
        }

        return $file === null || $file === '' ? null : self::_ownerOf($file, $root, $realRoot, $modules);
    }

    /**
     * Returns the base path of every enabled plugin, by handle, including any still being loaded.
     *
     * Craft adds a plugin to its list only after the plugin's `init()`
     * returns, so while plugins are loading the list lacks the plugin whose
     * `init()` is running and every one after it, and it stays that way when
     * an `init()` throws. Until loading has finished, the enabled plugins in
     * Craft's Composer plugin info are added: their base paths are read
     * before any plugin is created and are already symlink-resolved.
     *
     * @return array<string, string>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _pluginBases(): array
    {
        $plugins = Craft::$app->getPlugins();
        $bases = [];

        foreach ($plugins->getAllPlugins() as $handle => $plugin) {
            $bases[(string)$handle] = $plugin->getBasePath();
        }

        if ($plugins->arePluginsLoaded()) {
            return $bases;
        }

        foreach ($plugins->getComposerPluginInfo() ?? [] as $handle => $info) {
            $handle = (string)$handle;

            if (!isset($bases[$handle]) && is_string($info['basePath'] ?? null) && $plugins->isPluginEnabled($handle)) {
                $bases[$handle] = $info['basePath'];
            }
        }

        return $bases;
    }

    /**
     * Returns the folder of every enabled plugin, as written and symlink-resolved.
     *
     * The list is kept for the rest of the request only once plugins have
     * loaded, since until then it can still grow.
     *
     * @param string $root The normalised project root.
     * @param string $realRoot The project root with symlinks resolved.
     * @return array<int, array{string, string}> Folder prefix and handle pairs.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _pluginFolders(string $root, string $realRoot): array
    {
        if (self::$_folders !== null) {
            return self::$_folders;
        }

        $folders = [];

        foreach (self::_pluginBases() as $handle => $base) {
            $folders[] = [self::_relativeTo(self::_normalise($base), $root), $handle];

            $realBase = realpath($base);

            if ($realBase !== false) {
                $folders[] = [self::_relativeTo(self::_normalise($realBase), $realRoot), $handle];
            }
        }

        if (Craft::$app->getPlugins()->arePluginsLoaded()) {
            self::$_folders = $folders;
        }

        return $folders;
    }

    /**
     * Makes a path relative to a root, or leaves it alone when it sits outside it.
     *
     * @param string $path The normalised path.
     * @param string $root The normalised root.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _relativeTo(string $path, string $root): string
    {
        return $root !== '' && str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;
    }

    /**
     * Normalises a path to forward slashes with no trailing slash.
     *
     * @param string $path The path.
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private static function _normalise(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
