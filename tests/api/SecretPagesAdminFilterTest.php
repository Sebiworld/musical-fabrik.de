<?php

declare(strict_types=1);
namespace Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use ProcessWire\Page;
use ProcessWire\User;
use Tests\Support\ApiTestCase;
use Tests\Support\Fixtures;
use Tests\Support\SiteClient;

use function ProcessWire\wire;

/**
 * Filters of the page search in the admin, asked over HTTP like the browser
 * does: the options and the title search of page reference fields leave out
 * projects that are not released or unpublished, their pages and their tags,
 * for editors without "page-view-not-released". Roles and permissions of these
 * projects are left out as well, also in conditions of accounts that manage
 * users. Users with the permission get them. Creates its own pages, roles and
 * users and removes them afterwards.
 */
final class SecretPagesAdminFilterTest extends ApiTestCase {
	private const USER_PREFIX = 'test-fixture-secret-filter-';
	private const SECRET_STATES = ['not_released', 'unpublished'];
	private const LISTER_PATH = '/redaktion/page/lister/';
	private const USERS_PATH = '/redaktion/access/users/';

	/** @var array<string, Page>|null */
	private static ?array $p = null;

	/** @var array<string, Page> roles and permissions of the projects */
	private static array $r = [];

	/** @var array<string, SiteClient> */
	private static array $clients = [];

	protected function setUp(): void {
		parent::setUp();

		if (self::$p === null) {
			wire('users')->setCurrentUser(self::superuser());
			try {
				Fixtures::ensureAlertFields();
				Fixtures::deleteUsers(self::USER_PREFIX);
				self::$p = Fixtures::createSecretPagesTree();
				self::$r = Fixtures::createSecretProjectRoles(self::$p);
				$manage = ['page-view', 'page-edit', 'page-lister', 'user-admin', 'user-admin-all'];
				self::newRole('manager', $manage);
				self::newRole('seer', [...$manage, 'page-view-not-released']);
				self::$clients['editor'] = Fixtures::createAdminClient(self::USER_PREFIX . 'editor', ['redakteur']);
				self::$clients['previewer'] = Fixtures::createAdminClient(self::USER_PREFIX . 'previewer', ['redakteur', 'project-previewer']);
				// These accounts manage users.
				self::$clients['manager'] = Fixtures::createAdminClient(self::USER_PREFIX . 'manager', [self::USER_PREFIX . 'manager']);
				self::$clients['seer'] = Fixtures::createAdminClient(self::USER_PREFIX . 'seer', [self::USER_PREFIX . 'seer']);
				$member = wire('users')->add(self::USER_PREFIX . 'member');
				$member->of(false);
				foreach (['not_released', 'unpublished', 'public'] as $state) {
					$member->addRole(self::$r['role_' . $state]);
				}
				wire('users')->save($member);
				self::$p['member'] = $member;
			} catch (\Throwable $e) {
				self::cleanUp();
				throw $e;
			}
		}
	}

