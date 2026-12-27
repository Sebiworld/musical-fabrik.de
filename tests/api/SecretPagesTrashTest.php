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
 * Pages in the trash, over HTTP in the admin: a page trashed below a secret
 * project stays secret for editors without "page-view-not-released", with
 * everything below it, until the project is released. When it is unknown where
 * a page was trashed from, it is treated as secret. Pages trashed anywhere else
 * stay as they were for editors. Creates its own pages and users and removes
 * them afterwards.
 */
final class SecretPagesTrashTest extends ApiTestCase {
	private const USER_PREFIX = 'test-fixture-secret-trash-';
	private const TITLE_PREFIX = 'Test Fixture Trash ';
	private const AJAX = ['X-Requested-With: XMLHttpRequest'];

	/** @var array<string, Page> */
	private array $p = [];

	/** @var array<string, SiteClient> */
	private static array $clients = [];

	protected function setUp(): void {
		parent::setUp();

		self::actAsSuperuser();
		self::deletePages();
		$this->p = Fixtures::createSecretPagesTree();
		if (!self::$clients) {
			foreach (['editor' => ['redakteur'], 'previewer' => ['redakteur', 'project-previewer'], 'superuser' => ['superuser']] as $who => $roles) {
				self::$clients[$who] = Fixtures::createAdminClient(self::USER_PREFIX . $who, $roles);
				// The Lister prepares the filters in the session.
				self::assertSame(200, self::$clients[$who]->request('/redaktion/page/lister/')['status'], $who);
			}
		}
	}

	protected function tearDown(): void {
		self::actAsSuperuser();
		self::deletePages();
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		parent::tearDown();
	}

