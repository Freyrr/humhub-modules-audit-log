<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace auditLog\unit;

use auditLog\AuditLogTestCase;
use humhub\modules\content\models\Content;
use humhub\modules\auditLog\models\AuditEvent;
use humhub\modules\auditLog\models\AuditFilter;
use humhub\modules\auditLog\services\Audit;
use humhub\modules\post\models\Post;
use humhub\modules\space\helpers\MembershipHelper;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\jobs\SoftDeleteUser;
use humhub\modules\user\models\User;
use Yii;
use yii\base\Event;

/**
 * The capture points on the real models of HumHub: the events are wired
 * (config.php) and carry what the recorder needs.
 */
class AuditTest extends AuditLogTestCase
{
    public function testStatusChangeIsRecordedWithTheTransition(): void
    {
        $this->becomeUser('Admin');
        $user = User::findOne(['username' => 'User2']);
        $user->status = User::STATUS_DEACTIVATED;
        $user->save(false);

        $row = $this->rows('user', 'deactivated')[0] ?? null;
        $this->assertNotNull($row);
        $this->assertSame(['from' => 'enabled', 'to' => 'deactivated'], $row->getDetailsArray()['status']);
        $this->assertSame(Yii::$app->user->id, (int)$row->actor_user_id);
    }

    public function testSoftDeletionIsRecordedThoughItTriggersNoUpdate(): void
    {
        // softDelete() writes with updateAttributes(): only the dedicated
        // event of the core can see it.
        $user = User::findOne(['username' => 'User3']);
        $user->softDelete();
        $this->assertCount(1, $this->rows('user', 'soft_deleted'));
    }

    public function testTheDeletionRequestKeepsTheAdministrator(): void
    {
        $this->becomeUser('Admin');
        $user = User::findOne(['username' => 'User3']);
        Yii::$app->queue->push(new SoftDeleteUser(['user_id' => $user->id]));

        $requested = $this->rows('user', 'deletion_requested')[0] ?? null;
        $this->assertNotNull($requested);
        $this->assertSame(Yii::$app->user->id, (int)$requested->actor_user_id);
        $this->assertSame('kept', $requested->getDetailsArray()['contributions']);

        // The job ran (instant queue of the tests): its row has no actor.
        $done = $this->rows('user', 'soft_deleted')[0] ?? null;
        $this->assertNotNull($done);
        $this->assertNull($done->actor_user_id);
        $this->assertSame(Audit::SOURCE_QUEUE, (int)$done->source);
        $this->assertFalse(Audit::inJob());
    }

    public function testContentDeletionAndRestoreAreRecorded(): void
    {
        $this->becomeUser('Admin');
        $post = new Post(Space::findOne(['id' => 1]), ['message' => 'secret text of the post']);
        $post->save();
        $content = $post->content;

        $content->getStateService()->delete();
        $content->getStateService()->publish();

        $this->assertCount(1, $this->rows('content', 'soft_deleted'));
        $this->assertCount(1, $this->rows('content', 'restored'));
        $row = $this->rows('content', 'restored')[0];
        $this->assertStringNotContainsString('secret text', (string)$row->details . $row->subject_label);
    }

    public function testSettingsAreRecordedOnlyOutsideTheJobs(): void
    {
        // The unit tests of HumHub run as a web application: a setting
        // written here is an administrative change...
        $this->becomeUser('Admin');
        Yii::$app->settings->set('name', 'Another name');
        $this->assertCount(1, $this->rows('settings', 'changed'));
        $this->assertSame('Another name', $this->rows('settings', 'changed')[0]->getDetailsArray()['value']);

        // ...while the same write inside a queue job is the bookkeeping of
        // a module, never recorded.
        Audit::setInJob(true);
        try {
            Yii::$app->settings->set('name', 'Written by a job');
        } finally {
            Audit::setInJob(false);
        }
        $this->assertCount(1, $this->rows('settings', 'changed'));
    }

    public function testCachesOfTheCoreAreNotRecorded(): void
    {
        $this->becomeUser('Admin');
        Yii::$app->settings->set('theme.var.HumHub.primary', '#123456');
        Yii::$app->getModule('user')->settings->set('group.adminGroupId', 1);
        $this->assertCount(0, $this->rows('settings', 'changed'));

        // Nobody signed in: no hand behind the write.
        Yii::$app->user->logout();
        Yii::$app->settings->set('name', 'Written by nobody');
        $this->assertCount(0, $this->rows('settings', 'changed'));
    }

