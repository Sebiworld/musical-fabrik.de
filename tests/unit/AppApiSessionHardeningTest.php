<?php

declare(strict_types=1);
namespace Tests\Unit;

use FastRoute\Dispatcher;
use Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProcessWire\AppApi;
use ProcessWire\AppApiException;
use ProcessWire\Application;
use ProcessWire\Auth;
use ProcessWire\DefaultRoutes;
use ProcessWire\HookEvent;
use ProcessWire\Page;
use ProcessWire\Password;
use ProcessWire\Router;
use ProcessWire\User;

use function ProcessWire\wire;

/**
 * Session hardening of AppApi (double JWT):
 * - Accounts that may not log in (unpublished, or a role listed in
 *   $config->loginDisabledRoles) cannot use their access or refresh tokens
 *   any more. Locked accounts can, as in ProcessWire.
 * - Logout with an expired access token still revokes its refresh token,
 *   also through the DELETE auth route.
 * - Auth::revokeAllTokens() invalidates every refresh and access token of a user.
 * - A login of an account that may not log in gets one throwaway password
 *   hash comparison like an unknown account and counts for the throttle
 *   under its account name like an active account (also by email).
 * - Grace period ("refresh_token_grace_period"): a retry with the directly
 *   replaced refresh token is accepted within the period, without renewing
 *   anything; never after the period, a logout, revokeAllTokens() or for a
 *   deactivated account.
 * - Settings "reject_query_credentials" and "throttle_error": off keeps the
 *   previous behavior, on rejects credentials from the query and answers a
 *   throttled login with 429 "too_many_requests".
 *
 * The test creates its own users and tokens in the test database and removes
 * them again. Settings are only changed on the module instance of this process.
 */
final class AppApiSessionHardeningTest extends TestCase {
	private const USER_PREFIX = 'test-fixture-session-';

	/** Existing role of the test database that the tests list in $config->loginDisabledRoles. */
	private const DISABLED_ROLE = 'redakteur';

	private const GRACE_PERIOD = 30;

	private Application $application;

	private string $password;

	/** @var string[] */
	private array $hookIds = [];

	private array $savedServer = [];

	private array $savedGet = [];

	private array $savedPost = [];

	private array $savedRequest = [];

	private array $savedSettings = [];

	private int $authenticateCalls = 0;

	/** @var array<int, array{string, string}> */
	private array $loginFailures = [];

	private mixed $savedLoginDisabledRoles = null;

	private int $graceTimeOffset = 0;

	public static function setUpBeforeClass(): void {
		$path = wire('config')->paths->AppApi;
		require_once $path . 'classes/Auth.php';
		require_once $path . 'classes/Router.php';
		require_once $path . 'classes/DefaultRoutes.php';
		self::removeFixtures();
	}

	public static function tearDownAfterClass(): void {
		self::removeFixtures();
	}

