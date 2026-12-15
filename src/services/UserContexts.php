<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\services;

use Craft;
use craft\commerce\elements\Order;
use craft\commerce\elements\Subscription;
use craft\commerce\Plugin as Commerce;
use craft\elements\User;
use johnhenry\hiccup\events\DefineUserContextEvent;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccupcore\Redactor;
use johnhenry\hiccupcore\UserContext;
use Throwable;
use yii\base\Component;

/**
 * Works out who a signed-in user is, and what they were doing, for an error.
 *
 * Request values are passed in rather than read here, so the same builder can
 * serve other hosts. Every lookup is isolated: one that fails leaves its field
 * empty and the rest of the context intact.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class UserContexts extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @event DefineUserContextEvent Fired last, so listeners can replace the context.
     */
    public const EVENT_DEFINE_USER_CONTEXT = 'defineUserContext';

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Builds the context for a user.
     *
     * The cart comes from the current session, not from `$user`, so it is only
     * the user's own cart when `$user` is the signed-in user.
     *
     * @param User $user The signed-in user.
     * @param string $method The request's HTTP method.
     * @param string|null $referrer The request's referrer.
     * @param array<string, mixed> $params The request's merged query and body params.
     * @return UserContext
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function forUser(User $user, string $method, ?string $referrer, array $params): UserContext
    {
        $commerce = $this->_commerceEnabled();

        $context = new UserContext(
            userId: (int)$user->id,
            groupHandles: $this->_groupHandles($user),
            plan: $commerce ? $this->_plan($user) : null,
            cartId: $commerce ? $this->_cartId() : null,
            orderId: $commerce ? $this->_orderId($params) : null,
            method: $method,
            referrer: $referrer === null ? null : Redactor::text(Redactor::url($referrer), 2000),
        );

        $event = new DefineUserContextEvent([
            'user' => $user,
            'context' => $context,
        ]);

        try {
            $this->trigger(self::EVENT_DEFINE_USER_CONTEXT, $event);
        } catch (Throwable $e) {
            $this->_warn('A user context listener failed', $e);
        }

        return $event->context;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns whether Commerce is installed and enabled.
     *
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _commerceEnabled(): bool
    {
        try {
            return Craft::$app->getPlugins()->isPluginEnabled('commerce');
        } catch (Throwable $e) {
            $this->_warn('Could not check for Commerce', $e);

            return false;
        }
    }

    /**
     * Returns the handles of the user's groups, in the order Craft returns them.
     *
     * @param User $user The user.
     * @return string[]
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _groupHandles(User $user): array
    {
        try {
            $handles = [];

            foreach ($user->getGroups() as $group) {
                $handles[] = (string)$group->handle;
            }

            return $handles;
        } catch (Throwable $e) {
            $this->_warn('Could not read the groups of a user', $e);

            return [];
        }
    }

    /**
     * Returns the name of the plan on the user's live subscription.
     *
     * @param User $user The user.
     * @return string|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _plan(User $user): ?string
    {
        try {
            /** @var Subscription|null $subscription */
            $subscription = Subscription::find()
                ->userId($user->id)
                ->isExpired(false)
                ->one();

            $name = $subscription?->getPlan()?->name;

            return $name === null || $name === '' ? null : (string)$name;
        } catch (Throwable $e) {
            $this->_warn('Could not look up the subscription plan of a user', $e);

            return null;
        }
    }

    /**
     * Returns the ID of the current cart, on web requests only.
     *
     * @return int|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _cartId(): ?int
    {
        try {
            if (Craft::$app->getRequest()->getIsConsoleRequest()) {
                return null;
            }

            $id = Commerce::getInstance()?->getCarts()->peekCart()?->id;

            return $id === null ? null : (int)$id;
        } catch (Throwable $e) {
            $this->_warn('Could not read the current cart', $e);

            return null;
        }
    }

    /**
     * Returns the ID of the order a request refers to, if it names a real one.
     *
     * An `orderId` param is tried first, then a `number` param. Neither is
     * trusted: the value has to match an existing order.
     *
     * @param array<string, mixed> $params The request's params.
     * @return int|null
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _orderId(array $params): ?int
    {
        try {
            $orderId = $params['orderId'] ?? null;

            if (
                (is_int($orderId) || (is_string($orderId) && ctype_digit($orderId)))
                && (int)$orderId > 0
            ) {
                $order = Order::find()->id((int)$orderId)->one();

                if ($order !== null) {
                    return (int)$order->id;
                }
            }

            $number = $params['number'] ?? null;

            if (is_string($number) && $number !== '') {
                $order = Order::find()->number($number)->one();

                if ($order !== null) {
                    return (int)$order->id;
                }
            }

            return null;
        } catch (Throwable $e) {
            $this->_warn('Could not look up the order', $e);

            return null;
        }
    }

    /**
     * Logs a failure under the plugin's category.
     *
     * @param string $context What was being done.
     * @param Throwable $e The failure.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _warn(string $context, Throwable $e): void
    {
        Craft::warning(sprintf(
            'Hiccup: %s. %s in %s:%d',
            $context,
            ExceptionLogText::describe($e),
            $e->getFile(),
            $e->getLine(),
        ), 'hiccup');
    }
}
