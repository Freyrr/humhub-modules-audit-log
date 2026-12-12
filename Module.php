<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools;

use Throwable;
use Yii;
use yii\helpers\FileHelper;
use yii\helpers\Url;

/**
 * GDPR Tools module.
 *
 * Two jobs, one promise:
 *
 * - the users download their personal data on their own, as article 20 of
 *   the GDPR requires: a machine-readable package with what they wrote,
 *   uploaded and joined, plus a human-readable summary;
 * - the administrators see who did what: a structured audit log of the
 *   administrative actions, kept for a configurable time.
 *
 * The module is careful about the privacy of what it records itself: no IP
 * addresses, no content of posts, no secret values — the audit log says who
 * did what, not what the content was. See docs/DESIGN.md.
 *
 * Settings (stored with the module settings):
 * - auditEnabled: the audit subsystem is on (1, default) or off (0)
 * - exportEnabled: the export subsystem is on (1, default) or off (0)
 * - exportSelfService: users can ask for their export themselves (1,
 *   default) or only the administrators can start one (0)
 * - auditRetentionDays: days the audit log is kept
 * - exportExpiryDays: days an export can be downloaded before it is deleted
 *
 * State (module settings too, never shown in the form):
 * - lastPurgeAt: unix time the audit log and the expired exports were last
 *   purged
 *
 * Disabling the module drops its tables (migrations/uninstall.php), its
 * files and its settings: the audit trail recorded so far is lost.
 */
class Module extends \humhub\components\Module
{
    public const DEFAULT_AUDIT_RETENTION_DAYS = 365;
    public const MIN_AUDIT_RETENTION_DAYS = 30;
    public const MAX_AUDIT_RETENTION_DAYS = 3650;

    public const DEFAULT_EXPORT_EXPIRY_DAYS = 7;
    public const MIN_EXPORT_EXPIRY_DAYS = 1;
    public const MAX_EXPORT_EXPIRY_DAYS = 30;

    /**
     * At most one export per user at a time: asking again while one is
     * queued or running is answered with the one already on its way.
     */
    public bool $oneExportPerUser = true;

    /**
     * Seconds before the same user can ask for a new export after one is
     * ready. The export is heavy on large accounts; the pause keeps the
     * queue for the real requests.
     */
    public int $exportCooldownSeconds = 86400;

    /**
     * Hours the purge of the audit log and of the expired exports waits
     * between two runs; it runs in the daily cron, once a day is enough.
     */
    public int $purgeIntervalHours = 24;

    /**
     * Directory of the export files, inside the runtime of the application
     * (outside the web root). The files are served by the controller of the
     * module after the checks, never directly.
     */
    public function storagePath(): string
    {
        return Yii::getAlias('@runtime/gdpr-tools');
    }

    /**
     * @inheritdoc
     */
    public function getConfigUrl()
    {
        return Url::to(['/gdpr-tools/admin/settings']);
    }

    /**
     * Deletes the export files before the tables and the settings go
     * (parent::disable() runs migrations/uninstall.php). The packages are
     * copies of the personal data of the users: they must not survive the
     * module that made them.
     *
     * @inheritdoc
     */
    public function disable()
    {
        try {
            FileHelper::removeDirectory($this->storagePath());
        } catch (Throwable $e) {
            Yii::error('Could not delete the export files: ' . $e->getMessage(), $this->id);
        }

        return parent::disable();
    }
}
