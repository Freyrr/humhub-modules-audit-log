<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Creates the table of the module.
 *
 * The name of the migration carries the id of the module: HumHub keeps the
 * migrations of every module in the same "migration" table, by name, and
 * Audit::record() reads its own there to tell a module that is being
 * enabled (no table yet, nothing to report) from a table that went
 * missing (an error worth logging).
 *
 * The table is created without explicit options: HumHub 1.19 creates the tables
 * with the collation (and so the character set) of the "user" table
 * (Migration::createTable()), so that string columns can be compared and
 * joined with the tables of HumHub without "Illegal mix of collations"
 * errors.
 *
 * audit_log_event: one row per audited action. Kept for a configurable
 * number of days (a year by default). The actors are referenced by id while
 * they exist, but their name is copied in the row: the trail must survive
 * the deletion of a user — that is what an audit log is for. The subjects of
 * the actions are never referenced by foreign key: the subject may well be
 * deleted, and recording that is the point.
 */
class m261220_000000_audit_log_initial extends Migration
{
    public function safeUp()
    {
        $this->safeCreateTable('audit_log_event', [
            'id' => $this->bigPrimaryKey(),
            'created_at' => $this->dateTime()->notNull(),
            // What happened: a category (auth, user, content, space,
            // membership, settings, module, audit) and an action inside it
            // (login, created, status_changed, soft_deleted, ...).
            'category' => $this->string(32)->notNull(),
            'action' => $this->string(64)->notNull(),
            // Who did it. Null when the action has no user behind it
            // (console scripts, the queue, the system). The label is the
            // display name at the time of the action: it stays after the
            // user is deleted, by design (see docs/DESIGN.md).
            'actor_user_id' => $this->integer()->null(),
            'actor_label' => $this->string(255)->notNull()->defaultValue(''),
            // How the action was performed: web, api, console, queue.
            'source' => $this->tinyInteger()->notNull()->defaultValue(1),
            // What the action was performed on. A free-form type and id —
            // the id is a string because some subjects have no numeric id
            // (a setting is module.name, a module is its id). No foreign
            // keys: the row must survive the deletion of the subject.
            'subject_type' => $this->string(64)->notNull()->defaultValue(''),
            'subject_id' => $this->string(64)->notNull()->defaultValue(''),
            'subject_label' => $this->string(255)->notNull()->defaultValue(''),
            // Small facts about the action as JSON: the old and new status
            // of a user, the name of a setting — never the content of a
            // post, never a secret value, never an IP address.
            'details' => $this->text()->null(),
        ]);
        $this->safeCreateIndex('idx_audit_log_created', 'audit_log_event', 'created_at');
        $this->safeCreateIndex('idx_audit_log_category', 'audit_log_event', ['category', 'created_at']);
        $this->safeCreateIndex('idx_audit_log_actor', 'audit_log_event', ['actor_user_id', 'created_at']);
        $this->safeCreateIndex('idx_audit_log_subject', 'audit_log_event', ['subject_type', 'subject_id', 'created_at']);
        $this->safeAddForeignKey('fk_audit_log_actor', 'audit_log_event', 'actor_user_id', 'user', 'id', 'SET NULL', 'CASCADE');
    }

    public function safeDown()
    {
        $this->safeDropTable('audit_log_event');
    }
}
