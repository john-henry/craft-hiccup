<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\commerce\elements\Order;
use craft\commerce\elements\Subscription;
use craft\commerce\Plugin as Commerce;
use craft\commerce\records\Gateway as GatewayRecord;
use craft\commerce\records\Plan as PlanRecord;
use craft\commerce\stripe\gateways\PaymentIntents;
use craft\elements\User;
use craft\enums\CmsEdition;
use craft\models\UserGroup;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\events\DefineUserContextEvent;
use johnhenry\hiccup\services\UserContexts;
use johnhenry\hiccupcore\UserContext;
use yii\base\Event;

/**
 * Builds a user with the given group handles, without saving the groups.
 *
 * @param string[] $handles The group handles.
 * @return User
 */
function userContextTestUser(array $handles = []): User
{
    $user = new User();
    $user->id = 4242;

    $groups = [];

    foreach ($handles as $handle) {
        $group = new UserGroup();
        $group->handle = $handle;
        $group->name = $handle;
        $groups[] = $group;
    }

    $user->setGroups($groups);

    return $user;
}

beforeEach(function() {
    // setGroups() is a no-op below Pro.
    $this->originalEdition = Craft::$app->edition;
    Craft::$app->edition = CmsEdition::Pro;
});

afterEach(function() {
    Craft::$app->edition = $this->originalEdition;
});

it('registers the service on the plugin', function() {
    expect(Hiccup::getInstance()->getUserContexts())->toBeInstanceOf(UserContexts::class);
});

it('records group handles in the order Craft returns them', function() {
    $context = Hiccup::getInstance()->getUserContexts()->forUser(
        userContextTestUser(['editors', 'subscribers']),
        'POST',
        null,
        [],
    );

    expect($context)->toBeInstanceOf(UserContext::class)
        ->and($context->userId)->toBe(4242)
        ->and($context->groupHandles)->toBe(['editors', 'subscribers'])
        ->and($context->method)->toBe('POST');
});

it('passes the referrer through the URL and text redactors', function() {
    $referrer = 'https://example.com/account?token=abc123&page=2';

    $context = Hiccup::getInstance()->getUserContexts()->forUser(
        userContextTestUser(),
        'GET',
        $referrer,
        [],
    );

    expect($context->referrer)->not->toBeNull()
        ->and($context->referrer)->not->toContain('abc123')
        ->and($context->referrer)->toStartWith('https://example.com/account');

    $long = 'https://example.com/' . str_repeat('a', 5000);
    $context = Hiccup::getInstance()->getUserContexts()->forUser(userContextTestUser(), 'GET', $long, []);

    expect(mb_strlen((string)$context->referrer))->toBeLessThanOrEqual(2000);
});

it('leaves the referrer empty when there is none', function() {
    $context = Hiccup::getInstance()->getUserContexts()->forUser(userContextTestUser(), 'GET', null, []);

    expect($context->referrer)->toBeNull();
});

it('lets a listener set the plan', function() {
    $handler = function(DefineUserContextEvent $event) {
        $event->context = $event->context->withPlan('Gold');
    };
    Event::on(UserContexts::class, UserContexts::EVENT_DEFINE_USER_CONTEXT, $handler);

    try {
        $context = Hiccup::getInstance()->getUserContexts()->forUser(userContextTestUser(['a']), 'GET', null, []);
    } finally {
        Event::off(UserContexts::class, UserContexts::EVENT_DEFINE_USER_CONTEXT, $handler);
    }

    expect($context->plan)->toBe('Gold')
        ->and($context->groupHandles)->toBe(['a']);
});

it('keeps the context built so far when a listener throws', function() {
    $handler = function() {
        throw new RuntimeException('listener failed');
    };
    Event::on(UserContexts::class, UserContexts::EVENT_DEFINE_USER_CONTEXT, $handler);

    try {
        $context = Hiccup::getInstance()->getUserContexts()->forUser(userContextTestUser(['a']), 'GET', null, []);
    } finally {
        Event::off(UserContexts::class, UserContexts::EVENT_DEFINE_USER_CONTEXT, $handler);
    }

    expect($context->groupHandles)->toBe(['a']);
});

