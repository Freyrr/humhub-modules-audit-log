<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\models;

use humhub\components\ActiveRecord;
use humhub\modules\gdprTools\Module;
use humhub\modules\user\models\User;
use Yii;
use yii\db\ActiveQuery;

/**
 * One export of the personal data of a user.
 *
 * The row outlives its file: the package is deleted when it expires (it is
 * a copy of personal data), the row stays as the record that the export
 * happened, until the user is deleted.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $requested_by_user_id
 * @property string $created_at
 * @property int $status
 * @property string|null $ready_at
 * @property string|null $expires_at
 * @property string $file_path
 * @property int $file_size
 * @property string $error
 * @property int $download_count
 * @property string|null $last_download_at
 *
 * @property-read User|null $user
 * @property-read User|null $requestedBy
 */
class Export extends ActiveRecord
{
    public const STATUS_QUEUED = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_READY = 2;
    public const STATUS_FAILED = 3;
    public const STATUS_EXPIRED = 4;

    /** The states of an export still on its way. */
    public const PENDING = [self::STATUS_QUEUED, self::STATUS_RUNNING];

    public static function tableName()
    {
        return 'gdpr_tools_export';
    }

    public function getUser(): ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'user_id']);
    }

    public function getRequestedBy(): ActiveQuery
    {
        return $this->hasOne(User::class, ['id' => 'requested_by_user_id']);
    }

    public function isDownloadable(?int $now = null): bool
    {
        return (int)$this->status === self::STATUS_READY
            && $this->expires_at !== null
            && strtotime($this->expires_at) > ($now ?? time())
            && $this->file_path !== ''
            && is_file($this->absolutePath());
    }

    /**
     * The package on disk. The column holds a path relative to the storage
     * of the module, never an absolute one: a moved installation keeps
     * working, and a crafted row cannot point outside the storage.
     */
    public function absolutePath(): string
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('gdpr-tools');

        return $module->storagePath() . '/' . basename($this->file_path);
    }

    public static function statusLabel(int $status): string
    {
        return match ($status) {
            self::STATUS_QUEUED => Yii::t('GdprToolsModule.base', 'Queued'),
            self::STATUS_RUNNING => Yii::t('GdprToolsModule.base', 'In preparation'),
            self::STATUS_READY => Yii::t('GdprToolsModule.base', 'Ready'),
            self::STATUS_FAILED => Yii::t('GdprToolsModule.base', 'Failed'),
            default => Yii::t('GdprToolsModule.base', 'Expired'),
        };
    }
}
