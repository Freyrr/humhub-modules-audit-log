<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\export\contributors;

use humhub\modules\content\components\ContentActiveRecord;
use humhub\modules\content\models\Content;
use humhub\modules\gdprTools\export\PackageWriter;
use humhub\modules\post\models\Post;
use humhub\modules\user\models\User;
use RuntimeException;
use Throwable;
use Yii;

/**
 * The posts and the other contents the user created, of every type
 * (posts, polls, wiki pages, events… whatever is a content of HumHub):
 * type, dates, where, visibility, and the text as the content describes
 * itself. The deleted contents still in the trash are included, marked:
 * they are still stored.
 *
 * Read by batches: per batch one query for the containers and one per kind
 * of content, never one per row — the accounts with the most content are
 * the ones that need the export most.
 */
class ContentContributor extends BaseContributor
{
    public function getId(): string
    {
        return 'content';
    }

    public function getLabel(): string
    {
        return Yii::t('GdprToolsModule.base', 'Posts and other content');
    }

    public function collect(User $user, PackageWriter $writer): void
    {
        $unreadable = 0;
        $writer->begin('content');
        $query = Content::find()->where(['created_by' => $user->id])->orderBy(['id' => SORT_ASC]);
        foreach ($query->batch(self::BATCH) as $batch) {
            /** @var Content[] $batch */
            $where = self::containerNames(array_map(static fn(Content $c) => $c->contentcontainer_id, $batch));
            $models = self::models($batch);
            foreach ($batch as $content) {
                $row = [
                    'id' => (int)$content->id,
                    'guid' => $content->guid,
                    'type' => self::shortType($content->object_model),
                    'created_at' => $content->created_at,
                    'updated_at' => $content->updated_at,
                    'visibility' => (int)$content->visibility === Content::VISIBILITY_PUBLIC ? 'public' : 'private',
                    'state' => (int)$content->state === Content::STATE_DELETED ? 'deleted' : ((int)$content->state === Content::STATE_PUBLISHED ? 'published' : 'draft'),
                    'where' => $where[(int)$content->contentcontainer_id] ?? '',
                    'title' => null,
                    'text' => null,
                ];
                $model = $models[$content->object_model][(int)$content->object_id] ?? null;
                try {
                    if (!$model instanceof ContentActiveRecord) {
                        throw new RuntimeException('record not found');
                    }
                    if ($model instanceof Post) {
                        // The description of a post with a title is the title
                        // alone: the words of the user are in the message.
                        $row['title'] = (string)$model->title === '' ? null : $model->title;
                        $row['text'] = (string)$model->message;
                    } else {
                        $row['text'] = (string)$model->getContentDescription();
                    }
                } catch (Throwable $e) {
                    $unreadable++;
                    Yii::warning('Export: content ' . $content->id . ' unreadable: ' . $e->getMessage(), 'gdpr-tools');
                }
                $writer->row($row);
            }
        }
        $writer->end();
        if ($unreadable > 0) {
            $writer->note(Yii::t('GdprToolsModule.base', 'The text of {count} contents could not be read (their module may be disabled): their dates and types are included.', ['count' => $unreadable]));
        }
    }

    /**
     * The records of a batch, one query per kind of content.
     *
     * @param Content[] $batch
     * @return array<string, array<int, ContentActiveRecord>> class => id => record
     */
    private static function models(array $batch): array
    {
        $ids = [];
        foreach ($batch as $content) {
            $ids[(string)$content->object_model][] = (int)$content->object_id;
        }
        $models = [];
        foreach ($ids as $class => $list) {
            try {
                if (!is_subclass_of($class, ContentActiveRecord::class)) {
                    continue;
                }
                $models[$class] = $class::find()->where([$class::tableName() . '.id' => array_unique($list)])->indexBy('id')->all();
            } catch (Throwable $e) {
                // The module of this kind of content is disabled or broken:
                // its rows are exported without the text.
                Yii::warning('Export: content of type ' . $class . ' unreadable: ' . $e->getMessage(), 'gdpr-tools');
            }
        }

        return $models;
    }
}
