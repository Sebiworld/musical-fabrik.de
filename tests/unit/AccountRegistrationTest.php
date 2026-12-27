<?php

declare(strict_types=1);
namespace Tests\Unit;

use FastRoute\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProcessWire\AccountApi;
use ProcessWire\AppApiException;
use ProcessWire\Application;
use ProcessWire\Auth;
use ProcessWire\ConfigApi;
use ProcessWire\HookEvent;
use ProcessWire\MfAuth;
use ProcessWire\Router;
use ProcessWire\User;
use ProcessWire\WireException;
use Tests\Support\MfAuthTables;

use function ProcessWire\wire;
use function ProcessWire\wireMail;

/**
 * Self-registration with e-mail confirmation (AccountApi, MfAuth):
 * - The setting "activate_registration" (off by default) decides whether the registration routes exist; links of
 *   open registrations can be confirmed while it is off.
 * - New, existing and admin addresses get the same answer and no password hash; existing addresses get the mail
 *   "you already have an account" instead of a confirmation mail.
 * - The password is set on confirmation: the token is checked first, a missing or short password leaves the
 *   registration open. Confirmation creates the account with role app-user only and answers like a login; tokens
 *   are single-use.
 * - Throttling, mail limit per address, honeypot, cleanup of expired registrations and tokens.
 * - Every e-mail address belongs to at most one user (case and surrounding spaces ignored).
 * - The single-use tokens of MfAuth (issueToken/consumeToken) and isAdminAccount().
 *
 * - Mail links come only from the configured frontend base URL, never from the request; without it no account mail
 *   is sent. Account mails are switched off by $config->mfAuthDisableAccountMails only.
 * - A failed upgrade fails; a failed account save keeps the registration; the address quota is taken under a lock.
 *
 * Mails are never sent: a hook replaces WireMail::send() and records them. Log lines of MfAuth are recorded instead
 * of written. The test creates its own users and registrations (addresses at example.com) and removes them again.
 * Settings and $config values are only changed in this process; the upgrade tests set tables of MfAuth aside for a
 * moment (MfAuthTables).
 */
final class AccountRegistrationTest extends TestCase {
	private const PREFIX = 'test-fixture-account-';

	private const PASSWORD = 'correct-horse-battery';

	/** Existing role of the test database with the permission page-edit. */
	private const ADMIN_ROLE = 'redakteur';

	/** @var string[] */
	private array $hookIds = [];

	/** @var array<int, array{to: array, subject: string, body: string, bodyHTML: string}> */
	private array $mails = [];

	/** @var string[] */
	private array $logLines = [];

	private int $passwordHashes = 0;

	private array $savedServer = [];

	private array $savedGet = [];

	private array $savedSettings = [];

	private mixed $savedApplication = null;

	private mixed $savedDisableMails = null;

	private string $savedHttpHost = '';

	private ?array $savedSeoConfig = null;

	public static function setUpBeforeClass(): void {
		$path = wire('config')->paths->AppApi;
		require_once $path . 'classes/Auth.php';
		require_once $path . 'classes/Router.php';
		require_once wire('config')->paths->site . 'api/AccountApi.class.php';
		require_once wire('config')->paths->site . 'api/ConfigApi.class.php';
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
		unset($_SERVER['HTTP_X_FORWARDED_FOR']);

		$module = wire('modules')->get('MfAuth');
		$this->savedSettings['activate_registration'] = $module->get('activate_registration');
		$module->set('activate_registration', 1);
		$config = wire('config');
		$this->savedDisableMails = $config->mfAuthDisableAccountMails;
		$config->mfAuthDisableAccountMails = false;
		$this->savedHttpHost = (string) $config->httpHost;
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
		$this->hookIds[] = wire()->addHookBefore('Password::setPass', function (HookEvent $event): void {
			$this->passwordHashes++;
		});
	}

	protected function tearDown(): void {
		foreach ($this->hookIds as $hookId) {
			wire()->removeHook($hookId);
		}
		$this->hookIds = [];
		$_SERVER = $this->savedServer;
		$_GET = $this->savedGet;
		$module = wire('modules')->get('MfAuth');
		foreach ($this->savedSettings as $setting => $value) {
			$module->set($setting, $value);
		}
		$this->setProtected(Auth::getInstance(), 'application', $this->savedApplication);
		wire('config')->mfAuthDisableAccountMails = $this->savedDisableMails;
		wire('config')->httpHost = $this->savedHttpHost;
		if ($this->savedSeoConfig !== null) {
			$this->seoConfigs()->configData(wire('modules')->getModuleID('SeoMaestro'), $this->savedSeoConfig);
			$this->savedSeoConfig = null;
		}
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		self::removeFixtures();
	}

	/**
	 * Removes test users (by name and by address), their tokens, registrations, test tokens and request counters.
	 */
	private static function removeFixtures(): void {
		$database = wire('database');
		$users = wire('users');
		$ids = $users->findIDs('name^=' . self::PREFIX . ', include=all');
		$emailTable = wire('fields')->get('email')->getTable();
		$query = $database->prepare('SELECT `pages_id` FROM `' . $emailTable . '` WHERE `data` LIKE :pattern');
		$query->execute([':pattern' => self::PREFIX . '%@example.com']);
		$ids = array_unique(array_merge($ids, array_map('intval', $query->fetchAll(\PDO::FETCH_COLUMN))));
		foreach ($ids as $id) {
			$user = $users->get('id=' . (int) $id . ', include=all');
			if (!$user->id || !str_starts_with((string) $user->name, self::PREFIX) && !str_starts_with((string) $user->email, self::PREFIX)) {
				continue;
			}
			$database->exec('DELETE FROM `' . \ProcessWire\AppApi::tableApptokens . '` WHERE `user_id`=' . (int) $user->id);
			$users->delete($user);
		}
		$query = $database->prepare('DELETE FROM `' . MfAuth::tableRegistrations . '` WHERE `email` LIKE :pattern');
		$query->execute([':pattern' => self::PREFIX . '%']);
		$query = $database->prepare('DELETE FROM `' . MfAuth::tableTokens . '` WHERE `purpose` LIKE :pattern');
		$query->execute([':pattern' => self::PREFIX . '%']);
		wire('cache')->delete(AccountApi::THROTTLE_PREFIX . '*');
		wire('cache')->delete(AccountApi::ADDRESS_PREFIX . '*');
		// Logins of the accounts created by confirmation (user names from the test names) count here as well.
		$database->exec("DELETE FROM `session_login_throttle` WHERE `name` LIKE 'test-fixture-account-%' OR `name` LIKE 'testperson-test-fixture-account-%'");
		wire('pages')->uncacheAll();
	}

