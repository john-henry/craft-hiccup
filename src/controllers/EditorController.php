<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\controllers;

use Craft;
use craft\elements\User;
use craft\web\Controller;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\EditorPreference;
use johnhenry\hiccup\services\EditorLinks;
use yii\base\InvalidConfigException;
use yii\db\Exception as DbException;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\Response;

/**
 * Saves or removes the signed-in user's own editor link.
 *
 * Anyone who may view the inbox can set theirs, and only theirs. It is a user
 * preference rather than project config, so it saves while admin changes are
 * disallowed too.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class EditorController extends Controller
{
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
     * Saves the posted `editor[…]` values as the current user's editor link.
     *
     * @return Response JSON: `success`, the saved `preference` and its `source`, or a 400 with `success` false, `error` and the field `errors`.
     * @throws BadRequestHttpException If the request does not accept JSON, or a value is not a single value.
     * @throws ForbiddenHttpException If the user may not view the inbox.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @throws InvalidConfigException If the editor links service cannot be created.
     * @throws DbException If writing the preference fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionSave(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(ErrorsController::PERMISSION_VIEW);

        /** @var User $user */
        $user = Craft::$app->getUser()->getIdentity();
        $preference = EditorPreference::fromPost($this->request->getBodyParam('editor'));

        if (!Hiccup::getInstance()->getEditorLinks()->savePreference($user, $preference)) {
            $errors = $preference->getFirstErrors();
            $this->response->setStatusCode(400);

            return $this->asJson([
                'success' => false,
                'error' => reset($errors) ?: '',
                'errors' => $errors,
            ]);
        }

        return $this->asJson(['success' => true, 'preference' => $preference->toArray(), 'source' => EditorLinks::SOURCE_USER]);
    }

    /**
     * Removes the current user's own editor link, so the site default from the config file applies to them.
     *
     * Only the signed-in user's own link can be removed; no user is posted.
     * A JSON request gets the link now in effect back; a form post is
     * redirected with a notice.
     *
     * @return Response JSON: `success`, the `preference` now in effect (null when there is no site default) and its `source`; or a redirect.
     * @throws BadRequestHttpException If a form post has no valid redirect.
     * @throws ForbiddenHttpException If the user may not view the inbox.
     * @throws MethodNotAllowedHttpException If the request is not a POST.
     * @throws InvalidConfigException If the editor links service cannot be created.
     * @throws DbException If writing the preferences fails.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionReset(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(ErrorsController::PERMISSION_VIEW);

        /** @var User $user */
        $user = Craft::$app->getUser()->getIdentity();
        $editorLinks = Hiccup::getInstance()->getEditorLinks();
        $editorLinks->resetPreference($user);
        $source = $editorLinks->getSource($user);

        if ($this->request->getAcceptsJson()) {
            return $this->asJson([
                'success' => true,
                'preference' => $source !== null ? $editorLinks->getEffectivePreference($user)->toArray() : null,
                'source' => $source,
            ]);
        }

        $this->setSuccessFlash($source !== null
            ? Craft::t('hiccup', 'Now using this site’s default editor link.')
            : Craft::t('hiccup', 'Your editor link was removed.'));

        return $this->redirectToPostedUrl();
    }
}
