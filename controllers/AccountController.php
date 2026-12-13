<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\controllers;

use humhub\modules\gdprTools\export\Exporter;
use humhub\modules\gdprTools\models\Export;
use humhub\modules\gdprTools\Module;
use humhub\modules\gdprTools\services\Exports;
use humhub\modules\user\components\BaseAccountController;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

/**
 * "Your data" in the account of the user: what the export contains, the
 * button to ask for it, the download when ready.
 *
 * @property Module $module
 */
class AccountController extends BaseAccountController
{
    public function beforeAction($action)
    {
        if ((int)$this->module->settings->get('exportEnabled', 1) !== 1) {
            throw new NotFoundHttpException();
        }

        if (!parent::beforeAction($action)) {
            return false;
        }
        // The package holds the private messages: an administrator who
        // impersonates the user may use the account, not take its data out.
        // The way to do that is the page of the module, which says who did.
        if (in_array($action->id, ['request', 'download'], true) && Yii::$app->user->getImpersonation()->isActive()) {
            throw new ForbiddenHttpException(Yii::t('GdprToolsModule.base', 'The personal data of a user cannot be exported while impersonating them.'));
        }

        return true;
    }

    public function actionIndex()
    {
        $user = $this->getUser();
        $sections = [];
        foreach (Exporter::contributors() as $contributor) {
            $sections[] = [$contributor->getLabel(), $contributor->isAvailable(), $contributor->getUnavailableReason()];
        }

        return $this->render('index', [
            'export' => Export::find()->where(['user_id' => $user->id])->orderBy(['id' => SORT_DESC])->one(),
            'sections' => $sections,
            'selfService' => (int)$this->module->settings->get('exportSelfService', 1) === 1,
            'expiryDays' => Exports::expiryDays(),
        ]);
    }

    public function actionRequest()
    {
        if (!Yii::$app->request->isPost) {
            throw new BadRequestHttpException('POST required.');
        }
        if ((int)$this->module->settings->get('exportSelfService', 1) !== 1) {
            throw new NotFoundHttpException();
        }
        Exports::request($this->getUser(), $this->getUser());
        $this->view->success(Yii::t('GdprToolsModule.base', 'Your export is being prepared: you will be notified when it is ready.'));

        return $this->redirect(['index']);
    }

    public function actionDownload($id)
    {
        $export = Export::findOne(['id' => (int)$id]);
        $user = $this->getUser();
        if ($export === null || (int)$export->user_id !== (int)$user->id || !$export->isDownloadable()) {
            throw new NotFoundHttpException();
        }
        Exports::downloaded($export, $user);

        return Yii::$app->response->sendFile($export->absolutePath(), 'personal-data-' . $user->username . '.zip', ['mimeType' => 'application/zip']);
    }
}
