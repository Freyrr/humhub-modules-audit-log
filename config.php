<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\commands\CronController;
use humhub\components\ModuleManager;
use humhub\modules\admin\widgets\AdminMenu;
use humhub\modules\content\models\Content;
use humhub\modules\content\models\ContentContainerDefaultPermission;
use humhub\modules\content\models\ContentContainerPermission;
use humhub\modules\auditLog\Events;
use humhub\modules\auditLog\Module;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\components\User as HumHubWebUser;
use humhub\modules\user\models\forms\Login;
use humhub\modules\user\models\Group;
use humhub\modules\user\models\GroupPermission;
use humhub\modules\user\models\GroupUser;
use humhub\modules\user\models\Password;
use humhub\modules\user\models\User;
use yii\base\Controller;
use yii\db\ActiveRecord;
use yii\queue\Queue;
use yii\web\User as WebUser;

return [
    'id' => 'audit-log',
    'class' => Module::class,
    'namespace' => 'humhub\modules\auditLog',
    'events' => [
        [
            'class' => AdminMenu::class,
            'event' => AdminMenu::EVENT_INIT,
            'callback' => [Events::class, 'onAdminMenuInit'],
        ],
        [
            // Authentication: sign-ins and sign-outs.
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
            // Failed sign-ins: Login::afterValidate() returns early when an
            // auth client accepts the credentials, and calls
            // parent::afterValidate() — which triggers this event — only
            // after adding the error "User or Password incorrect". So the
            // event is the failure. The REST API validates the same form.
            'class' => Login::class,
            'event' => \yii\base\Model::EVENT_AFTER_VALIDATE,
            'callback' => [Events::class, 'onLoginValidated'],
        ],
        [
            // Before the check: whether HumHub will refuse it unchecked,
            // during the delay that follows some failures.
            'class' => Login::class,
            'event' => \yii\base\Model::EVENT_BEFORE_VALIDATE,
            'callback' => [Events::class, 'onLoginValidating'],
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
            // Groups of users: members added, removed, made managers. The
            // administrators group makes the system administrators.
            'class' => GroupUser::class,
            'event' => ActiveRecord::EVENT_AFTER_INSERT,
            'callback' => [Events::class, 'onGroupUserInsert'],
        ],
        [
            'class' => GroupUser::class,
            'event' => ActiveRecord::EVENT_AFTER_UPDATE,
            'callback' => [Events::class, 'onGroupUserUpdate'],
        ],
        [
            'class' => GroupUser::class,
            'event' => ActiveRecord::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onGroupUserDelete'],
        ],
        [
            'class' => Group::class,
            'event' => ActiveRecord::EVENT_AFTER_INSERT,
            'callback' => [Events::class, 'onGroupInsert'],
        ],
        [
            'class' => Group::class,
            'event' => ActiveRecord::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onGroupDelete'],
        ],
        [
            // Permissions: of the groups of users, of the roles in a space
            // and the defaults of all the spaces and profiles. The core
            // stores no row for the default state: insert and delete are
            // changes too (PermissionManager::setGroupState()).
            'class' => GroupPermission::class,
            'event' => ActiveRecord::EVENT_AFTER_INSERT,
            'callback' => [Events::class, 'onPermissionInsert'],
        ],
        [
            'class' => GroupPermission::class,
            'event' => ActiveRecord::EVENT_AFTER_UPDATE,
            'callback' => [Events::class, 'onPermissionUpdate'],
        ],
        [
            'class' => GroupPermission::class,
            'event' => ActiveRecord::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onPermissionDelete'],
        ],
        [
            'class' => ContentContainerPermission::class,
            'event' => ActiveRecord::EVENT_AFTER_INSERT,
            'callback' => [Events::class, 'onPermissionInsert'],
        ],
        [
            'class' => ContentContainerPermission::class,
            'event' => ActiveRecord::EVENT_AFTER_UPDATE,
            'callback' => [Events::class, 'onPermissionUpdate'],
        ],
        [
            'class' => ContentContainerPermission::class,
            'event' => ActiveRecord::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onPermissionDelete'],
        ],
        [
            'class' => ContentContainerDefaultPermission::class,
            'event' => ActiveRecord::EVENT_AFTER_INSERT,
            'callback' => [Events::class, 'onPermissionInsert'],
        ],
        [
            'class' => ContentContainerDefaultPermission::class,
            'event' => ActiveRecord::EVENT_AFTER_UPDATE,
            'callback' => [Events::class, 'onPermissionUpdate'],
        ],
        [
            'class' => ContentContainerDefaultPermission::class,
            'event' => ActiveRecord::EVENT_AFTER_DELETE,
            'callback' => [Events::class, 'onPermissionDelete'],
        ],
        [
            // Passwords: one new row per change, never updated.
            'class' => Password::class,
            'event' => ActiveRecord::EVENT_AFTER_INSERT,
            'callback' => [Events::class, 'onPasswordInsert'],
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
            // Daily run (triggered by "cron/run" once a day): the audit log
            // older than its retention is purged.
            'class' => CronController::class,
            'event' => CronController::EVENT_ON_DAILY_RUN,
            'callback' => [Events::class, 'onCronDailyRun'],
        ],
    ],
    'consoleControllerMap' => [
        'audit-log' => 'humhub\modules\auditLog\commands\AuditLogController',
    ],
];