	// ---- Routes and setting --------------------------------------------------------------------------------------

	public function testRegistrationIsSwitchedOffByDefault(): void {
		$config = (static function (string $file): mixed {
			include $file;

			return $config ?? null;
		})(wire('config')->paths->MfAuth . 'MfAuth.config.php');
		$this->assertIsArray($config);
		$this->assertSame('checkbox', $config['activate_registration']['type']);
		$this->assertSame(0, $config['activate_registration']['value']);
		$this->assertNotSame('', $config['activate_registration']['label']);
		$this->assertArrayNotHasKey('disable_account_mails', $config, 'Account mails are switched off in $config only.');
	}

	public function testWithoutRegistrationOnlyTheConfirmationRouteExists(): void {
		$this->assertSame(
			[['OPTIONS', 'registration/confirm'], ['POST', 'registration/confirm']],
			self::routeKeys(AccountApi::routes(false))
		);
		$this->assertSame(
			[
				['OPTIONS', 'registration'], ['POST', 'registration'],
				['OPTIONS', 'registration/resend'], ['POST', 'registration/resend'],
				['OPTIONS', 'registration/confirm'], ['POST', 'registration/confirm'],
			],
			self::routeKeys(AccountApi::routes(true))
		);
	}

	public function testConfigurationReportsTheSetting(): void {
		$module = wire('modules')->get('MfAuth');
		$module->set('activate_registration', 0);
		$this->assertFalse(ConfigApi::getConfiguration((object) [])['activate_registration']);
		$this->assertFalse(AccountApi::isRegistrationActive());

		$module->set('activate_registration', 1);
		$this->assertTrue(ConfigApi::getConfiguration((object) [])['activate_registration']);
		$this->assertTrue(AccountApi::isRegistrationActive());
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function unusableTokens(): array {
		return [
			'unknown' => ['unknown'],
			'empty' => ['empty'],
			'used' => ['used'],
			'expired' => ['expired'],
		];
	}

	#[DataProvider('unusableTokens')]
	public function testUnusableTokenIsAnsweredLikeAnUnknownRouteWhileSwitchedOff(string $kind): void {
		$token = $this->unusableToken($kind);
		wire('modules')->get('MfAuth')->set('activate_registration', 0);

		// Without a password: the token is checked first.
		$error = $this->catchApiException(fn () => $this->confirm($token, null));
		$unknownRoute = $this->catchApiException(fn () => (new Router())->handle([Dispatcher::NOT_FOUND]));

		$this->assertNotNull($error);
		$this->assertNotNull($unknownRoute);
		$this->assertSame(
			[get_class($unknownRoute), $unknownRoute->getCode(), $unknownRoute->getMessage(), $unknownRoute->getAdditionals(), $unknownRoute->getFile(), $unknownRoute->getLine()],
			[get_class($error), $error->getCode(), $error->getMessage(), $error->getAdditionals(), $error->getFile(), $error->getLine()]
		);
	}

	public function testOpenRegistrationCanBeConfirmedWhileSwitchedOff(): void {
		$email = $this->address('off');
		AccountApi::register($this->registration($email));
		$token = $this->tokenFromMail(0);

		wire('modules')->get('MfAuth')->set('activate_registration', 0);
		$result = $this->confirm($token);

		$this->assertSame(['refresh_token', 'username'], array_keys($result));
		$this->assertSame(1, $this->countUsersWithEmail($email));
	}

	public function testPasswordIsCheckedWhileSwitchedOff(): void {
		$email = $this->address('off-password');
		AccountApi::register($this->registration($email));
		$token = $this->tokenFromMail(0);

		wire('modules')->get('MfAuth')->set('activate_registration', 0);
		$error = $this->catchApiException(fn () => $this->confirm($token, 'short'));

		$this->assertApiError(400, 'invalid_parameters', $error);
		$this->assertSame(['password' => 'password_too_short'], $error->getAdditionals()['fields'] ?? null);
		$this->assertSame(1, $this->countRegistrations($email));
	}

	// ---- Registration ----------------------------------------------------------------------------------------

	public function testNewAddressGetsOneConfirmationMail(): void {
		$email = $this->address('new');

		$result = AccountApi::register($this->registration($email));

		$this->assertSame(['success' => true, 'responseCode' => 202], $result);
		$this->assertCount(1, $this->mails);
		$mail = $this->mails[0];
		$this->assertSame([$email], $mail['to']);
		$this->assertSame(sprintf('Bestätige deine Registrierung bei %s', $this->siteName()), $mail['subject']);
		$this->assertStringStartsWith('Hallo,' . "\r\n", $mail['body']);
		$this->assertStringContainsString('Hast du dich nicht registriert? Dann ignorier diese Mail einfach.', $mail['body']);
		$this->assertStringNotContainsString('Testperson', $mail['body'] . $mail['bodyHTML'] . $mail['subject'], 'No text from the request in the mail');
		$base = self::configuredBase();
		$this->assertMatchesRegularExpression('#' . preg_quote($base, '#') . '/registrieren/bestaetigen\?token=[A-Za-z0-9_-]{43}(\s|$)#', $mail['body']);
		$this->assertStringContainsString('/registrieren/bestaetigen?token=' . $this->tokenFromMail(0), $mail['bodyHTML']);
		$this->assertSame(1, $this->countRegistrations($email));
		$this->assertSame(0, $this->countUsersWithEmail($email), 'The account is created only on confirmation.');
		$this->assertSame(0, $this->passwordHashes, 'The password is set only on confirmation.');
	}

	public function testRegistrationStoresNoPasswordOrPlainToken(): void {
		$email = $this->address('stored');
		$data = $this->registration($email);
		$data->password = self::PASSWORD;
		AccountApi::register($data);
		$token = $this->tokenFromMail(0);

		$query = wire('database')->prepare('SELECT * FROM `' . MfAuth::tableRegistrations . '` WHERE `email`=:email');
		$query->execute([':email' => $email]);
		$row = $query->fetch(\PDO::FETCH_ASSOC);

		$this->assertIsArray($row);
		$stored = implode('|', $row);
		$this->assertStringNotContainsString(self::PASSWORD, $stored);
		$this->assertStringNotContainsString($token, $stored);
		$this->assertSame(hash('sha256', $token), $row['token_hash']);
		$this->assertEqualsWithDelta(time() + 86400, (int) $row['expires'], 5);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function existingAccounts(): array {
		return [
			'existing account' => ['app-user'],
			'admin account' => [self::ADMIN_ROLE],
		];
	}

	#[DataProvider('existingAccounts')]
	public function testExistingAddressIsAnsweredLikeANewOne(string $role): void {
		$newResult = AccountApi::register($this->registration($this->address('fresh')));
		$this->mails = [];

		$account = $this->newUser('owner', $role);
		$this->passwordHashes = 0;
		// Other case and surrounding spaces: still the same address.
		$result = AccountApi::register($this->registration('  ' . strtoupper($account->email) . ' '));

		$this->assertSame($newResult, $result);
		$this->assertSame(0, $this->passwordHashes, 'No password hash, as for a new address');
		$this->assertCount(1, $this->mails);
		$this->assertSame([strtolower($account->email)], $this->mails[0]['to']);
		$this->assertSame(sprintf('Du hast schon ein Konto bei %s', $this->siteName()), $this->mails[0]['subject']);
		$base = self::configuredBase();
		$this->assertStringContainsString($base . '/passwort-vergessen', $this->mails[0]['body']);
		$this->assertStringNotContainsString('token=', $this->mails[0]['body']);
		$this->assertSame(0, $this->countRegistrations($account->email));
		$this->assertSame(1, $this->countUsersWithEmail($account->email));
	}

	/**
	 * @return array<string, array{array<string, mixed>, array<string, string>}>
	 */
	public static function invalidRegistrations(): array {
		return [
			'everything missing' => [
				['first_name' => null, 'last_name' => null, 'email' => null, 'privacy_accepted' => null],
				['first_name' => 'required', 'last_name' => 'required', 'email' => 'required', 'privacy_accepted' => 'privacy_not_accepted'],
			],
			'blank names' => [['first_name' => '  ', 'last_name' => '<b></b>'], ['first_name' => 'required', 'last_name' => 'required']],
			'invalid email' => [['email' => 'no-address'], ['email' => 'invalid_email']],
			'email with spaces inside' => [['email' => 'a b@example.com'], ['email' => 'invalid_email']],
			'email with a quoted name' => [['email' => '"a b"@example.com'], ['email' => 'invalid_email']],
			'email with another address in it' => [['email' => '"1<other@example.com>"@example.org'], ['email' => 'invalid_email']],
			'email not a string' => [['email' => ['x@example.com']], ['email' => 'required']],
			'short password is ignored' => [['email' => 'no-address', 'password' => '123'], ['email' => 'invalid_email']],
			'privacy not accepted' => [['privacy_accepted' => false], ['privacy_accepted' => 'privacy_not_accepted']],
			'privacy as string false' => [['privacy_accepted' => 'false'], ['privacy_accepted' => 'privacy_not_accepted']],
		];
	}

	/**
	 * @param array<string, mixed> $changes
	 * @param array<string, string> $fields
	 */
	#[DataProvider('invalidRegistrations')]
	public function testInvalidRegistrationNamesTheFields(array $changes, array $fields): void {
		$data = (array) $this->registration($this->address('invalid'));
		foreach ($changes as $key => $value) {
			if ($value === null) {
				unset($data[$key]);
			} else {
				$data[$key] = $value;
			}
		}

		$error = $this->catchApiException(fn () => AccountApi::register((object) $data));

		$this->assertApiError(400, 'invalid_parameters', $error);
		$this->assertSame($fields, $error->getAdditionals()['fields'] ?? null);
		$this->assertSame([], $this->mails);
		$this->assertSame(0, $this->passwordHashes);
	}

	public function testAcceptedPrivacyVariantsAreValid(): void {
		foreach ([true, 1, '1', 'true', 'on'] as $index => $accepted) {
			$data = $this->registration($this->address('valid-' . $index));
			$data->privacy_accepted = $accepted;

			$this->assertSame(202, AccountApi::register($data)['responseCode']);
		}
		$this->assertCount(5, $this->mails);
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function passwordsSentWithTheRegistration(): array {
		return [
			'none' => [null],
			'short' => ['123'],
			'valid' => [self::PASSWORD],
			'not a string' => [['x']],
		];
	}

	#[DataProvider('passwordsSentWithTheRegistration')]
	public function testPasswordSentWithTheRegistrationIsIgnored(mixed $password): void {
		$email = $this->address('ignored');
		$data = $this->registration($email);
		if ($password !== null) {
			$data->password = $password;
		}

		$this->assertSame(['success' => true, 'responseCode' => 202], AccountApi::register($data));
		$this->assertSame(0, $this->passwordHashes);
		$this->assertCount(1, $this->mails);

		// The account gets the password of the confirmation only.
		$this->confirm($this->tokenFromMail(0), 'another-password');
		$user = $this->userByEmail($email);
		$this->assertTrue($user->pass->matches('another-password'));
		$this->assertFalse($user->pass->matches(self::PASSWORD));
	}

	public function testRegistrationAgainReplacesTheOpenRegistration(): void {
		$email = $this->address('again');
		AccountApi::register($this->registration($email));
		$first = $this->tokenFromMail(0);
		$data = $this->registration($email);
		$data->first_name = 'Andere';
		AccountApi::register($data);
		$second = $this->tokenFromMail(1);

		$this->assertSame(1, $this->countRegistrations($email));
		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => $this->confirm($first)));
		$this->confirm($second);
		$this->assertSame('Andere', $this->userByEmail($email)->first_name);
	}

	public function testFilledHoneypotIsAnsweredLikeSuccessWithoutAnything(): void {
		$email = $this->address('honeypot');
		$data = $this->registration($email);
		$data->website = 'https://spam.example';

		$result = AccountApi::register($data);

		$this->assertSame(['success' => true, 'responseCode' => 202], $result);
		$this->assertSame([], $this->mails);
		$this->assertSame(0, $this->countRegistrations($email));
		$this->assertSame(0, $this->passwordHashes);
	}

	// ---- Confirmation ----------------------------------------------------------------------------------------

	public function testConfirmationCreatesTheAccountAndLogsItIn(): void {
		$email = $this->address('confirm');
		AccountApi::register($this->registration($email));
		$token = $this->tokenFromMail(0);

		$result = $this->confirm($token);

		$this->assertSame(['refresh_token', 'username'], array_keys($result));
		$user = $this->userByEmail($email);
		$this->assertTrue((bool) $user->id);
		$this->assertSame($user->name, $result['username']);
		$this->assertStringStartsWith('testperson-' . self::PREFIX, $user->name);
		$this->assertSame('Testperson', $user->first_name);
		$this->assertSame(self::PREFIX . 'name', $user->last_name);
		$this->assertSame($email, $user->email);
		$this->assertSame(['app-user', 'guest'], $this->sortedRoleNames($user));
		$this->assertFalse($user->isUnpublished());
		$this->assertFalse(MfAuth::isAdminAccount($user));
		$this->assertFalse($user->hasPermission('page-edit'));
		$this->assertFalse($user->isSuperuser());
		$this->assertSame(0, $this->countRegistrations($email));
		$this->assertSame(1, $this->countApptokens($user));

		// The refresh token belongs to the new account and works:
		$this->useBearer($result['refresh_token']);
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		$this->assertArrayHasKey('access_token', $this->newAuth()->getAccessToken());

		// Login with the password of the confirmation, by name and by e-mail:
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		$this->assertArrayHasKey('refresh_token', $this->newAuth()->doLogin((object) ['username' => $user->name, 'password' => self::PASSWORD]));
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		$this->assertArrayHasKey('refresh_token', $this->newAuth()->doLogin((object) ['email' => $email, 'password' => self::PASSWORD]));
	}

	/**
	 * @return array<string, array{mixed, string}>
	 */
	public static function unusablePasswords(): array {
		return [
			'missing' => [null, 'required'],
			'empty' => ['', 'required'],
			'not a string' => [['correct-horse-battery'], 'required'],
			'nine characters' => ['123456789', 'password_too_short'],
			'nine characters, multibyte' => ['äöüäöüäöü', 'password_too_short'],
			'only spaces' => ['            ', 'password_edge_spaces'],
			'space at the end' => [self::PASSWORD . ' ', 'password_edge_spaces'],
		];
	}

	#[DataProvider('unusablePasswords')]
	public function testConfirmationNeedsAPasswordAndKeepsTheTokenWithoutOne(mixed $password, string $code): void {
		$email = $this->address('password');
		AccountApi::register($this->registration($email));
		$token = $this->tokenFromMail(0);

		$error = $this->catchApiException(fn () => $this->confirm($token, $password));

		$this->assertApiError(400, 'invalid_parameters', $error);
		$this->assertSame(['password' => $code], $error->getAdditionals()['fields'] ?? null);
		$this->assertSame(0, $this->countUsersWithEmail($email));
		$this->assertSame(1, $this->countRegistrations($email), 'The registration stays open.');

		// The same link still works with a valid password.
		$this->assertSame(['refresh_token', 'username'], array_keys($this->confirm($token)));
		$this->assertSame(1, $this->countUsersWithEmail($email));
	}

	public function testPasswordOfTenCharactersIsValid(): void {
		$email = $this->address('ten');
		AccountApi::register($this->registration($email));

		$this->confirm($this->tokenFromMail(0), 'äöüäöüäöüä');
		$user = $this->userByEmail($email);

		$this->assertTrue($user->pass->matches('äöüäöüäöüä'));
	}

	public function testPasswordInTheQueryIsIgnored(): void {
		$email = $this->address('query');
		AccountApi::register($this->registration($email));
		$token = $this->tokenFromMail(0);
		$_GET = ['password' => self::PASSWORD];

		$error = $this->catchApiException(fn () => $this->confirm($token, null));

		$this->assertApiError(400, 'invalid_parameters', $error);
		$this->assertSame(['password' => 'required'], $error->getAdditionals()['fields']);
		$this->assertSame(1, $this->countRegistrations($email));
	}

	public function testFailedAccountSaveKeepsTheRegistration(): void {
		$email = $this->address('save-fails');
		AccountApi::register($this->registration($email));
		$token = $this->tokenFromMail(0);
		$hookId = wire()->addHookBefore('Pages::saveReady', function (HookEvent $event) use ($email): void {
			if ((string) $event->arguments(0)->get('email') === $email) {
				throw new WireException('Saving fails in this test.');
			}
		});

		try {
			$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => $this->confirm($token)));
		} finally {
			wire()->removeHook($hookId);
		}

