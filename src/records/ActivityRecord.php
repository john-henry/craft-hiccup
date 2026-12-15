<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\records;

use craft\db\ActiveRecord;

/**
 * One entry in an error's activity timeline.
 *
 * @property int $id
 * @property int $errorId
 * @property string $action
 * @property int|null $userId
 * @property string|null $note
 * @property string|null $detail
 * @property string $dateCreated
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class ActivityRecord extends ActiveRecord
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
        return '{{%hiccup_activity}}';
    }
}
