<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\auditLog\models;

use humhub\components\ActiveRecord;
use humhub\modules\auditLog\services\Audit;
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
 * @property string|null $cascade_of the deletion this row is the consequence
 *           of (Audit::CASCADE_SPACE), also in details.cascade
 */
class AuditEvent extends ActiveRecord
{
    public static function tableName()
    {
        return 'audit_log_event';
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
            Audit::SOURCE_WEB => Yii::t('AuditLogModule.base', 'web'),
            Audit::SOURCE_API => Yii::t('AuditLogModule.base', 'API'),
            Audit::SOURCE_QUEUE => Yii::t('AuditLogModule.base', 'background job'),
            default => Yii::t('AuditLogModule.base', 'console'),
        };
    }

    /**
     * @return array<string, string> category => label, for the filter
     */
    public static function categoryLabels(): array
    {
        return [
            'auth' => Yii::t('AuditLogModule.base', 'Sign-ins'),
            'user' => Yii::t('AuditLogModule.base', 'Users'),
            'content' => Yii::t('AuditLogModule.base', 'Content'),
            'space' => Yii::t('AuditLogModule.base', 'Spaces'),
            'membership' => Yii::t('AuditLogModule.base', 'Memberships'),
            'group' => Yii::t('AuditLogModule.base', 'Groups'),
            'permission' => Yii::t('AuditLogModule.base', 'Permissions'),
            'settings' => Yii::t('AuditLogModule.base', 'Settings'),
            'module' => Yii::t('AuditLogModule.base', 'Modules'),
            'audit' => Yii::t('AuditLogModule.base', 'Audit log'),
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
            'login' => Yii::t('AuditLogModule.base', 'signed in'),
            'logout' => Yii::t('AuditLogModule.base', 'signed out'),
            'login_failed' => Yii::t('AuditLogModule.base', 'sign-in failed'),
            'created' => Yii::t('AuditLogModule.base', 'created'),
            'updated' => Yii::t('AuditLogModule.base', 'changed'),
            'changed' => Yii::t('AuditLogModule.base', 'changed'),
            'stored' => Yii::t('AuditLogModule.base', 'set for the first time'),
            'approved' => Yii::t('AuditLogModule.base', 'approved'),
            'enabled' => Yii::t('AuditLogModule.base', 'enabled'),
            'disabled' => Yii::t('AuditLogModule.base', 'disabled'),
            'deactivated' => Yii::t('AuditLogModule.base', 'deactivated'),
            // A soft-deleted content is in the trash and can be restored; a
            // soft-deleted user cannot: the account is anonymised and only
            // the contributions stay (User::softDelete()).
            'soft_deleted' => $this->category === 'user'
                ? Yii::t('AuditLogModule.base', 'deleted, contributions kept')
                : Yii::t('AuditLogModule.base', 'deleted (recoverable)'),
            'password_changed' => Yii::t('AuditLogModule.base', 'password changed'),
            'deleted' => Yii::t('AuditLogModule.base', 'deleted'),
            'deletion_requested' => Yii::t('AuditLogModule.base', 'deletion requested'),
            'impersonation_started' => Yii::t('AuditLogModule.base', 'impersonation started'),
            'impersonation_ended' => Yii::t('AuditLogModule.base', 'impersonation ended'),
            'restored' => Yii::t('AuditLogModule.base', 'restored'),
            'archived' => Yii::t('AuditLogModule.base', 'archived'),
            'unarchived' => Yii::t('AuditLogModule.base', 'unarchived'),
            'invited' => Yii::t('AuditLogModule.base', 'invited'),
            'applied' => Yii::t('AuditLogModule.base', 'applied'),
            'added' => Yii::t('AuditLogModule.base', 'added'),
            'joined' => Yii::t('AuditLogModule.base', 'joined'),
            'role_changed' => Yii::t('AuditLogModule.base', 'role changed'),
            'removed' => Yii::t('AuditLogModule.base', 'removed'),
            'exported' => Yii::t('AuditLogModule.base', 'downloaded as CSV'),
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
            'user' => Yii::t('AuditLogModule.base', 'user'),
            'space' => Yii::t('AuditLogModule.base', 'space'),
            'content' => Yii::t('AuditLogModule.base', 'content'),
            'membership' => Yii::t('AuditLogModule.base', 'membership'),
            'module' => Yii::t('AuditLogModule.base', 'module'),
            'group' => Yii::t('AuditLogModule.base', 'group'),
            'permission_default' => Yii::t('AuditLogModule.base', 'default permissions'),
            'setting' => Yii::t('AuditLogModule.base', 'setting'),
            'container_setting' => Yii::t('AuditLogModule.base', 'setting'),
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
