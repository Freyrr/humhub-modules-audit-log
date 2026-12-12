<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\export\contributors;

use humhub\modules\gdprTools\export\PackageWriter;
use humhub\modules\space\models\Membership;
use humhub\modules\user\models\User;
use Yii;
use yii\db\Query;

/**
 * Where the user is and whom they follow: the memberships of the spaces,
 * the follows (of users, spaces and contents), the friendships.
 */
class RelationsContributor extends BaseContributor
{
    public function getId(): string
    {
        return 'relations';
    }

    public function getLabel(): string
    {
        return Yii::t('GdprToolsModule.base', 'Spaces, follows and friends');
    }

    public function collect(User $user, PackageWriter $writer): void
    {
        $query = (new Query())
            ->select(['space.name', 'space_membership.status', 'space_membership.group_id', 'space_membership.created_at', 'space_membership.last_visit'])
            ->from('space_membership')
            ->innerJoin('space', 'space.id = space_membership.space_id')
            ->where(['space_membership.user_id' => $user->id])
            ->orderBy(['space_membership.created_at' => SORT_ASC]);
        $writer->begin('space_memberships');
        foreach ($query->each(self::BATCH) as $row) {
            $row['status'] = match ((int)$row['status']) {
                Membership::STATUS_INVITED => 'invited',
                Membership::STATUS_APPLICANT => 'applicant',
                default => 'member',
            };
            $row['role'] = $row['group_id'];
            unset($row['group_id']);
            $writer->row($row);
        }
        $writer->end();

        $query = (new Query())
            ->select(['object_model', 'object_id', 'send_notifications'])
            ->from('user_follow')
            ->where(['user_id' => $user->id]);
        $writer->begin('follows');
        foreach ($query->each(self::BATCH) as $row) {
            $writer->row([
                'type' => self::shortType($row['object_model']),
                'id' => (int)$row['object_id'],
                'notifications' => (bool)$row['send_notifications'],
            ]);
        }
        $writer->end();

        $writer->begin('friendships');
        if (self::tableExists('user_friendship')) {
            $query = (new Query())
                ->select(['friend_user_id', 'created_at'])
                ->from('user_friendship')
                ->where(['user_id' => $user->id]);
            // The names of a whole batch in one query.
            foreach ($query->batch(self::BATCH) as $batch) {
                $names = self::userNames(array_column($batch, 'friend_user_id'));
                foreach ($batch as $row) {
                    $writer->row(['friend' => $names[(int)$row['friend_user_id']], 'since' => $row['created_at']]);
                }
            }
        }
        $writer->end();
    }
}
