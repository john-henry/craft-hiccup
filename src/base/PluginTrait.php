<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\base;

use Craft;
use craft\base\Element;
use craft\console\Application as ConsoleApplication;
use craft\controllers\UsersController as CraftUsersController;
use craft\elements\User;
use craft\events\DefineEditUserScreensEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\Console;
use craft\helpers\UrlHelper;
use craft\mcp\AdminInstructions;
use craft\mcp\events\CollectingServerInstructions;
use craft\services\Dashboard;
use craft\services\Gc;
use craft\services\Mcp;
use craft\services\UserPermissions;
use craft\services\Utilities;
use craft\web\UrlManager;
use johnhenry\hiccup\capture\Craft5Capture;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\controllers\IssuesController;
use johnhenry\hiccup\controllers\UserErrorsController;
use johnhenry\hiccup\events\RecordEvent;
use johnhenry\hiccup\helpers\CraftVersion;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\jobs\PurgeErrors;
use johnhenry\hiccup\log\HiccupLogTarget;
use johnhenry\hiccup\mcp\HiccupCapability;
use johnhenry\hiccup\models\SettingsModel;
use johnhenry\hiccup\panels\StaticCachePanel;
use johnhenry\hiccup\services\Recorder;
use johnhenry\hiccup\twig\TimeExtension;
use johnhenry\hiccup\utilities\ErasePersonalData;
use johnhenry\hiccup\widgets\HiccupWidget;
use Throwable;
use yii\base\Event;

