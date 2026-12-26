<?php

declare(strict_types=1);
namespace Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use ProcessWire\AccountApi;
use ProcessWire\AppApi;
use ProcessWire\MfAuth;
use ProcessWire\Page;
use ProcessWire\PagefilesManager;
use ProcessWire\User;
use Tests\Support\ApiTestCase;
use Tests\Support\Fixtures;
use Tests\Support\MfAuthTables;
use Tests\Support\SiteClient;

use function ProcessWire\wire;

/**
 * PHP sessions of an account end with its logins, against the test server: a browser that keeps its cookies is no
 * longer logged in to the admin after "log out everywhere", a new password (app, link, admin) and after the account
 * was blocked, unpublished or deleted, also when the account is active again before the browser sends a request. It
 * makes no difference whether the session came from a login over the API or from the login form of the admin. The
 * session of another account always goes on.
 *
 * Recent versions of ProcessWire also end a session themselves if the stored password or the status of the account no
 * longer fits. The events "logout-all" and "... for a moment" depend on MfAuth alone.
 *
 * Runs only while $config->mfAuthDisableAccountMails is true, so the server sends no mail. Creates its own accounts
 * and pages and removes them again. One test sets the table of the sessions aside for a
 * moment (MfAuthTables).
 */
final class AccountSessionsTest extends ApiTestCase {
	private const PREFIX = 'test-fixture-acctsessions-';

	private const PASSWORD = 'correct-horse-battery';

	/** With a digit, as the password input of the admin asks for. */
	private const NEW_PASSWORD = 'staple-battery-horse-9';

	private const ADMIN_PATH = '/redaktion/';

	/** Changes that end every login of an account; without "app" they are made in this process like in the admin. */
	private const EVENTS_ALL = ['logout-all', 'password in the admin', 'unpublished', 'unpublished for a moment', 'login-disabled', 'login-disabled for a moment', 'trash for a moment', 'deleted'];

	private const EVENTS_MEMBER = ['password in the app', 'password with a link'];

	private string $client = '';

	protected function setUp(): void {
		parent::setUp();
		if (wire('config')->mfAuthDisableAccountMails !== true) {
			self::fail('Set $config->mfAuthDisableAccountMails = true for the test server, so it sends no account mails.');
		}
		require_once wire('config')->paths->site . 'api/AccountApi.class.php';
		self::assertContains('login-disabled', (array) wire('config')->loginDisabledRoles);
		$this->client = '203.0.113.' . random_int(1, 254);
		self::removeFixtures();
	}

	protected function tearDown(): void {
		self::removeFixtures();
		parent::tearDown();
	}

	private static function removeFixtures(): void {
		wire('pages')->uncacheAll();
		foreach (wire('users')->findIDs('name^=' . self::PREFIX . ', include=all') as $id) {
			wire('database')->exec('DELETE FROM `' . AppApi::tableApptokens . '` WHERE `user_id`=' . (int) $id);
		}
		Fixtures::deleteUsers(self::PREFIX);
		wire('cache')->delete(AccountApi::THROTTLE_PREFIX . '*');
		self::clearLoginThrottle();
		wire('pages')->uncacheAll();
	}

