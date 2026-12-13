<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\services;

use humhub\modules\gdprTools\export\Exporter;
use humhub\modules\gdprTools\jobs\BuildExport;
use humhub\modules\gdprTools\models\Export;
use humhub\modules\gdprTools\Module;
use humhub\modules\gdprTools\notifications\ExportReady;
use humhub\modules\user\models\User;
use Throwable;
use Yii;
use yii\helpers\FileHelper;

/**
 * The lifecycle of the exports: requested, built in the queue, downloaded,
 * expired. Every step is in the audit log — the request, the completion,
 * every download and the expiry (docs/DESIGN.md).
 */
class Exports
{
    /**
     * Asks for the export of $user, on their own or by an administrator.
     *
     * One export per user at a time: while one is queued or running, or
     * while the last one is ready and younger than the cooldown, that one
     * is the answer — the export is heavy, the queue is for real requests.
     * An administrator answering a signed request bypasses the cooldown, and
     * does not get the export somebody else asked for: they could neither
     * download it nor hear that it is ready.
     */
    public static function request(User $user, ?User $by = null): Export
    {
        $module = self::module();
        $byAdmin = $by !== null && (int)$by->id !== (int)$user->id;

        if ($module->oneExportPerUser) {
            $pending = Export::find()
                ->where(['user_id' => $user->id, 'status' => Export::PENDING])
                ->andFilterWhere(['requested_by_user_id' => $byAdmin ? $by->id : null])
                ->orderBy(['id' => SORT_DESC])
                ->one();
            if ($pending !== null) {
                return $pending;
            }
        }
        $last = Export::find()->where(['user_id' => $user->id])->orderBy(['id' => SORT_DESC])->one();
        if ($last !== null) {
            if (!$byAdmin && (int)$last->status === Export::STATUS_READY && $last->isDownloadable()
                && strtotime($last->created_at) > time() - $module->exportCooldownSeconds) {
                return $last;
            }
        }

        $export = new Export();
        $export->user_id = $user->id;
        $export->requested_by_user_id = $by?->id ?? $user->id;
        $export->created_at = date('Y-m-d H:i:s');
        $export->status = Export::STATUS_QUEUED;
        $export->save(false);

        Audit::record('export', $byAdmin ? 'requested_by_admin' : 'requested', $user, ['export' => (int)$export->id]);
        Yii::$app->queue->push(new BuildExport(['exportId' => (int)$export->id]));

        return $export;
    }

    /**
     * The users with this username or e-mail. More than one is possible: a
     * username may be written like the e-mail address of somebody else, and
     * handing the personal data of the wrong person over must not depend on
     * which of the two has the lower id.
     *
     * @return User[]
     */
    public static function findUsers(string $name): array
    {
        return $name === '' ? [] : User::find()->where(['username' => $name])->orWhere(['email' => $name])->limit(2)->all();
    }

    /**
     * Builds the package of an export (called by the job). Never throws:
     * a failure is written in the row, with a reason for the
     * administrators, and in the audit log.
     */
    public static function build(int $exportId): void
    {
        $export = Export::findOne(['id' => $exportId]);
        if ($export === null || !in_array((int)$export->status, Export::PENDING, true)) {
            return;
        }
        $user = User::findOne(['id' => $export->user_id]);
        if ($user === null) {
            $export->delete();
            return;
        }
        $export->status = Export::STATUS_RUNNING;
        $export->save(false);

        $module = self::module();
        $name = 'export-' . $export->id . '-' . bin2hex(random_bytes(16)) . '.zip';
        $path = $module->storagePath() . '/' . $name;
        try {
            FileHelper::createDirectory($module->storagePath(), 0700);
            Exporter::build($user, $path);
            $export->status = Export::STATUS_READY;
            $export->file_path = $name;
            $export->file_size = (int)filesize($path);
            $export->ready_at = date('Y-m-d H:i:s');
            $export->expires_at = date('Y-m-d H:i:s', time() + self::expiryDays() * 86400);
            $export->error = '';
            $export->save(false);
            Audit::record('export', 'ready', $user, ['export' => (int)$export->id, 'size' => (int)$export->file_size]);
        } catch (Throwable $e) {
            if (is_file($path)) {
                @unlink($path);
            }
            Yii::error('Export ' . $export->id . ' failed: ' . $e->getMessage(), 'gdpr-tools');
            $export->status = Export::STATUS_FAILED;
            $export->error = mb_substr($e->getMessage(), 0, 255);
            $export->save(false);
            Audit::record('export', 'failed', $user, ['export' => (int)$export->id]);
            return;
        }

        self::notify($export, $user);
    }

