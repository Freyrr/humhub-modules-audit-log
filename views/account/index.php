<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;
use humhub\modules\gdprTools\models\Export;

/* @var $this View */
/* @var $export Export|null */
/* @var $sections array<int, array{0: string, 1: bool, 2: string}> */
/* @var $selfService bool */
/* @var $expiryDays int */

$formatter = Yii::$app->formatter;
$pending = $export !== null && in_array((int)$export->status, Export::PENDING, true);
?>
<div class="panel-heading"><?= Yii::t('GdprToolsModule.base', '<strong>Your</strong> data') ?></div>
<div class="panel-body" id="gdpr-tools-account">
    <p><?= Yii::t('GdprToolsModule.base', 'You can download everything this platform stores about you, as a ZIP: a page to read in your browser, the same data as JSON files that other services can import, and the files you uploaded.') ?></p>

    <h5><?= Yii::t('GdprToolsModule.base', 'What the export contains') ?></h5>
    <ul>
        <?php foreach ($sections as [$label, $available, $reason]): ?>
            <li>
                <?= Html::encode($label) ?>
                <?php if (!$available): ?>
                    <span class="text-body-secondary small">— <?= Html::encode($reason) ?></span>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>

    <?php if ($export !== null && $export->isDownloadable()): ?>
        <div class="alert alert-success">
            <?= Yii::t('GdprToolsModule.base', 'Your export of {date} is ready ({size}). It can be downloaded until {expires}, then it is deleted.', [
                'date' => $formatter->asDatetime($export->ready_at, 'short'),
                'size' => $formatter->asShortSize((int)$export->file_size, 1),
                'expires' => $formatter->asDatetime($export->expires_at, 'short'),
            ]) ?>
            <div class="mt-2">
                <?= Html::a(Yii::t('GdprToolsModule.base', 'Download'), ['download', 'id' => $export->id], ['class' => 'btn btn-primary', 'data-pjax' => '0', 'id' => 'gdpr-tools-download']) ?>
            </div>
        </div>
    <?php elseif ($pending): ?>
        <div class="alert alert-info"><?= Yii::t('GdprToolsModule.base', 'Your export is being prepared: you will be notified when it is ready.') ?></div>
    <?php elseif ($export !== null && (int)$export->status === Export::STATUS_FAILED): ?>
        <div class="alert alert-warning"><?= Yii::t('GdprToolsModule.base', 'Your last export could not be prepared. You can ask again; if it fails again, write to the administrators.') ?></div>
    <?php endif; ?>

    <?php if (!$pending): ?>
        <?php if ($selfService): ?>
            <?= Html::beginForm(['request'], 'post') ?>
            <?= Html::submitButton(Yii::t('GdprToolsModule.base', 'Prepare my export'), ['class' => 'btn btn-light', 'id' => 'gdpr-tools-request']) ?>
            <?= Html::endForm() ?>
            <p class="text-body-secondary small mt-2"><?= Yii::t('GdprToolsModule.base', 'The export is prepared in the background and kept for {days} days.', ['days' => $expiryDays]) ?></p>
        <?php else: ?>
            <p class="text-body-secondary"><?= Yii::t('GdprToolsModule.base', 'On this platform the export is prepared by the administrators: write to them to ask for it.') ?></p>
        <?php endif; ?>
    <?php endif; ?>
</div>