    public function testTheCsvCannotCarryAFormula(): void
    {
        // HumHub only trims the names: a user may call themselves a formula.
        $user = $this->becomeUser('User2');
        $user->profile->firstname = '=HYPERLINK("https://example.invalid/?"&A1,"x")';
        $user->profile->save(false);
        $this->becomeUser('Admin');
        $user->status = User::STATUS_DEACTIVATED;
        $user->save(false);

        $row = $this->rows('user', 'deactivated')[0] ?? null;
        $this->assertNotNull($row);
        $this->assertStringStartsWith('=HYPERLINK', $row->subject_label, 'The log keeps the name as it is.');
        $cells = array_combine(AuditEvent::CSV_HEADER, $row->csvRow());
        $this->assertStringStartsWith("'=HYPERLINK", $cells['subject'], 'The CSV makes it text.');
        foreach (['+1', '-1', '@SUM(A1)', "\tx", "\r=1"] as $text) {
            $this->assertSame("'" . $text, AuditEvent::csvCell($text));
        }
        $this->assertSame('Sys Admin (admin)', AuditEvent::csvCell('Sys Admin (admin)'));
        $this->assertSame(7, AuditEvent::csvCell(7));
    }

    public function testSecretsAreMasked(): void
    {
        $this->becomeUser('Admin');
        Yii::$app->settings->set('mailerPassword', 'hunter2');
        $row = $this->rows('settings', 'changed')[0] ?? null;
        $this->assertNotNull($row);
        $this->assertStringNotContainsString('hunter2', (string)$row->details);
    }

    public function testSecretsInsideAValueAreMasked(): void
    {
        $this->becomeUser('Admin');
        // The names say nothing; the values carry the password of the mail
        // server and the token of a provider.
        Yii::$app->settings->set('mailerDsn', 'smtps://user:hunter2@smtp.example.com:465');
        Yii::$app->settings->set('oembedProviders', json_encode(['X' => ['endpoint' => 'https://example.com/?url=%url%&access_token=hunter3']]));
        Yii::$app->settings->set('webhookAddress', 'https://user:hunter4@example.com/');
        $rows = $this->rows('settings', 'changed');
        $this->assertGreaterThanOrEqual(3, count($rows));
        foreach ($rows as $row) {
            $this->assertStringNotContainsString('hunter', (string)$row->details);
        }
        // An address without a secret is still a fact worth reading.
        $this->assertSame('https://example.com/', Audit::settingValue('baseUrl', 'https://example.com/'));
    }

    public function testAnImpersonatedActionNamesTheAdministrator(): void
    {
        $admin = $this->becomeUser('Admin');
        $user = User::findOne(['username' => 'User2']);
        $this->assertTrue(Yii::$app->user->impersonation->start($user));
        try {
            $start = $this->rows('user', 'impersonation_started')[0] ?? null;
            $this->assertNotNull($start);
            $this->assertSame((int)$admin->id, (int)$start->actor_user_id);
            $this->assertSame((string)$user->id, $start->subject_id);

            Audit::record('content', 'soft_deleted', ['content', '1', 'post #1']);
            $row = $this->rows('content', 'soft_deleted')[0];
            $this->assertSame((int)$admin->id, (int)$row->actor_user_id, 'The hand is the one of the administrator.');
            $this->assertStringContainsString('User2', $row->getDetailsArray()['impersonating']);
        } finally {
            Yii::$app->user->impersonation->stop();
        }
        $stop = $this->rows('user', 'impersonation_ended')[0] ?? null;
        $this->assertNotNull($stop);
        $this->assertSame((int)$admin->id, (int)$stop->actor_user_id);
        $this->assertSame((string)$user->id, $stop->subject_id);

        Audit::record('content', 'restored', ['content', '1', 'post #1']);
        $this->assertArrayNotHasKey('impersonating', $this->rows('content', 'restored')[0]->getDetailsArray());
    }

    public function testTheOwnAccountSettingsAreNotAudited(): void
    {
        $user = $this->becomeUser('User2');
        $user->getSettings()->set('markdownEditorMode', 'raw');
        $this->assertCount(0, $this->rows('settings', 'changed'));
    }

