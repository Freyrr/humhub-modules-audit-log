<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\auditLog\commands;

use humhub\modules\auditLog\services\Purge;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Console commands of the module: yii audit-log/...
 */
class AuditLogController extends Controller
{
    /**
     * Purges the audit log older than the retention. The daily cron runs
     * this on its own; the command is for the administrators.
     */
    public function actionPurge(): int
    {
        $rows = Purge::run(true);
        $this->stdout("Audit rows deleted: $rows\n");

        return ExitCode::OK;
    }
}
