<?php

declare(strict_types=1);
namespace Tests\Api;

use ProcessWire\AccountApi;
use ProcessWire\MfAuth;
use ProcessWire\User;
use Tests\Support\ApiTestCase;

use function ProcessWire\wire;

/**
 * Self-registration routes under account/, as a guest, against the test server.
 *
 * The test switches the MfAuth setting "activate_registration" in the test database per test and restores it
 * afterwards. It runs only while $config->mfAuthDisableAccountMails is true (site/config-dev.php, read by this process
 * and the test server alike), so the server sends no mail. Registrations, users (addresses at example.com) and
 * request counters of the test are removed again.
 *
 * The test server sees 127.0.0.1 as REMOTE_ADDR, which counts as a proxy on the same host, so X-Forwarded-For
 * selects the client per request.
 */
final class AccountRegistrationRoutesTest extends ApiTestCase {
	private const PREFIX = 'test-fixture-account-routes-';

	private const PASSWORD = 'correct-horse-battery';

	private const ADMIN_ROLE = 'redakteur';

	private ?array $savedConfig = null;

	private string $client = '';

	protected function setUp(): void {
		parent::setUp();
		if (wire('config')->mfAuthDisableAccountMails !== true) {
			self::fail('Set $config->mfAuthDisableAccountMails = true for the test server, so it sends no account mails.');
		}
		require_once wire('config')->paths->site . 'api/AccountApi.class.php';
		$this->savedConfig = wire('modules')->getConfig('MfAuth');
		$this->client = '203.0.113.' . random_int(1, 254);
		self::removeFixtures();
	}

	protected function tearDown(): void {
		if ($this->savedConfig !== null) {
			wire('modules')->saveConfig('MfAuth', $this->savedConfig);
		}
		self::removeFixtures();
		parent::tearDown();
	}

	private static function removeFixtures(): void {
		$database = wire('database');
		$users = wire('users');
		$emailTable = wire('fields')->get('email')->getTable();
		$query = $database->prepare('SELECT `pages_id` FROM `' . $emailTable . '` WHERE `data` LIKE :pattern');
		$query->execute([':pattern' => self::PREFIX . '%@example.com']);
		$ids = array_unique(array_merge($users->findIDs('name^=' . self::PREFIX . ', include=all'), array_map('intval', $query->fetchAll(\PDO::FETCH_COLUMN))));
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
		wire('cache')->delete(AccountApi::THROTTLE_PREFIX . '*');
		wire('cache')->delete(AccountApi::ADDRESS_PREFIX . '*');
		wire('pages')->uncacheAll();
	}

	public function testSwitchedOffRegistrationRoutesAnswerLikeAnUnknownRoute(): void {
		$this->switchRegistration(false);
		$unknown = $this->post('account/registration-' . bin2hex(random_bytes(4)), ['token' => 'x']);
		self::assertSame(404, $unknown['status'], $unknown['raw']);
		self::assertSame('Route not found', $unknown['json']['error'] ?? null);

		$requests = [
			'registration' => $this->post('account/registration', $this->registration($this->address('off'))),
			'resend' => $this->post('account/registration/resend', ['email' => $this->address('off')]),
			'confirm, unknown token' => $this->post('account/registration/confirm', ['token' => self::randomToken(), 'password' => self::PASSWORD]),
			'confirm, unknown token, short password' => $this->post('account/registration/confirm', ['token' => self::randomToken(), 'password' => 'short']),
			'confirm, no token' => $this->post('account/registration/confirm', []),
		];
		foreach ($requests as $label => $response) {
			self::assertIndistinguishable($unknown, $response, $label);
		}
		self::assertSame(0, $this->countRegistrations(self::PREFIX . '%'));
	}

	public function testConfigurationReportsTheSetting(): void {
		$this->switchRegistration(false);
		self::assertFalse($this->apiRequest('GET', 'configuration')['json']['activate_registration']);

		$this->switchRegistration(true);
		self::assertTrue($this->apiRequest('GET', 'configuration')['json']['activate_registration']);
	}

