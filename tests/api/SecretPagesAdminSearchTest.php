<?php

declare(strict_types=1);
namespace Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use ProcessWire\Page;
use Tests\Support\ApiTestCase;
use Tests\Support\Fixtures;
use Tests\Support\SiteClient;

use function ProcessWire\wire;

/**
 * Searches with own conditions in the admin (preview of the filters, Lister,
 * page search), over HTTP: for editors without "page-view-not-released" a
 * condition about a secret page has the same result as a condition nothing
 * matches. Users with the permission get the secret pages, and editors find
 * public pages and other unpublished pages. Creates its own pages and users
 * and removes them afterwards.
 */
final class SecretPagesAdminSearchTest extends ApiTestCase {
	private const USER_PREFIX = 'test-fixture-secret-search-';
	private const SECRET_STATES = ['not_released', 'unpublished'];
	private const LISTER_PATH = '/redaktion/page/lister/';
	private const SEARCH_PATH = '/redaktion/page/search/';

	/** @var array<string, Page>|null */
	private static ?array $p = null;

	/** @var array<string, SiteClient> */
	private static array $clients = [];

	protected function setUp(): void {
		parent::setUp();

		wire('users')->setCurrentUser(wire('users')->get('roles=superuser, sort=id'));
		if (self::$p === null) {
			try {
				self::$p = Fixtures::createSecretPagesTree();
				foreach (array_keys(Fixtures::SECRET_PROJECT_TITLES) as $state) {
					// Saving the article gives it the tag of its project.
					self::$p[$state . '_article']->save();
				}
				foreach (['editor' => ['redakteur'], 'previewer' => ['redakteur', 'project-previewer'], 'superuser' => ['superuser']] as $who => $roles) {
					self::$clients[$who] = Fixtures::createAdminClient(self::USER_PREFIX . $who, $roles);
					// The Lister prepares the filters in the session.
					self::assertSame(200, self::$clients[$who]->request(self::LISTER_PATH)['status'], $who);
				}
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
	 * Conditions with values of a project (see fill()), as pair: one that
	 * matches the project or a page of it, and one that matches nothing.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function conditions(): array {
		return [
			'title' => ['template=project, title^="{title}"', 'template=project, title^="{title}q"'],
			'title, all pages' => ['template=project, title^="{title}", include=all', 'template=project, title^="{title}q", include=all'],
			'title, without access check' => ['template=project, title^="{title}", check_access=0', 'template=project, title^="{title}q", check_access=0'],
			'title, by status' => ['template=project, title^="{title}", status<20000, include=all', 'template=project, title^="{title}q", status<20000, include=all'],
			'name' => ['template=project, name^={name}, include=all', 'template=project, name^={name}q, include=all'],
			'pages below' => ['has_parent={id}, include=all', 'has_parent=99999999, include=all'],
			'tag' => ['template=tag, title="{full}", include=all', 'template=tag, title="{full}q", include=all'],
			'reference by title' => ['id={public}, page_reference.title^="{title}"', 'id={public}, page_reference.title^="{title}q"'],
			'reference by another title' => ['id={public}, page_reference.title!="{full}"', 'id={public}, page_reference.title!="{full}q"'],
			'reference by name' => ['id={public}, page_reference={name}', 'id={public}, page_reference={name}q'],
			'reference by order of the name' => ['id={public}, page_reference.name<zzz', 'id={public}, page_reference.name<aaa'],
			'reference by status' => ['id={public}, page_reference.status>=1', 'id={public}, page_reference.status>=99999'],
			'reference by path' => ['id={public}, page_reference={path}', 'id={public}, page_reference={path}q/'],
			'number of references' => ['id={public}, page_reference.count=1', 'id={public}, page_reference.count=2'],
			'alternatives' => ['id={public}, (page_reference.title^="{title}"), (id=99999999)', 'id={public}, (page_reference.title^="{title}q"), (id=99999999)'],
			'child by name' => ['id={container}, children.name^={name}', 'id={container}, children.name^={name}q'],
			'child by id' => ['id={container}, children.id={id}', 'id={container}, children.id=99999999'],
			'child by title' => ['id={container}, children.title="{full}", include=all', 'id={container}, children.title="{full}q", include=all'],
			'not below a path' => ['id={public}, has_parent!={path}', 'id={public}, has_parent!={path}q/'],
		];
	}

	#[DataProvider('conditions')]
	public function testAConditionAboutASecretPageMatchesNothingForEditors(string $matching, string $other): void {
		foreach (self::SECRET_STATES as $state) {
			Fixtures::storePageReference(self::$p['public'], self::$p[$state]);
			[$first, $second] = [$this->fill($matching, $state), $this->fill($other, $state)];

			$this->assertNoPreview('editor', $first);
			$this->assertNoPreview('editor', $second);
			self::assertSame($this->lister('editor', $second), $this->lister('editor', $first), 'Lister, editor, ' . $state);
		}

		// Control: the condition works for users who may see the project.
		Fixtures::storePageReference(self::$p['public'], self::$p['not_released']);
		$results = [];
		foreach (['matching' => $matching, 'other' => $other] as $key => $condition) {
			$condition = $this->fill($condition, 'not_released');
			$results[$key] = $this->preview('superuser', $condition);
		}
		self::assertNotSame($results['other'], $results['matching'], 'preview, superuser');
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function searches(): array {
		return [
			'title' => ['for?template=project&include=all&check_access=0&title^={title}', 'for?template=project&include=all&check_access=0&title^={title}q'],
			'reference by title' => ['for?id={public}&page_reference-title^={title}', 'for?id={public}&page_reference-title^={title}q'],
			'child by name' => ['for?id={container}&children-name^={name}', 'for?id={container}&children-name^={name}q'],
			'child by id' => ['for?id={container}&children-id={id}', 'for?id={container}&children-id=99999999'],
			'quick search' => ['live/?q={full}', 'live/?q={full}q'],
			'quick search, reference by title' => ['live/?q=page_reference.title={full}', 'live/?q=page_reference.title={full}q'],
		];
	}

	#[DataProvider('searches')]
	public function testThePageSearchFindsNothingAboutASecretPageForEditors(string $matching, string $other): void {
		foreach (self::SECRET_STATES as $state) {
			Fixtures::storePageReference(self::$p['public'], self::$p[$state]);
			foreach (['as JSON' => ['X-Requested-With: XMLHttpRequest'], 'as page' => []] as $type => $headers) {
				if ($headers === [] && !str_starts_with($matching, 'live/')) {
					continue;
				}
				self::assertSame(
					$this->pageSearch('editor', $this->fill($other, $state, true), $headers),
					$this->pageSearch('editor', $this->fill($matching, $state, true), $headers),
					'editor, ' . $state . ', ' . $type
				);
			}
		}

		Fixtures::storePageReference(self::$p['public'], self::$p['not_released']);
		self::assertNotSame(
			$this->pageSearch('previewer', $this->fill($other, 'not_released', true), ['X-Requested-With: XMLHttpRequest']),
			$this->pageSearch('previewer', $this->fill($matching, 'not_released', true), ['X-Requested-With: XMLHttpRequest']),
			'previewer'
		);
	}

	/**
	 * A reference to a secret page counts like an empty one when the list is
	 * sorted by it.
	 */
	public function testTheOrderOfAListDoesNotDependOnASecretPage(): void {
		$titles = fn (string $who, string $sort): array => $this->listedTitles($who, 'template=project, include=unpublished', $sort);
		foreach (['-page_reference.title', 'page_reference.title', '-page_reference', '-page_reference.name', 'page_reference.created'] as $sort) {
			Fixtures::storePageReference(self::$p['public'], null);
			$without = $titles('editor', $sort);
			self::assertContains(Fixtures::SECRET_PROJECT_TITLES['public'], $without);
			foreach (self::SECRET_STATES as $state) {
				Fixtures::storePageReference(self::$p['public'], self::$p[$state]);
				self::assertSame($without, $titles('editor', $sort), $sort . ', ' . $state);
			}
		}

		// Control: a reference the user may see changes the order.
		Fixtures::storePageReference(self::$p['public'], null);
		$without = $titles('previewer', '-page_reference.title');
		Fixtures::storePageReference(self::$p['public'], self::$p['not_released']);
		self::assertNotSame($without, $titles('previewer', '-page_reference.title'), 'previewer');
	}

	public function testEditorsFindPublicPagesAndOtherUnpublishedPages(): void {
		$article = self::$p['public_article'];
		$article->of(false);
		$article->addStatus(Page::statusUnpublished);
		$article->save();
		Fixtures::storePageReference(self::$p['public'], self::$p['public_info']);
		$name = Fixtures::SECRET_PREFIX;

		foreach (['editor', 'previewer', 'superuser'] as $who) {
			$conditions = [
				'title of the public project' => 'template=project, title="' . Fixtures::SECRET_PROJECT_TITLES['public'] . '"',
				'unpublished article' => 'template=article, name=' . $article->name . ', include=unpublished',
				'unpublished article by status' => 'template=article, name=' . $article->name . ', status>=2048, include=all',
				'reference' => 'template=project, id=' . self::$p['public']->id . ', page_reference.title="Test Fixture Secret Info"',
				'child' => 'id=' . self::$p['public']->id . ', template=project, children.name=' . self::$p['public_info']->name,
				'tag' => 'template=tag, title="' . Fixtures::SECRET_PROJECT_TITLES['public'] . '"',
			];
			foreach ($conditions as $label => $condition) {
				if ($who === 'superuser') {
					self::assertSame(1, $this->preview($who, $condition), $who . ', preview, ' . $label);
				} else {
					$this->assertNoPreview($who, $condition);
				}
				$found = match ($label) {
					// For these users the Lister leaves out unpublished pages, the page tree has their own ones.
					'unpublished article', 'unpublished article by status' => $who === 'superuser' ? [$article->id] : [],
					'tag' => [wire('pages')->get($condition . ', include=all')->id],
					default => [self::$p['public']->id],
				};
				self::assertSame($found, $this->lister($who, $condition), $who . ', Lister, ' . $label);
			}
			$article->createdUser = wire('users')->get('name=' . self::USER_PREFIX . $who);
			wire('pages')->save($article, ['quiet' => true]);
			$children = json_decode(self::$clients[$who]->request('/redaktion/page/list/?id=' . $article->parent->id . '&render=JSON&start=0', ['X-Requested-With: XMLHttpRequest'])['raw'], true)['children'] ?? [];
			self::assertContains($article->id, array_column($children, 'id'), $who . ', page tree, own unpublished article');
			self::assertSame([self::$p['public_portrait']->id], $this->lister($who, 'template=portrait, name=' . self::$p['public_portrait']->name), $who . ', Lister, portrait');
		}

		$projects = 'template=project, name^=' . $name . ', include=all';
		self::assertSame([self::$p['public']->id], $this->lister('editor', $projects), 'editor');
		self::assertEqualsCanonicalizing([self::$p['public']->id, self::$p['not_released']->id], $this->lister('previewer', $projects), 'previewer');
		self::assertSame(3, $this->preview('superuser', $projects), 'superuser');
		self::assertSame([$article->id], $this->lister('superuser', $conditions['unpublished article']), 'superuser, Lister, unpublished article');
		self::assertCount(3, $this->lister('superuser', 'template=project, name^=' . $name . ', include=all'), 'superuser, Lister');
	}

	/**
	 * Fills in values of the project of a state: a part of the title, ...
	 */
	private function fill(string $condition, string $state, bool $forUrl = false): string {
		$project = self::$p[$state];
		$values = [
			'{title}' => substr(Fixtures::SECRET_PROJECT_TITLES[$state], 0, -3),
			'{full}' => Fixtures::SECRET_PROJECT_TITLES[$state],
			'{name}' => $project->name,
			'{path}' => $forUrl ? $project->path : rtrim($project->path, '/'),
			'{id}' => $project->id,
			'{public}' => self::$p['public']->id,
			'{container}' => $project->parent->id,
		];

		return strtr($condition, $forUrl ? array_map(fn ($value) => rawurlencode((string) $value), $values) : $values);
	}

	/**
	 * The preview counts pages for superusers only: other users get the same
	 * answer without a number for every condition.
	 */
	private function assertNoPreview(string $who, string $condition): void {
		$answer = $this->preview($who, $condition);
		self::assertIsString($answer, $who . ', preview, ' . $condition);
		self::assertDoesNotMatchRegularExpression('/\d/', $answer, $who . ', preview, ' . $condition);
		self::assertSame($this->preview($who, 'id=99999999'), $answer, $who . ', preview, ' . $condition);
	}

	/**
	 * Number of matches in the preview of the filters, or its whole answer.
	 */
	private function preview(string $who, string $condition): int|string {
		$response = self::$clients[$who]->request(
			self::LISTER_PATH . '?InputfieldSelector=test&name=filters',
			['X-Requested-With: XMLHttpRequest'],
			http_build_query(['selector' => $condition])
		);
		self::assertSame(200, $response['status'], $who . ', ' . $condition);
		$text = trim(strip_tags($response['raw']));

		return preg_match('/(\d+) (?:pages?|Seiten?)\b/', $text, $match) ? (int) $match[1] : $text;
	}

	/**
	 * Ids of the pages the Lister shows.
	 *
	 * @return int[]
	 */
	private function lister(string $who, string $condition): array {
		preg_match_all('/id=[\'"]page(\d+)[\'"]/', $this->listerRequest($who, $condition, 'name'), $ids);

		return array_map('intval', array_values(array_unique($ids[1])));
	}

	/**
	 * Titles of the test projects in the order of the Lister.
	 *
	 * @return string[]
	 */
	private function listedTitles(string $who, string $condition, string $sort): array {
		$projects = wire('pages')->find('template=project, include=all')->explode('title');
		preg_match_all('/' . implode('|', array_map(fn ($title) => preg_quote((string) $title, '/'), $projects)) . '/', strip_tags($this->listerRequest($who, $condition, $sort)), $titles);

		return $titles[0];
	}

	private function listerRequest(string $who, string $condition, string $sort): string {
		$response = self::$clients[$who]->request(
			self::LISTER_PATH,
			['X-Requested-With: XMLHttpRequest'],
			http_build_query(['render_results' => 1, 'filters' => $condition, 'sort' => $sort, 'columns' => ['title', 'template'], 'reset_total' => 1])
		);
		self::assertSame(200, $response['status'], $who . ', ' . $condition);
		self::assertStringContainsString('lister_headline', $response['raw'], $who . ', ' . $condition);

		return $response['raw'];
	}

	/**
	 * Answer of the page search without the search text itself.
	 *
	 * @param string[] $headers
	 * @return array{int, string}
	 */
	private function pageSearch(string $who, string $query, array $headers): array {
		$response = self::$clients[$who]->request(self::SEARCH_PATH . $query, $headers);
		self::assertSame(200, $response['status'], $who . ', ' . $query);
		if ($headers !== []) {
			$json = json_decode($response['raw'], true);
			self::assertIsArray($json['matches'] ?? null, $query);

			return [(int) ($json['total'] ?? count($json['matches'])), implode(',', array_column($json['matches'], 'id'))];
		}
		preg_match_all('/page\/edit\/\?id=(\d+)|pw-search-item/', $response['raw'], $items);

		return [count($items[0]), implode(',', $items[1])];
	}

	private static function cleanUp(): void {
		wire('users')->setCurrentUser(wire('users')->get('roles=superuser, sort=id'));
		Fixtures::deleteSecretPagesTree();
		Fixtures::deleteUsers(self::USER_PREFIX);
		self::$p = null;
		self::$clients = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}
}
