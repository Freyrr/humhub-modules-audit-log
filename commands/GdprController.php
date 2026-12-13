<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\commands;

use humhub\modules\gdprTools\services\Exports;
use humhub\modules\gdprTools\services\Purge;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Console commands of the module: yii gdpr-tools/...
 */
class GdprController extends Controller
{
    /**
     * Purges the audit log older than the retention and deletes the
     * expired exports. The daily cron runs this on its own; the command is
     * for the administrators.
     */
    public function actionPurge(): int
    {
        [$rows, $files] = Purge::run(true);
        $this->stdout("Audit rows deleted: $rows\nExport files deleted: $files\n");

        return ExitCode::OK;
    }

    /**
     * Queues the export of a user, by username or e-mail — for the
     * administrator answering a request from the shell. The row of the
     * audit log says "console", with no user behind it.
     */
    public function actionExport(string $user): int
    {
        $users = Exports::findUsers($user);
        if (count($users) > 1) {
            $this->stderr("More than one user matches: this username is the e-mail of somebody else.\n");

            return ExitCode::DATAERR;
        }
        $found = $users[0] ?? null;
        if ($found === null) {
            $this->stderr("No user with this username or e-mail.\n");

            return ExitCode::DATAERR;
        }
        $export = Exports::request($found);
        $this->stdout('Export #' . $export->id . " queued for {$found->username}.\n");

        return ExitCode::OK;
    }
}