	public function testOpenRegistrationCanBeConfirmedWhileSwitchedOff(): void {
		$this->switchRegistration(false);
		$email = $this->address('confirm-off');
		$token = $this->openRegistration($email);

		$short = $this->post('account/registration/confirm', ['token' => $token, 'password' => 'short']);
		self::assertSame(400, $short['status'], $short['raw']);
		self::assertSame(['password' => 'password_too_short'], $short['json']['fields'] ?? null);

		$response = $this->post('account/registration/confirm', ['token' => $token, 'password' => self::PASSWORD]);

		self::assertSame(200, $response['status'], $response['raw']);
		self::assertSame(['refresh_token', 'username'], array_keys($response['json']));
		$user = $this->userByEmail($email);
		self::assertSame($user->name, $response['json']['username']);
		$roles = $user->roles->explode('name');
		sort($roles);
		self::assertSame(['app-user', 'guest'], $roles);

		$again = $this->post('account/registration/confirm', ['token' => $token, 'password' => self::PASSWORD]);
		self::assertSame(404, $again['status'], $again['raw']);
		self::assertSame('Route not found', $again['json']['error'] ?? null);
	}

	public function testNewExistingAndAdminAddressesAreAnsweredAlike(): void {
		$this->switchRegistration(true);
		$account = $this->newUser('account', 'app-user');
		$admin = $this->newUser('admin', self::ADMIN_ROLE);
		$new = $this->address('new');

		$responses = [
			'new' => $this->post('account/registration', $this->registration($new), '203.0.113.201'),
			'existing' => $this->post('account/registration', $this->registration(strtoupper($account->email)), '203.0.113.202'),
			'admin' => $this->post('account/registration', $this->registration($admin->email), '203.0.113.203'),
		];

		self::assertSame(202, $responses['new']['status'], $responses['new']['raw']);
		self::assertSame('{"success":true}', $responses['new']['raw']);
		self::assertIndistinguishable($responses['new'], $responses['existing'], 'existing account');
		self::assertIndistinguishable($responses['new'], $responses['admin'], 'admin account');
		self::assertSame(1, $this->countRegistrations($new));
		self::assertSame(0, $this->countRegistrations($account->email));
		self::assertSame(0, $this->countRegistrations($admin->email));
	}

	public function testInvalidRegistrationNamesTheFields(): void {
		$this->switchRegistration(true);

		$response = $this->post('account/registration', ['email' => 'no-address', 'password' => 'short']);

		self::assertSame(400, $response['status'], $response['raw']);
		self::assertSame('invalid_parameters', $response['json']['errorcode'] ?? null);
		self::assertSame([
			'first_name' => 'required',
			'last_name' => 'required',
			'email' => 'invalid_email',
			'privacy_accepted' => 'privacy_not_accepted',
		], $response['json']['fields'] ?? null);
	}

	public function testPasswordSentWithTheRegistrationIsIgnored(): void {
		$this->switchRegistration(true);
		$email = $this->address('ignored');

		$response = $this->post('account/registration', ['password' => 'short'] + $this->registration($email));

		self::assertSame(202, $response['status'], $response['raw']);
		self::assertSame('{"success":true}', $response['raw']);
		self::assertSame(1, $this->countRegistrations($email));
	}

	public function testConfirmationNeedsAPasswordAndKeepsTheTokenWithoutOne(): void {
		$this->switchRegistration(true);
		$email = $this->address('password');
		$token = $this->openRegistration($email);

		$cases = [
			'required' => ['token' => $token],
			'password_too_short' => ['token' => $token, 'password' => '123456789'],
		];
		foreach ($cases as $code => $body) {
			$response = $this->post('account/registration/confirm', $body);
			self::assertSame(400, $response['status'], $code . ': ' . $response['raw']);
			self::assertSame('invalid_parameters', $response['json']['errorcode'] ?? null, $code);
			self::assertSame(['password' => $code], $response['json']['fields'] ?? null, $code);
		}
		self::assertSame(1, $this->countRegistrations($email), 'The registration stays open.');

		$response = $this->post('account/registration/confirm', ['token' => $token, 'password' => self::PASSWORD]);
		self::assertSame(200, $response['status'], $response['raw']);
		self::assertTrue($this->userByEmail($email)->pass->matches(self::PASSWORD));
	}

