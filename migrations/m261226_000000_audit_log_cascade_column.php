<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * The mark of the rows removed together with a deleted space, in a column
 * of its own with an index (1.0.3).
 *
 * Until 1.0.2 the mark lived only in the details, as text: the page
 * counted the rows it folds and the rows it shows with a LIKE on the
 * details of every row. Measured on two million rows (MariaDB 11): about
 * fifteen seconds for every opening of the page without filters, against
 * a third of a second with this column (docs/DESIGN.md, "The cascades of
 * a deletion"). The details keep the mark too: the CSV and the rows already
 * read elsewhere stay as they were.
 *
 * "cascade" is a reserved word of MySQL: the column is cascade_of. The rows
 * marked before are found once, here, by the same text the page used; the
 * only cause that exists is the deletion of a space, so the value is a
 * constant and no JSON function can fail on a damaged row.
 */
class m261226_000000_audit_log_cascade_column extends Migration
{
    public function safeUp()
    {
        $this->safeAddColumn('audit_log_event', 'cascade_of', $this->string(32)->null());
        $this->update('audit_log_event', ['cascade_of' => 'space_deleted'], ['like', 'details', '"cascade":']);
        $this->safeCreateIndex('idx_audit_log_cascade', 'audit_log_event', 'cascade_of');
    }

    public function safeDown()
    {
        $this->safeDropIndex('idx_audit_log_cascade', 'audit_log_event');
        $this->safeDropColumn('audit_log_event', 'cascade_of');
    }
}
