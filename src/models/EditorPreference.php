<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\models;

use Craft;
use craft\base\Model;
use yii\web\BadRequestHttpException;

/**
 * One person's editor link: which editor the error page's "Open in editor"
 * opens, and how a path on this server becomes a path on their computer.
 *
 * It is kept on the user's account rather than in the plugin settings, since
 * each person has their own editor and folders. The rules match the checks
 * editor.js makes on the "Your editor link" tab.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class EditorPreference extends Model
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string[] Schemes an editor URL may not use: an editor link opens an app, never a web page, a socket, a message or a Windows search or diagnostic handler, and must not run script.
     */
    public const BLOCKED_SCHEMES = [
        'javascript', 'data', 'vbscript', 'http', 'https', 'file', 'blob', 'view-source',
        'ms-msdt', 'search-ms', 'search', 'ftp', 'ws', 'wss', 'mailto', 'tel', 'sms',
    ];

    /**
     * @var string No editor: the error page offers only Copy path.
     */
    public const KIND_NONE = 'none';

    /**
     * @var string The choice whose link is the custom URL template.
     */
    public const KIND_CUSTOM = 'custom';

    /**
     * @var string The PhpStorm choice that opens through JetBrains Toolbox, by project name.
     */
    public const KIND_TOOLBOX = 'phpstorm-toolbox';

    /**
     * @var string[] Every choice, in the order the dialog lists them.
     */
    public const KINDS = ['none', 'phpstorm', 'phpstorm-toolbox', 'vscode', 'vscode-wsl', 'cursor', 'cursor-wsl', 'custom'];

    /**
     * @var string[] The choices that open the file inside a WSL distribution.
     */
    public const WSL_KINDS = ['vscode-wsl', 'cursor-wsl'];

    /**
     * @var int The longest project or distribution name.
     */
    public const MAX_NAME_LENGTH = 100;

    /**
     * @var int The longest URL template or path.
     */
    public const MAX_PATH_LENGTH = 500;

    /**
     * @var string The characters a WSL distribution name may use.
     */
    public const DISTRO_PATTERN = '/^[A-Za-z0-9._-]+$/';

    /**
     * @var string The characters a PhpStorm project name may use.
     */
    public const PROJECT_PATTERN = '/^[A-Za-z0-9 ._-]+$/';

    /**
     * @var string The key the preference is kept under in the user's preferences.
     */
    public const USER_PREFERENCE_KEY = 'hiccupEditor';

    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @var string Which editor, one of [[KINDS]].
     */
    public string $kind = self::KIND_NONE;

    /**
     * @var string The custom URL, with `{file}` and optionally `{line}`. Used when [[kind]] is custom.
     */
    public string $template = '';

    /**
     * @var string The start of file paths on this server, swapped for [[to]].
     */
    public string $from = '';

    /**
     * @var string What [[from]] becomes on the person's computer, or the path inside WSL for a WSL choice.
     */
    public string $to = '';

    /**
     * @var string The project's name as PhpStorm shows it. Used when [[kind]] is the Toolbox choice.
     */
    public string $project = '';

    /**
     * @var string The WSL distribution the file opens in. Used for a WSL choice.
     */
    public string $distro = '';

    // =========================================================================
    // Static Methods
    // =========================================================================

    /**
     * Reads a stored or posted preference.
     *
     * Values that are not strings read as empty, and anything that fails the
     * rules reads as no editor at all, so a bad stored value never builds a link.
     *
     * @param mixed $data The stored array, or anything else.
     * @return self The preference.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function fromStored(mixed $data): self
    {
        if (!is_array($data)) {
            return new self();
        }

        $preference = self::fromValues($data);

        return $preference->validate() ? $preference : new self();
    }

    /**
     * Builds a preference from a posted `editor` array, without validating it.
     *
     * @param mixed $posted The posted value.
     * @return self The preference.
     * @throws BadRequestHttpException If `editor` or one of its values is not what a form posts.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function fromPost(mixed $posted): self
    {
        if (!is_array($posted)) {
            throw new BadRequestHttpException('The editor link must be posted as editor[…] fields.');
        }

        foreach ($posted as $value) {
            if (!is_string($value)) {
                throw new BadRequestHttpException('Each editor link field must be a single value.');
            }
        }

        return self::fromValues($posted);
    }

    /**
     * Builds a preference from posted or stored values, without validating it.
     *
     * Only the six known keys are read, and only string values; the rest read as empty.
     *
     * @param array<array-key, mixed> $values The values by name.
     * @return self The preference.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function fromValues(array $values): self
    {
        $preference = new self();

        foreach (['kind', 'template', 'from', 'to', 'project', 'distro'] as $name) {
            $value = $values[$name] ?? '';
            $preference->$name = is_string($value) ? trim($value) : '';
        }

        return $preference;
    }

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Whether the choice opens the file inside WSL.
     *
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function isWsl(): bool
    {
        return in_array($this->kind, self::WSL_KINDS, true);
    }

    /**
     * Checks that the custom URL starts with a scheme an editor would use and names the file.
     *
     * @param string $attribute The attribute being validated.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function validateTemplate(string $attribute): void
    {
        $template = $this->$attribute;
        $safe = preg_match('/^([a-z][a-z0-9+.-]*):/i', $template, $match) === 1
            && !in_array(strtolower($match[1]), self::BLOCKED_SCHEMES, true)
            && str_contains($template, '{file}');

        if (!$safe) {
            $this->addError($attribute, Craft::t('hiccup', 'Enter a URL that starts with the editor’s scheme, such as myeditor://, and has {file} in it.', ['file' => '{file}']));
        }
    }

    /**
     * Checks that a value is valid UTF-8, so it can be stored as JSON and shown on a page.
     *
     * The dialog in editor.js has no matching check: a browser only posts valid UTF-8.
     *
     * @param string $attribute The attribute being validated.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function validateUtf8(string $attribute): void
    {
        if (!mb_check_encoding($this->$attribute, 'UTF-8')) {
            $this->addError($attribute, Craft::t('hiccup', 'Use text only: this has bytes that are not valid UTF-8.'));
        }
    }

    // =========================================================================
    // Protected Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return array The validation rules.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    protected function defineRules(): array
    {
        $custom = fn(self $model): bool => $model->kind === self::KIND_CUSTOM;
        $toolbox = fn(self $model): bool => $model->kind === self::KIND_TOOLBOX;
        $wsl = fn(self $model): bool => $model->isWsl();

        return [
            [['kind', 'template', 'from', 'to', 'project', 'distro'], 'validateUtf8'],
            [['kind'], 'in', 'range' => self::KINDS, 'strict' => true],
            [['template', 'from', 'to'], 'string', 'max' => self::MAX_PATH_LENGTH],
            [['project', 'distro'], 'string', 'max' => self::MAX_NAME_LENGTH],
            [['template'], 'validateTemplate', 'skipOnEmpty' => false, 'when' => $custom],
            [['project'], 'required', 'when' => $toolbox, 'message' => Craft::t('hiccup', 'Enter the project’s name.')],
            [['project'], 'match', 'pattern' => self::PROJECT_PATTERN, 'when' => $toolbox, 'message' => Craft::t('hiccup', 'Use letters, digits, spaces, dots, dashes and underscores only.')],
            [['distro'], 'required', 'when' => $wsl, 'message' => Craft::t('hiccup', 'Enter the WSL distribution name.')],
            [['distro'], 'match', 'pattern' => self::DISTRO_PATTERN, 'when' => $wsl, 'message' => Craft::t('hiccup', 'Use letters, digits, dots, dashes and underscores only.')],
            [['to'], 'match', 'pattern' => '#^/#', 'when' => $wsl, 'message' => Craft::t('hiccup', 'Use the path inside WSL, starting with /.')],
        ];
    }
}
