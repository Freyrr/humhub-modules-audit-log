<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\auditLog\controllers;

use humhub\components\access\ControllerAccess;
use humhub\modules\admin\components\Controller;
use humhub\modules\auditLog\models\AuditEvent;
use humhub\modules\auditLog\models\AuditFilter;
use humhub\modules\auditLog\models\ConfigureForm;
use humhub\modules\auditLog\Module;
use humhub\modules\auditLog\services\Audit;
use Yii;
use yii\data\ActiveDataProvider;

/**
 * The pages of the module in the administration: the audit log and the
 * settings.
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
            $this->view->error(Yii::t('AuditLogModule.base', 'Too many rows ({count}): narrow the filters.', ['count' => $count]));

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
