<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace gdprTools\unit;

use gdprTools\GdprTestCase;
use humhub\modules\file\models\File;
use humhub\modules\gdprTools\models\AuditEvent;
use humhub\modules\gdprTools\models\Export;
use humhub\modules\gdprTools\export\Exporter;
use humhub\modules\gdprTools\export\PackageWriter;
use humhub\modules\gdprTools\services\Audit;
use humhub\modules\gdprTools\services\Exports;
use humhub\modules\gdprTools\services\Purge;
use humhub\modules\post\models\Post;
use humhub\modules\space\models\Space;
use humhub\modules\user\models\User;
use Yii;
use yii\helpers\FileHelper;
use ZipArchive;

/**
 * The whole export, built by the instant queue of the tests.
 */
class ExportTest extends GdprTestCase
{
    public function testTheUserGetsTheirDataAndOnlyTheirs(): void
    {
        $user = $this->becomeUser('User2');
        $post = new Post(Space::findOne(['id' => 1]), ['message' => 'my own words']);
        $post->save();
        $user->getSettings()->set('markdownEditorMode', 'raw');

        $export = Exports::request($user, $user);
        $export->refresh();
        $this->assertSame(Export::STATUS_READY, (int)$export->status, $export->error);
        $this->assertTrue($export->isDownloadable());

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($export->absolutePath()) === true);
        $account = json_decode($zip->getFromName('data/account.json'), true);
        $this->assertSame($user->username, $account['username']);
        $this->assertArrayNotHasKey('auth_key', $account);
        $this->assertStringContainsString('my own words', $zip->getFromName('data/content.json'));
        $this->assertStringContainsString('markdownEditorMode', $zip->getFromName('data/settings.json'));
        $this->assertNotFalse($zip->getFromName('index.html'));
        $zip->close();

