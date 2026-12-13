<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace gdprTools\functional;

use gdprTools\FunctionalTester;
use humhub\modules\gdprTools\models\AuditEvent;
use humhub\modules\gdprTools\models\Export;
use humhub\modules\space\models\Space;
use humhub\modules\user\components\Impersonation;
use humhub\modules\user\models\User;
use PHPUnit\Framework\Assert;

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

    public function testWhatWentWithADeletedSpaceIsFoldedAndCanBeOpened(FunctionalTester $I): void
    {
        $I->amAdmin();
        AuditEvent::deleteAll();
        Space::findOne(['id' => 4])->delete();
        $hidden = (int)AuditEvent::find()->where(['like', 'details', '"cascade":'])->count();
        Assert::assertGreaterThan(0, $hidden);

        $I->amOnRoute('/gdpr-tools/admin/index');
        $I->seeElement('#gdpr-tools-audit-hidden');
        $I->see('Space 4', '#gdpr-tools-audit');
        $I->dontSee('cascade', '#gdpr-tools-audit');
        $I->click('Show them', '#gdpr-tools-audit');
        $I->see('cascade: space_deleted', '#gdpr-tools-audit');
        $I->see('#4');
        $I->click('Back to the decisions only');
        $I->seeElement('#gdpr-tools-audit-hidden');
        $I->click('Show them', '#gdpr-tools-audit-hidden');
        $I->dontSeeElement('#gdpr-tools-audit-hidden');
        $I->see('cascade: space_deleted', '#gdpr-tools-audit');
    }

    public function testOthersAreRefused(FunctionalTester $I): void
    {
        $I->amUser2();
        foreach (['index', 'exports', 'settings', 'csv'] as $action) {
            $I->amOnRoute('/gdpr-tools/admin/' . $action);
            $I->seeResponseCodeIs(403);
        }
    }

    public function testAnImpersonatingAdministratorCannotTakeTheData(FunctionalTester $I): void
    {
        $I->amUser2();
        $before = (int)Export::find()->count();
        $admin = User::findOne(['username' => 'Admin']);
        $I->amOnRoute('/gdpr-tools/account/index');
        \Yii::$app->session->set(Impersonation::SESSION_KEY, ['id' => $admin->id, 'duration' => 0]);
        $I->sendAjaxPostRequest(\yii\helpers\Url::to(['/gdpr-tools/account/request']));
        $I->seeResponseCodeIs(403);
        Assert::assertSame($before, (int)Export::find()->count());
    }

    public function testAnAmbiguousNameStartsNoExport(FunctionalTester $I): void
    {
        $I->amAdmin();
        $before = (int)Export::find()->count();
        $victim = User::findOne(['username' => 'User2']);
        User::findOne(['username' => 'User3'])->updateAttributes(['username' => $victim->email]);
        $I->sendAjaxPostRequest(\yii\helpers\Url::to(['/gdpr-tools/admin/request']), ['user' => $victim->email]);
        Assert::assertSame($before, (int)Export::find()->count());
        $I->sendAjaxPostRequest(\yii\helpers\Url::to(['/gdpr-tools/admin/request']), ['user' => 'User2']);
        Assert::assertSame($before + 1, (int)Export::find()->count());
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
