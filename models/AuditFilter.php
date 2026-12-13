<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\models;

use humhub\modules\gdprTools\services\Audit;
use humhub\modules\space\models\Space;
use yii\base\Model;
use yii\db\ActiveQuery;

/**
 * The filters of the audit log page: period, category, actor, subject.
 * Read from the query string, so that a filtered view is a link.
 */
class AuditFilter extends Model
{
    public $from;
    public $to;
    public $category;
    public $actor;
    public $subject;
    /** Show also the rows removed together with a deleted space. */
    public $cascades;
    /** Only the rows removed together with this space (its id). */
    public $withSpace;

    public function formName()
    {
        return '';
    }

    public function rules()
    {
        return [
            [['from', 'to'], 'date', 'format' => 'php:Y-m-d'],
            ['category', 'in', 'range' => array_keys(AuditEvent::categoryLabels())],
            [['actor', 'subject'], 'string', 'max' => 100],
            [['actor', 'subject'], 'trim'],
            ['cascades', 'boolean'],
            ['withSpace', 'integer', 'min' => 1],
        ];
    }

    /**
     * Whether the rows that are the consequence of the deletion of a space
     * are left out: the page shows the decision, says how many rows it
     * does not show, and opens them on request (docs/DESIGN.md, "The
     * cascades of a deletion").
     */
    public function hidesCascades(): bool
    {
        return !$this->cascades && !$this->withSpaceId();
    }

    private function withSpaceId(): int
    {
        return $this->hasErrors('withSpace') ? 0 : (int)$this->withSpace;
    }

    /**
     * The rows the page leaves out, counted with the same filters.
     */
    public function hiddenCount(): int
    {
        return $this->hidesCascades() ? (int)$this->query()->andWhere(self::cascadeCondition())->count() : 0;
    }

    /** The rows of the page: query() without the cascades, unless asked. */
    public function pageQuery(): ActiveQuery
    {
        $query = $this->query();

        return $this->hidesCascades() ? $query->andWhere(['or', ['details' => null], ['not', self::cascadeCondition()]]) : $query;
    }

    /**
     * The marked rows. Matched as text and not with the JSON functions: a
     * damaged value must not make the page fail (MySQL refuses the whole
     * query). Inside a JSON value the quotes are escaped, so this pattern
     * only ever matches the key itself.
     */
    private static function cascadeCondition(): array
    {
        return ['like', 'details', '"cascade":'];
    }

    /**
     * The query of the rows, newest first, the cascades included. An
     * invalid filter is dropped, never applied half: the page says which
     * one.
     */
    public function query(): ActiveQuery
    {
        $this->validate();
        $query = AuditEvent::find()->orderBy(['id' => SORT_DESC]);
        if ($this->from && !$this->hasErrors('from')) {
            $query->andWhere(['>=', 'created_at', $this->from . ' 00:00:00']);
        }
        if ($this->to && !$this->hasErrors('to')) {
            $query->andWhere(['<=', 'created_at', $this->to . ' 23:59:59']);
        }
        if ($this->category && !$this->hasErrors('category')) {
            $query->andWhere(['category' => $this->category]);
        }
        if ($this->actor !== null && $this->actor !== '' && !$this->hasErrors('actor')) {
            $query->andWhere(['like', 'actor_label', $this->actor]);
        }
        if ($this->subject !== null && $this->subject !== '' && !$this->hasErrors('subject')) {
            $query->andWhere(['or', ['like', 'subject_label', $this->subject], ['subject_id' => $this->subject]]);
        }

        if ($this->withSpaceId()) {
            $query->andWhere(self::cascadeCondition())->andWhere(['or',
                ['subject_type' => 'space', 'subject_id' => (string)$this->withSpaceId()],
                ['like', 'details', '"' . Audit::containerKey(Space::class, $this->withSpaceId()) . '"'],
            ]);
        }

        return $query;
    }

    /** The filters as query parameters, for the links (pages, CSV). */
    public function params(): array
    {
        return array_filter([
            'from' => $this->from, 'to' => $this->to, 'category' => $this->category,
            'actor' => $this->actor, 'subject' => $this->subject,
            'cascades' => $this->cascades ? 1 : null, 'withSpace' => $this->withSpaceId() ?: null,
        ], static fn($v) => $v !== null && $v !== '');
    }
}
