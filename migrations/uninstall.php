<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Drops the tables of the module. The export files on disk are removed by
 * the module before the tables go (Module::disable()).
 */
class uninstall extends Migration
{
    public function up()
    {
        $this->safeDropTable('gdpr_tools_export');
        $this->safeDropTable('gdpr_tools_audit_event');
    }

    public function down()
    {
        echo "uninstall does not support migration down.\n";
        return false;
    }
}
