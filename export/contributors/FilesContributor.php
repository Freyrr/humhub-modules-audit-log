<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\export\contributors;

use humhub\components\fs\LocalMountConfig;
use humhub\modules\file\models\File;
use humhub\modules\gdprTools\export\PackageWriter;
use humhub\modules\user\models\User;
use Throwable;
use Yii;

/**
 * The files the user uploaded: the list in JSON and the files themselves
 * in files/, named by id so that two uploads with the same name never
 * overwrite each other.
 *
 * Since HumHub 1.19 the store of a file answers with a path relative to
 * its file system, which may not be a local disk. On a local one the ZIP
 * reads the file where it is; from any other it is copied first.
 */
class FilesContributor extends BaseContributor
{
    public function getId(): string
    {
        return 'files';
    }

    public function getLabel(): string
    {
        return Yii::t('GdprToolsModule.base', 'Uploaded files');
    }

    public function collect(User $user, PackageWriter $writer): void
    {
        $missing = 0;
        $mount = Yii::$app->fs->getDataMountConfig();
        $root = $mount instanceof LocalMountConfig ? Yii::getAlias($mount->path) : null;
        $query = File::find()->where(['created_by' => $user->id])->orderBy(['id' => SORT_ASC]);
        $writer->begin('files');
        foreach ($query->each(self::BATCH) as $file) {
            /** @var File $file */
            $path = null;
            try {
                $name = $file->id . '-' . $file->file_name;
                if ($root !== null) {
                    $path = $writer->file($root . '/' . $file->store->get(), $name);
                } elseif ($file->store->has()) {
                    $path = $writer->stream($file->store->getContentStream(), $name);
                }
            } catch (Throwable $e) {
                Yii::warning('Export: file ' . $file->id . ' unreadable: ' . $e->getMessage(), 'gdpr-tools');
            }
            if ($path === null) {
                $missing++;
            }
            $writer->row([
                'id' => (int)$file->id,
                'name' => $file->file_name,
                'title' => $file->title,
                'mime_type' => $file->mime_type,
                'size' => (int)$file->size,
                'created_at' => $file->created_at,
                'attached_to' => self::shortType($file->object_model) . ($file->object_id ? ' #' . (int)$file->object_id : ''),
                'in_package' => $path,
            ]);
        }
        $writer->end();
        if ($missing > 0) {
            $writer->note(Yii::t('GdprToolsModule.base', '{count} files are listed but missing on the disk of the platform.', ['count' => $missing]));
        }
    }
}
