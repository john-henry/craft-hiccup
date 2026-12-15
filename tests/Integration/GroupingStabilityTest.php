<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Query;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccupcore\Source;
use Twig\Error\RuntimeError as TwigRuntimeError;
use Twig\Source as TwigSource;
use yii\base\UnknownMethodException;
use yii\db\Exception as DbException;

// The inbox's wording is display only: the hashes below are the ones the
// recorder stored for these exceptions before the inbox's rows were reworded,
// three of them taken from errors recorded on a development site. A change to
// how errors are grouped shows up here as a changed hash.

/**
 * Places an exception at a file and line with the given trace, as if it had been thrown there.
 *
 * @param Throwable $e The exception.
 * @param string $file The file, relative to the project root.
 * @param int $line The line.
 * @param array<int, array<string, mixed>> $trace The frames, innermost first, with files relative to the project root.
 * @return Throwable
 */
function groupingStabilityTestAt(Throwable $e, string $file, int $line, array $trace = []): Throwable
{
    $root = rtrim(str_replace('\\', '/', (string)Craft::getAlias('@root')), '/');
    $base = $e instanceof Error ? Error::class : Exception::class;
    $trace = array_map(fn(array $frame) => ['file' => $root . '/' . $frame['file']] + $frame, $trace);

    foreach (['file' => $root . '/' . $file, 'line' => $line, 'trace' => $trace] as $name => $value) {
        (new ReflectionProperty($base, $name))->setValue($e, $value);
    }

    return $e;
}

/**
 * Records an exception as a web error and returns its stored fingerprint and ID.
 *
 * @param Throwable $e The exception.
 * @return array{id: int, fingerprint: string}
 */
function groupingStabilityTestCapture(Throwable $e): array
{
    $id = Hiccup::getInstance()->getRecorder()->capture($e, Source::WEB);
    expect($id)->toBeInt();

    return [
        'id' => (int)$id,
        'fingerprint' => (string)(new Query())->select(['fingerprint'])->from(ErrorRecord::tableName())->where(['id' => $id])->scalar(),
    ];
}

it('groups an error thrown in shared code by the plugin frame that called it, as it was recorded on the development site', function() {
    $e = groupingStabilityTestAt(
        new UnknownMethodException('Calling unknown method: johnhenry\\hiccup\\controllers\\ErrorsController::_siteParam()'),
        'vendor/yiisoft/yii2/base/Component.php',
        315,
        [['file' => 'plugins/craft-hiccup/src/controllers/ErrorsController.php', 'line' => 202, 'class' => 'johnhenry\\hiccup\\controllers\\ErrorsController', 'type' => '->', 'function' => '__call']],
    );

    expect(groupingStabilityTestCapture($e)['fingerprint'])->toBe('8d22ee05c0b2fd0c1d2ff855018ef2b490235613');
});

it('groups a Twig error by its template name and line, so a template under its old name keeps its old group', function() {
    $message = 'Key "file" for sequence/mapping with keys "lead, thrown, dir, base, text" does not exist.';
    $old = groupingStabilityTestCapture(new TwigRuntimeError($message, 388, new TwigSource('', 'error-inbox/index')));
    $renamed = groupingStabilityTestCapture(new TwigRuntimeError($message, 388, new TwigSource('', 'hiccup/index')));

    expect($old['fingerprint'])->toBe('aecaa0ef7efdab32469485a9460861ec2494e9a0')
        ->and($renamed['fingerprint'])->toBe(sha1(TwigRuntimeError::class . '|templates:hiccup/index|388'))
        ->and($renamed['id'])->not->toBe($old['id']);
});

it('keeps one group for one site code location whatever the message says', function() {
    $first = groupingStabilityTestCapture(groupingStabilityTestAt(new RuntimeException('Card declined for order 17'), 'modules/Pay.php', 7, [['file' => 'web/index.php', 'line' => 12, 'function' => 'run']]));
    $second = groupingStabilityTestCapture(groupingStabilityTestAt(new RuntimeException('Card declined for order 18, and a much longer message'), 'modules/Pay.php', 7, [['file' => 'web/index.php', 'line' => 12, 'function' => 'run']]));

    expect($first['fingerprint'])->toBe('117e783c2c8f0033a58bee47bbc5b2adad5a650d')
        ->and($second['id'])->toBe($first['id'])
        ->and((int)(new Query())->select(['count'])->from(ErrorRecord::tableName())->where(['id' => $first['id']])->scalar())->toBe(2);
});

it('groups an error with no site or plugin frame by the call into the package that threw it and the database error kind', function() {
    $e = groupingStabilityTestAt(
        new DbException('SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value for column', ['22003', 1264, 'Out of range value for column'], 22003),
        'vendor/yiisoft/yii2/db/Schema.php',
        677,
        [
            ['file' => 'vendor/yiisoft/yii2/db/Command.php', 'line' => 1325, 'class' => 'yii\\db\\Schema', 'type' => '->', 'function' => 'convertException'],
            ['file' => 'vendor/craftcms/cms/src/services/Structures.php', 'line' => 512, 'class' => 'yii\\db\\Command', 'type' => '->', 'function' => 'execute'],
        ],
    );

    expect(groupingStabilityTestCapture($e)['fingerprint'])->toBe('5ecf7934211b59959eb8ea91cf3b69c674ea4f42');
});

it('groups a log message by its category and its wording without quoted values or numbers', function() {
    $recorder = Hiccup::getInstance()->getRecorder();
    $first = $recorder->captureLog('application', 'Cache miss for "pricing" after 1234 ms');
    $second = $recorder->captureLog('application', 'Cache miss for "shipping" after 87 ms');

    expect($second)->toBe($first)
        ->and((string)(new Query())->select(['fingerprint'])->from(ErrorRecord::tableName())->where(['id' => $first])->scalar())->toBe('c13e48a6a3b99dd0c23618250c2ed386cd7ff30a');
});
