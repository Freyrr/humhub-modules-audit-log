<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace auditLog\unit;

use auditLog\AuditLogTestCase;
use humhub\commands\CronController;
use humhub\components\ModuleEvent;
use humhub\components\ModuleManager;
use humhub\modules\auditLog\models\AuditFilter;
use humhub\modules\auditLog\services\Audit;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use ReflectionClass;
use Yii;

/**
 * What the module takes for granted in the core of HumHub, checked on the
 * version the suite runs on: the regression test of a new HumHub release
 * (tests/bin/run-humhub-matrix.sh runs the suites on every version).
 *
 * The module reads core tables, calls core methods and listens to core
 * events. A release that renames a column fails a query; one that drops a
 * constant fails at the loading of config.php; one that stops triggering
 * an event fails nowhere — the audit log just goes quiet, the worst failure
 * a trail can have. So every capture point of config.php is exercised here
 * through the API of the core, as an administrator would use it, and must
 * leave its row. AuditTest covers the others in depth (status, soft
 * deletion, deletion request, content state, settings, impersonation,
 * deleted spaces), ReviewTest the groups, the permissions and the
 * passwords, SignInTest the failed sign-ins; together they cover every
 * event of config.php.
 */
class CoreContractTest extends AuditLogTestCase
{
    /**
     * The tables and columns of the core the module reads, with the
     * queries of services/Audit, models/AuditFilter and the foreign key of
     * the migration. Read from the database, never from the schema cache.
     */
    private const CORE_COLUMNS = [
        'user' => ['id', 'username', 'email', 'status', 'visibility'],
        'profile' => ['user_id', 'firstname', 'lastname'],
        'content' => ['id', 'object_model', 'object_id', 'state', 'contentcontainer_id', 'created_by'],
        'contentcontainer' => ['id', 'class', 'pk'],
        'space' => ['id', 'contentcontainer_id', 'name', 'status', 'visibility', 'join_policy'],
        'space_membership' => ['space_id', 'user_id', 'status', 'group_id'],
        'setting' => ['name', 'value', 'module_id'],
        'contentcontainer_setting' => ['module_id', 'contentcontainer_id', 'name', 'value'],
        'group' => ['id', 'name', 'is_admin_group'],
        'group_user' => ['user_id', 'group_id', 'is_group_manager'],
        'group_permission' => ['permission_id', 'group_id', 'module_id', 'state'],
        'contentcontainer_permission' => ['permission_id', 'contentcontainer_id', 'group_id', 'module_id', 'state'],
        'contentcontainer_default_permission' => ['permission_id', 'contentcontainer_class', 'group_id', 'module_id', 'state'],
        'user_password' => ['id', 'user_id'],
        // Audit::isInstalled() reads the migration of the module there.
        'migration' => ['version'],
    ];

