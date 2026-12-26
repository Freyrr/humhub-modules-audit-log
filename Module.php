<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\auditLog;

use yii\helpers\Url;

/**
 * Audit Log module.
 *
 * The administrators see who did what: a structured audit log of the
 * administrative actions — sign-ins, users, content, spaces, memberships,
 * settings, modules — kept for a configurable time.
 *
 * The module is careful about the privacy of what it records itself: no IP
 * addresses, no content of posts, no passwords, the known secret settings
 * masked — the audit log says who did what, not what the content was. See
 * docs/DESIGN.md.
 *
 * Settings (stored with the module settings):
 * - auditEnabled: the recording is on (1, default) or off (0)
 * - auditRetentionDays: days the audit log is kept
 * - authRetentionDays: days the sign-ins are kept, when shorter (0: as
 *   long as the rest of the log)
 *
 * State (module settings too, never shown in the form):
 * - lastPurgeAt: unix time the audit log was last purged
 *
 * Disabling the module drops its table (migrations/uninstall.php) and its
 * settings: the audit trail recorded so far is lost.
 */
class Module extends \humhub\components\Module
{
    public const DEFAULT_AUDIT_RETENTION_DAYS = 365;
    public const MIN_AUDIT_RETENTION_DAYS = 30;
    public const MAX_AUDIT_RETENTION_DAYS = 3650;

    /**
     * The sign-ins can be kept for less time than the rest of the log: in a
     * large community they are most of its rows, and the most personal ones
     * (when each member comes and goes). 0 keeps them as long as the rest.
     */
    public const MIN_AUTH_RETENTION_DAYS = 7;

    /**
     * Hours the purge of the audit log waits between two runs; it runs in
     * the daily cron, once a day is enough.
     */
    public int $purgeIntervalHours = 24;

    /**
     * @inheritdoc
     */
    public function getConfigUrl()
    {
        return Url::to(['/audit-log/admin/settings']);
    }
}