    public function testTheDeletionOfASpaceMarksWhatWentWithIt(): void
    {
        $this->becomeUser('Admin');
        // Decided one by one, in another space: never marked.
        $other = Membership::find()->where(['<>', 'space_id', 3])->one();
        $otherSpace = (string)$other->space_id;
        $other->delete();
        $alone = $this->rows('membership', 'removed');
        $this->assertCount(1, $alone);

        $space = Space::findOne(['id' => 3]);
        $post = new Post($space, ['message' => 'x']);
        $post->save();
        $members = (int)Membership::find()->where(['space_id' => 3])->count();
        $contents = (int)Content::find()->where(['contentcontainer_id' => $space->contentcontainer_id])
            ->andWhere(['<>', 'state', Content::STATE_DELETED])->count();
        $this->assertGreaterThan(0, $members);
        $this->assertGreaterThan(0, $contents);
        $this->assertNotFalse($space->delete());

        // The row of the decision says how many rows follow from it.
        $deleted = $this->rows('space', 'deleted')[0] ?? null;
        $this->assertNotNull($deleted);
        $this->assertSame(['memberships' => $members, 'contents' => $contents], $deleted->getDetailsArray());
        $this->assertSame($members + $contents, $deleted->cascadeCount());

        // Every one is there, marked, with its facts untouched.
        $removed = array_filter($this->rows('membership', 'removed'), static fn($row) => $row->subject_id === '3');
        $this->assertCount($members, $removed);
        foreach ($removed as $row) {
            $this->assertSame(Audit::CASCADE_SPACE, $row->getDetailsArray()['cascade'] ?? null);
            // The indexed column the page reads (1.0.3).
            $this->assertSame(Audit::CASCADE_SPACE, $row->cascade_of);
            $this->assertNotSame('', (string)($row->getDetailsArray()['user'] ?? ''));
        }
        $gone = $this->rows('content', 'soft_deleted');
        $this->assertCount($contents, $gone);
        foreach ($gone as $row) {
            $this->assertSame(Audit::CASCADE_SPACE, $row->getDetailsArray()['cascade'] ?? null);
            $this->assertSame('space #3', $row->getDetailsArray()['container']);
        }
        $alone[0]->refresh();
        $this->assertArrayNotHasKey('cascade', $alone[0]->getDetailsArray());

        // The page folds them and says so; nothing is out of reach.
        $total = (int)AuditEvent::find()->count();
        $filter = new AuditFilter();
        $this->assertSame($members + $contents, $filter->hiddenCount());
        $this->assertSame($total - $members - $contents, (int)$filter->pageQuery()->count());
        $this->assertSame($total, (int)$filter->query()->count(), 'The CSV is complete.');
        $all = new AuditFilter(['cascades' => 1]);
        $this->assertSame(0, $all->hiddenCount());
        $this->assertSame($total, (int)$all->pageQuery()->count());
        $with = new AuditFilter(['withSpace' => '3']);
        $this->assertSame($members + $contents, (int)$with->pageQuery()->count());
        $this->assertSame(0, (int)(new AuditFilter(['withSpace' => $otherSpace]))->pageQuery()->count());
        // An invalid space is dropped, like every other filter.
        $invalid = new AuditFilter(['withSpace' => 'x']);
        $this->assertSame($total - $members - $contents, (int)$invalid->pageQuery()->count());
        // With the other filters too.
        $this->assertSame($members, (new AuditFilter(['category' => 'membership']))->hiddenCount());
    }

    public function testTheOwnedSpacesOfADeletedUserAreMarkedInsideTheJob(): void
    {
        // HumHub deletes the spaces a user owns together with the user, in
        // the queue job.
        $this->becomeUser('Admin');
        $owner = User::findOne(['username' => 'User1']);
        $owned = array_map(static fn($space) => (string)$space->id, MembershipHelper::getOwnSpaces($owner, false));
        $this->assertNotSame([], $owned);
        Yii::$app->queue->push(new SoftDeleteUser(['user_id' => $owner->id]));

        $this->assertCount(count($owned), $this->rows('space', 'deleted'));
        $marked = 0;
        foreach ($this->rows('membership', 'removed') as $row) {
            $isOwned = in_array($row->subject_id, $owned, true);
            $this->assertSame($isOwned, isset($row->getDetailsArray()['cascade']), 'Only the memberships of the deleted spaces: the others are the user leaving.');
            $this->assertSame(Audit::SOURCE_QUEUE, (int)$row->source);
            $marked += (int)$isOwned;
        }
        $this->assertGreaterThan(0, $marked);
    }

    public function testTheRemovalsOfAJobAreForgottenWithIt(): void
    {
        $space = Space::findOne(['id' => 3]);
        // A worker runs many jobs in one process: one removes a member...
        Audit::setInJob(true);
        $member = Membership::findOne(['space_id' => 3, 'user_id' => 2]) ?? Membership::findOne(['space_id' => 3]);
        $member->delete();
        Audit::setInJob(false);
        $row = $this->rows('membership', 'removed')[0];
        // ...another, later, deletes the space.
        Audit::setInJob(true);
        $space->delete();
        Audit::setInJob(false);
        $row->refresh();
        $this->assertArrayNotHasKey('cascade', $row->getDetailsArray());
    }