    /**
     * The classes, constants and methods of the core the module uses, by
     * name: a release that renames one makes the module fail on a page, in
     * a handler (caught, the row is lost) or at its loading.
     */
    private const CORE_API = [
        \humhub\modules\user\models\User::class => [
            'constants' => ['STATUS_ENABLED', 'STATUS_NEED_APPROVAL', 'STATUS_DEACTIVATED', 'STATUS_SOFT_DELETED', 'EVENT_BEFORE_SOFT_DELETE'],
            'methods' => ['softDelete', 'getSettings'],
        ],
        \humhub\modules\user\components\User::class => [
            'constants' => ['EVENT_BEFORE_SWITCH_IDENTITY'],
            'methods' => ['getImpersonation', 'isAdmin'],
        ],
        \humhub\modules\user\components\Impersonation::class => [
            'methods' => ['isActive', 'getImpersonator', 'start', 'stop'],
        ],
        \humhub\modules\user\jobs\SoftDeleteUser::class => ['properties' => ['user_id']],
        \humhub\modules\user\jobs\DeleteUser::class => ['properties' => ['user_id']],
        \humhub\modules\content\models\Content::class => [
            'constants' => ['STATE_DELETED', 'EVENT_STATE_CHANGED', 'EVENT_BEFORE_HARD_DELETE'],
            'methods' => ['getStateService', 'hardDelete'],
        ],
        \humhub\modules\content\events\ContentStateEvent::class => ['properties' => ['previousState']],
        \humhub\modules\content\models\ContentContainer::class => [],
        \humhub\modules\content\models\ContentContainerSetting::class => [],
        \humhub\models\Setting::class => [],
        \humhub\modules\space\models\Space::class => [
            'constants' => ['STATUS_ENABLED', 'STATUS_ARCHIVED', 'USERGROUP_MEMBER', 'USERGROUP_MODERATOR'],
            'methods' => ['archive', 'unarchive'],
            // Added by the behavior SpaceModelMembership: seen only on an
            // object, not on the class.
            'componentMethods' => ['addMember'],
        ],
        \humhub\modules\space\models\Membership::class => [
            'constants' => ['STATUS_MEMBER', 'STATUS_INVITED', 'STATUS_APPLICANT'],
            'methods' => ['updateLastVisit'],
        ],
        \humhub\modules\user\models\Group::class => ['methods' => ['addUser', 'removeUser']],
        \humhub\modules\user\models\GroupUser::class => [],
        \humhub\modules\user\models\GroupPermission::class => [],
        \humhub\modules\content\models\ContentContainerPermission::class => [],
        \humhub\modules\content\models\ContentContainerDefaultPermission::class => [],
        \humhub\libs\BasePermission::class => ['constants' => ['STATE_DEFAULT', 'STATE_ALLOW', 'STATE_DENY']],
        \humhub\modules\user\components\PermissionManager::class => ['methods' => ['setGroupState']],
        \humhub\modules\user\models\Password::class => ['methods' => ['setPassword']],
        // The failed sign-ins: the event of afterValidate() is the failure
        // (SignInTest checks that a success does not trigger it).
        \humhub\modules\user\models\forms\Login::class => ['methods' => ['afterValidate'], 'properties' => ['username']],
        // The delay after failed sign-ins (SignInTest): the setting
        // nextLoginPossibleTime it reads, the longest delay it groups by.
        \humhub\modules\user\authclient\BaseFormClient::class => ['methods' => ['isDelayedLoginAction', 'getDelayedLoginTime', 'delayLoginAfterFailedAttempt']],
        \humhub\modules\user\Module::class => ['properties' => ['failedLoginDelayTimes']],
        \yii\web\Response::class => ['methods' => ['send']],
        ModuleManager::class => ['constants' => ['EVENT_AFTER_MODULE_ENABLE', 'EVENT_AFTER_MODULE_DISABLE']],
        ModuleEvent::class => ['properties' => ['moduleId', 'module']],
        CronController::class => ['constants' => ['EVENT_ON_DAILY_RUN']],
        \humhub\modules\admin\widgets\AdminMenu::class => [],
        \humhub\modules\admin\components\Controller::class => [],
        \humhub\components\access\ControllerAccess::class => ['constants' => ['RULE_ADMIN_ONLY']],
        \humhub\helpers\ControllerHelper::class => ['methods' => ['isActivePath']],
        \humhub\modules\ui\menu\MenuLink::class => [],
        \humhub\widgets\form\ActiveForm::class => [],
        \humhub\helpers\Html::class => ['methods' => ['saveButton']],
        \humhub\components\View::class => ['methods' => ['saved', 'success', 'error']],
        \humhub\components\Migration::class => ['methods' => ['safeCreateTable', 'safeCreateIndex', 'safeAddForeignKey', 'safeDropTable']],
    ];

