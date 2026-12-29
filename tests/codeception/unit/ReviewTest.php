<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace auditLog\unit;

use auditLog\AuditLogTestCase;
use humhub\modules\auditLog\models\AuditEvent;
use humhub\modules\post\permissions\CreatePost;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\space\permissions\CreatePublicSpace;
use humhub\modules\user\components\User as WebUser;
use humhub\modules\user\models\Group;
use humhub\modules\user\models\GroupUser;
use humhub\modules\user\models\Password;
use humhub\modules\user\models\User;
use Yii;

/**
 * The points of the review of 1.0.1 on the Marketplace, one test each: what
 * was recorded that nobody did, what was recorded too often, what cost a
 * query on every page, and what was not recorded at all.
 */
class ReviewTest extends AuditLogTestCase
{
    /**
     * Saving a settings form without changing anything: the core saves
     * every setting, yii triggers the update event with nothing changed.
     */
    public function testASaveThatChangesNothingIsNotRecorded(): void
    {
        $this->becomeUser('Admin');
        Yii::$app->settings->set('name', 'A name');
        Yii::$app->settings->set('timeZone', 'Europe/Rome');
        $this->assertCount(2, $this->settingRows());

        // The second save of the same form.
        Yii::$app->settings->set('name', 'A name');
        Yii::$app->settings->set('timeZone', 'Europe/Rome');
        $this->assertCount(2, $this->settingRows());

        // The same for the settings of a space.
        $space = Space::findOne(['id' => 1]);
        $space->getSettings()->set('indexUrl', '/a/page');
        $space->getSettings()->set('indexUrl', '/a/page');
        $this->assertCount(3, $this->settingRows());
    }

    /**
     * A setting never stored before has no old value to compare: the core
     * keeps no defaults. Its first storage says so (review of 1.0.3).
     */
    public function testTheFirstStorageOfASettingIsNoChange(): void
    {
        $this->becomeUser('Admin');
        Yii::$app->settings->delete('maintenanceMode');
        AuditEvent::deleteAll();
        Yii::$app->settings->set('maintenanceMode', 0);
        $this->assertCount(1, $this->rows('settings', 'stored'));
        $this->assertCount(0, $this->rows('settings', 'changed'));
        Yii::$app->settings->set('maintenanceMode', 1);
        $this->assertCount(1, $this->rows('settings', 'changed'));
        Yii::$app->settings->set('maintenanceMode', 0);
        $label = (new AuditEvent(['category' => 'settings', 'action' => 'stored']))->actionLabel();
        $this->assertSame('set for the first time', $label);
    }

    /**
     * Signing out while impersonating ends the impersonation, by the
     * administrator (review of 1.0.3).
     */
    public function testSigningOutWhileImpersonatingEndsIt(): void
    {
        $admin = $this->becomeUser('Admin');
        $user = User::findOne(['username' => 'User2']);
        $this->assertTrue(Yii::$app->user->impersonation->start($user));
        Yii::$app->user->logout(false);

        $end = $this->rows('user', 'impersonation_ended')[0] ?? null;
        $this->assertNotNull($end);
        $this->assertSame((int)$admin->id, (int)$end->actor_user_id);
        $this->assertSame((string)$user->id, $end->subject_id);
        $this->assertSame('sign-out', $end->getDetailsArray()['ended_by']);
        $out = $this->rows('auth', 'logout')[0] ?? null;
        $this->assertNotNull($out);
        $this->assertSame((int)$admin->id, (int)$out->actor_user_id);
        $this->assertSame((string)$user->id, $out->subject_id);
    }

    /**
     * "Flush Caches" activates again the theme in use, which writes the
     * "theme" setting (an insert on a fresh install); the choice of another
     * theme is still recorded.
     */
    public function testTheFlushOfTheCachesIsNoChangeOfTheme(): void
    {
        $this->becomeUser('Admin');
        Yii::$app->settings->delete('theme');
        \humhub\modules\admin\libs\CacheHelper::flushCache();
        $this->assertCount(0, $this->settingRows());

        Yii::$app->settings->set('theme', '/another/theme');
        $this->assertCount(1, $this->settingRows());
    }

    /**
     * The REST API signs the user in on every request with a token or a
     * password, with a user component without a session.
     */
    public function testTheRequestsOfTheApiAreNoSignIns(): void
    {
        $user = User::findOne(['username' => 'User2']);
        $api = new WebUser(['identityClass' => User::class, 'enableSession' => false]);
        $api->login($user);
        $api->login($user);
        $this->assertCount(0, $this->rows('auth', 'login'));

        // A sign-in with a session is still one.
        Yii::$app->user->login($user);
        $this->assertCount(1, $this->rows('auth', 'login'));
    }

    /**
     * Every page of a space saves the last visit of the membership: the
     * handler must not read anything for it.
     */
    public function testTheVisitOfASpaceCostsNoQuery(): void
    {
        $membership = Membership::findOne(['space_id' => 1, 'user_id' => 1]);
        $this->assertNotNull($membership);
        $queries = $this->selectsDuring(fn() => $membership->updateLastVisit());
        // Before 1.0.2 the handler loaded the user (and its profile) here.
        $this->assertSame([], array_values(array_filter($queries, static fn($sql) => preg_match('~`(user|profile)`~', $sql) === 1)));
        $this->assertSame(0, (int)AuditEvent::find()->count());
    }

