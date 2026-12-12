<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\export\contributors;

use humhub\modules\content\models\ContentContainer;
use humhub\modules\gdprTools\export\ExportContributor;
use humhub\modules\user\models\User;
use Throwable;
use Yii;
use yii\db\ActiveRecord;
use yii\db\Query;

/**
 * Defaults of the core contributors: always available, and the helpers
 * they share.
 */
abstract class BaseContributor implements ExportContributor
{
    /** Rows read per query: an export of a large account must not load it all. */
    protected const BATCH = 500;

    public function isAvailable(): bool
    {
        return true;
    }

    public function getUnavailableReason(): string
    {
        return '';
    }

    /** Whether a table exists, for the sections of the optional modules. */
    protected static function tableExists(string $table): bool
    {
        return Yii::$app->db->schema->getTableSchema($table, true) !== null;
    }

    /** The class name without namespace, lowercased: "post", "space". */
    protected static function shortType(?string $class): string
    {
        return $class === null || $class === '' ? '' : strtolower(substr(strrchr('\\' . $class, '\\'), 1));
    }

    protected static function userName(?int $id): string
    {
        return $id === null ? '' : self::userNames([$id])[$id];
    }

    /**
     * Display names of many users in one query (with their profiles, which
     * the display name reads): a section never asks once per row. A user
     * that no longer exists is "#id".
     *
     * @return array<int, string> id => name
     */
    protected static function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $names = [];
        if ($ids !== []) {
            foreach (User::find()->with('profile')->where(['user.id' => $ids])->all() as $user) {
                $names[(int)$user->id] = (string)$user->displayName;
            }
        }
        foreach ($ids as $id) {
            $names[$id] ??= '#' . $id;
        }

        return $names;
    }

    /**
     * "space: Name" of many content containers: one query for the
     * containers and one per kind of owner (spaces, users).
     *
     * @return array<int, string> contentcontainer id => "type: name"
     */
    protected static function containerNames(array $containerIds): array
    {
        $containerIds = array_values(array_unique(array_filter(array_map('intval', $containerIds))));
        if ($containerIds === []) {
            return [];
        }
        $byClass = [];
        $rows = (new Query())->select(['id', 'class', 'pk'])->from(ContentContainer::tableName())->where(['id' => $containerIds])->all();
        foreach ($rows as $row) {
            $byClass[(string)$row['class']][(int)$row['pk']] = (int)$row['id'];
        }
        $names = [];
        foreach ($byClass as $class => $pks) {
            try {
                if (!is_subclass_of($class, ActiveRecord::class)) {
                    continue;
                }
                $query = $class::find()->where([$class::tableName() . '.id' => array_keys($pks)]);
                if ($class === User::class) {
                    $query->with('profile');
                }
                foreach ($query->all() as $owner) {
                    $names[$pks[(int)$owner->id]] = self::shortType($class) . ': ' . $owner->getDisplayName();
                }
            } catch (Throwable $e) {
                // A kind of container whose module is gone: its names stay
                // empty, the rows are still exported.
                Yii::warning('Export: containers ' . $class . ' unreadable: ' . $e->getMessage(), 'gdpr-tools');
            }
        }

        return $names;
    }
}
