<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Drops the table of the module.
 */
class uninstall extends Migration
{
    public function up()
    {
        $this->safeDropTable('audit_log_event');
    }

    public function down()
    {
        echo "uninstall does not support migration down.\n";
        return false;
    }
}
