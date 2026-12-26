<?php
namespace ProcessWire;

/**
 * Account features of the app: settings, self-registration storage, single-use tokens, mails and the rule that
 * every e-mail address belongs to at most one account.
 *
 * - Registrations wait in `mfauth_registrations` until their link is confirmed; the account is created only then.
 * - Single-use tokens (`issueToken()`, `consumeToken()`) are stored as SHA-256 hashes only, never in plain text.
 * - Expired registrations and tokens are removed hourly by LazyCron.
 * - Saving a user whose e-mail address (case and surrounding spaces ignored) belongs to another user is rejected.
 * - Every login (AppApi tokens and PHP sessions, the admin included) of an account ends when its password changes, when
 *   it is saved unpublished or with a role of $config->loginDisabledRoles, and when it is deleted, wherever this happens
 *   (admin, API, scripts), and with revokeLogins(). Only the session in which a password is changed goes on.
 *   Status changes without hooks ($pages->addStatus(), saves with noHooks) are not seen; AppApi still refuses the
 *   tokens of such accounts while they are inactive.
 * - A saved password also clears the mail counter of the password resets for the address of the account (AccountApi).
 * - Sessions end by a number per account (`mfauth_sessions`): a login stores it in the session, revokeLogins() counts it
 *   up, and init() logs out a session with another number. A missing number counts as 0, so sessions from before the
 *   table existed stay valid until the logins of their account are ended.
 * - Account mails link only to the frontend base URL of the SeoMaestro configuration, never to the host of the
 *   request; without it no account mail is sent. `$config->mfAuthDisableAccountMails = true` (per server, for test
 *   systems) switches account mails off.
 */
class MfAuth extends WireData implements Module {
	const logName = 'mf_auth';

	const tableRegistrations = 'mfauth_registrations';
	const tablePasswordForgot = 'mfauth_password_forgot';
	const tableTokens = 'mfauth_tokens';
	const tableSessions = 'mfauth_sessions';

	/** Lifetime of a registration and its confirmation link in seconds. */
	const REGISTRATION_TTL = 86400;

	/** Role of accounts created by self-registration. */
	const REGISTRATION_ROLE = 'app-user';

	/** Permission that gives access to the admin. */
	const ADMIN_PERMISSION = 'page-edit';

	/** Token purpose and lifetime (seconds) of the link that sets a new password. */
	const TOKEN_PASSWORD_RESET = 'password-reset';

	const PASSWORD_RESET_TTL = 3600;

	/** Token purpose and lifetime (seconds) of the link that confirms a new e-mail address. */
	const TOKEN_EMAIL_CHANGE = 'email-change';

	const EMAIL_CHANGE_TTL = 86400;

	/** @var array<int, array{type: string, to: string, subject: string, body: string, bodyHTML: string}> */
	protected static $deferredMails = [];

	/** @var callable[] Work that runs after the response was sent */
	protected static $deferredTasks = [];

	/** Whether the response has been sent (deferred work is running). */
	protected static $responseSent = false;

	/** @var array<int, true> IDs of accounts whose password is being saved */
	protected static $passwordChanges = [];

	/** Seconds to wait for the lock of an e-mail address or an account (lockEmail(), lockAccount()). */
	protected static $lockTimeout = 10;

	public static function getModuleInfo() {
		return [
			'title' => 'MF Auth',
			'summary' => 'Settings for the app login and self-registration',
			'version' => '1.3.0',
			'author' => 'Sebastian Schendel',
			'icon' => 'user-plus',
			'requires' => [
				'PHP>=7.2.0',
				'ProcessWire>=3.0.98'
			],
			'autoload' => true,
			'singular' => true
		];
	}

	public function init() {
		$this->addHookBefore('Pages::saveReady', $this, 'hookUniqueEmail');
		$this->addHookBefore('Pages::saveFieldReady', $this, 'hookUniqueEmailField');
		$this->addHookAfter('Pages::saveReady', $this, 'hookNotePasswordChange');
		$this->addHookAfter('Pages::saveFieldReady', $this, 'hookNotePasswordChange');
		$this->addHookAfter('Pages::savedPageOrField', $this, 'hookAccountSaved');
		$this->addHookAfter('Pages::statusChangeReady', $this, 'hookAccountStatusChange');
		$this->addHookAfter('Pages::deleted', $this, 'hookAccountDeleted');
		$this->addHookAfter('LazyCron::everyHour', $this, 'hookCleanup');
		$this->addHookAfter('Session::loginSuccess', $this, 'hookLoginSuccess');
		$this->addHookAfter('Session::login', $this, 'hookLogin');
		$this->addHookAfter('Auth::createRefreshToken', $this, 'hookRefreshTokenCreated');
		$this->endOutdatedSession();
	}

	public function ___install() {
		$this->createDBTables();
	}

	/**
	 * Throws if the tables cannot be brought up to date, so ProcessWire keeps the old version and the upgrade runs
	 * again on the next refresh.
	 */
	public function ___upgrade($fromVersion, $toVersion) {
		$this->createDBTables();
		$this->removeObsoleteSettings();
	}

