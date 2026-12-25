<?php

declare(strict_types=1);
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ProcessWire\AppApiException;
use ProcessWire\GeneralApi;
use ProcessWire\HookEvent;
use ProcessWire\MfAuth;
use ProcessWire\Page;
use ProcessWire\User;
use Tests\Support\Fixtures;

use function ProcessWire\wire;

/**
 * The current user (route "auth") tells nothing about secret projects
 * (unpublished, or release time not reached): a user without
 * "page-view-not-released" gets no role of such a project and no permission
 * that only such roles grant, so no title of the project either. Roles of
 * public projects stay, and so does a permission that a role of a public
 * project grants as well, and so does a permission of a role that the API
 * does not show (api_visible). Users with the permission get everything. The
 * answer also carries the login address and whether the account is managed
 * in the admin.
 */
final class CurrentUserSecrecyTest extends TestCase {
	private const USER_PREFIX = 'test-fixture-auth-secrecy-';
	private const PERMISSION = 'page-view-not-released';
	private const SECRET_STATES = ['not_released', 'unpublished'];

	/** @var array<string, Page> */
	private static array $p = [];

	/** @var array<string, Page> */
	private static array $r = [];

	/** @var array<string, User> */
	private static array $users = [];

	private static ?string $mailHook = null;

	public static function setUpBeforeClass(): void {
		$path = wire('config')->paths->AppApi;
		require_once $path . 'classes/Exceptions.php';
		require_once wire('config')->paths->site . 'api/GeneralApi.class.php';

		// Saving accounts never sends mails.
		self::$mailHook = wire()->addHookBefore('WireMail::send', function (HookEvent $event): void {
			$event->replace = true;
			$event->return = 1;
		});

		wire('users')->setCurrentUser(self::superuser());
		try {
			self::$p = Fixtures::createSecretPagesTree();
			self::$r = Fixtures::createSecretProjectRoles(self::$p, true);
			$projectRoles = array_map(fn (string $state) => self::$r['role_' . $state], [...array_keys(Fixtures::SECRET_PROJECT_TITLES), 'nested', 'unlisted']);
			self::$users['member'] = self::newUser('member', ['app-user', ...$projectRoles]);
			self::$users['previewer'] = self::newUser('previewer', ['app-user', 'project-previewer', ...$projectRoles]);
			self::$users['editor'] = self::newUser('editor', ['redakteur']);
		} catch (\Throwable $e) {
			self::cleanUp();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void {
		self::cleanUp();
		if (self::$mailHook !== null) {
			wire()->removeHook(self::$mailHook);
			self::$mailHook = null;
		}
	}

	protected function setUp(): void {
		wire('pages')->uncacheAll();
		wire('secretPages')->clearCache();
	}

	protected function tearDown(): void {
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}

	public function testTestSetupHasDistinctUsersAndRolesOfProjectsInTheirStates(): void {
		$ids = array_map(fn (User $user) => $user->id, [...array_values(self::$users), self::superuser(), wire('users')->getGuestUser()]);
		self::assertSame($ids, array_values(array_unique($ids)), 'The users must be different users.');

		self::assertFalse(self::$users['member']->isSuperuser());
		self::assertFalse(self::$users['member']->hasPermission(self::PERMISSION));
		self::assertFalse(self::$users['previewer']->isSuperuser());
		self::assertTrue(self::$users['previewer']->hasPermission(self::PERMISSION));
		self::assertFalse(self::$users['editor']->hasPermission(self::PERMISSION));
		self::assertTrue(self::$users['editor']->hasPermission('page-edit'));

		$secretPages = wire('secretPages');
		foreach (self::SECRET_STATES as $state) {
			self::assertTrue($secretPages->isSecretProject(self::project($state)), $state);
		}
		self::assertFalse($secretPages->isSecretProject(self::project('public')));
		$nested = wire('pages')->get('id=' . self::$r['nested']->id . ', include=all');
		self::assertSame(self::$p['not_released']->id, $nested->parent->id);
		self::assertFalse($secretPages->isSecretProject($nested), 'The nested project is not secret by itself.');
		self::assertTrue($secretPages->isSecret($nested), 'It is secret through its parent.');
		self::assertFalse((bool) self::$r['role_unlisted']->api_visible);
		self::assertTrue((bool) self::$r['permission_unlisted']->api_visible);

		// The roles store their projects in the database, also the unpublished one
		// (the loaded value of the field leaves it out).
		$table = wire('fields')->get('project')->getTable();
		$projects = self::$p + ['nested' => self::$r['nested']];
		foreach ([...array_keys(Fixtures::SECRET_PROJECT_TITLES), 'nested'] as $state) {
			$role = self::$r['role_' . $state];
			$stored = (int) wire('database')->query("SELECT data FROM `$table` WHERE pages_id=" . (int) $role->id)->fetchColumn();
			self::assertSame($projects[$state]->id, $stored, 'stored project of the role ' . $state);
			self::assertTrue((bool) $role->api_visible, $state);
			foreach (self::$users as $who => $user) {
				if ($who !== 'editor') {
					self::assertTrue(self::reloadUser($user)->hasRole($role), $who . ' holds the role ' . $state);
				}
			}
		}
	}

	public function testUserWithoutPermissionGetsNothingOfSecretProjects(): void {
		$this->asUser('member');
		$output = GeneralApi::currentUser((object) []);

		$roleIds = array_column($output['roles'], 'id');
		$permissionIds = array_column($output['permissions'], 'id');
		self::assertContains(self::$r['role_public']->id, $roleIds);
		self::assertContains(self::$r['permission_public']->id, $permissionIds);
		self::assertContains(self::$r['permission_shared']->id, $permissionIds, 'A permission that a visible role grants as well stays.');

		$json = (string) json_encode($output, JSON_UNESCAPED_UNICODE);
		foreach (self::SECRET_STATES as $state) {
			self::assertNotContains(self::$r['role_' . $state]->id, $roleIds, 'role ' . $state);
			self::assertNotContains(self::$r['permission_' . $state]->id, $permissionIds, 'permission ' . $state);
			self::assertNotContains(self::$p[$state]->id, array_column($output['roles'], 'project_id'), 'project id ' . $state);
			self::assertStringNotContainsString(Fixtures::SECRET_PROJECT_TITLES[$state], $json, 'title of the project ' . $state);
			self::assertStringNotContainsString(self::$r['role_' . $state]->name, $json, 'name of the role ' . $state);
			self::assertStringNotContainsString(self::$r['permission_' . $state]->name, $json, 'name of the permission ' . $state);
		}
		self::assertStringContainsString(Fixtures::SECRET_PROJECT_TITLES['public'], $json, 'The instrument: the public project shows its title.');
		self::assertSame(self::$p['public']->id, self::roleOf($output, 'public')['project_id']);
	}

	public function testUserWithPermissionGetsEverything(): void {
		$this->asUser('previewer');
		$output = GeneralApi::currentUser((object) []);

		$roleIds = array_column($output['roles'], 'id');
		$permissionIds = array_column($output['permissions'], 'id');
		foreach (array_keys(Fixtures::SECRET_PROJECT_TITLES) as $state) {
			self::assertContains(self::$r['role_' . $state]->id, $roleIds, 'role ' . $state);
			self::assertContains(self::$r['permission_' . $state]->id, $permissionIds, 'permission ' . $state);
		}
		self::assertContains(self::$r['permission_shared']->id, $permissionIds);
		self::assertSame(self::$p['not_released']->id, self::roleOf($output, 'not_released')['project_id']);
	}

	public function testRoleOfAProjectBelowASecretProjectIsLeftOut(): void {
		$this->asUser('member');
		$output = GeneralApi::currentUser((object) []);
		$json = (string) json_encode($output, JSON_UNESCAPED_UNICODE);
		self::assertNotContains(self::$r['role_nested']->id, array_column($output['roles'], 'id'));
		self::assertNotContains(self::$r['permission_nested']->id, array_column($output['permissions'], 'id'));
		self::assertNotContains(self::$r['nested']->id, array_column($output['roles'], 'project_id'));
		self::assertStringNotContainsString(Fixtures::SECRET_NESTED_TITLE, $json);

		$this->asUser('previewer');
		$output = GeneralApi::currentUser((object) []);
		self::assertContains(self::$r['role_nested']->id, array_column($output['roles'], 'id'), 'The instrument: the role exists for the previewer.');
		self::assertContains(self::$r['permission_nested']->id, array_column($output['permissions'], 'id'));
	}

	public function testPermissionOfARoleNotShownInTheApiStays(): void {
		$this->asUser('member');
		$output = GeneralApi::currentUser((object) []);
		self::assertNotContains(self::$r['role_unlisted']->id, array_column($output['roles'], 'id'), 'The role itself is not shown (api_visible).');
		self::assertContains(self::$r['permission_unlisted']->id, array_column($output['permissions'], 'id'), 'Its permission stays: no secret project is involved.');
		self::assertNotContains(self::$r['permission_not_released']->id, array_column($output['permissions'], 'id'), 'A permission of a secret role is still left out.');
	}

	public function testHashFollowsTheFilteredContent(): void {
		$this->asUser('member');
		$before = GeneralApi::currentUser((object) []);
		$content = $before;
		unset($content['hash']);
		self::assertSame(md5((string) json_encode($content)), $before['hash'], 'The hash is built from the filtered answer.');

		// Unchanged content: 204 with the stored hash.
		$error = null;
		try {
			GeneralApi::currentUser((object) ['hash' => $before['hash']]);
		} catch (AppApiException $e) {
			$error = $e;
		}
		self::assertInstanceOf(AppApiException::class, $error);
		self::assertSame(204, $error->getCode());

		// The project is released: the role shows up and the hash changes.
		$project = self::project('not_released');
		$project->of(false);
		$project->releasetime_start_activate = 0;
		wire('pages')->save($project, ['quiet' => true]);
		try {
			wire('secretPages')->clearCache();
			wire('pages')->uncacheAll();
			$this->asUser('member');
			$after = GeneralApi::currentUser((object) ['hash' => $before['hash']]);
		} finally {
			wire('users')->setCurrentUser(self::superuser());
			$project = self::project('not_released');
			$project->of(false);
			$project->releasetime_start_activate = 1;
			wire('pages')->save($project, ['quiet' => true]);
			wire('secretPages')->clearCache();
		}

		self::assertContains(self::$r['role_not_released']->id, array_column($after['roles'], 'id'));
		self::assertContains(self::$r['permission_not_released']->id, array_column($after['permissions'], 'id'));
		self::assertNotSame($before['hash'], $after['hash']);
	}

	public function testAnswerCarriesLoginAddressAndAdminAccountFlag(): void {
		$cases = [
			'member' => [self::$users['member'], false],
			'editor' => [self::$users['editor'], true],
			'superuser' => [self::superuser(), true],
		];
		foreach ($cases as $who => [$user, $isAdmin]) {
			wire('users')->setCurrentUser(self::reloadUser($user));
			$output = GeneralApi::currentUser((object) []);
			self::assertSame((string) self::reloadUser($user)->email, $output['email'], $who);
			self::assertSame($isAdmin, $output['account_managed_in_admin'], $who);
			self::assertSame(MfAuth::isAdminAccount(self::reloadUser($user)), $output['account_managed_in_admin'], $who);
		}
		self::assertStringStartsWith(self::USER_PREFIX, self::reloadUser(self::$users['member'])->email, 'The instrument: an address of its own.');
	}

	public function testGuestAnswerHasNoRolesPermissionsOrAddress(): void {
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		$output = GeneralApi::currentUser((object) []);

		self::assertSame([
			'id', 'name', 'email', 'contact_email', 'account_managed_in_admin', 'isLoggedIn', 'first_name', 'last_name',
			'nickname', 'birthdate', 'description', 'roles', 'permissions', 'hash',
		], array_keys($output));
		self::assertSame(wire('config')->guestUserPageID, $output['id']);
		self::assertFalse($output['isLoggedIn']);
		self::assertSame('', $output['email']);
		self::assertFalse($output['account_managed_in_admin']);
		self::assertSame([], $output['roles']);
		self::assertSame([], $output['permissions']);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function roleOf(array $output, string $state): array {
		foreach ($output['roles'] as $role) {
			if ($role['id'] === self::$r['role_' . $state]->id) {
				return $role;
			}
		}
		self::fail('Role ' . $state . ' not in the answer.');
	}

	private static function project(string $state): Page {
		return wire('pages')->get('id=' . self::$p[$state]->id . ', include=all');
	}

	private function asUser(string $who): void {
		wire('pages')->uncacheAll();
		wire('users')->setCurrentUser(self::reloadUser(self::$users[$who]));
	}

	private static function reloadUser(User $user): User {
		wire('pages')->uncache($user);

		return wire('users')->get('id=' . $user->id . ', include=all');
	}

	private static function superuser(): User {
		$user = wire('users')->get('roles=superuser, sort=id');
		if (!$user->id) {
			throw new \RuntimeException('The test needs a superuser.');
		}

		return $user;
	}

	/**
	 * @param array<int, string|Page> $roles
	 */
	private static function newUser(string $suffix, array $roles): User {
		$users = wire('users');
		foreach ($users->find('name=' . self::USER_PREFIX . $suffix . ', include=all') as $existing) {
			$users->delete($existing);
		}
		$user = $users->add(self::USER_PREFIX . $suffix);
		$user->of(false);
		$user->email = self::USER_PREFIX . $suffix . '@example.com';
		foreach ($roles as $role) {
			if (!wire('roles')->get(is_string($role) ? $role : $role->id)->id) {
				throw new \RuntimeException('Role ' . (is_string($role) ? $role : $role->id) . ' not found.');
			}
			$user->addRole($role);
		}
		$users->save($user);

		return $users->get('id=' . $user->id);
	}

	private static function cleanUp(): void {
		wire('users')->setCurrentUser(self::superuser());
		foreach (wire('users')->find('name^=' . self::USER_PREFIX . ', include=all') as $user) {
			wire('users')->delete($user);
		}
		Fixtures::deleteSecretProjectRoles();
		Fixtures::deleteSecretPagesTree();
		self::$p = [];
		self::$r = [];
		self::$users = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		wire('pages')->uncacheAll();
		wire('secretPages')->clearCache();
	}
}
