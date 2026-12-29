<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\auditLog;

use humhub\helpers\ControllerHelper;
use humhub\modules\admin\widgets\AdminMenu;
use humhub\modules\content\events\ContentStateEvent;
use humhub\modules\auditLog\services\Audit;
use humhub\modules\auditLog\services\Purge;
use humhub\modules\ui\menu\MenuLink;
use Yii;
use yii\base\Event;
use yii\db\AfterSaveEvent;
use yii\queue\PushEvent;
use yii\web\UserEvent;

/**
 * Wires the audit log to the lifecycle of HumHub and adds the entries to
 * the menus. Every handler only translates the event into facts and hands
 * them to services\Audit, which decides what is worth a row.
 *
 * Nothing here may ever break the action it listens to — and that law is
 * enforced structurally, not by discipline: yii\base\Component::trigger()
 * calls the handlers with no try/catch (verified in the vendor code), so
 * an error escaping a handler would propagate into the very action being
 * audited — a sign-in, a deletion, the saving of a setting. Every handler
 * body runs inside guard(), which swallows errors into the Yii log. A
 * failing audit log must not take the community down with it.
 */
class Events
{
    /**
     * Runs one handler body with the guarantee that nothing propagates.
     */
    private static function guard(callable $body): void
    {
        try {
            $body();
        } catch (\Throwable $e) {
            Yii::error('Audit handler failed: ' . $e->getMessage(), 'audit-log');
        }
    }

    public static function onAdminMenuInit(Event $event): void
    {
        self::guard(function () use ($event) {
            // System administrators only, like the pages (AdminController).
            $menu = $event->sender;
            if (!$menu instanceof AdminMenu || Yii::$app->user->isGuest || !Yii::$app->user->isAdmin()) {
                return;
            }
            $menu->addEntry(new MenuLink([
                'id' => 'audit-log',
                'label' => Yii::t('AuditLogModule.base', 'Audit Log'),
                'url' => ['/audit-log/admin/index'],
                'icon' => 'history',
                'sortOrder' => 970,
                'isActive' => ControllerHelper::isActivePath('audit-log', 'admin'),
            ]));
        });
    }

    /**
     * yii\web\User::afterLogin() triggers a yii\web\UserEvent (not the
     * UserEvent of the user module): the user is in $event->identity, the
     * component that signed them in is the sender — a component without a
     * session is the REST API authenticating one request (Audit::
     * signedInOrOut()). A wrong type hint here would be a TypeError on
     * every sign-in.
     */
    public static function onAfterLogin(UserEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::signedInOrOut('login', $event->sender, $event->identity, (bool)$event->cookieBased);
        });
    }

    public static function onAfterLogout(UserEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::signedInOrOut('logout', $event->sender, $event->identity);
        });
    }

    public static function onLoginValidating(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::signInChecking($event->sender);
        });
    }

    /**
     * Triggered by the login form only when the check failed (see
     * config.php).
     */
    public static function onLoginValidated(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::signInFailed($event->sender);
        });
    }

    /**
     * The UserEvent of the user module here, with the new identity in
     * $event->user (null at the sign-out).
     */
    public static function onIdentitySwitch(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::identitySwitched($event->sender, $event->user ?? null);
        });
    }

    public static function onUserInsert(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::userCreated($event->sender);
        });
    }

    public static function onUserUpdate(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::userUpdated($event->sender, (array)$event->changedAttributes);
        });
    }

    public static function onUserSoftDelete(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::userSoftDeleted($event->sender);
        });
    }

    /**
     * Every push to the queue passes here; only the deletions of users
     * are kept (Audit::jobPushed()), to record who asked for them.
     */
    public static function onQueuePush(Event $event): void
    {
        self::guard(function () use ($event) {
            if ($event instanceof PushEvent) {
                Audit::jobPushed($event->job);
            }
        });
    }

    /**
     * The actions of a queue job have no hand behind them: the actor is
     * unknown and the source is the queue, even when the instant driver
     * runs the job inside a web request.
     */
    public static function onQueueBeforeExec(Event $event): void
    {
        Audit::setInJob(true);
    }

    public static function onQueueAfterExec(Event $event): void
    {
        Audit::setInJob(false);
    }

    public static function onUserDelete(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::userDeleted($event->sender);
        });
    }

    public static function onContentStateChanged(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::contentStateChanged($event->sender, $event instanceof ContentStateEvent ? $event->previousState : null);
        });
    }

    public static function onContentHardDelete(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::contentHardDeleted($event->sender);
        });
    }

    public static function onSpaceInsert(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::spaceCreated($event->sender);
        });
    }

    public static function onSpaceUpdate(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::spaceUpdated($event->sender, (array)$event->changedAttributes);
        });
    }

    public static function onSpaceDelete(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::spaceDeleted($event->sender);
        });
    }

    public static function onMembershipInsert(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::membershipAdded($event->sender);
        });
    }

    public static function onMembershipUpdate(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::membershipUpdated($event->sender, (array)$event->changedAttributes);
        });
    }

    public static function onMembershipDelete(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::membershipRemoved($event->sender);
        });
    }

    public static function onGroupUserInsert(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::groupMemberAdded($event->sender);
        });
    }

    public static function onGroupUserUpdate(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::groupMemberUpdated($event->sender, (array)$event->changedAttributes);
        });
    }

    public static function onGroupUserDelete(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::groupMemberRemoved($event->sender);
        });
    }

    public static function onGroupInsert(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::groupChanged('created', $event->sender);
        });
    }

    public static function onGroupDelete(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::groupChanged('deleted', $event->sender);
        });
    }

    public static function onPermissionInsert(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::permissionWritten($event->sender, null);
        });
    }

    public static function onPermissionUpdate(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::permissionWritten($event->sender, (array)$event->changedAttributes);
        });
    }

    public static function onPermissionDelete(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::permissionWritten($event->sender, false);
        });
    }

    public static function onPasswordInsert(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            Audit::passwordChanged($event->sender);
        });
    }

    public static function onSettingWrite(AfterSaveEvent $event): void
    {
        self::guard(function () use ($event) {
            // Only in web requests: the state the modules write to themselves
            // goes through the cron and the queue and must stay out of the
            // trail, or the trail drowns in noise (docs/DESIGN.md).
            if (Audit::isAdministrativeContext()) {
                Audit::settingWritten($event->sender, (array)$event->changedAttributes, $event->name === \yii\db\ActiveRecord::EVENT_AFTER_INSERT);
            }
        });
    }

    public static function onSettingDelete(Event $event): void
    {
        self::guard(function () use ($event) {
            if (Audit::isAdministrativeContext()) {
                Audit::settingDeleted($event->sender);
            }
        });
    }

    public static function onModuleEnable(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::moduleChanged('enabled', $event);
        });
    }

    public static function onModuleDisable(Event $event): void
    {
        self::guard(function () use ($event) {
            Audit::moduleChanged('disabled', $event);
        });
    }

    public static function onCronDailyRun(Event $event): void
    {
        self::guard(function () use ($event) {
            Purge::run();
        });
    }
}
