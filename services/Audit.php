<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\auditLog\services;

use humhub\libs\BasePermission;
use humhub\models\Setting;
use humhub\modules\content\models\Content;
use humhub\modules\content\models\ContentContainer;
use humhub\modules\content\models\ContentContainerDefaultPermission;
use humhub\modules\content\models\ContentContainerPermission;
use humhub\modules\content\models\ContentContainerSetting;
use humhub\modules\auditLog\models\AuditEvent;
use humhub\modules\auditLog\Module;
use humhub\modules\space\models\Membership;
use humhub\modules\space\models\Space;
use humhub\modules\user\jobs\DeleteUser;
use humhub\modules\user\jobs\SoftDeleteUser;
use humhub\modules\user\models\Group;
use humhub\modules\user\models\GroupPermission;
use humhub\modules\user\models\GroupUser;
use humhub\modules\user\models\Password;
use humhub\modules\user\models\User;
use Throwable;
use Yii;
use yii\base\Event;
use yii\db\Expression;
use yii\db\Query;

/**
 * Records the audit trail.
 *
 * The handlers of the events (Events.php) translate what happened into
 * facts and pass them here; this service decides what is worth a row and
 * writes it. Two promises, in order of importance:
 *
 * 1. nothing may ever break because of the audit: every error is caught
 *    here and written to the Yii log — a broken audit table must not take
 *    a sign-in, a deletion or a settings page down with it;
 * 2. nothing sensitive is recorded: no IP addresses, no content of the
 *    posts, no password; the values of the settings recognised as secrets
 *    (by their name or by what the value carries) are masked — the row
 *    says who did what, not what the content was (see docs/DESIGN.md).
 */
class Audit
{
    /** Sources of the actions. */
    public const SOURCE_WEB = 1;
    public const SOURCE_API = 2;
    public const SOURCE_CONSOLE = 3;
    public const SOURCE_QUEUE = 4;

    /**
     * The names of the settings whose value is never recorded: a key that
     * sounds like a secret records only that it changed. Matched as
     * substrings of the lowercased name, so "mailerPassword",
     * "auth.apiKey" and "oauth_client_secret" are all caught; "key" alone
     * is on purpose broad — a false positive costs a value in the log, a
     * false negative costs a secret.
     */
    public const SECRET_PATTERNS = ['password', 'passwd', 'secret', 'token', 'key', 'private', 'credential', 'salt', 'hash', 'dsn'];

    /** The session key that remembers who impersonates, to see the end of it. */
    private const SESSION_IMPERSONATOR = 'audit-log.impersonator';

    /**
     * The migration that creates the table of the module, as HumHub records
     * it in its "migration" table (see isInstalled()).
     */
    public const INITIAL_MIGRATION = 'm261220_000000_audit_log_initial';

    /** Longest value of a setting copied into a row. */
    public const VALUE_MAX = 200;

    /**
     * The modules whose settings are the state of the module itself, never
     * an administrative choice, even in a web request: recording them would
     * be the noise of docs/DESIGN.md. The state of audit-log is listed so
     * that the module never audits its own bookkeeping.
     *
     * system.rev.signature is the cache buster of the core
     * (components\bootstrap\SystemRevision): a random value written again
     * at every module enabled or disabled and at every theme activated. The
     * decision is the row of the module; the signature is its echo.
     * themeParents is the lookup cache of the theme (components\Theme): the
     * core deletes it at every module enabled (ModuleManager) and the first
     * page that needs it writes it back.
     */
    public const STATE_SETTINGS = [
        // auditEnabled has rows of its own, "audit log disabled" and
        // "enabled" (ConfigureForm::save()): the setting would only repeat
        // the second, and could never record the first.
        'audit-log' => ['lastPurgeAt', 'auditEnabled'],
        'base' => ['cronLastRun', 'cronLastHourlyRun', 'cronLastDailyRun', 'lastVersionNotify', 'system.rev.signature', 'themeParents'],
        // Group::getAdminGroupId() stores the id it looked up, on the first
        // read: a cache, written in whatever request asks first.
        'user' => ['group.adminGroupId'],
    ];

    /**
     * Prefixes of settings that are caches of the core, written lazily by
     * whatever request needs them first: ThemeVariables::SETTING_PREFIX
     * stores the variables of the theme (tens of rows at the first page
     * after an install or a theme change — derived values, the choice
     * itself is the theme setting), the tour remembers its auto-start.
     */
    public const STATE_SETTING_PREFIXES = [
        'base' => ['theme.var.'],
        'tour' => ['autoStartTour.'],
    ];

    /** The user attributes whose change is an administrative fact. */
    private const USER_ATTRIBUTES = ['status', 'username', 'email', 'visibility'];

    /**
     * Depth of the queue jobs running now: their actions have no hand
     * behind them. A counter, not a flag: with the instant driver a job
     * that pushes another one runs it nested, and the end of the inner job
     * must not end the outer one.
     */
    private static int $jobDepth = 0;

    /**
     * The value of details.cascade on the rows that are the mechanical
     * consequence of the deletion of a space (docs/DESIGN.md, "The
     * cascades of a deletion").
     */
    public const CASCADE_SPACE = 'space_deleted';

    /** Rows marked with one query. */
    private const CASCADE_BATCH = 1000;

    /**
     * The removals recorded in this request or job, by space: the kind of
     * removal => ids of the rows. One frame per depth of the queue jobs: a
     * worker runs many jobs in one process, and the removals of one job
     * must never be taken for the consequence of a deletion in another.
     *
     * @var array<int, array<string, array<string, int[]>>>
     */
    private static array $removals = [];

    /**
     * The failed sign-ins of this request, written at its end (see
     * signInFailed()), in order: [user id, the end of the delay of HumHub
     * when the attempt was refused unchecked during it, else null].
     *
     * @var array<int, array{0: int, 1: int|null}>
     */
    private static array $failedSignIns = [];

