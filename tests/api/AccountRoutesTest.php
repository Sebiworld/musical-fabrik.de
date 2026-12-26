<?php

declare(strict_types=1);
namespace Tests\Api;

use ProcessWire\AccountApi;
use ProcessWire\MfAuth;
use ProcessWire\Page;
use ProcessWire\User;
use Tests\Support\ApiTestCase;

use function ProcessWire\wire;

/**
 * Account management routes under account/, against the test server: answers that do not reveal accounts, links that
 * work once, and logins that end with a password reset, a password change, logout everywhere, deleting the account
 * and with changes in the admin (made in this process, checked through the server), also for parallel requests.
 *
 * Runs only while $config->mfAuthDisableAccountMails is true (site/config-dev.php, read by this process and the test
 * server alike), so the server sends no mail. Links of the mails are made in this process the way the routes make
 * them. Users (names and addresses with the prefix below), their tokens and request counters are removed again.
 *
 * The test server sees 127.0.0.1 as REMOTE_ADDR, which counts as a proxy on the same host, so X-Forwarded-For
 * selects the client per request.
 */
final class AccountRoutesTest extends ApiTestCase {
	private const PREFIX = 'test-fixture-acctroutes-';

	private const PASSWORD = 'correct-horse-battery';

	private const NEW_PASSWORD = 'staple-battery-horse';

	private const ADMIN_ROLE = 'redakteur';

	private string $client = '';

	protected function setUp(): void {
		parent::setUp();
		if (wire('config')->mfAuthDisableAccountMails !== true) {
			self::fail('Set $config->mfAuthDisableAccountMails = true for the test server, so it sends no account mails.');
		}
		require_once wire('config')->paths->site . 'api/AccountApi.class.php';
		$this->client = '203.0.113.' . random_int(1, 254);
		self::removeFixtures();
	}