	/**
	 * Account mails are switched off in $config now (per server), not in the module configuration that travels with
	 * database dumps.
	 */
	protected function removeObsoleteSettings() {
		$modules = $this->wire('modules');
		$data = $modules->getConfig($this);
		if (is_array($data) && array_key_exists('disable_account_mails', $data)) {
			unset($data['disable_account_mails']);
			$modules->saveConfig($this, $data);
		}
	}

	/**
	 * Creates the tables, or brings `mfauth_registrations` of version 1.1 to the current columns. Can run more than
	 * once. Registrations of version 1.1 belonged to a removed feature and cannot be confirmed: they are removed.
	 * Registrations store no password (it is chosen on confirmation); password columns of a pre-release are dropped.
	 */
	protected function createDBTables() {
		$database = $this->wire('database');

		$database->exec('CREATE TABLE IF NOT EXISTS `' . self::tableRegistrations . '` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`created` datetime NOT NULL,
			PRIMARY KEY (`id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 AUTO_INCREMENT=1');

		$columns = $database->query('SHOW COLUMNS FROM `' . self::tableRegistrations . '`')->fetchAll(\PDO::FETCH_COLUMN);
		if (in_array('user_id', $columns, true) || in_array('token', $columns, true)) {
			$database->exec('DELETE FROM `' . self::tableRegistrations . '`');
			$drop = [];
			foreach (['user_id', 'token'] as $column) {
				if (in_array($column, $columns, true)) {
					$drop[] = 'DROP COLUMN `' . $column . '`';
				}
			}
			$database->exec('ALTER TABLE `' . self::tableRegistrations . '` ' . implode(', ', $drop));
		}
		if (!in_array('token_hash', $columns, true)) {
			$database->exec('ALTER TABLE `' . self::tableRegistrations . '` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
			$database->exec('ALTER TABLE `' . self::tableRegistrations . '`
				ADD `expires` int(10) unsigned NOT NULL,
				ADD `email` varchar(191) NOT NULL,
				ADD `first_name` varchar(128) NOT NULL,
				ADD `last_name` varchar(128) NOT NULL,
				ADD `token_hash` char(64) NOT NULL,
				ADD UNIQUE KEY `email` (`email`),
				ADD UNIQUE KEY `token_hash` (`token_hash`),
				ADD KEY `expires` (`expires`)');
		}
		$drop = [];
		foreach (['pass_salt', 'pass_hash'] as $column) {
			if (in_array($column, $columns, true)) {
				$drop[] = 'DROP COLUMN `' . $column . '`';
			}
		}
		if (!empty($drop)) {
			$database->exec('ALTER TABLE `' . self::tableRegistrations . '` ' . implode(', ', $drop));
		}

		$database->exec('CREATE TABLE IF NOT EXISTS `' . self::tableTokens . '` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`purpose` varchar(64) NOT NULL,
			`token_hash` char(64) NOT NULL,
			`payload` mediumtext NOT NULL,
			`created` datetime NOT NULL,
			`expires` int(10) unsigned NOT NULL,
			PRIMARY KEY (`id`),
			UNIQUE KEY `token_hash` (`token_hash`),
			KEY `expires` (`expires`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci AUTO_INCREMENT=1');

		$database->exec('CREATE TABLE IF NOT EXISTS `' . self::tableSessions . '` (
			`user_id` int(10) unsigned NOT NULL,
			`generation` int(10) unsigned NOT NULL,
			PRIMARY KEY (`user_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

		$database->exec('CREATE TABLE IF NOT EXISTS `' . self::tablePasswordForgot . '` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`created` datetime NOT NULL,
			`user_id` int(11) NOT NULL,
			`token` varchar(100) NOT NULL,
			PRIMARY KEY (`id`)
			) ENGINE=InnoDB DEFAULT CHARSET=latin1 AUTO_INCREMENT=1');

		$this->message('MfAuth: database tables are up to date.');
	}

	/**
	 * Whether visitors may register themselves (setting "activate_registration").
	 */
	public function isRegistrationActive(): bool {
		return (bool) $this->get('activate_registration');
	}

	// ---- Single-use tokens -------------------------------------------------------------------------------------

	/**
	 * Creates a single-use token for a purpose (e.g. "password-forgot") and stores its hash with the payload.
	 *
	 * @param string $purpose Name of the purpose; a token is only accepted for the same purpose
	 * @param array $payload Data that consumeToken() returns (JSON encodable)
	 * @param int $ttl Lifetime in seconds
	 *
	 * @return string The token (URL-safe); it is not stored and cannot be retrieved later
	 */
	public static function issueToken(string $purpose, array $payload, int $ttl): string {
		if ($purpose === '' || strlen($purpose) > 64) {
			throw new WireException('Invalid token purpose.');
		}
		if ($ttl < 1) {
			throw new WireException('The token lifetime must be positive.');
		}

		$token = self::newToken();
		$query = wire('database')->prepare('INSERT INTO `' . self::tableTokens . '` (`purpose`, `token_hash`, `payload`, `created`, `expires`) VALUES (:purpose, :hash, :payload, :created, :expires)');
		$query->execute([
			':purpose' => $purpose,
			':hash' => self::hashToken($token),
			':payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
			':created' => date('Y-m-d H:i:s'),
			':expires' => time() + $ttl,
		]);

		return $token;
	}

	/**
	 * Uses up a token: returns its payload once, if the token exists for this purpose and has not expired.
	 * A token that was used, expired, is unknown or belongs to another purpose gives null.
	 */
	public static function consumeToken(string $purpose, string $token): ?array {
		if ($purpose === '' || !self::isWellFormedToken($token)) {
			return null;
		}

		$database = wire('database');
		$hash = self::hashToken($token);
		$query = $database->prepare('SELECT `id`, `payload`, `expires` FROM `' . self::tableTokens . '` WHERE `token_hash`=:hash AND `purpose`=:purpose');
		$query->execute([':hash' => $hash, ':purpose' => $purpose]);
		$row = $query->fetch(\PDO::FETCH_ASSOC);
		if (!$row) {
			return null;
		}

		// Only the request that deletes the row may use it.
		$delete = $database->prepare('DELETE FROM `' . self::tableTokens . '` WHERE `id`=:id AND `token_hash`=:hash');
		$delete->execute([':id' => (int) $row['id'], ':hash' => $hash]);
		if ($delete->rowCount() !== 1 || (int) $row['expires'] <= time()) {
			return null;
		}

		$payload = json_decode((string) $row['payload'], true);

		return is_array($payload) ? $payload : null;
	}

	/**
	 * The payload of a token that exists for this purpose and has not expired, without using it up; null otherwise.
	 */
	public static function peekToken(string $purpose, string $token): ?array {
		if ($purpose === '' || !self::isWellFormedToken($token)) {
			return null;
		}

		$query = wire('database')->prepare('SELECT `payload` FROM `' . self::tableTokens . '` WHERE `token_hash`=:hash AND `purpose`=:purpose AND `expires`>:now');
		$query->execute([':hash' => self::hashToken($token), ':purpose' => $purpose, ':now' => time()]);
		$payload = $query->fetchColumn();
		if ($payload === false) {
			return null;
		}
		$payload = json_decode((string) $payload, true);

		return is_array($payload) ? $payload : null;
	}

	protected static function newToken(): string {
		return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
	}

	protected static function hashToken(string $token): string {
		return hash('sha256', $token);
	}

	protected static function isWellFormedToken(string $token): bool {
		return preg_match('/^[A-Za-z0-9_-]{20,200}$/', $token) === 1;
	}

	// ---- Registrations -----------------------------------------------------------------------------------------

	/**
	 * Stores a registration and returns the token of its confirmation link. A registration that is still open for
	 * the same address is replaced, so its earlier link stops working.
	 *
	 * @param array{email: string, first_name: string, last_name: string} $registration
	 */
	public static function saveRegistration(array $registration): string {
		$token = self::newToken();
		$query = wire('database')->prepare('INSERT INTO `' . self::tableRegistrations . '`
			(`created`, `expires`, `email`, `first_name`, `last_name`, `token_hash`)
			VALUES (:created, :expires, :email, :first_name, :last_name, :token_hash)
			ON DUPLICATE KEY UPDATE `created`=VALUES(`created`), `expires`=VALUES(`expires`), `first_name`=VALUES(`first_name`),
				`last_name`=VALUES(`last_name`), `token_hash`=VALUES(`token_hash`)');
		$query->execute([
			':created' => date('Y-m-d H:i:s'),
			':expires' => time() + self::REGISTRATION_TTL,
			':email' => self::normalizeEmail($registration['email']),
			':first_name' => (string) $registration['first_name'],
			':last_name' => (string) $registration['last_name'],
			':token_hash' => self::hashToken($token),
		]);

		return $token;
	}

	/**
	 * Gives an open registration of this address a new confirmation link (the earlier one stops working) and a new
	 * lifetime. Returns the new token, or null if the address has no open registration.
	 */
	public static function renewRegistration(string $email): ?string {
		$database = wire('database');
		$email = self::normalizeEmail($email);
		$query = $database->prepare('SELECT `id` FROM `' . self::tableRegistrations . '` WHERE `email`=:email AND `expires`>:now');
		$query->execute([':email' => $email, ':now' => time()]);
		$row = $query->fetch(\PDO::FETCH_ASSOC);
		if (!$row) {
			return null;
		}

		$token = self::newToken();
		$update = $database->prepare('UPDATE `' . self::tableRegistrations . '` SET `token_hash`=:hash, `expires`=:expires WHERE `id`=:id AND `expires`>:now');
		$update->execute([':hash' => self::hashToken($token), ':expires' => time() + self::REGISTRATION_TTL, ':id' => (int) $row['id'], ':now' => time()]);
		if ($update->rowCount() !== 1) {
			return null;
		}

		return $token;
	}

	/**
	 * Whether a confirmation token belongs to an open registration that has not expired. Does not use up the token.
	 */
	public static function hasOpenRegistration(string $token): bool {
		$row = self::findRegistrationRow($token);

		return $row !== null && (int) $row['expires'] > time();
	}

	/**
	 * Locks the open registration of a confirmation token until the running transaction ends, and returns it.
	 * A parallel request with the same token waits for the lock and then finds the registration removed. Unknown and
	 * expired tokens give null. Call it inside a transaction and remove the registration with removeRegistration()
	 * once its account is saved.
	 *
	 * @return array{id: int, email: string, first_name: string, last_name: string}|null
	 */
	public static function lockRegistration(string $token): ?array {
		if (!wire('database')->inTransaction()) {
			throw new WireException('lockRegistration() needs a transaction.');
		}
		$row = self::findRegistrationRow($token, true);
		if ($row === null || (int) $row['expires'] <= time()) {
			return null;
		}

		return [
			'id' => (int) $row['id'],
			'email' => (string) $row['email'],
			'first_name' => (string) $row['first_name'],
			'last_name' => (string) $row['last_name'],
		];
	}

	public static function removeRegistration(int $id): void {
		$query = wire('database')->prepare('DELETE FROM `' . self::tableRegistrations . '` WHERE `id`=:id');
		$query->execute([':id' => $id]);
	}

	/**
	 * The stored registration of a confirmation token, expired or not, or null.
	 */
	protected static function findRegistrationRow(string $token, bool $forUpdate = false): ?array {
		if (!self::isWellFormedToken($token)) {
			return null;
		}

		try {
			$query = wire('database')->prepare('SELECT * FROM `' . self::tableRegistrations . '` WHERE `token_hash`=:hash' . ($forUpdate ? ' FOR UPDATE' : ''));
			$query->execute([':hash' => self::hashToken($token)]);
			$row = $query->fetch(\PDO::FETCH_ASSOC);
		} catch (\PDOException $e) {
			// Tables of an older version (before Modules > Refresh): no registration can be confirmed yet.
			wire('log')->save(self::logName, 'Registrations cannot be read; refresh the modules to upgrade MfAuth.');
			return null;
		}

		return is_array($row) ? $row : null;
	}

	/**
	 * Removes expired registrations and tokens. Returns the number of removed rows.
	 */
	public static function cleanupExpired(): int {
		$database = wire('database');
		$removed = 0;
		foreach ([self::tableRegistrations, self::tableTokens] as $table) {
			$query = $database->prepare('DELETE FROM `' . $table . '` WHERE `expires`<=:now');
			$query->execute([':now' => time()]);
			$removed += $query->rowCount();
		}

		return $removed;
	}

	public function hookCleanup(HookEvent $event) {
		try {
			self::cleanupExpired();
		} catch (\Throwable $e) {
			$this->wire('log')->save(self::logName, 'Cleanup of expired registrations and tokens failed: ' . get_class($e));
		}
	}

	// ---- Accounts ----------------------------------------------------------------------------------------------

	/**
	 * Form in which e-mail addresses are compared: without surrounding spaces, lower case.
	 */
	public static function normalizeEmail(string $email): string {
		return mb_strtolower(trim($email));
	}

	/**
	 * ID of a user (any status) with this e-mail address, case and surrounding spaces ignored; 0 if there is none.
	 */
	public static function findUserIdByEmail(string $email, int $excludeUserId = 0): int {
		$email = self::normalizeEmail($email);
		if ($email === '') {
			return 0;
		}

		$field = wire('fields')->get('email');
		$templateIds = array_map('intval', (array) wire('config')->userTemplateIDs);
		if (!$field || empty($templateIds)) {
			return 0;
		}

		$query = wire('database')->prepare('SELECT e.`pages_id` FROM `' . $field->getTable() . '` e
			JOIN `pages` p ON p.`id`=e.`pages_id`
			WHERE p.`templates_id` IN (' . implode(',', $templateIds) . ') AND LOWER(TRIM(e.`data`))=:email AND e.`pages_id`<>:exclude
			ORDER BY e.`pages_id` LIMIT 1');
		$query->execute([':email' => $email, ':exclude' => $excludeUserId]);

		return (int) $query->fetchColumn();
	}

	/**
	 * Whether an account has access to the admin: superuser, or a role with the permission page-edit.
	 */
	public static function isAdminAccount(User $u): bool {
		if (!$u->id || $u->isGuest()) {
			return false;
		}
		if ($u->isSuperuser()) {
			return true;
		}
		foreach ($u->roles as $role) {
			if ($role->hasPermission(self::ADMIN_PERMISSION)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an account may log in: not the guest, not unpublished or in the trash, no role of
	 * $config->loginDisabledRoles (the rule of AppApi, Auth::isUserAllowed(), when AppApi is installed).
	 */
	public static function isActiveAccount(User $u): bool {
		if (!$u->id || $u->isGuest() || $u->isUnpublished() || $u->isTrash()) {
			return false;
		}
		if (class_exists(Auth::class, false)) {
			return (bool) Auth::getInstance()->isUserAllowed($u);
		}

		return (bool) wire('session')->allowLogin($u->name, $u);
	}

	/**
	 * Fingerprint of the stored password and e-mail address of an account. Links for an account store it, so they
	 * stop working once the password (every save of a password gets a new salt, see AccountApi) or the address
	 * changed. Read from the database, so unsaved changes do not count. Keyed with $config->userAuthSalt.
	 */
	public static function accountFingerprint(User $u): string {
		$database = wire('database');
		$values = [(string) (int) $u->id];
		foreach (['pass' => '`data`, `salt`', 'email' => '`data`'] as $fieldName => $columns) {
			$field = wire('fields')->get($fieldName);
			if (!$field) {
				$values[] = '';
				continue;
			}
			$query = $database->prepare('SELECT ' . $columns . ' FROM `' . $field->getTable() . '` WHERE `pages_id`=:id');
			$query->execute([':id' => (int) $u->id]);
			$row = $query->fetch(\PDO::FETCH_NUM);
			$row = is_array($row) ? $row : [];
			$values[] = $fieldName === 'email' ? self::normalizeEmail((string) ($row[0] ?? '')) : implode('$', array_map('strval', $row));
		}
		$key = (string) wire('config')->userAuthSalt;

		return hash_hmac('sha256', implode("\n", $values), $key !== '' ? $key : self::class);
	}

	/**
	 * The stored password of an account, read from the database: another request may have changed it since the account
	 * was loaded.
	 */
	public static function storedPassword(User $u): Password {
		$password = wire()->wire(new Password());
		$query = wire('database')->prepare('SELECT `data`, `salt` FROM `' . wire('fields')->get('pass')->getTable() . '` WHERE `pages_id`=:id');
		$query->execute([':id' => (int) $u->id]);
		$row = $query->fetch(\PDO::FETCH_ASSOC);
		if (is_array($row)) {
			$password->hash = (string) $row['data'];
			$password->salt = (string) $row['salt'];
		}

		return $password;
	}

	protected static function isUserPage(Page $page): bool {
		return in_array((int) $page->template->id, array_map('intval', (array) wire('config')->userTemplateIDs), true);
	}

	/**
	 * Notes that the password of an account is part of a save, so hookAccountSaved() can end its logins once the save
	 * is done. The changes passed to Pages::savedPageOrField do not always contain the password.
	 */
	public function hookNotePasswordChange(HookEvent $event) {
		$page = $event->arguments(0);
		if (!$page instanceof User || !$page->id || !self::isUserPage($page)) {
			return;
		}
		$field = $event->arguments(1);
		$fieldName = $field instanceof Field ? $field->name : (string) $field;
		if ($fieldName === 'pass' || ($fieldName === '' && $page->isChanged('pass'))) {
			self::$passwordChanges[(int) $page->id] = true;
		}
	}

	/**
	 * Ends every login of an account after its password was saved, and after a save that leaves it inactive
	 * (unpublished or a role of $config->loginDisabledRoles), so the logins stay ended when it is activated again.
	 */
	public function hookAccountSaved(HookEvent $event) {
		$page = $event->arguments(0);
		if (!$page instanceof User || !$page->id || $page->isGuest() || !self::isUserPage($page)) {
			return;
		}
		$id = (int) $page->id;
		$passwordChanged = isset(self::$passwordChanges[$id]) || in_array('pass', (array) $event->arguments(1), true);
		unset(self::$passwordChanges[$id]);

		if ($passwordChanged) {
			$this->revokeLogins($id, 'password changed');
			$this->keepCurrentSession($id);
			self::clearPasswordResetQuota($page);
		} elseif (!self::isActiveAccount($page)) {
			$this->revokeLogins($id, 'account inactive');
		}
	}

	/**
	 * Lets the account get password reset mails again after its password was saved: somebody who knew the old password
	 * may have used up the mails to its address. A failure is logged, the password is saved in any case.
	 */
	protected static function clearPasswordResetQuota(User $user): void {
		try {
			$email = trim((string) $user->getUnformatted('email'));
			if ($email === '') {
				return;
			}
			require_once wire('config')->paths->site . 'api/AccountApi.class.php';
			AccountApi::clearPasswordResetQuota($email);
		} catch (\Throwable $e) {
			wire('log')->save(self::logName, 'Counter of the reset mails of account ' . (int) $user->id . ' could not be cleared (' . get_class($e) . ').');
		}
	}

	/**
	 * Ends every login of an account whose status changes to or from unpublished or trash. This hook also sees the
	 * silent status changes of $pages->editor()->addStatus(), removeStatus() and saveStatus(), which trigger no save
	 * hooks (a status change by page id without a Page object triggers no hook at all). It
	 * runs before the status is written; ending the logins again when the account becomes active makes sure that no
	 * login from before the deactivation comes back.
	 */
	public function hookAccountStatusChange(HookEvent $event) {
		$page = $event->arguments(0);
		if (!$page instanceof User || !$page->id || $page->isGuest() || !self::isUserPage($page)) {
			return;
		}
		$inactiveFlags = Page::statusUnpublished | Page::statusTrash;
		$previous = $page->statusPrevious;
		$wasInactive = $previous !== null && ((int) $previous & $inactiveFlags);

		if ((int) $page->status & $inactiveFlags) {
			$this->revokeLogins((int) $page->id, 'account inactive');
		} elseif ($wasInactive) {
			$this->revokeLogins((int) $page->id, 'account active again');
		}
	}

	/**
	 * Ends the logins of a deleted account. A failure is logged, not thrown: the account is gone already, its tokens
	 * do not work any more, and ProcessWire still has to remove the references to it after this hook.
	 */
	public function hookAccountDeleted(HookEvent $event) {
		$page = $event->arguments(0);
		if (!$page instanceof Page || !$page->id || !self::isUserPage($page)) {
			return;
		}
		try {
			$this->revokeLogins((int) $page->id, 'account deleted');
			self::forgetSessionGeneration((int) $page->id);
		} catch (\Throwable $e) {
			wire('log')->save(self::logName, 'Logins of deleted account ' . (int) $page->id . ' could not be ended (' . get_class($e) . ').');
		}
	}

	/**
	 * Ends every login of an account: revokes its AppApi tokens and ends its PHP sessions, the one of this request
	 * included. Returns the number of revoked tokens. A failure is logged and thrown, so it does not go unnoticed.
	 * Hookable, e.g. to end logins of other systems as well.
	 */
	public function ___revokeLogins(int $userId, string $reason): int {
		try {
			$count = class_exists(Auth::class, false) ? Auth::revokeAllTokens($userId) : 0;
			self::endSessions($userId);
		} catch (\Throwable $e) {
			wire('log')->save(self::logName, 'Logins of account ' . $userId . ' could not be ended (' . $reason . ', ' . get_class($e) . ').');
			throw $e;
		}
		if ($count > 0) {
			wire('log')->save(self::logName, 'Logins of account ' . $userId . ' ended (' . $reason . '): ' . $count . '.');
		}

		return $count;
	}

	// ---- Sessions ----------------------------------------------------------------------------------------------

	/**
	 * Logs out the PHP session of this request if the logins of its account were ended since it logged in. Runs in
	 * init(), before ProcessWire resolves the requested page or file: ProcessWire checks the session itself while it
	 * starts, before any module can hook into it. Costs one query by primary key per request of a logged-in session,
	 * nothing for guests.
	 */
	protected function endOutdatedSession(): void {
		$session = $this->wire('session');
		$userId = (int) $session->get('_user', 'id');
		if ($userId < 1) {
			return;
		}
		$generation = self::sessionGeneration($userId);
		if ($generation !== null && $generation !== (int) $session->getFor(self::class, 'generation')) {
			$session->logout();
		}
	}

	/**
	 * Notes in the session of a login how often the logins of its account were ended before.
	 */
	public function hookLoginSuccess(HookEvent $event) {
		$user = $event->arguments(0);
		$this->wire('session')->setFor(self::class, 'generation', (int) self::sessionGeneration((int) $user->id));
	}

	/**
	 * A login only succeeds if the password that was checked is still the stored one: otherwise its session ends and
	 * the caller gets the answer of a failed login. Compared after hookLoginSuccess() noted the number, so a password
	 * that is saved later ends the session with all others. Logins without a password (Session::forceLogin()) are left
	 * alone.
	 */
	public function hookLogin(HookEvent $event) {
		$user = $event->return;
		if (!$user instanceof User || $event->arguments(2) === true || self::isPasswordCurrent($user)) {
			return;
		}

		$this->wire('session')->logout();
		$this->logOvertakenLogin($user);
		$event->return = null;
	}

	/**
	 * Lets the session of this request go on after its logins were ended, if it was up to date before.
	 */
	protected function keepCurrentSession(int $userId): void {
		$session = $this->wire('session');
		if ((int) $session->get('_user', 'id') !== $userId) {
			return;
		}
		$generation = self::sessionGeneration($userId);
		if ($generation !== null && (int) $session->getFor(self::class, 'generation') === $generation - 1) {
			$session->setFor(self::class, 'generation', $generation);
		}
	}

	/**
	 * How often the logins of an account were ended; null while the table does not exist (before Modules > Refresh).
	 */
	protected static function sessionGeneration(int $userId): ?int {
		try {
			$query = wire('database')->prepare('SELECT `generation` FROM `' . self::tableSessions . '` WHERE `user_id`=:id');
			$query->execute([':id' => $userId]);

			return (int) $query->fetchColumn();
		} catch (\PDOException $e) {
			self::ignoreMissingTable($e);

			return null;
		}
	}

	/**
	 * Ends every PHP session of an account: sessions with a lower number are logged out by their next request.
	 */
	protected static function endSessions(int $userId): void {
		try {
			$query = wire('database')->prepare('INSERT INTO `' . self::tableSessions . '` (`user_id`, `generation`) VALUES (:id, 1) ON DUPLICATE KEY UPDATE `generation`=`generation`+1');
			$query->execute([':id' => $userId]);
		} catch (\PDOException $e) {
			self::ignoreMissingTable($e);
			wire('log')->save(self::logName, 'Sessions of account ' . $userId . ' could not be ended; refresh the modules to upgrade MfAuth.');
		}
	}

	protected static function forgetSessionGeneration(int $userId): void {
		try {
			$query = wire('database')->prepare('DELETE FROM `' . self::tableSessions . '` WHERE `user_id`=:id');
			$query->execute([':id' => $userId]);
		} catch (\PDOException $e) {
			self::ignoreMissingTable($e);
		}
	}

	/**
	 * Throws every database error except the one of a missing table (SQLSTATE 42S02).
	 */
	protected static function ignoreMissingTable(\PDOException $e): void {
		if ((string) $e->getCode() !== '42S02') {
			throw $e;
		}
	}

	/**
	 * Refuses the refresh token of a login whose password was changed after it was checked: removes the token and
	 * answers like a failed login. A change that is saved later finds the token and ends it.
	 */
	public function hookRefreshTokenCreated(HookEvent $event) {
		$user = $this->wire('user');
		if (self::isPasswordCurrent($user)) {
			return;
		}

		$payload = json_decode((string) base64_decode(strtr(explode('.', (string) $event->return)[1] ?? '', '-_', '+/')), true);
		$query = $this->wire('database')->prepare('DELETE FROM `' . AppApi::tableApptokens . '` WHERE `token_id`=:token AND `user_id`=:user');
		$query->execute([':token' => (string) ($payload['jti'] ?? ''), ':user' => (int) $user->id]);
		$this->logOvertakenLogin($user);

		throw new AuthException('Login not successful', 401, ['errorcode' => 'login_not_successful']);
	}

	/**
	 * Whether the password of a loaded account is still the stored one.
	 */
	protected static function isPasswordCurrent(User $user): bool {
		$password = $user->getUnformatted('pass');

		return $password instanceof Password && hash_equals((string) self::storedPassword($user)->hash, (string) $password->hash);
	}

	protected function logOvertakenLogin(User $user): void {
		$this->wire('log')->save(self::logName, 'Login of account ' . (int) $user->id . ' refused: the password was changed meanwhile.');
	}

	// ---- Locks -------------------------------------------------------------------------------------------------

	/**
	 * Takes the lock of an e-mail address (normalized, per database), so checking that the address is free and saving
	 * it cannot interleave with another request for the same address. Waits up to 10 seconds; false if the lock could
	 * not be had. Release it with unlockEmail().
	 */
	public static function lockEmail(string $email): bool {
		return self::lock(self::emailLockName($email));
	}

	public static function unlockEmail(string $email): void {
		self::unlock(self::emailLockName($email));
	}

	/**
	 * Takes the lock of an account, so checking its password or link and saving a new password cannot interleave with
	 * another request that does the same. Waits like lockEmail(). Release it with unlockAccount().
	 */
	public static function lockAccount(int $userId): bool {
		return self::lock(self::accountLockName($userId));
	}

	public static function unlockAccount(int $userId): void {
		self::unlock(self::accountLockName($userId));
	}

	public static function accountLockName(int $userId): string {
		return 'mfauth-account-' . md5(wire('config')->dbName . '|' . $userId);
	}

	protected static function lock(string $name): bool {
		$query = wire('database')->prepare('SELECT GET_LOCK(:name, :timeout)');
		$query->execute(['name' => $name, 'timeout' => self::$lockTimeout]);
		$locked = (int) $query->fetchColumn() === 1;
		$query->closeCursor();

		return $locked;
	}

	protected static function unlock(string $name): void {
		try {
			$query = wire('database')->prepare('SELECT RELEASE_LOCK(:name)');
			$query->execute(['name' => $name]);
			$query->closeCursor();
		} catch (\Throwable $e) {
			// The database releases named locks when the connection closes.
		}
	}

	/**
	 * Name of the lock of an address: at most 64 characters, the limit of MySQL.
	 */
	public static function emailLockName(string $email): string {
		return 'mfauth-email-' . md5(wire('config')->dbName . '|' . self::normalizeEmail($email));
	}

	/**
	 * Rejects saving a user whose new e-mail address already belongs to another user.
	 */
	public function hookUniqueEmail(HookEvent $event) {
		$page = $event->arguments(0);
		if (!$page instanceof Page || !self::isUserPage($page) || !$page->template->hasField('email')) {
			return;
		}
		if ($page->id && (!$page->isChanged('email') || self::isStoredEmail($page))) {
			return;
		}
		$this->checkUniqueEmail($page);
	}

	public function hookUniqueEmailField(HookEvent $event) {
		$page = $event->arguments(0);
		$field = $event->arguments(1);
		$fieldName = $field instanceof Field ? $field->name : (string) $field;
		if ($fieldName !== 'email' || !$page instanceof Page || !self::isUserPage($page)) {
			return;
		}
		// Only a changed address is checked, so saving an account keeps working for duplicates from before the rule.
		// saveField() marks the field as changed in any case, so the stored address decides.
		if ($page->id && self::isStoredEmail($page)) {
			return;
		}
		$this->checkUniqueEmail($page);
	}

	/**
	 * Whether the address of the page is the one stored for it (case and surrounding spaces ignored).
	 */
	protected static function isStoredEmail(Page $page): bool {
		$query = wire('database')->prepare('SELECT `data` FROM `' . wire('fields')->get('email')->getTable() . '` WHERE `pages_id`=:id');
		$query->execute([':id' => (int) $page->id]);
		$stored = $query->fetchColumn();

		return $stored !== false && self::normalizeEmail((string) $stored) === self::normalizeEmail((string) $page->getUnformatted('email'));
	}

	protected function checkUniqueEmail(Page $page) {
		$email = (string) $page->getUnformatted('email');
		if (trim($email) === '') {
			return;
		}
		if (self::findUserIdByEmail($email, (int) $page->id) > 0) {
			throw new WireException($this->_('This e-mail address already belongs to another account.'));
		}
	}

	// ---- Mails -------------------------------------------------------------------------------------------------

	/**
	 * Sends an account mail. With `$config->mfAuthDisableAccountMails` nothing is sent; the log notes the mail type.
	 * Behind PHP-FPM the mail goes out after the response was sent, so the response time does not tell whether a
	 * mail was sent. Errors are logged without address, subject or body.
	 */
	public static function sendMail(string $type, string $to, string $subject, string $body, string $bodyHTML): void {
		if (self::accountMailsDisabled()) {
			wire('log')->save(self::logName, 'Account mail not sent (account mails are disabled): ' . $type);
			return;
		}

		$mail = ['type' => $type, 'to' => $to, 'subject' => $subject, 'body' => $body, 'bodyHTML' => $bodyHTML];
		if (self::$responseSent || PHP_SAPI === 'cli' || !function_exists('fastcgi_finish_request')) {
			self::deliverMail($mail);
			return;
		}

		if (empty(self::$deferredMails)) {
			register_shutdown_function([self::class, 'deliverDeferredMails']);
		}
		self::$deferredMails[] = $mail;
	}

	/**
	 * Whether account mails are switched off on this server: `$config->mfAuthDisableAccountMails = true` (test
	 * systems). Missing means mails are sent.
	 */
	public static function accountMailsDisabled(): bool {
		return wire('config')->mfAuthDisableAccountMails === true;
	}

	/**
	 * Frontend base URL for links in account mails, without trailing slash: the base URL of the SeoMaestro
	 * configuration, or '' if none is set. Never derived from the request, whose Host header the client chooses.
	 */
	public static function frontendBaseUrl(): string {
		$baseUrl = trim((string) wire('modules')->getConfig('SeoMaestro', 'baseUrl'));
		if (!preg_match('#^https?://[^/\s]+#i', $baseUrl)) {
			return '';
		}

		return rtrim($baseUrl, '/');
	}

	/**
	 * Runs work after the response was sent (behind PHP-FPM), so the response time does not depend on it: e.g. what
	 * an answer must not reveal, such as whether an account exists. Without PHP-FPM, and on the command line, the work
	 * runs at once. Errors of deferred work are logged, never shown.
	 */
	public static function afterResponse(callable $task): void {
		if (self::$responseSent || PHP_SAPI === 'cli' || !function_exists('fastcgi_finish_request')) {
			$task();
			return;
		}

		if (empty(self::$deferredTasks)) {
			register_shutdown_function([self::class, 'runDeferredTasks']);
		}
		self::$deferredTasks[] = $task;
	}

	public static function runDeferredTasks(): void {
		if (empty(self::$deferredTasks)) {
			return;
		}
		if (function_exists('fastcgi_finish_request')) {
			fastcgi_finish_request();
		}
		self::$responseSent = true;
		while (!empty(self::$deferredTasks)) {
			$task = array_shift(self::$deferredTasks);
			try {
				$task();
			} catch (\Throwable $e) {
				wire('log')->save(self::logName, 'Deferred account work failed (' . get_class($e) . ').');
			}
		}
	}

	public static function deliverDeferredMails(): void {
		if (empty(self::$deferredMails)) {
			return;
		}
		if (function_exists('fastcgi_finish_request')) {
			fastcgi_finish_request();
		}
		$mails = self::$deferredMails;
		self::$deferredMails = [];
		foreach ($mails as $mail) {
			self::deliverMail($mail);
		}
	}

	protected static function deliverMail(array $mail): void {
		try {
			$wireMail = wireMail();
			$wireMail->header('X-Mailer', self::frontendBaseUrl());
			$wireMail->to($mail['to']);
			$wireMail->subject($mail['subject']);
			$wireMail->body($mail['body']);
			$wireMail->bodyHTML($mail['bodyHTML']);
			if (!$wireMail->send()) {
				wire('log')->save(self::logName, 'Account mail not sent: ' . $mail['type']);
			}
		} catch (\Throwable $e) {
			wire('log')->save(self::logName, 'Account mail failed: ' . $mail['type'] . ' (' . get_class($e) . ')');
		}
	}
}
