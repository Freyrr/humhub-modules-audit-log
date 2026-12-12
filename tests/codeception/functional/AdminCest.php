<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace gdprTools\functional;

use gdprTools\FunctionalTester;

/**
 * The pages of the module: administration for the system administrators
 * only, "Your data" for every user.
 */
class AdminCest
{
    public function testAdminSeesTheTabs(FunctionalTester $I): void
    {
        $I->amAdmin();
        $I->amOnRoute('/gdpr-tools/admin/index');
        $I->seeResponseCodeIs(200);
        $I->seeElement('#gdpr-tools-audit');
        $I->amOnRoute('/gdpr-tools/admin/exports');
        $I->seeElement('#gdpr-tools-exports');
        $I->amOnRoute('/gdpr-tools/admin/settings');
        $I->see('Keep the audit log');
        $I->amOnRoute('/gdpr-tools/admin/csv');
        $I->seeResponseCodeIs(200);
    }

    public function testOthersAreRefused(FunctionalTester $I): void
    {
        $I->amUser2();
        foreach (['index', 'exports', 'settings', 'csv'] as $action) {
            $I->amOnRoute('/gdpr-tools/admin/' . $action);
            $I->seeResponseCodeIs(403);
        }
    }

    public function testTheUserSeesTheirDataPage(FunctionalTester $I): void
    {
        $I->amUser2();
        $I->amOnRoute('/gdpr-tools/account/index');
        $I->seeResponseCodeIs(200);
        $I->see('What the export contains');
        $I->seeElement('#gdpr-tools-request');
    }
}