    /**
     * Whether $viewer may download $export: the user it belongs to, or the
     * system administrator who asked for it on the user's behalf (to hand
     * it over). Nobody else — the package is a copy of personal data.
     */
    public static function canDownload(Export $export, User $viewer): bool
    {
        if ((int)$export->user_id === (int)$viewer->id) {
            return true;
        }

        return (int)$export->requested_by_user_id === (int)$viewer->id && $viewer->isSystemAdmin();
    }

    /**
     * Records a download: a download is a disclosure of personal data,
     * the one reading that is audited.
     */
    public static function downloaded(Export $export, User $viewer): void
    {
        $export->updateCounters(['download_count' => 1]);
        $export->updateAttributes(['last_download_at' => date('Y-m-d H:i:s')]);
        Audit::record('export', 'downloaded', $export->user ?? ['user', (string)$export->user_id, ''], [
            'export' => (int)$export->id,
            'by' => (int)$viewer->id === (int)$export->user_id ? 'owner' : 'administrator',
        ]);
    }

    /**
     * Deletes the packages past their expiry (the rows stay as the record
     * that the export happened), marks as failed the exports stuck in the
     * queue for more than a day, and removes the files no row points to
     * (a job killed halfway: its package, the part files with the rows of a
     * section, the temporary file of ZipArchive). Returns the files deleted.
     */
    public static function expire(?int $now = null): int
    {
        $now ??= time();
        $deleted = 0;
        $expired = Export::find()
            ->where(['status' => Export::STATUS_READY])
            ->andWhere(['<', 'expires_at', date('Y-m-d H:i:s', $now)]);
        foreach ($expired->each(100) as $export) {
            /** @var Export $export */
            if ($export->file_path !== '' && is_file($export->absolutePath())) {
                @unlink($export->absolutePath());
                $deleted++;
            }
            $export->updateAttributes(['status' => Export::STATUS_EXPIRED, 'file_path' => '', 'file_size' => 0]);
            Audit::record('export', 'expired', $export->user ?? ['user', (string)$export->user_id, ''], ['export' => (int)$export->id]);
        }

        Export::updateAll(
            ['status' => Export::STATUS_FAILED, 'error' => 'Not completed within a day: the queue may not be running.'],
            ['and', ['status' => Export::PENDING], ['<', 'created_at', date('Y-m-d H:i:s', $now - 86400)]],
        );

        $dir = self::module()->storagePath();
        if (is_dir($dir)) {
            $known = array_flip(Export::find()->select('file_path')->where(['<>', 'file_path', ''])->column());
            foreach (glob($dir . '/*') ?: [] as $file) {
                if (is_file($file) && !isset($known[basename($file)]) && filemtime($file) < $now - 86400) {
                    @unlink($file);
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    public static function expiryDays(): int
    {
        $days = (int)self::module()->settings->get('exportExpiryDays', Module::DEFAULT_EXPORT_EXPIRY_DAYS);

        return max(Module::MIN_EXPORT_EXPIRY_DAYS, min(Module::MAX_EXPORT_EXPIRY_DAYS, $days));
    }

    private static function notify(Export $export, User $user): void
    {
        try {
            (new ExportReady())->payload(['exportId' => (int)$export->id])->send($user);
            $by = $export->requestedBy;
            if ($by !== null && (int)$by->id !== (int)$user->id) {
                (new ExportReady())->payload(['exportId' => (int)$export->id, 'forAdmin' => 1, 'user' => (string)$user->displayName])->send($by);
            }
        } catch (Throwable $e) {
            Yii::error('Export ' . $export->id . ': notification failed: ' . $e->getMessage(), 'gdpr-tools');
        }
    }

    private static function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('gdpr-tools');

        return $module;
    }
}
