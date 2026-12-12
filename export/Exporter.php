<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\export;

use humhub\modules\gdprTools\export\contributors\AccountContributor;
use humhub\modules\gdprTools\export\contributors\AuditContributor;
use humhub\modules\gdprTools\export\contributors\CommentsContributor;
use humhub\modules\gdprTools\export\contributors\ContentContributor;
use humhub\modules\gdprTools\export\contributors\FilesContributor;
use humhub\modules\gdprTools\export\contributors\LikesContributor;
use humhub\modules\gdprTools\export\contributors\MessagesContributor;
use humhub\modules\gdprTools\export\contributors\RelationsContributor;
use humhub\modules\gdprTools\export\contributors\SettingsContributor;
use humhub\modules\user\models\User;
use Throwable;
use Yii;
use yii\base\Event;

/**
 * Assembles the package of an export from the registry of contributors.
 *
 * Other modules add their sections by listening to
 * EVENT_COLLECT_CONTRIBUTORS (class-level event on this class) and
 * appending an ExportContributor to $event->contributors.
 */
class Exporter
{
    public const EVENT_COLLECT_CONTRIBUTORS = 'collectContributors';

    /**
     * The contributors, core first, then those of the other modules.
     *
     * @return ExportContributor[]
     */
    public static function contributors(): array
    {
        $event = new ContributorsEvent(['contributors' => [
            new AccountContributor(),
            new SettingsContributor(),
            new ContentContributor(),
            new CommentsContributor(),
            new LikesContributor(),
            new FilesContributor(),
            new RelationsContributor(),
            new MessagesContributor(),
            new AuditContributor(),
        ]]);
        try {
            Event::trigger(self::class, self::EVENT_COLLECT_CONTRIBUTORS, $event);
        } catch (Throwable $e) {
            Yii::error('Export: a module failed to add its contributors: ' . $e->getMessage(), 'gdpr-tools');
        }

        return array_values(array_filter($event->contributors, static fn($c) => $c instanceof ExportContributor));
    }

    /**
     * Writes the package of a user at $path.
     *
     * @return array the sections written (PackageWriter::sections())
     */
    public static function build(User $user, string $path): array
    {
        $writer = new PackageWriter($path);
        $missing = [];
        foreach (self::contributors() as $contributor) {
            if (!$contributor->isAvailable()) {
                $missing[$contributor->getLabel()] = $contributor->getUnavailableReason();
                continue;
            }
            $writer->section($contributor->getId(), $contributor->getLabel());
            try {
                $contributor->collect($user, $writer);
                $writer->end();
            } catch (Throwable $e) {
                $writer->abort();
                Yii::error('Export: section ' . $contributor->getId() . ' failed: ' . $e->getMessage(), 'gdpr-tools');
                $writer->fail(Yii::t('GdprToolsModule.base', 'an error occurred, the administrators can find it in the log'));
            }
        }
        $writer->close(
            Yii::t('GdprToolsModule.base', 'Your personal data on {platform}', ['platform' => Yii::$app->name]),
            Yii::t('GdprToolsModule.base', 'Export of the account {username}, prepared on {date}.', [
                'username' => $user->username,
                'date' => Yii::$app->formatter->asDatetime(time(), 'long'),
            ]),
            $missing,
        );

        return $writer->sections();
    }
}
