<?php

declare(strict_types=1);

namespace justinholtweb\telescope\migrations;

use craft\db\Migration;

/**
 * Fresh installs get the report archive straight away; existing installs get
 * it from {@see m261130_000000_create_reports_table}.
 */
class Install extends Migration
{
    public function safeUp(): bool
    {
        m261130_000000_create_reports_table::createReportsTable($this);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(m261130_000000_create_reports_table::TABLE);

        return true;
    }
}