    public function testADeletionSurvivesAMarkThatFails(): void
    {
        // A row whose details are not JSON: MySQL refuses the query.
        $this->becomeUser('Admin');
        $space = Space::findOne(['id' => 3]);
        $handler = static function () {
            AuditEvent::updateAll(['details' => 'not json'], ['category' => 'membership', 'action' => 'removed']);
        };
        Event::on(Space::class, Space::EVENT_BEFORE_DELETE, $handler);
        try {
            $this->assertNotFalse($space->delete());
        } finally {
            Event::off(Space::class, Space::EVENT_BEFORE_DELETE, $handler);
        }
        $this->assertNull(Space::findOne(['id' => 3]));
        $this->assertCount(1, $this->rows('space', 'deleted'));
        // And the page still reads the damaged rows.
        $this->assertNotEmpty((new AuditFilter(['cascades' => 1]))->pageQuery()->all());
        (new AuditFilter())->hiddenCount();
    }

    public function testNothingBreaksWhenTheTableIsGone(): void
    {
        $errors = $this->auditErrors(function () {
            Yii::$app->db->createCommand('RENAME TABLE audit_log_event TO audit_log_event_off')->execute();
            try {
                $this->assertNull(Audit::record('auth', 'login'));
            } finally {
                Yii::$app->db->createCommand('RENAME TABLE audit_log_event_off TO audit_log_event')->execute();
            }
        });
        // The module is installed: a table that went missing is a broken
        // install, and it must be said.
        $this->assertTrue(Audit::isInstalled());
        $this->assertSame(1, $errors);
    }

    /**
     * Module::enable() of the core registers the handlers and fires
     * EVENT_AFTER_MODULE_ENABLE before the migrations create the table: the
     * settings written in between must not log "Audit failed ... The table
     * does not exist" (reported by the review of the Marketplace). The state
     * of that moment is rebuilt here: no table, no migration recorded.
     */
    public function testTheEnablingOfTheModuleLogsNoError(): void
    {
        $db = Yii::$app->db;
        $migration = (new \yii\db\Query())->from('{{%migration}}')->where(['version' => Audit::INITIAL_MIGRATION])->one();
        $this->assertNotFalse($migration, 'The test environment enables the module with its migration.');
        $errors = $this->auditErrors(function () use ($db, $migration) {
            $db->createCommand('RENAME TABLE audit_log_event TO audit_log_event_off')->execute();
            $db->createCommand()->delete('{{%migration}}', ['version' => Audit::INITIAL_MIGRATION])->execute();
            try {
                $this->assertFalse(Audit::isInstalled());
                $this->becomeUser('Admin');
                // What the handlers see during the enabling: a setting written
                // in a web request by an administrator, and a module event.
                Yii::$app->settings->set('name', 'Written while the module is enabled');
                Audit::moduleChanged('enabled', new \humhub\components\ModuleEvent(['moduleId' => 'wiki']));
                $this->assertNull(Audit::record('auth', 'login'));
            } finally {
                $db->createCommand()->insert('{{%migration}}', $migration)->execute();
                $db->createCommand('RENAME TABLE audit_log_event_off TO audit_log_event')->execute();
            }
        });
        $this->assertSame(0, $errors, 'No error while the table does not exist yet.');
        $this->assertTrue(Audit::isInstalled());
    }

    public function testTheCachesWrittenAtTheEnablingOfAModuleAreNotRecorded(): void
    {
        // Written again at every module enabled or disabled: the row of the
        // module is the decision, the signature its echo.
        $this->becomeUser('Admin');
        Yii::$app->settings->set('system.rev.signature', '1.19|' . uniqid());
        // Deleted at every module enabled, written back by the next page.
        Yii::$app->settings->setSerialized('themeParents', ['/a/theme']);
        Yii::$app->settings->delete('themeParents');
        $this->assertCount(0, $this->rows('settings', 'changed'));
        $this->assertCount(0, $this->rows('settings', 'deleted'));
    }

    /**
     * The errors the module writes to the Yii log while $body runs. The
     * logger of Codeception keeps no messages (it prints them as debug
     * output): a plain logger of Yii takes its place meanwhile, one that
     * never flushes, so that it holds them all.
     */
    private function auditErrors(callable $body): int
    {
        $previous = Yii::getLogger();
        $logger = new \yii\log\Logger(['flushInterval' => PHP_INT_MAX]);
        Yii::setLogger($logger);
        try {
            $body();
        } finally {
            Yii::setLogger($previous);
        }

        return count(array_filter($logger->messages, static fn($m) => $m[1] === \yii\log\Logger::LEVEL_ERROR && $m[2] === 'audit-log'));
    }
}
