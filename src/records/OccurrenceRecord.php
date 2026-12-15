<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\records;

use craft\db\ActiveRecord;

/**
 * One stored occurrence of an error, with its own trace, environment and request.
 *
 * Only the newest `occurrencesPerError` rows are kept for each error.
 *
 * @property int $id
 * @property int $errorId
 * @property string $occurredAt
 * @property string $source
 * @property string $message
 * @property string|null $url
 * @property int|null $statusCode
 * @property int|null $userId
 * @property string $frames
 * @property string|null $chain
 * @property string|null $context
 * @property string|null $request
 * @property string|null $tags
 * @property string|null $visitor
 * @property string|null $visitorReasons
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class OccurrenceRecord extends ActiveRecord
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
        return '{{%hiccup_occurrences}}';
    }
}
