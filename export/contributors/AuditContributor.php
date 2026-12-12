<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\gdprTools\export\contributors;

use humhub\modules\gdprTools\export\PackageWriter;
use humhub\modules\gdprTools\models\AuditEvent;
use humhub\modules\user\models\User;
use Yii;

/**
 * The rows of the audit log about the user: what they did, and what was
 * done to their account. They are personal data like everything else
 * (docs/DESIGN.md, "The export of the personal data").
 */
class AuditContributor extends BaseContributor
{
    public function getId(): string
    {
        return 'audit';
    }

    public function getLabel(): string
    {
        return Yii::t('GdprToolsModule.base', 'Audit log about you');
    }

    public function collect(User $user, PackageWriter $writer): void
    {
        $query = AuditEvent::find()
            ->where(['actor_user_id' => $user->id])
            ->orWhere(['subject_type' => 'user', 'subject_id' => (string)$user->id])
            ->orderBy(['id' => SORT_ASC]);
        $writer->begin('audit');
        foreach ($query->each(self::BATCH) as $event) {
            /** @var AuditEvent $event */
            $writer->row([
                'time' => $event->created_at,
                'what' => $event->category . '.' . $event->action,
                'by' => (int)$event->actor_user_id === (int)$user->id ? 'you' : ($event->actor_label === '' ? 'system' : 'administrator'),
                'source' => AuditEvent::sourceLabel((int)$event->source),
                'subject' => trim($event->subject_type . ' ' . $event->subject_label),
                'details' => $event->getDetailsArray(),
            ]);
        }
        $writer->end();
    }
}
