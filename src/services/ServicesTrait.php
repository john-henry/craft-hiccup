<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\services;

use yii\base\InvalidConfigException;

/**
 * Registers and exposes the plugin's service components.
 *
 * Each service gets an entry in [[config()]] and a typed accessor, which
 * narrows Yii's signed `?object` return so static analysis can resolve it.
 *
 * @property AiPrompt $aiPrompt
 * @property Alerts $alerts
 * @property CredentialRedaction $credentialRedaction
 * @property EditorLinks $editorLinks
 * @property ErasureLog $erasureLog
 * @property Inbox $inbox
 * @property Issues $issues
 * @property PersonalRedaction $personalRedaction
 * @property Recorder $recorder
 * @property Retention $retention
 * @property UserContexts $userContexts
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
trait ServicesTrait
{
    // =========================================================================
    // Static Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return array The plugin configuration, including registered service components.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function config(): array
    {
        return [
            'components' => [
                'aiPrompt' => AiPrompt::class,
                'alerts' => Alerts::class,
                'credentialRedaction' => CredentialRedaction::class,
                'editorLinks' => EditorLinks::class,
                'erasureLog' => ErasureLog::class,
                'inbox' => Inbox::class,
                'issues' => Issues::class,
                'personalRedaction' => PersonalRedaction::class,
                'recorder' => Recorder::class,
                'retention' => Retention::class,
                'userContexts' => UserContexts::class,
            ],
        ];
    }

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the service that builds the Copy for AI prompt.
     *
     * @return AiPrompt
     * @throws InvalidConfigException If the component cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getAiPrompt(): AiPrompt
    {
        $component = $this->get('aiPrompt');
        assert($component instanceof AiPrompt);

        return $component;
    }

    /**
     * Returns the service that sends error alert emails.
     *
     * @return Alerts
     * @throws InvalidConfigException If the component cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getAlerts(): Alerts
    {
        $component = $this->get('alerts');
        assert($component instanceof Alerts);

        return $component;
    }

    /**
     * Returns the service that masks stored credentials by the current rules.
     *
     * @return CredentialRedaction
     * @throws InvalidConfigException If the component cannot be created.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getCredentialRedaction(): CredentialRedaction
    {
        $component = $this->get('credentialRedaction');
        assert($component instanceof CredentialRedaction);

        return $component;
    }

    /**
     * Returns the service that keeps each user's editor link.
     *
     * @return EditorLinks
     * @throws InvalidConfigException If the component cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getEditorLinks(): EditorLinks
    {
        $component = $this->get('editorLinks');
        assert($component instanceof EditorLinks);

        return $component;
    }

    /**
     * Returns the service that keeps the log of personal data erasures.
     *
     * @return ErasureLog
     * @throws InvalidConfigException If the component cannot be created.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getErasureLog(): ErasureLog
    {
        $component = $this->get('erasureLog');
        assert($component instanceof ErasureLog);

        return $component;
    }

    /**
     * Returns the service that reads the inbox and applies triage actions.
     *
     * @return Inbox
     * @throws InvalidConfigException If the component cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getInbox(): Inbox
    {
        $component = $this->get('inbox');
        assert($component instanceof Inbox);

        return $component;
    }

    /**
     * Returns the service that drafts, creates and follows issues.
     *
     * @return Issues
     * @throws InvalidConfigException If the component cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getIssues(): Issues
    {
        $component = $this->get('issues');
        assert($component instanceof Issues);

        return $component;
    }

    /**
     * Returns the service that masks personal information for viewers who may not see it.
     *
     * @return PersonalRedaction
     * @throws InvalidConfigException If the component cannot be created.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function getPersonalRedaction(): PersonalRedaction
    {
        $component = $this->get('personalRedaction');
        assert($component instanceof PersonalRedaction);

        return $component;
    }

    /**
     * Returns the service that records errors.
     *
     * @return Recorder
     * @throws InvalidConfigException If the component cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getRecorder(): Recorder
    {
        $component = $this->get('recorder');
        assert($component instanceof Recorder);

        return $component;
    }

    /**
     * Returns the service that deletes what is past the retention period.
     *
     * @return Retention
     * @throws InvalidConfigException If the component cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getRetention(): Retention
    {
        $component = $this->get('retention');
        assert($component instanceof Retention);

        return $component;
    }

    /**
     * Returns the service that builds user contexts.
     *
     * @return UserContexts
     * @throws InvalidConfigException If the component cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function getUserContexts(): UserContexts
    {
        $component = $this->get('userContexts');
        assert($component instanceof UserContexts);

        return $component;
    }
}