    /**
     * The login forms that HumHub will refuse unchecked, with the end of the
     * delay: a WeakMap, so that a form gone takes its entry with it (the id
     * of an object is reused by PHP once the object is freed).
     */
    private static ?\WeakMap $refusedByDelay = null;

    /**
     * The administrator who was impersonating the user who signs out: the
     * hand behind the sign-out (identitySwitched() sets it, signedInOrOut()
     * uses it).
     */
    private static ?User $signOutBy = null;

    /**
     * Writes one row. Every entry point of the module ends here.
     *
     * While an administrator impersonates a user, the hand is the one of the
     * administrator: they are the actor, and details.impersonating names
     * the user whose account they were using.
     *
     * @param object|null $subject the thing the action was performed on
     * @param User|null $by the actor, when it is not the signed-in user
     * @return int|null the id of the row, null when nothing was written
     */
    public static function record(string $category, string $action, $subject = null, array $details = [], ?User $by = null): ?int
    {
        try {
            if (!self::isEnabled()) {
                return null;
            }
            [$type, $id, $label] = self::describe($subject);
            [$actorId, $actorLabel, $impersonating] = $by === null ? self::actor() : [(int)$by->id, self::displayName($by), ''];
            if ($impersonating !== '') {
                $details['impersonating'] = $impersonating;
            }
            $row = new AuditEvent();
            $row->created_at = date('Y-m-d H:i:s');
            $row->category = mb_substr($category, 0, 32);
            $row->action = mb_substr($action, 0, 64);
            $row->actor_user_id = $actorId;
            $row->actor_label = mb_substr($actorLabel, 0, 255);
            $row->source = self::source();
            $row->subject_type = mb_substr($type, 0, 64);
            $row->subject_id = mb_substr($id, 0, 64);
            $row->subject_label = mb_substr($label, 0, 255);
            $row->details = $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if (!$row->save(false)) {
                Yii::error('Audit row not saved: ' . $category . '.' . $action, 'audit-log');

                return null;
            }

            return (int)$row->id;
        } catch (Throwable $e) {
            if (!self::isInstalled()) {
                // The module is being enabled, or has just been disabled: no
                // table, and nothing to report. Module::enable() of the core
                // registers the handlers and fires EVENT_AFTER_MODULE_ENABLE
                // (ModuleService::enable()) BEFORE MigrationService::migrateUp()
                // creates the table, and the settings the core writes in
                // between would each log "Audit failed ... The table does not
                // exist" — an error that is no error. Checked only here, on
                // the failure: the rows written normally cost no query more.
                return null;
            }
            Yii::error('Audit failed (' . $category . '.' . $action . '): ' . $e->getMessage(), 'audit-log');

            return null;
        }
    }

    /**
     * Whether the table of the module has been created: its migration is
     * recorded. MigrationService::uninstall() removes the record when the
     * module is disabled, so the request that disables it is "not
     * installed" too once the table is gone.
     *
     * A table that is missing while its migration is recorded is a broken
     * install, and that must stay loud: the module degrades with an error
     * in the log, never silently. When the question itself cannot be
     * answered, the answer is "installed", for the same reason.
     */
    public static function isInstalled(): bool
    {
        try {
            return (new Query())->from('{{%migration}}')->where(['version' => self::INITIAL_MIGRATION])->exists();
        } catch (Throwable) {
            return true;
        }
    }

    // --- Semantic entry points, one per family of events. ---

    public static function userCreated($user): void
    {
        if ($user instanceof User) {
            self::record('user', 'created', $user, ['status' => (int)$user->status]);
        }
    }

    /**
     * Status changes (approved, deactivated, enabled again), and the
     * changes of username, email and visibility. The yii AfterSaveEvent
     * carries the OLD values in changedAttributes: they are read only to
     * know what changed and, for the status, to state the transition —
     * the status is the fact ("need approval → enabled"); the old username
     * or mail address is never copied.
     */
    public static function userUpdated($user, array $changed): void
    {
        if (!$user instanceof User) {
            return;
        }
        $changed = array_intersect_key($changed, array_flip(self::USER_ATTRIBUTES));
        if ($changed === []) {
            return;
        }
        $details = [];
        foreach (array_keys($changed) as $attribute) {
            $old = $changed[$attribute];
            $new = $user->getAttribute($attribute);
            if ((string)$old === (string)$new) {
                continue;
            }
            $details[$attribute] = $attribute === 'status'
                ? ['from' => self::userStatus((int)$old), 'to' => self::userStatus((int)$new)]
                : 'changed';
        }
        if ($details === []) {
            return;
        }
        $action = 'updated';
        if (isset($details['status'])) {
            $action = match ((int)$user->status) {
                User::STATUS_ENABLED => (int)$changed['status'] === User::STATUS_NEED_APPROVAL ? 'approved' : 'enabled',
                User::STATUS_DEACTIVATED => 'deactivated',
                User::STATUS_SOFT_DELETED => 'soft_deleted',
                default => 'status_changed',
            };
        }
        self::record('user', $action, $user, $details);
    }

    /**
     * User::softDelete() writes the new status with updateAttributes(),
     * which triggers no update event (verified in the core): the soft
     * deletion is caught on User::EVENT_BEFORE_SOFT_DELETE instead. It
     * runs in a queue job, so the row has no actor; the administrator
     * who asked is in the "deletion_requested" row recorded at push time.
     */
    public static function userSoftDeleted($user): void
    {
        if ($user instanceof User) {
            self::record('user', 'soft_deleted', $user);
        }
    }

    public static function userDeleted($user): void
    {
        if ($user instanceof User) {
            self::record('user', 'deleted', $user);
        }
    }

