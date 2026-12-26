<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\auditLog\models\ConfigureForm;
use humhub\modules\auditLog\Module;
use humhub\widgets\form\ActiveForm;

/* @var $this View */
/* @var $model ConfigureForm */

$unit = static fn(string $unit) => ['inputTemplate' => '<div class="input-group" style="max-width: 16em;">{input}<span class="input-group-text">'
    . Html::encode($unit) . '</span></div>'];
?>
<?php $form = ActiveForm::begin(['acknowledge' => true, 'id' => 'audit-log-settings']) ?>
<h4><?= Yii::t('AuditLogModule.base', 'Audit log') ?></h4>
<?= $form->field($model, 'auditEnabled')->checkbox() ?>
<?= $form->field($model, 'auditRetentionDays', $unit(Yii::t('AuditLogModule.base', 'days')))->input('number', [
    'min' => Module::MIN_AUDIT_RETENTION_DAYS, 'max' => Module::MAX_AUDIT_RETENTION_DAYS,
]) ?>
<?= $form->field($model, 'authRetentionDays', $unit(Yii::t('AuditLogModule.base', 'days')))->input('number', [
    'min' => 0, 'max' => Module::MAX_AUDIT_RETENTION_DAYS,
]) ?>
<?= Html::saveButton() ?>
<?php ActiveForm::end() ?>
<p class="text-body-secondary mt-4">
    <?= Yii::t('AuditLogModule.base', 'Disabling the module deletes the audit log: download it as CSV first if you need to keep it.') ?>
</p>
