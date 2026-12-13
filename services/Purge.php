<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\services;

use humhub\modules\gdprTools\models\AuditEvent;
use humhub\modules\gdprTools\Module;
use Yii;

/**
 * The daily purge: the audit log older than its retention, the exports
 * past their expiry. The audit log is itself personal data — it cannot be
 * kept forever (docs/DESIGN.md, "Retention and the purge").
 */
class Purge
{
    /**
     * Runs the purge when it is due (once per purgeIntervalHours), or
     * always with $force. Returns [audit rows deleted, export files
     * deleted], or null when not due.
     */
    public static function run(bool $force = false, ?int $now = null): ?array
    {
        $now ??= time();
        $module = self::module();
        $last = (int)$module->settings->get('lastPurgeAt', 0);
        if (!$force && $last > 0 && $last <= $now && $now - $last < $module->purgeIntervalHours * 3600 - 300) {
            return null;
        }
        $module->settings->set('lastPurgeAt', $now);

        // The retention applies to the rows at rest whatever the switch of
        // the recording says: an administrator who stops the audit must not
        // freeze the existing log forever — it is personal data, and its
        // retention is what the privacy policy promises.
        // The packages expire even when the purge of the log fails: they are
        // the most sensitive files the module keeps.
        try {
            $rows = self::purgeAudit($now);
        } finally {
            $files = Exports::expire($now);
        }

        return [$rows, $files];
    }

    /**
     * Deletes in slices, so that a first purge of a large log does not
     * hold a long lock on the table.
     */
    public static function purgeAudit(int $now): int
    {
        $cutoff = date('Y-m-d H:i:s', $now - self::retentionDays() * 86400);
        $deleted = 0;
        do {
            $ids = AuditEvent::find()->select('id')->where(['<', 'created_at', $cutoff])->limit(5000)->column();
            if ($ids === []) {
                break;
            }
            $deleted += AuditEvent::deleteAll(['id' => $ids]);
        } while (count($ids) === 5000);

        return $deleted;
    }

    public static function retentionDays(): int
    {
        $days = (int)self::module()->settings->get('auditRetentionDays', Module::DEFAULT_AUDIT_RETENTION_DAYS);

        return max(Module::MIN_AUDIT_RETENTION_DAYS, min(Module::MAX_AUDIT_RETENTION_DAYS, $days));
    }

    private static function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('gdpr-tools');

        return $module;
    }
}
