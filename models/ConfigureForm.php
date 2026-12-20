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
    }

    public function rules()
    {
        return [
            ['auditRetentionDays', 'required'],
            ['auditRetentionDays', 'integer', 'min' => Module::MIN_AUDIT_RETENTION_DAYS, 'max' => Module::MAX_AUDIT_RETENTION_DAYS],
            ['auditEnabled', 'boolean'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'auditEnabled' => Yii::t('AuditLogModule.base', 'Keep the audit log'),
            'auditRetentionDays' => Yii::t('AuditLogModule.base', 'Keep the audit log for'),
        ];
    }

    public function attributeHints()
    {
        return [
            'auditRetentionDays' => Yii::t('AuditLogModule.base', 'The audit log is personal data too: write the time you choose in your privacy policy.'),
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
        // Recorded before it may be switched off: the last row of a log
        // says that it was stopped, and by whom.
        if ((int)$settings->get('auditEnabled', 1) === 1 && !$this->auditEnabled) {
            Audit::record('audit', 'disabled');
        }
        $settings->set('auditEnabled', $this->auditEnabled ? 1 : 0);
        $settings->set('auditRetentionDays', (int)$this->auditRetentionDays);

        return true;
    }
}
