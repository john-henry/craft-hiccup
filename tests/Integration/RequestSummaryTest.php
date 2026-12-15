<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use johnhenry\hiccup\helpers\RequestSummary;

const REQUEST_SUMMARY_TEST_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36';

it('gives the path and query of a stored URL, and nothing for no path', function(?string $url, string $expected) {
    expect(RequestSummary::target($url))->toBe($expected);
})->with([
    'path and query' => ['https://example.test/shop/cart?code=%5Bmasked%5D&ref=a#top', '/shop/cart?code=%5Bmasked%5D&ref=a'],
    'host only' => ['https://example.test', ''],
    'query on the root' => ['https://example.test?x=1', '/?x=1'],
    'empty' => ['', ''],
    'null' => [null, ''],
]);

it('summarises the headers as browser and OS, language, referrer host and hidden cookies', function() {
    $parts = RequestSummary::headers([
        'User-Agent' => REQUEST_SUMMARY_TEST_UA,
        'Accept-Language' => 'en-IE,en;q=0.9',
        'Referer' => 'https://www.google.com/search?q=x',
        'Cookie' => '[masked]',
    ], null);

    expect($parts)->toBe(['Chrome 129 on macOS', 'en-IE', 'from www.google.com', 'cookies hidden']);
});

it('reads the stored user agent when the headers have none, and says nothing of cookies that were not masked or sent', function() {
    expect(RequestSummary::headers(['accept' => 'text/html'], REQUEST_SUMMARY_TEST_UA))->toBe(['Chrome 129 on macOS'])
        ->and(RequestSummary::headers(['cookie' => 'theme=dark'], null))->toBe([])
        ->and(RequestSummary::headers([], null))->toBe([]);
});

it('summarises the body as content type, field count and the password masked', function() {
    $parts = RequestSummary::body([
        'headers' => ['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'],
        'body' => ['loginName' => 'siobhan', 'password' => '[masked]', 'remember' => '1'],
    ]);

    expect($parts)->toBe(['application/x-www-form-urlencoded', '3 fields', 'password masked']);
});

it('counts masked fields when they are not all passwords, at any depth', function() {
    $parts = RequestSummary::body([
        'headers' => ['content-type' => 'application/json'],
        'body' => '{"user":{"password":"[masked]","token":"[masked]"},"q":"shelf"}',
    ]);

    expect($parts)->toBe(['application/json', '2 fields', '2 fields masked']);
});

it('names only the content type for a withheld or plain text body', function() {
    expect(RequestSummary::body(['headers' => ['Content-Type' => 'text/plain'], 'body' => 'hello', 'bodyWithheld' => false]))->toBe(['text/plain'])
        ->and(RequestSummary::body(['headers' => ['Content-Type' => 'application/json'], 'body' => ['password' => '[masked]'], 'bodyWithheld' => true]))->toBe(['application/json'])
        ->and(RequestSummary::body(['headers' => [], 'body' => null]))->toBe([]);
});

it('summarises the uploads as a count and their total size', function() {
    expect(RequestSummary::uploads([['name' => 'a.jpg', 'size' => 1024, 'type' => 'image/jpeg'], ['name' => 'b.pdf', 'size' => 1024, 'type' => 'application/pdf']]))
        ->toBe(['2 files', '2.0 KB'])
        ->and(RequestSummary::uploads([]))->toBe([]);
});

it('summarises the environment as Craft and edition, PHP, the environment name and the database', function() {
    $context = ['craftVersion' => '5.6.0', 'craftEdition' => 'Pro', 'phpVersion' => '8.2.1', 'dbDriver' => 'MySQL', 'dbVersion' => '8.0.36'];

    expect(RequestSummary::environment($context, 'production'))->toBe(['Craft 5.6.0 Pro', 'PHP 8.2.1', 'production', 'MySQL 8.0.36'])
        ->and(RequestSummary::environment(['phpVersion' => '8.2.1'], null))->toBe(['PHP 8.2.1'])
        ->and(RequestSummary::environment(null, null))->toBe([])
        ->and(RequestSummary::database(['dbDriver' => 'PostgreSQL']))->toBe('PostgreSQL')
        ->and(RequestSummary::database([]))->toBeNull();
});
