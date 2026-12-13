<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\models;

use humhub\components\ActiveRecord;
use humhub\modules\gdprTools\services\Audit;
use Yii;

/**
 * One row of the audit trail.
 *
 * @property int $id
 * @property string $created_at
 * @property string $category
 * @property string $action
 * @property int|null $actor_user_id
 * @property string $actor_label
 * @property int $source
 * @property string $subject_type
 * @property string $subject_id
 * @property string $subject_label
 * @property string|null $details
 */
class AuditEvent extends ActiveRecord
{
    public static function tableName()
    {
        return 'gdpr_tools_audit_event';
    }

    /**
     * The details as an array; a damaged value reads as no details.
     */
    public function getDetailsArray(): array
    {
        if ($this->details === null || $this->details === '') {
            return [];
        }
        $details = json_decode($this->details, true);

        return is_array($details) ? $details : [];
    }

    public static function sourceLabel(int $source): string
    {
        return match ($source) {
            Audit::SOURCE_WEB => Yii::t('GdprToolsModule.base', 'web'),
            Audit::SOURCE_API => Yii::t('GdprToolsModule.base', 'API'),
            Audit::SOURCE_QUEUE => Yii::t('GdprToolsModule.base', 'background job'),
            default => Yii::t('GdprToolsModule.base', 'console'),
        };
    }

    /**
     * @return array<string, string> category => label, for the filter
     */
    public static function categoryLabels(): array
    {
        return [
            'auth' => Yii::t('GdprToolsModule.base', 'Sign-ins'),
            'user' => Yii::t('GdprToolsModule.base', 'Users'),
            'content' => Yii::t('GdprToolsModule.base', 'Content'),
            'space' => Yii::t('GdprToolsModule.base', 'Spaces'),
            'membership' => Yii::t('GdprToolsModule.base', 'Memberships'),
            'settings' => Yii::t('GdprToolsModule.base', 'Settings'),
            'module' => Yii::t('GdprToolsModule.base', 'Modules'),
            'export' => Yii::t('GdprToolsModule.base', 'Data exports'),
            'audit' => Yii::t('GdprToolsModule.base', 'Audit log'),
        ];
    }

    public const CSV_HEADER = ['time', 'category', 'action', 'actor_id', 'actor', 'source', 'subject_type', 'subject_id', 'subject', 'details'];

    /**
     * The row as CSV cells, every text cell neutralized (csvCell()).
     */
    public function csvRow(): array
    {
        return array_map([self::class, 'csvCell'], [
            $this->created_at, $this->category, $this->action, $this->actor_user_id, $this->actor_label,
            self::sourceLabel((int)$this->source), $this->subject_type, $this->subject_id, $this->subject_label,
            $this->detailsText(),
        ]);
    }

    /**
     * A cell a spreadsheet cannot run (CSV injection, OWASP). The labels
     * carry names typed by users — HumHub only trims first and last names,
     * so a user may be called =HYPERLINK(...) — and the CSV exists to be
     * opened in a spreadsheet by a system administrator, the most
     * privileged reader of the platform. A text starting with = + - @ tab
     * or carriage return is prefixed with an apostrophe, the mark the
     * spreadsheets read as "this is text". Integers stay numbers.
     */
    public static function csvCell($value)
    {
        if ($value === null || is_int($value)) {
            return $value;
        }
        $value = (string)$value;

        return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false ? "'" . $value : $value;
    }

