<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\models;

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
        ];
    }

    /**
     * The query of the rows, newest first. An invalid filter is dropped,
     * never applied half: the page says which one.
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

        return $query;
    }

    /** The filters as query parameters, for the links (pages, CSV). */
    public function params(): array
    {
        return array_filter([
            'from' => $this->from, 'to' => $this->to, 'category' => $this->category,
            'actor' => $this->actor, 'subject' => $this->subject,
        ], static fn($v) => $v !== null && $v !== '');
    }
}
