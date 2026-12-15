<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

// Stack trace helpers shared by RecorderTest and TraceTest.

/**
 * Gives an exception a throw site and a stack trace, as PHP reports them.
 *
 * @param Throwable $e The exception.
 * @param array{0: string, 1: int} $thrown The file it was thrown in, relative to the project root or absolute, and the line.
 * @param array<int, array{0: string, 1: int}> $frames The call sites, innermost first, each a file and a line.
 * @return Throwable The same exception.
 */
function recorderTestStack(Throwable $e, array $thrown, array $frames): Throwable
{
    $root = (string)Craft::getAlias('@root');
    $absolute = fn(string $file) => str_starts_with($file, '/') ? $file : $root . '/' . $file;

    (new ReflectionProperty(Exception::class, 'file'))->setValue($e, $absolute($thrown[0]));
    (new ReflectionProperty(Exception::class, 'line'))->setValue($e, $thrown[1]);
    (new ReflectionProperty(Exception::class, 'trace'))->setValue($e, array_map(fn(array $frame) => [
        'file' => $absolute($frame[0]),
        'line' => $frame[1],
        'function' => 'run',
    ], $frames));

    return $e;
}

/**
 * Returns the real path of a Link Audit source file, as PHP puts it in a stack trace.
 *
 * @param string $file The file, relative to the plugin's `src/` folder.
 * @return string
 */
function recorderTestLinkAudit(string $file): string
{
    $folder = realpath((string)Craft::getAlias('@root') . '/plugins/craft-link-audit/src');
    expect($folder)->toBeString();

    return $folder . '/' . $file;
}
