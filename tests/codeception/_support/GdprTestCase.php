<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace gdprTools;

use humhub\modules\gdprTools\models\AuditEvent;
use humhub\modules\gdprTools\models\Export;
use humhub\modules\gdprTools\Module;
use tests\codeception\_support\HumHubDbTestCase;
use Yii;

/**
 * Base of the unit tests: empty tables and default settings of the module.
 */
abstract class GdprTestCase extends HumHubDbTestCase
{
    private const SETTINGS = ['auditEnabled', 'exportEnabled', 'exportSelfService', 'auditRetentionDays', 'exportExpiryDays', 'lastPurgeAt'];

    protected function _before()
    {
        parent::_before();
        foreach (self::SETTINGS as $name) {
            $this->module()->settings->delete($name);
        }
        AuditEvent::deleteAll();
        Export::deleteAll();
    }

    protected function module(): Module
    {
        /** @var Module $module */
        $module = Yii::$app->getModule('gdpr-tools');

        return $module;
    }

    /** The rows of an action, newest first. */
    protected function rows(string $category, string $action): array
    {
        return AuditEvent::find()->where(['category' => $category, 'action' => $action])->orderBy(['id' => SORT_DESC])->all();
    }
}
