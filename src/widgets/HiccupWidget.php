<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\widgets;

use Craft;
use craft\base\Widget;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\web\View;
use johnhenry\hiccup\assets\HiccupAsset;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\helpers\EnvironmentContext;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\services\Inbox;
use johnhenry\hiccupcore\Source;
use Throwable;
use yii\base\InvalidConfigException;

/**
 * A dashboard widget showing what's new, back or noisy in the inbox, with links to the error pages.
 *
 * Each instance has its own order, period, length and filters, so one
 * dashboard can carry several, for example one per plugin.
 *
 * @property-read string|null $bodyHtml
 * @property-read string|null $settingsHtml
 * @property-read string|null $subtitle
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class HiccupWidget extends Widget
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var int The fewest errors the list may be set to show. At zero the widget shows its figures without a list.
     */
    public const MIN_LIMIT = 0;

    /**
     * @var int The longest custom title.
     */
    public const MAX_TITLE_LENGTH = 255;

    /**
     * @var int The longest plugin filter, as the inbox reads it.
     */
    public const MAX_PLUGIN_LENGTH = 100;

    /**
     * @var string[] The widget's settings, which Craft stores and passes back in.
     */
    public const SETTINGS = ['title', 'order', 'period', 'limit', 'source', 'where', 'plugin', 'hideBots', 'showChart'];

    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @var string|null The widget's own title, or null for "Hiccup".
     */
    public ?string $title = null;

    /**
     * @var string One of [[Inbox::WIDGET_ORDERS]].
     */
    public string $order = 'new';

    /**
     * @var string One of [[Inbox::WIDGET_PERIODS]].
     */
    public string $period = '7d';

    /**
     * @var int How many errors the list shows, from [[MIN_LIMIT]] to [[Inbox::WIDGET_MAX_LIMIT]].
     */
    public int $limit = 5;

    /**
     * @var string One of [[Inbox::WIDGET_SOURCES]].
     */
    public string $source = 'any';

    /**
     * @var string|null One of [[Inbox::WHERE_OPTIONS]], or null for anywhere.
     */
    public ?string $where = null;

    /**
     * @var string|null A plugin handle, `module:<name>` or [[Inbox::SITE_CODE]], or null for any. A handle no longer installed still filters.
     */
    public ?string $plugin = null;

    /**
     * @var bool Whether to leave out errors that only bots hit.
     */
    public bool $hideBots = false;

    /**
     * @var bool Whether to show the chart.
     */
    public bool $showChart = true;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * Stored settings of the wrong shape, or that a later version no longer
     * has, are dropped, since Craft builds every widget on the dashboard
     * before rendering any and a throw here would stop the whole page.
     *
     * @param array<int|string, mixed> $config The widget config.
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function __construct($config = [])
    {
        foreach ($config as $name => $value) {
            if (!is_string($name) || !$this->canSetProperty($name, true, false)) {
                unset($config[$name]);

                continue;
            }

            if (in_array($name, self::SETTINGS, true) && $value !== null && !is_scalar($value)) {
                unset($config[$name]);
            }
        }

        foreach (['title', 'where', 'plugin'] as $name) {
            if (isset($config[$name]) && trim((string)$config[$name]) === '') {
                $config[$name] = null;
            }
        }

        // A number that isn't one fails validation instead of the assignment.
        if (isset($config['limit']) && !is_int($config['limit'])) {
            $config['limit'] = is_numeric($config['limit']) ? (int)$config['limit'] : self::MIN_LIMIT - 1;
        }

        parent::__construct($config);
    }

    /**
     * @inheritdoc
     *
     * @return string
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function displayName(): string
    {
        return Craft::t('hiccup', 'Hiccup');
    }

    /**
     * @inheritdoc
     *
     * The mask variant, since the dashboard tints widget icons as the nav does.
     *
     * @return string|null
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function icon(): ?string
    {
        return '@johnhenry/hiccup/icon-mask.svg';
    }

    /**
     * @inheritdoc
     *
     * Offered only to users who may view the inbox.
     *
     * @return bool
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function isSelectable(): bool
    {
        if (!Craft::$app->getUser()->checkPermission(ErrorsController::PERMISSION_VIEW)) {
            return false;
        }

        return parent::isSelectable();
    }

    /**
     * @inheritdoc
     *
     * @return int|null
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function maxColspan(): ?int
    {
        return 2;
    }

    /**
     * @inheritdoc
     *
     * @return array<string, string>
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function attributeLabels(): array
    {
        return array_merge(parent::attributeLabels(), [
            'title' => Craft::t('hiccup', 'Widget title'),
            'order' => Craft::t('hiccup', 'Order by'),
            'period' => Craft::t('hiccup', 'Period'),
            'limit' => Craft::t('hiccup', 'Maximum issues to show'),
            'source' => Craft::t('hiccup', 'Source'),
            'where' => Craft::t('hiccup', 'Where'),
            'plugin' => Craft::t('hiccup', 'Raised in'),
            'hideBots' => Craft::t('hiccup', 'Hide bot-only errors'),
            'showChart' => Craft::t('hiccup', 'Show activity chart'),
        ]);
    }

    /**
     * @inheritdoc
     *
     * @return string|null The custom title, or "Hiccup".
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getTitle(): ?string
    {
        $title = trim((string)$this->title);

        return $title !== '' ? $title : static::displayName();
    }

    /**
     * @inheritdoc
     *
     * Names the filters in use, so several instances can be told apart. A
     * failure is logged and leaves no subtitle.
     *
     * @return string|null
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getSubtitle(): ?string
    {
        try {
            $parts = $this->_filterLabels($this);

            return $parts !== [] ? implode(', ', $parts) : null;
        } catch (Throwable $e) {
            Craft::warning('Could not name the Hiccup widget filters: ' . ExceptionLogText::describe($e), 'hiccup');

            return null;
        }
    }

    /**
     * @inheritdoc
     *
     * Rendered only for a user who may view the inbox, since the widget
     * outlives a permission taken away after it was placed. Settings that no
     * longer validate fall back to their defaults, and a failure to read the
     * inbox shows a short message; both are logged, and neither stops the
     * dashboard rendering.
     *
     * The links into the inbox carry the plugin, where and bot filters. The
     * inbox has no period or source filter, so with a source set the figures
     * are not linked, as the inbox would count other errors, and the inbox
     * link says it shows every source. A line over the figures names every
     * filter in use, bots included, since all the figures, the chart and the
     * list follow them. For a user who may not view affected users, the
     * listed errors have personal information masked.
     *
     * @return string|null The body, or null for a user who may not view the inbox.
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getBodyHtml(): ?string
    {
        if (!Craft::$app->getUser()->checkPermission(ErrorsController::PERMISSION_VIEW)) {
            return null;
        }

        try {
            $shown = $this->_shownSettings();
            $data = Hiccup::getInstance()->getInbox()->getWidgetData(
                $shown->period,
                $shown->order,
                $shown->limit,
                $shown->source,
                $shown->where,
                $shown->plugin,
                $shown->hideBots,
            );
            $redaction = Hiccup::getInstance()->getPersonalRedaction();

            if (!$redaction->currentCanView()) {
                $data['errors'] = $redaction->widgetRows($data['errors']);
            }

            $filters = array_filter([
                'plugin' => $shown->plugin,
                'where' => $shown->where,
                'hideBots' => $shown->hideBots ? 1 : null,
            ], fn(mixed $value) => $value !== null);

            $inboxUrl = UrlHelper::cpUrl('hiccup/unresolved', $filters);
            $linked = $shown->source === 'any';
            $filterLabels = $this->_filterLabels($shown);

            if ($shown->hideBots) {
                $filterLabels[] = Craft::t('hiccup', 'Bot-only errors hidden');
            }

            $view = Craft::$app->getView();
            $view->registerAssetBundle(HiccupAsset::class);

            return $view->renderTemplate('hiccup/_widgets/inbox', [
                'widget' => $shown,
                'data' => $data,
                'filterLabels' => $filterLabels,
                'idPrefix' => 'hc-widget-' . ($this->id ?? StringHelper::randomString(8)),
                'inboxUrl' => $inboxUrl,
                'newUrl' => $linked ? UrlHelper::cpUrl('hiccup/unresolved', ['sort' => 'firstSeen'] + $filters) : null,
                'unresolvedUrl' => $linked ? $inboxUrl : null,
            ], View::TEMPLATE_MODE_CP);
        } catch (Throwable $e) {
            Craft::warning('Could not render the Hiccup widget: ' . ExceptionLogText::describe($e), 'hiccup');

            return Html::tag('p', Html::encode(Craft::t('hiccup', 'The errors couldn’t be read just now. The reason is in Craft’s logs.')), ['class' => 'light']);
        }
    }

    /**
     * @inheritdoc
     *
     * A failure is logged and leaves a short notice with the current settings
     * as hidden inputs, so saving the flip side keeps them rather than
     * resetting the widget. Craft renders every type's settings when the
     * dashboard loads, so a throw here would stop the page.
     *
     * @return string|null
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getSettingsHtml(): ?string
    {
        try {
            return Craft::$app->getView()->renderTemplate('hiccup/_widgets/inbox-settings', [
                'widget' => $this,
                'orderOptions' => $this->_options([
                    'new' => Craft::t('hiccup', 'New and reopened first'),
                    'count' => Craft::t('hiccup', 'Most frequent'),
                    'recent' => Craft::t('hiccup', 'Most recent'),
                ]),
                'periodOptions' => $this->_options([
                    '24h' => Craft::t('hiccup', '24 hours'),
                    '7d' => Craft::t('hiccup', '7 days'),
                    '30d' => Craft::t('hiccup', '30 days'),
                ]),
                'sourceOptions' => $this->_options(['any' => Craft::t('hiccup', 'Any source')] + $this->_sourceOptions()),
                'whereOptions' => $this->_options($this->_whereOptions()),
                'pluginOptions' => $this->_pluginOptions(),
                'minLimit' => self::MIN_LIMIT,
                'maxLimit' => Inbox::WIDGET_MAX_LIMIT,
            ], View::TEMPLATE_MODE_CP);
        } catch (Throwable $e) {
            Craft::warning('Could not render the Hiccup widget settings: ' . ExceptionLogText::describe($e), 'hiccup');

            return $this->_settingsFallbackHtml();
        }
    }

    // =========================================================================
    // Protected Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return array<int, mixed>
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    protected function defineRules(): array
    {
        return array_merge(parent::defineRules(), [
            [['title'], 'trim', 'skipOnEmpty' => true],
            [['title'], 'string', 'max' => self::MAX_TITLE_LENGTH],
            [['order'], 'in', 'range' => Inbox::WIDGET_ORDERS, 'strict' => true],
            [['period'], 'in', 'range' => Inbox::WIDGET_PERIODS, 'strict' => true],
            [['source'], 'in', 'range' => Inbox::WIDGET_SOURCES, 'strict' => true],
            [['where'], 'in', 'range' => Inbox::WHERE_OPTIONS, 'strict' => true],
            [['plugin'], 'string', 'max' => self::MAX_PLUGIN_LENGTH],
            [['limit'], 'integer', 'min' => self::MIN_LIMIT, 'max' => Inbox::WIDGET_MAX_LIMIT],
            [['hideBots', 'showChart'], 'boolean'],
        ]);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns the settings to render with: a copy of this widget, with any invalid setting back at its default.
     *
     * @return self
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _shownSettings(): self
    {
        $shown = clone $this;

        if ($shown->validate()) {
            return $shown;
        }

        $defaults = new self();
        $invalid = array_values(array_intersect(array_keys($shown->getErrors()), self::SETTINGS));

        if ($invalid === []) {
            return $shown;
        }

        foreach ($invalid as $name) {
            $shown->$name = $defaults->$name;
        }

        Craft::warning(sprintf(
            'Hiccup widget %s has invalid settings (%s); their defaults are shown.',
            $this->id ?? '(unsaved)',
            implode(', ', $invalid),
        ), 'hiccup');

        return $shown;
    }

    /**
     * Returns the stand-in for the settings when they can't be rendered: a notice, and every setting as a hidden input.
     *
     * @return string
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _settingsFallbackHtml(): string
    {
        $html = Html::tag('p', Html::encode(Craft::t('hiccup', 'The settings couldn’t be shown just now, so saving keeps the current ones. The reason is in Craft’s logs.')), [
            'class' => 'light',
            'data' => ['hc-widget-settings-fallback' => true],
        ]);

        foreach (self::SETTINGS as $name) {
            $value = $this->$name;
            $html .= Html::hiddenInput($name, is_bool($value) ? ($value ? '1' : '') : (string)$value);
        }

        return $html;
    }

    /**
     * Returns the Raised in options: the plugins with unresolved errors, and the stored one even when it has none or is uninstalled.
     *
     * @return list<array{label: string, value: string}>
     * @throws InvalidConfigException If the inbox service can't be built.
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _pluginOptions(): array
    {
        $inbox = Hiccup::getInstance()->getInbox();

        try {
            $handles = array_map('strval', array_keys($inbox->getPluginFacets('unresolved')));
        } catch (Throwable $e) {
            Craft::warning('Could not list the plugins for the Hiccup widget settings: ' . ExceptionLogText::describe($e), 'hiccup');
            $handles = [];
        }

        if ($this->plugin !== null && !in_array($this->plugin, $handles, true)) {
            $handles[] = $this->plugin;
        }

        $options = [['label' => Craft::t('hiccup', 'Everywhere'), 'value' => '']];

        foreach ($handles as $handle) {
            $options[] = ['label' => $inbox->getPluginLabel($handle), 'value' => $handle];
        }

        return $options;
    }

    /**
     * Returns the names of a widget's plugin, where and source filters, in that order, leaving out those not set.
     *
     * @param self $widget The widget whose filters to name.
     * @return string[]
     * @throws InvalidConfigException If the inbox service can't be built.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _filterLabels(self $widget): array
    {
        $parts = [];

        if ($widget->plugin !== null) {
            $parts[] = Hiccup::getInstance()->getInbox()->getPluginLabel($widget->plugin);
        }

        if ($widget->where !== null) {
            $parts[] = $this->_whereOptions()[$widget->where] ?? null;
        }

        if ($widget->source !== 'any') {
            $parts[] = $this->_sourceOptions()[$widget->source] ?? null;
        }

        return array_values(array_filter($parts, fn(?string $part) => $part !== null && $part !== ''));
    }

    /**
     * Returns the source labels, by value.
     *
     * @return array<string, string>
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _sourceOptions(): array
    {
        return [
            Source::WEB => Craft::t('hiccup', 'Web requests'),
            Source::CONSOLE => Craft::t('hiccup', 'Console commands'),
            Source::QUEUE => Craft::t('hiccup', 'Queue jobs'),
        ];
    }

    /**
     * Returns the area labels, by value, with an empty value for anywhere.
     *
     * @return array<string, string>
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _whereOptions(): array
    {
        return [
            '' => Craft::t('hiccup', 'Anywhere'),
            EnvironmentContext::AREA_SITE => Craft::t('hiccup', 'Front end'),
            EnvironmentContext::AREA_CP => Craft::t('hiccup', 'Control panel'),
        ];
    }

    /**
     * Turns labels by value into select options.
     *
     * @param array<string, string> $labels The labels, by value.
     * @return list<array{label: string, value: string}>
     *
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _options(array $labels): array
    {
        $options = [];

        foreach ($labels as $value => $label) {
            $options[] = ['label' => $label, 'value' => (string)$value];
        }

        return $options;
    }
}
