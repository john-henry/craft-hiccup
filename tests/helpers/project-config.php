<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

// Keeps the suite's project config in step with db_test, which every suite in the repo shares.

use craft\db\Query;
use craft\db\Table;

/**
 * Reloads the info row and the project config when another process has saved a newer config version.
 *
 * `ProjectConfig::acquireLock()` refuses a change while the stored config
 * version differs from the one this process loaded, so without this every
 * project config save after another process's would throw
 * `StaleResourceException`. This is the reload Craft's stdio MCP server does
 * between requests, for the same reason.
 *
 * @return void
 */
function hiccupTestSyncProjectConfig(): void
{
    $stored = (new Query())
        ->select(['configVersion'])
        ->from([Table::INFO])
        ->scalar();

    if (!is_string($stored) || $stored === Craft::$app->getInfo()->configVersion) {
        return;
    }

    Craft::$app->getIsInstalled(true);
    Craft::$app->getProjectConfig()->forgetLoadedConfig();
}
