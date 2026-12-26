<?php

declare(strict_types=1);
namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProcessWire\AccountApi;
use ProcessWire\AppApiException;
use ProcessWire\Application;
use ProcessWire\Auth;
use ProcessWire\FieldtypePage;
use ProcessWire\GeneralApi;
use ProcessWire\HookEvent;
use ProcessWire\MfAuth;
use ProcessWire\Page;
use ProcessWire\User;
use Tests\Support\Fixtures;

use function ProcessWire\wire;

/**
 * Account management of the app (AccountApi, MfAuth):
 * - Password forgotten: the same answer for an address, a user name, an unknown login and an admin account; only
 *   active accounts without admin access get a reset link (1 hour, single use, only its hash is stored).
 * - Password reset: the token is checked before the password; a missing or short password keeps the token. The reset
 *   ends every login of the account. Links stop working once the password or the address changed meanwhile.
 * - Profile (name, birthdate) for every logged-in account; answers like GET auth.
 * - E-mail change with password: confirmation link to the new address (24 hours), a notice to the old one; a taken
 *   address gets the same answer and the mail "you already have an account". The new address counts only after the
 *   confirmation and only while it is still free. After it the old address gets one mail, whatever the counters say.
 * - Password change: a new refresh token for this device, every other login ends. Logout everywhere. Deleting the
 *   account with password: references and tokens are removed, a mail confirms it.
 * - Admin accounts manage address, password and deletion in the admin (403 account_managed_in_admin, before the
 *   password is checked).
 * - Hooks: a password change, unpublishing (also silently with $pages->editor()->addStatus()), the role login-disabled and
 *   deleting an account in the admin end every login of the account; other saves keep them. A deletion ends the
 *   logins and removes the references even if ending them in the hook fails.
 * - An address is checked and saved under its lock, in the e-mail confirmation and in the registration.
 * - Mails are limited per address and purpose: registrations and e-mail changes never use up the mails with reset
 *   links or the notices to the current address. A saved password clears the counter of the reset links, and only that.
 * - A password change by another request counts at once: the old password is refused, a login that was checked with it
 *   gets no token, a link requested with it does not work, and a second change at the same time is refused.
 *
 * Mails are never sent: a hook replaces WireMail::send() and records them. Log lines of MfAuth are recorded instead
 * of written. The test creates its own users, a portrait and tokens (names and addresses with the prefix below) and
 * removes them again. Settings and $config values are only changed in this process.
 */
final class AccountManagementTest extends TestCase {
	private const PREFIX = 'test-fixture-acctmgmt-';

	private const PASSWORD = 'correct-horse-battery';

	private const NEW_PASSWORD = 'staple-battery-horse';

	/** Existing role of the test database with the permission page-edit. */
	private const ADMIN_ROLE = 'redakteur';

	/** Role of the test database without page-edit, listed in $config->loginDisabledRoles (default of ProcessWire). */
	private const DISABLED_ROLE = 'login-disabled';

	/** @var string[] */
	private array $hookIds = [];

	/** @var array<int, array{to: array, subject: string, body: string, bodyHTML: string}> */
	private array $mails = [];

	/** @var string[] */
	private array $logLines = [];

	private array $savedServer = [];

	private array $savedGet = [];

	private mixed $savedApplication = null;

	private mixed $savedDisableMails = null;

	private mixed $savedLoginDisabledRoles = null;

	private ?array $savedSeoConfig = null;

	public static function setUpBeforeClass(): void {
		$path = wire('config')->paths->AppApi;
		require_once $path . 'classes/Auth.php';
		require_once $path . 'classes/Router.php';
		require_once wire('config')->paths->site . 'api/AccountApi.class.php';
		require_once wire('config')->paths->site . 'api/GeneralApi.class.php';
		self::removeFixtures();
	}

	public static function tearDownAfterClass(): void {
		self::removeFixtures();
	}

	protected function setUp(): void {
		$this->savedServer = $_SERVER;
		$this->savedGet = $_GET;
		$_GET = [];
		// A client address of its own per test, so the request counters of other tests do not count.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(1, 254);
		unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_AUTHORIZATION']);

		$config = wire('config');
		$this->savedDisableMails = $config->mfAuthDisableAccountMails;
		$config->mfAuthDisableAccountMails = false;
		$this->savedLoginDisabledRoles = $config->loginDisabledRoles;
		$this->assertNotSame('', self::configuredBase(), 'The test database has a SeoMaestro base URL.');

		$auth = Auth::getInstance();
		$this->savedApplication = $this->getProtected($auth, 'application');
		$application = wire('modules')->get('AppApi')->getApplication(self::applicationId());
		$this->assertInstanceOf(Application::class, $application);
		$this->assertSame(Application::authtypeDoubleJWT, $application->getAuthtype());
		$this->setProtected($auth, 'application', $application);

		// Never send mails, never write to the shared logs.
		$this->hookIds[] = wire()->addHookBefore('WireMail::send', function (HookEvent $event): void {
			$mail = $event->object;
			$this->mails[] = [
				'to' => array_values((array) $mail->get('to')),
				'subject' => (string) $mail->get('subject'),
				'body' => (string) $mail->get('body'),
				'bodyHTML' => (string) $mail->get('bodyHTML'),
			];
			$event->replace = true;
			$event->return = 1;
		});
		$this->hookIds[] = wire()->addHookBefore('WireLog::save', function (HookEvent $event): void {
			if (in_array($event->arguments(0), [MfAuth::logName, \ProcessWire\AppApi::logAccess, 'session'], true)) {
				if ($event->arguments(0) === MfAuth::logName) {
					$this->logLines[] = (string) $event->arguments(1);
				}
				$event->replace = true;
				$event->return = true;
			}
		});
		$this->hookIds[] = wire()->addHookBefore('Session::loginSuccess', function (HookEvent $event): void {
			$event->replace = true;
		});
		$this->hookIds[] = wire()->addHookBefore('Session::loginFailure', function (HookEvent $event): void {
			$event->replace = true;
		});
	}

	protected function tearDown(): void {
		foreach ($this->hookIds as $hookId) {
			wire()->removeHook($hookId);
		}
		$this->hookIds = [];
		$_SERVER = $this->savedServer;
		$_GET = $this->savedGet;
		$this->setProtected(Auth::getInstance(), 'application', $this->savedApplication);
		$config = wire('config');
		$config->mfAuthDisableAccountMails = $this->savedDisableMails;
		$config->loginDisabledRoles = $this->savedLoginDisabledRoles;
		if ($this->savedSeoConfig !== null) {
			$this->seoConfigs()->configData(wire('modules')->getModuleID('SeoMaestro'), $this->savedSeoConfig);
			$this->savedSeoConfig = null;
		}
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		self::removeFixtures();
	}

	/**
	 * Removes test users (by name and by address), their tokens, the test portraits, the tokens of the account
	 * routes that belong to test users, request counters and login throttle rows.
	 */
	private static function removeFixtures(): void {
		$database = wire('database');
		$users = wire('users');
		$pages = wire('pages');
		foreach ($pages->find('name^=' . self::PREFIX . ', template=portrait, include=all') as $portrait) {
			$pages->delete($portrait);
		}
		$emailTable = wire('fields')->get('email')->getTable();
		$query = $database->prepare('SELECT `pages_id` FROM `' . $emailTable . '` WHERE `data` LIKE :pattern');
		$query->execute([':pattern' => self::PREFIX . '%@example.com']);
		$ids = array_unique(array_merge($users->findIDs('name^=' . self::PREFIX . ', include=all'), array_map('intval', $query->fetchAll(\PDO::FETCH_COLUMN))));
		foreach ($ids as $id) {
			$user = $users->get('id=' . (int) $id . ', include=all');
			if (!$user->id || !str_starts_with((string) $user->name, self::PREFIX) && !str_starts_with((string) $user->email, self::PREFIX)) {
				continue;
			}
			self::removeAccountTokens((int) $user->id);
			$database->exec('DELETE FROM `' . \ProcessWire\AppApi::tableApptokens . '` WHERE `user_id`=' . (int) $user->id);
			$user->of(false);
			$user->removeStatus(Page::statusLocked);
			$users->delete($user);
		}
		wire('cache')->delete(AccountApi::THROTTLE_PREFIX . '*');
		wire('cache')->delete(AccountApi::ADDRESS_PREFIX . '*');
		$database->exec("DELETE FROM `session_login_throttle` WHERE `name` LIKE 'test-fixture-acctmgmt-%'");
		$pages->uncacheAll();
	}

	/**
	 * Removes reset and e-mail change tokens of a user (payload user id).
	 */
	private static function removeAccountTokens(int $userId): void {
		$query = wire('database')->prepare('DELETE FROM `' . MfAuth::tableTokens . '` WHERE `purpose` IN (:reset, :change) AND CAST(JSON_EXTRACT(`payload`, \'$.user\') AS UNSIGNED)=:id');
		$query->execute([':reset' => MfAuth::TOKEN_PASSWORD_RESET, ':change' => MfAuth::TOKEN_EMAIL_CHANGE, ':id' => $userId]);
	}

	// ---- Routes ----------------------------------------------------------------------------------------------

	public function testAccountRoutesExistIndependentOfRegistration(): void {
		$this->assertSame(
			[
				['OPTIONS', 'password-forgot'], ['POST', 'password-forgot'],
				['OPTIONS', 'password-reset'], ['POST', 'password-reset'],
				['OPTIONS', 'email-change/confirm'], ['POST', 'email-change/confirm'],
				['OPTIONS', 'profile'], ['POST', 'profile'],
				['OPTIONS', 'email-change'], ['POST', 'email-change'],
				['OPTIONS', 'password-change'], ['POST', 'password-change'],
				['OPTIONS', 'logout-all'], ['POST', 'logout-all'],
				['OPTIONS', 'delete'], ['POST', 'delete'],
			],
			array_map(fn (array $route) => [$route[0], $route[1]], AccountApi::managementRoutes())
		);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function loggedInRoutes(): array {
		return [
			'profile' => ['updateProfile'],
			'email-change' => ['requestEmailChange'],
			'password-change' => ['changePassword'],
			'logout-all' => ['logoutAll'],
			'delete' => ['deleteAccount'],
		];
	}

	#[DataProvider('loggedInRoutes')]
	public function testLoggedInRoutesNeedALogin(string $method): void {
		wire('users')->setCurrentUser(wire('users')->getGuestUser());

		$this->assertApiError(401, 'user_not_logged_in', $this->catchApiException(fn () => AccountApi::$method((object) [
			'first_name' => 'A', 'email' => $this->address('guest'), 'password' => self::PASSWORD, 'current_password' => self::PASSWORD,
		])));
	}

	// ---- Password forgotten ----------------------------------------------------------------------------------

	public function testPasswordForgotAnswersAlikeAndSendsALinkOnlyToActiveNormalAccounts(): void {
		$byEmail = $this->newUser('forgot-email', 'app-user');
		$byName = $this->newUser('forgot-name', 'app-user');
		$admin = $this->newUser('forgot-admin', self::ADMIN_ROLE);
		$inactive = $this->newUser('forgot-inactive', 'app-user', null, true);
		$disabled = $this->newUser('forgot-disabled', 'app-user');
		$disabled->of(false);
		$disabled->addRole(self::DISABLED_ROLE);
		wire('users')->save($disabled);
		$this->assertContains(self::DISABLED_ROLE, (array) wire('config')->loginDisabledRoles);

		$results = [
			'address (upper case)' => AccountApi::passwordForgot((object) ['login' => strtoupper($byEmail->email)]),
			'user name' => AccountApi::passwordForgot((object) ['login' => $byName->name]),
			'unknown address' => AccountApi::passwordForgot((object) ['login' => $this->address('forgot-unknown')]),
			'unknown name' => AccountApi::passwordForgot((object) ['login' => self::PREFIX . 'nobody']),
			'admin by address' => AccountApi::passwordForgot((object) ['login' => $admin->email]),
			'admin by name' => AccountApi::passwordForgot((object) ['login' => $admin->name]),
			'inactive' => AccountApi::passwordForgot((object) ['login' => $inactive->email]),
			// More requests than one client may send: a second client from here on.
			'login disabled by address' => $this->fromClient('198.51.100.255', fn () => AccountApi::passwordForgot((object) ['login' => $disabled->email])),
			'login disabled by name' => AccountApi::passwordForgot((object) ['login' => $disabled->name]),
			'empty' => AccountApi::passwordForgot((object) ['login' => '']),
			'missing' => AccountApi::passwordForgot((object) []),
		];

		foreach ($results as $label => $result) {
			$this->assertSame(['success' => true, 'responseCode' => 202], $result, $label);
		}
		$this->assertSame([[$byEmail->email], [$byName->email]], array_column($this->mails, 'to'));
		$base = self::configuredBase();
		foreach ($this->mails as $mail) {
			$this->assertMatchesRegularExpression('#' . preg_quote($base, '#') . '/passwort-zuruecksetzen\?token=[A-Za-z0-9_-]{43}\r\n#', $mail['body']);
			$this->assertStringContainsString('Hallo Testperson,', $mail['body']);
			$this->assertStringContainsString('/passwort-zuruecksetzen?token=', $mail['bodyHTML']);
		}
		$this->assertSame(1, $this->countAccountTokens(MfAuth::TOKEN_PASSWORD_RESET, $byEmail));
		$this->assertSame(1, $this->countAccountTokens(MfAuth::TOKEN_PASSWORD_RESET, $byName));
		$this->assertSame(0, $this->countAccountTokens(MfAuth::TOKEN_PASSWORD_RESET, $admin));
		$this->assertSame(0, $this->countAccountTokens(MfAuth::TOKEN_PASSWORD_RESET, $inactive));
		$this->assertSame(0, $this->countAccountTokens(MfAuth::TOKEN_PASSWORD_RESET, $disabled));
	}

	public function testResetTokenIsStoredAsHashOnly(): void {
		$user = $this->newUser('forgot-hash', 'app-user');
		AccountApi::passwordForgot((object) ['login' => $user->email]);
		$token = $this->tokenFromMail(0, '/passwort-zuruecksetzen');

		$this->assertSame(1, $this->countTokens($token));
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . MfAuth::tableTokens . '` WHERE `token_hash`=:token OR `payload` LIKE :like');
		$query->execute([':token' => $token, ':like' => '%' . $token . '%']);
		$this->assertSame(0, (int) $query->fetchColumn());
		$query = wire('database')->prepare('SELECT `expires` FROM `' . MfAuth::tableTokens . '` WHERE `token_hash`=:hash');
		$query->execute([':hash' => hash('sha256', $token)]);
		$this->assertEqualsWithDelta(time() + 3600, (int) $query->fetchColumn(), 5);
	}