    /**
     * The start and the end of an impersonation: the identity of the
     * session changes, without a sign-in (Impersonation::start(), stop()).
     *
     * The core sets its session marker before the switch at the start and
     * removes it before the switch at the end, so the end cannot be told
     * from any other switch by the marker: the module remembers the
     * administrator in a session key of its own.
     */
    public static function identitySwitched($webUser, $to): void
    {
        $from = $webUser->getIdentity(false);
        if ($from instanceof User && $to === null && Yii::$app->has('session')) {
            // A sign-out. yii\web\User::logout() switches to nobody before
            // the core removes the marker of the impersonation
            // (humhub\modules\user\components\User::afterLogout()): signing out
            // while impersonating ends the impersonation here, and it must
            // be said, by the administrator, or the log would show it
            // never ended and a sign-out by nobody.
            $by = $webUser->getImpersonation()->isActive() ? $webUser->getImpersonation()->getImpersonator() : null;
            if ($by instanceof User && (int)$by->id !== (int)$from->id) {
                Yii::$app->session->remove(self::SESSION_IMPERSONATOR);
                self::record('user', 'impersonation_ended', $from, ['ended_by' => 'sign-out'], $by);
                self::$signOutBy = $by;
            }

            return;
        }
        if (!$from instanceof User || !$to instanceof User || (int)$from->id === (int)$to->id || !Yii::$app->has('session')) {
            // A sign-in passes here too, from nobody.
            return;
        }
        $session = Yii::$app->session;
        if ($webUser->getImpersonation()->isActive()) {
            $session->set(self::SESSION_IMPERSONATOR, (int)$from->id);
            self::record('user', 'impersonation_started', $to, [], $from);
        } elseif ((int)$session->get(self::SESSION_IMPERSONATOR) === (int)$to->id) {
            $session->remove(self::SESSION_IMPERSONATOR);
            self::record('user', 'impersonation_ended', $from, [], $to);
        }
    }

    /**
     * The deletion of a user is a queue job pushed by the administration
     * (UserDeleteForm::performDelete()): the job runs without the
     * administrator, so the hand behind the deletion is recorded here, at
     * push time, in the request of the administrator.
     */
    public static function jobPushed($job): void
    {
        if (!$job instanceof SoftDeleteUser && !$job instanceof DeleteUser) {
            return;
        }
        $user = User::findOne(['id' => (int)$job->user_id]);
        self::record('user', 'deletion_requested', $user ?? ['user', (string)$job->user_id, ''], [
            'contributions' => $job instanceof DeleteUser ? 'deleted' : 'kept',
        ]);
    }

    /**
     * Soft deleted and restored; the other transitions (draft, scheduled,
     * published) are the editorial life of the content, not an
     * administrative fact.
     */
    public static function contentStateChanged($content, $previousState = null): void
    {
        if (!$content instanceof Content) {
            return;
        }
        $state = (int)$content->state;
        if ($state === Content::STATE_DELETED) {
            $action = 'soft_deleted';
        } elseif ((int)$previousState === Content::STATE_DELETED) {
            $action = 'restored';
        } else {
            return;
        }
        $facts = self::contentFacts($content);
        $id = self::record('content', $action, $content, $facts);
        if ($action === 'soft_deleted') {
            // What the deletion of a space does to its contents.
            self::noteRemoval($facts['container'] ?? '', 'contents', $id);
        }
    }

    public static function contentHardDeleted($content): void
    {
        if ($content instanceof Content) {
            $facts = self::contentFacts($content);
            self::noteRemoval($facts['container'] ?? '', 'contents', self::record('content', 'deleted', $content, $facts));
        }
    }

    public static function spaceCreated($space): void
    {
        if ($space instanceof Space) {
            self::record('space', 'created', $space, ['visibility' => (int)$space->visibility]);
        }
    }

    /**
     * Archived and unarchived, renamed, visibility and join policy: the
     * facts that change who sees what. The description, the colour and
     * the like are not administrative facts.
     */
    public static function spaceUpdated($space, array $changed): void
    {
        if (!$space instanceof Space) {
            return;
        }
        $details = [];
        foreach (['status', 'visibility', 'join_policy', 'name'] as $attribute) {
            if (!array_key_exists($attribute, $changed) || (string)$changed[$attribute] === (string)$space->getAttribute($attribute)) {
                continue;
            }
            $details[$attribute] = $attribute === 'name'
                ? ['from' => (string)$changed['name'], 'to' => (string)$space->name]
                : ['from' => (int)$changed[$attribute], 'to' => (int)$space->getAttribute($attribute)];
        }
        if ($details === []) {
            return;
        }
        $action = 'updated';
        if (isset($details['status'])) {
            $action = match ((int)$space->status) {
                Space::STATUS_ARCHIVED => 'archived',
                Space::STATUS_ENABLED => 'unarchived',
                default => 'updated',
            };
        }
        self::record('space', $action, $space, $details);
    }

    /**
     * The decision is one, the deletion of the space; the memberships and
     * the contents HumHub removed on the way are its mechanics. Their rows
     * stay — each is a true fact — but carry details.cascade, and the row
     * of the space says how many they are.
     *
     * They can only be marked now, after the fact: HumHub removes the
     * memberships in Space::beforeDelete() BEFORE it triggers the event
     * that announces the deletion, so while they go nothing tells them
     * from removals decided one by one. A deletion that fails half way
     * never gets here, and its rows rightly stay unmarked.
     */
    public static function spaceDeleted($space): void
    {
        if (!$space instanceof Space) {
            return;
        }
        $key = self::containerKey(Space::class, (int)$space->id);
        $removals = self::$removals[self::$jobDepth][$key] ?? [];
        unset(self::$removals[self::$jobDepth][$key]);

        self::record('space', 'deleted', $space, array_map('count', $removals));
        self::markCascade(array_merge(...array_values($removals)), self::CASCADE_SPACE);
    }

