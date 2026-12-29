<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace auditLog;

use humhub\modules\auditLog\models\AuditEvent;
use humhub\modules\auditLog\Module;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

/**
 * Base of the unit tests: an empty table and default settings of the module.
 */
abstract class AuditLogTestCase extends HumHubDbTestCase
{
    private const SETTINGS = ['auditEnabled', 'auditRetentionDays', 'lastPurgeAt'];

    protected function _before()
    {
        parent::_before();
        foreach (self::SETTINGS as $name) {
            $this->module()->settings->delete($name);
        }
        AuditEvent::deleteAll();
    }

    protected function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('audit-log');

        return $module;
    }

    /**
     * The rows of the settings written, newest first: changed, or stored
     * for the first time (1.0.4) — a test that does not care which.
     */
    protected function settingRows(): array
    {
        return AuditEvent::find()->where(['category' => 'settings', 'action' => ['changed', 'stored']])->orderBy(['id' => SORT_DESC])->all();
    }

    /** The rows of an action, newest first. */
    protected function rows(string $category, string $action): array
    {
        return AuditEvent::find()->where(['category' => $category, 'action' => $action])->orderBy(['id' => SORT_DESC])->all();
    }
}
