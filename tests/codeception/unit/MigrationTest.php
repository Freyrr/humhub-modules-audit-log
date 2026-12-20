<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace auditLog\unit;

use auditLog\AuditLogTestCase;
use Yii;

/**
 * The table of the module takes the collation of the "user" table of the
 * core (tests/bin/run-humhub-tests.sh changes the default of the database
 * before the module is enabled, so that this test means something).
 */
class MigrationTest extends AuditLogTestCase
{
    public function testTablesHaveTheCollationOfTheCore(): void
    {
        $collation = static fn(string $table): string => (string)Yii::$app->db->createCommand(
            'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table',
            [':table' => Yii::$app->db->schema->getRawTableName($table)],
        )->queryScalar();

        $expected = $collation('{{%user}}');
        $this->assertNotSame('', $expected);
        $this->assertSame($expected, $collation('{{%audit_log_event}}'));
    }
}
