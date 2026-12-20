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
 * `is_public` of the route `performances/{id}`: whether a guest may see the
 * performance (PublicVisibilityService), the same for every viewer. Users who
 * may see a performance of a project that is not released or unpublished
 * get it with `is_public` false; guests and editors without
 * "page-view-not-released" still get 404. Creates its own pages and users
 * and removes them afterwards.
 */
final class PerformanceIsPublicTest extends ApiTestCase {
	private const USER_PREFIX = 'test-fixture-performance-public-';

	/** @var array<string, Page>|null */
	private static ?array $pages = null;

	/** @var array<string, int> */
	private static array $userIds = [];

	protected function setUp(): void {
		parent::setUp();

		if (self::$pages === null) {
			wire('users')->setCurrentUser(self::superuser());
			try {
				self::$pages = Fixtures::createPerformanceTree();
				self::$userIds['editor'] = self::newUser('editor', 'redakteur')->id;
				self::$userIds['previewer'] = self::newUser('previewer', 'project-previewer')->id;
				self::setProjectNoindex();
			} catch (\Throwable $e) {
				self::cleanUp();
				throw $e;
			}
		}
		self::setProjectState('public');
	}

	public static function tearDownAfterClass(): void {
		self::cleanUp();
		parent::tearDownAfterClass();
	}

	public function testPerformanceOfAPublicProjectIsPublic(): void {
		$id = self::$pages['period_cast_a']->id;

		foreach ($this->viewers(['guest', 'editor', 'previewer', 'superuser']) as $who => $headers) {
			$response = $this->apiRequest('GET', 'performances/' . $id, $headers);

			self::assertSame(200, $response['status'], $who . ': ' . substr($response['raw'], 0, 300));
			self::assertSame($id, $response['json']['id'] ?? null, $who);
			self::assertTrue($response['json']['is_public'] ?? null, $who);
		}
	}

	public function testPerformanceOfASecretProjectIsNotPublicForUsersWhoMaySeeIt(): void {
		$id = self::$pages['period_cast_a']->id;

		foreach (['not_released', 'unpublished'] as $state) {
			self::setProjectState($state);

			foreach ($this->viewers(['superuser', 'previewer']) as $who => $headers) {
				$response = $this->apiRequest('GET', 'performances/' . $id, $headers);

				self::assertSame(200, $response['status'], $state . ' ' . $who . ': ' . substr($response['raw'], 0, 300));
				self::assertSame($id, $response['json']['id'] ?? null, $state . ' ' . $who);
				self::assertFalse($response['json']['is_public'] ?? null, $state . ' ' . $who);
			}

			foreach ($this->viewers(['guest', 'editor']) as $who => $headers) {
				$response = $this->apiRequest('GET', 'performances/' . $id, $headers);

				self::assertSame(404, $response['status'], $state . ' ' . $who . ': ' . substr($response['raw'], 0, 300));
				self::assertSame('performance_not_found', $response['json']['errorcode'] ?? null, $state . ' ' . $who);
				self::assertStringNotContainsString('Test Fixture Performance Project', $response['raw'], $state . ' ' . $who);
				self::assertArrayNotHasKey('is_public', (array) $response['json'], $state . ' ' . $who);
			}
		}
	}

	public function testPerformanceWithItsOwnFutureReleaseTimeIsNotPublic(): void {
		$id = self::$pages['period_not_released']->id;

		[$headers] = array_values($this->viewers(['superuser']));
		$response = $this->apiRequest('GET', 'performances/' . $id, $headers);
		self::assertSame(200, $response['status'], substr($response['raw'], 0, 300));
		self::assertFalse($response['json']['is_public'] ?? null);

		self::assertSame(404, $this->apiRequest('GET', 'performances/' . $id)['status']);
	}

	/**
	 * A client that stored the answer of a project in preparation must get
	 * the new answer once the project is released, also when nothing else in
	 * it changes (the project is noindex, so `seo` stays the same).
	 */
	public function testHashChangesWhenThePerformanceBecomesPublic(): void {
		$id = self::$pages['period_cast_a']->id;
		[$headers] = array_values($this->viewers(['superuser']));

		self::setProjectState('not_released');
		$before = $this->apiRequest('GET', 'performances/' . $id, $headers);
		self::assertSame(200, $before['status'], substr($before['raw'], 0, 300));
		self::assertFalse($before['json']['is_public'] ?? null);

		self::setProjectState('public');
		$after = $this->apiRequest('GET', 'performances/' . $id . '?hash=' . $before['json']['hash'], $headers);

		self::assertSame(200, $after['status'], 'The stored answer must not count as unchanged: ' . substr($after['raw'], 0, 300));
		self::assertTrue($after['json']['is_public'] ?? null);
		self::assertSame($before['json']['seo'], $after['json']['seo'], 'Only is_public may differ, or the test proves nothing.');
		$withoutFlag = static fn (array $json): array => array_diff_key($json, ['is_public' => true, 'hash' => true]);
		self::assertSame($withoutFlag($before['json']), $withoutFlag($after['json']), 'Only is_public may differ, or the test proves nothing.');
		self::assertNotSame($before['json']['hash'], $after['json']['hash']);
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
	 * public: published, no release time. not_released: published, release
	 * time in the future. unpublished: unpublished, no release time. Checks
	 * the stored state, since the server reads it from the database.
	 */
	private static function setProjectState(string $state): void {
		$previous = wire('user');
		wire('users')->setCurrentUser(self::superuser());
		try {
			$project = wire('pages')->get('id=' . self::$pages['project']->id . ', include=all');
			$project->of(false);
			if ($state === 'unpublished') {
				$project->addStatus(Page::statusUnpublished);
			} else {
				$project->removeStatus(Page::statusUnpublished);
			}
			$project->releasetime_start_activate = $state === 'not_released' ? 1 : 0;
			$project->releasetime_start = 4102444800;
			wire('pages')->save($project, ['quiet' => true]);
		} finally {
			wire('users')->setCurrentUser($previous);
		}

		$db = wire('database');
		$status = (int) $db->query('SELECT status FROM pages WHERE id=' . (int) self::$pages['project']->id)->fetchColumn();
		self::assertSame($state === 'unpublished', ($status & Page::statusUnpublished) !== 0, 'Project status in the database for ' . $state);
		$active = (int) $db->query('SELECT data FROM field_releasetime_start_activate WHERE pages_id=' . (int) self::$pages['project']->id)->fetchColumn();
		self::assertSame($state === 'not_released' ? 1 : 0, $active, 'Project release time in the database for ' . $state);
	}

	/**
	 * Marks the project noindex, so that `seo.noindex` of its performances
	 * does not change with the release state.
	 */
	private static function setProjectNoindex(): void {
		$project = wire('pages')->get('id=' . self::$pages['project']->id . ', include=all');
		if (!$project->template->hasField('seo')) {
			throw new \RuntimeException('The project template has no seo field.');
		}
		$project->of(false);
		$project->seo->set('robots_noIndex', '1');
		$project->trackChange('seo');
		wire('pages')->save($project, ['quiet' => true]);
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
		Fixtures::deletePerformanceTree();
		foreach (wire('users')->find('name^=' . self::USER_PREFIX . ', include=all') as $user) {
			wire('users')->delete($user);
		}
		self::$pages = null;
		self::$userIds = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}
}
