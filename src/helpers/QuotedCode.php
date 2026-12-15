<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use Craft;
use johnhenry\hiccupcore\QuotedSource;

/**
 * Prepares stack frames' code lines for quoting outside the site, in GitHub issues and Copy for AI.
 *
 * Frames in the project's `config/` folder lose their code and are marked
 * `fromConfig`, since config files are where credentials get hard-coded. In
 * every other frame, string values given to credential names are masked.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class QuotedCode
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the frames ready to quote.
     *
     * @param array<int, array<string, mixed>> $frames Frames from `Inbox::getFrames()`.
     * @return array<int, array<string, mixed>> The same frames, each with `fromConfig`, and `context` masked or null.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function frames(array $frames): array
    {
        foreach ($frames as $i => $frame) {
            $frames[$i]['fromConfig'] = self::isConfigFile((string)($frame['file'] ?? ''));

            if ($frames[$i]['fromConfig']) {
                $frames[$i]['context'] = null;
                continue;
            }

            if (is_array($frame['context'] ?? null)) {
                $frames[$i]['context'] = array_map(
                    fn($text) => QuotedSource::maskLine((string)$text),
                    $frame['context'],
                );
            }
        }

        return $frames;
    }

    /**
     * Returns whether a frame's file is in the project's `config/` folder.
     *
     * Frames hold paths relative to the project root, but an absolute path
     * inside the root is accepted too.
     *
     * @param string $file The frame's file.
     * @return bool
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function isConfigFile(string $file): bool
    {
        $file = str_replace('\\', '/', $file);
        $root = rtrim(str_replace('\\', '/', (string)Craft::getAlias('@root')), '/');

        if ($root !== '' && str_starts_with($file, $root . '/')) {
            $file = substr($file, strlen($root) + 1);
        }

        while (str_starts_with($file, './')) {
            $file = substr($file, 2);
        }

        return str_starts_with($file, 'config/');
    }
}
