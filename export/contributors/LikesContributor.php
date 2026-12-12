<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\export\contributors;

use humhub\modules\gdprTools\export\PackageWriter;
use humhub\modules\user\models\User;
use Yii;
use yii\db\Query;

/**
 * The likes the user gave: to which content (or comment) and when.
 */
class LikesContributor extends BaseContributor
{
    public function getId(): string
    {
        return 'likes';
    }

    public function getLabel(): string
    {
        return Yii::t('GdprToolsModule.base', 'Likes');
    }

    public function collect(User $user, PackageWriter $writer): void
    {
        $query = (new Query())
            ->select(['content_id', 'content_addon_record_id', 'created_at'])
            ->from('like')
            ->where(['created_by' => $user->id])
            ->orderBy(['id' => SORT_ASC]);
        $writer->begin('likes');
        foreach ($query->each(self::BATCH) as $row) {
            $writer->row($row);
        }
        $writer->end();
    }
}
