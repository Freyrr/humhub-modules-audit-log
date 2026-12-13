<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\controllers;

use humhub\components\access\ControllerAccess;
use humhub\modules\admin\components\Controller;
use humhub\modules\gdprTools\models\AuditEvent;
use humhub\modules\gdprTools\models\AuditFilter;
use humhub\modules\gdprTools\models\ConfigureForm;
use humhub\modules\gdprTools\models\Export;
use humhub\modules\gdprTools\Module;
use humhub\modules\gdprTools\services\Audit;
use humhub\modules\gdprTools\services\Exports;
use Yii;
use yii\data\ActiveDataProvider;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;

/**
 * The pages of the module in the administration: the audit log, the
 * exports, the settings.
 *
 * System administrators only (decided with the author): the audit log
 * holds the actions of every administrator, and a delegated permission
 * like "Manage users" must not read what the administrators did.
 *
 * @property Module $module
 */
class AdminController extends Controller
{
    /** Rows of the CSV at most: beyond, the filters must narrow it. */
    public const CSV_MAX_ROWS = 100000;

    protected function getAccessRules()
    {
        return [[ControllerAccess::RULE_ADMIN_ONLY]];
    }

    public function actionIndex()
    {
        $filter = new AuditFilter();
        $filter->load(Yii::$app->request->get());
        $provider = new ActiveDataProvider([
            'query' => $filter->pageQuery(),
            'pagination' => ['pageSize' => 50],
            'sort' => false,
        ]);

        return $this->page('audit', [
            'filter' => $filter,
            'provider' => $provider,
            'hidden' => $filter->hiddenCount(),
            'enabled' => (int)$this->module->settings->get('auditEnabled', 1) === 1,
        ]);
    }

    /**
     * The filtered rows as CSV. The download is itself recorded: the log
     * is personal data, and taking it out is a disclosure. Always complete:
     * the rows the page folds under the deletion of a space are in it.
     */
    public function actionCsv()
    {
        $filter = new AuditFilter();
        $filter->load(Yii::$app->request->get());
        $query = $filter->query();
        $count = (int)(clone $query)->count();
        if ($count > self::CSV_MAX_ROWS) {
            $this->view->error(Yii::t('GdprToolsModule.base', 'Too many rows ({count}): narrow the filters.', ['count' => $count]));

            return $this->redirect(['index'] + $filter->params());
        }
        Audit::record('audit', 'exported', null, ['rows' => $count, 'filters' => $filter->params()]);

        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, AuditEvent::CSV_HEADER, ',', '"', '');
        foreach ($query->each(1000) as $event) {
            /** @var AuditEvent $event */
            fputcsv($out, $event->csvRow(), ',', '"', '');
        }
        rewind($out);

        return Yii::$app->response->sendStreamAsFile($out, 'audit-log-' . date('Y-m-d') . '.csv', ['mimeType' => 'text/csv']);
    }

    public function actionExports()
    {
        $provider = new ActiveDataProvider([
            'query' => Export::find()->with(['user', 'requestedBy'])->orderBy(['id' => SORT_DESC]),
            'pagination' => ['pageSize' => 50],
            'sort' => false,
        ]);

        return $this->page('exports', [
            'provider' => $provider,
            'enabled' => (int)$this->module->settings->get('exportEnabled', 1) === 1,
        ]);
    }

    /**
     * An administrator asks for the export of a user, answering a request
     * of the user (art. 15/20). The user is chosen by username or e-mail.
     */
    public function actionRequest()
    {
        if (!Yii::$app->request->isPost) {
            throw new BadRequestHttpException('POST required.');
        }
        $who = trim((string)Yii::$app->request->post('user', ''));
        $found = Exports::findUsers($who);
        $user = $found[0] ?? null;
        if (count($found) > 1) {
            $this->view->error(Yii::t('GdprToolsModule.base', 'More than one user matches: this username is the e-mail of somebody else. Use the other one of the two.'));
        } elseif ($user === null) {
            $this->view->error(Yii::t('GdprToolsModule.base', 'No user with this username or e-mail.'));
        } elseif ((int)$this->module->settings->get('exportEnabled', 1) !== 1) {
            $this->view->error(Yii::t('GdprToolsModule.base', 'The export is switched off in the settings.'));
        } else {
            Exports::request($user, Yii::$app->user->getIdentity());
            $this->view->success(Yii::t('GdprToolsModule.base', 'The export of {user} is queued: you will be notified when it is ready.', ['user' => $user->displayName]));
        }

        return $this->redirect(['exports']);
    }

    /**
     * The administrator who asked for an export downloads it, to hand it
     * over to the user. Any other export is not theirs to read.
     */
    public function actionDownload($id)
    {
        $export = Export::findOne(['id' => (int)$id]);
        $viewer = Yii::$app->user->getIdentity();
        if ($export === null || !Exports::canDownload($export, $viewer) || !$export->isDownloadable()) {
            throw new NotFoundHttpException();
        }
        Exports::downloaded($export, $viewer);

        return Yii::$app->response->sendFile($export->absolutePath(), 'personal-data-' . $export->user_id . '.zip', ['mimeType' => 'application/zip']);
    }

    public function actionSettings()
    {
        $form = new ConfigureForm($this->module);
        if ($form->load(Yii::$app->request->post()) && $form->save()) {
            $this->view->saved();

            return $this->redirect(['settings']);
        }

        return $this->page('settings', ['model' => $form]);
    }

    /**
     * Renders a tab inside the frame of the module page.
     */
    private function page(string $tab, array $params): string
    {
        return $this->render('index', ['tab' => $tab, 'content' => $this->renderPartial('_' . $tab, $params)]);
    }
}