it('has no plan, cart or order for a user without them', function() {
    $context = Hiccup::getInstance()->getUserContexts()->forUser(
        userContextTestUser(),
        'GET',
        null,
        ['orderId' => '99999999', 'number' => 'no-such-order'],
    );

    expect($context->plan)->toBeNull()
        ->and($context->cartId)->toBeNull()
        ->and($context->orderId)->toBeNull();
})->skip(!Craft::$app->getPlugins()->isPluginEnabled('commerce'), 'Commerce not enabled');

it('ignores order params that are not positive integers or order numbers', function(mixed $orderId) {
    $context = Hiccup::getInstance()->getUserContexts()->forUser(
        userContextTestUser(),
        'GET',
        null,
        ['orderId' => $orderId],
    );

    expect($context->orderId)->toBeNull();
})->with(['0', '-1', '1 OR 1=1', ['1'], 1.5])
    ->skip(!Craft::$app->getPlugins()->isPluginEnabled('commerce'), 'Commerce not enabled');

it('records the order named by an orderId or number param', function() {
    $order = new Order();
    $order->number = md5(uniqid((string)mt_rand(), true));

    if (!Craft::$app->getElements()->saveElement($order, false)) {
        $this->markTestSkipped('Could not save a Commerce order in this install.');
    }

    $service = Hiccup::getInstance()->getUserContexts();

    $byId = $service->forUser(userContextTestUser(), 'GET', null, ['orderId' => (string)$order->id]);
    $byNumber = $service->forUser(userContextTestUser(), 'GET', null, ['number' => $order->number]);

    expect($byId->orderId)->toBe((int)$order->id)
        ->and($byNumber->orderId)->toBe((int)$order->id);
})->skip(!Craft::$app->getPlugins()->isPluginEnabled('commerce'), 'Commerce not enabled');

it('records the plan name of the user\'s live subscription', function() {
    $user = new User();
    $user->username = 'hc-sub-' . mt_rand();
    $user->email = $user->username . '@example.com';
    expect(Craft::$app->getElements()->saveElement($user, false))->toBeTrue();

    $gateway = new GatewayRecord();
    $gateway->type = PaymentIntents::class;
    $gateway->settings = '{}';
    $gateway->orderCondition = '';
    $gateway->shippingAddressCondition = '';
    $gateway->billingAddressCondition = '';
    $gateway->name = 'Test gateway';
    $gateway->handle = 'hcTestGateway' . mt_rand();
    $gateway->save(false);

    $plan = new PlanRecord();
    $plan->gatewayId = (int)$gateway->id;
    $plan->name = 'Hiccup Test Plan';
    $plan->handle = 'hcTestPlan' . mt_rand();
    $plan->reference = 'hc-test-plan-' . mt_rand();
    $plan->enabled = true;
    $plan->planData = '{}';
    $plan->save(false);

    // Commerce memoises every gateway and plan on first read, so rows inserted
    // directly are invisible until the caches are dropped.
    foreach ([[Commerce::getInstance()->getGateways(), '_allGateways'], [Commerce::getInstance()->getPlans(), '_allPlans']] as [$commerceService, $property]) {
        (new ReflectionProperty($commerceService, $property))->setValue($commerceService, null);
    }

    $expired = new Subscription();
    $expired->userId = (int)$user->id;
    $expired->planId = (int)$plan->id;
    $expired->gatewayId = (int)$gateway->id;
    $expired->reference = 'hc-expired-' . mt_rand();
    $expired->trialDays = 0;
    $expired->subscriptionData = '{}';
    $expired->isExpired = true;
    expect(Craft::$app->getElements()->saveElement($expired, false))->toBeTrue();

    $service = Hiccup::getInstance()->getUserContexts();

    expect($service->forUser($user, 'GET', null, [])->plan)->toBeNull();

    $live = new Subscription();
    $live->userId = (int)$user->id;
    $live->planId = (int)$plan->id;
    $live->gatewayId = (int)$gateway->id;
    $live->reference = 'hc-live-' . mt_rand();
    $live->trialDays = 0;
    $live->subscriptionData = '{}';
    $live->hasStarted = true;
    expect(Craft::$app->getElements()->saveElement($live, false))->toBeTrue();

    expect($service->forUser($user, 'GET', null, [])->plan)->toBe('Hiccup Test Plan');
})->skip(!Craft::$app->getPlugins()->isPluginEnabled('commerce'), 'Commerce not enabled');