    public function testTheCoreTablesHaveTheColumnsTheModuleReads(): void
    {
        $schema = Yii::$app->db->schema;
        foreach (self::CORE_COLUMNS as $table => $columns) {
            $found = $schema->getTableSchema('{{%' . $table . '}}', true);
            $this->assertNotNull($found, "The core table $table is gone.");
            foreach ($columns as $column) {
                $this->assertArrayHasKey($column, $found->columns, "The core column $table.$column is gone.");
            }
        }
        // The foreign key of the actor: user.id must keep the type of
        // audit_log_event.actor_user_id, or MySQL refuses the key.
        $this->assertSame(
            $schema->getTableSchema('{{%audit_log_event}}', true)->columns['actor_user_id']->dbType,
            $schema->getTableSchema('{{%user}}', true)->columns['id']->dbType,
        );
    }

    public function testTheCoreApiTheModuleUsesExists(): void
    {
        foreach (self::CORE_API as $class => $uses) {
            $this->assertTrue(class_exists($class), "The core class $class is gone.");
            $reflection = new ReflectionClass($class);
            foreach ($uses['constants'] ?? [] as $constant) {
                $this->assertTrue($reflection->hasConstant($constant), "$class::$constant is gone.");
            }
            foreach ($uses['methods'] ?? [] as $method) {
                $this->assertTrue($reflection->hasMethod($method), "$class::$method() is gone.");
            }
            foreach ($uses['componentMethods'] ?? [] as $method) {
                $this->assertTrue((new $class())->hasMethod($method), "$class::$method() is gone.");
            }
            foreach ($uses['properties'] ?? [] as $property) {
                $this->assertTrue($reflection->hasProperty($property), "$class::\$$property is gone.");
            }
        }
    }

    public function testSignInAndSignOutAreRecorded(): void
    {
        Yii::$app->user->logout();
        $user = User::findOne(['username' => 'User2']);
        $this->assertTrue(Yii::$app->user->login($user));
        $this->assertCount(1, $this->rows('auth', 'login'));
        $this->assertSame((string)$user->id, $this->rows('auth', 'login')[0]->subject_id);

        Yii::$app->user->logout();
        $this->assertCount(1, $this->rows('auth', 'logout'));
        // The one who signed out is the actor (review of 1.0.4), though the
        // identity is gone when the row is written.
        $out = $this->rows('auth', 'logout')[0];
        $this->assertSame((int)$user->id, (int)$out->actor_user_id);
        $this->assertStringContainsString('User2', $out->actor_label);
        $this->assertSame((string)$user->id, $out->subject_id);
    }

    public function testAUserCreatedAndDeletedForGoodIsRecorded(): void
    {
        $this->becomeUser('Admin');
        $user = new User(['username' => 'contract.user', 'email' => 'contract.user@example.com', 'status' => User::STATUS_ENABLED]);
        $user->scenario = 'editAdmin';
        $this->assertTrue($user->save(false));
        $this->assertCount(1, $this->rows('user', 'created'));

        $id = (string)$user->id;
        $this->assertNotFalse($user->delete());
        $deleted = $this->rows('user', 'deleted')[0] ?? null;
        $this->assertNotNull($deleted);
        $this->assertSame($id, $deleted->subject_id);
    }

    public function testTheLifeOfASpaceIsRecorded(): void
    {
        $this->becomeUser('Admin');
        $space = new Space(['name' => 'Contract space', 'visibility' => Space::VISIBILITY_ALL, 'join_policy' => Space::JOIN_POLICY_FREE]);
        $this->assertTrue($space->save());
        $this->assertCount(1, $this->rows('space', 'created'));

        $space->name = 'Contract space renamed';
        $this->assertTrue($space->save());
        $renamed = $this->rows('space', 'updated')[0] ?? null;
        $this->assertNotNull($renamed);
        $this->assertSame(['from' => 'Contract space', 'to' => 'Contract space renamed'], $renamed->getDetailsArray()['name']);

        $space->archive();
        $this->assertCount(1, $this->rows('space', 'archived'));
        $space->unarchive();
        $this->assertCount(1, $this->rows('space', 'unarchived'));
    }

