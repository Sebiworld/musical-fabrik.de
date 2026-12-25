<?php

declare(strict_types=1);
namespace Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use ProcessWire\Page;
use Tests\Support\AccessTokens;
use Tests\Support\ApiTestCase;
use Tests\Support\Fixtures;
use Tests\Support\SiteClient;

use function ProcessWire\wire;

/**
 * Tags named like a project that is not released, on public pages: the API
 * names them only to users who may see the project, and filters by them as by
 * a tag that does not exist. In the admin, editors see a placeholder, and
 * saving the page keeps the tag. Other tags stay as they are. Creates its own
 * pages and users and removes them afterwards.
 */
final class SecretTagsTest extends ApiTestCase {
	private const USER_PREFIX = 'test-fixture-secret-tags-';
	private const SECRET_STATES = ['not_released', 'unpublished'];

	/** @var array<string, Page>|null */
	private static ?array $p = null;

	private static ?SiteClient $editor = null;

	private static int $previewerId = 0;

	protected function setUp(): void {
		parent::setUp();

		wire('users')->setCurrentUser(wire('users')->get('roles=superuser, sort=id'));
		if (self::$p === null) {
			try {
				Fixtures::deleteUsers(self::USER_PREFIX);
				$p = Fixtures::createSecretPagesTree();
				self::$p = $p + Fixtures::createTaggedPages($p);
				foreach (['article', 'default_page', 'event', 'gallery'] as $template) {
					foreach (['not_released', 'unpublished', 'other'] as $tag) {
						Fixtures::addStoredReference(self::$p[$template], 'tags', self::$p['tag_' . $tag]);
					}
				}
				self::$editor = Fixtures::createAdminClient(self::USER_PREFIX . 'editor', ['redakteur']);
				Fixtures::createAdminClient(self::USER_PREFIX . 'previewer', ['project-previewer']);
				self::$previewerId = (int) wire('users')->get('name=' . self::USER_PREFIX . 'previewer')->id;
			} catch (\Throwable $e) {
				self::cleanUp();
				throw $e;
			}
		}
	}

	protected function tearDown(): void {
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		parent::tearDown();
	}