		$this->assertSame(1, $this->countRegistrations($email), 'The registration stays open.');
		$this->assertSame(0, $this->countUsersWithEmail($email));
		$this->assertSame(['refresh_token', 'username'], array_keys($this->confirm($token)));
		$this->assertSame(1, $this->countUsersWithEmail($email));
	}

	public function testUserNamesStayUnique(): void {
		$first = $this->address('same-a');
		$second = $this->address('same-b');
		AccountApi::register($this->registration($first));
		AccountApi::register($this->registration($second));

		$one = $this->confirm($this->tokenFromMail(0));
		$two = $this->confirm($this->tokenFromMail(1));

		$this->assertNotSame($one['username'], $two['username']);
		$this->assertSame($two['username'], $this->userByEmail($second)->name);
	}

	/**
	 * AppApi looks up a login by user name first. The name of a new account must not be what it makes of the e-mail
	 * address of somebody else.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function namesLikeAddresses(): array {
		return [
			'name and domain' => ['%s', 'example.com', '%s@example.com'],
			'dots in both names' => ['%s.b', 'mail.example.com', '%s.b@mail.example.com'],
			'everything in the last name' => ['%s', 'b example.com', '%s+b@example.com'],
			'underscores and hyphens' => ['%s_b', 'my-example.com', '%s_b@my-example.com'],
			'dots next to other separators' => ['%s_.', '-.example..com.', '%s@example.com'],
		];
	}

	#[DataProvider('namesLikeAddresses')]
	public function testNoUserNameIsReadAsAnAddressOfSomebodyElse(string $firstName, string $lastName, string $address): void {
		$local = 'test-fixture-reg-' . bin2hex(random_bytes(2));
		$address = sprintf($address, $local);
		$owner = $this->newUser('owner', 'app-user', $address);
		$data = $this->registration($this->address('namesake'));
		$data->first_name = sprintf($firstName, $local);
		$data->last_name = $lastName;
		AccountApi::register($data);

		$name = $this->confirm($this->tokenFromMail(0))['username'];

		$this->assertStringNotContainsString('.', $name);
		$this->assertMatchesRegularExpression('/^[a-z0-9]+([-_][a-z0-9]+)*$/', $name);
		$this->assertSame(0, (int) wire('users')->get(Auth::getLoginUserSelector('name', $address))->id, $name);
		$this->assertSame((int) $owner->id, (int) wire('users')->get(Auth::getLoginUserSelector('email', $address))->id);
	}

	#[DataProvider('unusableTokens')]
	public function testUnusableTokenIsRejected(string $kind): void {
		$token = $this->unusableToken($kind);

		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => $this->confirm($token)));
		// The token is checked before the password, so the password rules cannot be probed without a token.
		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => $this->confirm($token, 'short')));
		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => $this->confirm($token, null)));
	}

	public function testTokenOfAnotherPurposeIsRejected(): void {
		$token = MfAuth::issueToken(self::PREFIX . 'purpose', ['email' => $this->address('purpose')], 60);

		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => $this->confirm($token)));
	}

	public function testConfirmationFailsWhenTheAddressWasTakenMeanwhile(): void {
		$email = $this->address('taken');
		AccountApi::register($this->registration($email));
		$token = $this->tokenFromMail(0);
		$this->newUser('taker', 'app-user', strtoupper($email));

		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => $this->confirm($token)));
		$this->assertSame(1, $this->countUsersWithEmail($email));
		$this->assertSame(0, $this->countRegistrations($email));
	}

	// ---- Resend ----------------------------------------------------------------------------------------------

	public function testResendGivesAnOpenRegistrationANewLink(): void {
		$email = $this->address('resend');
		AccountApi::register($this->registration($email));
		$first = $this->tokenFromMail(0);

		$result = AccountApi::resendRegistration((object) ['email' => strtoupper($email)]);

		$this->assertSame(['success' => true, 'responseCode' => 202], $result);
		$this->assertCount(2, $this->mails);
		$this->assertSame([$email], $this->mails[1]['to']);
		$second = $this->tokenFromMail(1);
		$this->assertNotSame($first, $second);
		$this->assertApiError(400, 'token_invalid', $this->catchApiException(fn () => $this->confirm($first)));
		$this->assertSame(['refresh_token', 'username'], array_keys($this->confirm($second)));
	}

	public function testResendAnswersAlikeForEveryAddress(): void {
		$open = $this->address('resend-open');
		AccountApi::register($this->registration($open));
		$account = $this->newUser('resend-account', 'app-user');
		$admin = $this->newUser('resend-admin', self::ADMIN_ROLE);
		$this->mails = [];

		$results = [];
		foreach ([$open, $account->email, $admin->email, $this->address('resend-unknown'), 'no-address', ''] as $email) {
			$results[] = AccountApi::resendRegistration((object) ['email' => $email]);
		}
		$results[] = AccountApi::resendRegistration((object) []);

		$this->assertSame(array_fill(0, 7, ['success' => true, 'responseCode' => 202]), $results);
		$this->assertSame([[$open], [$account->email], [$admin->email]], array_column($this->mails, 'to'));
		$this->assertSame(sprintf('Bestätige deine Registrierung bei %s', $this->siteName()), $this->mails[0]['subject']);
		$this->assertSame(sprintf('Du hast schon ein Konto bei %s', $this->siteName()), $this->mails[1]['subject']);
		$this->assertSame(sprintf('Du hast schon ein Konto bei %s', $this->siteName()), $this->mails[2]['subject']);
	}

	// ---- Spam protection -------------------------------------------------------------------------------------

	public function testRegistrationIsThrottledPerClient(): void {
		for ($i = 0; $i < AccountApi::THROTTLE_LIMIT; $i++) {
			$this->assertSame(202, AccountApi::register($this->registration($this->address('throttle-' . $i)))['responseCode']);
		}

		$error = $this->catchApiException(fn () => AccountApi::register($this->registration($this->address('throttle-x'))));

		$this->assertApiError(429, 'too_many_requests', $error);
		$this->assertSame(0, $this->countRegistrations($this->address('throttle-x')));

		$_SERVER['REMOTE_ADDR'] = '198.51.100.255';
		$this->assertSame(202, AccountApi::register($this->registration($this->address('throttle-other')))['responseCode'], 'Other clients are not affected.');
	}

	public function testInvalidRequestsDoNotCountForTheThrottle(): void {
		for ($i = 0; $i < AccountApi::THROTTLE_LIMIT + 2; $i++) {
			$this->catchApiException(fn () => AccountApi::register((object) []));
		}

		$this->assertSame(202, AccountApi::register($this->registration($this->address('after-invalid')))['responseCode']);
	}

	public function testResendIsThrottledPerClient(): void {
		for ($i = 0; $i < AccountApi::THROTTLE_LIMIT; $i++) {
			AccountApi::resendRegistration((object) ['email' => $this->address('resend-throttle-' . $i)]);
		}

		$this->assertApiError(429, 'too_many_requests', $this->catchApiException(fn () => AccountApi::resendRegistration((object) ['email' => $this->address('resend-throttle-x')])));
	}

	public function testMailsPerAddressAreLimitedWithoutChangingTheAnswer(): void {
		$email = $this->address('limit');
		$results = [];
		for ($i = 0; $i < AccountApi::ADDRESS_LIMIT + 2; $i++) {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.' . (10 + $i);
			$results[] = AccountApi::register($this->registration($email));
		}

		$this->assertSame(array_fill(0, AccountApi::ADDRESS_LIMIT + 2, ['success' => true, 'responseCode' => 202]), $results);
		$this->assertCount(AccountApi::ADDRESS_LIMIT, $this->mails);
	}

	public function testDisabledAccountMailsAreNotSent(): void {
		wire('config')->mfAuthDisableAccountMails = true;
		$email = $this->address('disabled');

		AccountApi::register($this->registration($email));

		$this->assertSame([], $this->mails);
		$this->assertSame(1, $this->countRegistrations($email));
		$this->assertContains('Account mail not sent (account mails are disabled): registration-confirm', $this->logLines);
		$this->assertStringNotContainsString($email, implode("\n", $this->logLines));
	}

	public function testOnlyTheServerConfigDisablesAccountMails(): void {
		// A setting of an earlier version in the module configuration (database) has no effect.
		wire('modules')->get('MfAuth')->set('disable_account_mails', 1);
		wire('config')->mfAuthDisableAccountMails = null;

		AccountApi::register($this->registration($this->address('config')));

		$this->assertCount(1, $this->mails);
	}

	public function testMailLinksDoNotComeFromTheRequestHost(): void {
		wire('config')->httpHost = 'attacker.example';
		$_SERVER['HTTP_HOST'] = 'attacker.example';
		$_SERVER['SERVER_NAME'] = 'attacker.example';
		$account = $this->newUser('host-account', 'app-user');

		AccountApi::register($this->registration($this->address('host')));
		AccountApi::register($this->registration($account->email));

		$this->assertCount(2, $this->mails);
		foreach ($this->mails as $mail) {
			$this->assertStringNotContainsString('attacker.example', implode("\n", [$mail['subject'], $mail['body'], $mail['bodyHTML']]));
			$this->assertStringContainsString(self::configuredBase() . '/', $mail['body']);
		}
	}

	public function testWithoutFrontendBaseUrlNoAccountMailIsSent(): void {
		$this->setSeoBaseUrl('');
		wire('config')->httpHost = 'attacker.example';
		$_SERVER['HTTP_HOST'] = 'attacker.example';
		$open = $this->address('no-base');
		$account = $this->newUser('no-base-account', 'app-user');

		$results = [
			AccountApi::register($this->registration($open)),
			AccountApi::register($this->registration($account->email)),
			AccountApi::resendRegistration((object) ['email' => $open]),
		];

		$this->assertSame(array_fill(0, 3, ['success' => true, 'responseCode' => 202]), $results);
		$this->assertSame([], $this->mails);
		$this->assertSame(1, $this->countRegistrations($open));
		$this->assertSame([
			'Account mail not sent (no frontend base URL configured): registration-confirm',
			'Account mail not sent (no frontend base URL configured): registration-existing-account',
			'Account mail not sent (no frontend base URL configured): registration-confirm',
		], $this->logLines);
	}

	public function testMailsToTheAddressOfAnAccountAreLimited(): void {
		$account = $this->newUser('limit-account', 'app-user');
		$results = [];
		for ($i = 0; $i < AccountApi::ADDRESS_LIMIT + 2; $i++) {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.' . (40 + $i);
			$results[] = $i % 2 === 0
				? AccountApi::register($this->registration($account->email))
				: AccountApi::resendRegistration((object) ['email' => $account->email]);
		}

		$this->assertSame(array_fill(0, AccountApi::ADDRESS_LIMIT + 2, ['success' => true, 'responseCode' => 202]), $results);
		$this->assertCount(AccountApi::ADDRESS_LIMIT, $this->mails);
		$this->assertSame(array_fill(0, AccountApi::ADDRESS_LIMIT, [$account->email]), array_column($this->mails, 'to'));
	}

	public function testAddressQuotaIsTakenUnderALock(): void {
		$email = $this->address('locked');
		$guard = new \ProcessWire\FormSubmissionGuard(0, MfAuth::normalizeEmail($email), AccountApi::ADDRESS_LIMIT, AccountApi::THROTTLE_WINDOW, AccountApi::ADDRESS_PREFIX);
		$lockName = (new \ReflectionMethod($guard, 'lockName'))->invoke($guard);
		$other = self::otherConnection();
		$this->assertSame(1, (int) $other->query('SELECT GET_LOCK(' . $other->quote($lockName) . ', 0)')->fetchColumn());

		try {
			// A parallel request of this address holds the lock: no mail, same answer.
			$result = AccountApi::register($this->registration($email));
			$this->assertSame(['success' => true, 'responseCode' => 202], $result);
			$this->assertSame([], $this->mails);
		} finally {
			$other->query('SELECT RELEASE_LOCK(' . $other->quote($lockName) . ')');
		}

		$_SERVER['REMOTE_ADDR'] = '203.0.113.60';
		AccountApi::register($this->registration($email));
		$this->assertCount(1, $this->mails);
	}

	// ---- Cleanup ---------------------------------------------------------------------------------------------

	public function testCleanupRemovesExpiredRegistrationsAndTokens(): void {
		$expired = $this->address('expired');
		$valid = $this->address('valid');
		AccountApi::register($this->registration($expired));
		AccountApi::register($this->registration($valid));
		$this->expireRegistration($expired);
		$expiredToken = MfAuth::issueToken(self::PREFIX . 'cleanup', [], 60);
		$validToken = MfAuth::issueToken(self::PREFIX . 'cleanup', [], 60);
		$this->expireToken($expiredToken);

		$this->assertTrue(wire('modules')->get('LazyCron')->hasHook('everyHour()'), 'Cleanup runs with LazyCron');
		MfAuth::cleanupExpired();

		$this->assertSame(0, $this->countRegistrations($expired));
		$this->assertSame(1, $this->countRegistrations($valid));
		$this->assertSame(0, $this->countTokens($expiredToken));
		$this->assertSame(1, $this->countTokens($validToken));
	}

	// ---- Unique e-mail addresses -----------------------------------------------------------------------------

	public function testSavingAUserWithAnAddressOfAnotherUserIsRejected(): void {
		$owner = $this->newUser('unique-owner', 'app-user');
		$other = $this->newUser('unique-other', 'app-user');

		$other->of(false);
		$other->email = '  ' . strtoupper($owner->email) . ' ';
		$this->expectException(WireException::class);
		wire('users')->save($other);
	}

	public function testRejectedAddressIsNotStored(): void {
		$owner = $this->newUser('stored-owner', 'app-user');
		$other = $this->newUser('stored-other', 'app-user');
		$previous = $other->email;

		$other->of(false);
		$other->email = strtoupper($owner->email);
		$this->assertNotNull($this->catchWireException(fn () => wire('users')->save($other)));
		$this->assertNotNull($this->catchWireException(fn () => $other->save('email')));

		wire('pages')->uncacheAll();
		$this->assertSame($previous, wire('users')->get('id=' . $other->id)->email);
		$this->assertSame(1, $this->countUsersWithEmail($owner->email));
	}

	public function testNewUserWithAnAddressOfAnotherUserIsRejected(): void {
		$owner = $this->newUser('new-owner', 'app-user');

		$error = $this->catchWireException(fn () => $this->newUser('new-copy', 'app-user', $owner->email));

		$this->assertNotNull($error);
		$this->assertSame(1, $this->countUsersWithEmail($owner->email));
	}

	public function testSavingWithoutAddressChangeKeepsOldDuplicates(): void {
		$first = $this->newUser('old-duplicate-a', 'app-user');
		$second = $this->newUser('old-duplicate-b', 'app-user');
		// A duplicate from before the rule, written past the hooks.
		$query = wire('database')->prepare('UPDATE `' . wire('fields')->get('email')->getTable() . '` SET `data`=:email WHERE `pages_id`=:id');
		$query->execute([':email' => $first->email, ':id' => $second->id]);
		wire('pages')->uncacheAll();
		$second = wire('users')->get('id=' . $second->id);
		$this->assertSame($first->email, $second->email);

		$second->of(false);
		$second->save('email');
		$second->first_name = 'Changed';
		wire('users')->save($second);

		$this->assertSame(2, $this->countUsersWithEmail($first->email));
		// Changing the address still checks it.
		$third = $this->newUser('old-duplicate-c', 'app-user');
		$second->email = strtoupper($third->email);
		$this->assertNotNull($this->catchWireException(fn () => $second->save('email')));
		$this->assertNotNull($this->catchWireException(fn () => wire('users')->save($second)));
	}

	public function testUserKeepsItsOwnAddressAndEmptyAddressesMayRepeat(): void {
		$user = $this->newUser('own', 'app-user');
		$user->of(false);
		$user->email = strtoupper($user->email);
		wire('users')->save($user);
		$user->first_name = 'Changed';
		wire('users')->save($user);

		$first = $this->newUser('empty-a', 'app-user', '');
		$second = $this->newUser('empty-b', 'app-user', '');
		$this->assertTrue($first->id > 0 && $second->id > 0);
	}

	// ---- Building blocks -------------------------------------------------------------------------------------

	public function testTokenGivesItsPayloadOnce(): void {
		$purpose = self::PREFIX . 'once';
		$token = MfAuth::issueToken($purpose, ['user_id' => 42, 'email' => 'ä@example.com'], 60);

		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
		$this->assertSame(0, $this->countTokensPlain($token), 'Only the hash is stored.');
		$this->assertNull(MfAuth::consumeToken(self::PREFIX . 'other', $token), 'Another purpose');
		$this->assertSame(['user_id' => 42, 'email' => 'ä@example.com'], MfAuth::consumeToken($purpose, $token));
		$this->assertNull(MfAuth::consumeToken($purpose, $token), 'Second use');
	}

	public function testExpiredOrUnknownTokenGivesNull(): void {
		$purpose = self::PREFIX . 'expired';
		$token = MfAuth::issueToken($purpose, ['x' => 1], 60);
		$this->expireToken($token);

		$this->assertNull(MfAuth::consumeToken($purpose, $token));
		$this->assertSame(0, $this->countTokens($token), 'An expired token is removed when it is tried.');
		$this->assertNull(MfAuth::consumeToken($purpose, 'unknown-token-unknown-token-unknown-token'));
		$this->assertNull(MfAuth::consumeToken($purpose, ''));
	}

	public function testAdminAccounts(): void {
		$superuser = wire('users')->get('roles=' . (int) wire('roles')->get('superuser')->id . ', include=all');
		$this->assertTrue((bool) $superuser->id, 'The test database has a superuser.');

		$this->assertTrue(MfAuth::isAdminAccount($superuser));
		$this->assertTrue(MfAuth::isAdminAccount($this->newUser('admin', self::ADMIN_ROLE)));
		$this->assertFalse(MfAuth::isAdminAccount($this->newUser('member', 'app-user')));
		$this->assertFalse(MfAuth::isAdminAccount(wire('users')->getGuestUser()));
	}

	public function testFailedUpgradeFails(): void {
		$database = wire('database');
		$table = MfAuth::tableRegistrations;
		MfAuthTables::setAside($table);
		try {
			// Rows of version 1.1 without user_id: the new unique key on `email` cannot be added.
			$database->exec('CREATE TABLE `' . $table . '` (`id` int(11) NOT NULL AUTO_INCREMENT, `created` datetime NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB');
			$database->exec('INSERT INTO `' . $table . '` (`created`) VALUES (NOW()), (NOW())');

			$error = null;
			try {
				wire('modules')->get('MfAuth')->upgrade('1.1.0', '1.3.0');
			} catch (\Throwable $e) {
				$error = $e;
			}

			// ProcessWire keeps the old version after an exception, so the upgrade runs again on the next refresh.
			$this->assertNotNull($error, 'A failed upgrade must throw.');
		} finally {
			MfAuthTables::putBack();
		}
	}

	public function testRegistrationTableHasTheColumnsOfThisVersion(): void {
		$columns = wire('database')->query('SHOW COLUMNS FROM `' . MfAuth::tableRegistrations . '`')->fetchAll(\PDO::FETCH_COLUMN);
		sort($columns);
		$this->assertSame(['created', 'email', 'expires', 'first_name', 'id', 'last_name', 'token_hash'], $columns, 'Run Modules > Refresh to upgrade MfAuth.');
		$this->assertSame('1.3.0', MfAuth::getModuleInfo()['version']);
	}

	public function testUpgradeCreatesTheTableOfTheSessions(): void {
		$database = wire('database');
		$table = MfAuth::tableSessions;
		$this->assertSame(1, $database->query('SHOW TABLES LIKE ' . $database->quote($table))->rowCount(), 'Run Modules > Refresh to upgrade MfAuth.');
		MfAuthTables::setAside($table);
		try {
			// Runs twice without an error, e.g. after an upgrade that failed at the end.
			wire('modules')->get('MfAuth')->upgrade('1.2.0', '1.3.0');
			wire('modules')->get('MfAuth')->upgrade('1.2.0', '1.3.0');

			$this->assertSame(['user_id', 'generation'], $database->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(\PDO::FETCH_COLUMN));
		} finally {
			MfAuthTables::putBack();
		}
	}

	// ---- Helpers ---------------------------------------------------------------------------------------------

	/**
	 * @param array<int, array> $routes
	 * @return array<int, array{string, string}>
	 */
	private static function routeKeys(array $routes): array {
		return array_map(fn (array $route) => [$route[0], $route[1]], $routes);
	}

	private function address(string $suffix): string {
		return self::PREFIX . $suffix . '-' . bin2hex(random_bytes(3)) . '@example.com';
	}

	private function registration(string $email): object {
		return (object) [
			'first_name' => 'Testperson',
			'last_name' => self::PREFIX . 'name',
			'email' => $email,
			'privacy_accepted' => true,
		];
	}

	/**
	 * Confirms a registration; a password of null is left out of the request.
	 */
	private function confirm(string $token, mixed $password = self::PASSWORD): array {
		$data = (object) ['token' => $token];
		if ($password !== null) {
			$data->password = $password;
		}

		return AccountApi::confirmRegistration($data);
	}

	/**
	 * Frontend base URL of the SeoMaestro configuration, without trailing slash.
	 */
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

	/**
	 * A second database connection, as a parallel request has.
	 */
	private static function otherConnection(): \PDO {
		$config = wire('config');
		$dsn = $config->dbSocket
			? 'mysql:unix_socket=' . $config->dbSocket . ';dbname=' . $config->dbName
			: 'mysql:host=' . $config->dbHost . ';port=' . $config->dbPort . ';dbname=' . $config->dbName;

		return new \PDO($dsn, $config->dbUser, $config->dbPass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
	}

	private function siteName(): string {
		$method = new \ReflectionMethod(AccountApi::class, 'siteName');

		return $method->invoke(null, self::configuredBase());
	}

	private function tokenFromMail(int $index): string {
		$this->assertArrayHasKey($index, $this->mails, 'Mail ' . $index . ' was not sent.');
		$this->assertSame(1, preg_match('#/registrieren/bestaetigen\?token=([A-Za-z0-9_-]+)#', $this->mails[$index]['body'], $match));

		return $match[1];
	}

	private function unusableToken(string $kind): string {
		if ($kind === 'unknown') {
			return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		}
		if ($kind === 'empty') {
			return '';
		}

		$email = $this->address($kind);
		AccountApi::register($this->registration($email));
		$token = $this->tokenFromMail(count($this->mails) - 1);
		if ($kind === 'used') {
			$this->confirm($token);
			wire('users')->setCurrentUser(wire('users')->getGuestUser());
		} else {
			$this->expireRegistration($email);
		}

		return $token;
	}

	private function expireRegistration(string $email): void {
		$query = wire('database')->prepare('UPDATE `' . MfAuth::tableRegistrations . '` SET `expires`=:expires WHERE `email`=:email');
		$query->execute([':expires' => time() - 1, ':email' => $email]);
		$this->assertSame(1, $query->rowCount());
	}

	private function expireToken(string $token): void {
		$query = wire('database')->prepare('UPDATE `' . MfAuth::tableTokens . '` SET `expires`=:expires WHERE `token_hash`=:hash');
		$query->execute([':expires' => time() - 1, ':hash' => hash('sha256', $token)]);
		$this->assertSame(1, $query->rowCount());
	}

	private function countRegistrations(string $email): int {
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . MfAuth::tableRegistrations . '` WHERE `email`=:email');
		$query->execute([':email' => strtolower(trim($email))]);

		return (int) $query->fetchColumn();
	}

	private function countTokens(string $token): int {
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . MfAuth::tableTokens . '` WHERE `token_hash`=:hash');
		$query->execute([':hash' => hash('sha256', $token)]);

		return (int) $query->fetchColumn();
	}

	private function countTokensPlain(string $token): int {
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . MfAuth::tableTokens . '` WHERE `token_hash`=:token OR `payload` LIKE :like');
		$query->execute([':token' => $token, ':like' => '%' . $token . '%']);

		return (int) $query->fetchColumn();
	}

	private function countUsersWithEmail(string $email): int {
		$emailTable = wire('fields')->get('email')->getTable();
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . $emailTable . '` e JOIN `pages` p ON p.`id`=e.`pages_id` WHERE p.`templates_id` IN (' . implode(',', array_map('intval', wire('config')->userTemplateIDs)) . ') AND LOWER(TRIM(e.`data`))=:email');
		$query->execute([':email' => strtolower(trim($email))]);

		return (int) $query->fetchColumn();
	}

	private function countApptokens(User $user): int {
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . \ProcessWire\AppApi::tableApptokens . '` WHERE `user_id`=:id');
		$query->execute([':id' => $user->id]);

		return (int) $query->fetchColumn();
	}

	private function userByEmail(string $email): User {
		wire('pages')->uncacheAll();
		$id = MfAuth::findUserIdByEmail($email);
		$this->assertGreaterThan(0, $id, 'No account with this address.');

		return wire('users')->get('id=' . $id . ', include=all');
	}

	/**
	 * @return string[]
	 */
	private function sortedRoleNames(User $user): array {
		$names = $user->roles->explode('name');
		sort($names);

		return $names;
	}

	private function newUser(string $suffix, string $role, ?string $email = null): User {
		$users = wire('users');
		$name = self::PREFIX . $suffix . '-' . bin2hex(random_bytes(3));
		$user = wire('pages')->newPage(['template' => $users->getTemplate(), 'pageClass' => $users->getPageClass()]);
		$user->of(false);
		$user->parent = $users->getParent();
		$user->name = $name;
		$user->pass = self::PASSWORD;
		$user->email = $email ?? $name . '@example.com';
		$this->assertTrue((bool) wire('roles')->get($role)->id, 'Role ' . $role . ' not found.');
		$user->addRole($role);
		$users->save($user);

		return $users->get('id=' . $user->id);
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

	private function catchWireException(callable $call): ?WireException {
		try {
			$call();
		} catch (WireException $e) {
			return $e;
		}

		return null;
	}

	private function assertApiError(int $status, string $errorcode, ?AppApiException $error): void {
		$this->assertNotNull($error, 'Expected an AppApi error ' . $status . ' ' . $errorcode . ', got none.');
		$this->assertSame(
			[$status, $errorcode],
			[$error->getCode(), $error->getAdditionals()['errorcode'] ?? null],
			get_class($error) . ': ' . $error->getMessage()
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
