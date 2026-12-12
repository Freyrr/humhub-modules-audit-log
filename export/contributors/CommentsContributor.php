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
 * The comments the user wrote, with the content they belong to (by id: the
 * content of somebody else is not the user's data).
 */
class CommentsContributor extends BaseContributor
{
    public function getId(): string
    {
        return 'comments';
    }

    public function getLabel(): string
    {
        return Yii::t('GdprToolsModule.base', 'Comments');
    }

    public function collect(User $user, PackageWriter $writer): void
    {
        $query = (new Query())
            ->select(['id', 'content_id', 'parent_comment_id', 'message', 'created_at', 'updated_at'])
            ->from('comment')
            ->where(['created_by' => $user->id])
            ->orderBy(['id' => SORT_ASC]);
        $writer->begin('comments');
        foreach ($query->each(self::BATCH) as $row) {
            $writer->row($row);
        }
        $writer->end();
    }
}
