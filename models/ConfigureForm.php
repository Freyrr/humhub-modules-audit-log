<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\models;

use humhub\modules\gdprTools\Module;
use humhub\modules\gdprTools\services\Audit;
use Yii;
use yii\base\Model;

/**
 * The settings of the module page.
 */
class ConfigureForm extends Model
{
    public $auditEnabled;
    public $exportEnabled;
    public $exportSelfService;
    public $auditRetentionDays;
    public $exportExpiryDays;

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
        $this->exportEnabled = (int)$settings->get('exportEnabled', 1);
        $this->exportSelfService = (int)$settings->get('exportSelfService', 1);
        $this->auditRetentionDays = (int)$settings->get('auditRetentionDays', Module::DEFAULT_AUDIT_RETENTION_DAYS);
        $this->exportExpiryDays = (int)$settings->get('exportExpiryDays', Module::DEFAULT_EXPORT_EXPIRY_DAYS);
    }

    public function rules()
    {
        return [
            [['auditRetentionDays', 'exportExpiryDays'], 'required'],
            ['auditRetentionDays', 'integer', 'min' => Module::MIN_AUDIT_RETENTION_DAYS, 'max' => Module::MAX_AUDIT_RETENTION_DAYS],
            ['exportExpiryDays', 'integer', 'min' => Module::MIN_EXPORT_EXPIRY_DAYS, 'max' => Module::MAX_EXPORT_EXPIRY_DAYS],
            [['auditEnabled', 'exportEnabled', 'exportSelfService'], 'boolean'],
        ];
    }

    public function attributeLabels()
    {
        return [
            'auditEnabled' => Yii::t('GdprToolsModule.base', 'Keep the audit log'),
            'exportEnabled' => Yii::t('GdprToolsModule.base', 'Offer the export of the personal data'),
            'exportSelfService' => Yii::t('GdprToolsModule.base', 'The users can ask for their export on their own'),
            'auditRetentionDays' => Yii::t('GdprToolsModule.base', 'Keep the audit log for'),
            'exportExpiryDays' => Yii::t('GdprToolsModule.base', 'An export can be downloaded for'),
        ];
    }

    public function attributeHints()
    {
        return [
            'auditRetentionDays' => Yii::t('GdprToolsModule.base', 'The audit log is personal data too: write the time you choose in your privacy policy.'),
            'exportExpiryDays' => Yii::t('GdprToolsModule.base', 'Then the file is deleted: it is a copy of personal data.'),
            'exportSelfService' => Yii::t('GdprToolsModule.base', 'Off: only the administrators start an export, answering a request of the user.'),
        ];
    }

    /**
     * Saves; the switches of the subsystems are themselves recorded in the
     * audit log by the listener of the settings (this is a web request).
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
        $settings->set('exportEnabled', $this->exportEnabled ? 1 : 0);
        $settings->set('exportSelfService', $this->exportSelfService ? 1 : 0);
        $settings->set('auditRetentionDays', (int)$this->auditRetentionDays);
        $settings->set('exportExpiryDays', (int)$this->exportExpiryDays);

        return true;
    }
}