        $this->assertCount(1, $this->rows('export', 'requested'));
        $this->assertCount(1, $this->rows('export', 'ready'));
    }

    public function testAPostWithATitleKeepsItsText(): void
    {
        $user = $this->becomeUser('User2');
        $post = new Post(Space::findOne(['id' => 1]), ['message' => 'the words under the title']);
        $this->assertTrue($post->save());
        $post->updateAttributes(['title' => 'A title']);
        $path = Yii::getAlias('@runtime/gdpr-tools-title.zip');
        Exporter::build($user, $path);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $rows = array_column(json_decode($zip->getFromName('data/content.json'), true), null, 'id');
        $zip->close();
        unlink($path);
        $this->assertSame('A title', $rows[$post->content->id]['title']);
        $this->assertSame('the words under the title', $rows[$post->content->id]['text']);
    }

    public function testTheUploadedFilesAreInThePackage(): void
    {
        $user = $this->becomeUser('User2');
        // Two names that differ only at the start: cut to a length, they
        // must not become the same file of the package.
        $long = str_repeat('n', 200) . '.txt';
        $stored = [];
        foreach (['first', 'second'] as $text) {
            $file = new File(['file_name' => $long, 'mime_type' => 'text/plain', 'size' => strlen($text)]);
            $this->assertTrue($file->save(false));
            $file->store->setContent($text);
            $stored[$file->id] = $text;
        }
        $path = Yii::getAlias('@runtime/gdpr-tools-files.zip');
        Exporter::build($user, $path);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $found = [];
        foreach (json_decode($zip->getFromName('data/files.json'), true) as $row) {
            if (isset($stored[$row['id']])) {
                $this->assertNotNull($row['in_package']);
                $this->assertStringEndsWith('.txt', $row['in_package']);
                $found[$row['id']] = $zip->getFromName($row['in_package']);
            }
        }
        $zip->close();
        unlink($path);
        $this->assertSame($stored, $found);
    }

    public function testWhatAKilledJobLeftIsDeleted(): void
    {
        $dir = $this->module()->storagePath();
        FileHelper::createDirectory($dir, 0700);
        $export = Exports::request(User::findOne(['username' => 'User2']));
        $export->refresh();
        // The rows of a section, and the temporary file of ZipArchive.
        $left = [$dir . '/part-abc', $dir . '/export-1-aa.zip.Xy12ab'];
        foreach ([...$left, $export->absolutePath(), $dir . '/part-running'] as $file) {
            touch($file, time() - ($file === $dir . '/part-running' ? 60 : 2 * 86400));
        }
        Exports::expire();

        foreach ($left as $file) {
            $this->assertFileDoesNotExist($file);
        }
        $this->assertFileExists($export->absolutePath());
        $this->assertFileExists($dir . '/part-running', 'A job may be writing it.');
        unlink($dir . '/part-running');
    }

    public function testAnAdministratorGetsAnExportOfTheirOwn(): void
    {
        $user = User::findOne(['username' => 'User2']);
        $admin = User::findOne(['username' => 'Admin']);
        $pending = new Export(['user_id' => $user->id, 'requested_by_user_id' => $user->id, 'created_at' => date('Y-m-d H:i:s'), 'status' => Export::STATUS_RUNNING]);
        $pending->save(false);

        // The one on its way belongs to the user: the administrator could
        // neither download it nor hear that it is ready.
        $export = Exports::request($user, $admin);
        $this->assertNotSame((int)$pending->id, (int)$export->id);
        $this->assertTrue(Exports::canDownload($export, $admin));
    }

    public function testAnAmbiguousNameIsSeen(): void
    {
        // A username may look like the e-mail of somebody else.
        $victim = User::findOne(['username' => 'User2']);
        $this->assertCount(1, Exports::findUsers($victim->email));
        User::findOne(['username' => 'User3'])->updateAttributes(['username' => $victim->email]);
        $this->assertCount(2, Exports::findUsers($victim->email), 'The callers refuse to choose.');
    }

    public function testEveryDataFileIsValidJsonAndNoPartIsLeft(): void
    {
        $user = $this->becomeUser('User2');
        foreach (['one', 'two', 'three'] as $text) {
            (new Post(Space::findOne(['id' => 1]), ['message' => $text]))->save();
        }
        $dir = Yii::getAlias('@runtime/gdpr-tools-test');
        @mkdir($dir, 0700, true);
        $path = $dir . '/package.zip';
        Exporter::build($user, $path);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_starts_with($name, 'data/')) {
                $this->assertNotNull(json_decode($zip->getFromName($name), true), $name . ' is valid JSON');
            }
        }
        $content = json_decode($zip->getFromName('data/content.json'), true);
        $zip->close();
        $mine = array_values(array_filter($content, static fn($row) => in_array($row['text'], ['one', 'two', 'three'], true)));
        $this->assertCount(3, $mine);
        $this->assertStringStartsWith('space: ', $mine[0]['where'], 'The container is named, from the batch query.');

        $this->assertSame(['package.zip'], array_values(array_diff(scandir($dir), ['.', '..'])), 'No part file outlives the package.');
        unlink($path);
    }

    public function testTheQueriesDoNotGrowWithTheContent(): void
    {
        $user = $this->becomeUser('User2');
        $space = Space::findOne(['id' => 1]);
        // Counted by the server ("Questions": the statements of this
        // session), not by the profiling of Yii, which the tests turn off.
        $questions = static fn(): int => (int)Yii::$app->db->createCommand("SHOW SESSION STATUS LIKE 'Questions'")->queryOne()['Value'];
        $queries = function () use ($user, $questions): int {
            $path = Yii::getAlias('@runtime/gdpr-tools-queries.zip');
            $before = $questions();
            Exporter::build($user, $path);
            $count = $questions() - $before;
            unlink($path);

            return $count;
        };
        (new Post($space, ['message' => 'first']))->save();
        $few = $queries();
        for ($i = 0; $i < 40; $i++) {
            (new Post($space, ['message' => 'post ' . $i]))->save();
        }
        $many = $queries();
        // One query per row would add at least 40 × 3; by batches the
        // count does not depend on the number of contents.
        $this->assertGreaterThan(0, $few, 'The queries are counted.');
        $this->assertLessThan(10, $many - $few, "$few queries with one post, $many with 41");
    }

    public function testALargeSectionDoesNotGrowTheMemory(): void
    {
        $dir = Yii::getAlias('@runtime/gdpr-tools-test');
        @mkdir($dir, 0700, true);
        $path = $dir . '/large.zip';
        $writer = new PackageWriter($path);
        $writer->section('large', 'Large');
        $writer->begin('large');
        $start = memory_get_usage();
        for ($i = 0; $i < 100000; $i++) {
            $writer->row(['id' => $i, 'text' => str_repeat('x', 100), 'created_at' => '2026-12-12 00:00:00']);
        }
        // About 15 MB of JSON: in memory, the growth would be of that order.
        $this->assertLessThan(1024 * 1024, memory_get_usage() - $start, 'The rows go to disk, not to memory.');
        $writer->close('t', 'i', []);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $this->assertCount(100000, json_decode($zip->getFromName('data/large.json'), true));
        $zip->close();
        unlink($path);
    }

    public function testOnlyTheOwnerOrTheRequestingAdminMayDownload(): void
    {
        $user = User::findOne(['username' => 'User2']);
        $admin = User::findOne(['username' => 'Admin']);
        $other = User::findOne(['username' => 'User3']);
        $export = Exports::request($user, $admin);

        $this->assertTrue(Exports::canDownload($export, $user));
        $this->assertTrue(Exports::canDownload($export, $admin));
        $this->assertFalse(Exports::canDownload($export, $other));
    }

    public function testAPendingRequestIsAnsweredWithTheSameExport(): void
    {
        $user = User::findOne(['username' => 'User2']);
        $first = Exports::request($user, $user);
        $again = Exports::request($user, $user);
        $this->assertSame((int)$first->id, (int)$again->id, 'Within the cooldown the ready export is the answer.');
    }

    public function testTheRetentionAppliesAlsoWhenTheAuditIsOff(): void
    {
        $old = new AuditEvent();
        $old->created_at = date('Y-m-d H:i:s', time() - (Purge::retentionDays() + 1) * 86400);
        $old->category = 'auth';
        $old->action = 'login';
        $old->actor_label = 'Old';
        $old->source = Audit::SOURCE_WEB;
        $old->subject_type = '';
        $old->subject_id = '';
        $old->subject_label = '';
        $this->assertTrue($old->save(false));

        $module = Yii::$app->getModule('gdpr-tools');
        $module->settings->set('auditEnabled', 0);
        $module->settings->set('lastPurgeAt', 0);
        try {
            $this->assertNotNull(Purge::run());
        } finally {
            $module->settings->set('auditEnabled', 1);
        }
        $this->assertNull(AuditEvent::findOne($old->id), 'Rows past their retention are purged though the recording is off.');
    }

    public function testExpiredPackagesAreDeletedAndTheRowStays(): void
    {
        $user = User::findOne(['username' => 'User2']);
        $export = Exports::request($user, $user);
        $export->refresh();
        $path = $export->absolutePath();
        $this->assertFileExists($path);

        $export->updateAttributes(['expires_at' => date('Y-m-d H:i:s', time() - 60)]);
        Purge::run(true);

        $this->assertFileDoesNotExist($path);
        $export->refresh();
        $this->assertSame(Export::STATUS_EXPIRED, (int)$export->status);
        $this->assertCount(1, $this->rows('export', 'expired'));
    }
}
