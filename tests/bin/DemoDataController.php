<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace gdprTools\dev;

use humhub\modules\gdprTools\models\AuditEvent;
use humhub\modules\gdprTools\models\Export;
use humhub\modules\gdprTools\services\Audit;
use humhub\modules\gdprTools\services\Exports;
use humhub\modules\user\models\User;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Demo data for the development environment (tests/bin/dev-setup.sh): a
 * few users, three weeks of audit rows in the table of the module, and
 * exports in every state. Development only: registered by dev-setup.sh in
 * the console configuration of the dev container. The users are created
 * through the models of HumHub, as an administrator would; the audit rows
 * are written directly, because a console command has no hand behind it
 * and the demo needs the rows an administrator leaves.
 */
class DemoDataController extends Controller
{
    private const USERS = [
        ['giulia.rossi', 'Giulia', 'Rossi'], ['marco.bianchi', 'Marco', 'Bianchi'],
        ['anna.weber', 'Anna', 'Weber'], ['lucas.martin', 'Lucas', 'Martin'], ['sara.conti', 'Sara', 'Conti'],
    ];

    public function actionIndex(): int
    {
        $users = [];
        foreach (self::USERS as [$username, $first, $last]) {
            $user = User::findOne(['username' => $username]) ?? $this->createUser($username, $first, $last);
            $users[] = $user;
        }
        $admin = User::findOne(['username' => 'admin']);
        AuditEvent::deleteAll();
        Export::deleteAll();

        $now = time();
        $adminLabel = $admin->displayName . ' (' . $admin->username . ')';
        $rows = [];
        $add = static function (int $t, string $cat, string $action, ?User $actor, string $actorLabel, int $source, array $subject, array $details = []) use (&$rows) {
            $rows[] = [date('Y-m-d H:i:s', $t), $cat, $action, $actor?->id, $actorLabel, $source, $subject[0], $subject[1], $subject[2],
                $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE)];
        };
        $userSubject = static fn(User $u) => ['user', (string)$u->id, $u->displayName . ' (' . $u->username . ')'];
        for ($d = 21; $d >= 0; $d--) {
            $day = $now - $d * 86400;
            $add($day - 30000, 'auth', 'login', $admin, $adminLabel, Audit::SOURCE_WEB, $userSubject($admin));
            foreach ($users as $i => $u) {
                if (($d + $i) % 3 === 0) {
                    $add($day - 20000 + $i * 900, 'auth', 'login', $u, $u->displayName . ' (' . $u->username . ')', Audit::SOURCE_WEB, $userSubject($u));
                }
            }
        }
        $add($now - 19 * 86400, 'user', 'created', $admin, $adminLabel, Audit::SOURCE_WEB, $userSubject($users[4]), ['status' => 2]);
        $add($now - 18 * 86400, 'user', 'approved', $admin, $adminLabel, Audit::SOURCE_WEB, $userSubject($users[4]), ['status' => ['from' => 'need_approval', 'to' => 'enabled']]);
        $add($now - 15 * 86400, 'settings', 'changed', $admin, $adminLabel, Audit::SOURCE_WEB, ['setting', 'user.auth.needApproval', 'user.auth.needApproval'], ['value' => '1']);
        $add($now - 14 * 86400, 'settings', 'changed', $admin, $adminLabel, Audit::SOURCE_WEB, ['setting', 'base.mailerPassword', 'base.mailerPassword'], ['value' => '(secret, not recorded)']);
        $add($now - 12 * 86400, 'module', 'enabled', $admin, $adminLabel, Audit::SOURCE_WEB, ['module', 'wiki', 'wiki']);
        $add($now - 9 * 86400, 'membership', 'role_changed', $admin, $adminLabel, Audit::SOURCE_WEB, ['space', '1', 'Welcome Space'], ['user' => $users[1]->displayName, 'role' => ['from' => 'member', 'to' => 'moderator']]);
        $add($now - 7 * 86400, 'content', 'soft_deleted', $admin, $adminLabel, Audit::SOURCE_WEB, ['content', '42', 'post #17'], ['author' => $users[3]->displayName, 'container' => 'space #1']);
        $add($now - 6 * 86400, 'content', 'restored', $admin, $adminLabel, Audit::SOURCE_WEB, ['content', '42', 'post #17'], ['author' => $users[3]->displayName, 'container' => 'space #1']);
        $add($now - 4 * 86400, 'user', 'deactivated', $admin, $adminLabel, Audit::SOURCE_WEB, $userSubject($users[2]), ['status' => ['from' => 'enabled', 'to' => 'deactivated']]);
        $add($now - 3 * 86400, 'user', 'deletion_requested', $admin, $adminLabel, Audit::SOURCE_WEB, ['user', '99', 'Former Member (former)'], ['contributions' => 'kept']);
        $add($now - 3 * 86400 + 40, 'user', 'soft_deleted', null, '', Audit::SOURCE_QUEUE, ['user', '99', 'Former Member (former)']);
        $add($now - 2 * 86400, 'space', 'archived', $admin, $adminLabel, Audit::SOURCE_WEB, ['space', '2', 'Summer Camp 2026'], ['status' => ['from' => 1, 'to' => 2]]);
        $add($now - 86400, 'module', 'disabled', null, '', Audit::SOURCE_CONSOLE, ['module', 'legacy-polls', 'legacy-polls']);
        usort($rows, static fn($a, $b) => strcmp($a[0], $b[0]));
        Yii::$app->db->createCommand()->batchInsert(AuditEvent::tableName(),
            ['created_at', 'category', 'action', 'actor_user_id', 'actor_label', 'source', 'subject_type', 'subject_id', 'subject_label', 'details'], $rows)->execute();

        // Exports: built for real (Exports::build), in several states.
        foreach ([$users[0], $users[1], $admin] as $i => $user) {
            $export = Exports::request($user, $i === 1 ? $admin : $user);
            Exports::build((int)$export->id);
        }
        Export::updateAll(['status' => Export::STATUS_EXPIRED, 'file_path' => '', 'file_size' => 0,
            'created_at' => date('Y-m-d H:i:s', $now - 20 * 86400), 'ready_at' => date('Y-m-d H:i:s', $now - 20 * 86400),
            'expires_at' => date('Y-m-d H:i:s', $now - 13 * 86400), 'download_count' => 1], ['user_id' => $users[0]->id]);

        $this->stdout(count($rows) . " audit rows, 3 exports.\n");

        return ExitCode::OK;
    }

    private function createUser(string $username, string $first, string $last): User
    {
        $user = new User(['username' => $username, 'email' => $username . '@example.com', 'status' => User::STATUS_ENABLED]);
        $user->scenario = 'editAdmin';
        $user->save(false);
        $user->profile->firstname = $first;
        $user->profile->lastname = $last;
        $user->profile->save(false);

        return $user;
    }
}
