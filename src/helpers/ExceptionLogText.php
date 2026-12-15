<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\helpers;

use PDOException;
use Throwable;
use yii\db\Exception as DbException;

/**
 * Describes a caught exception for the Craft log without its message.
 *
 * A database exception's message carries the SQL with its bound values, which
 * for Hiccup are error messages, URLs and request snapshots. The log gets the
 * exception's class and, for a database failure, the driver code and SQLSTATE.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
final class ExceptionLogText
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns the exception's class, with the driver code and SQLSTATE of the database failure in its chain.
     *
     * @param Throwable $e The exception.
     * @return string For example `yii\db\Exception (code 1406, SQLSTATE 22001)`.
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public static function describe(Throwable $e): string
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (!$current instanceof DbException && !$current instanceof PDOException) {
                continue;
            }

            $errorInfo = is_array($current->errorInfo) ? $current->errorInfo : [];
            $details = [];

            if (isset($errorInfo[1]) && is_numeric($errorInfo[1])) {
                $details[] = 'code ' . (int)$errorInfo[1];
            }

            if (isset($errorInfo[0]) && is_string($errorInfo[0]) && preg_match('/^[0-9A-Z]{5}$/', $errorInfo[0]) === 1) {
                $details[] = 'SQLSTATE ' . $errorInfo[0];
            }

            if ($details !== []) {
                return $e::class . ' (' . implode(', ', $details) . ')';
            }
        }

        return $e::class;
    }
}