	protected function setUp(): void {
		$application = wire('modules')->get('AppApi')->getApplication(self::applicationId());
		if (!$application instanceof Application || $application->getAuthtype() !== Application::authtypeDoubleJWT) {
			$this->fail('Application ' . self::applicationId() . ' does not use double JWT authentication.');
		}
		$this->application = $application;
		$this->password = bin2hex(random_bytes(12));

		$this->savedServer = $_SERVER;
		$this->savedGet = $_GET;
		$this->savedPost = $_POST;
		$this->savedRequest = $_REQUEST;
		$appApi = wire('modules')->get('AppApi');
		foreach (['reject_query_credentials', 'throttle_error', 'refresh_token_grace_period'] as $setting) {
			$this->savedSettings[$setting] = $appApi->get($setting);
			$appApi->set($setting, 0);
		}
		$this->savedLoginDisabledRoles = wire('config')->loginDisabledRoles;
		CountingPassword::$comparisons = 0;

		// Never send mails, never write login failures or access lines to the shared logs.
		$this->hookIds[] = wire()->addHookBefore('WireMail::send', function (HookEvent $event): void {
			$event->replace = true;
			$event->return = 0;
		});
		$this->hookIds[] = wire()->addHookBefore('Session::loginFailure', function (HookEvent $event): void {
			$this->loginFailures[] = [(string) $event->arguments(0), (string) $event->arguments(1)];
			$event->replace = true;
		});
		$this->hookIds[] = wire()->addHookBefore('Session::loginSuccess', function (HookEvent $event): void {
			$event->replace = true;
		});
		$this->hookIds[] = wire()->addHookBefore('WireLog::save', function (HookEvent $event): void {
			if ($event->arguments(0) === AppApi::logAccess) {
				$event->replace = true;
				$event->return = true;
			}
		});

		// Counters for the two password checks of a login: the real one
		// (Session::authenticate) and the hash comparison against a throwaway
		// password for logins that cannot succeed (counted in the password itself).
		$this->hookIds[] = wire()->addHookBefore('Session::authenticate', function (HookEvent $event): void {
			$this->authenticateCalls++;
		});
		$this->hookIds[] = wire()->addHookAfter('Auth::getComparisonPassword', function (HookEvent $event): void {
			$event->return = wire()->wire(new CountingPassword());
		});
		// Clock of the grace period, moved forward by the tests instead of waiting.
		$this->hookIds[] = wire()->addHookAfter('Auth::getGraceTime', function (HookEvent $event): void {
			$event->return = $event->return + $this->graceTimeOffset;
		});
	}

	protected function tearDown(): void {
		foreach ($this->hookIds as $hookId) {
			wire()->removeHook($hookId);
		}
		$this->hookIds = [];

		$_SERVER = $this->savedServer;
		$_GET = $this->savedGet;
		$_POST = $this->savedPost;
		$_REQUEST = $this->savedRequest;
		$appApi = wire('modules')->get('AppApi');
		foreach ($this->savedSettings as $setting => $value) {
			$appApi->set($setting, $value);
		}
		wire('config')->loginDisabledRoles = $this->savedLoginDisabledRoles;

		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		self::removeFixtures();
	}