	public function testResendIsAnsweredAlike(): void {
		$this->switchRegistration(true);
		$open = $this->address('resend-open');
		$this->openRegistration($open);
		$account = $this->newUser('resend-account', 'app-user');

		$responses = [
			'open' => $this->post('account/registration/resend', ['email' => $open]),
			'account' => $this->post('account/registration/resend', ['email' => $account->email]),
			'unknown' => $this->post('account/registration/resend', ['email' => $this->address('resend-unknown')]),
			'invalid' => $this->post('account/registration/resend', ['email' => 'no-address']),
		];

		self::assertSame(202, $responses['open']['status'], $responses['open']['raw']);
		self::assertSame('{"success":true}', $responses['open']['raw']);
		foreach (['account', 'unknown', 'invalid'] as $label) {
			self::assertIndistinguishable($responses['open'], $responses[$label], $label);
		}
	}

	/**
	 * The client sends the token of its login along with every request, also when that login is dead. The
	 * registration routes skip the authentication, so such a token never turns their answer into a token error.
	 */
	public function testRegistrationRoutesIgnoreADeadLoginToken(): void {
		$this->switchRegistration(true);
		$deadLogin = ['Authorization: Bearer ' . $this->expiredAccessToken($this->newUser('dead-login', 'app-user'))];
		$probe = $this->apiRequest('GET', 'auth', $deadLogin);
		self::assertSame(401, $probe['status'], 'The instrument: routes with authentication reject the token. ' . $probe['raw']);
		self::assertSame('access_token_expired', $probe['json']['errorcode'] ?? null, 'The instrument: the client would renew the login.');

		$email = $this->address('dead-login');
		$responses = [
			'registration' => $this->post('account/registration', $this->registration($email), null, $deadLogin),
			'resend' => $this->post('account/registration/resend', ['email' => $email], null, $deadLogin),
		];
		foreach ($responses as $label => $response) {
			self::assertSame(202, $response['status'], $label . ': ' . $response['raw']);
			self::assertSame('{"success":true}', $response['raw'], $label);
		}

		$token = $this->openRegistration($this->address('dead-login-confirm'));
		$response = $this->post('account/registration/confirm', ['token' => $token, 'password' => self::PASSWORD], null, $deadLogin);
		self::assertSame(200, $response['status'], $response['raw']);
		self::assertSame(0, $this->countRegistrations(self::PREFIX . 'dead-login-confirm%'), 'The registration is confirmed.');
	}

	public function testTokenIsSingleUse(): void {
		$this->switchRegistration(true);
		$token = $this->openRegistration($this->address('once'));

		self::assertSame(200, $this->post('account/registration/confirm', ['token' => $token, 'password' => self::PASSWORD])['status']);

		foreach (['used' => $token, 'unknown' => self::randomToken(), 'missing' => null] as $label => $value) {
			// The token is checked before the password.
			$response = $this->post('account/registration/confirm', $value === null ? [] : ['token' => $value, 'password' => 'short']);
			self::assertSame(400, $response['status'], $label . ': ' . $response['raw']);
			self::assertSame('token_invalid', $response['json']['errorcode'] ?? null, $label);
		}
	}