    public static function membershipAdded($membership): void
    {
        if ($membership instanceof Membership) {
            self::record('membership', self::membershipAction((int)$membership->status), self::membershipSubject($membership), [
                'user' => self::userLabel((int)$membership->user_id),
                'role' => (string)$membership->group_id,
            ]);
        }
    }

    /**
     * Roles and the acceptance of an invitation or an application.
     */
    public static function membershipUpdated($membership, array $changed): void
    {
        if (!$membership instanceof Membership) {
            return;
        }
        // Every page of a space saves the membership of the visitor
        // (SpaceController::updateLastVisit() → Membership::update() of
        // last_visit, which triggers the update event): this runs on every
        // space page view, so nothing is read before it is known that the
        // update is a fact — two array lookups, no query.
        $details = [];
        $action = null;
        if (array_key_exists('group_id', $changed) && (string)$changed['group_id'] !== (string)$membership->group_id) {
            $details['role'] = ['from' => (string)$changed['group_id'], 'to' => (string)$membership->group_id];
            $action = 'role_changed';
        }
        if (array_key_exists('status', $changed) && (int)$changed['status'] !== (int)$membership->status
            && (int)$membership->status === Membership::STATUS_MEMBER) {
            $action = 'joined';
        }
        if ($action !== null) {
            self::record('membership', $action, self::membershipSubject($membership), ['user' => self::userLabel((int)$membership->user_id)] + $details);
        }
    }

    public static function membershipRemoved($membership): void
    {
        if ($membership instanceof Membership) {
            $id = self::record('membership', 'removed', self::membershipSubject($membership), [
                'user' => self::userLabel((int)$membership->user_id),
            ]);
            self::noteRemoval(self::containerKey(Space::class, (int)$membership->space_id), 'memberships', $id);
        }
    }

    /**
     * Remembers the row of a removal, in case it turns out to be the
     * consequence of the deletion of its space (spaceDeleted()).
     */
    private static function noteRemoval(string $container, string $kind, ?int $id): void
    {
        if ($id !== null && str_starts_with($container, 'space #')) {
            self::$removals[self::$jobDepth][$container][$kind][] = $id;
        }
    }

    /**
     * Adds details.cascade to rows already written. One of the two changes
     * the module ever makes to a row (the other is the count of the
     * sign-ins refused during a delay, countRefusal()): it adds a fact, it
     * takes none away. An error leaves the rows as they were, true but not
     * marked.
     *
     * @param int[] $ids
     */
    private static function markCascade(array $ids, string $cause): void
    {
        try {
            foreach (array_chunk($ids, self::CASCADE_BATCH) as $chunk) {
                // The details for the reader and the CSV, the column for the
                // page, which finds the rows through its index.
                AuditEvent::updateAll(
                    [
                        'details' => new Expression("JSON_SET(COALESCE(details, '{}'), '$.cascade', :cause)", [':cause' => $cause]),
                        'cascade_of' => $cause,
                    ],
                    ['id' => $chunk],
                );
            }
        } catch (Throwable $e) {
            Yii::error('Audit cascade not marked (' . $cause . '): ' . $e->getMessage(), 'audit-log');
        }
    }

    /**
     * A setting written in a web request (the caller filters the context).
     *
     * Three filters, all from docs/DESIGN.md:
     * - the bookkeeping of the modules (STATE_SETTINGS) is never recorded;
     * - a setting of the account of the actor itself is self-service, not
     *   an administrative action: it is none of the audit log's business;
     * - the value is copied only when it is not a secret, truncated; the
     *   old value never (it would double the exposure for no benefit).
     */
    public static function settingWritten($setting, array $changed, bool $inserted = false): void
    {
        if (!self::isAuditedSetting($setting)) {
            return;
        }
        // A write that did not change the value is no fact. The core saves
        // every setting of a form, changed or not (BaseSettingsManager::set()
        // calls save() on the record it found), and yii saves nothing then
        // but still triggers the update event, with no changed attribute
        // (BaseActiveRecord::updateInternal()). An insert always carries the
        // value, with null as the old one.
        if (!array_key_exists('value', $changed) || (string)$changed['value'] === (string)$setting->value) {
            return;
        }
        if (self::isActiveThemeWrittenAgain($setting)) {
            return;
        }
        // The core stores no default: a setting is written the first time a
        // form that holds it is saved, with the value that was in effect
        // anyway or a new one — nothing can tell which (BaseSettingsManager
        // has no registry of the defaults). So the row says what is known:
        // stored for the first time, with its value, not "changed".
        self::record('settings', $inserted ? 'stored' : 'changed', self::settingSubject($setting), [
            'value' => self::settingValue((string)$setting->name, $setting->value),
        ]);
    }

    /**
     * Theme::activate() writes the "theme" setting, and the core calls it
     * for the theme already in use at every flush of the caches
     * (CacheHelper::flushCache(), the "Flush Caches" button of the
     * settings). On a fresh install the setting does not exist yet, so the
     * first flush is an insert: a value nobody chose. A real choice of
     * theme (DesignSettingsForm::save()) activates the new theme while the
     * old one is still the theme of the view, so it is never this.
     */
    private static function isActiveThemeWrittenAgain($setting): bool
    {
        if (!$setting instanceof Setting || (string)$setting->module_id !== 'base' || (string)$setting->name !== 'theme') {
            return false;
        }
        try {
            $active = Yii::$app->view->theme ?? null;

            return $active !== null && method_exists($active, 'getBasePath') && (string)$active->getBasePath() === (string)$setting->value;
        } catch (Throwable) {
            return false;
        }
    }

    public static function settingDeleted($setting): void
    {
        if (self::isAuditedSetting($setting)) {
            self::record('settings', 'deleted', self::settingSubject($setting));
        }
    }

