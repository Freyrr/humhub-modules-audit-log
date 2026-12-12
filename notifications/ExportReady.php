<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\notifications;

use humhub\modules\notification\components\BaseNotification;
use Yii;
use yii\helpers\Url;

/**
 * The export of the personal data is ready to download.
 *
 * Carries no link to the file: the download is on the page of the
 * account, behind the session of the user (a link in a mail could be
 * forwarded, and the package is a copy of the personal data).
 */
class ExportReady extends BaseNotification
{
    public $moduleId = 'gdpr-tools';
    public $requireOriginator = false;
    public $requireSource = false;

    public function getUrl()
    {
        $payload = is_array($this->payload) ? $this->payload : [];

        return !empty($payload['forAdmin'])
            ? Url::to(['/gdpr-tools/admin/exports'], true)
            : Url::to(['/gdpr-tools/account/index'], true);
    }

    public function html()
    {
        $payload = is_array($this->payload) ? $this->payload : [];
        if (!empty($payload['forAdmin'])) {
            return Yii::t('GdprToolsModule.base', 'The export of the personal data of {user} is ready.', ['user' => '<strong>' . \humhub\helpers\Html::encode((string)($payload['user'] ?? '')) . '</strong>']);
        }

        return Yii::t('GdprToolsModule.base', 'The export of your personal data is ready to download.');
    }

    public function getMailSubject()
    {
        return Yii::t('GdprToolsModule.base', 'Your data export is ready');
    }
}
