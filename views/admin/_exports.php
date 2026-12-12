<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\gdprTools\models\Export;
use humhub\modules\gdprTools\services\Exports;
use yii\data\ActiveDataProvider;
use yii\widgets\LinkPager;

/* @var $this View */
/* @var $provider ActiveDataProvider */
/* @var $enabled bool */

$formatter = Yii::$app->formatter;
$me = Yii::$app->user->getIdentity();
?>
<?php if (!$enabled): ?>
    <div class="alert alert-warning"><?= Yii::t('GdprToolsModule.base', 'The export is switched off in the settings: the users do not see it.') ?></div>
<?php else: ?>
    <p class="text-body-secondary">
        <?= Yii::t('GdprToolsModule.base', 'To answer a request of a user (art. 15/20 GDPR) who cannot use the self-service page, start the export yourself: you will be able to download it and hand it over.') ?>
    </p>
    <?= Html::beginForm(['request'], 'post', ['class' => 'row g-2 align-items-end mb-4', 'id' => 'gdpr-tools-export-request']) ?>
    <div class="col-sm-4">
        <label class="form-label" for="export-user"><?= Yii::t('GdprToolsModule.base', 'Username or e-mail') ?></label>
        <?= Html::textInput('user', '', ['class' => 'form-control form-control-sm', 'id' => 'export-user', 'required' => true]) ?>
    </div>
    <div class="col-sm-3">
        <?= Html::submitButton(Yii::t('GdprToolsModule.base', 'Prepare the export'), ['class' => 'btn btn-primary btn-sm']) ?>
    </div>
    <?= Html::endForm() ?>
<?php endif; ?>

<div class="table-responsive">
    <table class="table table-sm align-middle" id="gdpr-tools-exports">
        <thead>
        <tr>
            <th scope="col"><?= Yii::t('GdprToolsModule.base', 'User') ?></th>
            <th scope="col"><?= Yii::t('GdprToolsModule.base', 'Requested') ?></th>
            <th scope="col"><?= Yii::t('GdprToolsModule.base', 'By') ?></th>
            <th scope="col"><?= Yii::t('GdprToolsModule.base', 'State') ?></th>
            <th scope="col"><?= Yii::t('GdprToolsModule.base', 'Expires') ?></th>
            <th scope="col"><?= Yii::t('GdprToolsModule.base', 'Downloads') ?></th>
            <th scope="col"></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($provider->getModels() as $export): ?>
            <?php /* @var $export Export */ ?>
            <tr>
                <td><?= Html::encode($export->user?->displayName ?? '#' . $export->user_id) ?></td>
                <td class="text-nowrap"><?= Html::encode($formatter->asDatetime($export->created_at, 'short')) ?></td>
                <td><?= (int)$export->requested_by_user_id === (int)$export->user_id
                        ? Yii::t('GdprToolsModule.base', 'the user')
                        : Html::encode($export->requestedBy?->displayName ?? '') ?></td>
                <td>
                    <?= Html::encode(Export::statusLabel((int)$export->status)) ?>
                    <?php if ($export->error !== ''): ?>
                        <div class="small text-danger"><?= Html::encode($export->error) ?></div>
                    <?php endif; ?>
                </td>
                <td class="text-nowrap"><?= $export->expires_at ? Html::encode($formatter->asDatetime($export->expires_at, 'short')) : '' ?></td>
                <td><?= (int)$export->download_count ?></td>
                <td>
                    <?php if ($export->isDownloadable() && Exports::canDownload($export, $me)): ?>
                        <?= Html::a(Yii::t('GdprToolsModule.base', 'Download'), ['download', 'id' => $export->id], ['class' => 'btn btn-light btn-sm', 'data-pjax' => '0']) ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($provider->getCount() === 0): ?>
            <tr><td colspan="7" class="text-body-secondary"><?= Yii::t('GdprToolsModule.base', 'No export yet.') ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>
<?= LinkPager::widget(['pagination' => $provider->pagination]) ?>
