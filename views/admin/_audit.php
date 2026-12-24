<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\auditLog\models\AuditEvent;
use humhub\modules\auditLog\models\AuditFilter;
use yii\data\ActiveDataProvider;
use yii\widgets\LinkPager;

/* @var $this View */
/* @var $filter AuditFilter */
/* @var $provider ActiveDataProvider */
/* @var $hidden int rows removed with a deleted space, not shown */
/* @var $enabled bool */

$formatter = Yii::$app->formatter;
$categories = AuditEvent::categoryLabels();
?>
<?php if (!$enabled): ?>
    <div class="alert alert-warning"><?= Yii::t('AuditLogModule.base', 'The audit log is switched off in the settings: nothing new is recorded. The rows below are kept until their retention.') ?></div>
<?php endif; ?>
<p class="text-body-secondary">
    <?= Yii::t('AuditLogModule.base', 'Who did what, when, on whom. No IP addresses, no content of posts and no passwords are recorded; the known secret settings are masked.') ?>
</p>

<?= Html::beginForm(['index'], 'get', ['class' => 'row g-2 align-items-end mb-3', 'id' => 'audit-log-filter']) ?>
<div class="col-sm-2">
    <label class="form-label" for="audit-from"><?= Yii::t('AuditLogModule.base', 'From') ?></label>
    <?= Html::input('date', 'from', $filter->from, ['class' => 'form-control form-control-sm', 'id' => 'audit-from']) ?>
</div>
<div class="col-sm-2">
    <label class="form-label" for="audit-to"><?= Yii::t('AuditLogModule.base', 'To') ?></label>
    <?= Html::input('date', 'to', $filter->to, ['class' => 'form-control form-control-sm', 'id' => 'audit-to']) ?>
</div>
<div class="col-sm-2">
    <label class="form-label" for="audit-category"><?= Yii::t('AuditLogModule.base', 'Category') ?></label>
    <?= Html::dropDownList('category', $filter->category, $categories, ['class' => 'form-select form-select-sm', 'id' => 'audit-category', 'prompt' => Yii::t('AuditLogModule.base', 'All')]) ?>
</div>
<div class="col-sm-2">
    <label class="form-label" for="audit-actor"><?= Yii::t('AuditLogModule.base', 'Actor') ?></label>
    <?= Html::textInput('actor', $filter->actor, ['class' => 'form-control form-control-sm', 'id' => 'audit-actor']) ?>
</div>
<div class="col-sm-2">
    <label class="form-label" for="audit-subject"><?= Yii::t('AuditLogModule.base', 'Subject') ?></label>
    <?= Html::textInput('subject', $filter->subject, ['class' => 'form-control form-control-sm', 'id' => 'audit-subject']) ?>
</div>
<div class="col-sm-2 d-flex gap-1">
    <?= Html::submitButton(Yii::t('AuditLogModule.base', 'Filter'), ['class' => 'btn btn-primary btn-sm']) ?>
    <?= Html::a(Yii::t('AuditLogModule.base', 'CSV'), ['csv'] + $filter->params(), ['class' => 'btn btn-light btn-sm', 'id' => 'audit-log-csv', 'data-pjax' => '0']) ?>
</div>
<?php if ($filter->cascades): ?>
    <?= Html::hiddenInput('cascades', 1) ?>
<?php endif; ?>
<?= Html::endForm() ?>
<?php if ($filter->hasErrors()): ?>
    <div class="alert alert-warning"><?= Yii::t('AuditLogModule.base', 'Some filters are not valid and were ignored.') ?></div>
<?php endif; ?>

<?php if ($hidden > 0): ?>
    <p class="small text-body-secondary" id="audit-log-hidden">
        <?= Yii::t('AuditLogModule.base', '{n,plural,=1{One row} other{# rows}} removed together with a deleted space not shown: the decision was the deletion of the space.', ['n' => $hidden]) ?>
        <?= Html::a(Yii::t('AuditLogModule.base', 'Show them'), ['index', 'cascades' => 1] + $filter->params()) ?>
    </p>
<?php elseif ($filter->cascades || $filter->withSpace): ?>
    <p class="small text-body-secondary">
        <?= $filter->withSpace && !$filter->hasErrors('withSpace')
            ? Yii::t('AuditLogModule.base', 'Only what was removed together with the space #{id}.', ['id' => (int)$filter->withSpace])
            : Yii::t('AuditLogModule.base', 'With the rows removed together with a deleted space.') ?>
        <?= Html::a(Yii::t('AuditLogModule.base', 'Back to the decisions only'), ['index'] + array_diff_key($filter->params(), ['cascades' => 1, 'withSpace' => 1])) ?>
    </p>
<?php endif; ?>

<div class="table-responsive">
    <table class="table table-sm align-middle" id="audit-log-rows">
        <thead>
        <tr>
            <th scope="col"><?= Yii::t('AuditLogModule.base', 'When') ?></th>
            <th scope="col"><?= Yii::t('AuditLogModule.base', 'What') ?></th>
            <th scope="col"><?= Yii::t('AuditLogModule.base', 'Who') ?></th>
            <th scope="col"><?= Yii::t('AuditLogModule.base', 'On') ?></th>
            <th scope="col"><?= Yii::t('AuditLogModule.base', 'Details') ?></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($provider->getModels() as $event): ?>
            <?php /* @var $event AuditEvent */ ?>
            <tr>
                <td class="text-nowrap"><?= Html::encode($formatter->asDatetime($event->created_at, 'short')) ?></td>
                <td>
                    <span class="badge text-bg-light"><?= Html::encode($categories[$event->category] ?? $event->category) ?></span>
                    <?= Html::encode($event->actionLabel()) ?>
                </td>
                <td>
                    <?= $event->actor_label === '' ? '<em>' . Yii::t('AuditLogModule.base', 'no user') . '</em>' : Html::encode($event->actor_label) ?>
                    <span class="text-body-secondary small">(<?= Html::encode(AuditEvent::sourceLabel((int)$event->source)) ?>)</span>
                </td>
                <td><?= Html::encode(trim($event->subjectTypeLabel() . ' ' . ($event->subject_label !== '' ? $event->subject_label : $event->subject_id))) ?></td>
                <td class="small">
                    <?= Html::encode($event->detailsText()) ?>
                    <?php if ($event->cascadeCount() > 0): ?>
                        <?= Html::a(Yii::t('AuditLogModule.base', 'Show them'), ['index', 'withSpace' => $event->subject_id]) ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($provider->getCount() === 0): ?>
            <tr><td colspan="5" class="text-body-secondary"><?= Yii::t('AuditLogModule.base', 'No row matches.') ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>
<?= LinkPager::widget(['pagination' => $provider->pagination]) ?>
