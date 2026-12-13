<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\export\contributors;

use humhub\modules\gdprTools\export\PackageWriter;
use humhub\modules\gdprTools\services\Audit;
use humhub\modules\user\models\User;
use Yii;
use yii\db\Query;

/**
 * The settings of the account: the preferences of the user (notifications,
 * online status, editor, the settings the modules keep on the profile).
 * They describe the person's choices, so they are personal data too.
 *
 * A setting whose name sounds like a secret (the same patterns as the
 * audit log) is exported masked: a token in a ZIP that travels by mail
 * would be a gift to whoever intercepts it.
 */
class SettingsContributor extends BaseContributor
{
    public function getId(): string
    {
        return 'settings';
    }

    public function getLabel(): string
    {
        return Yii::t('GdprToolsModule.base', 'Settings of the account');
    }

    public function collect(User $user, PackageWriter $writer): void
    {
        $query = (new Query())
            ->select(['module_id', 'name', 'value'])
            ->from('contentcontainer_setting')
            ->where(['contentcontainer_id' => $user->contentcontainer_id])
            ->orderBy(['module_id' => SORT_ASC, 'name' => SORT_ASC]);
        $writer->begin('settings');
        foreach ($query->each(self::BATCH) as $row) {
            $writer->row([
                'module' => $row['module_id'],
                'name' => $row['name'],
                'value' => Audit::isSecret((string)$row['name'], $row['value']) ? '(secret, not exported)' : $row['value'],
            ]);
        }
        $writer->end();
    }
}
