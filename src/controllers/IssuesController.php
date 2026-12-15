<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\controllers;

use Craft;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\issues\IssueDraft;
use johnhenry\hiccup\issues\IssueTrackerException;
use yii\base\InvalidConfigException;
use yii\db\Exception as DbException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Drafts, previews, creates and reopens an error's GitHub issue, reads the repository it goes to, and serves the Copy for AI prompt.
 *
 * The issue actions need the view and create-issues permissions and GitHub
 * turned on; the prompt needs the view permission only.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class IssuesController extends Controller
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The permission to create and reopen issues.
     */
    public const PERMISSION_CREATE_ISSUES = 'hiccup:create-issues';

    // =========================================================================
    // Protected Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected array|bool|int $allowAnonymous = false;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the issue draft for an error, built from its stored fields.
     *
     * Query params: `id`, `includeFrames` (on unless `0`), `includeMessage`
     * (off unless `1`) and `includeCode` (off unless `1`). The answer also
     * carries the message as stored, so the person can read it before
     * choosing to include it. For a person who may not view affected users,
     * the draft and the message have personal information masked. Nothing
     * is sent to GitHub.
     *
     * @return Response
     * @throws BadRequestHttpException If the request does not accept JSON or the ID is missing.
     * @throws ForbiddenHttpException If the user may not create issues or GitHub is off.
     * @throws NotFoundHttpException If there is no such error.
     * @throws InvalidConfigException If a service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionDraft(): Response
    {
        $this->requireAcceptsJson();
        $this->_requireCreateIssues();

        $id = $this->_id((int)$this->request->getRequiredQueryParam('id'));
        $plugin = Hiccup::getInstance();
        $error = $this->_error($id);

        if ($error['issueNumber'] !== null) {
            return $this->_fail(Craft::t('hiccup', 'This error already has an issue.'));
        }

        $redaction = $plugin->getPersonalRedaction();
        $mask = !$redaction->currentCanView();
        $draft = $plugin->getIssues()->draftFor(
            $id,
            (string)$this->request->getQueryParam('includeFrames', '1') !== '0',
            (string)$this->request->getQueryParam('includeMessage', '0') === '1',
            (string)$this->request->getQueryParam('includeCode', '0') === '1',
            $mask,
        );
        $message = (string)$error['message'];

        return $this->asJson([
            'success' => true,
            'title' => $draft->title,
            'body' => $draft->body,
            'labels' => implode(', ', $draft->labels),
            'message' => $mask ? $redaction->text($message) : $message,
        ]);
    }

    /**
     * Returns the repository issues go to, with its visibility and labels when GitHub can tell.
     *
     * Asked for when the create issue modal opens. Reading them sends GitHub
     * the token and the repository name only; see `Issues::repositoryInfo()`.
     *
     * @return Response JSON `{success, repository, url, visibility, labels}`.
     * @throws BadRequestHttpException If the request does not accept JSON.
     * @throws ForbiddenHttpException If the user may not create issues or GitHub is off.
     * @throws InvalidConfigException If a service cannot be created.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function actionRepository(): Response
    {
        $this->requireAcceptsJson();
        $this->_requireCreateIssues();

        return $this->asJson(['success' => true] + Hiccup::getInstance()->getIssues()->repositoryInfo());
    }

    /**
     * Renders an issue body for the preview, read from the post the same way a create reads it.
     *
     * Body params: `body`. Nothing is sent to GitHub.
     *
     * @return Response JSON `{success, html}`.
     * @throws BadRequestHttpException If the request does not accept JSON.
     * @throws ForbiddenHttpException If the user may not create issues or GitHub is off.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @throws InvalidConfigException If a service cannot be created.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function actionPreview(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->_requireCreateIssues();

        $draft = IssueDraft::fromPost('', $this->request->getBodyParam('body'), []);

        return $this->asJson([
            'success' => true,
            'html' => Hiccup::getInstance()->getIssues()->previewHtml($draft->body),
        ]);
    }

    /**
     * Creates the issue for an error from the edited draft.
     *
     * Body params: `id`, `title`, `body` and `labels`. They are sent to
     * GitHub as JSON and stored nowhere else. When the error already has an
     * issue, the answer is a 409 that carries its number and address.
     *
     * @return Response
     * @throws BadRequestHttpException If the request does not accept JSON or the ID is missing.
     * @throws ForbiddenHttpException If the user may not create issues or GitHub is off.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @throws DbException If a write fails.
     * @throws InvalidConfigException If a service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionCreate(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->_requireCreateIssues();

        $id = $this->_id((int)$this->request->getRequiredBodyParam('id'));
        $draft = IssueDraft::fromPost(
            $this->request->getBodyParam('title'),
            $this->request->getBodyParam('body'),
            $this->request->getBodyParam('labels', ''),
        );

        try {
            $issue = Hiccup::getInstance()->getIssues()->create($id, $draft);
        } catch (IssueTrackerException $e) {
            $error = Hiccup::getInstance()->getInbox()->getError($id);

            if ($error === null || $error['issueNumber'] === null) {
                return $this->_fail($e->getMessage());
            }

            $this->response->setStatusCode(409);

            return $this->asJson([
                'success' => false,
                'error' => Craft::t('hiccup', 'This error already has issue #{number}.', ['number' => $error['issueNumber']]),
                'number' => (int)$error['issueNumber'],
                'url' => $error['issueLink'] ?? null,
            ]);
        }

        return $this->asJson([
            'success' => true,
            'number' => $issue['number'],
            'url' => $issue['url'],
            'message' => Craft::t('hiccup', 'Issue #{number} created.', ['number' => $issue['number']]),
        ]);
    }

    /**
     * Reopens an error's closed issue.
     *
     * Answers in JSON when the request accepts it, and otherwise redirects with a notice.
     *
     * @return Response
     * @throws BadRequestHttpException If the ID is missing or the posted redirect is tampered with.
     * @throws ForbiddenHttpException If the user may not create issues or GitHub is off.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @throws DbException If a write fails.
     * @throws InvalidConfigException If a service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionReopen(): Response
    {
        $this->requirePostRequest();
        $this->_requireCreateIssues();

        $id = $this->_id((int)$this->request->getRequiredBodyParam('id'));
        $message = null;

        try {
            Hiccup::getInstance()->getIssues()->reopen($id);
        } catch (IssueTrackerException $e) {
            $message = $e->getMessage();
        }

        if ($this->request->getAcceptsJson()) {
            return $message === null
                ? $this->asJson(['success' => true, 'message' => Craft::t('hiccup', 'Issue reopened.')])
                : $this->_fail($message);
        }

        if ($message !== null) {
            Craft::$app->getSession()->setError($message);

            return $this->redirectToPostedUrl(null, UrlHelper::cpUrl('hiccup/errors/' . $id));
        }

        Craft::$app->getSession()->setNotice(Craft::t('hiccup', 'Issue reopened.'));

        return $this->redirectToPostedUrl(null, UrlHelper::cpUrl('hiccup/errors/' . $id));
    }

    /**
     * Returns the Copy for AI prompt for an error.
     *
     * Query params: `id` and, optionally, `occurrence`, the kept occurrence on
     * screen. Request headers and body are added only when
     * `AiPrompt::includesRequestFor()` allows them for the signed-in user.
     *
     * @return Response JSON `{success, text, included}`.
     * @throws BadRequestHttpException If the request does not accept JSON or an ID is missing or invalid.
     * @throws ForbiddenHttpException If the user may not view the inbox.
     * @throws NotFoundHttpException If there is no such error, or the occurrence is not one of its kept occurrences.
     * @throws InvalidConfigException If a service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionAiPrompt(): Response
    {
        $this->requireAcceptsJson();
        $this->requirePermission(ErrorsController::PERMISSION_VIEW);

        $id = $this->_id((int)$this->request->getRequiredQueryParam('id'));
        $this->_error($id);

        $occurrenceParam = $this->request->getQueryParam('occurrence');
        $occurrenceId = null;

        if ($occurrenceParam !== null && $occurrenceParam !== '') {
            if (!is_string($occurrenceParam) || !ctype_digit($occurrenceParam) || (int)$occurrenceParam < 1) {
                throw new BadRequestHttpException('Invalid occurrence ID.');
            }

            $occurrenceId = (int)$occurrenceParam;

            if (Hiccup::getInstance()->getInbox()->getOccurrenceErrorId($occurrenceId) !== $id) {
                throw new NotFoundHttpException(Craft::t('hiccup', 'Occurrence not found.'));
            }
        }

        $prompt = Hiccup::getInstance()->getAiPrompt()->build($id, $occurrenceId, Craft::$app->getUser()->getIdentity());

        return $this->asJson([
            'success' => true,
            'text' => $prompt['text'],
            'included' => $prompt['included'],
        ]);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Requires the view and create-issues permissions and GitHub turned on.
     *
     * @return void
     * @throws ForbiddenHttpException If any of them is missing.
     * @throws InvalidConfigException If the issues service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _requireCreateIssues(): void
    {
        $this->requirePermission(ErrorsController::PERMISSION_VIEW);
        $this->requirePermission(self::PERMISSION_CREATE_ISSUES);

        if (!Hiccup::getInstance()->getIssues()->isEnabled()) {
            throw new ForbiddenHttpException(Craft::t('hiccup', 'GitHub issues are turned off.'));
        }
    }

    /**
     * Checks an error ID.
     *
     * @param int $id The ID.
     * @return int
     * @throws BadRequestHttpException If it is not a positive integer.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _id(int $id): int
    {
        if ($id < 1) {
            throw new BadRequestHttpException('Invalid error ID.');
        }

        return $id;
    }

    /**
     * Returns an error.
     *
     * @param int $id The error ID.
     * @return array<string, mixed>
     * @throws NotFoundHttpException If there is no such error.
     * @throws InvalidConfigException If the inbox service cannot be created.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _error(int $id): array
    {
        $error = Hiccup::getInstance()->getInbox()->getError($id);

        if ($error === null) {
            throw new NotFoundHttpException(Craft::t('hiccup', 'Error not found.'));
        }

        return $error;
    }

    /**
     * Answers a refused or failed action in JSON with a 400 status.
     *
     * @param string $message The message for the user.
     * @return Response
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _fail(string $message): Response
    {
        $this->response->setStatusCode(400);

        return $this->asJson(['success' => false, 'error' => $message]);
    }
}
