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
 * The account and the profile: what the user registered and filled in,
 * the groups they belong to, the external sign-in services linked.
 *
 * Never the password hash, the auth key or the tokens: they are secrets
 * of the authentication, not information about the person.
 */
class AccountContributor extends BaseContributor
{
    public function getId(): string
    {
        return 'account';
    }

    public function getLabel(): string
    {
        return Yii::t('GdprToolsModule.base', 'Account and profile');
    }

    public function collect(User $user, PackageWriter $writer): void
    {
        $writer->json('account', [
            'id' => (int)$user->id,
            'guid' => $user->guid,
            'username' => $user->username,
            'email' => $user->email,
            'status' => (int)$user->status,
            'visibility' => (int)$user->visibility,
            'language' => $user->language,
            'time_zone' => $user->time_zone,
            'created_at' => $user->created_at,
            'last_login' => $user->last_login,
            'contentcontainer_id' => (int)$user->contentcontainer_id,
        ]);

        $profile = $user->profile === null ? [] : $user->profile->getAttributes();
        unset($profile['user_id']);
        $writer->json('profile', $profile);

        $writer->json('groups', (new Query())
            ->select(['group.name', 'group_user.is_group_manager', 'group_user.created_at'])
            ->from('group_user')
            ->innerJoin('group', 'group.id = group_user.group_id')
            ->where(['group_user.user_id' => $user->id])
            ->all());

        $writer->json('linked_sign_in_services', (new Query())
            ->select(['source'])
            ->from('user_auth')
            ->where(['user_id' => $user->id])
            ->column());
    }
}
