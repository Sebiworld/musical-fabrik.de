<?php

declare(strict_types=1);
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ProcessWire\Page;
use ProcessWire\User;
use Tests\Support\Fixtures;

use function ProcessWire\wire;

/**
 * Performances of an unpublished project (status, no release time): users
 * who may see secret projects (SecretPages, superuser or
 * "page-view-not-released") get them like performances of a project with a
 * future release time, everybody else does not. Output built for everyone
 * (sitemap, link preview, guest search of the next performance) stays
 * without them, also when such a user triggers it. Creates its own pages
 * and users and removes them afterwards.
 */
final class PerformanceOfUnpublishedProjectTest extends TestCase {
	private const USER_PREFIX = 'test-fixture-performance-unpublished-';

	/** @var array<string, Page> */
	private static array $pages = [];

	/** @var array<string, int> */
	private static array $userIds = [];

	private mixed $noindex;

	public static function setUpBeforeClass(): void {
		require_once wire('config')->paths->AppApi . 'classes/AppApiHelper.php';
		try {
			self::$pages = Fixtures::createPerformanceTree();
			self::$userIds['editor'] = self::newUser('editor', 'redakteur')->id;
			self::$userIds['previewer'] = self::newUser('previewer', 'project-previewer')->id;
		} catch (\Throwable $e) {
			self::cleanUp();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void {
		self::cleanUp();
	}

	protected function setUp(): void {
		$this->noindex = wire('config')->noindex;
		self::setProjectUnpublished(true);
	}

	protected function tearDown(): void {
		wire('config')->noindex = $this->noindex;
		self::setCurrentUser('guest');
		wire('twack')->disableAjaxResponse();
	}

	public function testOnlyUsersWhoMaySeeSecretProjectsGetThePerformance(): void {
		$id = self::$pages['period_cast_a']->id;

		foreach (['superuser' => true, 'previewer' => true, 'editor' => false, 'guest' => false] as $who => $expected) {
			self::setCurrentUser($who);
			$page = $this->performances()->getPublicPerformancePage($id);

			if ($expected) {
				self::assertInstanceOf(Page::class, $page, $who);
				self::assertSame($id, $page->id, $who);
			} else {
				self::assertNull($page, $who);
			}
			self::assertFalse(wire('modules')->get('Twack')->getService('PublicVisibilityService')->isPublicPage(self::page('period_cast_a')), $who . ': not public');
		}
	}

	public function testSitemapOfAPreviewerLeavesOutThePerformance(): void {
		wire('config')->noindex = false;
		$seo = wire('modules')->get('Twack')->getService('SeoService');
		$url = $seo->getPerformanceUrl(self::page('period_cast_a'));
		self::setCurrentUser('previewer');

		$locs = array_map(fn ($item) => $item->loc, $seo->getPerformanceSitemapItems());
		self::setProjectUnpublished(false);
		$publishedLocs = array_map(fn ($item) => $item->loc, $seo->getPerformanceSitemapItems());

		self::assertNotContains($url, $locs);
		self::assertContains($url, $publishedLocs, 'Once published, the performance is expected in the sitemap.');
		self::assertSame(self::$userIds['previewer'], wire('user')->id, 'The current user must be restored.');
	}

	public function testLinkPreviewOfAPreviewerIsNotFound(): void {
		$preview = wire('modules')->get('Twack')->getService('LinkPreviewService');
		$path = self::page('project')->path . 'vorstellungen/' . self::$pages['period_cast_a']->id . '/';
		self::setCurrentUser('previewer');

		self::assertNull($preview->getPreview($path));
		self::setProjectUnpublished(false);
		self::assertIsArray($preview->getPreview($path), 'Once published, the preview is expected.');
	}

	public function testNextPerformanceOfGuestsAndEditorsLeavesOutThePerformance(): void {
		$period = self::page('period_cast_a');
		// One day before the beginning, no admission has begun yet.
		$now = (int) $period->getUnformatted('datetime_from') - 86400;
		$periodIds = [];
		foreach (self::$pages as $key => $page) {
			if (str_starts_with($key, 'period_')) {
				$periodIds[] = $page->id;
			}
		}

		foreach (['guest', 'editor'] as $who) {
			self::setCurrentUser($who);
			$found = $this->performances()->findCurrentAndNextPerformances(null, $now);
			foreach ($found as $key => $page) {
				self::assertNotContains($page instanceof Page ? $page->id : null, $periodIds, $who . ' ' . $key);
			}
		}

		self::setProjectUnpublished(false);
		self::setCurrentUser('guest');
		$published = $this->performances()->findCurrentAndNextPerformances(null, $now);
		self::assertSame($period->id, $published['next'] instanceof Page ? $published['next']->id : null, 'Once published, the performance is expected as next.');
	}

	public function testNextPerformanceOfAPreviewerIncludesThePerformance(): void {
		$period = self::page('period_cast_a');
		// One day before the beginning, no admission has begun yet.
		$now = (int) $period->getUnformatted('datetime_from') - 86400;

		self::setCurrentUser('previewer');
		$found = $this->performances()->findCurrentAndNextPerformances(null, $now);

		self::assertSame($period->id, $found['next'] instanceof Page ? $found['next']->id : null);
	}

	public function testNextPerformanceSummaryTellsWhetherGuestsMaySeeIt(): void {
		$period = self::page('period_cast_a');
		// One day before the beginning, no admission has begun yet.
		$now = (int) $period->getUnformatted('datetime_from') - 86400;
		$summaryOf = function (string $who) use ($now): ?array {
			self::setCurrentUser($who);
			$summary = $this->performances()->getNextPerformancesAjax(null, $now);

			return $summary['next'] ?? null;
		};

		foreach (['superuser', 'previewer'] as $who) {
			$next = $summaryOf($who);
			self::assertIsArray($next, $who . ': unpublished project');
			self::assertSame($period->id, $next['id'], $who);
			self::assertFalse($next['is_public'], $who . ': unpublished project');
			self::assertSame('is_public', array_key_last($next), $who . ': last key');
		}
		self::assertNotSame($period->id, $summaryOf('guest')['id'] ?? null, 'guest: unpublished project');

		// Release time not reached.
		self::setProjectUnpublished(false);
		$project = self::page('project');
		$project->of(false);
		$project->releasetime_start_activate = 1;
		$project->releasetime_start = 4102444800;
		wire('pages')->save($project, ['quiet' => true]);
		wire('secretPages')->clearCache();
		try {
			foreach (['superuser', 'previewer'] as $who) {
				$next = $summaryOf($who);
				self::assertIsArray($next, $who . ': release time not reached');
				self::assertSame($period->id, $next['id'], $who);
				self::assertFalse($next['is_public'], $who . ': release time not reached');
			}
			self::assertNotSame($period->id, $summaryOf('guest')['id'] ?? null, 'guest: release time not reached');
		} finally {
			$project = self::page('project');
			$project->of(false);
			$project->releasetime_start_activate = 0;
			$project->releasetime_start = null;
			wire('pages')->save($project, ['quiet' => true]);
			wire('secretPages')->clearCache();
			wire('pages')->uncacheAll();
		}

		self::assertTrue($summaryOf('guest')['is_public'] ?? null, 'guest: public project');
	}

	private function performances(): object {
		return wire('modules')->get('Twack')->getService('PerformancesService');
	}

	private static function page(string $key): Page {
		return wire('pages')->get('id=' . self::$pages[$key]->id . ', include=all');
	}

	private static function setCurrentUser(string $who): void {
		$users = wire('users');
		$user = match ($who) {
			'guest' => $users->getGuestUser(),
			'superuser' => $users->get('roles=superuser, sort=id'),
			default => $users->get('id=' . self::$userIds[$who]),
		};
		if (!$user->id) {
			throw new \RuntimeException('Test user ' . $who . ' not found.');
		}
		$users->setCurrentUser($user);
		// Finds are kept per selector, not per user.
		wire('pages')->uncacheAll();
	}

	private static function setProjectUnpublished(bool $unpublished): void {
		$project = self::page('project');
		$project->of(false);
		if ($unpublished) {
			$project->addStatus(Page::statusUnpublished);
		} else {
			$project->removeStatus(Page::statusUnpublished);
		}
		wire('pages')->save($project, ['quiet' => true]);
		wire('secretPages')->clearCache();
		wire('pages')->uncacheAll();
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
		Fixtures::deletePerformanceTree();
		foreach (wire('users')->find('name^=' . self::USER_PREFIX . ', include=all') as $user) {
			wire('users')->delete($user);
		}
		self::$pages = [];
		self::$userIds = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}
}
