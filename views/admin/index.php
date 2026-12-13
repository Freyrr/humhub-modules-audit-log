<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;

/* @var $this View */
/* @var $tab string */
/* @var $content string the rendered tab */

$this->pageTitle = Yii::t('GdprToolsModule.base', 'GDPR Tools');
$tabs = [
    'audit' => [Yii::t('GdprToolsModule.base', 'Audit log'), 'index'],
    'exports' => [Yii::t('GdprToolsModule.base', 'Data exports'), 'exports'],
    'settings' => [Yii::t('GdprToolsModule.base', 'Settings'), 'settings'],
];
?>
<div class="panel panel-default gdpr-tools">
    <div class="panel-heading"><?= Yii::t('GdprToolsModule.base', '<strong>GDPR</strong> Tools') ?></div>
    <div class="panel-body">
        <ul class="nav nav-tabs mb-3">
            <?php foreach ($tabs as $id => [$label, $action]): ?>
                <li class="nav-item">
                    <?= Html::a(Html::encode($label), [$action], [
                        'class' => 'nav-link' . ($id === $tab ? ' active' : ''),
                        'aria-current' => $id === $tab ? 'page' : null,
                        'id' => 'gdpr-tools-tab-' . $id,
                    ]) ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?= $content ?>
    </div>
</div>