	public static function tearDownAfterClass(): void {
		self::actAsSuperuser();
		Fixtures::deleteUsers(self::USER_PREFIX);
		self::$clients = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		parent::tearDownAfterClass();
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function secretStates(): array {
		return ['not released' => ['not_released'], 'unpublished' => ['unpublished']];
	}

	#[DataProvider('secretStates')]
	public function testPagesTrashedBelowASecretProjectStaySecret(string $state): void {
		$ids = $this->createBranch($this->p[$state]->id);
		wire('pages')->trash($this->load($ids['page']));
		$this->assertHidden($ids, 'page trashed');

		wire('pages')->trash($this->load($this->p[$state]->id));
		$this->assertHidden($ids, 'page and project trashed');

		wire('pages')->restore($this->load($this->p[$state]->id));
		$this->release($state);
		$this->assertVisible($ids, 'project released');
	}

	/**
	 * The place a page was trashed from can be in the trash itself.
	 */
	#[DataProvider('secretStates')]
	public function testPagesTrashedOneAfterTheOtherStaySecret(string $state): void {
		$ids = $this->createBranch($this->p[$state]->id);
		wire('pages')->trash($this->load($ids['child']));
		wire('pages')->trash($this->load($ids['page']));
		self::assertSame((int) wire('config')->trashPageID, $this->load($ids['child'])->parent->id);
		$this->assertHidden($ids, 'child and page trashed');

		$this->release($state);
		$this->assertVisible($ids, 'project released');
	}

	/**
	 * A project in the trash takes the pages below it along, they keep their
	 * names.
	 */
	#[DataProvider('secretStates')]
	public function testPagesOfASecretProjectInTheTrashStaySecret(string $state): void {
		$ids = $this->createBranch($this->p[$state]->id);
		wire('pages')->trash($this->load($this->p[$state]->id));
		self::assertSame([], $this->reachable('editor', $ids), 'editor');
		self::assertSame(array_keys($this->places($ids)), $this->reachable('superuser', $ids), 'superuser');
		// The page tree lists pages in the trash only for users who may edit them: not the project here.
		self::assertSame(array_values(array_diff(array_keys($this->places($ids)), ['list with the page'])), $this->reachable('previewer', $ids), 'previewer');
	}

	public function testPagesTrashedElsewhereStayVisibleAndCanBeRestored(): void {
		$holder = $this->createPage(1, 'Holder');
		$places = ['public project' => $this->p['public']->id, 'no project' => $holder];
		foreach ($places as $place => $parentId) {
			// Two pages: ProcessWire keeps no sort value for the first child.
			$branches = [$this->createBranch($parentId), $this->createBranch($parentId)];
			foreach ($branches as $number => $ids) {
				wire('pages')->trash($this->load($ids['page']));
				$this->assertVisible($ids, "$place, branch $number");
			}
			$this->moveInTree('editor', $branches[1]['page'], $parentId);
			self::assertSame($parentId, $this->load($branches[1]['page'])->parent->id, $place . ', restored');
		}

		// The whole project, with a page trashed before.
		wire('pages')->trash($this->load($this->p['public']->id));
		$this->assertVisible($this->createdIds($places['public project']), 'public project trashed');
	}

	public function testEditorsCanNotRestoreASecretPage(): void {
		$ids = $this->createBranch($this->p['not_released']->id);
		wire('pages')->trash($this->load($ids['page']));
		foreach ([$this->p['not_released']->id, $this->p['public']->id] as $parentId) {
			$this->moveInTree('editor', $ids['page'], $parentId);
			self::assertTrue($this->load($ids['page'])->isTrash(), 'editor, to ' . $parentId);
		}

		$this->moveInTree('superuser', $ids['page'], $this->p['public']->id);
		self::assertSame($this->p['public']->id, $this->load($ids['page'])->parent->id, 'superuser');
		$this->assertVisible($ids, 'restored below a public project');
	}

	public function testPagesOfUnknownOriginAreSecret(): void {
		$holder = $this->createPage(1, 'Holder');
		$deleted = $this->createBranch($holder);
		wire('pages')->trash($this->load($deleted['page']));
		$this->assertVisible($deleted, 'origin exists');
		wire('pages')->delete($this->load($holder), true);
		$this->assertHidden($deleted, 'origin deleted');

		$unnamed = $this->createBranch($this->p['public']->id);
		wire('pages')->trash($this->load($unnamed['page']));
		foreach (['{id}_test-fixture-trash' => false, '{id}.{parent}.-1_test-fixture-trash' => true, '{id}.{parent}.5' => true] as $name => $isKnown) {
			// Older pages in the trash have such names, a save no longer writes them.
			$name = strtr($name, ['{id}' => $unnamed['page'], '{parent}' => $this->p['public']->id]);
			wire('database')->prepare('UPDATE pages SET name=? WHERE id=?')->execute([$name, $unnamed['page']]);
			$isKnown ? $this->assertVisible($unnamed, $name) : $this->assertHidden($unnamed, $name);
		}
	}

	/**
	 * Names of pages, also ones that look like the names ProcessWire gives to
	 * pages in the trash.
	 *
	 * @return array<string, array{string}>
	 */
	public static function newNames(): array {
		return ['plain' => ['test-fixture-renamed'], 'like in the trash' => ['{id}.1.0_test-fixture-renamed']];
	}

	/**
	 * The place a page was trashed from does not depend on its name.
	 */
	#[DataProvider('newNames')]
	public function testAPageRenamedBeforeItIsTrashedKeepsItsOrigin(string $name): void {
		$project = $this->p['public']->id;
		$ids = $this->createBranch($project);
		$name = str_replace('{id}', (string) $ids['page'], $name);
		$this->renameInEditor('editor', $ids['page'], $name);
		self::assertSame($name, $this->load($ids['page'])->name);

		$this->withdraw('public');
		$this->moveInTree('superuser', $ids['page'], (int) wire('config')->trashPageID);
		self::assertTrue($this->load($ids['page'])->isTrash());
		$this->assertHidden($ids, 'project withdrawn');

		wire('pages')->restore($this->load($ids['page']));
		self::assertSame([$project, $name], [$this->load($ids['page'])->parent->id, $this->load($ids['page'])->name], 'restored');
	}

	#[DataProvider('newNames')]
	public function testAPageRenamedInTheTrashKeepsItsOrigin(string $name): void {
		$project = $this->p['public']->id;
		$ids = $this->createBranch($project);
		$name = str_replace('{id}', (string) $ids['page'], $name);
		wire('pages')->trash($this->load($ids['page']));
		$this->renameInEditor('editor', $ids['page'], $name);
		self::assertStringContainsString($name, $this->load($ids['page'])->name);
		$this->assertVisible($ids, 'project public');

		$this->withdraw('public');
		$this->assertHidden($ids, 'project withdrawn');

		wire('pages')->restore($this->load($ids['page']));
		self::assertSame([$project, $name], [$this->load($ids['page'])->parent->id, $this->load($ids['page'])->name], 'restored');
	}

	public function testAPageMovedAndRenamedInOneSaveKeepsItsOrigin(): void {
		$ids = $this->createBranch($this->p['not_released']->id);
		$page = $this->load($ids['page']);
		$page->name = $page->id . '.' . $this->p['public']->id . '.0_test-fixture-renamed';
		$page->parent = wire('pages')->get((int) wire('config')->trashPageID);
		wire('pages')->save($page);
		$this->assertHidden($ids, 'moved to the trash with a new name');
	}

	/**
	 * A page that leaves the trash together with its parent keeps the name it
	 * had there. The next time it counts where it is trashed from.
	 */
	public function testAPageTrashedASecondTimeGetsItsNewOrigin(): void {
		$parent = $this->createPage($this->p['public']->id, 'Parent');
		$this->createPage($parent, 'First');
		$ids = $this->createBranch($parent);
		wire('pages')->trash($this->load($ids['page']));
		wire('pages')->trash($this->load($parent));
		$this->moveInTree('superuser', $ids['page'], $parent);
		wire('pages')->restore($this->load($parent));
		self::assertFalse($this->load($ids['page'])->isTrash());

		$this->moveInTree('superuser', $ids['page'], $this->p['not_released']->id);
		wire('pages')->trash($this->load($ids['page']));
		$this->assertHidden($ids, 'trashed below a secret project');
	}

	/**
	 * Several saves of the same page object: the last place counts.
	 */
	public function testAPageMovedAndThenTrashedGetsItsLastOrigin(): void {
		foreach (['not_released' => 'public', 'public' => 'not_released'] as $first => $last) {
			$ids = $this->createBranch($this->p[$first]->id);
			$page = $this->load($ids['page']);
			$name = $page->name;
			$page->parent = $this->p[$last];
			wire('pages')->save($page);
			wire('pages')->trash($page);
			$last === 'public' ? $this->assertVisible($ids, $last) : $this->assertHidden($ids, $last);

			wire('pages')->restore($this->load($ids['page']));
			self::assertSame([$this->p[$last]->id, $name], [$this->load($ids['page'])->parent->id, $this->load($ids['page'])->name], 'restored below ' . $last);
		}
	}

	/**
	 * A first child has the sort value 0. After a new name in the trash, or
	 * after it was moved up there, its name is a normal one again when it leaves.
	 */
	public function testAFirstChildLeavesTheTrashWithItsName(): void {
		$trashId = (int) wire('config')->trashPageID;
		$parent = $this->createPage($this->p['public']->id, 'Parent');
		$renamed = $this->createPage($parent, 'First');
		wire('pages')->trash($this->load($renamed));
		$this->renameInEditor('editor', $renamed, 'test-fixture-renamed');

		$other = $this->createPage($this->p['public']->id, 'Other');
		$moved = $this->createPage($other, 'First');
		$name = $this->load($moved)->name;
		wire('pages')->trash($this->load($other));
		$this->moveInTree('superuser', $moved, $trashId);

		foreach ([$renamed => 'test-fixture-renamed', $moved => $name] as $id => $expected) {
			self::assertSame($trashId, $this->load($id)->parent->id);
			$this->moveInTree('superuser', $id, $this->p['public']->id);
			self::assertSame([$this->p['public']->id, $expected], [$this->load($id)->parent->id, $this->load($id)->name]);
		}
	}

	/**
	 * A page moved up from below another page in the trash.
	 */
	public function testAPageMovedUpInTheTrashKeepsItsOrigin(): void {
		foreach (['public', 'not_released'] as $state) {
			$parent = $this->createPage($this->p[$state]->id, 'Parent');
			$ids = $this->createBranch($parent);
			wire('pages')->trash($this->load($parent));
			$this->moveInTree('superuser', $ids['page'], (int) wire('config')->trashPageID);
			self::assertSame((int) wire('config')->trashPageID, $this->load($ids['page'])->parent->id);
			$state === 'public' ? $this->assertVisible($ids, $state) : $this->assertHidden($ids, $state);
		}
	}

	/**
	 * A tag that only pages of a secret project use stays secret when such a
	 * page goes to the trash.
	 */
	public function testATagOfASecretPageInTheTrashStaysSecret(): void {
		$tag = new Page(wire('templates')->get('tag'));
		$tag->parent = wire('pages')->get('template=tag, include=all')->parent;
		$tag->name = Fixtures::SECRET_PREFIX . 'trash-tag';
		$tag->title = self::TITLE_PREFIX . 'Tag';
		$tag->save();
		$article = $this->load($this->p['not_released_article']->id);
		$article->tags->add($tag);
		$article->save();
		self::assertNotContains($tag->id, $this->lister('editor', 'id=' . $tag->id . ', include=all'), 'article in the project');

		wire('pages')->trash($this->load($article->id));
		self::assertNotContains($tag->id, $this->lister('editor', 'id=' . $tag->id . ', include=all'), 'article in the trash');
		self::assertContains($tag->id, $this->lister('previewer', 'id=' . $tag->id . ', include=all'), 'previewer');

		$this->release('not_released');
		self::assertContains($tag->id, $this->lister('editor', 'id=' . $tag->id . ', include=all'), 'project released');
	}

	/**
	 * @param array{page: int, child: int, item: int} $ids
	 */
	private function assertHidden(array $ids, string $message): void {
		self::assertSame([], $this->reachable('editor', $ids), $message . ', editor');
		foreach (['previewer', 'superuser'] as $who) {
			self::assertSame(array_keys($this->places($ids)), $this->reachable($who, $ids), $message . ', ' . $who);
		}
	}

	/**
	 * @param array{page: int, child: int, item: int} $ids
	 */
	private function assertVisible(array $ids, string $message): void {
		foreach (['editor', 'previewer', 'superuser'] as $who) {
			self::assertSame(array_keys($this->places($ids)), $this->reachable($who, $ids), $message . ', ' . $who);
		}
	}

	/**
	 * Requests of the admin that name the pages, with the text to look for.
	 *
	 * @param array{page: int, child: int, item: int} $ids
	 * @return array<string, array{string, string}>
	 */
	private function places(array $ids): array {
		$places = [];
		foreach (['page', 'child'] as $key) {
			$title = (string) $this->load($ids[$key])->title;
			$places['editor of the ' . $key] = ['/redaktion/page/edit/?id=' . $ids[$key], $title];
			$places['list with the ' . $key] = ['/redaktion/page/list/?render=JSON&start=0&id=' . $this->load($ids[$key])->parent->id, $title];
			$places['list below the ' . $key] = ['/redaktion/page/list/?render=JSON&start=0&id=' . $ids[$key], $title];
		}
		$places['editor of the item'] = ['/redaktion/page/edit/?id=' . $ids['item'], 'name="id" value="' . $ids['item'] . '"'];

		return $places;
	}

	/**
	 * Names of the places() that show the user the page.
	 *
	 * @param array{page: int, child: int, item: int} $ids
	 * @return string[]
	 */
	private function reachable(string $who, array $ids): array {
		$found = [];
		foreach ($this->places($ids) as $name => [$path, $text]) {
			$raw = self::$clients[$who]->request($path, str_contains($path, 'JSON') ? self::AJAX : [])['raw'];
			if (str_contains(str_replace("'", '"', $raw), $text)) {
				$found[] = $name;
			}
		}

		return $found;
	}

	/**
	 * Drags a page below another one in the page tree.
	 */
	private function moveInTree(string $who, int $id, int $parentId): void {
		$form = self::$clients[$who]->request('/redaktion/profile/')['raw'];
		self::assertSame(1, preg_match('/name=[\'"](TOKEN\w+)[\'"]\s+value=[\'"]([^\'"]+)[\'"]/', $form, $token), $who . ', token');
		self::$clients[$who]->request('/redaktion/page/sort/', self::AJAX, http_build_query([$token[1] => $token[2], 'id' => $id, 'parent_id' => $parentId, 'sort' => $id]));
	}

	private function renameInEditor(string $who, int $id, string $name): void {
		$path = '/redaktion/page/edit/?id=' . $id;
		$fields = SiteClient::pageFormFields(self::$clients[$who]->request($path)['raw']);
		self::assertArrayHasKey('_pw_page_name', $fields, $who);
		self::$clients[$who]->request($path, [], http_build_query(['_pw_page_name' => $name, 'submit_save' => '1'] + $fields));
	}

	/**
	 * Ids of the pages the Lister shows.
	 *
	 * @return int[]
	 */
	private function lister(string $who, string $condition): array {
		$response = self::$clients[$who]->request('/redaktion/page/lister/', self::AJAX, http_build_query(['render_results' => 1, 'filters' => $condition, 'sort' => 'name', 'columns' => ['title'], 'reset_total' => 1]));
		self::assertStringContainsString('lister_headline', $response['raw'], $who . ', ' . $condition);
		preg_match_all('/id=[\'"]page(\d+)[\'"]/', $response['raw'], $ids);

		return array_map('intval', $ids[1]);
	}

	/**
	 * Creates a page with a child and a contents item.
	 *
	 * @return array{page: int, child: int, item: int}
	 */
	private function createBranch(int $parentId): array {
		$id = $this->createPage($parentId, 'Page');
		$page = $this->load($id);
		$item = $page->contents->getNewItem();
		$item->of(false);
		$item->repeater_matrix_type = 6;
		$item->save();
		wire('pages')->save($page);

		return ['page' => $id, 'child' => $this->createPage($id, 'Child'), 'item' => $item->id];
	}

	private function createPage(int $parentId, string $title): int {
		static $number = 0;
		$number++;
		$page = new Page(wire('templates')->get('default_page'));
		$page->parent = $this->load($parentId);
		$page->name = 'test-fixture-trash-' . $number;
		$page->title = self::TITLE_PREFIX . $title . ' ' . $number . '.';
		$page->save();

		return $page->id;
	}

	/**
	 * Ids of the branch that was trashed below a page.
	 *
	 * @return array{page: int, child: int, item: int}
	 */
	private function createdIds(int $parentId): array {
		$page = wire('pages')->get('parent=' . wire('config')->trashPageID . ', name%=.' . $parentId . '., title^="' . self::TITLE_PREFIX . '", include=all');
		self::assertGreaterThan(0, $page->id);

		return ['page' => $page->id, 'child' => $page->child('include=all')->id, 'item' => $page->contents->first()->id];
	}

	private function release(string $state): void {
		$project = $this->load($this->p[$state]->id);
		$project->removeStatus(Page::statusUnpublished);
		$project->releasetime_start = time() - 60;
		wire('pages')->save($project);
	}

	private function withdraw(string $state): void {
		$project = $this->load($this->p[$state]->id);
		$project->addStatus(Page::statusUnpublished);
		wire('pages')->save($project);
	}

	private function load(int $id): Page {
		wire('pages')->uncacheAll();
		$page = wire('pages')->get('id=' . $id . ', include=all');
		$page->of(false);

		return $page;
	}

	private static function actAsSuperuser(): void {
		wire('users')->setCurrentUser(wire('users')->get('roles=superuser, sort=id'));
	}

	/**
	 * Deletes the pages of this class by title: in the trash they have other
	 * names.
	 */
	private static function deletePages(): void {
		$pages = wire('pages');
		foreach ([self::TITLE_PREFIX, 'Test Fixture Secret '] as $title) {
			foreach ($pages->findIDs('title^="' . $title . '", include=all, sort=id') as $id) {
				$pages->uncacheAll();
				$page = $pages->get('id=' . $id . ', include=all');
				if ($page->id) {
					$pages->delete($page, true);
				}
			}
		}
		Fixtures::deleteSecretPagesTree();
	}
}