/**
 * Wires the plugin's event listeners and lifecycle overrides.
 *
 * The main class stays a thin shell: everything Craft has to be told about
 * lives here.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
trait PluginTrait
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * Hidden from users who may not view the inbox. The badge shows the
     * unresolved count. Settings is in the subnav for every viewer, since
     * each one sets their own editor link there.
     *
     * @return array|null The nav item, or null to hide it.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getCpNavItem(): ?array
    {
        if (!Craft::$app->getUser()->checkPermission(ErrorsController::PERMISSION_VIEW)) {
            return null;
        }

        $item = parent::getCpNavItem();

        if ($item === null) {
            return null;
        }

        $item['label'] = $this->getDisplayName();
        $item['subnav'] = [
            'inbox' => ['label' => Craft::t('hiccup', 'Inbox'), 'url' => 'hiccup'],
            'settings' => ['label' => Craft::t('app', 'Settings'), 'url' => 'hiccup/settings'],
        ];

        try {
            $count = $this->getInbox()->getUnresolvedCount();
        } catch (Throwable) {
            $count = 0;
        }

        if ($count > 0) {
            $item['badgeCount'] = $count;
        }

        return $item;
    }

    /**
     * Returns the plugin's name as the control panel shows it.
     *
     * The Plugin name setting, or "Hiccup" when that is empty. It labels
     * the navigation, the inbox pages and the permissions heading. Emails,
     * issue bodies, Copy for AI and log categories keep "Hiccup", so they
     * stay recognisable wherever they end up.
     *
     * A config file value skips validation, so the same limits are applied
     * here: `<` and `>` are dropped, since Craft strips tags from the browser
     * title, and the name is cut to [[SettingsModel::MAX_PLUGIN_NAME_LENGTH]].
     *
     * @return string
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getDisplayName(): string
    {
        /** @var SettingsModel $settings */
        $settings = $this->getSettings();
        $name = mb_substr(trim(str_replace(['<', '>'], '', $settings->pluginName)), 0, SettingsModel::MAX_PLUGIN_NAME_LENGTH);

        return $name !== '' ? $name : Craft::t('hiccup', 'Hiccup');
    }

    /**
     * @inheritdoc
     *
     * Read-only environments go to the same screen: its shared settings render
     * disabled and a save leaves them unchanged, while each user's own editor
     * link still saves.
     *
     * @return mixed The redirect.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getReadOnlySettingsResponse(): mixed
    {
        return $this->getSettingsResponse();
    }

    /**
     * @inheritdoc
     *
     * The settings live on the plugin's own screen rather than in the single
     * pane Craft renders for `settingsHtml()`.
     *
     * @return mixed The redirect to the plugin's settings screen.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('hiccup/settings'));
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Registers the plugin's permissions under a heading with the plugin's name.
     *
     * Viewing the inbox is the parent of seeing affected users, seeing request
     * details, managing errors and creating issues. The heading is read when
     * the permissions are listed, so a renamed plugin shows its new name.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _registerPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function(RegisterUserPermissionsEvent $e): void {
                $e->permissions[] = [
                    'heading' => $this->getDisplayName(),
                    'permissions' => [
                        ErrorsController::PERMISSION_VIEW => [
                            'label' => Craft::t('hiccup', 'View errors'),
                            'nested' => [
                                ErrorsController::PERMISSION_VIEW_USERS => [
                                    'label' => Craft::t('hiccup', 'View the users an error affected'),
                                ],
                                ErrorsController::PERMISSION_VIEW_REQUEST => [
                                    'label' => Craft::t('hiccup', 'View request details'),
                                ],
                                ErrorsController::PERMISSION_MANAGE => [
                                    'label' => Craft::t('hiccup', 'Resolve, snooze and delete errors'),
                                ],
                                IssuesController::PERMISSION_CREATE_ISSUES => [
                                    'label' => Craft::t('hiccup', 'Create and reopen GitHub issues'),
                                ],
                            ],
                        ],
                    ],
                ];
            },
        );
    }

    /**
     * Registers the control panel routes for the inbox, error pages, settings and the user Error history screen.
     *
     * The Error history screen sits at the URLs Craft gives every user edit screen:
     * `myaccount/<key>` and `users/<userId>/<key>`.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _registerCpUrlRules(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            static function(RegisterUrlRulesEvent $e): void {
                $e->rules['hiccup'] = 'hiccup/errors/index';
                $e->rules['hiccup/<tab:unresolved|snoozed|resolved|all>'] = 'hiccup/errors/index';
                $e->rules['hiccup/errors/<id:\d+>'] = 'hiccup/errors/view';
                $e->rules['hiccup/errors/<id:\d+>/confirm'] = 'hiccup/email-actions/confirm';
                $e->rules['hiccup/settings'] = 'hiccup/settings/index';
                $e->rules['myaccount/' . UserErrorsController::SCREEN] = 'hiccup/user-errors/index';
                $e->rules['users/<userId:\d+>/' . UserErrorsController::SCREEN] = 'hiccup/user-errors/index';
            },
        );
    }

    /**
     * Adds the Error history screen to the user edit screens, beside Profile and Addresses.
     *
     * Offered only to users who may view errors and see affected users, and
     * not on a user that hasn't been saved yet. Its routes are registered
     * with the other control panel routes.
     *
     * @return void
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _registerUserScreen(): void
    {
        Event::on(
            CraftUsersController::class,
            CraftUsersController::EVENT_DEFINE_EDIT_SCREENS,
            static function(DefineEditUserScreensEvent $event): void {
                if ($event->editedUser->getIsUnpublishedDraft()) {
                    return;
                }

                if (!$event->currentUser->can(ErrorsController::PERMISSION_VIEW) || !$event->currentUser->can(ErrorsController::PERMISSION_VIEW_USERS)) {
                    return;
                }

                $event->screens[UserErrorsController::SCREEN] = ['label' => Craft::t('hiccup', 'Error history')];
            },
        );
    }

    /**
     * Adds the static cache panel to error pages, through the public panel event.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _registerStaticCachePanel(): void
    {
        StaticCachePanel::register();
    }

    /**
     * Registers the capture adapter for the Craft version in use.
     *
     * Exactly one adapter is registered. Craft 6 has none yet.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _registerCapture(): void
    {
        if (CraftVersion::isCraft6()) {
            return;
        }

        (new Craft5Capture())->register();
    }

    /**
     * Queues the alert job when an error is new or has reopened.
     *
     * Registered in every context, since errors are recorded from the console
     * and the queue as well as from web requests. The listener never throws.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _registerAlerts(): void
    {
        Event::on(
            Recorder::class,
            Recorder::EVENT_AFTER_RECORD,
            function(RecordEvent $event): void {
                try {
                    $this->getAlerts()->handleRecord($event);
                } catch (Throwable $e) {
                    Craft::warning('Could not queue an error alert: ' . ExceptionLogText::describe($e), 'hiccup');
                }
            },
        );
    }

    /**
     * Deletes what is past the retention period when Craft collects garbage.
     *
     * Craft can collect garbage at the start of an ordinary web request, so
     * there the work is queued; `craft gc` does it in place. A failure is
     * logged and leaves the rest of garbage collection to carry on.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _registerGarbageCollection(): void
    {
        Event::on(Gc::class, Gc::EVENT_RUN, function(Event $event): void {
            /** @var Gc $gc */
            $gc = $event->sender;
            $isConsole = Craft::$app instanceof ConsoleApplication;
            $verbose = $isConsole && !$gc->silent;

            try {
                if (!$isConsole) {
                    Craft::$app->getQueue()->push(new PurgeErrors());

                    return;
                }

                if ($verbose) {
                    Console::stdout('    > deleting Hiccup data past the retention period ... ');
                }

                $deleted = array_sum($this->getRetention()->purge());

                if ($verbose) {
                    Console::stdout('done (' . $deleted . ")\n", Console::FG_GREEN);
                }
            } catch (Throwable $e) {
                Craft::warning('Could not delete Hiccup data past the retention period: ' . ExceptionLogText::describe($e), 'hiccup');
            }
        });
    }

    /**
     * Erases a user's affected-user rows and stored occurrences when the user is deleted.
     *
     * Fires for soft and hard deletes. A hard delete cascades the user rows
     * away, and clears the user on occurrences, before the after-delete event,
     * so what the user is on is read in the before-delete event and dealt
     * with afterwards, and recorded in the erasure log as the system's.
     * Neither listener throws into Craft's user deletion.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _registerUserErasure(): void
    {
        Event::on(User::class, Element::EVENT_BEFORE_DELETE, function(Event $event): void {
            try {
                /** @var User $user */
                $user = $event->sender;

                if ($user->id === null) {
                    return;
                }

                $this->getRetention()->rememberUserErrors((int)$user->id);
            } catch (Throwable $e) {
                Craft::error('Could not read the errors of a user being deleted: ' . ExceptionLogText::describe($e), 'hiccup');
            }
        });

        Event::on(User::class, Element::EVENT_AFTER_DELETE, function(Event $event): void {
            /** @var User $user */
            $user = $event->sender;

            if ($user->id === null) {
                return;
            }

            try {
                $this->getRetention()->eraseDeletedUser((int)$user->id);
            } catch (Throwable $e) {
                Craft::error(sprintf(
                    'Could not erase the stored rows of deleted user %1$d; run hiccup/users/erase --user=%1$d to finish: %2$s',
                    (int)$user->id,
                    $e::class,
                ), 'hiccup');
            }
        });
    }

    /**
     * Registers the Hiccup Personal Data utility.
     *
     * Registered in every context, since Craft also reads the utility types
     * outside web requests, for example when listing utility permissions.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _registerUtilities(): void
    {
        Event::on(
            Utilities::class,
            Utilities::EVENT_REGISTER_UTILITIES,
            static function(RegisterComponentTypesEvent $event): void {
                $event->types[] = ErasePersonalData::class;
            },
        );
    }

    /**
     * Registers the Hiccup dashboard widget.
     *
     * Registered in every context, as the utility is, since Craft reads the
     * widget types outside web requests too.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _registerWidgets(): void
    {
        Event::on(
            Dashboard::class,
            Dashboard::EVENT_REGISTER_WIDGET_TYPES,
            static function(RegisterComponentTypesEvent $event): void {
                $event->types[] = HiccupWidget::class;
            },
        );
    }

    /**
     * Registers the log target that records error logs from the listed categories and, when switched on, every plugin.
     *
     * Skipped while no category is listed and `captureAllPluginLogs` is off,
     * so a default install adds nothing to the log pipeline. Calling it again
     * does not register a second target.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _registerLogTarget(): void
    {
        /** @var SettingsModel $settings */
        $settings = $this->getSettings();

        if ($settings->captureLogCategories === [] && !$settings->captureAllPluginLogs) {
            return;
        }

        $log = Craft::$app->getLog();

        if (isset($log->targets[HiccupLogTarget::OWN_CATEGORY])) {
            return;
        }

        $log->targets[HiccupLogTarget::OWN_CATEGORY] = new HiccupLogTarget();
    }

    /**
     * Offers the Hiccup tools through Craft's own MCP server, and adds a line to the instructions it sends each client.
     *
     * Registered in every context, since the stdio server runs as a console
     * request. Skipped on a Craft version without the MCP server, as
     * `HiccupCapability::isSupported()` decides, before any MCP class is
     * touched. The `mcpEnabled` setting is read when Craft collects the
     * capabilities, so with it off the class is never added. The instruction
     * line goes only to users who may use the control panel and view errors.
     *
     * @return void
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _registerMcp(): void
    {
        if (!HiccupCapability::isSupported()) {
            return;
        }

        Event::on(
            Mcp::class,
            Mcp::EVENT_REGISTER_CAPABILITY_TYPES,
            function(RegisterComponentTypesEvent $event): void {
                if ($this->_mcpEnabled()) {
                    $event->types[] = HiccupCapability::class;
                }
            },
        );

        Event::on(
            AdminInstructions::class,
            AdminInstructions::EVENT_COLLECT_SERVER_INSTRUCTIONS,
            function(CollectingServerInstructions $event): void {
                $user = Craft::$app->getUser();

                if ($this->_mcpEnabled() && $user->checkPermission(HiccupCapability::PERMISSION_ACCESS_CP) && $user->checkPermission(ErrorsController::PERMISSION_VIEW)) {
                    $event->instructions[] = HiccupCapability::SERVER_INSTRUCTIONS;
                }
            },
        );
    }

    /**
     * Returns whether the `mcpEnabled` setting is on.
     *
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _mcpEnabled(): bool
    {
        /** @var SettingsModel $settings */
        $settings = $this->getSettings();

        return $settings->mcpEnabled;
    }

    /**
     * Registers the Twig functions the plugin's templates use.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _registerTwigExtension(): void
    {
        Craft::$app->getView()->registerTwigExtension(new TimeExtension());
    }

    // =========================================================================
    // Protected Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return SettingsModel The plugin settings model.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    protected function createSettingsModel(): SettingsModel
    {
        return new SettingsModel();
    }
}