    /**
     * A sign-in or a sign-out, with the yii\web\User that triggered it.
     *
     * A component without a session authenticates one request, it opens
     * no session: the REST API of HumHub replaces the user component with
     * one that has enableSession = false (rest\components\BaseController::
     * beforeAction()) and calls login() for every request carrying a token
     * or a password. That is the authentication of a request, not a
     * sign-in: a client polling once a minute would write a row a minute.
     */
    public static function signedInOrOut(string $action, $webUser, $identity, bool $cookieBased = false): void
    {
        if ($webUser instanceof \yii\web\User && !$webUser->enableSession) {
            return;
        }
        // "Remember me": the cookie signs the member in again at the start
        // of a new session, without a password. True, but not the same fact
        // as typing the password, and the reader must be able to tell.
        $by = null;
        if ($action === 'logout') {
            // The row is written after the identity is gone
            // (yii\web\User::logout() switches to nobody, then triggers
            // EVENT_AFTER_LOGOUT): the hand is the user who signed out — or,
            // while impersonating, the administrator (identitySwitched()).
            // Without it the Actor filter would find the sign-ins of a
            // member and none of the sign-outs.
            $by = self::$signOutBy ?? ($identity instanceof User ? $identity : null);
            self::$signOutBy = null;
        }
        self::record('auth', $action, $identity, $cookieBased ? ['remembered' => true] : [], $by);
    }

    /**
     * Before the login form checks the credentials: whether HumHub will
     * refuse them unchecked, because the account is in the delay that
     * follows some failures. Login::afterValidate() asks the auth client
     * isDelayedLoginAction(), which is nextLoginPossibleTime in the future
     * (BaseFormClient::getDelayedLoginTime()); the same question is asked
     * here, before the attempt can move it.
     */
    public static function signInChecking($login): void
    {
        if (!$login instanceof \humhub\modules\user\models\forms\Login) {
            return;
        }
        $user = self::accountOf((string)$login->username);
        $until = $user === null ? 0 : (int)$user->getSettings()->get('nextLoginPossibleTime');
        if ($until > time()) {
            self::$refusedByDelay ??= new \WeakMap();
            self::$refusedByDelay[$login] = $until;
        }
    }

    /**
     * A failed check of a login form, recorded only for an account that
     * exists: the row names the account somebody tried to enter, as its
     * subject. What was typed is never recorded — not the password, and not
     * the name either when it matches no account: people type their
     * password in the name field. Nobody is signed in, so the row has no
     * actor; the IP address is not recorded, as everywhere in the module.
     *
     * A failed check is not yet a failed sign-in: the Calendar checks the
     * credentials of a CalDAV client as a password first and as a token
     * second (calendar\helpers\dav\CalDavAuth::auth()), and a phone that
     * syncs with a token would fail the first step every few minutes. So
     * the failures wait for the end of the request and are written only if
     * it ends with nobody signed in (flushFailedSignIns()). A request that
     * ends signed in drops them: also a signed-in user who fails a check of
     * a login form in the same request — HumHub has none.
     *
     * The attempts HumHub refuses during its delay are not each a row: they
     * are counted on the row of the failure before them (details.refused).
     * HumHub counts the failed checks of the Calendar too, so a phone that
     * syncs can put an account in the delay with no failure written: then
     * the first refused attempt gets a row of its own, refused: 1.
     */
    public static function signInFailed($login): void
    {
        if (!$login instanceof \humhub\modules\user\models\forms\Login) {
            return;
        }
        $until = self::$refusedByDelay[$login] ?? null;
        unset(self::$refusedByDelay[$login]);
        $user = self::accountOf((string)$login->username);
        if ($user === null) {
            return;
        }
        if (Yii::$app !== null) {
            // Detached first, so that it is attached once, and attached
            // again if the application that had it is gone with what it
            // left pending (a test, a process that serves many requests).
            self::onRequestEnd(false);
            self::onRequestEnd(true);
        }
        self::$failedSignIns[] = [(int)$user->id, $until];
    }

    /**
     * Writes the failed sign-ins of the request, unless it ends with a user
     * signed in: then a later step accepted the credentials, and nothing
     * failed. Called at the end of the request (onRequestEnd(), attached
     * only when there is something to write).
     */
    public static function flushFailedSignIns(): void
    {
        $pending = self::$failedSignIns;
        self::$failedSignIns = [];
        if (Yii::$app !== null) {
            self::onRequestEnd(false);
        }
        try {
            if (Yii::$app !== null && Yii::$app->has('user') && Yii::$app->user instanceof \yii\web\User
                && Yii::$app->user->getIdentity(false) !== null) {
                return;
            }
            foreach ($pending as [$userId, $until]) {
                $user = User::findOne(['id' => $userId]);
                if ($user === null) {
                    continue;
                }
                if ($until !== null && self::countRefusal($userId, $until)) {
                    continue;
                }
                self::record('auth', 'login_failed', $user, $until !== null ? ['refused' => 1] : []);
            }
        } catch (Throwable $e) {
            Yii::error('Audit of the failed sign-ins failed: ' . $e->getMessage(), 'audit-log');
        }
    }

