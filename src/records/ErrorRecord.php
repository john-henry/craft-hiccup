<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\records;

use craft\db\ActiveRecord;

/**
 * A grouped error: one row per fingerprint, with running totals.
 *
 * @property int $id
 * @property string $fingerprint
 * @property string $class
 * @property string $message
 * @property string $file
 * @property int $line
 * @property string $source
 * @property string|null $url
 * @property int|null $statusCode
 * @property string $environment
 * @property string $status
 * @property string|null $snoozedUntil
 * @property int $count
 * @property int $userCount
 * @property int $signedInCount
 * @property int $anonymousCount
 * @property int $siteCount
 * @property int $cpCount
 * @property string $firstSeen
 * @property string $lastSeen
 * @property string|null $lastFrames
 * @property string|null $lastChain
 * @property string|null $plugin
 * @property bool $alertPending
 * @property string|null $lastAlertedAt
 * @property bool $slackPending
 * @property string|null $slackAlertedAt
 * @property string|null $issueTracker
 * @property int|null $issueNumber
 * @property string|null $issueUrl
 * @property string|null $issueState
 * @property string|null $issueCheckedAt
 * @property string $dateCreated
 * @property string $dateUpdated
 * @property string $uid
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class ErrorRecord extends ActiveRecord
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
        return '{{%hiccup_errors}}';
    }
}
