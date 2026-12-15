<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\records;

use craft\db\ActiveRecord;

/**
 * A signed-in user who hit an error, with their most recent request.
 *
 * Once retention lets the details go, the row stays as a stub: the error,
 * the user, when they first hit it and how many times, with `lastSeen` and
 * every other detail null. The stub is how a returning user is recognised,
 * so they are not counted on the error twice.
 *
 * @property int $id
 * @property int $errorId
 * @property int $userId
 * @property int $count
 * @property string $firstSeen
 * @property string|null $lastSeen
 * @property string|null $lastUrl
 * @property string|null $lastMethod
 * @property string|null $lastReferrer
 * @property string|null $groupHandles
 * @property string|null $plan
 * @property int|null $cartId
 * @property int|null $orderId
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class ErrorUserRecord extends ActiveRecord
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
        return '{{%hiccup_error_users}}';
    }
}
