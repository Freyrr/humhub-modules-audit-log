<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace auditLog\unit;

use auditLog\AuditLogTestCase;
use humhub\modules\auditLog\models\AuditEvent;
use humhub\modules\auditLog\services\Audit;
use humhub\modules\auditLog\services\Purge;

/**
 * The retention: the audit log is personal data, it is kept for the time
 * declared and no longer (docs/DESIGN.md, "Retention and the purge").
 */
class PurgeTest extends AuditLogTestCase
{
    public function testOnlyTheRowsPastTheRetentionAreDeleted(): void
    {
        $old = $this->row(Purge::retentionDays() + 1);
        $recent = $this->row(Purge::retentionDays() - 1);

        $this->assertSame(1, Purge::run(true));
        $this->assertNull(AuditEvent::findOne($old->id));
        $this->assertNotNull(AuditEvent::findOne($recent->id));
    }

    public function testThePurgeRunsOnceADay(): void
    {
        $this->assertNotNull(Purge::run());
        $this->assertNull(Purge::run(), 'Not due again within the interval.');
        $this->assertNotNull(Purge::run(false, time() + 86400));
    }

    public function testTheRetentionAppliesAlsoWhenTheAuditIsOff(): void
    {
        $old = $this->row(Purge::retentionDays() + 1);

        $module = $this->module();
        $module->settings->set('auditEnabled', 0);
        $module->settings->set('lastPurgeAt', 0);
        try {
            $this->assertNotNull(Purge::run());
        } finally {
            $module->settings->set('auditEnabled', 1);
        }
        $this->assertNull(AuditEvent::findOne($old->id), 'Rows past their retention are purged though the recording is off.');
    }

    private function row(int $daysAgo): AuditEvent
    {
        $row = new AuditEvent();
        $row->created_at = date('Y-m-d H:i:s', time() - $daysAgo * 86400);
        $row->category = 'auth';
        $row->action = 'login';
        $row->actor_label = 'Old';
        $row->source = Audit::SOURCE_WEB;
        $row->subject_type = '';
        $row->subject_id = '';
        $row->subject_label = '';
        $this->assertTrue($row->save(false));

        return $row;
    }
}
