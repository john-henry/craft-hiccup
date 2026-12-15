<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\records;

use craft\db\ActiveRecord;

/**
 * Occurrences of an error on one day, for the history chart.
 *
 * @property int $id
 * @property int $errorId
 * @property string $day
 * @property int $count
 * @property int $people
 * @property int $bots
 * @property int $system
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class ErrorDayRecord extends ActiveRecord
{
    // =========================================================================
    // Static Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return string The table name.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public static function tableName(): string
    {
        return '{{%hiccup_error_days}}';
    }
}