    public function testTheGroupsOfTheUsersAreRecorded(): void
    {
        $this->becomeUser('Admin');
        $user = User::findOne(['username' => 'User2']);
        $admins = Group::findOne(['is_admin_group' => 1]);

        $admins->addUser($user);
        $added = $this->rows('group', 'added')[0] ?? null;
        $this->assertNotNull($added);
        $this->assertSame((string)$admins->id, $added->subject_id);
        $this->assertTrue($added->getDetailsArray()['administrators']);
        $this->assertSame(Yii::$app->user->id, (int)$added->actor_user_id);

        $groupUser = GroupUser::findOne(['group_id' => $admins->id, 'user_id' => $user->id]);
        $groupUser->is_group_manager = true;
        $groupUser->save();
        $groupUser->save();
        $this->assertCount(1, $this->rows('group', 'role_changed'));
        $this->assertSame(['from' => false, 'to' => true], $this->rows('group', 'role_changed')[0]->getDetailsArray()['manager']);

        $admins->removeUser($user);
        $this->assertCount(1, $this->rows('group', 'removed'));

        $group = new Group(['name' => 'Auditors', 'description' => 'For the test']);
        $group->save(false);
        $group->delete();
        $this->assertCount(1, $this->rows('group', 'created'));
        $this->assertCount(1, $this->rows('group', 'deleted'));
    }

    public function testThePermissionsAreRecorded(): void
    {
        $this->becomeUser('Admin');
        $manager = Yii::$app->user->getPermissionManager();
        $permission = new CreatePublicSpace();

        // From the default (no row in the core) to allow, then deny, then
        // back to the default (the row is deleted).
        $manager->setGroupState(2, $permission, 1);
        $manager->setGroupState(2, $permission, 1);
        $manager->setGroupState(2, $permission, 0);
        $manager->setGroupState(2, $permission, '');
        $rows = array_reverse($this->rows('permission', 'changed'));
        $this->assertCount(3, $rows);
        $this->assertSame(['default', 'allow'], array_values($rows[0]->getDetailsArray()['state']));
        $this->assertSame(['allow', 'deny'], array_values($rows[1]->getDetailsArray()['state']));
        $this->assertSame(['deny', 'default'], array_values($rows[2]->getDetailsArray()['state']));
        $this->assertSame('group', $rows[0]->subject_type);
        $this->assertSame('space.create_public_space', $rows[0]->getDetailsArray()['permission']);

        // A role of a space.
        $space = Space::findOne(['id' => 1]);
        $space->getPermissionManager()->setGroupState(Space::USERGROUP_MEMBER, new CreatePost(), 0);
        $row = $this->rows('permission', 'changed')[0];
        $this->assertSame('space', $row->subject_type);
        $this->assertSame('1', $row->subject_id);
        $this->assertSame(Space::USERGROUP_MEMBER, $row->getDetailsArray()['role']);
    }

    public function testThePermissionsOfTheOwnProfileAreNotAudited(): void
    {
        $this->becomeUser('User2');
        $user = User::findOne(['username' => 'User2']);
        $user->getPermissionManager()->setGroupState(User::USERGROUP_FRIEND, new CreatePost(), 0);
        $this->assertCount(0, $this->rows('permission', 'changed'));
    }

    public function testThePasswordChangesAreRecordedWithoutThePassword(): void
    {
        $this->becomeUser('Admin');
        $user = User::findOne(['username' => 'User2']);
        $password = new Password();
        $password->user_id = $user->id;
        $password->setPassword('An0ther-Passw0rd!');
        $password->save(false);

        $row = $this->rows('user', 'password_changed')[0] ?? null;
        $this->assertNotNull($row);
        $this->assertSame((string)$user->id, $row->subject_id);
        $this->assertSame(Yii::$app->user->id, (int)$row->actor_user_id);
        $this->assertNull($row->details);

        // The first password of an account is part of its creation.
        $new = new User(['username' => 'newcomer', 'email' => 'newcomer@example.com']);
        $new->save(false);
        $first = new Password();
        $first->user_id = $new->id;
        $first->setPassword('F1rst-Passw0rd!');
        $first->save(false);
        $this->assertCount(1, $this->rows('user', 'password_changed'));
    }

    public function testADeletedUserIsNotShownAsRecoverable(): void
    {
        $user = new AuditEvent(['category' => 'user', 'action' => 'soft_deleted']);
        $content = new AuditEvent(['category' => 'content', 'action' => 'soft_deleted']);
        $this->assertSame('deleted, contributions kept', $user->actionLabel());
        $this->assertSame('deleted (recoverable)', $content->actionLabel());
    }

    /**
     * The SELECT statements run by $body, read from a plain logger of Yii
     * (the one of Codeception keeps no messages).
     *
     * @return string[]
     */
    private function selectsDuring(callable $body): array
    {
        $previous = Yii::getLogger();
        $logger = new \yii\log\Logger(['flushInterval' => PHP_INT_MAX]);
        Yii::setLogger($logger);
        try {
            $body();
        } finally {
            Yii::setLogger($previous);
        }
        $sql = [];
        foreach ($logger->messages as $message) {
            if ($message[1] === \yii\log\Logger::LEVEL_INFO && $message[2] === 'yii\db\Command::query') {
                $sql[] = (string)$message[0];
            }
        }

        return $sql;
    }
}
