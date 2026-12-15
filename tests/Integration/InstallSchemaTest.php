<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

use craft\db\Table;
use craft\helpers\StringHelper;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\migrations\Install;

/**
 * Columns, indexes and foreign keys of a table, in a form two databases can be compared by.
 *
 * @param craft\db\Connection $db The connection to read through.
 * @param string $table The table name, with the `{{%…}}` prefix syntax.
 * @return array The structure.
 * @author John Henry Donovan
 * @since 1.0.0
 */
function installSchemaTestStructure(craft\db\Connection $db, string $table): array
{
    $schema = $db->getSchema();
    $columns = [];

    foreach ($schema->getTableSchema($table, true)->columns as $name => $column) {
        $columns[$name] = [$column->dbType, $column->allowNull, $column->defaultValue, $column->isPrimaryKey];
    }

    $indexes = array_map(static fn($index) => [$index->columnNames, $index->isUnique], $schema->getTableIndexes($table, true));
    $foreignKeys = array_map(static fn($key) => [$key->columnNames, str_replace($db->tablePrefix, '', $schema->getRawTableName($key->foreignTableName)), $key->foreignColumnNames, strtoupper((string)$key->onDelete)], $schema->getTableForeignKeys($table, true));
    sort($indexes);
    sort($foreignKeys);

    return ['columns' => $columns, 'indexes' => $indexes, 'foreignKeys' => $foreignKeys];
}

it('builds the installed schema, table for table, from the install migration alone', function() {
    $main = Craft::$app->getDb();
    $tables = array_map(
        static fn(string $name) => '{{%' . substr($name, strlen($main->tablePrefix)) . '}}',
        array_values(array_filter($main->getSchema()->getTableNames('', true), static fn(string $name) => str_starts_with($name, $main->tablePrefix . 'hiccup_'))),
    );

    // MySQL commits on DDL, which would end the test's own transaction, so the
    // install runs on a connection of its own, with a table prefix of its own.
    $scratch = clone $main;
    $scratch->tablePrefix = 'hcis' . strtolower(StringHelper::randomString(6)) . '_';

    try {
        $scratch->createCommand()->createTable(Table::USERS, ['id' => 'pk'])->execute();

        expect((new Install(['db' => $scratch, 'compact' => true]))->safeUp())->toBeTrue()
            ->and($tables)->not->toBeEmpty();

        foreach ($tables as $table) {
            expect($scratch->tableExists($table))->toBeTrue("{$table} is missing from a fresh install")
                ->and(installSchemaTestStructure($scratch, $table))->toEqual(installSchemaTestStructure($main, $table), "{$table} differs on a fresh install");
        }
    } finally {
        (new Install(['db' => $scratch, 'compact' => true]))->safeDown();
        $scratch->createCommand()->dropTableIfExists(Table::USERS)->execute();
        $scratch->close();
    }
});

it('ships the install migration alone, at schema version 1.0.14', function() {
    $files = glob(Craft::getAlias('@johnhenry/hiccup/migrations') . '/m*.php');

    expect(Hiccup::getInstance()->schemaVersion)->toBe('1.0.14')
        ->and($files)->toBe([]);
});
