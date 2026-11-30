<?php

declare(strict_types=1);

namespace justinholtweb\telescope\migrations;

use craft\db\Migration;

/**
 * The scheduled-report archive: one row per site, frequency and period.
 *
 * The unique key on (siteId, frequency, periodStart) is what makes the cron
 * safe to run twice — the second run finds the report already sent.
 */
class m261130_000000_create_reports_table extends Migration
{
    public const TABLE = '{{%telescope_reports}}';

    public function safeUp(): bool
    {
        self::createReportsTable($this);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::TABLE);

        return true;
    }

    public static function createReportsTable(Migration $migration): void
    {
        if ($migration->db->tableExists(self::TABLE)) {
            return;
        }

        $migration->createTable(self::TABLE, [
            'id' => $migration->primaryKey(),
            'siteId' => $migration->integer()->notNull(),
            'frequency' => $migration->string(16)->notNull(),
            'periodStart' => $migration->date()->notNull(),
            'periodEnd' => $migration->date()->notNull(),
            'data' => $migration->json()->notNull(),
            'recipients' => $migration->text(),
            'sentAt' => $migration->dateTime(),
            'dateCreated' => $migration->dateTime()->notNull(),
            'dateUpdated' => $migration->dateTime()->notNull(),
            'uid' => $migration->uid(),
        ]);

        $migration->createIndex(null, self::TABLE, ['siteId', 'frequency', 'periodStart'], true);
        $migration->addForeignKey(null, self::TABLE, ['siteId'], '{{%sites}}', ['id'], 'CASCADE');
    }
}
