<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\gdprTools\models\ConfigureForm;
use humhub\modules\gdprTools\Module;
use humhub\widgets\form\ActiveForm;

/* @var $this View */
/* @var $model ConfigureForm */

$unit = static fn(string $unit) => ['inputTemplate' => '<div class="input-group" style="max-width: 16em;">{input}<span class="input-group-text">'
    . Html::encode($unit) . '</span></div>'];
?>
<?php $form = ActiveForm::begin(['acknowledge' => true, 'id' => 'gdpr-tools-settings']) ?>
<h4><?= Yii::t('GdprToolsModule.base', 'Audit log') ?></h4>
<?= $form->field($model, 'auditEnabled')->checkbox() ?>
<?= $form->field($model, 'auditRetentionDays', $unit(Yii::t('GdprToolsModule.base', 'days')))->input('number', [
    'min' => Module::MIN_AUDIT_RETENTION_DAYS, 'max' => Module::MAX_AUDIT_RETENTION_DAYS,
]) ?>
<h4 class="mt-4"><?= Yii::t('GdprToolsModule.base', 'Data export') ?></h4>
<?= $form->field($model, 'exportEnabled')->checkbox() ?>
<?= $form->field($model, 'exportSelfService')->checkbox() ?>
<?= $form->field($model, 'exportExpiryDays', $unit(Yii::t('GdprToolsModule.base', 'days')))->input('number', [
    'min' => Module::MIN_EXPORT_EXPIRY_DAYS, 'max' => Module::MAX_EXPORT_EXPIRY_DAYS,
]) ?>
<?= Html::saveButton() ?>
<?php ActiveForm::end() ?>
<p class="text-body-secondary mt-4">
    <?= Yii::t('GdprToolsModule.base', 'Disabling the module deletes the audit log, the exports and their files: download the audit log as CSV first if you need to keep it.') ?>
</p>
