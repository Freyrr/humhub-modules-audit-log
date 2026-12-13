<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\commands\CronController;
use humhub\components\ModuleManager;
use humhub\modules\admin\widgets\AdminMenu;
use humhub\modules\content\models\Content;
use humhub\modules\gdprTools\Events;
use humhub\modules\gdprTools\Module;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\components\User as HumHubWebUser;
use humhub\modules\user\models\User;
use humhub\modules\user\widgets\AccountMenu;
use yii\base\Controller;
use yii\db\ActiveRecord;
use yii\queue\Queue;
use yii\web\User as WebUser;

return [
    'id' => 'gdpr-tools',
    'class' => Module::class,
    'namespace' => 'humhub\modules\gdprTools',
    'events' => [
        [
            'class' => AdminMenu::class,
            'event' => AdminMenu::EVENT_INIT,
            'callback' => [Events::class, 'onAdminMenuInit'],
        ],
        [
            // The users find their export in the menu of their account.
            'class' => AccountMenu::class,
            'event' => AccountMenu::EVENT_INIT,
            'callback' => [Events::class, 'onAccountMenuInit'],
        ],
        [
            // Authentication: sign-ins and sign-outs. Failed attempts have
            // no event in HumHub 1.19 (see docs/DESIGN.md).
            'class' => WebUser::class,
            'event' => WebUser::EVENT_AFTER_LOGIN,
            'callback' => [Events::class, 'onAfterLogin'],
        ],
        [
            'class' => WebUser::class,
            'event' => WebUser::EVENT_AFTER_LOGOUT,
            'callback' => [Events::class, 'onAfterLogout'],
        ],
        [
            // An administrator impersonating a user: no sign-in happens, the
            // session changes identity.
            'class' => HumHubWebUser::class,
            'event' => HumHubWebUser::EVENT_BEFORE_SWITCH_IDENTITY,
            'callback' => [Events::class, 'onIdentitySwitch'],
        ],
        [
            // Users: created, status changed, deleted (soft and hard).
            'class' => User::class,
            'event' => ActiveRecord::EVENT_AFTER_INSERT,
            'callback' => [Events::class, 'onUserInsert'],
        ],
        [
            'class' => User::class,
            'event' => ActiveRecord::EVENT_AFTER_UPDATE,
            'callback' => [Events::class, 'onUserUpdate'],
        ],
        [
            'class' => User::class,
            'event' => ActiveRecord::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onUserDelete'],
        ],
        [
            // User::softDelete() writes the status with updateAttributes(),
            // which triggers no update event: the soft deletion has its own.
            'class' => User::class,
            'event' => User::EVENT_BEFORE_SOFT_DELETE,
            'callback' => [Events::class, 'onUserSoftDelete'],
        ],
        [
            // The deletion of a user runs in a queue job, without the
            // administrator: the push, in the request of the administrator,
            // is where the hand behind it is known.
            'class' => Queue::class,
            'event' => Queue::EVENT_AFTER_PUSH,
            'callback' => [Events::class, 'onQueuePush'],
        ],
        [
            'class' => Queue::class,
            'event' => Queue::EVENT_BEFORE_EXEC,
            'callback' => [Events::class, 'onQueueBeforeExec'],
        ],
        [
            'class' => Queue::class,
            'event' => Queue::EVENT_AFTER_EXEC,
            'callback' => [Events::class, 'onQueueAfterExec'],
        ],
        [
            'class' => Queue::class,
            'event' => Queue::EVENT_AFTER_ERROR,
            'callback' => [Events::class, 'onQueueAfterExec'],
        ],
        [
            // Content: soft-deleted and restored (state changes), erased
            // for good (hard delete).
            'class' => Content::class,
            'event' => Content::EVENT_STATE_CHANGED,
            'callback' => [Events::class, 'onContentStateChanged'],
        ],
        [
            'class' => Content::class,
            'event' => Content::EVENT_BEFORE_HARD_DELETE,
            'callback' => [Events::class, 'onContentHardDelete'],
        ],
        [
            // Spaces and memberships.
            'class' => Space::class,
            'event' => ActiveRecord::EVENT_AFTER_INSERT,
            'callback' => [Events::class, 'onSpaceInsert'],
        ],
        [
            'class' => Space::class,
            'event' => ActiveRecord::EVENT_AFTER_UPDATE,
            'callback' => [Events::class, 'onSpaceUpdate'],
        ],
        [
            'class' => Space::class,
            'event' => ActiveRecord::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onSpaceDelete'],
        ],
        [
            'class' => Membership::class,
            'event' => ActiveRecord::EVENT_AFTER_INSERT,
            'callback' => [Events::class, 'onMembershipInsert'],
        ],
        [
            'class' => Membership::class,
            'event' => ActiveRecord::EVENT_AFTER_UPDATE,
            'callback' => [Events::class, 'onMembershipUpdate'],
        ],
        [
            'class' => Membership::class,
            'event' => ActiveRecord::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onMembershipDelete'],
        ],
        [
            // Settings: recorded only in web requests, where a change is
            // almost always the hand of an administrator; the state the
            // modules write to themselves goes through the cron and the
            // queue and stays out (see docs/DESIGN.md).
            'class' => \humhub\models\Setting::class,
            'event' => ActiveRecord::EVENT_AFTER_INSERT,
            'callback' => [Events::class, 'onSettingWrite'],
        ],
        [
            'class' => \humhub\models\Setting::class,
            'event' => ActiveRecord::EVENT_AFTER_UPDATE,
            'callback' => [Events::class, 'onSettingWrite'],
        ],
        [
            'class' => \humhub\models\Setting::class,
            'event' => ActiveRecord::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onSettingDelete'],
        ],
        [
            // The settings of the spaces and of the users live in another
            // table, with the same lifecycle.
            'class' => \humhub\modules\content\models\ContentContainerSetting::class,
            'event' => ActiveRecord::EVENT_AFTER_INSERT,
            'callback' => [Events::class, 'onSettingWrite'],
        ],
        [
            'class' => \humhub\modules\content\models\ContentContainerSetting::class,
            'event' => ActiveRecord::EVENT_AFTER_UPDATE,
            'callback' => [Events::class, 'onSettingWrite'],
        ],
        [
            'class' => \humhub\modules\content\models\ContentContainerSetting::class,
            'event' => ActiveRecord::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onSettingDelete'],
        ],
        [
            // Modules enabled and disabled.
            'class' => ModuleManager::class,
            'event' => ModuleManager::EVENT_AFTER_MODULE_ENABLE,
            'callback' => [Events::class, 'onModuleEnable'],
        ],
        [
            'class' => ModuleManager::class,
            'event' => ModuleManager::EVENT_AFTER_MODULE_DISABLE,
            'callback' => [Events::class, 'onModuleDisable'],
        ],
        [
            // Daily run (triggered by "cron/run" once a day): the audit log and the expired exports are
            // purged once a day.
            'class' => CronController::class,
            'event' => CronController::EVENT_ON_DAILY_RUN,
            'callback' => [Events::class, 'onCronDailyRun'],
        ],
    ],
    'consoleControllerMap' => [
        'gdpr-tools' => 'humhub\modules\gdprTools\commands\GdprController',
    ],
];
