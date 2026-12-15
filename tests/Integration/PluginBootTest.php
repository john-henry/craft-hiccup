<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\models\SettingsModel;

it('is installed with default settings', function() {
    $plugin = Hiccup::getInstance();
    $settings = $plugin->getSettings();

    expect($plugin)->toBeInstanceOf(Hiccup::class)
        ->and(Hiccup::$plugin)->toBe($plugin)
        ->and($settings)->toBeInstanceOf(SettingsModel::class)
        ->and($settings->retentionDays)->toBe(90)
        ->and($settings->recordUser403s)->toBeTrue();
});

it('builds a capture policy from its settings', function() {
    $settings = new SettingsModel();
    $settings->enabled = false;
    $settings->recordUser403s = false;
    $settings->recordCsrfFailures = true;
    $settings->ignoredExceptions = ['Foo\Bar'];

    $config = $settings->toPolicyConfig();

    expect($config->enabled)->toBeFalse()
        ->and($config->recordCsrfFailures)->toBeTrue()
        ->and($config->recordUser403s)->toBeFalse()
        ->and($config->ignoredExceptions)->toBe(['Foo\Bar']);
});

it('validates its numeric settings', function() {
    $settings = new SettingsModel();
    $settings->retentionDays = 0;
    expect($settings->validate(['retentionDays']))->toBeFalse();

    $settings->retentionDays = 3651;
    expect($settings->validate(['retentionDays']))->toBeFalse();

    $settings->retentionDays = 3650;
    expect($settings->validate(['retentionDays']))->toBeTrue();
});
