<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\controllers;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use johnhenry\hiccup\helpers\TimeLabel;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\services\ErasureLog;
use Throwable;
use yii\base\InvalidArgumentException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\Response;

/**
 * Erases deleted users' remaining data, and finds and erases an email address, for the Hiccup Personal Data utility.
 *
 * Every action is a POST, admin only, and also needs the manage permission.
 * Finding and erasing an address, and erasing a user who still exists, are
 * JSON only. The address is never stored or logged here: it is taken off
 * the request before anything else runs, so an exception recorded by
 * Hiccup's own capture can't carry it, and Craft's request-context logging,
 * which writes the raw body of a JSON request, redacts it. Erasing remaining
 * data is a form post from the utility, answered with a flash and a
 * redirect, or JSON when asked for. Each erase answers with an `outcome`
 * of completed, partial or failed, as its erasure log entry records it.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class EraseController extends Controller
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string The body parameter that carries the address.
     */
    public const ADDRESS_PARAM = 'email';

    // =========================================================================
    // Protected Properties
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected array|bool|int $allowAnonymous = false;

    // =========================================================================
    // Private Properties
    // =========================================================================

    /**
     * @var string The address posted with this request, held here once it is taken off the request.
     */
    private string $_address = '';

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * Adds the address parameter to Craft's sensitive keywords for this
     * request. Craft logs the raw body of a JSON request as request context
     * whenever a message reaches the log, and redacts only the keys those
     * keywords name.
     *
     * @return void
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function init(): void
    {
        parent::init();

        $security = Craft::$app->getSecurity();

        if (!in_array(self::ADDRESS_PARAM, $security->sensitiveKeywords, true)) {
            $security->sensitiveKeywords[] = self::ADDRESS_PARAM;
        }
    }

    /**
     * @inheritdoc
     *
     * @param \yii\base\Action $action The action about to run.
     * @return bool Whether it may run.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @throws BadRequestHttpException If an address action is asked for without accepting JSON.
     * @throws ForbiddenHttpException If the user is not an admin or may not manage errors.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function beforeAction($action): bool
    {
        $this->_takeAddress();
        $this->requirePostRequest();

        if ($action->id !== 'clean-up') {
            $this->requireAcceptsJson();
        }

        // Erasure answers a legal request, so it works where admin changes are off.
        $this->requireAdmin(false);
        $this->requirePermission(ErrorsController::PERMISSION_MANAGE);

        return parent::beforeAction($action);
    }

    /**
     * Returns what erasing an address would delete or change.
     *
     * Each error's last seen time comes relative, with the exact time beside
     * it. A stored time that doesn't parse is passed through as it is, with
     * no exact time. `summary` adds up what would change by kind, with
     * `records` the errors that would have a field redacted, `address` is the
     * address masked, and each user who still exists with the address comes
     * with how many errors and occurrences Hiccup holds for them, counted as
     * the erase of that user counts them.
     *
     * @return Response
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionFind(): Response
    {
        $retention = Hiccup::getInstance()->getRetention();

        try {
            $preview = $retention->findByEmail($this->_address);
            $liveCounts = $retention->getUserDataCounts($preview['liveUsers']);
        } catch (InvalidArgumentException) {
            return $this->_fail(Craft::t('hiccup', 'Enter a valid email address.'));
        } catch (Throwable $e) {
            // A database error's message can quote the address, so only the class is logged.
            Craft::error('Could not search for an address to erase: ' . $e::class, 'hiccup');

            return $this->_fail(Craft::t('hiccup', 'Could not search the stored errors. Check the logs.'));
        }

        $errors = [];

        foreach ($preview['errors'] as $error) {
            $lastSeen = DateTimeHelper::toDateTime($error['lastSeen']);

            $errors[] = [
                'id' => $error['id'],
                'class' => $error['class'],
                'lastSeen' => $lastSeen !== false ? TimeLabel::relative($lastSeen) : $error['lastSeen'],
                'lastSeenExact' => $lastSeen !== false ? TimeLabel::exact($lastSeen) : null,
                'occurrences' => $error['occurrences'],
                'message' => $error['message'],
                'url' => $error['url'],
                'details' => $error['details'],
                'userUrls' => $error['userUrls'],
                'tags' => $error['tags'],
                'cpUrl' => UrlHelper::cpUrl('hiccup/errors/' . $error['id']),
            ];
        }

        return $this->asJson([
            'success' => true,
            'address' => self::_mask($this->_address),
            'summary' => [
                'errors' => count($preview['errors']),
                'occurrences' => $preview['occurrences'],
                'messages' => count(array_filter(array_column($preview['errors'], 'message'))),
                'urls' => count(array_filter($preview['errors'], static fn(array $error) => $error['url'] || $error['userUrls'])),
                'details' => count(array_filter(array_column($preview['errors'], 'details'))),
                'records' => count(array_filter($preview['errors'], static fn(array $error) => $error['message'] || $error['url'] || $error['details'] || $error['userUrls'])),
                'tags' => array_sum(array_column($preview['errors'], 'tags')),
                'users' => $preview['users'],
            ],
            'errors' => $errors,
            'occurrences' => $preview['occurrences'],
            'users' => $preview['users'],
            'liveUsers' => array_map(fn(int $id) => $this->_liveUser($id) + ($liveCounts[$id] ?? ['errors' => 0, 'occurrences' => 0]), $preview['liveUsers']),
        ]);
    }

    /**
     * Erases the remaining data of deleted users, as many as fit in one run.
     *
     * A run stops after `Retention::CLEAN_UP_SECONDS` seconds and says how
     * many are left, so a large backlog takes more than one press. A run
     * that finds nothing left says the data was removed since the page was
     * loaded. The answer's `outcome` matches the erasure log entry the run
     * writes: completed, partial or failed, each with a message of its own.
     * A partial run that only ran out of time is a notice, not a failure.
     *
     * @return Response|null The redirect back to the utility, or JSON when asked for; null re-renders the utility after a failure.
     * @throws BadRequestHttpException If the posted redirect is not valid.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function actionCleanUp(): ?Response
    {
        try {
            $cleaned = Hiccup::getInstance()->getRetention()->cleanUpLeftoverUsers();
        } catch (Throwable $e) {
            Craft::error('Could not erase the remaining data of deleted users: ' . $e::class, 'hiccup');

            return $this->asFailure(Craft::t('hiccup', 'Could not erase the remaining data. Nothing was changed. Check the logs.'), ['success' => false, 'outcome' => ErasureLog::OUTCOME_FAILED]);
        }

        if ($cleaned === null) {
            return $this->asFailure(Craft::t('hiccup', 'Remaining data is already being erased. Try again once that has finished.'), ['success' => false, 'running' => true, 'outcome' => ErasureLog::OUTCOME_FAILED]);
        }

        if ($cleaned['users'] === 0 && $cleaned['failed'] === 0) {
            return $this->asSuccess(Craft::t('hiccup', 'No remaining data was left to erase. It was removed since the page was loaded.'), ['success' => true, 'nothingLeft' => true, ...$cleaned]);
        }

        if ($cleaned['users'] === 0) {
            return $this->asFailure(Craft::t('hiccup', 'Could not erase the remaining data of {failed, plural, =1{# deleted user} other{# deleted users}}. Nothing was changed. Check the logs, then try again.', [
                'failed' => $cleaned['failed'],
            ]), ['success' => false, 'outcome' => ErasureLog::OUTCOME_FAILED, ...$cleaned]);
        }

        $erased = Craft::t('hiccup', 'Erased the remaining data of {users, plural, =1{# deleted user} other{# deleted users}}: removed {rows, plural, =1{# user association} other{# user associations}} and erased {occurrences, plural, =1{# retained occurrence record} other{# retained occurrence records}}.', [
            'users' => $cleaned['users'],
            'rows' => $cleaned['rows'],
            'occurrences' => $cleaned['occurrences'],
        ]);

        if ($cleaned['failed'] === 0 && $cleaned['left'] === 0) {
            return $this->asSuccess($erased, ['success' => true, 'outcome' => ErasureLog::OUTCOME_COMPLETED, ...$cleaned]);
        }

        $messages = [Craft::t('hiccup', 'Partly erased.'), $erased];

        if ($cleaned['failed'] > 0) {
            $messages[] = Craft::t('hiccup', 'Could not erase {failed, plural, =1{# deleted user} other{# deleted users}}; nothing was changed for them. Check the logs, then try again.', [
                'failed' => $cleaned['failed'],
            ]);
        }

        if ($cleaned['left'] > 0) {
            $messages[] = Craft::t('hiccup', '{left, plural, =1{# deleted user was} other{# deleted users were}} not reached in time. Press Erase remaining data again.', [
                'left' => $cleaned['left'],
            ]);
        }

        $message = implode(' ', $messages);
        $data = ['success' => $cleaned['failed'] === 0, 'outcome' => ErasureLog::OUTCOME_PARTIAL, ...$cleaned];

        if ($cleaned['failed'] > 0) {
            return $this->asFailure($message, $data);
        }

        if ($this->request->getAcceptsJson()) {
            return $this->asJson(['message' => $message, ...$data]);
        }

        Craft::$app->getSession()->setNotice($message);

        return $this->redirectToPostedUrl();
    }

    /**
     * Erases an address.
     *
     * @return Response
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionErase(): Response
    {
        try {
            $erased = Hiccup::getInstance()->getRetention()->eraseByEmail($this->_address);
        } catch (InvalidArgumentException) {
            return $this->_fail(Craft::t('hiccup', 'Enter a valid email address.'));
        } catch (Throwable) {
            // Retention logs the failure itself, without the address.
            return $this->_fail(Craft::t('hiccup', 'Could not erase the matching data. Nothing was changed. Check the logs.'), ['outcome' => ErasureLog::OUTCOME_FAILED]);
        }

        $nothingLeft = $erased['occurrences'] === 0 && $erased['errorsTouched'] === 0;

        return $this->asJson([
            'success' => true,
            'outcome' => ErasureLog::OUTCOME_COMPLETED,
            'occurrences' => $erased['occurrences'],
            'errorsTouched' => $erased['errorsTouched'],
            'nothingLeft' => $nothingLeft,
            'message' => $nothingLeft
                ? Craft::t('hiccup', 'Nothing was erased. The matching data was removed since you searched.')
                : Craft::t('hiccup', 'Erased the matching data from {errors, plural, =1{# issue} other{# issues}}, including {occurrences, plural, =1{# retained occurrence record} other{# retained occurrence records}}.', [
                    'occurrences' => $erased['occurrences'],
                    'errors' => $erased['errorsTouched'],
                ]),
        ]);
    }

    /**
     * Erases what Hiccup holds for a user who still exists with the address searched for, and keeps the account.
     *
     * Does what `hiccup/users/erase --user=<id> --force` does, for a user the
     * search by email address found. The posted `confirmed` must be true,
     * which the utility sends only once its confirmation is accepted. A user
     * no longer found with the address, say one deleted since the search,
     * gets `stale` and nothing changes.
     *
     * @return Response
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function actionEraseUser(): Response
    {
        if (!$this->request->getBodyParam('confirmed')) {
            return $this->_fail(Craft::t('hiccup', 'Confirm the erase first. Nothing was changed.'));
        }

        $userId = (int)$this->request->getBodyParam('userId');
        $name = $this->_liveUser($userId)['name'];

        try {
            $erased = Hiccup::getInstance()->getRetention()->eraseLiveUser($userId, $this->_address);
        } catch (InvalidArgumentException) {
            return $this->_fail(Craft::t('hiccup', 'Enter a valid email address.'));
        } catch (Throwable) {
            // Retention logs the failure itself, without the address.
            return $this->_fail(Craft::t('hiccup', 'Could not erase {name}’s Hiccup data. Nothing was changed. Check the logs.', ['name' => $name]), ['outcome' => ErasureLog::OUTCOME_FAILED]);
        }

        if ($erased === null) {
            return $this->_fail(Craft::t('hiccup', 'No user who still exists has that address any more, so nothing was erased. Search again.'), ['stale' => true]);
        }

        $nothingLeft = $erased['users'] === 0 && $erased['occurrences'] === 0;

        return $this->asJson([
            'success' => true,
            'outcome' => ErasureLog::OUTCOME_COMPLETED,
            'users' => $erased['users'],
            'occurrences' => $erased['occurrences'],
            'nothingLeft' => $nothingLeft,
            'message' => $nothingLeft
                ? Craft::t('hiccup', 'Nothing was left to erase for {name}. Their Hiccup data was removed since you searched.', ['name' => $name])
                : Craft::t('hiccup', 'Erased {name}’s Hiccup data: removed their association with {rows, plural, =1{# issue} other{# issues}} and erased {occurrences, plural, =1{# retained occurrence record} other{# retained occurrence records}}. Their Craft account was not changed.', [
                    'name' => $name,
                    'rows' => $erased['users'],
                    'occurrences' => $erased['occurrences'],
                ]),
        ]);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Moves the posted address off the request into `$_address`.
     *
     * The body parameters lose it, and the raw body is rebuilt from what is
     * left, so nothing that reads the request later, such as Hiccup's own
     * capture of an exception, can store it.
     *
     * @return void
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _takeAddress(): void
    {
        $params = $this->request->getBodyParams();

        if (!array_key_exists(self::ADDRESS_PARAM, $params)) {
            return;
        }

        $this->_address = is_string($params[self::ADDRESS_PARAM]) ? $params[self::ADDRESS_PARAM] : '';
        unset($params[self::ADDRESS_PARAM]);
        $this->request->setBodyParams($params);
        $this->request->setRawBody(Json::encode((object)$params));
    }

    /**
     * Returns an address with all but the first character of its local part masked, such as `j•••@example.com`.
     *
     * @param string $email The address.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private static function _mask(string $email): string
    {
        $email = mb_strtolower(trim($email));
        $at = mb_strrpos($email, '@');

        if ($at === false || $at === 0) {
            return '•••';
        }

        return mb_substr($email, 0, 1) . '•••' . mb_substr($email, $at);
    }

    /**
     * Returns the id, name and edit page of a user who still exists with an address being erased.
     *
     * A name that holds an `@`, as a username can when email addresses are
     * used as usernames, is replaced with the user id, so the address never
     * shows in full.
     *
     * @param int $id The user id.
     * @return array{id: int, name: string, cpEditUrl: string}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _liveUser(int $id): array
    {
        $user = Craft::$app->getUsers()->getUserById($id);
        $name = trim((string)$user?->getName());

        return [
            'id' => $id,
            'name' => $name === '' || str_contains($name, '@') ? Craft::t('hiccup', 'User #{id}', ['id' => $id]) : $name,
            'cpEditUrl' => $user?->getCpEditUrl() ?? UrlHelper::cpUrl('users/' . $id),
        ];
    }

    /**
     * Returns a failed JSON response with a 400 status.
     *
     * @param string $message The message to show.
     * @param array<string, mixed> $data More keys for the response.
     * @return Response
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _fail(string $message, array $data = []): Response
    {
        $this->response->setStatusCode(400);

        return $this->asJson(['success' => false, 'error' => $message, ...$data]);
    }
}
