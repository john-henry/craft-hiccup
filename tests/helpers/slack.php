<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

// A stubbed Slack, shared by AlertsTest, SettingsTest and PrivacyPathsTest. No
// request leaves the process: Guzzle's mock handler answers each one in turn.

use craft\helpers\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use johnhenry\hiccup\Hiccup;
use Psr\Http\Message\RequestInterface;

/**
 * @var string A webhook URL of the shape Slack issues, which no test ever reaches.
 */
const SLACK_TEST_WEBHOOK = 'https://hooks.slack.com/services/T0TEST000/B0TEST000/slacktestsecret0000000000';

/**
 * Points the alert service's Slack posts at a mock handler and returns what they sent.
 *
 * @param array<int, mixed> $answers The responses or exceptions to answer with, in order.
 * @return ArrayObject<int, RequestInterface> The requests, filled in as they are made.
 */
function slackTestStub(array $answers): ArrayObject
{
    $requests = new ArrayObject();
    $stack = HandlerStack::create(new MockHandler($answers));
    $stack->push(Middleware::mapRequest(function(RequestInterface $request) use ($requests) {
        $requests[] = $request;

        return $request;
    }));

    Hiccup::getInstance()->getAlerts()->setSlackClientFactory(fn() => new Client(['handler' => $stack]));

    return $requests;
}

/**
 * Returns the JSON payload of a stubbed Slack request.
 *
 * @param RequestInterface $request The request.
 * @return array<string, mixed>
 */
function slackTestPayload(RequestInterface $request): array
{
    return Json::decode((string)$request->getBody());
}
