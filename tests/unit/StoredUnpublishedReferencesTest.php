<?php

declare(strict_types=1);
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ProcessWire\Page;
use ProcessWire\User;
use Tests\Support\Fixtures;

use function ProcessWire\wire;

/**
 * ProcessWire loads page reference fields without unpublished pages, unless
 * the field allows them. A save of such a field keeps the unpublished pages
 * stored in the database, also for superusers; the value of the field stays
 * without them.
 */
final class StoredUnpublishedReferencesTest extends TestCase {
	/** @var array<string, Page> */
	private static array $p = [];

	public static function setUpBeforeClass(): void {
		wire('users')->setCurrentUser(self::superuser());
		try {
			self::$p = Fixtures::createUnpublishedReferencesTree();
		} catch (\Throwable $e) {
			Fixtures::deleteUnpublishedReferencesTree();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void {
		wire('users')->setCurrentUser(self::superuser());
		Fixtures::deleteUnpublishedReferencesTree();
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}

	protected function setUp(): void {
		wire('users')->setCurrentUser(self::superuser());
		wire('pages')->uncacheAll();
	}

	public function testAMultiPageFieldKeepsItsUnpublishedPages(): void {
		self::assertFalse((bool) wire('fields')->get('seasons')->get('allowUnpub'), 'The field does not allow unpublished pages.');
		$this->save('event', 'seasons', [self::$p['published'], self::$p['unpublished']]);
		self::assertSame([self::$p['published']->id, self::$p['unpublished']->id], $this->stored('event', 'seasons'), 'precondition: both stored');

		// ProcessWire loads the field without the unpublished page.
		$event = self::reload(self::$p['event']);
		self::assertSame([self::$p['published']->id], self::ids($event->getUnformatted('seasons')), 'loaded value');

		// Another page is added and saved: the unpublished page stays stored, at its place.
		$this->save('event', 'seasons', [self::$p['published'], self::$p['other']]);
		self::assertSame([self::$p['published']->id, self::$p['unpublished']->id, self::$p['other']->id], $this->stored('event', 'seasons'));

		// The value stays without it.
		$event = self::reload(self::$p['event']);
		self::assertSame([self::$p['published']->id, self::$p['other']->id], self::ids($event->getUnformatted('seasons')));
		$event->of(true);
		self::assertSame([self::$p['published']->id, self::$p['other']->id], self::ids($event->get('seasons')), 'formatted value');

		// Removing the visible pages keeps it too.
		$this->save('event', 'seasons', []);
		self::assertSame([self::$p['unpublished']->id], $this->stored('event', 'seasons'));
	}

	public function testASinglePageFieldKeepsItsUnpublishedPageUntilAnotherOneIsChosen(): void {
		$this->save('project', 'page_reference', self::$p['unpublished']);
		self::assertSame([self::$p['unpublished']->id], $this->stored('project', 'page_reference'), 'precondition');
		self::assertSame(0, (int) self::reload(self::$p['project'])->getUnformatted('page_reference')->id, 'loaded value');

		$this->save('project', 'page_reference', null);
		self::assertSame([self::$p['unpublished']->id], $this->stored('project', 'page_reference'), 'saved empty');

		$this->save('project', 'page_reference', self::$p['other']);
		self::assertSame([self::$p['other']->id], $this->stored('project', 'page_reference'), 'another page replaces it');
	}

	/**
	 * Sets the field of a fixture page and saves it.
	 *
	 * @param Page|Page[]|null $value
	 */
	private function save(string $key, string $field, Page|array|null $value): void {
		$page = self::reload(self::$p[$key]);
		$page->of(false);
		if (is_array($value)) {
			$items = $page->get($field);
			$items->removeAll();
			foreach ($value as $item) {
				$items->add($item);
			}
			$page->set($field, $items);
		} else {
			$page->set($field, $value);
		}
		$page->trackChange($field);
		wire('pages')->save($page, ['quiet' => true]);
		wire('pages')->uncacheAll();
	}

	/**
	 * @return int[] ids stored in the database, in their order
	 */
	private function stored(string $key, string $field): array {
		$table = wire('fields')->get($field)->getTable();
		$rows = wire('database')->query('SELECT data FROM `' . $table . '` WHERE pages_id=' . (int) self::$p[$key]->id . ' ORDER BY sort')->fetchAll(\PDO::FETCH_COLUMN);

		return array_map('intval', $rows);
	}

	/**
	 * @return int[]
	 */
	private static function ids(mixed $value): array {
		return $value instanceof \ProcessWire\PageArray ? array_values(array_map('intval', $value->explode('id'))) : [];
	}

	private static function reload(Page $page): Page {
		return wire('pages')->get('id=' . $page->id . ', include=all');
	}

	private static function superuser(): User {
		$user = wire('users')->get('roles=superuser, sort=id');
		if (!$user->id) {
			throw new \RuntimeException('The test needs a superuser.');
		}

		return $user;
	}
}