	public function testPasswordForgotMailsArePerAddressLimited(): void {
		$user = $this->newUser('forgot-limit', 'app-user');
		for ($i = 0; $i < AccountApi::ADDRESS_LIMIT + 2; $i++) {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.' . (10 + $i);
			$this->assertSame(['success' => true, 'responseCode' => 202], AccountApi::passwordForgot((object) ['login' => $i % 2 ? $user->name : $user->email]));
		}

		$this->assertCount(AccountApi::ADDRESS_LIMIT, $this->mails);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function otherAccountMails(): array {
		return [
			'registrations' => ['register'],
			'registrations sent again' => ['resendRegistration'],
			'e-mail changes' => ['requestEmailChange'],
		];
	}

	#[DataProvider('otherAccountMails')]
	public function testOtherMailsDoNotUseUpTheResetLinks(string $method): void {
		$user = $this->newUser('forgot-quota', 'app-user');
		$this->fillMailQuota($method, $user);
		$this->mails = [];

		$this->assertSame(['success' => true, 'responseCode' => 202], AccountApi::passwordForgot((object) ['login' => $user->email]));

		$this->assertSame([[$user->email]], array_column($this->mails, 'to'));
		$this->tokenFromMail(0, '/passwort-zuruecksetzen');
	}

	/**
	 * Requests a mail of this kind to the address of the account until no more mails go out to it.
	 */
	private function fillMailQuota(string $method, User $user): void {
		$current = wire('user');
		$first = count($this->mails);
		for ($i = 0; $i < AccountApi::ADDRESS_LIMIT + 2; $i++) {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.' . (60 + $i);
			if ($method === 'requestEmailChange') {
				wire('users')->setCurrentUser($user);
				AccountApi::requestEmailChange((object) ['email' => $this->address('quota-' . $i), 'password' => self::PASSWORD]);
				wire('users')->setCurrentUser($current);
			} else {
				AccountApi::$method((object) ['first_name' => 'Testperson', 'last_name' => 'Test', 'email' => $user->email, 'privacy_accepted' => true]);
			}
		}
		$sent = array_filter(array_slice($this->mails, $first), fn (array $mail) => $mail['to'] === [$user->email]);
		$this->assertCount(AccountApi::ADDRESS_LIMIT, $sent, 'Still at most three mails of one kind.');
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function passwordChanges(): array {
		return [
			'password change in the app' => ['changePassword'],
			'password reset with a link' => ['passwordReset'],
			'password saved in the admin' => ['admin save'],
			'password saved as single field' => ['admin saveField'],
		];
	}

	#[DataProvider('passwordChanges')]
	public function testANewPasswordMakesResetLinksPossibleAgain(string $method): void {
		$user = $this->newUser('forgot-again', 'app-user');
		$token = $this->fillResetQuota($user);

		$this->setNewPassword($user, $method, $token);
		$this->mails = [];
		AccountApi::passwordForgot((object) ['login' => $user->email]);

		$this->assertSame([[$user->email]], array_column($this->mails, 'to'));
		$newToken = $this->tokenFromMail(0, '/passwort-zuruecksetzen');
		$this->assertSame(['success' => true], AccountApi::passwordReset((object) ['token' => $newToken, 'password' => 'another-password-123']));
	}

	#[DataProvider('passwordChanges')]
	public function testANewPasswordClearsOnlyTheResetCounterOfItsAddress(string $method): void {
		$user = $this->newUser('forgot-counters', 'app-user');
		$other = $this->newUser('forgot-counters-other', 'app-user');
		$token = $this->fillResetQuota($user);
		$this->fillResetQuota($other);
		foreach ([$user, $other] as $account) {
			$this->fillMailQuota('register', $account);
			$this->fillMailQuota('requestEmailChange', $account);
		}
		$before = $this->mailCounters();

		$this->setNewPassword($user, $method, $token);

		$after = $this->mailCounters();
		$cleared = array_keys(array_diff_key($before, $after));
		$this->assertCount(1, $cleared);
		$this->assertStringStartsWith(AccountApi::ADDRESS_PREFIX . AccountApi::ADDRESS_QUOTA_PASSWORD_RESET . '-', $cleared[0]);
		unset($before[$cleared[0]]);
		$this->assertSame($before, $after, 'All other counters stay as they were.');
		$this->mails = [];
		AccountApi::passwordForgot((object) ['login' => $other->email]);
		$this->assertSame([], $this->mails, 'The other address still gets no link.');
	}

	public function testAFailedPasswordChangeKeepsTheResetCounter(): void {
		$user = $this->newUser('forgot-failed', 'app-user');
		$token = $this->fillResetQuota($user);
		$before = $this->mailCounters();

		wire('users')->setCurrentUser($this->reload($user));
		$this->assertApiError(403, 'wrong_password', $this->catchApiException(fn () => AccountApi::changePassword((object) ['current_password' => 'wrong-password-123', 'password' => self::NEW_PASSWORD])));
		$this->assertApiError(400, 'invalid_parameters', $this->catchApiException(fn () => AccountApi::changePassword((object) ['current_password' => self::PASSWORD, 'password' => 'short'])));
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		$this->assertApiError(400, 'invalid_parameters', $this->catchApiException(fn () => AccountApi::passwordReset((object) ['token' => $token, 'password' => 'short'])));
		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::passwordReset((object) ['token' => self::randomToken(), 'password' => self::NEW_PASSWORD])));

		$this->assertSame($before, $this->mailCounters());
		$this->mails = [];
		AccountApi::passwordForgot((object) ['login' => $user->email]);
		$this->assertSame([], $this->mails);
	}

	#[DataProvider('passwordChanges')]
	public function testANewPasswordIsSavedEvenIfTheResetCounterCannotBeCleared(string $method): void {
		$user = $this->newUser('forgot-clear-fails', 'app-user');
		$token = $this->fillResetQuota($user);
		$before = $this->mailCounters();
		$cache = wire('cache');
		$this->setCache(wire()->wire(new class() extends \ProcessWire\WireCache {
			public function delete($name) {
				if (is_string($name) && str_starts_with($name, AccountApi::ADDRESS_PREFIX)) {
					throw new \RuntimeException('Clearing failed.');
				}

				return parent::delete($name);
			}
		}));
		try {
			$this->setNewPassword($user, $method, $token);
		} finally {
			$this->setCache($cache);
		}

		$this->assertTrue($this->reload($user)->pass->matches(self::NEW_PASSWORD));
		$this->assertSame($before, $this->mailCounters());
		$this->assertContains('Counter of the reset mails of account ' . $user->id . ' could not be cleared (RuntimeException).', $this->logLines);
	}

	/**
	 * Requests reset links until the address of the account gets no more. Returns the token of the first one.
	 */
	private function fillResetQuota(User $user): string {
		$first = count($this->mails);
		for ($i = 0; $i < AccountApi::ADDRESS_LIMIT + 1; $i++) {
			AccountApi::passwordForgot((object) ['login' => $user->email]);
		}
		$this->assertCount($first + AccountApi::ADDRESS_LIMIT, $this->mails, 'The last request sent no link.');
		// The client may still send further requests.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(100, 254);

		return $this->tokenFromMail($first, '/passwort-zuruecksetzen');
	}

	private function setNewPassword(User $user, string $method, string $resetToken): void {
		$user = $this->reload($user);
		match ($method) {
			'changePassword' => (function () use ($user): void {
				wire('users')->setCurrentUser($user);
				$result = AccountApi::changePassword((object) ['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD]);
				wire('users')->setCurrentUser(wire('users')->getGuestUser());
				$this->assertSame(['refresh_token', 'username'], array_keys($result));
			})(),
			'passwordReset' => $this->assertSame(['success' => true], AccountApi::passwordReset((object) ['token' => $resetToken, 'password' => self::NEW_PASSWORD])),
			'admin save' => (function () use ($user): void {
				$user->of(false);
				$user->pass = self::NEW_PASSWORD;
				wire('users')->save($user);
			})(),
			'admin saveField' => (function () use ($user): void {
				$user->of(false);
				$user->pass = self::NEW_PASSWORD;
				wire('pages')->saveField($user, 'pass');
			})(),
		};
	}

	/**
	 * All mail counters per address: cache name => counted times.
	 *
	 * @return array<string, string>
	 */
	private function mailCounters(): array {
		$query = wire('database')->prepare('SELECT `name`, `data` FROM `caches` WHERE `name` LIKE :prefix ORDER BY `name`');
		$query->execute([':prefix' => AccountApi::ADDRESS_PREFIX . '%']);

		return $query->fetchAll(\PDO::FETCH_KEY_PAIR);
	}

	public function testPasswordForgotIsThrottledPerClient(): void {
		for ($i = 0; $i < AccountApi::THROTTLE_LIMIT; $i++) {
			AccountApi::passwordForgot((object) ['login' => $this->address('forgot-throttle-' . $i)]);
		}

		$this->assertApiError(429, 'too_many_requests', $this->catchApiException(fn () => AccountApi::passwordForgot((object) ['login' => $this->address('forgot-throttle-x')])));
	}

	public function testPasswordForgotWithoutFrontendBaseUrlSendsNothing(): void {
		$this->setSeoBaseUrl('');
		$user = $this->newUser('forgot-no-base', 'app-user');

		$this->assertSame(['success' => true, 'responseCode' => 202], AccountApi::passwordForgot((object) ['login' => $user->email]));

		$this->assertSame([], $this->mails);
		$this->assertContains('Account mail not sent (no frontend base URL configured): password-reset', $this->logLines);
	}

	// ---- Password reset --------------------------------------------------------------------------------------

	public function testPasswordResetSetsThePasswordAndEndsEveryLogin(): void {
		$user = $this->newUser('reset', 'app-user');
		$first = $this->login($user);
		$second = $this->login($user);
		$token = $this->resetToken($user);

		$this->assertSame(['success' => true], AccountApi::passwordReset((object) ['token' => $token, 'password' => self::NEW_PASSWORD]));

		$user = $this->reload($user);
		$this->assertTrue($user->pass->matches(self::NEW_PASSWORD));
		$this->assertFalse($user->pass->matches(self::PASSWORD));
		$this->assertSame(0, $this->countApptokens($user));
		foreach ([$first, $second] as $device) {
			$this->assertFalse($this->accessWorks($device['access']), 'access token');
			$this->assertFalse($this->refreshWorks($device['refresh']), 'refresh token');
		}
		$this->assertArrayHasKey('refresh_token', $this->login($user, self::NEW_PASSWORD)['login']);
	}

	public function testResetTokenIsSingleUse(): void {
		$user = $this->newUser('reset-once', 'app-user');
		$token = $this->resetToken($user);
		AccountApi::passwordReset((object) ['token' => $token, 'password' => self::NEW_PASSWORD]);

		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::passwordReset((object) ['token' => $token, 'password' => 'another-password-123'])));
		$this->assertTrue($this->reload($user)->pass->matches(self::NEW_PASSWORD));
	}