	protected function tearDown(): void {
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
			$query = $database->prepare('DELETE FROM `' . MfAuth::tableTokens . '` WHERE `purpose` IN (:reset, :change) AND CAST(JSON_EXTRACT(`payload`, \'$.user\') AS UNSIGNED)=:id');
			$query->execute([':reset' => MfAuth::TOKEN_PASSWORD_RESET, ':change' => MfAuth::TOKEN_EMAIL_CHANGE, ':id' => (int) $user->id]);
			$database->exec('DELETE FROM `' . \ProcessWire\AppApi::tableApptokens . '` WHERE `user_id`=' . (int) $user->id);
			$users->delete($user);
		}
		wire('cache')->delete(AccountApi::THROTTLE_PREFIX . '*');
		wire('cache')->delete(AccountApi::ADDRESS_PREFIX . '*');
		$database->exec("DELETE FROM `session_login_throttle` WHERE `name` LIKE 'test-fixture-acctroutes-%'");
		wire('pages')->uncacheAll();
	}

	// ---- Without login ---------------------------------------------------------------------------------------

	public function testPasswordForgotAnswersAlikeForEveryLogin(): void {
		$byEmail = $this->newUser('forgot-email', 'app-user');
		$byName = $this->newUser('forgot-name', 'app-user');
		$admin = $this->newUser('forgot-admin', self::ADMIN_ROLE);

		$responses = [
			'address' => $this->post('account/password-forgot', ['login' => $byEmail->email], '203.0.113.201'),
			'user name' => $this->post('account/password-forgot', ['login' => $byName->name], '203.0.113.202'),
			'unknown' => $this->post('account/password-forgot', ['login' => $this->address('unknown')], '203.0.113.203'),
			'admin' => $this->post('account/password-forgot', ['login' => $admin->email], '203.0.113.204'),
		];

		self::assertSame(202, $responses['address']['status'], $responses['address']['raw']);
		self::assertSame('{"success":true}', $responses['address']['raw']);
		foreach (['user name', 'unknown', 'admin'] as $label) {
			self::assertIndistinguishable($responses['address'], $responses[$label], $label);
		}
		// A link (and with it a mail) only for the accounts without admin access, made after the response:
		self::assertSame(1, $this->awaitAccountTokens(MfAuth::TOKEN_PASSWORD_RESET, $byEmail));
		self::assertSame(1, $this->awaitAccountTokens(MfAuth::TOKEN_PASSWORD_RESET, $byName));
		self::assertSame(0, $this->awaitAccountTokens(MfAuth::TOKEN_PASSWORD_RESET, $admin));
	}

	public function testPasswordForgotIsThrottledPerClient(): void {
		for ($i = 0; $i < AccountApi::THROTTLE_LIMIT; $i++) {
			self::assertSame(202, $this->post('account/password-forgot', ['login' => $this->address('throttle')])['status']);
		}

		$throttled = $this->post('account/password-forgot', ['login' => $this->address('throttle')]);

		self::assertSame(429, $throttled['status'], $throttled['raw']);
		self::assertSame('too_many_requests', $throttled['json']['errorcode'] ?? null);
		self::assertGreaterThan(0, (int) ($throttled['headers']['retry-after'] ?? 0));
	}

	public function testPasswordResetEndsEveryLoginAndTheLinkWorksOnce(): void {
		$user = $this->newUser('reset', 'app-user');
		$first = $this->login($user);
		$second = $this->login($user);
		$token = $this->resetToken($user);

		$short = $this->post('account/password-reset', ['token' => $token, 'password' => '123456789']);
		self::assertSame(400, $short['status'], $short['raw']);
		self::assertSame('invalid_parameters', $short['json']['errorcode'] ?? null);
		self::assertSame(['password' => 'password_too_short'], $short['json']['fields'] ?? null);

		$space = $this->post('account/password-reset', ['token' => $token, 'password' => self::NEW_PASSWORD . ' ']);
		self::assertSame(400, $space['status'], $space['raw']);
		self::assertSame('invalid_parameters', $space['json']['errorcode'] ?? null);
		self::assertSame(['password' => 'password_edge_spaces'], $space['json']['fields'] ?? null);

		$response = $this->post('account/password-reset', ['token' => $token, 'password' => self::NEW_PASSWORD]);

		self::assertSame(200, $response['status'], $response['raw']);
		self::assertSame('{"success":true}', $response['raw']);
		foreach ([$first, $second] as $device) {
			$this->assertLoginEnded($device);
		}
		$again = $this->post('account/password-reset', ['token' => $token, 'password' => 'another-password-123']);
		self::assertSame(400, $again['status'], $again['raw']);
		self::assertSame('token_invalid', $again['json']['errorcode'] ?? null);
		// Checked in this process: a third login of the name within seconds meets the login throttle.
		self::assertTrue($this->reload($user)->pass->matches(self::NEW_PASSWORD));
	}

	public function testResetLinkStopsWorkingAfterAPasswordChangeInTheAdmin(): void {
		$user = $this->newUser('reset-meanwhile', 'app-user');
		$token = $this->resetToken($user);
		$user = $this->reload($user);
		$user->of(false);
		$user->pass = self::NEW_PASSWORD;
		wire('users')->save($user);

		$response = $this->post('account/password-reset', ['token' => $token, 'password' => 'another-password-123']);

		self::assertSame(400, $response['status'], $response['raw']);
		self::assertSame('token_invalid', $response['json']['errorcode'] ?? null);
	}

	// ---- With login ------------------------------------------------------------------------------------------

	public function testLoggedInRoutesNeedALogin(): void {
		foreach (['profile', 'email-change', 'password-change', 'logout-all', 'delete'] as $route) {
			$response = $this->post('account/' . $route, ['password' => self::PASSWORD]);
			self::assertSame(401, $response['status'], $route . ': ' . $response['raw']);
			self::assertSame('user_not_logged_in', $response['json']['errorcode'] ?? null, $route);
		}
	}

	public function testProfileAnswersLikeGetAuth(): void {
		$user = $this->newUser('profile', 'app-user');
		$device = $this->login($user);
		$birthdate = mktime(0, 0, 0, 5, 17, 1990);

		$response = $this->post('account/profile', ['first_name' => 'Erika', 'last_name' => 'Musterfrau', 'birthdate' => $birthdate], null, $device['access']);

		self::assertSame(200, $response['status'], $response['raw']);
		$auth = $this->apiRequest('GET', 'auth', ['Authorization: Bearer ' . $device['access']]);
		self::assertSame(200, $auth['status'], $auth['raw']);
		self::assertSame($auth['json'], $response['json']);
		self::assertSame('Erika', $response['json']['first_name']);
		self::assertSame($birthdate, (int) $this->reload($user)->getUnformatted('birthdate'));

		$removed = $this->post('account/profile', ['birthdate' => null], null, $device['access']);
		self::assertSame(200, $removed['status'], $removed['raw']);
		self::assertSame('', (string) $this->reload($user)->getUnformatted('birthdate'));

		$invalid = $this->post('account/profile', ['first_name' => '', 'birthdate' => 'gestern'], null, $device['access']);
		self::assertSame(400, $invalid['status'], $invalid['raw']);
		self::assertSame(['first_name' => 'required', 'birthdate' => 'invalid_date'], $invalid['json']['fields'] ?? null);
	}

	public function testEmailChangeToAFreeOrTakenAddressAnswersAlike(): void {
		$user = $this->newUser('change', 'app-user');
		$other = $this->newUser('change-other', 'app-user');
		$device = $this->login($user);

		$free = $this->post('account/email-change', ['email' => $this->address('change-free'), 'password' => self::PASSWORD], '203.0.113.211', $device['access']);
		$taken = $this->post('account/email-change', ['email' => $other->email, 'password' => self::PASSWORD], '203.0.113.212', $device['access']);

		self::assertSame(202, $free['status'], $free['raw']);
		self::assertSame('{"success":true}', $free['raw']);
		self::assertIndistinguishable($free, $taken, 'taken address');
		self::assertSame(1, $this->awaitAccountTokens(MfAuth::TOKEN_EMAIL_CHANGE, $user), 'A link only for the free address.');

		$wrong = $this->post('account/email-change', ['email' => $this->address('change-wrong'), 'password' => 'wrong-password-123'], null, $device['access']);
		self::assertSame(403, $wrong['status'], $wrong['raw']);
		self::assertSame('wrong_password', $wrong['json']['errorcode'] ?? null);
	}

	public function testEmailChangeConfirmationWorksOnce(): void {
		$user = $this->newUser('confirm', 'app-user');
		$new = $this->address('confirm-new');
		$token = MfAuth::issueToken(MfAuth::TOKEN_EMAIL_CHANGE, ['user' => (int) $user->id, 'email' => $new, 'fp' => MfAuth::accountFingerprint($user)], MfAuth::EMAIL_CHANGE_TTL);

		$response = $this->post('account/email-change/confirm', ['token' => $token]);

		self::assertSame(200, $response['status'], $response['raw']);
		self::assertSame('{"success":true}', $response['raw']);
		self::assertSame($new, $this->reload($user)->email);
		$again = $this->post('account/email-change/confirm', ['token' => $token]);
		self::assertSame(400, $again['status'], $again['raw']);
		self::assertSame('token_invalid', $again['json']['errorcode'] ?? null);
	}

	public function testPasswordChangeGivesANewLoginAndEndsTheOthers(): void {
		$user = $this->newUser('pwchange', 'app-user');
		$thisDevice = $this->login($user);
		$otherDevice = $this->login($user);

		$response = $this->post('account/password-change', ['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD], null, $thisDevice['access']);

		self::assertSame(200, $response['status'], $response['raw']);
		self::assertSame(['refresh_token', 'username'], array_keys($response['json']));
		self::assertSame($user->name, $response['json']['username']);
		$this->assertLoginEnded($thisDevice);
		$this->assertLoginEnded($otherDevice);
		$access = $this->apiRequest('POST', 'auth/access', ['Authorization: Bearer ' . $response['json']['refresh_token']]);
		self::assertSame(200, $access['status'], $access['raw']);
		self::assertSame(200, $this->apiRequest('GET', 'auth', ['Authorization: Bearer ' . $access['json']['access_token']])['status']);

		$wrong = $this->post('account/password-change', ['current_password' => 'wrong-password-123', 'password' => self::NEW_PASSWORD], null, $access['json']['access_token']);
		self::assertSame(403, $wrong['status'], $wrong['raw']);
		self::assertSame('wrong_password', $wrong['json']['errorcode'] ?? null);
	}

	public function testAPasswordChangeMakesResetLinksPossibleAgain(): void {
		$user = $this->newUser('pwchange-quota', 'app-user');
		$device = $this->login($user);
		$forgot = fn () => $this->post('account/password-forgot', ['login' => $user->email]);
		for ($i = 0; $i < AccountApi::ADDRESS_LIMIT + 1; $i++) {
			self::assertSame(202, $forgot()['status']);
			// Links are made and counted after the response.
			$this->awaitAccountTokens(MfAuth::TOKEN_PASSWORD_RESET, $user);
		}
		self::assertSame(AccountApi::ADDRESS_LIMIT, $this->awaitAccountTokens(MfAuth::TOKEN_PASSWORD_RESET, $user));

		$wrong = $this->post('account/password-change', ['current_password' => 'wrong-password-123', 'password' => self::NEW_PASSWORD], null, $device['access']);
		self::assertSame(403, $wrong['status'], $wrong['raw']);
		self::assertSame(202, $forgot()['status']);
		self::assertSame(AccountApi::ADDRESS_LIMIT, $this->awaitAccountTokens(MfAuth::TOKEN_PASSWORD_RESET, $user), 'A wrong password changes nothing.');

		$changed = $this->post('account/password-change', ['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD], null, $device['access']);
		self::assertSame(200, $changed['status'], $changed['raw']);
		self::assertSame(202, $forgot()['status']);
		self::assertSame(AccountApi::ADDRESS_LIMIT + 1, $this->awaitAccountTokens(MfAuth::TOKEN_PASSWORD_RESET, $user), 'The account gets a link again.');
	}

	public function testLogoutAllEndsEveryLogin(): void {
		$user = $this->newUser('logout-all', 'app-user');
		$first = $this->login($user);
		$second = $this->login($user);

		$response = $this->post('account/logout-all', [], null, $first['access']);

		self::assertSame(200, $response['status'], $response['raw']);
		self::assertSame('{"success":true}', $response['raw']);
		$this->assertLoginEnded($first);
		$this->assertLoginEnded($second);
	}

	public function testDeleteRemovesTheAccountAndEndsItsLogins(): void {
		$user = $this->newUser('delete', 'app-user');
		$device = $this->login($user);
		$id = (int) $user->id;

		$wrong = $this->post('account/delete', ['password' => 'wrong-password-123'], null, $device['access']);
		self::assertSame(403, $wrong['status'], $wrong['raw']);
		self::assertSame('wrong_password', $wrong['json']['errorcode'] ?? null);

		$response = $this->post('account/delete', ['password' => self::PASSWORD], null, $device['access']);

		self::assertSame(200, $response['status'], $response['raw']);
		self::assertSame('{"success":true}', $response['raw']);
		wire('pages')->uncacheAll();
		self::assertSame(0, wire('users')->get('id=' . $id . ', include=all')->id);
		$this->assertLoginEnded($device);
	}

	public function testAdminAccountsAreManagedInTheAdmin(): void {
		$admin = $this->newUser('admin', self::ADMIN_ROLE);
		$device = $this->login($admin);

		$requests = [
			'email-change' => ['email' => $this->address('admin-new'), 'password' => 'wrong-password-123'],
			'password-change' => ['current_password' => 'wrong-password-123', 'password' => self::NEW_PASSWORD],
			'delete' => ['password' => self::PASSWORD],
		];
		foreach ($requests as $route => $body) {
			$response = $this->post('account/' . $route, $body, null, $device['access']);
			self::assertSame(403, $response['status'], $route . ': ' . $response['raw']);
			self::assertSame('account_managed_in_admin', $response['json']['errorcode'] ?? null, $route);
		}
		self::assertSame((int) $admin->id, (int) $this->reload($admin)->id);
		self::assertSame(200, $this->apiRequest('GET', 'auth', ['Authorization: Bearer ' . $device['access']])['status']);
	}

	// ---- Changes in the admin --------------------------------------------------------------------------------

	public function testChangesInTheAdminEndTheLoginsOnTheServer(): void {
		self::assertContains('login-disabled', (array) wire('config')->loginDisabledRoles);
		foreach (['password', 'unpublished', 'silently unpublished', 'login-disabled', 'deleted'] as $change) {
			$user = $this->newUser('hook-' . str_replace(' ', '-', $change), 'app-user');
			$device = $this->login($user);
			$id = (int) $user->id;
			self::assertSame(1, $this->countApptokens($id), $change);
			$user = $this->reload($user);
			$user->of(false);
			if ($change === 'password') {
				$user->pass = self::NEW_PASSWORD;
				wire('users')->save($user);
			} elseif ($change === 'unpublished') {
				$user->addStatus(Page::statusUnpublished);
				wire('users')->save($user);
				// Published again: the old logins stay ended.
				$user->removeStatus(Page::statusUnpublished);
				wire('users')->save($user);
			} elseif ($change === 'silently unpublished') {
				wire('pages')->editor()->addStatus($user, Page::statusUnpublished);
				wire('pages')->editor()->removeStatus($this->reload($user), Page::statusUnpublished);
			} elseif ($change === 'login-disabled') {
				$user->addRole('login-disabled');
				wire('users')->save($user);
			} else {
				wire('users')->delete($user);
			}

			// Counted in the database: a deleted or blocked account fails on the server anyway.
			self::assertSame(0, $this->countApptokens($id), $change . ': tokens left');
			$this->assertLoginEnded($device, $change);
		}
	}

	// ---- Parallel requests -----------------------------------------------------------------------------------

	public function testOneResetLinkWorksOnceForParallelRequests(): void {
		$user = $this->newUser('reset-parallel', 'app-user');
		$token = $this->resetToken($user);
		$body = json_encode(['token' => $token, 'password' => self::NEW_PASSWORD]);
		$requests = [];
		for ($i = 0; $i < 4; $i++) {
			$requests[] = ['POST', 'account/password-reset', ['Content-Type: application/json', 'X-Forwarded-For: 203.0.113.' . (100 + $i)], $body];
		}

		$responses = $this->apiRequestsInParallel($requests);
		$statuses = array_column($responses, 'status');
		sort($statuses);

		self::assertSame([200, 400, 400, 400], $statuses, implode("\n", array_column($responses, 'raw')));
		foreach ($responses as $response) {
			if ($response['status'] === 400) {
				self::assertSame('token_invalid', json_decode($response['raw'], true)['errorcode'] ?? null);
			}
		}
		self::assertTrue($this->reload($user)->pass->matches(self::NEW_PASSWORD));
	}

	/**
	 * Both requests bring the current password. This process holds the lock of the account until both of them wait
	 * for it, so they are at the same step when it is released.
	 */
	public function testOfTwoPasswordChangesAtTheSameTimeOnlyOneSucceeds(): void {
		$user = $this->newUser('change-parallel', 'app-user');
		$id = (int) $user->id;
		$access = $this->login($user)['access'];
		$requests = [];
		$passwords = [];
		for ($i = 0; $i < 2; $i++) {
			$passwords[$i] = 'parallel-password-' . $i;
			$requests[] = [
				'POST', 'account/password-change',
				['Content-Type: application/json', 'X-Forwarded-For: 203.0.113.' . (120 + $i), 'Authorization: Bearer ' . $access],
				json_encode(['current_password' => self::PASSWORD, 'password' => $passwords[$i]]),
			];
		}
		$query = wire('database')->prepare("SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE `STATE`='User lock' AND LOCATE(:lock, `INFO`)>0");

		self::assertTrue(MfAuth::lockAccount($id));
		$locked = true;
		$waiting = 0;
		try {
			$responses = $this->apiRequestsInParallel($requests, function () use ($id, $query, &$locked, &$waiting): bool {
				$query->execute([':lock' => MfAuth::accountLockName($id)]);
				$waiting = (int) $query->fetchColumn();
				if ($waiting === 2) {
					MfAuth::unlockAccount($id);
					$locked = false;
				}

				return !$locked;
			});
		} finally {
			if ($locked) {
				MfAuth::unlockAccount($id);
			}
		}

		$raw = implode("\n", array_map(fn (array $response) => $response['status'] . ' ' . ($response['status'] === 200 ? '' : $response['raw']), $responses));
		self::assertSame(2, $waiting, 'Both requests wait for the lock of the account. ' . $raw);
		$winners = array_keys(array_column($responses, 'status'), 200, true);
		self::assertCount(1, $winners, $raw);
		$refused = $responses[1 - $winners[0]];
		self::assertSame(403, $refused['status'], $raw);
		self::assertSame('wrong_password', json_decode($refused['raw'], true)['errorcode'] ?? null);
		self::assertTrue($this->reload($user)->pass->matches($passwords[$winners[0]]), 'The password of the change that succeeded.');
		$refresh = json_decode($responses[$winners[0]]['raw'], true)['refresh_token'];
		self::assertSame(200, $this->apiRequest('POST', 'auth/access', ['Authorization: Bearer ' . $refresh])['status']);
		self::assertSame(1, $this->countApptokens($id));
	}

	public function testParallelConfirmationsOfOneAddressGiveItToOneAccount(): void {
		$new = $this->address('confirm-parallel-new');
		$accounts = [];
		$requests = [];
		for ($i = 0; $i < 3; $i++) {
			$user = $this->newUser('confirm-parallel-' . $i, 'app-user');
			$accounts[] = $user;
			$token = MfAuth::issueToken(MfAuth::TOKEN_EMAIL_CHANGE, ['user' => (int) $user->id, 'email' => $new, 'fp' => MfAuth::accountFingerprint($user)], MfAuth::EMAIL_CHANGE_TTL);
			$requests[] = ['POST', 'account/email-change/confirm', ['Content-Type: application/json', 'X-Forwarded-For: 203.0.113.' . (110 + $i)], json_encode(['token' => $token])];
		}

		$responses = $this->apiRequestsInParallel($requests);
		$statuses = array_column($responses, 'status');
		sort($statuses);

		self::assertSame([200, 400, 400], $statuses, implode("\n", array_column($responses, 'raw')));
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . wire('fields')->get('email')->getTable() . '` WHERE `data`=:email');
		$query->execute([':email' => $new]);
		self::assertSame(1, (int) $query->fetchColumn(), 'One account has the address.');
		$winner = array_search(200, array_column($responses, 'status'), true);
		self::assertSame($new, $this->reload($accounts[$winner])->email);
	}

	// ---- Helpers ---------------------------------------------------------------------------------------------

	/**
	 * Neither the access token nor the refresh token of a device works any more.
	 *
	 * @param array{refresh: string, access: string} $device
	 */
	private function assertLoginEnded(array $device, string $label = ''): void {
		$auth = $this->apiRequest('GET', 'auth', ['Authorization: Bearer ' . $device['access']]);
		self::assertNotSame(200, $auth['status'], trim($label . ' access token: ' . $auth['raw']));
		self::assertArrayHasKey('errorcode', (array) $auth['json'], $label);
		$access = $this->apiRequest('POST', 'auth/access', ['Authorization: Bearer ' . $device['refresh']]);
		self::assertNotSame(200, $access['status'], trim($label . ' refresh token: ' . $access['raw']));
		self::assertArrayNotHasKey('access_token', (array) $access['json'], $label);
	}

	/**
	 * Logs an account in on the server like the app. Returns the latest refresh token and an access token.
	 *
	 * @return array{refresh: string, access: string}
	 */
	private function login(User $user, string $password = self::PASSWORD): array {
		$login = $this->post('auth', ['username' => $user->name, 'password' => $password]);
		self::assertSame(200, $login['status'], 'login: ' . $login['raw']);
		$access = $this->apiRequest('POST', 'auth/access', ['Authorization: Bearer ' . $login['json']['refresh_token'], 'X-Forwarded-For: ' . $this->client]);
		self::assertSame(200, $access['status'], 'access: ' . $access['raw']);

		return ['refresh' => $access['json']['refresh_token'], 'access' => $access['json']['access_token']];
	}

	/**
	 * A reset link made in this process the way the route makes it.
	 */
	private function resetToken(User $user): string {
		$user = $this->reload($user);

		return MfAuth::issueToken(MfAuth::TOKEN_PASSWORD_RESET, ['user' => (int) $user->id, 'fp' => MfAuth::accountFingerprint($user)], MfAuth::PASSWORD_RESET_TTL);
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function post(string $path, array $body, ?string $client = null, ?string $accessToken = null): array {
		$headers = ['Content-Type: application/json', 'X-Forwarded-For: ' . ($client ?? $this->client)];
		if ($accessToken !== null) {
			$headers[] = 'Authorization: Bearer ' . $accessToken;
		}

		return $this->apiRequest('POST', $path, $headers, json_encode($body));
	}

	private function address(string $suffix): string {
		return self::PREFIX . $suffix . '-' . bin2hex(random_bytes(3)) . '@example.com';
	}

	/**
	 * Number of links of an account, once the work after the responses is done: waits until the number stays the
	 * same for half a second (at most 5 seconds).
	 */
	private function awaitAccountTokens(string $purpose, User $user): int {
		$count = $this->countAccountTokens($purpose, $user);
		$stableSince = microtime(true);
		$deadline = $stableSince + 5;
		while (microtime(true) < $deadline && microtime(true) - $stableSince < 0.5) {
			usleep(100000);
			$next = $this->countAccountTokens($purpose, $user);
			if ($next !== $count) {
				$count = $next;
				$stableSince = microtime(true);
			}
		}

		return $count;
	}

	private function countApptokens(int $userId): int {
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . \ProcessWire\AppApi::tableApptokens . '` WHERE `user_id`=:id');
		$query->execute([':id' => $userId]);

		return (int) $query->fetchColumn();
	}

	private function countAccountTokens(string $purpose, User $user): int {
		$query = wire('database')->prepare('SELECT COUNT(*) FROM `' . MfAuth::tableTokens . '` WHERE `purpose`=:purpose AND CAST(JSON_EXTRACT(`payload`, \'$.user\') AS UNSIGNED)=:id');
		$query->execute([':purpose' => $purpose, ':id' => (int) $user->id]);

		return (int) $query->fetchColumn();
	}

	private function reload(User $user): User {
		wire('pages')->uncacheAll();
		$reloaded = wire('users')->get('id=' . (int) $user->id . ', include=all');
		self::assertTrue((bool) $reloaded->id, 'Account ' . $user->id . ' not found.');

		return $reloaded;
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
		$user->first_name = 'Testperson';
		$user->addRole('guest');
		$user->addRole($role);
		$users->save($user);

		return $this->reload($user);
	}
}
