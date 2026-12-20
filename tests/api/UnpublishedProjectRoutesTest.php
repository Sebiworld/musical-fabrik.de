<?php

declare(strict_types=1);
namespace Tests\Api;

use ProcessWire\Page;
use ProcessWire\User;
use Tests\Support\AccessTokens;
use Tests\Support\ApiTestCase;
use Tests\Support\Fixtures;

use function ProcessWire\wire;

/**
 * An unpublished project (status, no release time) is secret together with
 * its published pages: guests and editors without "page-view-not-released"
 * get neither the pages nor any data of the project from tpage, page-list,
 * project-roles and project-portraits. Superusers and roles with that
 * permission still get the pages. Also covers `is_public` of tpage.
 * Creates its own pages and users and removes them afterwards.
 */
final class UnpublishedProjectRoutesTest extends ApiTestCase {
	private const USER_PREFIX = 'test-fixture-unpublished-routes-';
	private const PROJECT_TITLES = ['Test Fixture Release Project', 'Test Fixture Sec Project'];
	private const INFO_IMAGE = 'test-fixture-unpublished-routes-info.jpg';

	/** @var array<string, Page>|null */
	private static ?array $release = null;

	/** @var array<string, Page>|null */
	private static ?array $sec = null;

	/** @var array<string, int> */
	private static array $userIds = [];

