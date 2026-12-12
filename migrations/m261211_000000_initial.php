<?php

/**
 * @license AGPL-3.0-or-later
 */

use humhub\components\Migration;

/**
 * Creates the tables of the module.
 *
 * The tables are created without explicit options: HumHub 1.19 creates them
 * with the collation (and so the character set) of the "user" table
 * (Migration::createTable()), so that string columns can be compared and
 * joined with the tables of HumHub without "Illegal mix of collations"
 * errors.
 *
 * - gdpr_tools_audit_event: one row per audited action. Kept for a
 *   configurable number of days (a year by default). The actors are
 *   referenced by id while they exist, but their name is copied in the row:
 *   the trail must survive the deletion of a user — that is what an audit
 *   log is for. The subjects of the actions are never referenced by foreign
 *   key: the subject may well be deleted, and recording that is the point.
 * - gdpr_tools_export: one row per export of the personal data of a user.
 *   The rows are deleted with the user; the files they point to are deleted
 *   when the export expires (and with the row).
 */
class m261211_000000_initial extends Migration
{
    public function safeUp()
    {
        $this->safeCreateTable('gdpr_tools_audit_event', [
            'id' => $this->bigPrimaryKey(),
            'created_at' => $this->dateTime()->notNull(),
            // What happened: a category (auth, user, content, space,
            // membership, settings, module, export) and an action inside it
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
        $this->safeCreateIndex('idx_gdpr_tools_audit_created', 'gdpr_tools_audit_event', 'created_at');
        $this->safeCreateIndex('idx_gdpr_tools_audit_category', 'gdpr_tools_audit_event', ['category', 'created_at']);
        $this->safeCreateIndex('idx_gdpr_tools_audit_actor', 'gdpr_tools_audit_event', ['actor_user_id', 'created_at']);
        $this->safeCreateIndex('idx_gdpr_tools_audit_subject', 'gdpr_tools_audit_event', ['subject_type', 'subject_id', 'created_at']);
        $this->safeAddForeignKey('fk_gdpr_tools_audit_actor', 'gdpr_tools_audit_event', 'actor_user_id', 'user', 'id', 'SET NULL', 'CASCADE');

        $this->safeCreateTable('gdpr_tools_export', [
            'id' => $this->bigPrimaryKey(),
            // Whose data it is. Deleted with the user.
            'user_id' => $this->integer()->notNull(),
            // Who asked for it: usually the user, sometimes an administrator
            // answering a request of the user (article 15/20 of the GDPR).
            'requested_by_user_id' => $this->integer()->null(),
            'created_at' => $this->dateTime()->notNull(),
            // queued, running, ready, failed, expired (see Export).
            'status' => $this->tinyInteger()->notNull()->defaultValue(0),
            'ready_at' => $this->dateTime()->null(),
            'expires_at' => $this->dateTime()->null(),
            // Where the package is: the file name inside the storage of the
            // module (a random name), outside the web root; served by the
            // controller of the module after the checks — the signed-in user
            // of the export, or the administrator who asked for it — never by
            // the web server directly, and never through a link that could
            // be forwarded.
            'file_path' => $this->string(255)->notNull()->defaultValue(''),
            'file_size' => $this->bigInteger()->notNull()->defaultValue(0),
            // What went wrong, when it did; shown to the administrators.
            'error' => $this->string(255)->notNull()->defaultValue(''),
            'download_count' => $this->integer()->notNull()->defaultValue(0),
            'last_download_at' => $this->dateTime()->null(),
        ]);
        $this->safeCreateIndex('idx_gdpr_tools_export_user', 'gdpr_tools_export', ['user_id', 'created_at']);
        $this->safeCreateIndex('idx_gdpr_tools_export_status', 'gdpr_tools_export', 'status');
        $this->safeAddForeignKey('fk_gdpr_tools_export_user', 'gdpr_tools_export', 'user_id', 'user', 'id', 'CASCADE', 'CASCADE');
        $this->safeAddForeignKey('fk_gdpr_tools_export_requester', 'gdpr_tools_export', 'requested_by_user_id', 'user', 'id', 'SET NULL', 'CASCADE');
    }

    public function safeDown()
    {
        $this->safeDropTable('gdpr_tools_export');
        $this->safeDropTable('gdpr_tools_audit_event');
    }
}
