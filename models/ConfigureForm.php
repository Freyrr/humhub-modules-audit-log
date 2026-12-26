<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\auditLog\models;

use humhub\modules\auditLog\Module;
use humhub\modules\auditLog\services\Audit;
use Yii;
use yii\base\Model;

/**
 * The settings of the module page.
 */
class ConfigureForm extends Model
{
    public $auditEnabled;
    public $auditRetentionDays;
    public $authRetentionDays;

    private Module $module;

    public function __construct(Module $module, $config = [])
    {
        $this->module = $module;
        parent::__construct($config);
    }

    public function init()
    {
        parent::init();
        $settings = $this->module->settings;
        $this->auditEnabled = (int)$settings->get('auditEnabled', 1);
        $this->auditRetentionDays = (int)$settings->get('auditRetentionDays', Module::DEFAULT_AUDIT_RETENTION_DAYS);
        $this->authRetentionDays = (int)$settings->get('authRetentionDays', 0);
    }

    public function rules()
    {
        return [
            ['auditRetentionDays', 'required'],
            ['auditRetentionDays', 'integer', 'min' => Module::MIN_AUDIT_RETENTION_DAYS, 'max' => Module::MAX_AUDIT_RETENTION_DAYS],
            ['auditEnabled', 'boolean'],
            ['authRetentionDays', 'default', 'value' => 0],
            ['authRetentionDays', 'integer', 'min' => 0, 'max' => Module::MAX_AUDIT_RETENTION_DAYS],
            ['authRetentionDays', function ($attribute) {
                $days = (int)$this->$attribute;
                if ($days !== 0 && $days < Module::MIN_AUTH_RETENTION_DAYS) {
                    $this->addError($attribute, Yii::t('AuditLogModule.base', 'At least {n} days, or 0 to keep them as long as the rest of the log.', ['n' => Module::MIN_AUTH_RETENTION_DAYS]));
                }
            }],
        ];
    }

    public function attributeLabels()
    {
        return [
            'auditEnabled' => Yii::t('AuditLogModule.base', 'Keep the audit log'),
            'auditRetentionDays' => Yii::t('AuditLogModule.base', 'Keep the audit log for'),
            'authRetentionDays' => Yii::t('AuditLogModule.base', 'Keep the sign-ins for'),
        ];
    }

    public function attributeHints()
    {
        return [
            'auditRetentionDays' => Yii::t('AuditLogModule.base', 'The audit log is personal data too: write the time you choose in your privacy policy.'),
            'authRetentionDays' => Yii::t('AuditLogModule.base', 'Sign-ins, sign-outs and failed sign-ins are most of the log and say when each member comes and goes: you can keep them for less time. 0 keeps them as long as the rest; a longer time than the rest has no effect.'),
        ];
    }

    /**
     * Saves; the switch of the recording is itself recorded in the audit
     * log by the listener of the settings (this is a web request).
     */
    public function save(): bool
    {
        if (!$this->validate()) {
            return false;
        }
        $settings = $this->module->settings;
        $wasEnabled = (int)$settings->get('auditEnabled', 1) === 1;
        // Recorded before it may be switched off: the last row of a log
        // says that it was stopped, and by whom.
        if ($wasEnabled && !$this->auditEnabled) {
            Audit::record('audit', 'disabled');
        }
        $settings->set('auditEnabled', $this->auditEnabled ? 1 : 0);
        // And after it is switched on again: the first row of the new
        // stretch says who started it. The gap in between is visible.
        if (!$wasEnabled && $this->auditEnabled) {
            Audit::record('audit', 'enabled');
        }
        $settings->set('auditRetentionDays', (int)$this->auditRetentionDays);
        $settings->set('authRetentionDays', (int)$this->authRetentionDays);

        return true;
    }
}