    /**
     * Adds an attempt refused during the delay to the failed sign-in that
     * started it — the second and last change the module makes to a row
     * (the first is the mark of the cascades): it adds a fact, it takes
     * none away.
     *
     * The failure that started the delay is at most the longest delay of
     * the user module (failedLoginDelayTimes) before its end: only a row
     * that recent is that failure. An older one is another series — the
     * delay can follow checks that wrote no row, like the first step of a
     * calendar sync — and must not grow a count under an old time. False
     * when there is no such row: then the attempt gets a row of its own.
     */
    private static function countRefusal(int $userId, int $until): bool
    {
        if (!self::isEnabled()) {
            return true;
        }
        $delays = (array)(Yii::$app->getModule('user')->failedLoginDelayTimes ?? []);
        $since = $until - (int)($delays === [] ? 0 : max($delays)) - 5;
        $id = AuditEvent::find()->select('id')
            ->where(['category' => 'auth', 'action' => 'login_failed', 'subject_type' => 'user', 'subject_id' => (string)$userId])
            ->andWhere(['>=', 'created_at', date('Y-m-d H:i:s', $since)])
            ->orderBy(['id' => SORT_DESC])->limit(1)->scalar();
        if ($id === false || $id === null) {
            return false;
        }
        // CAST: MySQL 8 adds 1 to a JSON number as a double, and would
        // store "refused": 1.0, 2.0; MariaDB keeps the integer.
        AuditEvent::updateAll(
            ['details' => new Expression("JSON_SET(COALESCE(details, '{}'), '$.refused', CAST(COALESCE(JSON_EXTRACT(details, '$.refused'), 0) + 1 AS UNSIGNED))")],
            ['id' => $id],
        );

        return true;
    }

    /**
     * Attaches the writing of the failed sign-ins to the end of the request,
     * or detaches it. On the web, to the sending of the response: it is sent
     * by the error handler too (yii\web\ErrorHandler::renderException()),
     * and the 401 of a CalDAV client with a wrong password is an exception —
     * Application::EVENT_AFTER_REQUEST is never triggered for it, and the
     * failure would be lost. Elsewhere, to the end of the request.
     */
    private static function onRequestEnd(bool $attach): void
    {
        $response = Yii::$app->has('response', true) || Yii::$app instanceof \yii\web\Application ? Yii::$app->getResponse() : null;
        [$sender, $name] = $response instanceof \yii\web\Response
            ? [$response, \yii\web\Response::EVENT_AFTER_SEND]
            : [Yii::$app, \yii\base\Application::EVENT_AFTER_REQUEST];
        if ($attach) {
            $sender->on($name, [self::class, 'flushFailedSignIns']);
        } else {
            $sender->off($name, [self::class, 'flushFailedSignIns']);
        }
    }

    /** The account a login form names, by username or email; null for none. */
    private static function accountOf(string $name): ?User
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        $user = User::find()->where(['or', ['username' => $name], ['email' => $name]])->one();