    public function testMembershipsGivenAndChangedAreRecorded(): void
    {
        $this->becomeUser('Admin');
        $user = User::findOne(['username' => 'User3']);
        $space = Space::find()->where(['not in', 'id', Membership::find()->select('space_id')->where(['user_id' => $user->id])])->one();
        $this->assertNotNull($space, 'The fixtures have a space without User3.');

        $this->assertTrue($space->addMember($user->id));
        $added = $this->rows('membership', 'added')[0] ?? null;
        $this->assertNotNull($added);
        $this->assertSame((string)$space->id, $added->subject_id);

        $membership = Membership::findOne(['space_id' => $space->id, 'user_id' => $user->id]);
        $membership->group_id = Space::USERGROUP_MODERATOR;
        $this->assertTrue($membership->save());
        $changed = $this->rows('membership', 'role_changed')[0] ?? null;
        $this->assertNotNull($changed);
        $this->assertSame(Space::USERGROUP_MODERATOR, $changed->getDetailsArray()['role']['to']);
    }

    public function testAContentDeletedForGoodIsRecordedWithoutItsText(): void
    {
        $this->becomeUser('Admin');
        $post = new Post(Space::findOne(['id' => 1]), ['message' => 'text that must stay out of the log']);
        $this->assertTrue($post->save());
        $this->assertTrue($post->content->hardDelete());

        $row = $this->rows('content', 'deleted')[0] ?? null;
        $this->assertNotNull($row);
        $this->assertStringStartsWith('post #', $row->subject_label);
        $this->assertStringNotContainsString('must stay out', (string)$row->details . $row->subject_label);
    }

    /**
     * The test image has no module that can be enabled for real: the core
     * modules cannot, and this one skips its own enabling. The event is
     * triggered as ModuleService::enable() and disable() trigger it, with
     * the module object, so that the shape of ModuleEvent is what is
     * checked.
     */
    public function testModulesEnabledAndDisabledAreRecorded(): void
    {
        $this->becomeUser('Admin');
        $module = Yii::$app->getModule('post');
        Yii::$app->moduleManager->trigger(ModuleManager::EVENT_AFTER_MODULE_ENABLE, new ModuleEvent(['module' => $module]));
        Yii::$app->moduleManager->trigger(ModuleManager::EVENT_AFTER_MODULE_DISABLE, new ModuleEvent(['module' => $module]));

        $this->assertSame('post', $this->rows('module', 'enabled')[0]->subject_id ?? null);
        $this->assertSame('post', $this->rows('module', 'disabled')[0]->subject_id ?? null);
    }

    /**
     * Triggered by a controller of the cron, as "cron/run" does: the other
     * handlers of the core write to its output.
     */
    public function testTheDailyCronPurgesTheLog(): void
    {
        $this->assertSame(0, (int)$this->module()->settings->get('lastPurgeAt', 0));
        (new CronController('cron', Yii::$app))->trigger(CronController::EVENT_ON_DAILY_RUN);
        $this->assertGreaterThan(0, (int)$this->module()->settings->get('lastPurgeAt', 0));
    }

    /**
     * Every query of the page and of the CSV, with every filter at once,
     * runs on this database: the SQL the query builder writes for this
     * version of the core and of the engine is accepted.
     */
    public function testEveryQueryOfTheLogRuns(): void
    {
        $this->becomeUser('Admin');
        Audit::record('auth', 'login', User::findOne(['username' => 'Admin']));
        $filter = new AuditFilter([
            'from' => date('Y-m-d', time() - 86400), 'to' => date('Y-m-d'), 'category' => 'auth',
            'actor' => 'Admin', 'subject' => 'Admin', 'cascades' => 1,
        ]);
        $this->assertNotEmpty($filter->pageQuery()->all());
        $this->assertSame(0, $filter->hiddenCount());
        $this->assertNotEmpty($filter->query()->all());
        $this->assertSame(0, (int)(new AuditFilter(['withSpace' => '1']))->pageQuery()->count());
        $this->assertGreaterThanOrEqual(0, (new AuditFilter())->hiddenCount());
        $this->assertTrue(Audit::isInstalled());
    }
}
