<?php

declare(strict_types=1);
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ProcessWire\Page;
use ProcessWire\User;
use Tests\Support\Fixtures;

use function ProcessWire\wire;

/**
 * Pages below an unpublished project are not viewable, although they are
 * published themselves, for guests and editors without the permission
 * "page-view-not-released". Superusers and roles with that permission still
 * see them. A project with a release time in the future stays hidden the
 * same way, a released one is visible for everybody. Other unpublished
 * parents (e.g. a parent role) do not hide their published children.
 */
final class UnpublishedParentVisibilityTest extends TestCase {
	private const USER_PREFIX = 'test-fixture-unpublished-parent-';
	private const PERMISSION = 'page-view-not-released';

	/** @var array<string, Page> */
	private static array $release = [];

	/** @var array<string, Page> */
	private static array $sec = [];

	/** @var array<string, User> */
	private static array $users = [];

	public static function setUpBeforeClass(): void {
		wire('users')->setCurrentUser(self::superuser());
		try {
			self::$release = Fixtures::createReleaseTree();
			self::$sec = Fixtures::createGuestVisibilityTree();
			self::$users['editor'] = self::newUser('editor', 'redakteur');
			self::$users['previewer'] = self::newUser('previewer', 'project-previewer');
			self::$sec['parent_role'] = self::newRole(self::$sec['roles_container'], 'parent-role', true);
			self::$sec['child_role'] = self::newRole(self::$sec['parent_role'], 'child-role', false);
		} catch (\Throwable $e) {
			self::cleanUp();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void {
		self::cleanUp();
	}

	protected function tearDown(): void {
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}

	public function testTestUsersHaveTheExpectedPermissions(): void {
		$editor = self::$users['editor'];
		self::assertFalse($editor->isSuperuser());
		self::assertTrue($editor->hasPermission('page-edit'), 'The editor must be able to edit pages.');
		self::assertFalse($editor->hasPermission(self::PERMISSION), 'The editor must not see pages that are not released.');

		$previewer = self::$users['previewer'];
		self::assertFalse($previewer->isSuperuser());
		self::assertTrue($previewer->hasPermission(self::PERMISSION));
	}

	public function testPublishedPagesOfAnUnpublishedProjectAreHidden(): void {
		self::setProjectState('unpublished');

		foreach (self::subpages() as $key => $page) {
			self::assertFalse($page->isUnpublished(), $key . ' must be published itself.');
			self::assertTrue($page->closest('template=project')->isUnpublished(), $key . ': the project must be unpublished.');
		}
		self::assertVisibility(['guest' => false, 'editor' => false, 'previewer' => true, 'superuser' => true]);
	}

	public function testUserPassedToViewableDecides(): void {
		self::setProjectState('unpublished');
		wire('users')->setCurrentUser(self::superuser());

		foreach (self::subpages() as $key => $page) {
			self::assertFalse($page->viewable(self::$users['editor']), $key . ' for the editor');
			self::assertTrue($page->viewable(self::$users['previewer']), $key . ' for the previewer');
		}

		wire('users')->setCurrentUser(self::$users['editor']);
		foreach (self::subpages() as $key => $page) {
			self::assertTrue($page->viewable(self::$users['previewer']), $key . ' for the previewer, asked by the editor');
		}
	}

	public function testPagesOfAProjectWithFutureReleaseTimeStayHidden(): void {
		self::setProjectState('not_released');

		self::assertVisibility(['guest' => false, 'editor' => false, 'previewer' => true, 'superuser' => true]);
	}

	public function testPagesOfAReleasedProjectAreVisible(): void {
		self::setProjectState('released');

		self::assertVisibility(['guest' => true, 'editor' => true, 'previewer' => true, 'superuser' => true]);
	}

	public function testUnpublishedParentRoleOnlyHidesItselfInAPublishedProject(): void {
		self::setProjectState('released');
		$parent = wire('pages')->get('id=' . self::$sec['parent_role']->id . ', include=all');
		$child = wire('pages')->get('id=' . self::$sec['child_role']->id . ', include=all');
		self::assertTrue($parent->isUnpublished(), 'The parent role must be unpublished.');
		self::assertFalse($child->isUnpublished(), 'The child role must be published.');

		foreach (['guest', 'editor'] as $who) {
			wire('users')->setCurrentUser(self::user($who));
			self::assertTrue($child->viewable(), 'child role as ' . $who);
		}
		// Only its own status hides the parent role (editors who may edit it
		// see it, as in ProcessWire).
		wire('users')->setCurrentUser(self::user('guest'));
		self::assertFalse($parent->viewable(), 'parent role as guest');
	}

	public function testRoleBelowAnUnpublishedParentRoleIsHiddenInAnUnpublishedProject(): void {
		self::setProjectState('unpublished');
		$child = wire('pages')->get('id=' . self::$sec['child_role']->id . ', include=all');

		foreach (['guest' => false, 'editor' => false, 'previewer' => true, 'superuser' => true] as $who => $viewable) {
			wire('users')->setCurrentUser(self::user($who));
			self::assertSame($viewable, $child->viewable(), 'child role as ' . $who);
		}
	}

	/**
	 * @param array<string, bool> $expected viewable() by user key
	 */
	private static function assertVisibility(array $expected): void {
		foreach ($expected as $who => $viewable) {
			wire('users')->setCurrentUser(self::user($who));
			foreach (self::subpages() as $key => $page) {
				self::assertSame($viewable, $page->viewable(), $key . ' as ' . $who);
			}
		}
	}

	/**
	 * Published pages below the two test projects, loaded again.
	 *
	 * @return array<string, Page>
	 */
	private static function subpages(): array {
		$pages = [
			'info' => self::$release['info'],
			'article' => self::$release['article'],
			'gallery' => self::$release['gallery'],
			'event' => self::$release['event'],
			'role' => self::$sec['role'],
			'roles_container' => self::$sec['roles_container'],
			'event (second project)' => self::$sec['event'],
		];

		return array_map(fn (Page $page) => wire('pages')->get('id=' . $page->id . ', include=all'), $pages);
	}

	/**
	 * Puts both test projects into one state:
	 * - unpublished: status unpublished, no release time
	 * - not_released: published, release time in the future
	 * - released: published, no release time
	 */
	private static function setProjectState(string $state): void {
		$previous = wire('user');
		wire('users')->setCurrentUser(self::superuser());
		try {
			foreach ([self::$release['project'], self::$sec['project']] as $project) {
				$project = wire('pages')->get('id=' . $project->id . ', include=all');
				$project->of(false);
				if ($state === 'unpublished') {
					$project->addStatus(Page::statusUnpublished);
				} else {
					$project->removeStatus(Page::statusUnpublished);
				}
				$project->releasetime_start_activate = $state === 'not_released' ? 1 : 0;
				$project->releasetime_start = 4102444800;
				wire('pages')->save($project, ['quiet' => true]);
			}
		} finally {
			wire('users')->setCurrentUser($previous);
		}

		$twack = wire('modules')->get('Twack');
		$twack->getService('EventsService')->clearVisibilityCache();
		$twack->getService('ProjectRolesService')->clearVisibilityCache();
		wire('pages')->uncacheAll();
	}

	private static function user(string $who): User {
		return match ($who) {
			'guest' => wire('users')->getGuestUser(),
			'superuser' => self::superuser(),
			default => self::$users[$who],
		};
	}

	private static function superuser(): User {
		$user = wire('users')->get('roles=superuser, sort=id');
		if (!$user->id) {
			throw new \RuntimeException('The test needs a superuser.');
		}

		return $user;
	}

	private static function newUser(string $suffix, string $role): User {
		if (!wire('roles')->get($role)->id) {
			throw new \RuntimeException('Role ' . $role . ' not found.');
		}
		$users = wire('users');
		// Leftovers of an aborted earlier run.
		foreach ($users->find('name=' . self::USER_PREFIX . $suffix . ', include=all') as $existing) {
			$users->delete($existing);
		}
		$user = $users->add(self::USER_PREFIX . $suffix);
		$user->of(false);
		$user->addRole($role);
		$users->save($user);

		return $users->get('id=' . $user->id);
	}

	/**
	 * A project_role below $parent. The name prefix of the guest visibility
	 * tree removes it together with that tree.
	 */
	private static function newRole(Page $parent, string $suffix, bool $unpublished): Page {
		$role = new Page();
		$role->template = 'project_role';
		$role->parent = $parent;
		$role->name = Fixtures::GUEST_PREFIX . $suffix;
		$role->title = 'Test Role ' . $suffix;
		$role->of(false);
		if ($unpublished) {
			$role->addStatus(Page::statusUnpublished);
		}
		wire('pages')->save($role, ['quiet' => true]);

		return $role;
	}

	private static function cleanUp(): void {
		wire('users')->setCurrentUser(self::superuser());
		Fixtures::deleteReleaseTree();
		Fixtures::deleteGuestVisibilityTree();
		foreach (wire('users')->find('name^=' . self::USER_PREFIX . ', include=all') as $user) {
			wire('users')->delete($user);
		}
		self::$release = [];
		self::$sec = [];
		self::$users = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		wire('pages')->uncacheAll();
	}
}
