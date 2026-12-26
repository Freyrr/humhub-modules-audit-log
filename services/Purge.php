<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\auditLog\services;

use humhub\modules\auditLog\models\AuditEvent;
use humhub\modules\auditLog\Module;
use Yii;

/**
 * The daily purge: the audit log older than its retention. The audit log
 * is itself personal data — it cannot be kept forever (docs/DESIGN.md,
 * "Retention and the purge").
 */
class Purge
{
    /**
     * Runs the purge when it is due (once per purgeIntervalHours), or
     * always with $force. Returns the number of audit rows deleted, or null
     * when not due.
     */
    public static function run(bool $force = false, ?int $now = null): ?int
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
        return self::purgeAudit($now);
    }

    /**
     * Deletes in slices, so that a first purge of a large log does not
     * hold a long lock on the table.
     */
    public static function purgeAudit(int $now): int
    {
        $deleted = self::purgeBefore($now - self::retentionDays() * 86400, []);
        $auth = self::authRetentionDays();
        if ($auth > 0 && $auth < self::retentionDays()) {
            // Read through the index on (category, created_at).
            $deleted += self::purgeBefore($now - $auth * 86400, ['category' => 'auth']);
        }

        return $deleted;
    }

    private static function purgeBefore(int $time, array $condition): int
    {
        $cutoff = date('Y-m-d H:i:s', $time);
        $deleted = 0;
        do {
            $ids = AuditEvent::find()->select('id')->where($condition)->andWhere(['<', 'created_at', $cutoff])->limit(5000)->column();
            if ($ids === []) {
                break;
            }
            $deleted += AuditEvent::deleteAll(['id' => $ids]);
        } while (count($ids) === 5000);

        return $deleted;
    }

    /**
     * Days the sign-ins are kept, when shorter than the rest of the log; 0
     * when they follow the rest. A value below the minimum, written by
     * hand, is raised to it.
     */
    public static function authRetentionDays(): int
    {
        $days = (int)self::module()->settings->get('authRetentionDays', 0);

        return $days <= 0 ? 0 : max(Module::MIN_AUTH_RETENTION_DAYS, min(Module::MAX_AUDIT_RETENTION_DAYS, $days));
    }

    public static function retentionDays(): int
    {
        $days = (int)self::module()->settings->get('auditRetentionDays', Module::DEFAULT_AUDIT_RETENTION_DAYS);

        return max(Module::MIN_AUDIT_RETENTION_DAYS, min(Module::MAX_AUDIT_RETENTION_DAYS, $days));
    }

    private static function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('audit-log');

        return $module;
    }
}
