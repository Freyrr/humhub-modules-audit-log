<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\View;
use humhub\helpers\Html;

/* @var $this View */
/* @var $tab string */
/* @var $content string the rendered tab */

$this->pageTitle = Yii::t('AuditLogModule.base', 'Audit Log');
$tabs = [
    'audit' => [Yii::t('AuditLogModule.base', 'Audit log'), 'index'],
    'settings' => [Yii::t('AuditLogModule.base', 'Settings'), 'settings'],
];
?>
<div class="panel panel-default audit-log">
    <div class="panel-heading"><?= Yii::t('AuditLogModule.base', '<strong>Audit</strong> Log') ?></div>
    <div class="panel-body">
        <ul class="nav nav-tabs mb-3">
            <?php foreach ($tabs as $id => [$label, $action]): ?>
                <li class="nav-item">
                    <?= Html::a(Html::encode($label), [$action], [
                        'class' => 'nav-link' . ($id === $tab ? ' active' : ''),
                        'aria-current' => $id === $tab ? 'page' : null,
                        'id' => 'audit-log-tab-' . $id,
                    ]) ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?= $content ?>
    </div>
</div>
