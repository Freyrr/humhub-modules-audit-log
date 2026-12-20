<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace auditLog\functional;

use auditLog\FunctionalTester;
use humhub\modules\auditLog\models\AuditEvent;
use humhub\modules\space\models\Space;
use PHPUnit\Framework\Assert;

/**
 * The pages of the module: administration for the system administrators
 * only.
 */
class AdminCest
{
    public function testAdminSeesTheTabs(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/audit-log/admin/index');
        $I->seeResponseCodeIs(200);
        $I->seeElement('#audit-log-rows');
        $I->amOnRoute('/audit-log/admin/settings');
        $I->see('Keep the audit log');
        $I->amOnRoute('/audit-log/admin/csv');
        $I->seeResponseCodeIs(200);
    }

    public function testWhatWentWithADeletedSpaceIsFoldedAndCanBeOpened(FunctionalTester $I): void
    {
        $I->amAdmin();
        AuditEvent::deleteAll();
        Space::findOne(['id' => 4])->delete();
        $hidden = (int)AuditEvent::find()->where(['like', 'details', '"cascade":'])->count();
        Assert::assertGreaterThan(0, $hidden);

        $I->amOnRoute('/audit-log/admin/index');
        $I->seeElement('#audit-log-hidden');
        $I->see('Space 4', '#audit-log-rows');
        $I->dontSee('cascade', '#audit-log-rows');
        $I->click('Show them', '#audit-log-rows');
        $I->see('cascade: space_deleted', '#audit-log-rows');
        $I->see('#4');
        $I->click('Back to the decisions only');
        $I->seeElement('#audit-log-hidden');
        $I->click('Show them', '#audit-log-hidden');
        $I->dontSeeElement('#audit-log-hidden');
        $I->see('cascade: space_deleted', '#audit-log-rows');
    }

    public function testOthersAreRefused(FunctionalTester $I): void
    {
        $I->amUser2();
        foreach (['index', 'settings', 'csv'] as $action) {
            $I->amOnRoute('/audit-log/admin/' . $action);
            $I->seeResponseCodeIs(403);
        }
    }
}