	protected function setUp(): void {
		parent::setUp();

		if (self::$release === null) {
			wire('users')->setCurrentUser(self::superuser());
			try {
				self::$release = Fixtures::createReleaseTree();
				self::$sec = Fixtures::createGuestVisibilityTree();
				Fixtures::addGeneratedImage(self::$release['info'], 'main_image', self::INFO_IMAGE, 300, 200);
				self::$userIds['editor'] = self::newUser('editor', 'redakteur')->id;
				self::$userIds['previewer'] = self::newUser('previewer', 'project-previewer')->id;
				self::setProjectsUnpublished(true);
				self::assertProjectsUnpublishedInDatabase();
				$this->assertProjectsUnpublishedAtTheServer();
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

	public function testGuestsAndEditorsGetNoPageOfTheUnpublishedProject(): void {
		$routes = [];
		foreach ($this->subpages() as $key => $page) {
			$routes[] = 'tpage/' . $page->id;
			$routes[] = 'tpage/' . trim($page->path, '/');
			$routes[] = 'page-list/items/' . $page->id;
		}
		$routes[] = 'project-roles/' . self::$sec['roles_container']->id;

		foreach ($this->viewers(['guest', 'editor']) as $who => $headers) {
			foreach ($routes as $route) {
				$response = $this->apiRequest('GET', $route, $headers);

				self::assertSame(404, $response['status'], $who . ' ' . $route . ': ' . substr($response['raw'], 0, 300));
				self::assertNoProjectData($response['raw'], $who . ' ' . $route);
			}
		}
	}

	public function testListsLeaveOutPagesOfTheUnpublishedProject(): void {
		$lists = [
			'page-list/items?templates=article&limit=500' => [self::$release['article']->id],
			'page-list/items?templates=gallery&limit=500' => [self::$release['gallery']->id],
			'page-list/items?templates=event&limit=500' => [self::$release['event']->id, self::$sec['event']->id],
		];

		foreach ($this->viewers(['guest', 'editor']) as $who => $headers) {
			foreach ($lists as $route => $ids) {
				$response = $this->apiRequest('GET', $route, $headers);

				self::assertSame(200, $response['status'], $who . ' ' . $route);
				foreach ($ids as $id) {
					self::assertDoesNotMatchRegularExpression('/"id":\s*' . $id . '\b/', $response['raw'], $who . ' ' . $route);
				}
				self::assertNoProjectData($response['raw'], $who . ' ' . $route);
			}
		}
	}

	public function testPortraitOfTheUnpublishedProjectIsLeftOut(): void {
		$portrait = self::$sec['portrait_visible'];

		foreach ($this->viewers(['guest', 'editor']) as $who => $headers) {
			$response = $this->apiRequest('GET', 'project-portraits?ids=' . $portrait->id, $headers);

			self::assertSame(200, $response['status'], $who);
			self::assertSame([], $response['json']['portraits'] ?? null, $who);
			self::assertNoProjectData($response['raw'], $who);
		}
	}

	public function testUsersWhoMaySeeUnreleasedPagesGetThem(): void {
		foreach ($this->viewers(['superuser', 'previewer']) as $who => $headers) {
			foreach ($this->subpages() as $key => $page) {
				$response = $this->apiRequest('GET', 'tpage/' . $page->id, $headers);

				self::assertSame(200, $response['status'], $who . ' ' . $key . ': ' . substr($response['raw'], 0, 300));
				if ($page->template->name === 'event') {
					// The template file of events renders nothing, tpage only sends the hash.
					continue;
				}
				self::assertSame($page->id, $response['json']['id'] ?? null, $who . ' ' . $key);
				self::assertFalse($response['json']['is_public'] ?? null, $who . ' ' . $key);
			}

			$roles = $this->apiRequest('GET', 'project-roles/' . self::$sec['roles_container']->id, $headers);
			self::assertSame(200, $roles['status'], $who . ' project-roles');
		}
	}

	public function testFileOfAPageOfTheUnpublishedProject(): void {
		$path = 'file/' . self::$release['info']->id . '?file=' . self::INFO_IMAGE . '&v=abc123';

		foreach ($this->viewers(['guest', 'editor']) as $who => $headers) {
			$response = $this->apiRequest('GET', $path, $headers);

			self::assertSame(404, $response['status'], $who);
			self::assertSame('not_found_exception', $response['json']['errorcode'] ?? null, $who);
		}

		foreach ($this->viewers(['superuser', 'previewer']) as $who => $headers) {
			$response = $this->apiRequest('GET', $path, $headers);

			self::assertSame(200, $response['status'], $who . ': ' . substr($response['raw'], 0, 300));
			self::assertSame('private, no-store', $response['headers']['cache-control'] ?? null, $who);
		}
	}

	public function testPublicPageIsPublic(): void {
		foreach ($this->viewers(['guest', 'superuser']) as $who => $headers) {
			$response = $this->apiRequest('GET', 'tpage/' . self::$release['control']->id, $headers);

			self::assertSame(200, $response['status'], $who);
			self::assertFalse($response['json']['locked'] ?? null, $who);
			self::assertTrue($response['json']['is_public'] ?? null, $who);
		}
	}

	public function testPageOfAProjectWithFutureReleaseTimeIsNotPublic(): void {
		self::setProjectsUnpublished(false);
		try {
			$page = self::$release['info'];
			[$headers] = array_values($this->viewers(['superuser']));
			$response = $this->apiRequest('GET', 'tpage/' . $page->id, $headers);

			self::assertSame(200, $response['status'], substr($response['raw'], 0, 300));
			self::assertFalse($response['json']['is_public'] ?? null);

			$guest = $this->apiRequest('GET', 'tpage/' . $page->id);
			self::assertSame(404, $guest['status']);
		} finally {
			self::setProjectsUnpublished(true);
		}
	}

	public function testPasswordLockedPageIsNotPublic(): void {
		$page = self::$sec['locked'];

		$guest = $this->apiRequest('GET', 'tpage/' . $page->id);
		self::assertSame(200, $guest['status']);
		self::assertTrue($guest['json']['locked'] ?? null);
		self::assertFalse($guest['json']['is_public'] ?? null);

		[$headers] = array_values($this->viewers(['superuser']));
		$superuser = $this->apiRequest('GET', 'tpage/' . $page->id, $headers);
		self::assertSame(200, $superuser['status']);
		self::assertFalse($superuser['json']['locked'] ?? null);
		self::assertFalse($superuser['json']['is_public'] ?? null);
	}

	private static function assertNoProjectData(string $raw, string $message): void {
		$body = str_replace('\/', '/', $raw);
		foreach (self::PROJECT_TITLES as $title) {
			self::assertStringNotContainsString($title, $body, $message);
		}
		foreach ([self::$release['project'], self::$sec['project']] as $project) {
			self::assertStringNotContainsString('/' . $project->name . '/', $body, $message);
			self::assertDoesNotMatchRegularExpression('/"id":\s*' . $project->id . '\b/', $body, $message);
		}
		self::assertStringNotContainsString(pathinfo(Fixtures::RELEASE_PROJECT_IMAGE, PATHINFO_FILENAME), $body, $message);
	}

	/**
	 * Published pages below the two unpublished test projects.
	 *
	 * @return array<string, Page>
	 */
	private function subpages(): array {
		return [
			'info' => self::$release['info'],
			'article' => self::$release['article'],
			'gallery' => self::$release['gallery'],
			'event' => self::$release['event'],
			'role' => self::$sec['role'],
			'roles_container' => self::$sec['roles_container'],
			'event (second project)' => self::$sec['event'],
		];
	}

	/**
	 * Request headers by viewer: guest (API key only), editor (role
	 * redakteur), previewer (role project-previewer), superuser.
	 *
	 * @param string[] $who
	 * @return array<string, string[]>
	 */
	private function viewers(array $who): array {
		$headers = [];
		foreach ($who as $key) {
			$headers[$key] = match ($key) {
				'guest' => [],
				'superuser' => [AccessTokens::authorizationHeader(AccessTokens::superuserId())],
				default => [AccessTokens::authorizationHeader(self::$userIds[$key])],
			};
		}

		return $headers;
	}

	/**
	 * true: both projects unpublished, without release time. false: published,
	 * the release project with its release time in the future again.
	 */
	private static function setProjectsUnpublished(bool $unpublished): void {
		$previous = wire('user');
		wire('users')->setCurrentUser(self::superuser());
		try {
			foreach ([self::$release['project'], self::$sec['project']] as $project) {
				$project = wire('pages')->get('id=' . $project->id . ', include=all');
				$project->of(false);
				if ($unpublished) {
					$project->addStatus(Page::statusUnpublished);
					$project->releasetime_start_activate = 0;
				} else {
					$project->removeStatus(Page::statusUnpublished);
					$project->releasetime_start_activate = $project->id === self::$release['project']->id ? 1 : 0;
				}
				wire('pages')->save($project, ['quiet' => true]);
			}
		} finally {
			wire('users')->setCurrentUser($previous);
		}
	}

	/**
	 * The server reads the projects from the database, not from the memory of
	 * this process: both must be unpublished there, without release time.
	 */
	private static function assertProjectsUnpublishedInDatabase(): void {
		$db = wire('database');
		foreach ([self::$release['project'], self::$sec['project']] as $project) {
			$status = (int) $db->query('SELECT status FROM pages WHERE id=' . (int) $project->id)->fetchColumn();
			self::assertNotSame(0, $status & Page::statusUnpublished, 'Project ' . $project->id . ' must be unpublished in the database.');
			$active = $db->query('SELECT data FROM field_releasetime_start_activate WHERE pages_id=' . (int) $project->id)->fetchColumn();
			self::assertNotSame(1, (int) $active, 'Project ' . $project->id . ' must have no active release time in the database.');
		}
	}

	/**
	 * The server itself: the projects exist for a superuser, are not public
	 * and stay hidden from guests.
	 */
	private function assertProjectsUnpublishedAtTheServer(): void {
		[$headers] = array_values($this->viewers(['superuser']));
		foreach ([self::$release['project'], self::$sec['project']] as $project) {
			$superuser = $this->apiRequest('GET', 'tpage/' . $project->id, $headers);
			self::assertSame(200, $superuser['status'], 'Project ' . $project->id . ' for a superuser');
			self::assertSame($project->id, $superuser['json']['id'] ?? null, 'Project ' . $project->id . ' for a superuser');
			self::assertFalse($superuser['json']['is_public'] ?? null, 'Project ' . $project->id . ' must not be public.');
			self::assertSame(404, $this->apiRequest('GET', 'tpage/' . $project->id)['status'], 'Project ' . $project->id . ' for guests');
		}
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
		foreach ($users->find('name=' . self::USER_PREFIX . $suffix . ', include=all') as $existing) {
			$users->delete($existing);
		}
		$user = $users->add(self::USER_PREFIX . $suffix);
		$user->of(false);
		$user->addRole($role);
		$users->save($user);

		return $user;
	}

	private static function cleanUp(): void {
		wire('users')->setCurrentUser(self::superuser());
		AccessTokens::deleteAll();
		Fixtures::deleteReleaseTree();
		Fixtures::deleteGuestVisibilityTree();
		foreach (wire('users')->find('name^=' . self::USER_PREFIX . ', include=all') as $user) {
			wire('users')->delete($user);
		}
		self::$release = null;
		self::$sec = null;
		self::$userIds = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}
}
