<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\migrations;

use craft\db\Migration;
use craft\db\Table;
use johnhenry\hiccup\records\ActivityRecord;
use johnhenry\hiccup\records\ErrorDayRecord;
use johnhenry\hiccup\records\ErrorRecord;
use johnhenry\hiccup\records\ErrorTagRecord;
use johnhenry\hiccup\records\ErrorUserRecord;
use johnhenry\hiccup\records\OccurrenceRecord;
use johnhenry\hiccup\services\ErasureLog;
use johnhenry\hiccup\services\Retention;
use johnhenry\hiccup\storage\DbErrorStore;

/**
 * Installation migration.
 *
 * Each table is created by its own guarded method, so a rerun on a half-built
 * schema creates the tables that are missing instead of failing on the first
 * one that already exists. A table that exists is left as it is; its columns
 * are not checked. The errors table is created first, since every other table
 * but the erasure log carries a foreign key to it.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class Install extends Migration
{
    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @return bool Whether the migration succeeded.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function safeUp(): bool
    {
        $this->_createErrorsTable();
        $this->_createErrorDaysTable();
        $this->_createErrorUsersTable();
        $this->_createErrorTagsTable();
        $this->_createActivityTable();
        $this->createOccurrencesTable();
        $this->createErasePendingTable();
        $this->_createErrorHoursTable();
        $this->createErasureLogTable();

        $this->db->getSchema()->refresh();

        return true;
    }

    /**
     * @inheritdoc
     *
     * Dropped in reverse creation order: the errors table goes last, since the
     * others point at it.
     *
     * @return bool Whether the migration succeeded.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function safeDown(): bool
    {
        $this->dropTableIfExists(ErasureLog::TABLE);
        $this->dropTableIfExists(DbErrorStore::HOURS_TABLE);
        $this->dropTableIfExists(Retention::PENDING_TABLE);
        $this->dropTableIfExists(OccurrenceRecord::tableName());
        $this->dropTableIfExists(ActivityRecord::tableName());
        $this->dropTableIfExists(ErrorTagRecord::tableName());
        $this->dropTableIfExists(ErrorUserRecord::tableName());
        $this->dropTableIfExists(ErrorDayRecord::tableName());
        $this->dropTableIfExists(ErrorRecord::tableName());

        $this->db->getSchema()->refresh();

        return true;
    }

    /**
     * Creates the stored occurrences table, when it is missing.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function createOccurrencesTable(): void
    {
        $table = OccurrenceRecord::tableName();

        if ($this->db->tableExists($table)) {
            return;
        }

        $this->createTable($table, [
            'id' => $this->primaryKey(),
            'errorId' => $this->integer()->notNull(),
            'occurredAt' => $this->dateTime()->notNull(),
            'source' => $this->string(10)->notNull(),
            'message' => $this->text()->notNull(),
            'url' => $this->text()->null(),
            'statusCode' => $this->smallInteger()->null(),
            'userId' => $this->integer()->null(),
            // JSON, which can outgrow a text column.
            'frames' => $this->mediumText()->notNull(),
            // JSON list of the previous exceptions, outermost first; null when there are none.
            'chain' => $this->text()->null(),
            // JSON: the environment, as on the error row's lastContext.
            'context' => $this->text()->null(),
            // JSON from RequestSnapshot, for web occurrences while storeRequestDetails is on.
            'request' => $this->mediumText()->null(),
            // JSON: tag values by key.
            'tags' => $this->text()->null(),
            // One of the `Visitor` constants; null on rows stored before visitors were classified.
            'visitor' => $this->string(20)->null(),
            // JSON list of the reasons the verdict was given.
            'visitorReasons' => $this->text()->null(),
        ]);

        $this->createIndex(null, $table, ['errorId', 'occurredAt'], false);
        $this->createIndex(null, $table, ['userId'], false);
        $this->createIndex(null, $table, ['occurredAt'], false);

        $this->addForeignKey(null, $table, ['errorId'], ErrorRecord::tableName(), ['id'], 'CASCADE', null);
        // Erasure deletes the user's occurrences outright; on a hard delete this
        // clears userId first, so erasure finds them by the ids it read beforehand.
        $this->addForeignKey(null, $table, ['userId'], Table::USERS, ['id'], 'SET NULL', null);
    }

    /**
     * Creates the table of ids remembered for deleted users until their erase succeeds, when it is missing.
     *
     * There is no foreign key to the users table: each row outlives the user
     * it names.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function createErasePendingTable(): void
    {
        $table = Retention::PENDING_TABLE;

        if ($this->db->tableExists($table)) {
            return;
        }

        $this->createTable($table, [
            'id' => $this->primaryKey(),
            'userId' => $this->integer()->notNull(),
            // JSON lists of the error and occurrence ids the user was on when deleted.
            'errorIds' => $this->text()->notNull(),
            'occurrenceIds' => $this->text()->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
        ]);

        $this->createIndex(null, $table, ['userId'], true);
    }

    /**
     * Creates the erasure log table, when it is missing.
     *
     * It has no link to the errors table, so deleting an error leaves the log alone, and no column for the
     * person erased. `userId` is the admin who acted, cleared when that user
     * is deleted for good.
     *
     * @return void
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function createErasureLogTable(): void
    {
        $table = ErasureLog::TABLE;

        if ($this->db->tableExists($table)) {
            return;
        }

        $this->createTable($table, [
            'id' => $this->primaryKey(),
            // user, email, residual or deleted-user
            'operation' => $this->string(20)->notNull(),
            // admin, self, console or system
            'initiatedBy' => $this->string(10)->notNull(),
            // The admin who acted; null for anyone else.
            'userId' => $this->integer()->null(),
            // completed, partial or failed
            'outcome' => $this->string(10)->notNull(),
            // error, locked, some-failed or time-limit; null when completed.
            'reason' => $this->string(20)->null(),
            'users' => $this->integer()->notNull()->defaultValue(0),
            'errors' => $this->integer()->notNull()->defaultValue(0),
            'occurrences' => $this->integer()->notNull()->defaultValue(0),
            'links' => $this->integer()->notNull()->defaultValue(0),
            'fields' => $this->integer()->notNull()->defaultValue(0),
            'tags' => $this->integer()->notNull()->defaultValue(0),
            'failed' => $this->integer()->notNull()->defaultValue(0),
            'notReached' => $this->integer()->notNull()->defaultValue(0),
            // The UTC day, operation, outcome and reason of a system entry added up per day; null otherwise.
            'rollupKey' => $this->string(60)->null(),
            'dateCreated' => $this->dateTime()->notNull(),
        ]);

        $this->createIndex(null, $table, ['dateCreated'], false);
        $this->createIndex(null, $table, ['rollupKey'], true);
        $this->createIndex(null, $table, ['userId'], false);

        $this->addForeignKey(null, $table, ['userId'], Table::USERS, ['id'], 'SET NULL', null);
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Creates the errors table: one row per fingerprint.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _createErrorsTable(): void
    {
        $table = ErrorRecord::tableName();

        if ($this->db->tableExists($table)) {
            return;
        }

        $this->createTable($table, [
            'id' => $this->primaryKey(),
            'fingerprint' => $this->char(40)->notNull(),
            'class' => $this->string(255)->notNull(),
            'message' => $this->text()->notNull(),
            'file' => $this->string(500)->notNull(),
            'line' => $this->integer()->notNull(),
            'source' => $this->string(10)->notNull(),
            'url' => $this->text()->null(),
            'statusCode' => $this->smallInteger()->null(),
            'environment' => $this->string(50)->notNull(),
            'status' => $this->string(10)->notNull()->defaultValue('unresolved'),
            'snoozedUntil' => $this->dateTime()->null(),
            'count' => $this->integer()->notNull()->defaultValue(0),
            // Distinct signed-in users ever recorded. Erasure lowers it; retention does not.
            'userCount' => $this->integer()->notNull()->defaultValue(0),
            // Occurrences with a signed-in user, from any source.
            'signedInCount' => $this->integer()->notNull()->defaultValue(0),
            // Web occurrences with nobody signed in.
            'anonymousCount' => $this->integer()->notNull()->defaultValue(0),
            // Occurrences in site and front-end action requests.
            'siteCount' => $this->integer()->notNull()->defaultValue(0),
            // Occurrences in control panel requests, including control panel action requests.
            'cpCount' => $this->integer()->notNull()->defaultValue(0),
            'firstSeen' => $this->dateTime()->notNull(),
            'lastSeen' => $this->dateTime()->notNull(),
            // JSON, which can outgrow a text column.
            'lastFrames' => $this->mediumText()->null(),
            // JSON: the latest occurrence's previous exceptions, outermost first; null when there are none.
            'lastChain' => $this->text()->null(),
            // JSON: the latest occurrence's versions, request type, enabled plugins, and browser and OS names.
            'lastContext' => $this->text()->null(),
            // The attributed plugin or module handle.
            'plugin' => $this->string(100)->null(),
            'alertPending' => $this->boolean()->notNull()->defaultValue(false),
            'lastAlertedAt' => $this->dateTime()->null(),
            // Slack alert state, kept apart from email so each channel retries on its own.
            'slackPending' => $this->boolean()->notNull()->defaultValue(false),
            'slackAlertedAt' => $this->dateTime()->null(),
            'issueTracker' => $this->string(20)->null(),
            'issueNumber' => $this->integer()->null(),
            'issueUrl' => $this->string(500)->null(),
            'issueState' => $this->string(10)->null(),
            'issueCheckedAt' => $this->dateTime()->null(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, $table, ['fingerprint'], true);
        $this->createIndex(null, $table, ['status'], false);
        $this->createIndex(null, $table, ['lastSeen'], false);
        $this->createIndex(null, $table, ['plugin'], false);
        $this->createIndex(null, $table, ['alertPending'], false);
        $this->createIndex(null, $table, ['slackPending'], false);
    }

    /**
     * Creates the per-day counts table behind the history chart.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _createErrorDaysTable(): void
    {
        $table = ErrorDayRecord::tableName();

        if ($this->db->tableExists($table)) {
            return;
        }

        $this->createTable($table, [
            'id' => $this->primaryKey(),
            'errorId' => $this->integer()->notNull(),
            'day' => $this->date()->notNull(),
            'count' => $this->integer()->notNull()->defaultValue(0),
            // Occurrences from people, from bots, and from console commands, queue jobs and log messages. The rest were not classified.
            'people' => $this->integer()->notNull()->defaultValue(0),
            'bots' => $this->integer()->notNull()->defaultValue(0),
            'system' => $this->integer()->notNull()->defaultValue(0),
        ]);

        $this->createIndex(null, $table, ['errorId', 'day'], true);

        $this->addForeignKey(null, $table, ['errorId'], ErrorRecord::tableName(), ['id'], 'CASCADE', null);
    }

    /**
     * Creates the affected-users table.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _createErrorUsersTable(): void
    {
        $table = ErrorUserRecord::tableName();

        if ($this->db->tableExists($table)) {
            return;
        }

        $this->createTable($table, [
            'id' => $this->primaryKey(),
            'errorId' => $this->integer()->notNull(),
            'userId' => $this->integer()->notNull(),
            'count' => $this->integer()->notNull()->defaultValue(0),
            'firstSeen' => $this->dateTime()->notNull(),
            // Null, with every column after it, on a stub row retention has stripped of its details.
            'lastSeen' => $this->dateTime()->null(),
            'lastUrl' => $this->text()->null(),
            'lastMethod' => $this->string(10)->null(),
            'lastReferrer' => $this->text()->null(),
            // JSON list of the group handles the user belonged to at the time.
            'groupHandles' => $this->text()->null(),
            'plan' => $this->string(255)->null(),
            'cartId' => $this->integer()->null(),
            'orderId' => $this->integer()->null(),
        ]);

        $this->createIndex(null, $table, ['errorId', 'userId'], true);
        $this->createIndex(null, $table, ['lastSeen'], false);
        // The errorId side is covered by the unique index above.
        $this->createIndex(null, $table, ['userId'], false);

        $this->addForeignKey(null, $table, ['errorId'], ErrorRecord::tableName(), ['id'], 'CASCADE', null);
        $this->addForeignKey(null, $table, ['userId'], Table::USERS, ['id'], 'CASCADE', null);
    }

    /**
     * Creates the tag counts table.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _createErrorTagsTable(): void
    {
        $table = ErrorTagRecord::tableName();

        if ($this->db->tableExists($table)) {
            return;
        }

        $this->createTable($table, [
            'id' => $this->primaryKey(),
            'errorId' => $this->integer()->notNull(),
            'tagKey' => $this->string(50)->notNull(),
            'tagValue' => $this->string(100)->notNull(),
            'count' => $this->integer()->notNull()->defaultValue(0),
        ]);

        $this->createIndex(null, $table, ['errorId', 'tagKey', 'tagValue'], true);

        $this->addForeignKey(null, $table, ['errorId'], ErrorRecord::tableName(), ['id'], 'CASCADE', null);
    }

    /**
     * Creates the activity timeline table.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _createActivityTable(): void
    {
        $table = ActivityRecord::tableName();

        if ($this->db->tableExists($table)) {
            return;
        }

        $this->createTable($table, [
            'id' => $this->primaryKey(),
            'errorId' => $this->integer()->notNull(),
            // first-seen, resolved, unresolved, snoozed, reopened, issue-created, issue-reopened
            'action' => $this->string(20)->notNull(),
            // The control panel user who acted. Null for automatic entries.
            'userId' => $this->integer()->null(),
            'note' => $this->text()->null(),
            // A short qualifier, such as the snooze length.
            'detail' => $this->string(100)->null(),
            'dateCreated' => $this->dateTime()->notNull(),
        ]);

        $this->createIndex(null, $table, ['errorId', 'dateCreated'], false);
        $this->createIndex(null, $table, ['userId'], false);
        // The New and Reopened rules read the errors with a given status change by action.
        $this->createIndex(null, $table, ['action', 'errorId'], false);

        $this->addForeignKey(null, $table, ['errorId'], ErrorRecord::tableName(), ['id'], 'CASCADE', null);
        // The history stays when the person who acted is deleted.
        $this->addForeignKey(null, $table, ['userId'], Table::USERS, ['id'], 'SET NULL', null);
    }

    /**
     * Creates the per-hour counts table behind the chart of a young error, when it is missing.
     *
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _createErrorHoursTable(): void
    {
        $table = DbErrorStore::HOURS_TABLE;

        if ($this->db->tableExists($table)) {
            return;
        }

        $this->createTable($table, [
            'id' => $this->primaryKey(),
            'errorId' => $this->integer()->notNull(),
            // The start of the UTC hour.
            'hour' => $this->dateTime()->notNull(),
            'count' => $this->integer()->notNull()->defaultValue(0),
            'people' => $this->integer()->notNull()->defaultValue(0),
            'bots' => $this->integer()->notNull()->defaultValue(0),
            'system' => $this->integer()->notNull()->defaultValue(0),
        ]);

        $this->createIndex(null, $table, ['errorId', 'hour'], true);
        $this->createIndex(null, $table, ['hour'], false);

        $this->addForeignKey(null, $table, ['errorId'], ErrorRecord::tableName(), ['id'], 'CASCADE', null);
    }
}