	/**
	 * Several logins of one account within seconds meet the login throttle of ProcessWire.
	 */
	private static function clearLoginThrottle(): void {
		wire('database')->exec("DELETE FROM `session_login_throttle` WHERE `name` LIKE 'test-fixture-acctsessions-%'");
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function sessions(): array {
		$cases = [];
		foreach (['redakteur', 'superuser', 'app-user'] as $role) {
			foreach (['app', 'admin'] as $origin) {
				$cases[$role . ', login in the ' . $origin] = [$role, $origin];
			}
		}

		return $cases;
	}

	#[DataProvider('sessions')]
	public function testSessionsEndWithTheLoginsOfTheirAccount(string $role, string $origin): void {
		$other = $this->newUser('other', $role);
		$otherBrowser = $this->openBrowser($other, $origin);
		$events = $role === 'app-user' ? array_merge(self::EVENTS_ALL, self::EVENTS_MEMBER) : self::EVENTS_ALL;

		$ended = [];
		foreach ($events as $event) {
			$user = $this->newUser(str_replace(' ', '-', $event), $role);
			$browser = $this->openBrowser($user, $origin);
			self::assertTrue(self::isLoggedIn($browser), $event . ': logged in before');

			$this->trigger($event, $user);

			$ended[$event] = !self::isLoggedIn($browser) && !self::isLoggedIn($browser);
		}

		self::assertSame(array_fill_keys($events, true), $ended);
		self::assertTrue(self::isLoggedIn($otherBrowser), 'The session of another account goes on.');
	}

	public function testLogoutAllEndsTheSessionOfThisBrowserAndANewLoginWorksAtOnce(): void {
		$user = $this->newUser('this-browser', 'redakteur');
		$browser = new SiteClient();
		$access = $this->appLogin($user, self::PASSWORD, $browser);
		self::assertTrue(self::isLoggedIn($browser));

		$response = $browser->request('/api/account/logout-all', $this->apiHeaders($access), '{}');
		self::assertSame(200, $response['status'], $response['raw']);
		self::assertSame('{"success":true}', $response['raw']);
		$second = new SiteClient();
		$this->appLogin($user, self::PASSWORD, $second);

		self::assertFalse(self::isLoggedIn($browser), 'The session of this browser ends as well.');
		self::assertTrue(self::isLoggedIn($second), 'A login right after it is valid.');
		$this->appLogin($user, self::PASSWORD, $browser);
		self::assertTrue(self::isLoggedIn($browser), 'This browser can log in again.');
		self::assertTrue(self::isLoggedIn($second));
	}

	public function testPasswordChangeInTheProfileKeepsOnlyTheSessionInUse(): void {
		$user = $this->newUser('profile', 'superuser');
		$browser = $this->openBrowser($user, 'admin');
		$others = [$this->openBrowser($user, 'admin'), $this->openBrowser($user, 'app')];

		$this->changePasswordInTheProfile($browser);

		wire('pages')->uncacheAll();
		self::assertTrue(wire('users')->get((int) $user->id)->pass->matches(self::NEW_PASSWORD), 'The profile form saved the password.');
		self::assertTrue(self::isLoggedIn($browser), 'The session in use goes on.');
		foreach ($others as $other) {
			self::assertFalse(self::isLoggedIn($other), 'Every other session ends.');
		}
		// The session that went on ends like any other one:
		$this->trigger('logout-all', $user, self::NEW_PASSWORD);
		self::assertFalse(self::isLoggedIn($browser));
	}

	public function testSecuredFilesNeedASessionThatIsStillValid(): void {
		wire('users')->setCurrentUser(wire('users')->get('roles=superuser, sort=id'));
		try {
			$page = Fixtures::createSecretPagesTree()['not_released_info'];
			PagefilesManager::_path(wire('pages')->get('id=' . $page->id . ', include=all'));
			$file = '/site/assets/files/' . $page->id . '/' . Fixtures::SECRET_IMAGE;
			foreach (['app', 'admin'] as $origin) {
				$user = $this->newUser('files-' . $origin, 'superuser');
				$browser = $this->openBrowser($user, $origin);
				$before = $browser->request($file);
				self::assertSame(200, $before['status'], $origin);
				self::assertStringStartsWith('image/', $before['type'], $origin);

				$this->trigger('logout-all', $user);

				$after = $browser->request($file);
				self::assertSame(404, $after['status'], $origin);
				self::assertStringNotContainsString('image/', $after['type'], $origin);
			}
		} finally {
			Fixtures::deleteSecretPagesTree();
			wire('users')->setCurrentUser(wire('users')->getGuestUser());
		}
	}

	/**
	 * The files of the module are newer than the database until Modules > Refresh: nothing fails, and sessions from
	 * this time go on afterwards.
	 */
	public function testWithoutTheTableOfTheSessionsEverythingElseWorks(): void {
		$user = $this->newUser('no-table', 'redakteur');
		MfAuthTables::setAside(MfAuth::tableSessions);
		try {
			$browser = $this->openBrowser($user, 'admin');
			self::assertTrue(self::isLoggedIn($browser));
			$access = $this->appLogin($user);
			self::assertSame(200, $this->apiRequest('GET', 'auth', ['Authorization: Bearer ' . $access])['status']);

			$this->trigger('logout-all', $user);

			self::assertNotSame(200, $this->post('account/logout-all', [], $access)['status'], 'The logins of the app end.');
		} finally {
			MfAuthTables::putBack();
		}

		self::assertTrue(self::isLoggedIn($browser));
		$this->trigger('logout-all', $user);
		self::assertFalse(self::isLoggedIn($browser));
	}

	// ---- Helpers ---------------------------------------------------------------------------------------------

	/**
	 * Whether the session of a browser is logged in to the admin (its frame has the logout link).
	 */
	private static function isLoggedIn(SiteClient $browser): bool {
		$admin = $browser->request(self::ADMIN_PATH);
		self::assertSame(200, $admin['status']);
		$loginForm = str_contains($admin['raw'], 'name="login_pass"');
		self::assertNotSame($loginForm, str_contains($admin['raw'], 'login/logout'), 'Either the login form or the admin.');

		return !$loginForm;
	}

	/**
	 * A browser with a session of its own, from a login like the app or in the form of the admin.
	 */
	private function openBrowser(User $user, string $origin): SiteClient {
		$browser = new SiteClient();
		if ($origin === 'app') {
			$this->appLogin($user, self::PASSWORD, $browser);
		} else {
			self::clearLoginThrottle();
			$browser->login($user->name, self::PASSWORD);
		}

		return $browser;
	}

	/**
	 * Logs in like the app and returns an access token. Without a browser no cookies are kept.
	 */
	private function appLogin(User $user, string $password = self::PASSWORD, ?SiteClient $browser = null): string {
		self::clearLoginThrottle();
		$browser ??= new SiteClient();
		$login = $browser->request('/api/auth', $this->apiHeaders(), json_encode(['username' => $user->name, 'password' => $password]));
		self::assertSame(200, $login['status'], 'login: ' . $login['raw']);
		$access = $browser->request('/api/auth/access', $this->apiHeaders(json_decode($login['raw'], true)['refresh_token']), '{}');
		self::assertSame(200, $access['status'], 'access: ' . $access['raw']);

		return json_decode($access['raw'], true)['access_token'];
	}

	private function trigger(string $event, User $user, string $password = self::PASSWORD): void {
		$response = null;
		if ($event === 'logout-all') {
			$response = $this->post('account/logout-all', [], $this->appLogin($user, $password));
		} elseif ($event === 'password in the app') {
			$response = $this->post('account/password-change', ['current_password' => $password, 'password' => self::NEW_PASSWORD], $this->appLogin($user, $password));
		} elseif ($event === 'password with a link') {
			$token = MfAuth::issueToken(MfAuth::TOKEN_PASSWORD_RESET, ['user' => (int) $user->id, 'fp' => MfAuth::accountFingerprint($user)], MfAuth::PASSWORD_RESET_TTL);
			$response = $this->post('account/password-reset', ['token' => $token, 'password' => self::NEW_PASSWORD]);
		}
		if ($response !== null) {
			self::assertSame(200, $response['status'], $event . ': ' . $response['raw']);
			return;
		}

		$users = wire('users');
		wire('pages')->uncacheAll();
		$user = $users->get('id=' . (int) $user->id . ', include=all');
		$user->of(false);
		$flag = $event === 'trash for a moment' ? Page::statusTrash : Page::statusUnpublished;
		switch ($event) {
			case 'password in the admin':
				$user->pass = self::NEW_PASSWORD;
				$users->save($user);
				break;
			case 'unpublished':
			case 'unpublished for a moment':
			case 'trash for a moment':
				$user->addStatus($flag);
				$users->save($user);
				if ($event !== 'unpublished') {
					$user->removeStatus($flag);
					$users->save($user);
				}
				break;
			case 'login-disabled':
			case 'login-disabled for a moment':
				$user->addRole('login-disabled');
				$users->save($user);
				if ($event !== 'login-disabled') {
					$user->removeRole('login-disabled');
					$users->save($user);
				}
				break;
			case 'deleted':
				$users->delete($user);
				break;
			default:
				self::fail('Unknown event ' . $event);
		}
	}

	/**
	 * Changes the password in the profile form of the admin, which is sent with all of its values.
	 */
	private function changePasswordInTheProfile(SiteClient $browser): void {
		$path = self::ADMIN_PATH . 'profile/';
		$page = $browser->request($path);
		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="utf-8"?>' . $page['raw']);
		$xpath = new \DOMXPath($document);
		$form = $xpath->query('//form[.//input[@name="_old_pass"]]')->item(0);
		self::assertNotNull($form, 'The profile form has a password field.');
		$fields = [];
		foreach ($xpath->query('.//input[@name] | .//textarea[@name] | .//select[@name]', $form) as $input) {
			$name = $input->getAttribute('name');
			if ($input->nodeName === 'textarea') {
				$fields[$name] = $input->textContent;
			} elseif ($input->nodeName === 'select') {
				$selected = $xpath->query('.//option[@selected]', $input)->item(0);
				$fields[$name] = $selected !== null ? $selected->getAttribute('value') : '';
			} elseif (!in_array($input->getAttribute('type'), ['checkbox', 'radio', 'file'], true) || $input->hasAttribute('checked')) {
				$fields[$name] = $input->getAttribute('value');
			}
		}
		$fields = ['_old_pass' => self::PASSWORD, 'pass' => self::NEW_PASSWORD, '_pass' => self::NEW_PASSWORD] + $fields;
		$fields['submit_save_profile'] ??= 'Submit';
		$query = [];
		foreach ($fields as $name => $value) {
			$query[] = rawurlencode($name) . '=' . rawurlencode($value);
		}
		$browser->request($path, [], implode('&', $query));
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function post(string $path, array $body, ?string $accessToken = null): array {
		$headers = ['Content-Type: application/json', 'X-Forwarded-For: ' . $this->client];
		if ($accessToken !== null) {
			$headers[] = 'Authorization: Bearer ' . $accessToken;
		}

		return $this->apiRequest('POST', $path, $headers, json_encode((object) $body));
	}

	/**
	 * @return string[]
	 */
	private function apiHeaders(?string $token = null): array {
		$headers = ['X-API-KEY: ' . self::apiKey(), 'Content-Type: application/json', 'X-Forwarded-For: ' . $this->client];
		if ($token !== null) {
			$headers[] = 'Authorization: Bearer ' . $token;
		}

		return $headers;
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
		wire('pages')->uncacheAll();

		return $users->get('id=' . (int) $user->id);
	}
}