	public static function tearDownAfterClass(): void {
		self::cleanUp();
		parent::tearDownAfterClass();
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function templates(): array {
		// The API names no tags of events.
		return ['article' => ['article', true], 'default page' => ['default_page', true], 'event' => ['event', false], 'gallery' => ['gallery', true]];
	}

	#[DataProvider('templates')]
	public function testPagesNameTheTagOnlyToUsersWhoMaySeeTheProject(string $template, bool $namesTags): void {
		$page = self::$p[$template];

		foreach (['tpage/' . $page->id, 'tpage' . $page->path] as $route) {
			$guest = $this->apiRequest('GET', $route);
			self::assertSame(200, $guest['status'], substr($guest['raw'], 0, 300));
			$tags = array_column($guest['json']['tags'] ?? [], 'id');
			sort($tags);
			self::assertSame($namesTags ? [self::$p['tag_public']->id, self::$p['tag_other']->id] : [], $tags, 'guest, ' . $route);
			foreach (self::SECRET_STATES as $state) {
				self::assertStringNotContainsString(Fixtures::SECRET_PROJECT_TITLES[$state], $guest['raw'], 'guest, ' . $route);
				self::assertStringNotContainsString(self::$p[$state]->name, $guest['raw'], 'guest, ' . $route);
			}
		}

		$previewer = $this->apiRequest('GET', 'tpage/' . $page->id, [AccessTokens::authorizationHeader(self::$previewerId)]);
		self::assertSame(200, $previewer['status'], substr($previewer['raw'], 0, 300));
		self::assertSame($namesTags, in_array(self::$p['tag_not_released']->id, array_column($previewer['json']['tags'] ?? [], 'id'), true), 'previewer');
	}

	/**
	 * Lists filtered by tags: the pages below the project, and its events.
	 */
	public function testListsAreNotFilteredByTheTagForGuests(): void {
		$project = self::$p['public'];
		$lists = [
			'articles' => ['page-list/items/' . $project->id . '?templates=article&', 'items', self::$p['article']->id],
			'galleries' => ['page-list/items/' . $project->id . '?templates=gallery&', 'items', self::$p['gallery']->id],
			'events' => ['tpage/' . self::$p['event']->parent->id . '?', 'events', self::$p['event']->id],
		];
		foreach ($lists as $label => [$route, $key, $pageId]) {
			$ids = function (string $tag, array $headers = []) use ($route, $key): array {
				$response = $this->apiRequest('GET', $route . http_build_query(['tags' => $tag]), $headers);
				self::assertSame(200, $response['status'], substr($response['raw'], 0, 300));
				self::assertArrayHasKey($key, $response['json']);
				foreach ($headers === [] ? self::SECRET_STATES : [] as $state) {
					self::assertStringNotContainsString(Fixtures::SECRET_PROJECT_TITLES[$state], $response['raw'], $route);
				}

				return array_column($response['json'][$key], 'id');
			};
			$other = self::$p['tag_other'];
			foreach ([(string) $other->id, $other->name, '99999999,' . $other->id] as $filter) {
				self::assertContains($pageId, $ids($filter), $label . ', ' . $filter);
			}
			self::assertSame([], $ids('no-such-tag'), $label);
			foreach (self::SECRET_STATES as $state) {
				$tag = self::$p['tag_' . $state];
				foreach ([(string) $tag->id, $tag->id . ',' . $tag->id, $tag->name, $tag->path] as $filter) {
					self::assertSame([], $ids($filter), $label . ', guest, ' . $filter);
				}
				foreach (['id' => '99999999', 'name' => 'no-such-tag', 'path' => self::$p['tag_other']->parent->path . 'no-such-tag/'] as $kind => $unknown) {
					$hidden = $kind === 'id' ? $tag->id : $tag->$kind;
					self::assertSame($ids($unknown . ',' . $other->$kind), $ids($hidden . ',' . $other->$kind), $label . ', guest, two tags by ' . $kind);
				}
			}
			self::assertContains($pageId, $ids(self::$p['tag_not_released']->name, [AccessTokens::authorizationHeader(self::$previewerId)]), $label . ', previewer');
		}
	}

	/**
	 * The answer to a filter does not depend on whether there is a project
	 * that is not released.
	 */
	public function testAFilterIsAnsweredAlikeWithAndWithoutASecretProject(): void {
		$other = self::$p['tag_other'];
		$public = self::$p['tag_public'];
		$secret = self::$p['tag_not_released'];
		$filters = [
			'no-such-tag,' . $other->name, $other->name . ',no-such-tag', 'no-such-tag,' . $other->id, '99999999,' . $other->id,
			'/no-such-tag/,' . $other->path, $other->id . ',' . $public->name, $other->name, 'no-such-tag', ', ' . $other->id,
		];
		$answers = function (array $filters): array {
			$project = self::$p['public'];
			$answers = [];
			foreach (['page-list/items/' . $project->id . '?templates=article&', 'tpage/' . self::$p['event']->parent->id . '?'] as $route) {
				foreach ($filters as $filter) {
					foreach (['tags' => ['tags' => $filter], 'tags[]' => ['tags' => [$filter]]] as $form => $query) {
						$response = $this->apiRequest('GET', $route . http_build_query($query));
						$answers[$route . $form . '=' . $filter] = $response['status'] === 200 ? array_column($response['json']['items'] ?? $response['json']['events'], 'id') : ['status', $response['status']];
					}
				}
			}

			return $answers;
		};

		$with = $answers($filters);
		self::assertSame([], array_merge(...array_values($answers([(string) $secret->id]))), 'secret');
		$restore = $this->releaseAllProjects();
		try {
			self::assertNotContains([], $answers([(string) $secret->id]), 'released');
			self::assertSame($answers($filters), $with);
		} finally {
			$restore();
		}
		self::assertSame([], array_merge(...array_values($answers([(string) $secret->id]))), 'secret again');
	}

	/**
	 * Releases every project directly in the database and returns the way
	 * back, which also runs when the process ends early.
	 */
	private function releaseAllProjects(): callable {
		$database = wire('database');
		wire('secretPages')->clearCache();
		$ids = implode(',', wire('secretPages')->getSecretProjectIds());
		$status = $database->query("SELECT id, status FROM pages WHERE id IN ($ids)")->fetchAll(\PDO::FETCH_KEY_PAIR);
		$active = $database->query("SELECT pages_id, data FROM field_releasetime_start_activate WHERE pages_id IN ($ids)")->fetchAll(\PDO::FETCH_KEY_PAIR);
		$restore = function () use ($database, &$status, &$active): void {
			foreach ($status as $id => $value) {
				$database->prepare('UPDATE pages SET status=:value WHERE id=:id')->execute([':value' => $value, ':id' => $id]);
			}
			foreach ($active as $id => $value) {
				$database->prepare('UPDATE field_releasetime_start_activate SET data=:value WHERE pages_id=:id')->execute([':value' => $value, ':id' => $id]);
			}
			$status = $active = [];
		};
		register_shutdown_function($restore);
		$database->exec('UPDATE pages SET status=status & ~' . Page::statusUnpublished . " WHERE id IN ($ids)");
		$database->exec("UPDATE field_releasetime_start_activate SET data=0 WHERE pages_id IN ($ids)");

		return $restore;
	}

	public function testEditorsKeepTheTagWhenTheySaveThePage(): void {
		$page = self::$p['default_page'];
		$path = '/redaktion/page/edit/?id=' . $page->id;
		$before = $this->storedTags($page);
		self::assertContains(self::$p['tag_not_released']->id, $before);

		$form = self::$editor->request($path);
		self::assertSame(200, $form['status']);
		$this->assertNoSecretTitle($form['raw'], 'form');
		self::assertTrue(str_contains(html_entity_decode($form['raw']), wire('secretPages')->getPlaceholderLabel()), 'placeholder');

		$fields = $this->formFields($form['raw']);
		self::assertArrayHasKey('title', $fields);
		$fields['title'] = 'Test Fixture Secret Info Saved';
		$fields['submit_save'] = '1';
		$saved = self::$editor->request($path, [], http_build_query($fields));

		self::assertSame(200, $saved['status']);
		$this->assertNoSecretTitle($saved['raw'], 'after the save');
		$title = wire('database')->query('SELECT data FROM field_title WHERE pages_id=' . (int) $page->id)->fetchColumn();
		self::assertSame('Test Fixture Secret Info Saved', $title, 'The page was saved.');
		self::assertSame($before, $this->storedTags($page));
	}

	public function testFiltersAndSearchesOfEditorsDoNotNameTheTag(): void {
		$lister = '/redaktion/page/lister/';
		$ajax = ['X-Requested-With: XMLHttpRequest'];
		self::assertSame(200, self::$editor->request($lister)['status']);
		$answers = [
			'filter' => self::$editor->request($lister . '?InputfieldSelector=opval&name=filters&field=tags', $ajax)['raw'],
			'search' => self::$editor->request('/redaktion/page/search/for?template=tag&include=all&title%25=Test+Fixture+Secret&get=title', $ajax)['raw'],
			'list' => self::$editor->request($lister, $ajax, http_build_query(['render_results' => 1, 'filters' => 'id=' . self::$p['article']->id, 'sort' => 'name', 'columns' => ['title', 'tags'], 'reset_total' => 1]))['raw'],
		];
		foreach ($answers as $label => $raw) {
			self::assertTrue(str_contains(html_entity_decode($raw), (string) self::$p['tag_other']->title), $label);
			$this->assertNoSecretTitle($raw, $label);
		}
	}

	private function assertNoSecretTitle(string $raw, string $message): void {
		foreach (self::SECRET_STATES as $state) {
			self::assertFalse(str_contains(html_entity_decode($raw), Fixtures::SECRET_PROJECT_TITLES[$state]), $message . ', title of ' . $state);
			self::assertFalse(str_contains($raw, self::$p[$state]->name), $message . ', name of ' . $state);
		}
	}

	/**
	 * @return int[]
	 */
	private function storedTags(Page $page): array {
		$ids = array_map('intval', wire('database')->query('SELECT data FROM field_tags WHERE pages_id=' . (int) $page->id)->fetchAll(\PDO::FETCH_COLUMN));
		sort($ids);

		return $ids;
	}

	/**
	 * Values of the edit form, as a browser would send them.
	 *
	 * @return array<string, string>
	 */
	private function formFields(string $raw): array {
		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="UTF-8">' . $raw);
		$form = $document->getElementById('ProcessPageEdit');
		self::assertNotNull($form);

		$fields = [];
		$add = function (string $name, string $value) use (&$fields): void {
			if (str_ends_with($name, '[]')) {
				$name = substr($name, 0, -2) . '[' . count(array_filter(array_keys($fields), fn ($key) => str_starts_with((string) $key, substr($name, 0, -1)))) . ']';
			}
			$fields[$name] = $value;
		};
		foreach ($form->getElementsByTagName('input') as $input) {
			$type = strtolower($input->getAttribute('type'));
			if ($input->getAttribute('name') === '' || $input->hasAttribute('disabled') || in_array($type, ['submit', 'button', 'file', 'image'], true)
				|| (in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('checked'))) {
				continue;
			}
			$add($input->getAttribute('name'), $input->getAttribute('value'));
		}
		foreach ($form->getElementsByTagName('textarea') as $textarea) {
			$add($textarea->getAttribute('name'), $textarea->textContent);
		}
		foreach ($form->getElementsByTagName('select') as $select) {
			foreach ($select->getElementsByTagName('option') as $option) {
				if ($option->hasAttribute('selected') && $select->getAttribute('name') !== '') {
					$add($select->getAttribute('name'), $option->getAttribute('value'));
				}
			}
		}

		return $fields;
	}

	private static function cleanUp(): void {
		wire('users')->setCurrentUser(wire('users')->get('roles=superuser, sort=id'));
		Fixtures::deleteSecretPagesTree();
		Fixtures::deleteUsers(self::USER_PREFIX);
		AccessTokens::deleteAll();
		self::$p = null;
		self::$editor = null;
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}
}
