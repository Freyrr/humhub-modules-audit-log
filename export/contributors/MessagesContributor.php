<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\export\contributors;

use humhub\modules\gdprTools\export\PackageWriter;
use humhub\modules\user\models\User;
use Yii;
use yii\db\Query;

/**
 * The private messages of the mail module.
 *
 * Only the messages the user wrote, with the context of each conversation
 * (title, date, participants): the messages of the other participants are
 * personal data of other people, and the right to data portability must
 * not adversely affect the rights of others (art. 20(4) GDPR). Tables of
 * the mail module, verified: message, message_entry (type 0 = a message),
 * user_message.
 */
class MessagesContributor extends BaseContributor
{
    private const TYPE_MESSAGE = 0;

    public function getId(): string
    {
        return 'messages';
    }

    public function getLabel(): string
    {
        return Yii::t('GdprToolsModule.base', 'Private messages');
    }

    public function isAvailable(): bool
    {
        return Yii::$app->hasModule('mail') && self::tableExists('message_entry') && self::tableExists('user_message');
    }

    public function getUnavailableReason(): string
    {
        return Yii::t('GdprToolsModule.base', 'The messages module is not installed.');
    }

    public function collect(User $user, PackageWriter $writer): void
    {
        $query = (new Query())
            ->select(['message.id', 'message.title', 'message.created_at'])
            ->from('user_message')
            ->innerJoin('message', 'message.id = user_message.message_id')
            ->where(['user_message.user_id' => $user->id])
            ->orderBy(['message.id' => SORT_ASC]);
        $writer->begin('conversations');
        foreach ($query->batch(self::BATCH) as $batch) {
            // The participants and their names of a whole batch: two
            // queries, not two per conversation.
            $participants = [];
            $pairs = (new Query())->select(['message_id', 'user_id'])->from('user_message')
                ->where(['message_id' => array_column($batch, 'id')])->all();
            foreach ($pairs as $pair) {
                $participants[(int)$pair['message_id']][] = (int)$pair['user_id'];
            }
            $names = self::userNames(array_column($pairs, 'user_id'));
            foreach ($batch as $row) {
                $writer->row([
                    'id' => (int)$row['id'],
                    'title' => $row['title'],
                    'created_at' => $row['created_at'],
                    'participants' => array_map(static fn($id) => $names[$id], $participants[(int)$row['id']] ?? []),
                ]);
            }
        }
        $writer->end();

        $query = (new Query())
            ->select(['message_id', 'content', 'created_at'])
            ->from('message_entry')
            ->where(['user_id' => $user->id, 'type' => self::TYPE_MESSAGE])
            ->orderBy(['id' => SORT_ASC]);
        $writer->begin('messages_written');
        foreach ($query->each(self::BATCH) as $row) {
            $writer->row(['conversation' => (int)$row['message_id'], 'text' => $row['content'], 'created_at' => $row['created_at']]);
        }
        $writer->end();
        $writer->note(Yii::t('GdprToolsModule.base', 'Only the messages you wrote: the messages of the other participants are their personal data.'));
    }
}