	/**
	 * Removes the test users (also locked ones), their tokens and the login throttle rows of the test names.
	 */
	private static function removeFixtures(): void {
		$database = wire('database');
		$users = wire('users');
		foreach ($users->find('name^=' . self::USER_PREFIX . ', include=all') as $user) {
			$tokenIds = $database->query('SELECT `id` FROM `' . AppApi::tableApptokens . '` WHERE `user_id`=' . (int) $user->id)->fetchAll(\PDO::FETCH_COLUMN);
			foreach ($tokenIds as $tokenId) {
				wire('cache')->deleteFor(Auth::graceCacheNamespace, 'token-' . (int) $tokenId);
			}
			$database->exec('DELETE FROM `' . AppApi::tableApptokens . '` WHERE `user_id`=' . (int) $user->id);
			$user->of(false);
			$user->removeStatus(Page::statusLocked);
			$users->save($user);
			$users->delete($user);
		}
		$database->exec("DELETE FROM `session_login_throttle` WHERE `name` LIKE 'test-fixture-session-%'");
		wire('pages')->uncacheAll();
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function inactiveStatuses(): array {
		return [
			'unpublished' => ['unpublished'],
			'login disabled by role' => ['login-disabled'],
		];
	}

	public function testLockedAccountCanStillUseItsTokensAndLogIn(): void {
		$user = $this->newUser('locked');
		$tokens = $this->tokensFor($user);
		$user->of(false);
		$user->addStatus(Page::statusLocked);
		wire('users')->save($user);
		wire('pages')->uncacheAll();

		$this->useBearer($tokens['access_token']);
		$this->newAuth()->handleAuthentication();
		$this->assertSame($user->id, wire('user')->id);

		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		$result = $this->newAuth()->doLogin((object) ['username' => $user->name, 'password' => $this->password]);
		$this->assertArrayHasKey('refresh_token', $result);
	}

	public function testActiveAccountCanUseItsTokens(): void {
		$user = $this->newUser('active');
		$tokens = $this->tokensFor($user);

		$this->useBearer($tokens['access_token']);
		$this->newAuth()->handleAuthentication();
		$this->assertSame($user->id, wire('user')->id);

		$this->useBearer($tokens['refresh_token']);
		$renewed = $this->newAuth()->getAccessToken();
		$this->assertArrayHasKey('access_token', $renewed);
	}

	#[DataProvider('inactiveStatuses')]
	public function testInactiveAccountCannotUseItsAccessToken(string $status): void {
		$user = $this->newUser('access');
		$tokens = $this->tokensFor($user);
		$this->deactivate($user, $status);

		$this->useBearer($tokens['access_token']);
		$error = $this->catchApiException(fn () => $this->newAuth()->handleAuthentication());

		$this->assertApiError(400, 'access_token_invalid', $error);
		$this->assertTrue(wire('user')->isGuest());
	}

	#[DataProvider('inactiveStatuses')]
	public function testInactiveAccountCannotRenewItsAccessToken(string $status): void {
		$user = $this->newUser('refresh');
		$tokens = $this->tokensFor($user);
		$this->deactivate($user, $status);

		$this->useBearer($tokens['refresh_token']);
		$error = $this->catchApiException(fn () => $this->newAuth()->getAccessToken());

		$this->assertApiError(400, 'invalid_token', $error);
	}

	public function testLogoutWithExpiredAccessTokenRevokesItsRefreshToken(): void {
		$user = $this->newUser('logout');
		$refreshToken = $this->refreshTokenFor($user);
		$this->assertSame(1, $this->countTokens($user));

		$this->useBearer($this->expiredAccessToken($user, $refreshToken, $this->application->getAccesstokenSecret()));
		$result = $this->newAuth()->doLogout();

		$this->assertSame(['success' => true], $result);
		$this->assertSame(0, $this->countTokens($user));
	}

	public function testLogoutWithExpiredAccessTokenOfAnotherSecretRevokesNothing(): void {
		$user = $this->newUser('forged');
		$refreshToken = $this->refreshTokenFor($user);

		$this->useBearer($this->expiredAccessToken($user, $refreshToken, bin2hex(random_bytes(32))));
		$this->newAuth()->doLogout();

		$this->assertSame(1, $this->countTokens($user));
	}

	/**
	 * The DELETE auth route of AppApi, run through Router::handle() with its
	 * own route parameters: an expired access token must not stop the logout.
	 */
	public function testLogoutRouteAcceptsAnExpiredAccessToken(): void {
		$user = $this->newUser('route');
		$refreshToken = $this->refreshTokenFor($user);
		$this->useBearer($this->expiredAccessToken($user, $refreshToken, $this->application->getAccesstokenSecret()));

		$route = null;
		foreach (DefaultRoutes::get()['auth'] as $definition) {
			if ($definition[0] === 'DELETE' && $definition[1] === '') {
				$route = $definition;
			}
		}
		$this->assertNotNull($route, 'AppApi has no DELETE auth route.');

		$auth = Auth::getInstance();
		$savedApplication = $this->getProtected($auth, 'application');
		$savedApikey = $this->getProtected($auth, 'apikey');
		$_SERVER['REQUEST_METHOD'] = 'DELETE';
		$_SERVER['REQUEST_URI'] = '/api/auth/';
		try {
			$this->setProtected($auth, 'application', $this->application);
			$this->setProtected($auth, 'apikey', false);

			$result = (new Router())->handle([Dispatcher::FOUND, [$route[2], $route[3], $route[4] ?? []], []]);
		} finally {
			$this->setProtected($auth, 'application', $savedApplication);
			$this->setProtected($auth, 'apikey', $savedApikey);
		}

		$this->assertSame(['success' => true], (array) $result);
		$this->assertSame(0, $this->countTokens($user));
	}

	public function testRevokeAllTokensInvalidatesRefreshAndAccessTokens(): void {
		$user = $this->newUser('revoke');
		$other = $this->newUser('other');
		$tokens = $this->tokensFor($user);
		$this->refreshTokenFor($user);
		$this->refreshTokenFor($other);
		$this->assertSame(2, $this->countTokens($user));

		$this->assertSame(2, Auth::revokeAllTokens($user));

		$this->assertSame(0, $this->countTokens($user));
		$this->assertSame(1, $this->countTokens($other), 'Tokens of other users must stay.');

		$this->useBearer($tokens['refresh_token']);
		$this->assertApiError(400, 'invalid_token', $this->catchApiException(fn () => $this->newAuth()->getAccessToken()));

		$this->useBearer($tokens['access_token']);
		$this->assertApiError(400, 'access_token_invalid', $this->catchApiException(fn () => $this->newAuth()->handleAuthentication()));
		$this->assertTrue(wire('user')->isGuest());
	}

	public function testRevokeAllTokensAcceptsAUserId(): void {
		$user = $this->newUser('revoke-id');
		$this->refreshTokenFor($user);

		$this->assertSame(1, Auth::revokeAllTokens($user->id));
		$this->assertSame(0, $this->countTokens($user));
		$this->assertSame(0, Auth::revokeAllTokens($user->id));
	}

	public function testUnknownAccountGetsTheThrowawayHashComparison(): void {
		$error = $this->login((object) ['username' => self::USER_PREFIX . 'unknown-' . bin2hex(random_bytes(4)), 'password' => $this->password]);

		$this->assertApiError(401, 'login_not_successful', $error);
		$this->assertSame([1, 0], [CountingPassword::$comparisons, $this->authenticateCalls]);
		$this->assertSame([], $this->loginFailures);
	}

	public function testWrongPasswordOfActiveAccountGetsTheRealHashComparison(): void {
		$user = $this->newUser('wrong');

		$error = $this->login((object) ['username' => $user->name, 'password' => $this->password . 'x']);

		$this->assertApiError(401, 'login_not_successful', $error);
		$this->assertSame([0, 1], [CountingPassword::$comparisons, $this->authenticateCalls]);
		$this->assertSame([[$user->name, 'Invalid password']], $this->loginFailures);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function inactiveLogins(): array {
		return [
			'unpublished, by name' => ['unpublished', 'username'],
			'unpublished, by email' => ['unpublished', 'email'],
			'login disabled by role, by name' => ['login-disabled', 'username'],
			'login disabled by role, by email' => ['login-disabled', 'email'],
		];
	}

	#[DataProvider('inactiveLogins')]
	public function testInactiveAccountGetsTheThrowawayHashComparison(string $status, string $loginField): void {
		$user = $this->newUser('login');
		$this->deactivate($user, $status);

		$error = $this->login((object) [$loginField => $loginField === 'email' ? $user->email : $user->name, 'password' => $this->password]);

		$this->assertApiError(401, 'login_not_successful', $error);
		$this->assertSame([1, 0], [CountingPassword::$comparisons, $this->authenticateCalls]);
		$this->assertSame([[$user->name, 'Login not allowed']], $this->loginFailures);
		$this->assertSame(0, $this->countTokens($user));
	}

	public function testActiveAccountLogsInByEmail(): void {
		$user = $this->newUser('email');

		$result = $this->newAuth()->doLogin((object) ['email' => $user->email, 'password' => $this->password]);

		$this->assertArrayHasKey('refresh_token', $result);
	}

	/**
	 * @return array<string, array{?string, string}>
	 */
	public static function throttleKeys(): array {
		return [
			'active, by name' => [null, 'username'],
			'active, by email' => [null, 'email'],
			'unpublished, by name' => ['unpublished', 'username'],
			'unpublished, by email' => ['unpublished', 'email'],
			'login disabled by role, by name' => ['login-disabled', 'username'],
			'login disabled by role, by email' => ['login-disabled', 'email'],
		];
	}

	/**
	 * A failed login counts for the throttle under the account name, whether the account is active or not and
	 * whether it was found by name or by email. Otherwise throttling by one and probing by the other would tell
	 * active from inactive accounts.
	 */
	#[DataProvider('throttleKeys')]
	public function testFailedLoginCountsUnderTheAccountName(?string $status, string $loginField): void {
		$user = $this->newUser('key');
		if ($status !== null) {
			$this->deactivate($user, $status);
		}

		$error = $this->login((object) [$loginField => $loginField === 'email' ? $user->email : $user->name, 'password' => $this->password . 'x']);

		$this->assertApiError(401, 'login_not_successful', $error);
		$this->assertSame(1, $this->throttleAttempts($user->name), 'Attempts under the account name');
		$this->assertSame(0, $this->throttleAttempts($user->email), 'Attempts under the email address');
	}

	public function testQueryCredentialsAreAcceptedByDefault(): void {
		$user = $this->newUser('query-off');
		$_GET = ['username' => $user->name, 'password' => $this->password];
		$_POST = [];

		$result = $this->newAuth()->doLogin((object) $_GET);

		$this->assertArrayHasKey('refresh_token', $result);
		$this->assertSame(1, $this->countTokens($user));
	}

	public function testQueryCredentialsAreRejectedWhenSwitchedOn(): void {
		wire('modules')->get('AppApi')->set('reject_query_credentials', 1);
		$user = $this->newUser('query-on');
		$_GET = ['username' => $user->name, 'password' => $this->password];
		$_POST = [];

		$error = $this->login((object) $_GET);

		$this->assertApiError(401, 'login_not_successful', $error);
		$this->assertSame(0, $this->authenticateCalls);
		$this->assertSame(0, $this->countTokens($user));
	}

	public function testQueryPasswordIsRejectedWhenSwitchedOnEvenWithNameInBody(): void {
		wire('modules')->get('AppApi')->set('reject_query_credentials', 1);
		$user = $this->newUser('query-mixed');
		$_GET = ['password' => $this->password];
		$_POST = ['username' => $user->name];

		$error = $this->login((object) ['username' => $user->name, 'password' => $this->password]);

		$this->assertApiError(401, 'login_not_successful', $error);
		$this->assertSame(0, $this->countTokens($user));
	}

	public function testBodyCredentialsWorkWhenQueryCredentialsAreRejected(): void {
		wire('modules')->get('AppApi')->set('reject_query_credentials', 1);
		$user = $this->newUser('body');
		$_GET = [];
		$_POST = ['username' => $user->name, 'password' => $this->password];

		$result = $this->newAuth()->doLogin((object) $_POST);

		$this->assertArrayHasKey('refresh_token', $result);
	}

	public function testBasicHeaderWorksWhenQueryCredentialsAreRejected(): void {
		wire('modules')->get('AppApi')->set('reject_query_credentials', 1);
		$user = $this->newUser('basic');
		$_GET = [];
		$_POST = [];
		$_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode($user->name . ':' . $this->password);

		$result = $this->newAuth()->doLogin((object) []);

		$this->assertArrayHasKey('refresh_token', $result);
	}

	/**
	 * @return array<string, array{bool, bool, int, string}>
	 */
	public static function throttleCases(): array {
		return [
			'unknown account, setting off' => [false, false, 401, 'login_not_successful'],
			'unknown account, setting on' => [false, true, 429, 'too_many_requests'],
			'existing account, setting off' => [true, false, 401, 'login_not_successful'],
			'existing account, setting on' => [true, true, 429, 'too_many_requests'],
		];
	}

	#[DataProvider('throttleCases')]
	public function testThrottledLogin(bool $existing, bool $throttleError, int $status, string $errorcode): void {
		wire('modules')->get('AppApi')->set('throttle_error', $throttleError ? 1 : 0);
		$name = $existing ? $this->newUser('throttle')->name : self::USER_PREFIX . 'throttle-' . bin2hex(random_bytes(4));
		$this->throttle($name);

		$error = $this->login((object) ['username' => $name, 'password' => $this->password]);

		$this->assertApiError($status, $errorcode, $error);
		$this->assertSame(0, $this->authenticateCalls);
	}

	public function testUpgradeFrom15SwitchesTheNewSettingsOff(): void {
		$this->assertSame('1.6.0', AppApi::getModuleInfo()['version']);

		$config = AppApi::getUpgradedConfig(['endpoint' => 'api'], '1.5.2');
		$this->assertSame(['endpoint' => 'api', 'reject_query_credentials' => 0, 'throttle_error' => 0, 'refresh_token_grace_period' => 0], $config);

		$kept = AppApi::getUpgradedConfig(['reject_query_credentials' => 1], '1.5.2');
		$this->assertSame(1, $kept['reject_query_credentials']);

		$this->assertSame(['endpoint' => 'api'], AppApi::getUpgradedConfig(['endpoint' => 'api'], '1.6.0'));
	}

	public function testReplacedRefreshTokenIsRejectedWithoutGracePeriod(): void {
		[, $replaced] = $this->renewedSession($this->newUser('grace-off'));

		$this->useBearer($replaced);
		$this->assertApiError(400, 'refresh_token_expired', $this->catchApiException(fn () => $this->newAuth()->getAccessToken()));
	}

	public function testReplacedRefreshTokenIsAcceptedWithinGracePeriod(): void {
		$this->enableGracePeriod();
		$user = $this->newUser('grace-on');
		[$current, $replaced] = $this->renewedSession($user);
		$expiration = $this->storedExpiration($current);

		for ($retry = 1; $retry <= 2; $retry++) {
			$this->useBearer($replaced);
			$result = $this->newAuth()->getAccessToken();

			$this->assertSame($current, $result['refresh_token'], 'The current refresh token, no new one');
			$this->assertSame($expiration, $this->storedExpiration($current), 'A retry renews nothing');

			$this->useBearer($result['access_token']);
			$this->newAuth()->handleAuthentication();
			$this->assertSame($user->id, wire('user')->id);
			wire('users')->setCurrentUser(wire('users')->getGuestUser());
		}

		$this->graceTimeOffset = self::GRACE_PERIOD - 1;
		$this->useBearer($replaced);
		$this->assertSame($current, $this->newAuth()->getAccessToken()['refresh_token']);
	}

	public function testReplacedRefreshTokenIsRejectedAfterGracePeriod(): void {
		$this->enableGracePeriod();
		[, $replaced] = $this->renewedSession($this->newUser('grace-over'));

		$this->graceTimeOffset = self::GRACE_PERIOD + 1;
		$this->useBearer($replaced);
		$this->assertApiError(400, 'refresh_token_expired', $this->catchApiException(fn () => $this->newAuth()->getAccessToken()));
	}

	public function testOnlyTheDirectlyReplacedRefreshTokenIsAccepted(): void {
		$this->enableGracePeriod();
		$user = $this->newUser('grace-chain');
		[$second, $first] = $this->renewedSession($user);

		// Renew again with a refresh token of another expiration time than the next renewal gives:
		$secondAgain = $this->withStoredExpiration($second, time() + 2000);
		$this->useBearer($secondAgain);
		$third = $this->newAuth()->getAccessToken()['refresh_token'];

		$this->useBearer($first);
		$this->assertApiError(400, 'refresh_token_expired', $this->catchApiException(fn () => $this->newAuth()->getAccessToken()));

		$this->useBearer($secondAgain);
		$this->assertSame($third, $this->newAuth()->getAccessToken()['refresh_token']);
	}

	/**
	 * An entry left from an earlier grace period is never used: not while the grace period is off,
	 * and not after renewals without a grace period, when it is switched on again.
	 */
	public function testEntryFromAnEarlierGracePeriodIsNotUsed(): void {
		$this->enableGracePeriod();
		[$current, $replaced] = $this->renewedSession($this->newUser('grace-stale'));

		wire('modules')->get('AppApi')->set('refresh_token_grace_period', 0);
		$this->useBearer($replaced);
		$this->assertApiError(400, 'refresh_token_expired', $this->catchApiException(fn () => $this->newAuth()->getAccessToken()));

		$this->useBearer($this->withStoredExpiration($current, time() + 2000));
		$later = $this->newAuth()->getAccessToken()['refresh_token'];
		// A renewal a few seconds later than the first one ends with a later expiration time:
		$this->withStoredExpiration($later, time() + $this->application->getExpiresIn() + 5);

		$this->enableGracePeriod();
		$this->useBearer($replaced);
		$this->assertApiError(400, 'refresh_token_expired', $this->catchApiException(fn () => $this->newAuth()->getAccessToken()));
	}

	public function testGracePeriodEndsWithLogout(): void {
		$this->enableGracePeriod();
		$user = $this->newUser('grace-logout');
		[, $replaced] = $this->renewedSession($user);

		$this->useBearer($replaced);
		$tokens = $this->newAuth()->getAccessToken();
		$this->useBearer($tokens['access_token']);
		$this->newAuth()->doLogout();
		$this->assertSame(0, $this->countTokens($user));

		$this->useBearer($replaced);
		$this->assertApiError(400, 'invalid_token', $this->catchApiException(fn () => $this->newAuth()->getAccessToken()));
	}

	public function testGracePeriodEndsWithRevokeAllTokens(): void {
		$this->enableGracePeriod();
		$user = $this->newUser('grace-revoke');
		[, $replaced] = $this->renewedSession($user);

		Auth::revokeAllTokens($user);

		$this->useBearer($replaced);
		$this->assertApiError(400, 'invalid_token', $this->catchApiException(fn () => $this->newAuth()->getAccessToken()));
	}

	#[DataProvider('inactiveStatuses')]
	public function testGracePeriodEndsForInactiveAccount(string $status): void {
		$this->enableGracePeriod();
		$user = $this->newUser('grace-inactive');
		[, $replaced] = $this->renewedSession($user);

		$this->deactivate($user, $status);

		$this->useBearer($replaced);
		$this->assertApiError(400, 'invalid_token', $this->catchApiException(fn () => $this->newAuth()->getAccessToken()));
	}

	private function enableGracePeriod(): void {
		wire('modules')->get('AppApi')->set('refresh_token_grace_period', self::GRACE_PERIOD);
	}

	/**
	 * A session whose refresh token was renewed once: returns [current refresh token, replaced refresh token].
	 * The replaced token gets another expiration time than the renewal gives, as after a renewal a while later.
	 *
	 * @return array{string, string}
	 */
	private function renewedSession(User $user): array {
		$replaced = $this->withStoredExpiration($this->refreshTokenFor($user), time() + 1000);

		$this->useBearer($replaced);
		$current = $this->newAuth()->getAccessToken()['refresh_token'];
		$this->assertNotSame($replaced, $current);

		return [$current, $replaced];
	}

	/**
	 * Sets the stored expiration time of a refresh token and returns the refresh token that matches it.
	 */
	private function withStoredExpiration(string $refreshJwt, int $expiration): string {
		$token = $this->application->getApptoken($this->decodeRefresh($refreshJwt)->jti);
		$token->setExpirationTime($expiration);
		$this->assertTrue($token->save());

		return $token->getJWT($this->application->getTokenSecret());
	}

	private function storedExpiration(string $refreshJwt): ?int {
		return $this->application->getApptoken($this->decodeRefresh($refreshJwt)->jti)->getExpirationTime();
	}

	private function decodeRefresh(string $refreshJwt): object {
		return JWT::decode($refreshJwt, new \Firebase\JWT\Key($this->application->getTokenSecret(), 'HS256'));
	}

	private function newUser(string $suffix): User {
		$users = wire('users');
		$name = self::USER_PREFIX . $suffix . '-' . bin2hex(random_bytes(4));
		$user = $users->add($name);
		$user->of(false);
		$user->pass = $this->password;
		$user->email = $name . '@example.com';
		$users->save($user);

		return $users->get('id=' . $user->id);
	}

	/**
	 * Makes the account one that may not log in: unpublished, or with a role listed in $config->loginDisabledRoles.
	 */
	private function deactivate(User $user, string $how): void {
		$user->of(false);
		if ($how === 'unpublished') {
			$user->addStatus(Page::statusUnpublished);
		} else {
			$this->assertTrue((bool) wire('roles')->get(self::DISABLED_ROLE)->id, 'Role ' . self::DISABLED_ROLE . ' not found.');
			wire('config')->loginDisabledRoles = [self::DISABLED_ROLE];
			$user->addRole(self::DISABLED_ROLE);
		}
		wire('users')->save($user);
		wire('pages')->uncacheAll();

		$this->assertFalse(wire('session')->allowLogin($user->name, wire('users')->get('id=' . $user->id)));
	}

	/**
	 * Attempts counted by SessionLoginThrottle for a name, keyed as Auth and Session::login() key it.
	 */
	private function throttleAttempts(string $name): int {
		$sanitizer = wire('sanitizer');
		$key = $sanitizer->pageName($sanitizer->pageNameUTF8($name), \ProcessWire\Sanitizer::toAscii);
		$query = wire('database')->prepare('SELECT `attempts` FROM `session_login_throttle` WHERE `name`=:name');
		$query->execute([':name' => $key]);

		return (int) $query->fetchColumn();
	}

	private function newAuth(): Auth {
		$auth = new Auth();
		$this->setProtected($auth, 'application', $this->application);

		return $auth;
	}

	/**
	 * Refresh token as AppApi creates it after a login.
	 */
	private function refreshTokenFor(User $user): string {
		$users = wire('users');
		$previous = wire('user');
		$users->setCurrentUser($user);
		try {
			return $this->newAuth()->createRefreshToken();
		} finally {
			$users->setCurrentUser($previous);
		}
	}

	/**
	 * @return array{access_token: string, refresh_token: string}
	 */
	private function tokensFor(User $user): array {
		$this->useBearer($this->refreshTokenFor($user));
		$tokens = $this->newAuth()->getAccessToken();
		wire('users')->setCurrentUser(wire('users')->getGuestUser());

		return $tokens;
	}

	private function expiredAccessToken(User $user, string $refreshJwt, string $secret): string {
		$refresh = JWT::decode($refreshJwt, new \Firebase\JWT\Key($this->application->getTokenSecret(), 'HS256'));
		$now = time();

		return JWT::encode([
			'iss' => wire('config')->httpHost,
			'aud' => $this->application->getID(),
			'sub' => $user->id,
			'iat' => $refresh->iat,
			'nbf' => $refresh->iat,
			'exp' => $now - 60,
			'jti' => bin2hex(random_bytes(8)),
			'rtkn' => $refresh->jti,
		], $secret, 'HS256');
	}

	private function useBearer(string $jwt): void {
		unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['AUTHORIZATION']);
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $jwt;
	}

	private function login(object $data): ?AppApiException {
		return $this->catchApiException(fn () => $this->newAuth()->doLogin($data));
	}

	private function throttle(string $name): void {
		$name = wire('sanitizer')->pageName($name, \ProcessWire\Sanitizer::toAscii);
		$query = wire('database')->prepare('REPLACE INTO `session_login_throttle` (`name`, `attempts`, `last_attempt`) VALUES (:name, 10, :time)');
		$query->execute([':name' => $name, ':time' => time()]);
	}

	private function countTokens(User $user): int {
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . AppApi::tableApptokens . '` WHERE `user_id`=:user_id');
		$query->execute([':user_id' => $user->id]);

		return (int) $query->fetchColumn();
	}

	private function catchApiException(callable $call): ?AppApiException {
		try {
			$call();
		} catch (AppApiException $e) {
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

/**
 * Throwaway password that counts its hash comparisons.
 */
final class CountingPassword extends Password {
	public static int $comparisons = 0;

	public function matches($pass) {
		self::$comparisons++;

		return parent::matches($pass);
	}
}