    /**
     * The action as the reader says it. The stored code stays English and
     * stable (filters, CSV, scripts); the page translates it. A code not
     * listed here — written by a future version, or by another module
     * through Audit::record() — is shown as it is, never hidden.
     */
    public function actionLabel(): string
    {
        $labels = [
            'login' => Yii::t('GdprToolsModule.base', 'signed in'),
            'logout' => Yii::t('GdprToolsModule.base', 'signed out'),
            'created' => Yii::t('GdprToolsModule.base', 'created'),
            'updated' => Yii::t('GdprToolsModule.base', 'changed'),
            'changed' => Yii::t('GdprToolsModule.base', 'changed'),
            'approved' => Yii::t('GdprToolsModule.base', 'approved'),
            'enabled' => Yii::t('GdprToolsModule.base', 'enabled'),
            'disabled' => Yii::t('GdprToolsModule.base', 'disabled'),
            'deactivated' => Yii::t('GdprToolsModule.base', 'deactivated'),
            'soft_deleted' => Yii::t('GdprToolsModule.base', 'deleted (recoverable)'),
            'deleted' => Yii::t('GdprToolsModule.base', 'deleted'),
            'deletion_requested' => Yii::t('GdprToolsModule.base', 'deletion requested'),
            'impersonation_started' => Yii::t('GdprToolsModule.base', 'impersonation started'),
            'impersonation_ended' => Yii::t('GdprToolsModule.base', 'impersonation ended'),
            'restored' => Yii::t('GdprToolsModule.base', 'restored'),
            'archived' => Yii::t('GdprToolsModule.base', 'archived'),
            'unarchived' => Yii::t('GdprToolsModule.base', 'unarchived'),
            'invited' => Yii::t('GdprToolsModule.base', 'invited'),
            'applied' => Yii::t('GdprToolsModule.base', 'applied'),
            'added' => Yii::t('GdprToolsModule.base', 'added'),
            'joined' => Yii::t('GdprToolsModule.base', 'joined'),
            'role_changed' => Yii::t('GdprToolsModule.base', 'role changed'),
            'removed' => Yii::t('GdprToolsModule.base', 'removed'),
            'exported' => Yii::t('GdprToolsModule.base', 'downloaded as CSV'),
            'requested' => Yii::t('GdprToolsModule.base', 'requested'),
            'requested_by_admin' => Yii::t('GdprToolsModule.base', 'requested by an administrator'),
            'ready' => Yii::t('GdprToolsModule.base', 'ready'),
            'failed' => Yii::t('GdprToolsModule.base', 'failed'),
            'downloaded' => Yii::t('GdprToolsModule.base', 'downloaded'),
            'expired' => Yii::t('GdprToolsModule.base', 'expired'),
        ];

        return $labels[$this->action] ?? str_replace('_', ' ', (string)$this->action);
    }

    /**
     * The kind of the subject as the reader says it; unknown kinds as
     * stored.
     */
    public function subjectTypeLabel(): string
    {
        $labels = [
            'user' => Yii::t('GdprToolsModule.base', 'user'),
            'space' => Yii::t('GdprToolsModule.base', 'space'),
            'content' => Yii::t('GdprToolsModule.base', 'content'),
            'membership' => Yii::t('GdprToolsModule.base', 'membership'),
            'module' => Yii::t('GdprToolsModule.base', 'module'),
            'setting' => Yii::t('GdprToolsModule.base', 'setting'),
            'container_setting' => Yii::t('GdprToolsModule.base', 'setting'),
            'export' => Yii::t('GdprToolsModule.base', 'export'),
        ];

        return $labels[$this->subject_type] ?? (string)$this->subject_type;
    }

    /**
     * A readable sentence of the details, for the page and the CSV: the
     * facts the row carries, never more than it stored.
     */
    public function detailsText(): string
    {
        $parts = [];
        foreach ($this->getDetailsArray() as $key => $value) {
            if (is_array($value)) {
                $value = isset($value['from'], $value['to']) || array_key_exists('from', $value)
                    ? self::scalar($value['from'] ?? null) . ' → ' . self::scalar($value['to'] ?? null)
                    : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } else {
                $value = self::scalar($value);
            }
            $parts[] = $key . ': ' . $value;
        }

        return implode('; ', $parts);
    }

    /**
     * How many rows were removed together with this space, when this is the
     * deletion of one: the page folds them under this row.
     */
    public function cascadeCount(): int
    {
        if ($this->category !== 'space' || $this->action !== 'deleted') {
            return 0;
        }
        $details = $this->getDetailsArray();

        return (int)($details['memberships'] ?? 0) + (int)($details['contents'] ?? 0);
    }

    private static function scalar($value): string
    {
        return match (true) {
            $value === null => '∅',
            is_bool($value) => $value ? 'true' : 'false',
            default => (string)$value,
        };
    }
}
