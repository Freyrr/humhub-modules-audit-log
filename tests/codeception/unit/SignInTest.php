<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace auditLog\unit;

use auditLog\AuditLogTestCase;
use humhub\modules\auditLog\models\AuditEvent;
use humhub\modules\auditLog\models\ConfigureForm;
use humhub\modules\auditLog\services\Audit;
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
    /**
     * Every test starts with no failure pending and no delay of HumHub on
     * the accounts: the counter and the delay are settings of the user,
     * kept from one test to the next, and an attempt refused by a delay
     * left by another test would be counted differently.
     */
    protected function _before()
    {
        parent::_before();
        Audit::flushFailedSignIns();
        foreach (User::find()->all() as $user) {
            $user->getSettings()->delete('nextLoginPossibleTime');
            $user->getSettings()->delete('failedLoginAttemptsCount');
        }
        AuditEvent::deleteAll();
    }

    private const PASSWORD = 'Kn0wn-Passw0rd!';

    public function testAFailedSignInNamesTheAccountAndNothingTyped(): void
    {
        $login = new Login(['username' => 'User2', 'password' => 'not the password']);
        $this->assertFalse($login->validate());
        // Written at the end of the request, which the unit tests never reach.
        $this->assertCount(0, $this->rows('auth', 'login_failed'));
        Audit::flushFailedSignIns();

        $row = $this->rows('auth', 'login_failed')[0] ?? null;
        $this->assertNotNull($row);
        $user = User::findOne(['username' => 'User2']);
        $this->assertSame((string)$user->id, $row->subject_id);
        $this->assertNull($row->actor_user_id);
        $this->assertStringNotContainsString('not the password', (string)$row->details . $row->subject_label . $row->actor_label);

        // By email too.
        (new Login(['username' => $user->email, 'password' => 'wrong']))->validate();
        Audit::flushFailedSignIns();
        $this->assertCount(2, $this->rows('auth', 'login_failed'));
    }

    public function testANameOfNoAccountIsNotRecorded(): void
    {
        // People type their password in the name field.
        (new Login(['username' => 'My-Secret-Passw0rd', 'password' => 'x']))->validate();
        (new Login(['username' => '', 'password' => 'x']))->validate();
        Audit::flushFailedSignIns();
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
        Audit::flushFailedSignIns();
        $this->assertCount(0, $this->rows('auth', 'login_failed'));
    }

    /**
     * The Calendar checks the credentials of a CalDAV client as a password
     * first and as a token second: a request that ends signed in failed
     * nothing (review of 1.0.3).
     */
    public function testAFailedCheckFollowedByASignInIsNoFailedSignIn(): void
    {
        $user = User::findOne(['username' => 'User2']);
        $this->assertFalse((new Login(['username' => 'User2', 'password' => 'the CalDAV token']))->validate());
        // The token is accepted: yii\filters\auth\HttpBasicAuth signs the user in.
        Yii::$app->user->switchIdentity($user);
        Audit::flushFailedSignIns();
        $this->assertCount(0, $this->rows('auth', 'login_failed'));
    }

    /**
     * During the delay that follows some failures HumHub refuses the
     * attempts unchecked: they are counted on the row of the failure that
     * started it, not written one by one.
     */
    public function testTheAttemptsRefusedDuringTheDelayAreCounted(): void
    {
        $user = User::findOne(['username' => 'User2']);
        // A delay of ten minutes, not seconds: on a slow machine the
        // attempts below take longer than the delay of HumHub, and an
        // attempt after its end is rightly checked again.
        $userModule = Yii::$app->getModule('user');
        $delays = $userModule->failedLoginDelayTimes;
        $userModule->failedLoginDelayTimes = [2 => 600];
        (new Login(['username' => 'User2', 'password' => 'wrong']))->validate();
        Audit::flushFailedSignIns();
        // As HumHub does after the failure.
        $user->getSettings()->set('nextLoginPossibleTime', time() + 600);

        foreach ([1, 2] as $refused) {
            (new Login(['username' => 'User2', 'password' => 'wrong']))->validate();
            Audit::flushFailedSignIns();
            $rows = $this->rows('auth', 'login_failed');
            $this->assertCount(1, $rows);
            // An integer on both engines, never 1.0.
            $this->assertMatchesRegularExpression('/"refused":\s*' . $refused . '[,}]/', (string)$rows[0]->details);
            $this->assertSame($refused, (int)$rows[0]->getDetailsArray()['refused']);
        }
        $userModule->failedLoginDelayTimes = $delays;
        $user->getSettings()->delete('nextLoginPossibleTime');
        $user->getSettings()->delete('failedLoginAttemptsCount');
    }

    /**
     * The delay set by HumHub itself after three failures
     * (failedLoginDelayTimes): the fourth attempt is refused unchecked and
     * counted on the third failure — the names of the core are the ones
     * the module reads.
     */
    public function testTheDelayOfHumHubIsRecognised(): void
    {
        $user = User::findOne(['username' => 'User2']);
        foreach ([1, 2, 3, 4] as $attempt) {
            (new Login(['username' => 'User2', 'password' => 'wrong']))->validate();
            Audit::flushFailedSignIns();
        }
        $rows = $this->rows('auth', 'login_failed');
        $this->assertCount(3, $rows, 'Three failures checked, the fourth refused during the delay.');
        $this->assertSame(1, (int)$rows[0]->getDetailsArray()['refused']);
        $user->getSettings()->delete('nextLoginPossibleTime');
        $user->getSettings()->delete('failedLoginAttemptsCount');
    }

    /**
     * A failure older than any delay is another series: a refused attempt
     * is not counted under its time, it gets a row of its own.
     */
    public function testARefusalIsNotCountedOnAnOldFailure(): void
    {
        $user = User::findOne(['username' => 'User2']);
        (new Login(['username' => 'User2', 'password' => 'wrong']))->validate();
        Audit::flushFailedSignIns();
        AuditEvent::updateAll(['created_at' => date('Y-m-d H:i:s', time() - 7200)]);
        $user->getSettings()->set('nextLoginPossibleTime', time() + 10);

        (new Login(['username' => 'User2', 'password' => 'wrong']))->validate();
        Audit::flushFailedSignIns();
        $rows = $this->rows('auth', 'login_failed');
        $this->assertCount(2, $rows);
        $this->assertSame(1, (int)$rows[0]->getDetailsArray()['refused']);
        $this->assertArrayNotHasKey('refused', $rows[1]->getDetailsArray());
        $user->getSettings()->delete('nextLoginPossibleTime');
        $user->getSettings()->delete('failedLoginAttemptsCount');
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