	public static function tearDownAfterClass(): void {
		self::cleanUp();
		parent::tearDownAfterClass();
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function pageFilters(): array {
		return [
			'tags' => ['tags'],
			'project' => ['project'],
			'project of an alert' => [Fixtures::ALERT_PROJECT_FIELD],
		];
	}

	#[DataProvider('pageFilters')]
	public function testFilterOptionsNameNoSecretProject(string $field): void {
		$editor = $this->filterRequest('editor', 'opval', $field);
		self::assertStringContainsString('<select', $editor);
		$this->assertNoSecretPage($editor, 'editor');
		self::assertStringContainsString(Fixtures::SECRET_PROJECT_TITLES['public'], $editor, 'editor');

		$previewer = $this->filterRequest('previewer', 'opval', $field);
		self::assertStringContainsString(Fixtures::SECRET_PROJECT_TITLES['not_released'], $previewer, 'previewer');
		self::assertStringContainsString(Fixtures::SECRET_PROJECT_TITLES['public'], $previewer, 'previewer');
	}

	public function testTitleSearchOfAFilterFindsNoSecretPage(): void {
		$secretIds = $this->ids(self::SECRET_STATES);
		$publicIds = $this->ids(['public']);

		$editor = $this->titleSearch('editor', 'Test Fixture Secret');
		self::assertSame([], array_values(array_intersect($editor['ids'], $secretIds)), 'editor');
		self::assertSame($publicIds, array_values(array_intersect($publicIds, $editor['ids'])), 'editor, public pages');
		$this->assertNoSecretPage($editor['raw'], 'editor');

		$previewer = $this->titleSearch('previewer', 'Test Fixture Secret');
		$notReleasedIds = $this->ids(['not_released']);
		self::assertSame($notReleasedIds, array_values(array_intersect($notReleasedIds, $previewer['ids'])), 'previewer');

		foreach (self::SECRET_STATES as $state) {
			self::assertSame([], $this->titleSearch('editor', Fixtures::SECRET_PROJECT_TITLES[$state])['ids'], 'editor, whole title, ' . $state);
		}
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function roleFilters(): array {
		return [
			'roles' => ['roles', 'role_'],
			'roles of a reference' => ['authors.roles', 'role_'],
			'permissions' => ['permissions', 'permission_'],
			'permissions of roles' => ['roles.permissions', 'permission_'],
		];
	}

	#[DataProvider('roleFilters')]
	public function testFilterOptionsNameNoRoleOrPermissionOfASecretProject(string $field, string $key): void {
		foreach (['editor' => 'previewer', 'manager' => 'seer'] as $who => $control) {
			$output = $this->filterRequest($who, 'opval', $field);
			$this->assertNoSecretPage($output, $who);
			foreach (self::SECRET_STATES as $state) {
				self::assertStringNotContainsString(self::$r[$key . $state]->name, $output, $who . ', ' . $state);
				self::assertDoesNotMatchRegularExpression($this->option(self::$r[$key . $state]), $output, $who . ', ' . $state);
			}
			self::assertMatchesRegularExpression($this->option(self::$r[$key . 'public']), $output, $who . ', public');
			if ($key === 'permission_') {
				self::assertDoesNotMatchRegularExpression($this->option(self::$r['permission_loose']), $output, $who . ', permission that no role grants');
				self::assertMatchesRegularExpression($this->option(self::$r['permission_shared']), $output, $who . ', permission of a public project as well');
			}

			$output = $this->filterRequest($control, 'opval', $field);
			foreach (self::SECRET_STATES as $state) {
				self::assertMatchesRegularExpression($this->option(self::$r[$key . $state]), $output, $control . ', ' . $state);
			}
		}
	}

	/**
	 * The list of the users gives no information about roles and permissions
	 * of secret projects: a condition about them matches nothing.
	 */
	public function testConditionsAboutARoleOrPermissionOfASecretProjectMatchNothing(): void {
		$conditions = fn (string $state): array => [
			'role' => ['roles={role}', self::$r['role_' . $state]->id],
			'name of a role' => ['roles.name^={role}', self::$r['role_' . $state]->name],
			'title of a role' => ['roles.title="{role}"', self::$r['role_' . $state]->title],
			'permission of a role' => ['roles.permissions={role}', self::$r['permission_' . $state]->id],
			'name of a permission' => ['roles.permissions.name={role}', self::$r['permission_' . $state]->name],
		];
		$finds = function (string $who, array $condition): bool {
			$selector = 'template=user, name=' . self::$p['member']->name . ', ' . str_replace('{role}', (string) $condition[1], $condition[0]);

			return str_contains($this->userList($who, $selector), 'page' . self::$p['member']->id);
		};
		foreach (self::SECRET_STATES as $state) {
			foreach ($conditions($state) as $label => $condition) {
				self::assertFalse($finds('manager', $condition), 'manager, ' . $label . ', ' . $state);
				self::assertTrue($finds('seer', $condition), 'seer, ' . $label . ', ' . $state);
			}
		}
		foreach ($conditions('public') as $label => $condition) {
			self::assertTrue($finds('manager', $condition), 'manager, ' . $label . ', public');
		}
	}

	/**
	 * Pattern of an option of a filter for the page.
	 */
	private function option(Page $page): string {
		return '/<option[^>]*value=[\'"]?' . $page->id . '\b/';
	}

	/**
	 * Rows of the list of the users for a condition.
	 */
	private function userList(string $who, string $condition): string {
		$response = self::$clients[$who]->request(
			self::USERS_PATH,
			['X-Requested-With: XMLHttpRequest'],
			http_build_query(['render_results' => 1, 'filters' => $condition, 'sort' => 'name', 'columns' => ['name'], 'reset_total' => 1])
		);
		self::assertSame(200, $response['status'], $who . ', ' . $condition);
		self::assertStringContainsString('lister_headline', $response['raw'], $who . ', ' . $condition);

		return $response['raw'];
	}

	/**
	 * Answer of the filter script for one field.
	 */
	private function filterRequest(string $who, string $action, string $field, string $query = ''): string {
		$client = self::$clients[$who];
		$path = in_array($who, ['manager', 'seer'], true) ? self::USERS_PATH : self::LISTER_PATH;
		// The page of the search prepares the filters in the session.
		$page = $client->request($path);
		self::assertSame(200, $page['status'], $who . ' may use the page search');

		$response = $client->request(
			$path . '?' . http_build_query(array_filter(['InputfieldSelector' => $action, 'name' => 'filters', 'field' => $field, 'q' => $query])),
			['X-Requested-With: XMLHttpRequest']
		);
		self::assertSame(200, $response['status'], $who . ', ' . $field);

		return $response['raw'];
	}

	/**
	 * Pages that the title search of a page reference filter offers.
	 *
	 * @return array{ids: int[], raw: string}
	 */
	private function titleSearch(string $who, string $query): array {
		$raw = $this->filterRequest($who, 'autocomplete', 'portraits', $query);
		$json = json_decode($raw, true);
		self::assertSame(1, $json['status'] ?? null, $who . ': ' . substr($raw, 0, 300));

		return ['ids' => array_map(fn (array $item) => (int) $item['value'], $json['items']), 'raw' => (string) json_encode($json['items'])];
	}

	private function assertNoSecretPage(string $output, string $message): void {
		foreach (self::SECRET_STATES as $state) {
			self::assertStringNotContainsString(Fixtures::SECRET_PROJECT_TITLES[$state], $output, $message);
			self::assertStringNotContainsString(self::$p[$state]->name, $output, $message);
			self::assertDoesNotMatchRegularExpression('/value=[\'"]?' . self::$p[$state]->id . '\b/', $output, $message);
		}
	}

	/**
	 * Ids of the project, its page, article and portrait.
	 *
	 * @param string[] $states
	 * @return int[]
	 */
	private function ids(array $states): array {
		$ids = [];
		foreach ($states as $state) {
			foreach (['', '_info', '_article', '_portrait'] as $suffix) {
				$ids[] = self::$p[$state . $suffix]->id;
			}
		}

		return $ids;
	}

	/**
	 * @param string[] $permissions
	 */
	private static function newRole(string $suffix, array $permissions): void {
		$roles = wire('roles');
		$role = $roles->add(self::USER_PREFIX . $suffix);
		$role->of(false);
		foreach ($permissions as $name) {
			if (!wire('permissions')->get($name)->id) {
				throw new \RuntimeException('Permission ' . $name . ' not found.');
			}
			$role->addPermission($name);
		}
		$roles->save($role);
	}

	private static function superuser(): User {
		$user = wire('users')->get('roles=superuser, sort=id');
		if (!$user->id) {
			throw new \RuntimeException('The test needs a superuser.');
		}

		return $user;
	}

	private static function cleanUp(): void {
		wire('users')->setCurrentUser(self::superuser());
		Fixtures::deleteUsers(self::USER_PREFIX);
		foreach (wire('roles')->find('name^=' . self::USER_PREFIX . ', include=all') as $role) {
			wire('roles')->delete($role);
		}
		Fixtures::deleteSecretProjectRoles();
		Fixtures::deleteSecretPagesTree();
		self::$p = null;
		self::$r = [];
		self::$clients = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}
}