	public function testParallelConfirmationsCreateOneAccount(): void {
		$this->switchRegistration(true);
		$email = $this->address('parallel');
		$token = $this->openRegistration($email);
		$body = json_encode(['token' => $token, 'password' => self::PASSWORD]);

		$requests = [];
		for ($i = 0; $i < 5; $i++) {
			$requests[] = ['POST', 'account/registration/confirm', ['Content-Type: application/json', 'X-Forwarded-For: 203.0.113.' . (100 + $i)], $body];
		}
		$statuses = array_column($this->apiRequestsInParallel($requests), 'status');
		sort($statuses);

		self::assertSame([200, 400, 400, 400, 400], $statuses);
		self::assertSame(0, $this->countRegistrations($email));
		$this->userByEmail($email);
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . wire('fields')->get('email')->getTable() . '` WHERE `data`=:email');
		$query->execute([':email' => $email]);
		self::assertSame(1, (int) $query->fetchColumn());
	}

	public function testRequestsAreThrottledPerClient(): void {
		$this->switchRegistration(true);

		for ($i = 0; $i < AccountApi::THROTTLE_LIMIT; $i++) {
			self::assertSame(202, $this->post('account/registration/resend', ['email' => $this->address('throttle')])['status']);
		}
		$throttled = $this->post('account/registration/resend', ['email' => $this->address('throttle')]);
		self::assertSame(429, $throttled['status'], $throttled['raw']);
		self::assertSame('too_many_requests', $throttled['json']['errorcode'] ?? null);
		self::assertGreaterThan(0, (int) ($throttled['headers']['retry-after'] ?? 0));

		for ($i = 0; $i < AccountApi::THROTTLE_LIMIT; $i++) {
			self::assertSame(202, $this->post('account/registration', $this->registration($this->address('throttle-' . $i)))['status']);
		}
		$throttled = $this->post('account/registration', $this->registration($this->address('throttle-x')));
		self::assertSame(429, $throttled['status'], $throttled['raw']);
		self::assertSame('too_many_requests', $throttled['json']['errorcode'] ?? null);
	}

	// ---- Helpers ---------------------------------------------------------------------------------------------

	/**
	 * Switches registration in the test database.
	 */
	private function switchRegistration(bool $on): void {
		$config = $this->savedConfig ?? [];
		$config['activate_registration'] = $on ? 1 : 0;
		wire('modules')->saveConfig('MfAuth', $config);
	}

	/**
	 * @param array<string, mixed> $body
	 * @param string[] $headers
	 */
	private function post(string $path, array $body, ?string $client = null, array $headers = []): array {
		return $this->apiRequest('POST', $path, [
			'Content-Type: application/json',
			'X-Forwarded-For: ' . ($client ?? $this->client),
			...$headers,
		], json_encode($body));
	}

	/**
	 * An access token of the user that expired an hour ago, as the client still sends it after a long break.
	 */
	private function expiredAccessToken(User $user): string {
		$applicationId = getenv('MF_TEST_API_APP_ID');
		$application = wire('modules')->get('AppApi')->getApplication($applicationId !== false && $applicationId !== '' ? (int) $applicationId : 2);
		self::assertInstanceOf(\ProcessWire\Application::class, $application);
		$issued = time() - 7200;

		return \Firebase\JWT\JWT::encode([
			'iss' => wire('config')->httpHost,
			'aud' => $application->getID(),
			'sub' => $user->id,
			'iat' => $issued,
			'nbf' => $issued,
			'exp' => time() - 3600,
			'jti' => bin2hex(random_bytes(8)),
			'rtkn' => bin2hex(random_bytes(8)),
		], $application->getAccesstokenSecret(), 'HS256');
	}

	/**
	 * An open registration, stored in-process as the route stores it. Returns its confirmation token.
	 */
	private function openRegistration(string $email): string {
		return MfAuth::saveRegistration([
			'email' => $email,
			'first_name' => 'Testperson',
			'last_name' => self::PREFIX . 'name',
		]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function registration(string $email): array {
		return [
			'first_name' => 'Testperson',
			'last_name' => self::PREFIX . 'name',
			'email' => $email,
			'privacy_accepted' => true,
		];
	}

	private function address(string $suffix): string {
		return self::PREFIX . $suffix . '-' . bin2hex(random_bytes(3)) . '@example.com';
	}

	private static function randomToken(): string {
		return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
	}

	private function countRegistrations(string $emailPattern): int {
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . MfAuth::tableRegistrations . '` WHERE `email` LIKE :pattern');
		$query->execute([':pattern' => strtolower($emailPattern)]);

		return (int) $query->fetchColumn();
	}

	private function userByEmail(string $email): User {
		wire('pages')->uncacheAll();
		$id = MfAuth::findUserIdByEmail($email);
		self::assertGreaterThan(0, $id, 'No account with this address.');

		return wire('users')->get('id=' . $id . ', include=all');
	}

	private function newUser(string $suffix, string $role): User {
		$users = wire('users');
		$name = self::PREFIX . $suffix . '-' . bin2hex(random_bytes(3));
		$user = wire('pages')->newPage(['template' => $users->getTemplate(), 'pageClass' => $users->getPageClass()]);
		$user->of(false);
		$user->parent = $users->getParent();
		$user->name = $name;
		$user->pass = self::PASSWORD;
		$user->email = $name . '@example.com';
		$user->addRole($role);
		$users->save($user);

		return $users->get('id=' . $user->id);
	}
}
