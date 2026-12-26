<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace auditLog\unit;

use auditLog\AuditLogTestCase;
use humhub\modules\auditLog\models\AuditEvent;
use humhub\modules\auditLog\models\ConfigureForm;
use humhub\modules\auditLog\services\Purge;
use humhub\modules\user\models\forms\Login;
use humhub\modules\user\models\Password;
use humhub\modules\user\models\User;
use Yii;
use yii\web\UserEvent;

/**
 * 1.0.3: the failed sign-ins, the sign-ins of "remember me", the retention
 * of the sign-ins and the switching on of the recording.
 */
class SignInTest extends AuditLogTestCase
{
    private const PASSWORD = 'Kn0wn-Passw0rd!';

    public function testAFailedSignInNamesTheAccountAndNothingTyped(): void
    {
        $login = new Login(['username' => 'User2', 'password' => 'not the password']);
        $this->assertFalse($login->validate());

        $row = $this->rows('auth', 'login_failed')[0] ?? null;
        $this->assertNotNull($row);
        $user = User::findOne(['username' => 'User2']);
        $this->assertSame((string)$user->id, $row->subject_id);
        $this->assertNull($row->actor_user_id);
        $this->assertStringNotContainsString('not the password', (string)$row->details . $row->subject_label . $row->actor_label);

        // By email too.
        (new Login(['username' => $user->email, 'password' => 'wrong']))->validate();
        $this->assertCount(2, $this->rows('auth', 'login_failed'));
    }

    public function testANameOfNoAccountIsNotRecorded(): void
    {
        // People type their password in the name field.
        (new Login(['username' => 'My-Secret-Passw0rd', 'password' => 'x']))->validate();
        (new Login(['username' => '', 'password' => 'x']))->validate();
        $this->assertSame(0, (int)AuditEvent::find()->count());
    }

    public function testASuccessfulSignInIsNoFailure(): void
    {
        $user = User::findOne(['username' => 'User2']);
        $password = new Password();
        $password->user_id = $user->id;
        $password->setPassword(self::PASSWORD);
        $password->save(false);

        $login = new Login(['username' => 'User2', 'password' => self::PASSWORD]);
        $this->assertTrue($login->validate());
        $this->assertCount(0, $this->rows('auth', 'login_failed'));
    }

    public function testASignInByTheCookieOfRememberMeSaysSo(): void
    {
        $user = User::findOne(['username' => 'User2']);
        Yii::$app->user->trigger(\yii\web\User::EVENT_AFTER_LOGIN, new UserEvent(['identity' => $user, 'cookieBased' => true]));
        Yii::$app->user->trigger(\yii\web\User::EVENT_AFTER_LOGIN, new UserEvent(['identity' => $user, 'cookieBased' => false]));
        $rows = $this->rows('auth', 'login');
        $this->assertCount(2, $rows);
        $this->assertSame([], $rows[0]->getDetailsArray());
        $this->assertSame(['remembered' => true], $rows[1]->getDetailsArray());
    }

    public function testTheSignInsCanBeKeptForLess(): void
    {
        $now = time();
        $old = date('Y-m-d H:i:s', $now - 20 * 86400);
        foreach (['auth' => 'login', 'user' => 'created'] as $category => $action) {
            (new AuditEvent(['created_at' => $old, 'category' => $category, 'action' => $action]))->save(false);
        }

        // 0: as long as the rest of the log.
        $this->assertSame(0, Purge::purgeAudit($now));
        $this->module()->settings->set('authRetentionDays', 10);
        $this->assertSame(1, Purge::purgeAudit($now));
        $this->assertCount(0, $this->rows('auth', 'login'));
        $this->assertCount(1, $this->rows('user', 'created'));

        // Written by hand below the minimum: raised to it.
        $this->module()->settings->set('authRetentionDays', 1);
        $this->assertSame(7, Purge::authRetentionDays());
    }

    public function testTheSettingOfTheSignInsIsValidated(): void
    {
        $form = new ConfigureForm($this->module(), ['auditRetentionDays' => 365]);
        foreach ([0 => true, 7 => true, 90 => true, 3 => false, -1 => false] as $days => $valid) {
            $form->authRetentionDays = $days;
            $this->assertSame($valid, $form->validate(), "authRetentionDays = $days");
        }
    }

    public function testSwitchingTheRecordingOffAndOnLeavesBothRows(): void
    {
        $this->becomeUser('Admin');
        $form = new ConfigureForm($this->module());
        $form->auditEnabled = 0;
        $this->assertTrue($form->save());
        $form->auditEnabled = 1;
        $this->assertTrue($form->save());

        $this->assertCount(1, $this->rows('audit', 'disabled'));
        $this->assertCount(1, $this->rows('audit', 'enabled'));
        // Not repeated as a change of setting.
        $this->assertSame(0, (int)AuditEvent::find()->where(['category' => 'settings', 'subject_id' => 'audit-log.auditEnabled'])->count());
    }
}