	public function testExpiredOrUnknownResetTokenIsRejected(): void {
		$user = $this->newUser('reset-expired', 'app-user');
		$expired = $this->resetToken($user);
		$this->expireToken($expired);

		foreach (['expired' => $expired, 'unknown' => self::randomToken(), 'empty' => ''] as $label => $token) {
			$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::passwordReset((object) ['token' => $token, 'password' => self::NEW_PASSWORD])), $label);
		}
		$this->assertTrue($this->reload($user)->pass->matches(self::PASSWORD));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function changesMeanwhile(): array {
		return [
			'password changed in the admin' => ['admin password'],
			'password reset with another link (same password)' => ['other link'],
			'password changed in the app' => ['app password'],
			'address changed' => ['address'],
			'account became an admin account' => ['admin role'],
			'account unpublished' => ['unpublished'],
		];
	}

	#[DataProvider('changesMeanwhile')]
	public function testResetLinkStopsWorkingAfterAChangeMeanwhile(string $change): void {
		$user = $this->newUser('reset-meanwhile', 'app-user');
		$token = $this->resetToken($user);

		$this->changeAccount($user, $change);

		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::passwordReset((object) ['token' => $token, 'password' => 'yet-another-password'])));
		$this->assertFalse($this->reload($user)->pass->matches('yet-another-password'));
	}

	/**
	 * @return array<string, array{mixed, string}>
	 */
	public static function unusablePasswords(): array {
		return [
			'missing' => [null, 'required'],
			'empty' => ['', 'required'],
			'not a string' => [['correct-horse-battery'], 'required'],
			'9 characters' => ['123456789', 'password_too_short'],
			'9 multibyte characters' => ['äöüäöüäöü', 'password_too_short'],
			'only spaces' => ['            ', 'password_edge_spaces'],
			'one space' => [' ', 'password_edge_spaces'],
			'9 characters and a space' => ['123456789 ', 'password_edge_spaces'],
			'short with a space' => [' short', 'password_edge_spaces'],
			'space at the start' => [' ' . self::NEW_PASSWORD, 'password_edge_spaces'],
			'line break at the end' => [self::NEW_PASSWORD . "\n", 'password_edge_spaces'],
		];
	}

	/**
	 * Every character that String.prototype.trim() of JavaScript removes.
	 */
	public function testPasswordsMayNotStartOrEndWithWhitespace(): void {
		$problem = new \ReflectionMethod(AccountApi::class, 'passwordProblem');
		$codepoints = [...range(0x09, 0x0D), 0x20, 0xA0, 0x1680, ...range(0x2000, 0x200A), 0x2028, 0x2029, 0x202F, 0x205F, 0x3000, 0xFEFF];
		$this->assertCount(25, $codepoints);
		foreach ($codepoints as $codepoint) {
			$space = mb_chr($codepoint);
			$label = sprintf('U+%04X', $codepoint);
			$this->assertSame('password_edge_spaces', $problem->invoke(null, $space . self::PASSWORD), $label . ' at the start');
			$this->assertSame('password_edge_spaces', $problem->invoke(null, self::PASSWORD . $space), $label . ' at the end');
			$this->assertSame('password_edge_spaces', $problem->invoke(null, str_repeat($space, 12)), $label . ' only');
			$this->assertNull($problem->invoke(null, 'correct' . $space . 'horse'), $label . ' inside');
		}
		// Not whitespace for trim(): next line, zero width space, Mongolian vowel separator.
		foreach ([0x85, 0x200B, 0x180E] as $codepoint) {
			$this->assertNull($problem->invoke(null, self::PASSWORD . mb_chr($codepoint)), sprintf('U+%04X', $codepoint));
		}
	}

	public function testPasswordWithSpacesInsideWorksForTheLogin(): void {
		$user = $this->newUser('reset-inner-space', 'app-user');
		$password = 'correct  horse battery';

		AccountApi::passwordReset((object) ['token' => $this->resetToken($user), 'password' => $password]);

		$this->assertArrayHasKey('refresh_token', $this->login($user, $password)['login']);
	}

	#[DataProvider('unusablePasswords')]
	public function testPasswordResetNeedsAPasswordAndKeepsTheToken(mixed $password, string $code): void {
		$user = $this->newUser('reset-password', 'app-user');
		$token = $this->resetToken($user);
		$data = (object) ['token' => $token];
		if ($password !== null) {
			$data->password = $password;
		}

		$error = $this->catchApiException(fn () => AccountApi::passwordReset($data));

		$this->assertApiError(400, 'invalid_parameters', $error);
		$this->assertSame(['password' => $code], $error->getAdditionals()['fields'] ?? null);
		$this->assertSame(['success' => true], AccountApi::passwordReset((object) ['token' => $token, 'password' => 'äöüäöüäöüä']));
		$this->assertTrue($this->reload($user)->pass->matches('äöüäöüäöüä'));
	}

	public function testPasswordResetChecksTheTokenBeforeThePassword(): void {
		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::passwordReset((object) ['token' => self::randomToken(), 'password' => 'short'])));
		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::passwordReset((object) ['password' => 'short'])));
	}

	public function testPasswordInTheQueryIsIgnored(): void {
		$user = $this->newUser('reset-query', 'app-user');
		$token = $this->resetToken($user);
		$_GET['password'] = self::NEW_PASSWORD;

		$error = $this->catchApiException(fn () => AccountApi::passwordReset((object) ['token' => $token, 'password' => self::NEW_PASSWORD]));

		$this->assertApiError(400, 'invalid_parameters', $error);
		$this->assertTrue($this->reload($user)->pass->matches(self::PASSWORD));
	}

	// ---- Profile ---------------------------------------------------------------------------------------------

	public function testProfileSavesAndRemovesTheBirthdate(): void {
		$user = $this->newUser('profile', 'app-user');
		wire('users')->setCurrentUser($user);
		$birthdate = mktime(0, 0, 0, 5, 17, 1990);

		$result = AccountApi::updateProfile((object) ['first_name' => ' Erika ', 'last_name' => 'Musterfrau', 'birthdate' => $birthdate]);

		$this->assertSame(array_keys(GeneralApi::currentUser((object) [])), array_keys($result));
		$this->assertSame(GeneralApi::currentUser((object) []), $result);
		$this->assertSame('Erika', $result['first_name']);
		$this->assertSame('Musterfrau', $result['last_name']);
		$stored = $this->reload($user);
		$this->assertSame('Erika', $stored->first_name);
		$this->assertSame($birthdate, (int) $stored->getUnformatted('birthdate'));

		$result = AccountApi::updateProfile((object) ['birthdate' => null]);

		$this->assertSame('Erika', $result['first_name']);
		$this->assertSame('', (string) $this->reload($user)->getUnformatted('birthdate'));
	}

	public function testProfileKeepsTheLogins(): void {
		$user = $this->newUser('profile-tokens', 'app-user');
		$device = $this->login($user);
		wire('users')->setCurrentUser($this->reload($user));

		AccountApi::updateProfile((object) ['first_name' => 'Erika']);

		$this->assertTrue($this->accessWorks($device['access']));
		$this->assertTrue($this->refreshWorks($device['refresh']));
	}

	/**
	 * @return array<string, array{string, string, mixed}>
	 */
	public static function savesDuringABlock(): array {
		return [
			'profile' => ['profile', 'first_name', 'Erika'],
			'password change' => ['password-change', 'pass', null],
			'password reset' => ['password-reset', 'pass', null],
			'e-mail change' => ['email-change', 'email', null],
		];
	}

	/**
	 * Another request unpublishes and renames the account while this one saves. Only the fields of this request are
	 * written.
	 */
	#[DataProvider('savesDuringABlock')]
	public function testSavingAnAccountDoesNotUndoABlockByAnotherRequest(string $method, string $field, mixed $value): void {
		$user = $this->newUser('save-block', 'app-user');
		$id = (int) $user->id;
		$device = $this->login($user);
		$reset = $method === 'password-reset' ? $this->resetToken($user) : '';
		$newAddress = $this->address('save-block-new');
		$link = MfAuth::issueToken(MfAuth::TOKEN_EMAIL_CHANGE, ['user' => $id, 'email' => $newAddress, 'fp' => MfAuth::accountFingerprint($user)], MfAuth::EMAIL_CHANGE_TTL);
		$newName = $user->name . '-renamed';
		$blocked = 0;
		$hook = wire()->addHookBefore('Pages::savePageOrFieldReady', function (HookEvent $event) use ($id, $newName, &$blocked): void {
			if ((int) $event->arguments(0)->id !== $id) {
				return;
			}
			$query = wire('database')->prepare('UPDATE `pages` SET `status`=`status`|:flag, `name`=:name WHERE `id`=:id');
			$query->execute([':flag' => Page::statusUnpublished, ':name' => $newName, ':id' => $id]);
			$blocked++;
		});
		if (in_array($method, ['profile', 'password-change'], true)) {
			wire('users')->setCurrentUser($user);
		}

		try {
			match ($method) {
				'profile' => AccountApi::updateProfile((object) ['first_name' => 'Erika', 'last_name' => 'Musterfrau']),
				'password-change' => AccountApi::changePassword((object) ['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD]),
				'password-reset' => AccountApi::passwordReset((object) ['token' => $reset, 'password' => self::NEW_PASSWORD]),
				'email-change' => AccountApi::confirmEmailChange((object) ['token' => $link]),
			};
		} finally {
			wire()->removeHook($hook);
			wire('users')->setCurrentUser(wire('users')->getGuestUser());
		}

		$this->assertGreaterThan(0, $blocked);
		$stored = $this->reload($user);
		$this->assertTrue($stored->isUnpublished(), 'The account stays blocked.');
		$this->assertSame($newName, $stored->name);
		if ($field === 'pass') {
			$this->assertTrue($stored->pass->matches(self::NEW_PASSWORD));
			$this->assertFalse($this->refreshWorks($device['refresh']));
		} else {
			$this->assertSame($value ?? $newAddress, (string) $stored->get($field));
		}
	}

	/**
	 * @return array<string, array{array<string, mixed>, array<string, string>}>
	 */
	public static function invalidProfiles(): array {
		return [
			'empty names' => [['first_name' => ' ', 'last_name' => ''], ['first_name' => 'required', 'last_name' => 'required']],
			'name not a string' => [['first_name' => ['A']], ['first_name' => 'required']],
			'birthdate text' => [['birthdate' => 'gestern'], ['birthdate' => 'invalid_date']],
			'birthdate in the future' => [['birthdate' => time() + 86400 * 2], ['birthdate' => 'invalid_date']],
			'birthdate before 1900' => [['birthdate' => -2208988801], ['birthdate' => 'invalid_date']],
			'birthdate fraction' => [['birthdate' => 1.5], ['birthdate' => 'invalid_date']],
		];
	}

	#[DataProvider('invalidProfiles')]
	public function testInvalidProfileNamesTheFieldsAndChangesNothing(array $body, array $fields): void {
		$user = $this->newUser('profile-invalid', 'app-user');
		wire('users')->setCurrentUser($user);

		$error = $this->catchApiException(fn () => AccountApi::updateProfile((object) $body));

		$this->assertApiError(400, 'invalid_parameters', $error);
		$this->assertSame($fields, $error->getAdditionals()['fields'] ?? null);
		$this->assertSame('Testperson', $this->reload($user)->first_name);
	}

	/**
	 * The client sends the picked day at noon UTC. Today is a valid birthdate at any time of the day, also before noon
	 * UTC and when the day of the server has begun before the UTC day; tomorrow is not.
	 */
	public function testBirthdateTodayIsValidAtAnyTimeAndTomorrowIsNot(): void {
		$method = new \ReflectionMethod(AccountApi::class, 'birthdateFromRequest');
		$method->setAccessible(true);
		$zone = new \DateTimeZone(date_default_timezone_get());
		$noonUtc = function (\DateTimeImmutable $day, int $offset): int {
			$day = $day->modify(($offset >= 0 ? '+' : '') . $offset . ' day');

			return gmmktime(12, 0, 0, (int) $day->format('n'), (int) $day->format('j'), (int) $day->format('Y'));
		};

		$times = [
			'00:05 UTC' => gmmktime(0, 5, 0, 6, 15, 2025),
			'08:00 UTC' => gmmktime(8, 0, 0, 6, 15, 2025),
			'11:59 UTC' => gmmktime(11, 59, 0, 6, 15, 2025),
			'12:30 UTC' => gmmktime(12, 30, 0, 6, 15, 2025),
			'23:30 UTC' => gmmktime(23, 30, 0, 6, 15, 2025),
			'winter 23:30 UTC' => gmmktime(23, 30, 0, 12, 31, 2025),
		];
		foreach ($times as $label => $now) {
			$today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone);
			$this->assertSame($noonUtc($today, 0), $method->invoke(null, $noonUtc($today, 0), $now), 'today, ' . $label);
			$this->assertSame($noonUtc($today, -1), $method->invoke(null, $noonUtc($today, -1), $now), 'yesterday, ' . $label);
			$this->assertSame($noonUtc($today, 0), $method->invoke(null, (string) $noonUtc($today, 0), $now), 'today as digits, ' . $label);
			$this->assertFalse($method->invoke(null, $noonUtc($today, 1), $now), 'tomorrow, ' . $label);
		}
		$this->assertFalse($method->invoke(null, 999999999999, $times['08:00 UTC']), 'a day far in the future');

		// The route with the clock of now.
		$user = $this->newUser('profile-today', 'app-user');
		wire('users')->setCurrentUser($user);
		$today = $noonUtc(new \DateTimeImmutable('now', $zone), 0);
		AccountApi::updateProfile((object) ['birthdate' => $today]);
		$this->assertSame($today, (int) $this->reload($user)->getUnformatted('birthdate'));
		$tomorrow = $noonUtc(new \DateTimeImmutable('now', $zone), 1);
		$error = $this->catchApiException(fn () => AccountApi::updateProfile((object) ['birthdate' => $tomorrow]));
		$this->assertApiError(400, 'invalid_parameters', $error);
		$this->assertSame(['birthdate' => 'invalid_date'], $error->getAdditionals()['fields'] ?? null);
	}

	public function testAdminAccountsMayChangeTheirProfile(): void {
		$admin = $this->newUser('profile-admin', self::ADMIN_ROLE);
		wire('users')->setCurrentUser($admin);

		$this->assertSame('Erika', AccountApi::updateProfile((object) ['first_name' => 'Erika'])['first_name']);
	}

	// ---- E-mail change ---------------------------------------------------------------------------------------

	public function testEmailChangeSendsALinkToTheNewAddressAndANoticeToTheOldOne(): void {
		$user = $this->newUser('change', 'app-user');
		$old = $user->email;
		$new = $this->address('change-new');
		wire('users')->setCurrentUser($user);

		$this->assertSame(['success' => true, 'responseCode' => 202], AccountApi::requestEmailChange((object) ['email' => strtoupper($new), 'password' => self::PASSWORD]));

		$this->assertSame([[$new], [$old]], array_column($this->mails, 'to'));
		$token = $this->tokenFromMail(0, '/konto/email-bestaetigen');
		$this->assertStringContainsString(self::configuredBase() . '/passwort-vergessen', $this->mails[1]['body']);
		$notice = implode("\n", [$this->mails[1]['subject'], $this->mails[1]['body'], $this->mails[1]['bodyHTML']]);
		$this->assertStringNotContainsString(strstr($new, '@', true), $notice, 'The notice does not name the new address.');
		$this->assertSame($old, $this->reload($user)->email, 'The new address counts only after the confirmation.');
		$query = wire('database')->prepare('SELECT `expires` FROM `' . MfAuth::tableTokens . '` WHERE `token_hash`=:hash');
		$query->execute([':hash' => hash('sha256', $token)]);
		$this->assertEqualsWithDelta(time() + 86400, (int) $query->fetchColumn(), 5);

		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		$this->assertSame(['success' => true], AccountApi::confirmEmailChange((object) ['token' => $token]));

		$this->assertSame($new, $this->reload($user)->email);
		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::confirmEmailChange((object) ['token' => $token])));
	}

	public function testEmailChangeToATakenAddressAnswersAlike(): void {
		$user = $this->newUser('change-taken', 'app-user');
		$other = $this->newUser('change-other', 'app-user');
		wire('users')->setCurrentUser($user);

		$free = AccountApi::requestEmailChange((object) ['email' => $this->address('change-free'), 'password' => self::PASSWORD]);
		$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
		$this->mails = [];
		$taken = AccountApi::requestEmailChange((object) ['email' => $other->email, 'password' => self::PASSWORD]);

		$this->assertSame($free, $taken);
		$this->assertSame([[$other->email], [$user->email]], array_column($this->mails, 'to'));
		$this->assertStringContainsString(self::configuredBase() . '/passwort-vergessen', $this->mails[0]['body']);
		$this->assertStringNotContainsString('token=', $this->mails[0]['body']);
		$this->assertSame(1, $this->countAccountTokens(MfAuth::TOKEN_EMAIL_CHANGE, $user), 'Only the free address got a link.');
		$this->assertNotSame($other->email, $this->reload($user)->email);
	}

	public function testRegistrationsDoNotUseUpTheNoticeToTheCurrentAddress(): void {
		$user = $this->newUser('change-quota', 'app-user');
		$this->fillMailQuota('register', $user);
		$this->mails = [];
		wire('users')->setCurrentUser($user);
		$new = $this->address('change-quota-new');

		AccountApi::requestEmailChange((object) ['email' => $new, 'password' => self::PASSWORD]);

		$this->assertSame([[$new], [$user->email]], array_column($this->mails, 'to'));
	}

	public function testLinkOfAnEmailChangeDoesNotSurviveAPasswordSetBeforeItsMail(): void {
		$user = $this->newUser('change-overtaken', 'app-user');
		$old = $user->email;
		$cache = wire('cache');
		// The mails go out after the response. Counting them is the last step before the link is made.
		$changed = false;
		$replacement = new class(function () use ($user, &$changed): void {
			if (!$changed) {
				$changed = true;
				$this->setPasswordElsewhere($user);
			}
		}) extends \ProcessWire\WireCache {
			public function __construct(private \Closure $onQuota) {
				parent::__construct();
			}

			public function save($name, $data, $expire = self::expireDaily) {
				if (is_string($name) && str_starts_with($name, AccountApi::ADDRESS_PREFIX)) {
					($this->onQuota)();
				}

				return parent::save($name, $data, $expire);
			}
		};
		wire('users')->setCurrentUser($user);
		$this->setCache(wire()->wire($replacement));
		try {
			AccountApi::requestEmailChange((object) ['email' => $this->address('change-overtaken-new'), 'password' => self::PASSWORD]);
		} finally {
			$this->setCache($cache);
		}
		$this->assertTrue($changed);
		$token = $this->tokenFromMail(0, '/konto/email-bestaetigen');
		wire('users')->setCurrentUser(wire('users')->getGuestUser());

		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::confirmEmailChange((object) ['token' => $token])));
		$this->assertSame($old, $this->reload($user)->email);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function passwordChecks(): array {
		return [
			'e-mail change' => ['requestEmailChange'],
			'password change' => ['changePassword'],
			'deletion' => ['deleteAccount'],
		];
	}

	#[DataProvider('passwordChecks')]
	public function testAPasswordChangedByAnotherRequestCountsAtOnce(string $method): void {
		$user = $this->newUser('overtaken', 'app-user');
		// The account of this request was loaded with its old password.
		$this->assertTrue($user->pass->matches(self::PASSWORD));
		$this->setPasswordElsewhere($user);
		wire('users')->setCurrentUser($user);

		$error = $this->catchApiException(fn () => AccountApi::$method((object) [
			'email' => $this->address('overtaken-new'),
			'current_password' => self::PASSWORD,
			'password' => $method === 'changePassword' ? 'another-password-123' : self::PASSWORD,
		]));

		$this->assertApiError(403, 'wrong_password', $error);
		$this->assertSame([], $this->mails);
		$this->assertTrue($this->reload($user)->pass->matches(self::NEW_PASSWORD));
	}

	public function testEmailChangeNeedsTheRightPassword(): void {
		$user = $this->newUser('change-wrong', 'app-user');
		wire('users')->setCurrentUser($user);

		$this->assertApiError(403, 'wrong_password', $this->catchApiException(fn () => AccountApi::requestEmailChange((object) ['email' => $this->address('change-wrong-new'), 'password' => 'wrong-password-123'])));
		$this->assertSame([], $this->mails);
		$this->assertSame(0, $this->countAccountTokens(MfAuth::TOKEN_EMAIL_CHANGE, $user));
	}

	/**
	 * @return array<string, array{array<string, mixed>, array<string, string>}>
	 */
	public static function invalidEmailChanges(): array {
		return [
			'nothing' => [[], ['email' => 'required', 'password' => 'required']],
			'invalid address' => [['email' => 'no-address', 'password' => self::PASSWORD], ['email' => 'invalid_email']],
			'quoted name' => [['email' => '"a b"@example.com', 'password' => self::PASSWORD], ['email' => 'invalid_email']],
			'another address inside' => [['email' => '"1<other@example.com>"@example.org', 'password' => self::PASSWORD], ['email' => 'invalid_email']],
			'own address' => [['email' => 'own', 'password' => self::PASSWORD], ['email' => 'same_email']],
		];
	}

	/**
	 * Every address that is accepted is read by WireMail as exactly this address.
	 */
	public function testAcceptedAddressesArePlainAddresses(): void {
		$sanitize = new \ReflectionMethod(AccountApi::class, 'sanitizeEmail');
		$plain = [
			'erika@example.com', 'Erika.Muster@Example.com', 'erika+tag@example.com', 'erika_muster@my-example.com',
			"o'neil@example.com", 'a-b@mail.example.co.uk', 'erika@xn--mller-kva.example', '1@example.com', 'a!#$%&*/=?^`{|}~b@example.com',
		];
		foreach ($plain as $address) {
			$this->assertSame(strtolower($address), $sanitize->invoke(null, ' ' . $address . ' '), $address);
			$mail = wire()->wire(new \ProcessWire\WireMail());
			$mail->to($address);
			$this->assertSame([strtolower($address)], array_map('strtolower', array_values($mail->to)), $address);
		}

		$characters = ['"', '<', '>', ',', ';', '(', ')', '\\', '[', ']', ' ', "\t", "\r", "\n", "\0", "\x7F", "\u{A0}", "\u{85}", "\u{200B}", "\u{2028}", "\u{3000}", "\u{FEFF}", "\xFF"];
		foreach ($characters as $character) {
			foreach (['a' . $character . 'b@example.com', '"a' . $character . 'b"@example.com', '"a\\' . $character . 'b"@example.com', 'a@exa' . $character . 'mple.com'] as $address) {
				$this->assertSame('', $sanitize->invoke(null, $address), bin2hex($address));
			}
		}
		foreach (['"erika"@example.com', '"1<other@example.com>"@example.org', '"<other@example.com>"@example.org', 'erika@[192.0.2.1]', '"a,b@example.com"@example.org', 'erika(note)@example.com'] as $address) {
			$this->assertSame('', $sanitize->invoke(null, $address), $address);
		}
	}

	#[DataProvider('invalidEmailChanges')]
	public function testInvalidEmailChangeNamesTheFields(array $body, array $fields): void {
		$user = $this->newUser('change-invalid', 'app-user');
		wire('users')->setCurrentUser($user);
		if (($body['email'] ?? null) === 'own') {
			$body['email'] = ' ' . strtoupper($user->email);
		}

		$error = $this->catchApiException(fn () => AccountApi::requestEmailChange((object) $body));

		$this->assertApiError(400, 'invalid_parameters', $error);
		$this->assertSame($fields, $error->getAdditionals()['fields'] ?? null);
		$this->assertSame([], $this->mails);
	}

	public function testEmailChangeIsThrottledPerClient(): void {
		$user = $this->newUser('change-throttle', 'app-user');
		wire('users')->setCurrentUser($user);
		for ($i = 0; $i < AccountApi::THROTTLE_LIMIT; $i++) {
			$this->catchApiException(fn () => AccountApi::requestEmailChange((object) ['email' => $this->address('change-throttle-' . $i), 'password' => 'wrong-password-' . $i]));
		}

		$this->assertApiError(429, 'too_many_requests', $this->catchApiException(fn () => AccountApi::requestEmailChange((object) ['email' => $this->address('change-throttle-x'), 'password' => self::PASSWORD])));
	}

	public function testEmailChangeFailsWhenTheAddressWasTakenMeanwhile(): void {
		$user = $this->newUser('change-race', 'app-user');
		$new = $this->address('change-race-new');
		wire('users')->setCurrentUser($user);
		AccountApi::requestEmailChange((object) ['email' => $new, 'password' => self::PASSWORD]);
		$token = $this->tokenFromMail(0, '/konto/email-bestaetigen');
		$this->newUser('change-race-other', 'app-user', $new);
		$old = $this->reload($user)->email;

		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::confirmEmailChange((object) ['token' => $token])));
		$this->assertSame($old, $this->reload($user)->email);
	}

	public function testTwoConfirmationsOfTheSameAddressGiveItToOneAccount(): void {
		$first = $this->newUser('change-both-1', 'app-user');
		$second = $this->newUser('change-both-2', 'app-user');
		$new = $this->address('change-both-new');
		$tokens = [];
		foreach ([$first, $second] as $user) {
			$tokens[] = MfAuth::issueToken(MfAuth::TOKEN_EMAIL_CHANGE, ['user' => (int) $user->id, 'email' => $new, 'fp' => MfAuth::accountFingerprint($user)], MfAuth::EMAIL_CHANGE_TTL);
		}

		$this->assertSame(['success' => true], AccountApi::confirmEmailChange((object) ['token' => $tokens[0]]));
		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::confirmEmailChange((object) ['token' => $tokens[1]])));

		$this->assertSame($new, $this->reload($first)->email);
		$this->assertNotSame($new, $this->reload($second)->email);
		$this->assertSame((int) $first->id, MfAuth::findUserIdByEmail($new));
	}

	public function testAConfirmedEmailChangeTellsThePreviousAddressOnce(): void {
		$user = $this->newUser('change-done', 'app-user');
		$old = $user->email;
		$new = $this->address('change-done-target');
		$token = $this->emailChangeToken($user, $new);
		$contact = self::configuredBase() . AccountApi::CONTACT_PAGE_PATH;
		// A value that was never saved: the mail goes to the stored address.
		$user->of(false);
		$user->email = $this->address('change-done-unsaved');

		$this->assertSame(['success' => true], AccountApi::confirmEmailChange((object) ['token' => $token]));

		$this->assertSame($new, $this->reload($user)->email);
		$this->assertSame([[$old]], array_column($this->mails, 'to'));
		$mail = $this->mails[0];
		$this->assertStringStartsWith('Die E-Mail-Adresse deines Kontos bei ', $mail['subject']);
		$this->assertStringContainsString('Hallo Testperson,', $mail['body']);
		$this->assertStringContainsString("\r\n\r\n" . $contact . "\r\n", $mail['body']);
		$this->assertStringContainsString('<a href="' . $contact . '">', $mail['bodyHTML']);
		foreach ($mail as $part => $text) {
			if ($part === 'to') {
				continue;
			}
			$this->assertStringNotContainsStringIgnoringCase(strstr($new, '@', true), $text, $part . ' does not name the new address.');
			$this->assertStringNotContainsString('token=', $text, $part);
			$this->assertStringNotContainsString(AccountApi::PASSWORD_FORGOT_PATH, $text, $part . ' does not offer a new password: the address gets no link any more.');
		}

		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::confirmEmailChange((object) ['token' => $token])));
		$this->assertCount(1, $this->mails, 'A used link sends nothing.');
	}

	public function testAnUnusableLinkDoesNotTellThePreviousAddressAnything(): void {
		$user = $this->newUser('change-refused', 'app-user');
		$other = $this->newUser('change-refused-other', 'app-user');
		$expired = $this->emailChangeToken($user, $this->address('change-refused-new'));
		$this->expireToken($expired);
		$overtaken = $this->emailChangeToken($user, $this->address('change-refused-new'));
		$taken = $this->emailChangeToken($user, $other->email);

		foreach (['taken address' => $taken, 'expired' => $expired, 'unknown' => self::randomToken(), 'empty' => ''] as $label => $token) {
			$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::confirmEmailChange((object) ['token' => $token])), $label);
			$this->assertSame([], $this->mails, $label);
		}

		$this->changeAccount($user, 'admin password');
		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::confirmEmailChange((object) ['token' => $overtaken])));
		$this->assertSame([], $this->mails, 'password changed meanwhile');
	}

	public function testFilledMailCountersDoNotHoldBackTheMailToThePreviousAddress(): void {
		$user = $this->newUser('change-done-quota', 'app-user');
		$old = $user->email;
		$this->fillMailQuota('register', $user);
		$this->fillMailQuota('requestEmailChange', $user);
		$this->fillResetQuota($user);
		$counters = $this->mailCounters();
		$token = $this->emailChangeToken($user, $this->address('change-done-quota-new'));
		$this->mails = [];

		AccountApi::confirmEmailChange((object) ['token' => $token]);

		$this->assertSame([[$old]], array_column($this->mails, 'to'));
		$this->assertStringStartsWith('Die E-Mail-Adresse deines Kontos bei ', $this->mails[0]['subject']);
		$this->assertSame($counters, $this->mailCounters());
	}

	public function testAnAccountWithoutAddressGetsNoMailAfterItsFirstAddress(): void {
		$user = $this->newUser('change-done-none', 'app-user', '');
		$new = $this->address('change-done-none-new');

		$this->assertSame(['success' => true], AccountApi::confirmEmailChange((object) ['token' => $this->emailChangeToken($user, $new)]));

		$this->assertSame($new, $this->reload($user)->email);
		$this->assertSame([], $this->mails);
	}

	public function testTheMailAfterAnEmailChangeLinksTheContactPageOnlyWhileItIsPublic(): void {
		$user = $this->newUser('change-done-contact', 'app-user');
		$this->hookIds[] = wire()->addHookAfter('Page::viewable', function (HookEvent $event): void {
			if ($event->object->path === AccountApi::CONTACT_PAGE_PATH) {
				$event->return = false;
			}
		});

		AccountApi::confirmEmailChange((object) ['token' => $this->emailChangeToken($user, $this->address('change-done-contact-new'))]);

		$this->assertCount(1, $this->mails);
		$this->assertStringNotContainsString(AccountApi::CONTACT_PAGE_PATH, $this->mails[0]['body'] . $this->mails[0]['bodyHTML']);
		$this->assertStringEndsWith("melde dich bitte gleich bei uns.\r\n", $this->mails[0]['body']);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function mailFailures(): array {
		return [
			'sending' => ['WireMail::send', 'Account mail failed: email-change-done (RuntimeException)'],
			'writing' => ['Page::viewable', 'Account mail failed: email-change-done (RuntimeException)'],
		];
	}

	#[DataProvider('mailFailures')]
	public function testAFailingMailDoesNotChangeTheAnswerOfTheConfirmation(string $method, string $logLine): void {
		$user = $this->newUser('change-done-fails', 'app-user');
		$new = $this->address('change-done-fails-new');
		$token = $this->emailChangeToken($user, $new);
		$this->hookIds[] = wire()->addHookBefore($method, function (HookEvent $event) use ($method): void {
			if ($method === 'WireMail::send' || $event->object->path === AccountApi::CONTACT_PAGE_PATH) {
				throw new \RuntimeException('No mail today.');
			}
		}, ['priority' => 1]);

		$this->assertSame(['success' => true], AccountApi::confirmEmailChange((object) ['token' => $token]));

		$this->assertSame($new, $this->reload($user)->email);
		$this->assertSame([], $this->mails);
		$this->assertContains($logLine, $this->logLines);
	}

	/**
	 * A confirmation link for a new address, made the way the route makes it (which sends mails as well).
	 */
	private function emailChangeToken(User $user, string $email): string {
		return MfAuth::issueToken(MfAuth::TOKEN_EMAIL_CHANGE, ['user' => (int) $user->id, 'email' => $email, 'fp' => MfAuth::accountFingerprint($user)], MfAuth::EMAIL_CHANGE_TTL);
	}

	public function testEmailConfirmationChecksAndSavesUnderTheLockOfTheAddress(): void {
		$user = $this->newUser('change-lock', 'app-user');
		$new = $this->address('change-lock-new');
		$token = MfAuth::issueToken(MfAuth::TOKEN_EMAIL_CHANGE, ['user' => (int) $user->id, 'email' => $new, 'fp' => MfAuth::accountFingerprint($user)], MfAuth::EMAIL_CHANGE_TTL);
		$this->setStatic(MfAuth::class, 'lockTimeout', 1);
		$other = $this->otherConnection();
		try {
			$this->assertSame(1, $this->takeLock($other, MfAuth::emailLockName(strtoupper($new))), 'Another request holds the lock of the address.');

			$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::confirmEmailChange((object) ['token' => $token])));
			$this->assertNotSame($new, $this->reload($user)->email);
			$this->assertSame(1, $this->countTokens($token), 'The link is not used up while the address is locked.');

			$other->query('SELECT RELEASE_LOCK(' . $other->quote(MfAuth::emailLockName($new)) . ')');
			$this->assertSame(['success' => true], AccountApi::confirmEmailChange((object) ['token' => $token]));
			$this->assertSame($new, $this->reload($user)->email);
			$this->assertSame(1, $this->takeLock($other, MfAuth::emailLockName($new)), 'The confirmation released the lock.');
		} finally {
			$this->setStatic(MfAuth::class, 'lockTimeout', 10);
			$other = null;
		}
	}

	public function testRegistrationChecksAndSavesTheAddressUnderItsLock(): void {
		$email = $this->address('registration-lock');
		$token = MfAuth::saveRegistration(['email' => $email, 'first_name' => 'Testperson', 'last_name' => self::PREFIX . 'name']);
		$create = new \ReflectionMethod(AccountApi::class, 'createAccountOfRegistration');
		$this->setStatic(MfAuth::class, 'lockTimeout', 1);
		$other = $this->otherConnection();
		try {
			$this->assertSame(1, $this->takeLock($other, MfAuth::emailLockName($email)));

			$this->assertNull($create->invoke(null, $token, self::PASSWORD));
			$this->assertSame(0, MfAuth::findUserIdByEmail($email));
			$this->assertTrue(MfAuth::hasOpenRegistration($token), 'The registration stays open while the address is locked.');

			$other->query('SELECT RELEASE_LOCK(' . $other->quote(MfAuth::emailLockName($email)) . ')');
			$account = $create->invoke(null, $token, self::PASSWORD);
			$this->assertInstanceOf(User::class, $account);
			$this->assertSame((int) $account->id, MfAuth::findUserIdByEmail($email));
			$this->assertSame(1, $this->takeLock($other, MfAuth::emailLockName($email)), 'The registration released the lock.');
		} finally {
			$this->setStatic(MfAuth::class, 'lockTimeout', 10);
			$other = null;
			$query = wire('database')->prepare('DELETE FROM `' . MfAuth::tableRegistrations . '` WHERE `email`=:email');
			$query->execute([':email' => MfAuth::normalizeEmail($email)]);
		}
	}

	#[DataProvider('changesMeanwhile')]
	public function testEmailChangeLinkStopsWorkingAfterAChangeMeanwhile(string $change): void {
		$user = $this->newUser('change-meanwhile', 'app-user');
		wire('users')->setCurrentUser($user);
		AccountApi::requestEmailChange((object) ['email' => $this->address('change-meanwhile-new'), 'password' => self::PASSWORD]);
		$token = $this->tokenFromMail(0, '/konto/email-bestaetigen');
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		$old = $this->reload($user)->email;

		$this->changeAccount($user, $change);

		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::confirmEmailChange((object) ['token' => $token])));
		if ($change !== 'address') {
			$this->assertSame($old, $this->reload($user)->email);
		}
	}

	public function testExpiredOrUnknownEmailChangeTokenIsRejected(): void {
		$user = $this->newUser('change-expired', 'app-user');
		wire('users')->setCurrentUser($user);
		AccountApi::requestEmailChange((object) ['email' => $this->address('change-expired-new'), 'password' => self::PASSWORD]);
		$token = $this->tokenFromMail(0, '/konto/email-bestaetigen');
		$this->expireToken($token);

		foreach (['expired' => $token, 'unknown' => self::randomToken(), 'empty' => '', 'reset token' => $this->resetToken($user)] as $label => $value) {
			$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => AccountApi::confirmEmailChange((object) ['token' => $value])), $label);
		}
	}

	// ---- Password change -------------------------------------------------------------------------------------

	public function testPasswordChangeGivesThisDeviceANewLoginAndEndsAllOthers(): void {
		$user = $this->newUser('pwchange', 'app-user');
		$thisDevice = $this->login($user);
		$otherDevice = $this->login($user);
		wire('users')->setCurrentUser($this->reload($user));

		$result = AccountApi::changePassword((object) ['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD]);

		$this->assertSame(['refresh_token', 'username'], array_keys($result));
		$this->assertSame($user->name, $result['username']);
		$this->assertTrue($this->reload($user)->pass->matches(self::NEW_PASSWORD));
		foreach (['this device' => $thisDevice, 'other device' => $otherDevice] as $label => $device) {
			$this->assertFalse($this->accessWorks($device['access']), $label . ': access token');
			$this->assertFalse($this->refreshWorks($device['refresh']), $label . ': refresh token');
		}
		$this->assertSame(1, $this->countApptokens($user));
		$this->assertTrue($this->refreshWorks($result['refresh_token']), 'new refresh token');
	}

	public function testPasswordChangeToTheSamePasswordStillEndsTheOtherLogins(): void {
		$user = $this->newUser('pwchange-same', 'app-user');
		$otherDevice = $this->login($user);
		wire('users')->setCurrentUser($this->reload($user));

		AccountApi::changePassword((object) ['current_password' => self::PASSWORD, 'password' => self::PASSWORD]);

		$this->assertFalse($this->refreshWorks($otherDevice['refresh']));
		$this->assertTrue($this->reload($user)->pass->matches(self::PASSWORD));
	}

	public function testAPasswordChangeAndAResetNeedTheLockOfTheAccountAndReleaseIt(): void {
		$user = $this->newUser('pwchange-lock', 'app-user');
		$token = $this->resetToken($user);
		$user = $this->reload($user);
		$id = (int) $user->id;
		$change = fn () => AccountApi::changePassword((object) ['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD]);
		$reset = fn () => AccountApi::passwordReset((object) ['token' => $token, 'password' => 'another-password-123']);
		$this->setStatic(MfAuth::class, 'lockTimeout', 1);
		$other = $this->otherConnection();
		try {
			$this->assertSame(1, $this->takeLock($other, MfAuth::accountLockName($id)), 'Another request holds the lock of the account.');

			wire('users')->setCurrentUser($user);
			$this->assertApiError(429, 'too_many_requests', $this->catchApiException($change));
			wire('users')->setCurrentUser(wire('users')->getGuestUser());
			$this->assertApiError(400, 'token_invalid', $this->catchApiException($reset));
			$this->assertTrue($this->reload($user)->pass->matches(self::PASSWORD));
			$this->assertSame(1, $this->countTokens($token), 'The link is not used up while the account is locked.');

			$other->query('SELECT RELEASE_LOCK(' . $other->quote(MfAuth::accountLockName($id)) . ')');
			$this->assertSame(['success' => true], $reset());
			$this->assertSame(1, $this->takeLock($other, MfAuth::accountLockName($id)), 'The reset released the lock.');
			$other->query('SELECT RELEASE_LOCK(' . $other->quote(MfAuth::accountLockName($id)) . ')');
			wire('users')->setCurrentUser($this->reload($user));
			$this->assertApiError(403, 'wrong_password', $this->catchApiException($change));
			$this->assertSame(1, $this->takeLock($other, MfAuth::accountLockName($id)), 'A refused change released the lock.');
		} finally {
			$this->setStatic(MfAuth::class, 'lockTimeout', 10);
			$other = null;
		}
	}

	public function testTheLockOfTheAccountIsReleasedAfterAnError(): void {
		$user = $this->newUser('pwchange-error', 'app-user');
		$token = $this->resetToken($user);
		$user = $this->reload($user);
		$id = (int) $user->id;
		$other = $this->otherConnection();
		$fail = true;
		$this->hookIds[] = wire()->addHookBefore('Pages::saveFieldReady', function (HookEvent $event) use ($id, &$fail): void {
			if ($fail && (int) $event->arguments(0)->id === $id) {
				throw new \RuntimeException('Saving failed.');
			}
		});
		$requests = [
			'change' => fn () => AccountApi::changePassword((object) ['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD]),
			'reset' => fn () => AccountApi::passwordReset((object) ['token' => $token, 'password' => self::NEW_PASSWORD]),
		];

		foreach ($requests as $name => $request) {
			wire('users')->setCurrentUser($name === 'change' ? $this->reload($user) : wire('users')->getGuestUser());
			$error = null;
			try {
				$request();
			} catch (\Throwable $e) {
				$error = $e;
			}

			$this->assertNotNull($error, $name);
			$this->assertStringContainsString('Saving failed.', $error->getMessage() . ($error->getPrevious()?->getMessage() ?? ''), $name);
			$this->assertSame(1, $this->takeLock($other, MfAuth::accountLockName($id)), $name . ': the lock is free again.');
			$other->query('SELECT RELEASE_LOCK(' . $other->quote(MfAuth::accountLockName($id)) . ')');
			$this->assertTrue($this->reload($user)->pass->matches(self::PASSWORD), $name);
		}

		$fail = false;
		wire('users')->setCurrentUser($this->reload($user));
		$this->assertArrayHasKey('refresh_token', $requests['change']());
		$this->assertTrue($this->reload($user)->pass->matches(self::NEW_PASSWORD));
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function overtakenLogins(): array {
		return [
			'app, changed after the password was checked' => ['app', 'Session::authenticate'],
			'app, changed before the token is created' => ['app', 'Session::login'],
			'admin' => ['admin', 'Session::authenticate'],
		];
	}

	/**
	 * Another request saves a new password right after the given method: the login fails like one with a wrong
	 * password and leaves no token. If the change came before the login was complete, no session is left either; a
	 * later one ends the session through its number (MfAuth::revokeLogins()).
	 */
	#[DataProvider('overtakenLogins')]
	public function testALoginFailsIfItsPasswordWasChangedMeanwhile(string $origin, string $method): void {
		$user = $this->newUser('login-overtaken', $origin === 'admin' ? 'redakteur' : 'app-user');
		$session = wire('session');
		$changed = false;
		$this->hookIds[] = wire()->addHookAfter($method, function (HookEvent $event) use ($user, &$changed): void {
			if ($event->return && !$changed) {
				$changed = true;
				$this->setPasswordElsewhere($user);
			}
		});
		wire('users')->setCurrentUser(wire('users')->getGuestUser());

		if ($origin === 'app') {
			$error = $this->catchApiException(fn () => $this->newAuth()->doLogin((object) ['username' => $user->name, 'password' => self::PASSWORD]));
			$this->assertApiError(401, 'login_not_successful', $error);
		} else {
			$this->assertNull($session->login($user->name, self::PASSWORD));
		}

		$this->assertTrue($changed);
		$this->assertSame(0, $this->countApptokens($user));
		if ($method === 'Session::authenticate') {
			$this->assertNotSame((int) $user->id, (int) $session->get('_user', 'id'), 'No session is logged in.');
			$this->assertTrue(wire('user')->isGuest());
		}
		$this->assertContains('Login of account ' . $user->id . ' refused: the password was changed meanwhile.', $this->logLines);
		// The next login works, and only its own token is left:
		wire('pages')->uncacheAll();
		$device = $this->login($user, self::NEW_PASSWORD);
		$this->assertSame((int) $user->id, (int) $session->get('_user', 'id'));
		$this->assertTrue($this->refreshWorks($device['refresh']));
	}

	/**
	 * Logins without a password, e.g. right after a registration, do not depend on the password at all.
	 */
	public function testALoginWithoutAPasswordIsNotComparedWithTheStoredOne(): void {
		$user = $this->reload($this->newUser('login-forced', 'app-user'));
		$this->assertTrue($user->pass->matches(self::PASSWORD));
		$this->setPasswordElsewhere($user);

		$this->assertSame($user, wire('session')->forceLogin($user));

		$this->assertSame((int) $user->id, (int) wire('session')->get('_user', 'id'));
		$this->assertSame((int) $user->id, (int) wire('user')->id);
	}

	public function testPasswordChangeNeedsTheCurrentPassword(): void {
		$user = $this->newUser('pwchange-wrong', 'app-user');
		$device = $this->login($user);
		wire('users')->setCurrentUser($this->reload($user));

		$this->assertApiError(403, 'wrong_password', $this->catchApiException(fn () => AccountApi::changePassword((object) ['current_password' => 'wrong-password-123', 'password' => self::NEW_PASSWORD])));

		$this->assertTrue($this->reload($user)->pass->matches(self::PASSWORD));
		$this->assertTrue($this->refreshWorks($device['refresh']));
	}

	/**
	 * @return array<string, array{array<string, mixed>, array<string, string>}>
	 */
	public static function invalidPasswordChanges(): array {
		return [
			'nothing' => [[], ['current_password' => 'required', 'password' => 'required']],
			'short new password' => [['current_password' => self::PASSWORD, 'password' => '123456789'], ['password' => 'password_too_short']],
			'new password with a space at the end' => [['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD . ' '], ['password' => 'password_edge_spaces']],
			'wrong current password and short new password' => [['current_password' => 'wrong', 'password' => 'short'], ['password' => 'password_too_short']],
		];
	}

	#[DataProvider('invalidPasswordChanges')]
	public function testInvalidPasswordChangeNamesTheFields(array $body, array $fields): void {
		$user = $this->newUser('pwchange-invalid', 'app-user');
		wire('users')->setCurrentUser($user);

		$error = $this->catchApiException(fn () => AccountApi::changePassword((object) $body));

		$this->assertApiError(400, 'invalid_parameters', $error);
		$this->assertSame($fields, $error->getAdditionals()['fields'] ?? null);
	}

	public function testPasswordChecksAreThrottledPerClient(): void {
		$user = $this->newUser('pwchange-throttle', 'app-user');
		wire('users')->setCurrentUser($user);
		for ($i = 0; $i < AccountApi::THROTTLE_LIMIT; $i++) {
			$this->assertApiError(403, 'wrong_password', $this->catchApiException(fn () => AccountApi::changePassword((object) ['current_password' => 'wrong-password-' . $i, 'password' => self::NEW_PASSWORD])));
		}

		$this->assertApiError(429, 'too_many_requests', $this->catchApiException(fn () => AccountApi::changePassword((object) ['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD])));
		$this->assertTrue($this->reload($user)->pass->matches(self::PASSWORD));
	}

	// ---- Logout everywhere -----------------------------------------------------------------------------------

	public function testLogoutAllEndsEveryLogin(): void {
		$user = $this->newUser('logout-all', 'app-user');
		$first = $this->login($user);
		$second = $this->login($user);
		wire('users')->setCurrentUser($this->reload($user));

		$this->assertSame(['success' => true], AccountApi::logoutAll((object) []));

		foreach ([$first, $second] as $device) {
			$this->assertFalse($this->accessWorks($device['access']));
			$this->assertFalse($this->refreshWorks($device['refresh']));
		}
		$this->assertSame(0, $this->countApptokens($user));
	}

	// ---- Deleting the account --------------------------------------------------------------------------------

	public function testDeleteRemovesTheAccountItsReferencesAndLoginsAndConfirmsByMail(): void {
		$user = $this->newUser('delete', 'app-user');
		$keep = $this->newUser('delete-keep', 'app-user');
		$portrait = $this->newPortrait([$user, $keep]);
		$device = $this->login($user);
		$id = (int) $user->id;
		$email = $user->email;
		wire('users')->setCurrentUser($this->reload($user));

		$this->assertSame(['success' => true], AccountApi::deleteAccount((object) ['password' => self::PASSWORD]));

		wire('pages')->uncacheAll();
		$this->assertSame(0, wire('users')->get('id=' . $id . ', include=all')->id);
		$this->assertSame(0, MfAuth::findUserIdByEmail($email));
		$this->assertSame([(int) $keep->id], array_map('intval', wire('pages')->get('id=' . $portrait->id . ', include=all')->getUnformatted('user_accounts')->explode('id')));
		$this->assertSame(0, $this->countReferencesTo($id), 'No page field refers to the account any more.');
		$this->assertSame(0, $this->countApptokens($id));
		$this->assertFalse($this->accessWorks($device['access']));
		$this->assertFalse($this->refreshWorks($device['refresh']));
		$this->assertTrue(wire('user')->isGuest());
		$this->assertCount(1, $this->mails);
		$this->assertSame([$email], $this->mails[0]['to']);
		$this->assertStringContainsString('Hallo Testperson,', $this->mails[0]['body']);
		$this->assertStringContainsString('gelöscht', $this->mails[0]['subject']);
	}

	public function testDeleteEndsLoginsAndRemovesReferencesEvenIfEndingThemInTheHookFails(): void {
		$user = $this->newUser('delete-hook-fails', 'app-user');
		$keep = $this->newUser('delete-hook-keep', 'app-user');
		$portrait = $this->newPortrait([$user, $keep]);
		$device = $this->login($user);
		$id = (int) $user->id;
		$this->hookIds[] = wire()->addHookBefore('MfAuth::revokeLogins', function (HookEvent $event): void {
			throw new \RuntimeException('Ending the logins failed.');
		});
		wire('users')->setCurrentUser($this->reload($user));

		$this->assertSame(['success' => true], AccountApi::deleteAccount((object) ['password' => self::PASSWORD]));

		wire('pages')->uncacheAll();
		$this->assertSame(0, wire('users')->get('id=' . $id . ', include=all')->id);
		$this->assertSame([(int) $keep->id], array_map('intval', wire('pages')->get('id=' . $portrait->id . ', include=all')->getUnformatted('user_accounts')->explode('id')));
		$this->assertSame(0, $this->countReferencesTo($id));
		$this->assertSame(0, $this->countApptokens($id), 'The logins end before the deletion.');
		$this->assertFalse($this->refreshWorks($device['refresh']));
		$this->assertCount(1, $this->mails, 'The deletion is confirmed by mail.');
		$this->assertContains('Logins of deleted account ' . $id . ' could not be ended (RuntimeException).', $this->logLines);
	}

	public function testDeleteNeedsTheRightPassword(): void {
		$user = $this->newUser('delete-wrong', 'app-user');
		wire('users')->setCurrentUser($user);

		$this->assertApiError(403, 'wrong_password', $this->catchApiException(fn () => AccountApi::deleteAccount((object) ['password' => 'wrong-password-123'])));
		$error = $this->catchApiException(fn () => AccountApi::deleteAccount((object) []));
		$this->assertApiError(400, 'invalid_parameters', $error);
		$this->assertSame(['password' => 'required'], $error->getAdditionals()['fields'] ?? null);

		$this->assertSame((int) $user->id, (int) $this->reload($user)->id);
		$this->assertSame([], $this->mails);
	}

	// ---- Admin accounts --------------------------------------------------------------------------------------

	/**
	 * @return array<string, array{string, array<string, mixed>}>
	 */
	public static function adminManagedRoutes(): array {
		return [
			'email-change, right password' => ['requestEmailChange', ['email' => 'new', 'password' => self::PASSWORD]],
			'email-change, wrong password' => ['requestEmailChange', ['email' => 'new', 'password' => 'wrong-password-123']],
			'email-change, nothing' => ['requestEmailChange', []],
			'password-change, right password' => ['changePassword', ['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD]],
			'password-change, wrong password' => ['changePassword', ['current_password' => 'wrong-password-123', 'password' => self::NEW_PASSWORD]],
			'delete, right password' => ['deleteAccount', ['password' => self::PASSWORD]],
			'delete, wrong password' => ['deleteAccount', ['password' => 'wrong-password-123']],
		];
	}

	#[DataProvider('adminManagedRoutes')]
	public function testAdminAccountsManageAddressPasswordAndDeletionInTheAdmin(string $method, array $body): void {
		foreach (['editor' => $this->newUser('admin-editor', self::ADMIN_ROLE), 'superuser' => $this->newUser('admin-super', 'superuser')] as $label => $admin) {
			if (($body['email'] ?? null) === 'new') {
				$body['email'] = $this->address('admin-new');
			}
			wire('users')->setCurrentUser($admin);
			$device = $this->login($admin);
			wire('users')->setCurrentUser($this->reload($admin));

			$this->assertApiError(403, 'account_managed_in_admin', $this->catchApiException(fn () => AccountApi::$method((object) $body)), $label);

			$admin = $this->reload($admin);
			$this->assertTrue((bool) $admin->id, $label);
			$this->assertTrue($admin->pass->matches(self::PASSWORD), $label);
			$this->assertTrue($this->refreshWorks($device['refresh']), $label);
		}
		$this->assertSame([], $this->mails);
	}

	// ---- Hooks: logins end with changes in the admin ---------------------------------------------------------

	/**
	 * @return array<string, array{string}>
	 */
	public static function adminChangesThatEndLogins(): array {
		return [
			'password saved with the page' => ['password save'],
			'password saved as single field' => ['password saveField'],
			'unpublished' => ['unpublish'],
			'role login-disabled' => ['login disabled'],
			'deleted' => ['delete'],
		];
	}

	#[DataProvider('adminChangesThatEndLogins')]
	public function testChangesInTheAdminEndEveryLogin(string $change): void {
		$user = $this->newUser('hook', 'app-user');
		$device = $this->login($user);
		$id = (int) $user->id;
		$this->assertSame(1, $this->countApptokens($id));
		$user = $this->reload($user);
		$user->of(false);
		$this->assertContains(self::DISABLED_ROLE, (array) wire('config')->loginDisabledRoles);

		match ($change) {
			'password save' => (function () use ($user): void {
				$user->pass = self::NEW_PASSWORD;
				wire('users')->save($user);
			})(),
			'password saveField' => (function () use ($user): void {
				$user->pass = self::NEW_PASSWORD;
				wire('pages')->saveField($user, 'pass');
			})(),
			'unpublish' => (function () use ($user): void {
				$user->addStatus(Page::statusUnpublished);
				wire('users')->save($user);
			})(),
			'login disabled' => (function () use ($user): void {
				$this->assertFalse(wire('roles')->get(self::DISABLED_ROLE)->hasPermission('page-edit'));
				$user->addRole(self::DISABLED_ROLE);
				wire('users')->save($user);
			})(),
			'delete' => wire('users')->delete($user),
		};

		$this->assertSame(0, $this->countApptokens($id));
		$this->assertFalse($this->accessWorks($device['access']));
		$this->assertFalse($this->refreshWorks($device['refresh']));
	}

	public function testReactivatedAccountDoesNotGetItsOldLoginsBack(): void {
		$user = $this->newUser('hook-reactivated', 'app-user');
		$device = $this->login($user);
		$user = $this->reload($user);
		$user->of(false);
		$user->addStatus(Page::statusUnpublished);
		wire('users')->save($user);

		$user->removeStatus(Page::statusUnpublished);
		wire('users')->save($user);

		$this->assertFalse($this->accessWorks($device['access']));
		$this->assertFalse($this->refreshWorks($device['refresh']));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function silentStatusChanges(): array {
		return [
			'addStatus unpublished, removeStatus' => ['unpublished'],
			'addStatus trash, removeStatus' => ['trash'],
		];
	}

	#[DataProvider('silentStatusChanges')]
	public function testSilentStatusChangesEndEveryLogin(string $status): void {
		$flag = $status === 'trash' ? Page::statusTrash : Page::statusUnpublished;
		$user = $this->newUser('status-silent', 'app-user');
		$device = $this->login($user);
		$this->assertSame(1, $this->countApptokens($user));

		wire('pages')->editor()->addStatus($this->reload($user), $flag);

		$this->assertSame(0, $this->countApptokens($user), 'Logins end with the silent status change.');
		wire('pages')->editor()->removeStatus($this->reload($user), $flag);
		$this->assertFalse($this->reload($user)->hasStatus($flag));
		$this->assertFalse($this->accessWorks($device['access']));
		$this->assertFalse($this->refreshWorks($device['refresh']));
	}

	public function testLoginsThatSurvivedADeactivationEndWhenTheAccountIsActiveAgain(): void {
		$user = $this->newUser('status-by-id', 'app-user');
		$device = $this->login($user);
		// A status change by id runs no hook with the account, so its logins survive it (the case to cover).
		wire('pages')->editor()->savePageStatus((int) $user->id, Page::statusUnpublished);
		$this->assertTrue($this->reload($user)->isUnpublished());
		$this->assertSame(1, $this->countApptokens($user));

		$user = $this->reload($user);
		$user->of(false);
		$user->removeStatus(Page::statusUnpublished);
		wire('users')->save($user);

		$this->assertSame(0, $this->countApptokens($user));
		$this->assertFalse($this->accessWorks($device['access']));
		$this->assertFalse($this->refreshWorks($device['refresh']));
	}

	public function testOtherSavesOfAnAccountKeepItsLogins(): void {
		$user = $this->newUser('hook-keep', 'app-user');
		$device = $this->login($user);
		$user = $this->reload($user);
		$user->of(false);
		$user->first_name = 'Erika';
		$user->addStatus(Page::statusLocked);
		wire('users')->save($user);
		$user->pass = self::PASSWORD;
		wire('users')->save($user);

		$this->assertSame(1, $this->countApptokens($user));
		$this->assertTrue($this->accessWorks($device['access']));
		$this->assertTrue($this->refreshWorks($device['refresh']));
	}

	// ---- Helpers ---------------------------------------------------------------------------------------------

	/**
	 * Changes an account in one of the ways that make its open links unusable.
	 */
	private function changeAccount(User $user, string $change): void {
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		$user = $this->reload($user);
		$user->of(false);
		match ($change) {
			'admin password' => (function () use ($user): void {
				$user->pass = self::NEW_PASSWORD;
				wire('users')->save($user);
			})(),
			'other link' => AccountApi::passwordReset((object) ['token' => $this->resetToken($user), 'password' => self::PASSWORD]),
			'app password' => (function () use ($user): void {
				wire('users')->setCurrentUser($user);
				AccountApi::changePassword((object) ['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD]);
				wire('users')->setCurrentUser(wire('users')->getGuestUser());
			})(),
			'address' => (function () use ($user): void {
				$user->email = $this->address('meanwhile');
				wire('users')->save($user);
			})(),
			'admin role' => (function () use ($user): void {
				$user->addRole(self::ADMIN_ROLE);
				wire('users')->save($user);
			})(),
			'unpublished' => (function () use ($user): void {
				$user->addStatus(Page::statusUnpublished);
				wire('users')->save($user);
			})(),
		};
		wire('pages')->uncacheAll();
	}

	/**
	 * Sets the new password like a request in another process does: account objects of this process keep the old one.
	 */
	private function setPasswordElsewhere(User $user): void {
		$password = wire()->wire(new \ProcessWire\Password());
		$password->pass = self::NEW_PASSWORD;
		$query = wire('database')->prepare('UPDATE `' . wire('fields')->get('pass')->getTable() . '` SET `data`=:hash, `salt`=:salt WHERE `pages_id`=:id');
		$query->execute([':hash' => $password->hash, ':salt' => $password->salt, ':id' => (int) $user->id]);
		$this->assertSame(1, $query->rowCount());
	}

	/**
	 * A reset link for an account, issued by the route.
	 */
	private function resetToken(User $user): string {
		$before = count($this->mails);
		$_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(1, 254);
		wire('cache')->delete(AccountApi::ADDRESS_PREFIX . '*');
		AccountApi::passwordForgot((object) ['login' => $user->email]);
		$this->assertCount($before + 1, $this->mails, 'No reset mail was sent.');

		return $this->tokenFromMail($before, '/passwort-zuruecksetzen');
	}

	/**
	 * Logs an account in like the app (login, then a new access token). Returns the latest refresh token and the
	 * access token of this device.
	 *
	 * @return array{refresh: string, access: string, login: array}
	 */
	private function login(User $user, string $password = self::PASSWORD): array {
		$current = wire('user');
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		$login = $this->newAuth()->doLogin((object) ['username' => $user->name, 'password' => $password]);
		$this->assertArrayHasKey('refresh_token', $login, 'Login failed.');
		$this->useBearer($login['refresh_token']);
		$access = $this->newAuth()->getAccessToken();
		unset($_SERVER['HTTP_AUTHORIZATION']);
		wire('users')->setCurrentUser($current);

		return ['refresh' => $access['refresh_token'], 'access' => $access['access_token'], 'login' => $login];
	}

	private function accessWorks(string $accessToken): bool {
		$current = wire('user');
		wire('pages')->uncacheAll();
		$this->useBearer($accessToken);
		try {
			$this->newAuth()->handleAuthentication();

			return wire('user')->isLoggedIn();
		} catch (AppApiException $e) {
			return false;
		} finally {
			unset($_SERVER['HTTP_AUTHORIZATION']);
			wire('users')->setCurrentUser($current);
		}
	}

	private function refreshWorks(string $refreshToken): bool {
		$current = wire('user');
		wire('pages')->uncacheAll();
		$this->useBearer($refreshToken);
		try {
			return isset($this->newAuth()->getAccessToken()['access_token']);
		} catch (AppApiException $e) {
			return false;
		} finally {
			unset($_SERVER['HTTP_AUTHORIZATION']);
			wire('users')->setCurrentUser($current);
		}
	}

	private function address(string $suffix): string {
		return self::PREFIX . $suffix . '-' . bin2hex(random_bytes(3)) . '@example.com';
	}

	private static function randomToken(): string {
		return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
	}

	private static function configuredBase(): string {
		return rtrim(trim((string) wire('modules')->getConfig('SeoMaestro', 'baseUrl')), '/');
	}

	/**
	 * Changes the SeoMaestro base URL in the module config cache of this process only.
	 */
	private function setSeoBaseUrl(string $baseUrl): void {
		$id = wire('modules')->getModuleID('SeoMaestro');
		$data = wire('modules')->getConfig('SeoMaestro');
		$this->savedSeoConfig ??= $data;
		$data['baseUrl'] = $baseUrl;
		$this->seoConfigs()->configData($id, $data);
		$this->assertSame($baseUrl, wire('modules')->getConfig('SeoMaestro', 'baseUrl'));
	}

	private function seoConfigs(): object {
		return $this->getProtected(wire('modules'), 'configs');
	}

	private function tokenFromMail(int $index, string $path): string {
		$this->assertArrayHasKey($index, $this->mails, 'Mail ' . $index . ' was not sent.');
		$this->assertSame(1, preg_match('#' . preg_quote($path, '#') . '\?token=([A-Za-z0-9_-]+)#', $this->mails[$index]['body'], $match), 'No link ' . $path . ' in mail ' . $index . '.');

		return $match[1];
	}

	private function expireToken(string $token): void {
		$query = wire('database')->prepare('UPDATE `' . MfAuth::tableTokens . '` SET `expires`=:expires WHERE `token_hash`=:hash');
		$query->execute([':expires' => time() - 1, ':hash' => hash('sha256', $token)]);
		$this->assertSame(1, $query->rowCount());
	}

	private function countTokens(string $token): int {
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . MfAuth::tableTokens . '` WHERE `token_hash`=:hash');
		$query->execute([':hash' => hash('sha256', $token)]);

		return (int) $query->fetchColumn();
	}

	private function countAccountTokens(string $purpose, User $user): int {
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . MfAuth::tableTokens . '` WHERE `purpose`=:purpose AND CAST(JSON_EXTRACT(`payload`, \'$.user\') AS UNSIGNED)=:id');
		$query->execute([':purpose' => $purpose, ':id' => (int) $user->id]);

		return (int) $query->fetchColumn();
	}

	private function countApptokens(User|int $user): int {
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . \ProcessWire\AppApi::tableApptokens . '` WHERE `user_id`=:id');
		$query->execute([':id' => $user instanceof User ? (int) $user->id : $user]);

		return (int) $query->fetchColumn();
	}

	/**
	 * Rows of all page reference fields that point to a page id.
	 */
	private function countReferencesTo(int $id): int {
		$count = 0;
		foreach (wire('fields') as $field) {
			if (!$field->type instanceof FieldtypePage) {
				continue;
			}
			$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . $field->getTable() . '` WHERE `data`=:id');
			$query->execute([':id' => $id]);
			$count += (int) $query->fetchColumn();
		}

		return $count;
	}

	private function reload(User $user): User {
		wire('pages')->uncacheAll();
		$reloaded = wire('users')->get('id=' . (int) $user->id . ', include=all');
		$this->assertTrue((bool) $reloaded->id, 'Account ' . $user->id . ' not found.');

		return $reloaded;
	}

	private function newUser(string $suffix, string $role, ?string $email = null, bool $unpublished = false): User {
		$users = wire('users');
		$name = self::PREFIX . $suffix . '-' . bin2hex(random_bytes(3));
		$user = wire('pages')->newPage(['template' => $users->getTemplate(), 'pageClass' => $users->getPageClass()]);
		$user->of(false);
		$user->parent = $users->getParent();
		$user->name = $name;
		$user->pass = self::PASSWORD;
		$user->email = $email ?? $name . '@example.com';
		$user->first_name = 'Testperson';
		$user->last_name = self::PREFIX . 'name';
		$this->assertTrue((bool) wire('roles')->get($role)->id, 'Role ' . $role . ' not found.');
		$user->addRole('guest');
		$user->addRole($role);
		if ($unpublished) {
			$user->addStatus(Page::statusUnpublished);
		}
		$users->save($user);

		return $this->reload($user);
	}

	/**
	 * A portrait next to the seed portraits that refers to the given accounts.
	 *
	 * @param User[] $accounts
	 */
	private function newPortrait(array $accounts): Page {
		$parent = Fixtures::page(Fixtures::PORTRAIT_1_PATH)->parent;
		$portrait = new Page();
		$portrait->template = 'portrait';
		$portrait->parent = $parent;
		$portrait->name = self::PREFIX . 'portrait-' . bin2hex(random_bytes(3));
		$portrait->title = 'Test Portrait';
		$portrait->of(false);
		foreach ($accounts as $account) {
			$portrait->user_accounts->add($account);
		}
		wire('pages')->save($portrait, ['quiet' => true]);
		wire('pages')->uncacheAll();
		$stored = wire('pages')->get('id=' . $portrait->id . ', include=all');
		$this->assertCount(count($accounts), $stored->getUnformatted('user_accounts'));

		return $stored;
	}

	/**
	 * A second database connection, like the one of a parallel request.
	 */
	private function otherConnection(): \PDO {
		$config = wire('config');
		$dsn = 'mysql:dbname=' . $config->dbName . ';host=' . $config->dbHost . ($config->dbPort ? ';port=' . $config->dbPort : '');
		if ($config->dbSocket) {
			$dsn = 'mysql:unix_socket=' . $config->dbSocket . ';dbname=' . $config->dbName;
		}

		return new \PDO($dsn, $config->dbUser, $config->dbPass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
	}

	private function takeLock(\PDO $connection, string $name): int {
		return (int) $connection->query('SELECT GET_LOCK(' . $connection->quote($name) . ', 0)')->fetchColumn();
	}

	private function fromClient(string $address, callable $call): mixed {
		$_SERVER['REMOTE_ADDR'] = $address;

		return $call();
	}

	private function setStatic(string $class, string $property, mixed $value): void {
		$reflection = new \ReflectionProperty($class, $property);
		$reflection->setValue(null, $value);
	}

	/**
	 * Replaces the locked API variable $cache in this process.
	 */
	private function setCache(\ProcessWire\WireCache $cache): void {
		$fuel = $this->getProtected(wire(), 'fuel');
		$this->setProtected($fuel, 'data', ['cache' => $cache] + $this->getProtected($fuel, 'data'));
		$this->assertSame($cache, wire('cache'));
	}

	private function newAuth(): Auth {
		$auth = new Auth();
		$this->setProtected($auth, 'application', wire('modules')->get('AppApi')->getApplication(self::applicationId()));

		return $auth;
	}

	private function useBearer(string $jwt): void {
		unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['AUTHORIZATION']);
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $jwt;
	}

	private function catchApiException(callable $call): ?AppApiException {
		try {
			$call();
		} catch (AppApiException $e) {
			return $e;
		}

		return null;
	}

	private function assertApiError(int $status, string $errorcode, ?AppApiException $error, string $message = ''): void {
		$this->assertNotNull($error, trim($message . ' Expected an AppApi error ' . $status . ' ' . $errorcode . ', got none.'));
		$this->assertSame(
			[$status, $errorcode],
			[$error->getCode(), $error->getAdditionals()['errorcode'] ?? null],
			trim($message . ' ' . get_class($error) . ': ' . $error->getMessage())
		);
	}

	private function getProtected(object $object, string $property): mixed {
		$reflection = new \ReflectionProperty($object, $property);
		$reflection->setAccessible(true);

		return $reflection->getValue($object);
	}

	private function setProtected(object $object, string $property, mixed $value): void {
		$reflection = new \ReflectionProperty($object, $property);
		$reflection->setAccessible(true);
		$reflection->setValue($object, $value);
	}

	private static function applicationId(): int {
		$envAppId = getenv('MF_TEST_API_APP_ID');

		return $envAppId !== false && $envAppId !== '' ? (int) $envAppId : 2;
	}
}
