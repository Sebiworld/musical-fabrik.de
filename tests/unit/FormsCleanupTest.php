<?php

declare(strict_types=1);
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ProcessWire\HookEvent;
use ProcessWire\Page;
use ProcessWire\User;
use Tests\Support\Fixtures;

use function ProcessWire\wire;

/**
 * The cleanup of form entries (LazyCron, every two days) removes entries
 * older than two weeks from forms containers with cleanup on, whoever's
 * request it runs in: also for guests and editors, and also below projects
 * that are not released yet. cleanup() runs unchanged, but a hook on
 * Page::delete skips every page outside the test containers, so entries of
 * other containers in the test database stay untouched.
 */
final class FormsCleanupTest extends TestCase {
	private const USER_PREFIX = 'test-fixture-forms-cleanup-user-';

	/** @var array<string, Page> */
	private static array $p = [];

	private static ?User $editor = null;

	private ?Page $previousPage = null;

	public static function setUpBeforeClass(): void {
		wire('users')->setCurrentUser(self::superuser());
		$users = wire('users');
		foreach ($users->find('name^=' . self::USER_PREFIX . ', include=all') as $existing) {
			$users->delete($existing);
		}
		$user = $users->add(self::USER_PREFIX . 'editor');
		$user->of(false);
		$user->addRole('redakteur');
		$users->save($user);
		self::$editor = $users->get('id=' . $user->id);
	}

	public static function tearDownAfterClass(): void {
		wire('users')->setCurrentUser(self::superuser());
		Fixtures::deleteFormsCleanupTree();
		foreach (wire('users')->find('name^=' . self::USER_PREFIX . ', include=all') as $user) {
			wire('users')->delete($user);
		}
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}

	protected function setUp(): void {
		$this->previousPage = wire('page');
		wire('users')->setCurrentUser(self::superuser());
		self::$p = Fixtures::createFormsCleanupTree();
		wire('pages')->uncacheAll();
	}

	protected function tearDown(): void {
		wire()->wire('page', $this->previousPage);
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function viewers(): array {
		return ['editor in the admin' => ['editor'], 'guest' => ['guest']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('viewers')]
	public function testOldEntriesAreRemovedWhoeverRunsTheCleanup(string $who): void {
		$db = wire('database');
		foreach (['not_released', 'public'] as $state) {
			$created = (int) $db->query('SELECT UNIX_TIMESTAMP(created) FROM pages WHERE id=' . (int) self::$p[$state . '_old']->id)->fetchColumn();
			self::assertLessThan(strtotime('-2 weeks'), $created, 'precondition: old entry of ' . $state);
		}
		self::assertTrue(wire('secretPages')->isSecretProject(self::$p['not_released']), 'precondition: secret project');

		if ($who === 'editor') {
			wire('users')->setCurrentUser(self::$editor);
			wire()->wire('page', wire('pages')->get((int) wire('config')->adminRootPageID));
		} else {
			wire('users')->setCurrentUser(wire('users')->getGuestUser());
			wire()->wire('page', wire('pages')->get('/'));
		}
		wire('pages')->uncacheAll();
		$ownContainerIds = [self::$p['not_released_container']->id, self::$p['public_container']->id];
		$hookId = wire()->addHookBefore('Page::delete', function (HookEvent $event) use ($ownContainerIds): void {
			if (!in_array($event->object->parent_id, $ownContainerIds, true)) {
				$event->replace = true;
				$event->return = false;
			}
		});
		try {
			wire('modules')->get('SebiMusicalFabrikFunctions')->cleanup(new HookEvent());
		} finally {
			wire()->removeHook($hookId);
		}

		foreach (['not_released', 'public'] as $state) {
			self::assertSame(0, (int) $db->query('SELECT COUNT(*) FROM pages WHERE id=' . (int) self::$p[$state . '_old']->id)->fetchColumn(), $who . ': old entry of ' . $state);
			self::assertSame(1, (int) $db->query('SELECT COUNT(*) FROM pages WHERE id=' . (int) self::$p[$state . '_new']->id)->fetchColumn(), $who . ': new entry of ' . $state);
		}
	}

	private static function superuser(): User {
		$user = wire('users')->get('roles=superuser, sort=id');
		if (!$user->id) {
			throw new \RuntimeException('The test needs a superuser.');
		}

		return $user;
	}
}