        return $user instanceof User ? $user : null;
    }

    /**
     * The groups of the users: who is added to or removed from a group, and
     * made its manager. The administrators group is the one that makes a
     * system administrator: its rows say so.
     */
    public static function groupMemberAdded($groupUser): void
    {
        if ($groupUser instanceof GroupUser) {
            self::record('group', 'added', self::groupSubject((int)$groupUser->group_id), self::groupMemberFacts($groupUser)
                + ((int)$groupUser->is_group_manager === 1 ? ['manager' => true] : []));
        }
    }

    public static function groupMemberUpdated($groupUser, array $changed): void
    {
        if (!$groupUser instanceof GroupUser || !array_key_exists('is_group_manager', $changed)
            || (int)$changed['is_group_manager'] === (int)$groupUser->is_group_manager) {
            return;
        }
        self::record('group', 'role_changed', self::groupSubject((int)$groupUser->group_id), self::groupMemberFacts($groupUser) + [
            'manager' => ['from' => (bool)$changed['is_group_manager'], 'to' => (bool)$groupUser->is_group_manager],
        ]);
    }

    public static function groupMemberRemoved($groupUser): void
    {
        if ($groupUser instanceof GroupUser) {
            self::record('group', 'removed', self::groupSubject((int)$groupUser->group_id), self::groupMemberFacts($groupUser));
        }
    }

    /** A group created or deleted (its members go with it, without events). */
    public static function groupChanged(string $action, $group): void
    {
        if ($group instanceof Group) {
            self::record('group', $action, ['group', (string)$group->id, (string)$group->name],
                (int)$group->is_admin_group === 1 ? ['administrators' => true] : []);
        }
    }

    /**
     * A permission given or taken: of a group of users (GroupPermission),
     * of a role in a space (ContentContainerPermission), or the defaults of
     * all the spaces or all the profiles (ContentContainerDefaultPermission).
     *
     * The core stores no row for the default state (PermissionManager::
     * setGroupState()): an insert comes from the default, a delete goes
     * back to it. The permissions a user gives on their own profile are
     * self-service, like the settings of their own account.
     *
     * @param array|null $changed the old values of an update, null for an
     *        insert, false for a delete
     */
    public static function permissionWritten($record, $changed): void
    {
        if (!$record instanceof GroupPermission && !$record instanceof ContentContainerPermission
            && !$record instanceof ContentContainerDefaultPermission) {
            return;
        }
        if (is_array($changed) && (!array_key_exists('state', $changed) || (string)$changed['state'] === (string)$record->state)) {
            return;
        }
        $from = match (true) {
            $changed === null => BasePermission::STATE_DEFAULT,
            $changed === false => $record->state,
            default => $changed['state'],
        };
        $to = $changed === false ? BasePermission::STATE_DEFAULT : $record->state;

        $details = ['permission' => (string)$record->module_id . '.' . (string)$record->permission_id];
        if ($record instanceof GroupPermission) {
            $subject = self::groupSubject((int)$record->group_id);
        } elseif ($record instanceof ContentContainerDefaultPermission) {
            $kind = strtolower(substr(strrchr('\\' . (string)$record->contentcontainer_class, '\\'), 1));
            $subject = ['permission_default', $kind, $kind];
            $details['role'] = (string)$record->group_id;
        } else {
            $container = ContentContainer::findOne(['id' => $record->contentcontainer_id]);
            if ($container === null) {
                return;
            }
            if ($container->class === User::class && (int)$container->pk === self::actor()[0]) {
                return;
            }
            $subject = $container->class === Space::class
                ? ['space', (string)$container->pk, (string)Space::find()->select('name')->where(['id' => $container->pk])->scalar()]
                : ['user', (string)$container->pk, self::userLabel((int)$container->pk)];
            $details['role'] = (string)$record->group_id;
        }
        $details['state'] = ['from' => self::permissionState($from), 'to' => self::permissionState($to)];
        self::record('permission', 'changed', $subject, $details);
    }

    /**
     * A new password. The core keeps every password of a user and adds one
     * row per change (AccountController::actionChangePassword(), the
     * administration, the recovery of a forgotten password): the first row
     * of a user is part of its creation, already recorded as such. Only the
     * fact is recorded, never anything of the password. A change with no
     * user signed in is a recovery through the link sent by mail.
     */
    public static function passwordChanged($password): void
    {
        if (!$password instanceof Password) {
            return;
        }
        $earlier = Password::find()->where(['user_id' => $password->user_id])->andWhere(['<', 'id', $password->id])->exists();
        if (!$earlier) {
            return;
        }
        $user = User::findOne(['id' => (int)$password->user_id]);
        self::record('user', 'password_changed', $user ?? ['user', (string)$password->user_id, '']);
    }

    public static function moduleChanged(string $action, $event): void
    {
        $moduleId = $event instanceof Event && property_exists($event, 'moduleId') ? (string)$event->moduleId : '';
        if ($moduleId === '' || $moduleId === 'audit-log') {
            // The disabling of this module drops its own table: there is
            // nowhere to write the row, and the trail is gone with it. Its
            // enabling comes before the table exists (see record()).
            return;
        }
        self::record('module', $action, ['module', $moduleId, $moduleId]);
    }

    // --- Context. ---

    /** Called by the queue events around each job. */
    public static function setInJob(bool $inJob): void
    {
        if (!$inJob && self::$jobDepth > 0) {
            // The job is over: what it removed is no longer a candidate.
            unset(self::$removals[self::$jobDepth]);
        }
        self::$jobDepth = $inJob ? self::$jobDepth + 1 : max(0, self::$jobDepth - 1);
    }

    public static function inJob(): bool
    {
        return self::$jobDepth > 0;
    }

    /**
     * The source of the current action: web, api, console or queue.
     */
    public static function source(): int
    {
        if (self::inJob()) {
            return self::SOURCE_QUEUE;
        }
        if (Yii::$app instanceof \yii\console\Application) {
            return self::SOURCE_CONSOLE;
        }
        if (Yii::$app instanceof \yii\web\Application) {
            // The path is read defensively: a web application without a
            // request URI (the unit tests of HumHub, some CLI bootstraps)
            // throws on pathInfo, and the source must never cost the row.
            try {
                $request = Yii::$app->request;
                if ($request instanceof \yii\web\Request && str_starts_with((string)$request->pathInfo, 'api/')) {
                    return self::SOURCE_API;
                }
            } catch (Throwable) {
            }
            return self::SOURCE_WEB;
        }
        return self::SOURCE_CONSOLE;
    }

    /**
     * Whether a setting may be the hand of an administrator: only in web
     * requests outside the queue (the instant driver runs the jobs inside
     * the request).
     */
    public static function isAdministrativeContext(): bool
    {
        return Yii::$app instanceof \yii\web\Application && !self::inJob();
    }

    /**
     * Whether a setting is a secret: its name sounds like one, or its value
     * carries one. An innocent name proves nothing: "oembedProviders" holds
     * access tokens, a webhook address may hold a password. So an address
     * with credentials (scheme://user:password@host) and a key that sounds
     * like a secret inside the value (JSON, query string) count too.
     */
    public static function isSecret(string $name, $value = null): bool
    {
        $value = str_replace('\\/', '/', (string)$value);
        if (preg_match('~://[^\s"/?#@]+@|://[^\s"/@]*:[^\s"@]+@~', $value)
            || preg_match('~(?:' . implode('|', self::SECRET_PATTERNS) . ')[\w-]*["\']?\s*[=:]~i', $value)) {
            return true;
        }
        $name = strtolower($name);
        foreach (self::SECRET_PATTERNS as $pattern) {
            if (str_contains($name, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The value of a setting as the log keeps it: masked when secret,
     * truncated otherwise.
     */
    public static function settingValue(string $name, $value): string
    {
        if (self::isSecret($name, $value)) {
            return '(secret, not recorded)';
        }
        $value = (string)$value;

        return mb_strlen($value) > self::VALUE_MAX ? mb_substr($value, 0, self::VALUE_MAX) . '…' : $value;
    }

    // --- Helpers. ---

    private static function isEnabled(): bool
    {
        /** @var Module|null $module */
        $module = Yii::$app->getModule('audit-log');

        return $module !== null && (int)$module->settings->get('auditEnabled', 1) === 1;
    }

    /**
     * [id, label, impersonating] of the hand behind the action: the
     * signed-in user, or the administrator who impersonates them (then the
     * third element is the label of the user). [null, '', ''] in the console
     * and in the queue — the row says "no user" instead of inventing one.
     */
    private static function actor(): array
    {
        if (self::inJob() || !Yii::$app->has('user') || !(Yii::$app->user instanceof \yii\web\User)) {
            return [null, '', ''];
        }
        $user = Yii::$app->user->getIdentity(false);
        if (!$user instanceof User) {
            return [null, '', ''];
        }
        $by = Yii::$app->user instanceof \humhub\modules\user\components\User
            ? Yii::$app->user->getImpersonation()->getImpersonator()
            : null;
        if ($by !== null && (int)$by->id !== (int)$user->id) {
            return [(int)$by->id, self::displayName($by), self::displayName($user)];
        }

        return [(int)$user->id, self::displayName($user), ''];
    }

    /**
     * [type, id, label] of a subject: a model of HumHub, or an explicit
     * triple for the subjects that are not records (a module, a setting).
     */
    private static function describe($subject): array
    {
        if ($subject === null) {
            return ['', '', ''];
        }
        if (is_array($subject)) {
            return [(string)($subject[0] ?? ''), (string)($subject[1] ?? ''), (string)($subject[2] ?? '')];
        }
        if ($subject instanceof User) {
            return ['user', (string)$subject->id, self::displayName($subject)];
        }
        if ($subject instanceof Space) {
            return ['space', (string)$subject->id, (string)$subject->name];
        }
        if ($subject instanceof Content) {
            $short = substr(strrchr('\\' . (string)$subject->object_model, '\\'), 1);
            // The label is the type and the number, never the text.
            return ['content', (string)$subject->id, strtolower($short) . ' #' . (int)$subject->object_id];
        }
        if (is_object($subject)) {
            $short = substr(strrchr('\\' . get_class($subject), '\\'), 1);
            $id = method_exists($subject, 'getPrimaryKey') ? $subject->getPrimaryKey() : '';
            return [strtolower($short), is_scalar($id) ? (string)$id : '', ''];
        }

        return ['', (string)$subject, ''];
    }

    /**
     * The display name at the time of the action. The username, not the
     * profile name, would change less, but the name is what an
     * administrator recognises; both are in the row when they differ.
     */
    private static function displayName(User $user): string
    {
        $name = trim((string)$user->displayName);
        $username = (string)$user->username;
        if ($name === '' || $name === $username) {
            return $username;
        }

        return $name . ' (' . $username . ')';
    }

    private static function userLabel(int $id): string
    {
        $user = User::findOne(['id' => $id]);

        return $user === null ? '#' . $id : self::displayName($user);
    }

    private static function userStatus(int $status): string
    {
        return match ($status) {
            User::STATUS_ENABLED => 'enabled',
            User::STATUS_NEED_APPROVAL => 'need_approval',
            User::STATUS_SOFT_DELETED => 'soft_deleted',
            User::STATUS_DEACTIVATED => 'deactivated',
            default => (string)$status,
        };
    }

    /**
     * The facts of a content that a row may carry: its type, its author
     * and its container — never its text.
     */
    private static function contentFacts(Content $content): array
    {
        $facts = ['author' => self::userLabel((int)$content->created_by)];
        $container = $content->contentcontainer_id ? ContentContainer::findOne(['id' => $content->contentcontainer_id]) : null;
        if ($container !== null) {
            $facts['container'] = self::containerKey((string)$container->class, (int)$container->pk);
        }

        return $facts;
    }

    /** A container as the rows name it: "space #12", "user #3". */
    public static function containerKey(string $class, int $id): string
    {
        return strtolower(substr(strrchr('\\' . $class, '\\'), 1)) . ' #' . $id;
    }

    private static function groupSubject(int $groupId): array
    {
        $group = Group::findOne(['id' => $groupId]);

        return ['group', (string)$groupId, $group === null ? '' : (string)$group->name];
    }

    private static function groupMemberFacts(GroupUser $groupUser): array
    {
        $facts = ['user' => self::userLabel((int)$groupUser->user_id)];
        $group = Group::findOne(['id' => (int)$groupUser->group_id]);
        if ($group !== null && (int)$group->is_admin_group === 1) {
            // Membership of this group is what makes a system administrator.
            $facts['administrators'] = true;
        }

        return $facts;
    }

    private static function permissionState($state): string
    {
        return match ((string)$state) {
            (string)BasePermission::STATE_ALLOW => 'allow',
            (string)BasePermission::STATE_DENY => 'deny',
            default => 'default',
        };
    }

    private static function membershipAction(int $status): string
    {
        return match ($status) {
            Membership::STATUS_INVITED => 'invited',
            Membership::STATUS_APPLICANT => 'applied',
            default => 'added',
        };
    }

    private static function membershipSubject(Membership $membership): array
    {
        $space = Space::findOne(['id' => $membership->space_id]);

        return ['space', (string)$membership->space_id, $space === null ? '' : (string)$space->name];
    }

    private static function isAuditedSetting($setting): bool
    {
        if (!$setting instanceof Setting && !$setting instanceof ContentContainerSetting) {
            return false;
        }
        $module = (string)$setting->module_id;
        $name = (string)$setting->name;
        if (in_array($name, self::STATE_SETTINGS[$module] ?? [], true)) {
            return false;
        }
        foreach (self::STATE_SETTING_PREFIXES[$module] ?? [] as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return false;
            }
        }
        // No hand, no accountability: a web request without a signed-in
        // user cannot be an administrative change — what it writes is a
        // cache, or the self-service of a registration.
        if (self::actor()[0] === null) {
            return false;
        }
        if ($setting instanceof ContentContainerSetting) {
            $container = ContentContainer::findOne(['id' => $setting->contentcontainer_id]);
            [$actorId] = self::actor();
            if ($container !== null && $container->class === User::class && $actorId !== null && (int)$container->pk === $actorId) {
                // The actor's own account: self-service, not administration.
                return false;
            }
        }

        return true;
    }

    private static function settingSubject($setting): array
    {
        $name = (string)$setting->module_id . '.' . (string)$setting->name;
        if ($setting instanceof ContentContainerSetting) {
            $container = ContentContainer::findOne(['id' => $setting->contentcontainer_id]);
            $owner = $container === null ? '' : strtolower(substr(strrchr('\\' . $container->class, '\\'), 1)) . ' #' . (int)$container->pk;

            return ['container_setting', mb_substr($name, 0, 64), trim($owner . ' ' . $name)];
        }

        return ['setting', mb_substr($name, 0, 64), $name];
    }
}
