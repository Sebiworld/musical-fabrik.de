<?php

declare(strict_types=1);
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ProcessWire\HookEvent;
use ProcessWire\Page;
use ProcessWire\PageArray;
use ProcessWire\PagefilesManager;
use ProcessWire\User;
use ProcessWire\WireException;
use ProcessWire\WireInputData;
use ProcessWire\WirePermissionException;
use Tests\Support\Fixtures;

use function ProcessWire\wire;

/**
 * Secret projects (unpublished, or release time not reached) in the admin:
 * editors without "page-view-not-released" find them nowhere (searches,
 * Lister, autocomplete, parent choice), cannot list, edit or add to them,
 * get no title in page reference fields and no access in the image dialog
 * and page tree. Superusers and roles with the permission keep everything.
 * Files of secret pages move to the secured directory. Requests that are not
 * admin requests (API, guests) find the same pages as before.
 */
final class SecretPagesAdminTest extends TestCase {
	private const USER_PREFIX = 'test-fixture-secret-admin-';
	private const PERMISSION = 'page-view-not-released';
	private const SECRET_STATES = ['not_released', 'unpublished'];

	/** @var array<string, Page> */
	private static array $p = [];

	/** @var array<string, Page> roles and permissions of the projects */
	private static array $r = [];

	/** @var array<string, User> */
	private static array $users = [];

	private ?Page $previousPage = null;

	public static function setUpBeforeClass(): void {
		wire('users')->setCurrentUser(self::superuser());
		try {
			Fixtures::ensureAlertFields();
			self::$p = Fixtures::createSecretPagesTree();
			self::$r = Fixtures::createSecretProjectRoles(self::$p);
			self::$users['editor'] = self::newUser('editor', 'redakteur');
			self::$users['previewer'] = self::newUser('previewer', 'project-previewer');
		} catch (\Throwable $e) {
			self::cleanUp();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void {
		self::cleanUp();
	}

	protected function setUp(): void {
		$this->previousPage = wire('page');
		wire('pages')->uncacheAll();
	}

	protected function tearDown(): void {
		wire()->wire('page', $this->previousPage);
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		foreach (array_keys(wire('input')->get->getArray()) as $key) {
			unset(wire('input')->get->$key);
		}
		wire('config')->ajax = false;
	}

	public function testTestSetupHasDistinctUsersAndProjectsInTheirStates(): void {
		$ids = array_map(fn (User $user) => $user->id, [self::$users['editor'], self::$users['previewer'], self::superuser(), wire('users')->getGuestUser()]);
		self::assertSame($ids, array_values(array_unique($ids)), 'The four users must be different users.');

		$editor = self::$users['editor'];
		self::assertFalse($editor->isSuperuser());
		self::assertTrue($editor->hasPermission('page-edit'), 'The editor must be able to edit pages.');
		self::assertFalse($editor->hasPermission(self::PERMISSION));
		self::assertTrue(self::$users['previewer']->hasPermission(self::PERMISSION));
		self::assertFalse(self::$users['previewer']->isSuperuser());

		// The state as stored in the database, not as kept in memory.
		$db = wire('database');
		$row = fn (Page $page) => $db->query('SELECT p.status, a.data AS active, UNIX_TIMESTAMP(s.data) AS start FROM pages p'
			. ' LEFT JOIN field_releasetime_start_activate a ON a.pages_id=p.id LEFT JOIN field_releasetime_start s ON s.pages_id=p.id'
			. ' WHERE p.id=' . (int) $page->id)->fetch(\PDO::FETCH_ASSOC);
		$notReleased = $row(self::$p['not_released']);
		self::assertSame(0, ((int) $notReleased['status']) & Page::statusUnpublished);
		self::assertSame(1, (int) $notReleased['active']);
		self::assertGreaterThan(time(), (int) $notReleased['start']);
		self::assertNotSame(0, ((int) $row(self::$p['unpublished'])['status']) & Page::statusUnpublished);
		$public = $row(self::$p['public']);
		self::assertSame(0, ((int) $public['status']) & Page::statusUnpublished);
		self::assertNotSame(1, (int) $public['active']);

		$secretPages = wire('secretPages');
		foreach (self::SECRET_STATES as $state) {
			self::assertTrue($secretPages->isSecretProject(self::page($state)), $state);
		}
		self::assertFalse($secretPages->isSecretProject(self::page('public')));
	}

	public function testAdminFindsLeaveOutSecretPagesForEditorsOnly(): void {
		$selector = 'template=project|default_page|article|portrait, name^=' . Fixtures::SECRET_PREFIX . ', include=unpublished';
		$secret = self::secretIds();
		$public = self::publicIds();

		$this->asUser('editor');
		$this->inAdmin();
		foreach ([1, 2] as $run) {
			// The second run gets the access condition that PageFinder keeps per user.
			wire('pages')->uncacheAll();
			$found = wire('pages')->find($selector)->explode('id');
			self::assertSame([], array_values(array_intersect($secret, $found)), 'editor, admin, run ' . $run);
			self::assertSame([], array_values(array_diff($public, $found)), 'public pages for the editor, admin, run ' . $run);
			self::assertSame(count($found), wire('pages')->count($selector), 'count, run ' . $run);
		}
		foreach (self::SECRET_STATES as $state) {
			self::assertSame(0, wire('pages')->count('has_parent=' . self::page($state)->id . ', include=unpublished'), 'has_parent of ' . $state);
		}
		self::assertGreaterThan(0, wire('pages')->count('has_parent=' . self::page('public')->id));

		// Not an admin request (e.g. the API): the same user finds what ProcessWire finds.
		$this->notInAdmin();
		$found = wire('pages')->find($selector)->explode('id');
		self::assertContains(self::page('not_released_info')->id, $found, 'editor outside the admin');
		self::assertContains(self::page('unpublished_info')->id, $found, 'editor outside the admin');

		$this->asUser('guest');
		$found = wire('pages')->find('template=default_page, name^=' . Fixtures::SECRET_PREFIX)->explode('id');
		self::assertContains(self::page('not_released_info')->id, $found, 'guest outside the admin');

		foreach (['previewer', 'superuser'] as $who) {
			$this->asUser($who);
			$this->inAdmin();
			$found = wire('pages')->find($selector)->explode('id');
			self::assertSame([], array_values(array_diff($secret, $found)), $who . ', admin');
		}
	}

	/**
	 * Only a search with conditions of the user leaves out secret pages in
	 * every status and access mode. All other finds of the same request, e.g.
	 * for a delete or for unique names, find every page.
	 */
	public function testFindsOutsideAUserSearchFindEveryPage(): void {
		$secretPages = wire('secretPages');
		$all = 'template=project|default_page|article|portrait, name^=' . Fixtures::SECRET_PREFIX . ', include=all';
		$below = 'has_parent=' . self::page('unpublished')->id . ', include=all';
		$child = 'template=projects_container, children.name=' . self::page('not_released')->name;
		$item = 'template=repeater_contents, id=' . self::page('not_released_item')->id . ', include=all';
		$count = fn (): array => array_map(fn (string $selector): int => wire('pages')->count($selector), [$all, $below, $child, $item]);
		$this->notInAdmin();
		$expected = $count();
		self::assertNotContains(0, $expected);

		$this->asUser('editor');
		$this->inAdmin();
		self::assertSame($expected, $count(), 'before a search');

		$secretPages->startUserSearch();
		try {
			$found = wire('pages')->findIDs($all);
			self::assertSame([], array_values(array_intersect(self::secretIds(), $found)), 'during a search');
			self::assertSame([], array_values(array_diff(self::publicIds(), $found)), 'public pages during a search');
			self::assertSame([0, 0, 0], array_slice($count(), 1), 'during a search');
		} finally {
			$secretPages->endUserSearch();
		}
		self::assertSame($expected, $count(), 'after a search');

		foreach (['previewer', 'superuser'] as $who) {
			$this->asUser($who);
			$this->inAdmin();
			$secretPages->startUserSearch();
			try {
				self::assertSame($expected, $count(), $who . ' during a search');
			} finally {
				$secretPages->endUserSearch();
			}
		}
	}

	public function testAdminSearchesOfferNoSecretPage(): void {
		$this->asUser('editor');
		$this->inAdmin();

		$output = $this->autocomplete();
		self::assertNoSecretProject($output, 'autocomplete');
		self::assertStringContainsString(self::page('public')->path, $output);

		$lister = self::process('ProcessPageLister');
		$lister->initSelector = 'template=project|default_page|article, name^=' . Fixtures::SECRET_PREFIX;
		$found = $lister->findResults($lister->getSelector())->explode('id');
		self::assertSame([], array_values(array_intersect(self::secretIds(), $found)), 'Lister');
		self::assertContains(self::page('public')->id, $found, 'Lister');

		$articleTemplate = wire('templates')->get('article');
		wire('input')->get->template_id = (string) $articleTemplate->id;
		$output = $this->withoutRedirects(fn () => self::process('ProcessPageAdd')->executeTemplate());
		self::assertNoSecretProject($output, 'add page, parent choice');
		self::assertStringContainsString(Fixtures::SECRET_PROJECT_TITLES['public'], $output);
		unset(wire('input')->get->template_id);

		$output = $this->withoutRedirects(fn () => self::process('ProcessPageAdd')->renderChooseTemplate());
		self::assertNoSecretProject($output, 'add page, landing page');

		// The instrument: a superuser gets the secret projects.
		$this->asUser('superuser');
		$output = $this->autocomplete();
		foreach (self::SECRET_STATES as $state) {
			self::assertStringContainsString(self::page($state)->path, $output, 'autocomplete as superuser');
			self::assertStringContainsString(self::page($state . '_info')->path, $output, 'autocomplete as superuser');
		}
	}

	public function testEditorsCannotListEditOrAddToSecretPages(): void {
		$this->asUser('editor');
		self::assertTrue(self::page('public_info')->editable(), 'The editor must be able to edit such pages at all.');
		self::assertTrue(self::page('public')->addable(), 'The editor must be able to add pages to a project at all.');
		self::assertTrue(self::page('public_info')->listable());

		foreach (self::SECRET_STATES as $state) {
			foreach (['', '_info', '_article', '_portrait', '_item'] as $suffix) {
				$page = self::page($state . $suffix);
				foreach (['listable', 'editable', 'addable', 'cloneable', 'moveable', 'sortable', 'deleteable', 'trashable', 'publishable'] as $permission) {
					self::assertFalse($page->$permission(), $permission . ' ' . $state . $suffix);
				}
			}
		}

		$this->asUser('superuser');
		foreach (self::SECRET_STATES as $state) {
			self::assertTrue(self::page($state . '_info')->editable(), 'superuser ' . $state);
			self::assertTrue(self::page($state)->addable(), 'superuser ' . $state);
			self::assertTrue(self::page($state . '_info')->listable(), 'superuser ' . $state);
		}
		$this->asUser('previewer');
		foreach (self::SECRET_STATES as $state) {
			self::assertTrue(self::page($state . '_info')->viewable(), 'previewer ' . $state);
		}
	}

	public function testPageReferenceFieldsOfferNoSecretPage(): void {
		$this->asUser('editor');

		$offered = $this->selectable('alert_project');
		self::assertNotContains(self::page('not_released')->id, $offered, 'alert_project');
		self::assertContains(self::page('public')->id, $offered, 'alert_project');

		// The portrait hook of site/ready.php falls back to the home page outside of a project.
		$offered = $this->selectable('portraits');
		foreach (self::SECRET_STATES as $state) {
			self::assertNotContains(self::page($state . '_portrait')->id, $offered, 'portraits');
		}
		self::assertContains(self::page('public_portrait')->id, $offered, 'portraits');

		$this->asUser('superuser');
		self::assertContains(self::page('not_released')->id, $this->selectable('alert_project'), 'superuser');
		self::assertContains(self::page('not_released_portrait')->id, $this->selectable('portraits'), 'superuser');
	}

	public function testAStoredSecretReferenceKeepsItsIdButNotItsTitle(): void {
		$this->asUser('editor');
		$stored = self::page('not_released');

		$inputfield = $this->pageInputfield('alert_project', $stored);
		$offered = $inputfield->getSelectablePages($inputfield->hasPage)->explode('id');
		self::assertContains($stored->id, $offered, 'The stored page stays selectable.');
		self::assertNotContains(self::page('unpublished')->id, $offered);

		$output = $inputfield->render();
		self::assertMatchesRegularExpression("/value=['\"]" . $stored->id . "['\"]/", $output);
		self::assertStringContainsString(wire('secretPages')->getPlaceholderLabel(), $output);
		self::assertNoSecretProject($output, 'select with a stored secret project');

		// Saving the form keeps the stored page.
		$inputfield = $this->pageInputfield('alert_project', $stored);
		$inputfield->processInput(self::input([$inputfield->attr('name') => (string) $stored->id]));
		self::assertSame($stored->id, self::ids($inputfield->attr('value'))[0] ?? null, 'stored page after saving');

		// A secret page that is not stored cannot be chosen.
		$inputfield = $this->pageInputfield('alert_project', null);
		$inputfield->processInput(self::input([$inputfield->attr('name') => (string) $stored->id]));
		self::assertSame([], self::ids($inputfield->attr('value')), 'secret page that was not stored');

		// Page list select (multiple) reads the titles itself.
		$value = new PageArray();
		$value->add([self::page('not_released'), self::page('unpublished'), self::page('public')]);
		$inputfield = $this->pageInputfield('page_references', $value);
		$output = $inputfield->render();
		self::assertNoSecretProject($output, 'page list select multiple');
		self::assertSame(2, substr_count($output, wire('secretPages')->getPlaceholderLabel()));
		self::assertStringContainsString(Fixtures::SECRET_PROJECT_TITLES['public'], $output);
		foreach ([self::page('not_released'), self::page('unpublished')] as $page) {
			self::assertStringContainsString("<span class='itemValue'>" . $page->id . '</span>', $output, 'The stored id stays.');
		}

		$this->asUser('superuser');
		$output = $this->pageInputfield('page_references', $value)->render();
		self::assertStringContainsString(Fixtures::SECRET_PROJECT_TITLES['not_released'], $output, 'superuser');
	}

	public function testImageDialogAndPageTreeRefuseSecretPages(): void {
		$this->asUser('editor');
		$this->inAdmin();
		$message = wire('secretPages')->getNoAccessMessage();

		foreach (self::SECRET_STATES as $state) {
			$error = $this->catchError(fn () => $this->imageDialog(self::page($state . '_info')->id));
			self::assertInstanceOf(WirePermissionException::class, $error, 'image dialog ' . $state);
			self::assertSame($message, $error->getMessage(), 'image dialog ' . $state);

			// Repeater items: ProcessWire itself refuses them, as the page that holds them is not editable.
			$error = $this->catchError(fn () => $this->imageDialog(self::page($state . '_item')->id));
			self::assertInstanceOf(WireException::class, $error, 'image dialog, item of ' . $state);
			self::assertNoSecretProject($error->getMessage(), 'image dialog, item of ' . $state);
			self::assertStringNotContainsString((string) self::page($state . '_info')->id, $error->getMessage());
			foreach ([$state, $state . '_info'] as $key) {
				$error = $this->catchError(fn () => $this->pageTree(self::page($key)->id));
				self::assertInstanceOf(WirePermissionException::class, $error, 'page tree ' . $key);
				self::assertSame($message, $error->getMessage(), 'page tree ' . $key);
			}
		}

		self::assertIsString($this->imageDialog(self::page('public_info')->id), 'image dialog of a public page');
		self::assertIsString($this->pageTree(self::page('public')->id), 'page tree of a public project');

		// Other pages the user may not list get the same message.
		$error = $this->catchError(fn () => $this->pageTree(999999999));
		self::assertInstanceOf(WirePermissionException::class, $error);
		self::assertSame($message, $error->getMessage(), 'page that does not exist');
	}

	public function testFilesOfSecretPagesMoveToTheSecuredDirectory(): void {
		foreach (self::SECRET_STATES as $state) {
			foreach (['_info', '_item', '_article'] as $suffix) {
				self::assertFalse(self::page($state . $suffix)->isPublic(), 'isPublic ' . $state . $suffix);
			}
			foreach (['_info', '_item'] as $suffix) {
				self::assertDirectory('secure', self::page($state . $suffix), $state . $suffix . ' after creation');
			}
		}
		foreach (['_info', '_item', '_article'] as $suffix) {
			self::assertTrue(self::page('public' . $suffix)->isPublic(), 'isPublic public' . $suffix);
		}
		self::assertDirectory('public', self::page('public_info'), 'public_info');
		self::assertDirectory('public', self::page('public_item'), 'public_item');

		// Publishing and unpublishing a project moves the directories of all its pages.
		$this->setUnpublished(self::page('unpublished'), false);
		self::assertDirectory('public', self::page('unpublished_info'), 'after publishing');
		self::assertDirectory('public', self::page('unpublished_item'), 'after publishing');
		$this->setUnpublished(self::page('unpublished'), true);
		self::assertDirectory('secure', self::page('unpublished_info'), 'after unpublishing');
		self::assertDirectory('secure', self::page('unpublished_item'), 'after unpublishing');

		// A release time that passes changes nothing until the files are used.
		$project = self::page('not_released');
		$this->setReleaseStartInDatabase($project, time() - 3600);
		try {
			$info = self::page('not_released_info');
			self::assertTrue($info->isPublic(), 'released project');
			self::assertDirectory('secure', $info, 'released, files not used yet');
			$info->filesManager()->path();
			self::assertDirectory('public', $info, 'released, files used');
		} finally {
			$this->setReleaseStartInDatabase($project, 4102444800);
			$project = self::page('not_released');
			$project->of(false);
			wire('pages')->save($project, ['quiet' => true]);
		}
		self::assertDirectory('secure', self::page('not_released_info'), 'release time in the future again');
	}

	public function testAStoredSecretReferenceShowsNoTitleInAdminOutput(): void {
		$host = self::page('public');
		$secret = self::page('not_released');
		$this->storeReference($host, $secret);
		$field = wire('fields')->get('page_reference');

		$this->asUser('editor');
		$this->inAdmin();
		$host = self::page('public');

		// Lister column and formatted value.
		self::assertSame(0, (int) $host->getFormatted('page_reference')->id, 'formatted value');
		$column = $this->listerColumn($host, 'page_reference');
		self::assertNoSecretProject($column, 'Lister column');

		// Page search with get=<field> (JSON of the autocomplete endpoint).
		$output = $this->searchJson(['id' => (string) $host->id, 'get' => 'page_reference']);
		self::assertStringContainsString('"id":' . $host->id, $output, 'The host page is found.');
		self::assertNoSecretProject($output, 'page search get=page_reference');
		self::assertDoesNotMatchRegularExpression('/"id":\s*' . $secret->id . '\b/', $output);

		// Read-only rendering of the field.
		$inputfield = $field->getInputfield($host);
		$inputfield->attr('value', $secret);
		$rendered = (string) $inputfield->renderValue();
		self::assertNoSecretProject($rendered, 'renderValue');
		self::assertStringContainsString(wire('secretPages')->getPlaceholderLabel(), $rendered);

		// The stored value stays: unformatted, and after a save in this context.
		self::assertSame($secret->id, (int) $host->getUnformatted('page_reference')->id, 'unformatted value');
		$host->of(false);
		$host->trackChange('page_reference');
		wire('pages')->save($host, ['quiet' => true]);
		self::assertSame($secret->id, (int) wire('database')->query('SELECT data FROM field_page_reference WHERE pages_id=' . (int) $host->id)->fetchColumn(), 'stored value after a save');

		// The instrument: a superuser sees the title in the same places.
		$this->asUser('superuser');
		$this->inAdmin();
		$host = self::page('public');
		self::assertSame($secret->id, (int) $host->getFormatted('page_reference')->id);
		self::assertStringContainsString($secret->path, str_replace('\/', '/', $this->searchJson(['id' => (string) $host->id, 'get' => 'page_reference'])));
	}

	public function testPermissionsOfRolesLoadInAdminRequests(): void {
		$this->asUser('editor');
		$this->inAdmin();
		// Web requests load pages with output formatting on: roles then read
		// their permissions (a page field) as a formatted value on the first check.
		wire('pages')->setOutputFormatting(true);
		try {
			foreach (wire('user')->roles as $role) {
				$role->of(true);
				$role->uncache();
			}
			self::assertTrue(wire('user')->hasPermission('page-edit'));
			self::assertNotNull(self::process('ProcessPageLister'));
		} finally {
			wire('pages')->setOutputFormatting(false);
		}
	}

	public function testPermissionChoiceOffersNoPermissionOfSecretProjects(): void {
		$permission = fn (string $key) => self::$r['permission_' . $key];

		$this->asUser('editor');
		$this->inAdmin();
		$inputfield = $this->permissionsInputfield([]);
		$offered = array_keys($inputfield->getOptions());
		foreach (self::SECRET_STATES as $state) {
			self::assertNotContains($permission($state)->id, $offered, 'permission of the project ' . $state);
		}
		self::assertContains($permission('public')->id, $offered, 'permission of the public project');
		self::assertContains($permission('shared')->id, $offered, 'A permission that a role of a public project grants as well stays.');
		self::assertContains(wire('permissions')->get('page-edit')->id, $offered, 'permissions of roles without project');
		$output = $inputfield->render();
		foreach (self::SECRET_STATES as $state) {
			self::assertStringNotContainsString($permission($state)->name, $output, $state);
			self::assertStringNotContainsString(Fixtures::SECRET_PROJECT_TITLES[$state], $output, $state);
		}
		self::assertStringContainsString($permission('public')->name, $output, 'The instrument: names of the options are shown.');

		// A stored permission of a secret project stays chosen, without its name.
		$stored = $permission('not_released');
		$inputfield = $this->permissionsInputfield([$stored->id]);
		self::assertTrue($inputfield->isOption($stored->id), 'The stored permission stays an option.');
		self::assertSame(wire('secretPages')->getPlaceholderLabel(), $inputfield->optionLabel($stored->id));
		self::assertNotContains($permission('unpublished')->id, array_keys($inputfield->getOptions()));
		$output = $inputfield->render();
		self::assertStringNotContainsString($stored->name, $output);
		self::assertStringContainsString(wire('secretPages')->getPlaceholderLabel(), $output);
		$inputfield->processInput(self::input([$inputfield->attr('name') => [(string) $stored->id]]));
		self::assertContains($stored->id, array_map('intval', (array) $inputfield->attr('value')), 'stored permission after saving');

		foreach (['previewer', 'superuser'] as $who) {
			$this->asUser($who);
			$this->inAdmin();
			$offered = array_keys($this->permissionsInputfield([])->getOptions());
			foreach (self::SECRET_STATES as $state) {
				self::assertContains($permission($state)->id, $offered, $who . ' ' . $state);
			}
		}
	}

	public function testPermissionChoiceOffersNoPermissionThatNoRoleGrants(): void {
		$loose = self::$r['permission_loose'];
		$placeholder = wire('secretPages')->getPlaceholderLabel();

		$this->asUser('editor');
		$this->inAdmin();
		$inputfield = $this->permissionsInputfield([]);
		$offered = array_keys($inputfield->getOptions());
		self::assertNotContains($loose->id, $offered, 'permission that no role grants');
		self::assertContains(self::$r['permission_unlisted']->id, $offered, 'A permission of a role without project stays.');
		self::assertStringNotContainsString($loose->name, $inputfield->render());

		// A stored one stays chosen, without its name, also after saving.
		$inputfield = $this->permissionsInputfield([$loose->id]);
		self::assertSame($placeholder, $inputfield->optionLabel($loose->id));
		$output = $inputfield->render();
		self::assertStringNotContainsString($loose->name, $output);
		self::assertStringContainsString($placeholder, $output);
		$inputfield->processInput(self::input([$inputfield->attr('name') => [(string) $loose->id]]));
		self::assertContains($loose->id, array_map('intval', (array) $inputfield->attr('value')), 'stored permission after saving');

		foreach (['previewer', 'superuser'] as $who) {
			$this->asUser($who);
			$this->inAdmin();
			$inputfield = $this->permissionsInputfield([]);
			self::assertContains($loose->id, array_keys($inputfield->getOptions()), $who);
			self::assertStringContainsString($loose->name, $inputfield->render(), $who);
		}
	}

	public function testListerColumnAndSearchShowNoNameOfAStoredPermission(): void {
		// Editors may pick the column pageaccess_permissions in the Lister. The
		// formatted value is an array of permissions, which the Lister and the
		// page search print as ids only, never with names or titles.
		$hidden = [self::$r['permission_not_released'], self::$r['permission_loose']];
		$shown = self::$r['permission_public'];
		$page = self::page('public_info');
		$page->of(false);
		$page->set('pageaccess_permissions', [$hidden[0]->id, $hidden[1]->id, $shown->id]);
		$page->set('pageaccess_permissions_activate', 0);
		wire('pages')->save($page, ['quiet' => true]);
		try {
			$this->asUser('editor');
			$this->inAdmin();
			$lister = self::process('ProcessPageLister');
			self::assertArrayHasKey('pageaccess_permissions', $lister->buildColumnsField()->getOptions(), 'The editor may choose the column.');
			$lister->columns = ['title', 'pageaccess_permissions'];
			$outputs = [
				'Lister' => $lister->renderResults('id=' . $page->id . ', include=unpublished'),
				'page search' => $this->searchJson(['id' => (string) $page->id, 'get' => 'pageaccess_permissions']),
			];
			foreach ($outputs as $where => $output) {
				self::assertStringContainsString((string) $shown->id, $output, 'The instrument: ' . $where . ' prints the stored value.');
				foreach ([...$hidden, $shown] as $permission) {
					self::assertStringNotContainsString($permission->name, $output, $where);
					self::assertStringNotContainsString($permission->title, $output, $where);
				}
			}
		} finally {
			wire('users')->setCurrentUser(self::superuser());
			$page = self::page('public_info');
			$page->of(false);
			$page->set('pageaccess_permissions', []);
			wire('pages')->save($page, ['quiet' => true]);
		}
	}

	public function testAddingOrMovingIntoSecretParentsNamesNoPath(): void {
		$this->asUser('editor');
		$this->inAdmin();
		$message = wire('secretPages')->getNoAccessMessage();

		foreach (self::SECRET_STATES as $state) {
			$project = self::page($state);
			wire('input')->get->parent_id = (string) $project->id;
			$error = $this->catchError(fn () => self::process('ProcessPageAdd')->execute());
			unset(wire('input')->get->parent_id);
			self::assertInstanceOf(WirePermissionException::class, $error, 'page add, parent ' . $state);
			self::assertSame($message, $error->getMessage(), 'page add, parent ' . $state);

			// Move a page into the project, and sort within it.
			foreach ([[$project->id, self::page('public_info')->id], [self::page($state . '_info')->parent_id, self::page($state . '_info')->id]] as [$parentId, $id]) {
				$error = $this->catchError(fn () => $this->sortRequest($parentId, $id));
				self::assertInstanceOf(WirePermissionException::class, $error, 'page sort ' . $state);
				self::assertSame($message, $error->getMessage(), 'page sort ' . $state);
			}
		}

		// The same message for a parent that does not exist.
		wire('input')->get->parent_id = '999999999';
		$error = $this->catchError(fn () => self::process('ProcessPageAdd')->execute());
		unset(wire('input')->get->parent_id);
		self::assertInstanceOf(WirePermissionException::class, $error);
		self::assertSame($message, $error->getMessage(), 'page add, parent does not exist');
	}

	public function testTagsOfSecretProjectsAreSecret(): void {
		$tags = self::projectTags();
		self::assertSame(['not_released', 'public', 'unpublished'], array_keys($tags), 'Saving the pages created one tag per project.');

		$secretPages = wire('secretPages');
		$secretPages->clearCache();
		foreach (self::SECRET_STATES as $state) {
			self::assertTrue($secretPages->isSecret($tags[$state]), 'tag of ' . $state);
		}
		self::assertFalse($secretPages->isSecret($tags['public']));

		$this->asUser('editor');
		$this->inAdmin();
		$found = wire('pages')->find('template=tag, name^=' . Fixtures::SECRET_PREFIX)->explode('id');
		self::assertSame([$tags['public']->id], array_map('intval', $found), 'admin find of tags');
		foreach (self::SECRET_STATES as $state) {
			self::assertFalse(self::reload($tags[$state])->listable(), 'listable tag of ' . $state);
			self::assertFalse(self::reload($tags[$state])->editable(), 'editable tag of ' . $state);
		}

		// The hooks that check secret pages see secret tags as well.
		self::assertTrue(wire('secretPages')->hidesFrom(self::reload($tags['unpublished']), wire('users')->getGuestUser()), 'guest, tag of unpublished');
		self::assertFalse(self::reload($tags['unpublished'])->isPublic(), 'isPublic, tag of unpublished');
		self::assertTrue(self::reload($tags['public'])->isPublic(), 'isPublic, public tag');

		// Also when a page outside the secret projects uses them.
		foreach (self::SECRET_STATES as $state) {
			Fixtures::addStoredReference(self::page('public_article'), 'tags', $tags[$state]);
		}
		try {
			$secretPages->clearCache();
			foreach (self::SECRET_STATES as $state) {
				self::assertTrue($secretPages->isSecret(self::reload($tags[$state])), 'tag of ' . $state . ', also used by a public page');
			}
			self::assertFalse($secretPages->isSecret(self::reload($tags['public'])), 'tag of the public project');
		} finally {
			wire('database')->exec('DELETE FROM field_tags WHERE pages_id=' . self::page('public_article')->id . ' AND data IN (' . $tags['not_released']->id . ',' . $tags['unpublished']->id . ')');
			$secretPages->clearCache();
		}
	}

	public function testATagIsSecretAsLongAsItIsNamedLikeASecretProject(): void {
		wire('users')->setCurrentUser(self::superuser());
		$tag = self::projectTags()['unpublished'];
		$title = Fixtures::SECRET_PROJECT_TITLES['unpublished'];
		$isSecret = fn (): bool => wire('secretPages')->isSecret(self::reload($tag));
		$rename = function (string $title) use ($tag): void {
			$page = self::reload($tag);
			$page->of(false);
			$page->title = $title;
			$page->save('title');
		};
		$project = function (callable $change, ?string $field = null): void {
			$page = self::reload(self::page('unpublished'));
			$page->of(false);
			$change($page);
			$page->save($field);
		};
		Fixtures::addStoredReference(self::page('public_article'), 'tags', $tag);
		wire('secretPages')->clearCache();
		try {
			self::assertTrue($isSecret(), 'title of the project');
			$rename('  ' . mb_strtoupper($title) . ' ');
			self::assertTrue($isSecret(), 'other case and space around the title');
			$rename(str_replace(' ', "  \t", $title));
			self::assertTrue($isSecret(), 'repeated space in the title');
			$rename('Test Fixture Secret Another Title');
			self::assertFalse($isSecret(), 'title of its own');
			$rename($title);
			self::assertTrue($isSecret(), 'title of the project again');

			$project(fn (Page $page) => $page->title = 'Test Fixture Secret Renamed Project', 'title');
			self::assertFalse($isSecret(), 'project has another title');
			$project(fn (Page $page) => $page->title = $title, 'title');
			self::assertTrue($isSecret(), 'project has the title again');

			$project(fn (Page $page) => $page->removeStatus(Page::statusUnpublished));
			self::assertFalse($isSecret(), 'published');
			$project(function (Page $page): void {
				$page->releasetime_start_activate = 1;
				$page->releasetime_start = time() + 2;
			});
			self::assertTrue($isSecret(), 'before the release time');
			sleep(3);
			self::assertFalse($isSecret(), 'release time reached, nothing saved');
			$project(function (Page $page): void {
				$page->releasetime_start_activate = 0;
				$page->releasetime_start = '';
				$page->addStatus(Page::statusUnpublished);
			});
			self::assertTrue($isSecret(), 'unpublished again');

			// Another project with the same title that is not secret.
			$public = self::reload(self::page('public'));
			$public->of(false);
			$public->title = $title;
			$public->save('title');
			self::assertFalse($isSecret(), 'title of a public project as well');
			wire('database')->exec('UPDATE pages SET status=status | ' . Page::statusTrash . ' WHERE id=' . $public->id);
			wire('secretPages')->clearCache();
			self::assertTrue($isSecret(), 'title of a public project in the trash');
		} finally {
			wire('database')->exec('UPDATE pages SET status=status & ~' . Page::statusTrash . ' WHERE id=' . self::page('public')->id);
			$public = self::reload(self::page('public'));
			$public->of(false);
			$public->title = Fixtures::SECRET_PROJECT_TITLES['public'];
			$public->save('title');
			$rename($title);
			$project(function (Page $page) use ($title): void {
				$page->title = $title;
				$page->addStatus(Page::statusUnpublished);
			});
			wire('database')->exec('DELETE FROM field_tags WHERE pages_id=' . self::page('public_article')->id . ' AND data=' . $tag->id);
			wire('secretPages')->clearCache();
		}
	}

	/**
	 * A tag that only one page uses is secret as long as this page is below a
	 * secret project, at any depth, whatever its status and also right after
	 * it was created or moved.
	 */
	public function testATagIsSecretAsLongAsOnlyPagesBelowASecretProjectUseIt(): void {
		wire('users')->setCurrentUser(self::superuser());
		$pages = wire('pages');
		$secret = self::page('not_released');
		$public = self::page('public');
		$add = function (string $template, Page $parent, string $name, int $status = 1): Page {
			$page = new Page(wire('templates')->get($template));
			$page->parent = $parent;
			$page->name = Fixtures::SECRET_PREFIX . $name;
			$page->title = 'Test Fixture Secret ' . $name;
			$page->status = $status;
			$page->save();

			return $page;
		};
		$created = [];
		try {
			$tag = $created[] = $add('tag', $pages->get('template=tags_container'), 'depth-tag');
			$level1 = $created[] = $add('default_page', $secret, 'depth-1');
			$level2 = $created[] = $add('default_page', $level1, 'depth-2');
			$level3 = $created[] = $add('default_page', $level2, 'depth-3');
			$others = ['unpublished' => Page::statusUnpublished, 'hidden' => Page::statusHidden];
			foreach ($others as $name => $status) {
				$others[$name] = $created[] = $add('default_page', $level2, 'depth-' . $name, Page::statusOn | $status);
			}
			$isSecret = function () use ($tag): bool {
				wire('secretPages')->clearCache();

				return in_array($tag->id, wire('secretPages')->getSecretTagIds(), true);
			};
			foreach (['project' => $secret, 'child' => $level1, 'grandchild' => $level2, 'deepest' => $level3] + $others as $label => $page) {
				Fixtures::addStoredReference($page, 'tags', $tag);
				self::assertTrue($isSecret(), $label);
				wire('database')->exec('DELETE FROM field_tags WHERE data=' . $tag->id);
				self::assertFalse($isSecret(), $label . ', not used');
			}

			Fixtures::addStoredReference($level3, 'tags', $tag);
			foreach ([[$public, false], [$secret, true]] as [$parent, $expected]) {
				$pages->uncacheAll();
				$moved = $pages->get($level1->id);
				$moved->of(false);
				$moved->parent = $pages->get($parent->id);
				$moved->save();
				self::assertSame($expected, $isSecret(), 'moved below ' . $parent->name);
			}
		} finally {
			wire('database')->exec('DELETE FROM field_tags WHERE data=' . (int) ($created[0]->id ?? 0));
			foreach (array_reverse($created) as $page) {
				$pages->delete($page, true);
			}
			wire('secretPages')->clearCache();
		}
	}

	/**
	 * The files of a whole branch (page, children, repeater items) follow it at
	 * once: below a secret project they are secured, below a public one public.
	 * Files in the trash are never public, or a branch of a secret project
	 * would get public files there, where it is no longer below the project.
	 */
	public function testFilesFollowABranchThatMovesOrGoesToTheTrash(): void {
		wire('users')->setCurrentUser(self::superuser());
		$pages = wire('pages');
		$branch = [];
		$reload = function (string $key) use (&$branch): Page {
			wire('pages')->uncacheAll();
			$page = self::reload($branch[$key]);
			$page->of(false);

			return $page;
		};
		$assertAll = function (string $expected, string $message) use (&$branch): void {
			foreach ($branch as $key => $page) {
				self::assertDirectory($expected, $page, $message . ', ' . $key);
			}
		};
		$move = function (string $state) use ($reload): void {
			$page = $reload('page');
			$page->parent = self::page($state);
			wire('pages')->save($page);
		};
		try {
			$parent = self::page('public');
			foreach (['page', 'child', 'grandchild'] as $key) {
				$page = new Page(wire('templates')->get('default_page'));
				$page->parent = $parent;
				$page->name = Fixtures::SECRET_PREFIX . 'branch-' . $key;
				$page->title = 'Test Fixture Secret Branch';
				$page->save();
				$branch[$key] = $page;
				Fixtures::addGeneratedImage($page, 'main_image', Fixtures::SECRET_IMAGE, 60, 40);
				$parent = $reload($key);
			}
			$child = $reload('child');
			$item = $child->contents->getNewItem();
			$item->of(false);
			$item->repeater_matrix_type = 6;
			$item->save();
			$child->save();
			Fixtures::addGeneratedImage($item, 'image', Fixtures::SECRET_ITEM_IMAGE, 60, 40);
			$branch['item'] = $item;
			$assertAll('public', 'below the public project');

			foreach (self::SECRET_STATES as $state) {
				$move($state);
				$assertAll('secure', 'moved below ' . $state);

				$pages->trash($reload('page'));
				$assertAll('secure', 'trashed below ' . $state);
				foreach (array_keys($branch) as $key) {
					PagefilesManager::_path($reload($key));
				}
				$assertAll('secure', 'trashed below ' . $state . ', files used');

				$pages->restore($reload('page'));
				self::assertSame(self::page($state)->id, $reload('page')->parent->id, 'restored below ' . $state);
				$assertAll('secure', 'restored below ' . $state);

				$move('public');
				$assertAll('public', 'moved from ' . $state . ' below the public project');
			}

			$pages->trash($reload('page'));
			$assertAll('secure', 'trashed below the public project');
			$pages->restore($reload('page'));
			$assertAll('public', 'restored below the public project');
		} finally {
			if ($branch) {
				$pages->delete($reload('page'), true);
			}
		}
	}

	public function testTwoFilesDirectoriesOfAPageAreLogged(): void {
		$info = self::page('not_released_info');
		$config = wire('config');
		$public = $config->paths->files . $info->id . '/';
		self::assertDirectoryDoesNotExist($public);
		self::assertDirectoryExists($config->paths->files . $config->pagefileSecurePathPrefix . $info->id . '/');

		mkdir($public);
		try {
			$before = count(wire('log')->getLines(\ProcessWire\SecretPages::LOG_NAME, ['limit' => 100000]));
			wire('secretPages')->syncFileDirectories(self::page('not_released'));
			$lines = wire('log')->getLines(\ProcessWire\SecretPages::LOG_NAME, ['limit' => 100000]);
			self::assertGreaterThan($before, count($lines), 'log entry');
			self::assertStringContainsString('Page ' . $info->id . ' has two files directories', implode("\n", $lines));
			self::assertDirectoryExists($public, 'Nothing is deleted.');
		} finally {
			if (is_dir($public)) {
				rmdir($public);
			}
		}
	}

	private function autocomplete(): string {
		wire('input')->get->{'title%'} = 'Test Fixture Secret';
		wire('input')->get->get = 'title';
		wire('input')->get->limit = '100';
		ob_start();
		try {
			$result = (string) @self::process('ProcessPageSearch')->executeFor();
		} finally {
			$result = ob_get_clean() . $result;
		}
		foreach (['title%', 'get', 'limit'] as $key) {
			unset(wire('input')->get->$key);
		}

		return $result;
	}

	private function imageDialog(int $id): string {
		wire('input')->get->id = (string) $id;
		// Thumbnails would write image variations: use the original images.
		$noSize = wire()->addHookBefore('Pageimage::size', function (HookEvent $event): void {
			$event->replace = true;
			$event->return = $event->object;
		});
		try {
			$dialog = self::process('ProcessPageEditImageSelect');

			return (string) $dialog->execute();
		} finally {
			wire()->removeHook($noSize);
			unset(wire('input')->get->id);
		}
	}

	private function pageTree(int $id): string {
		wire('input')->get->id = (string) $id;
		wire('input')->get->render = 'JSON';
		wire('config')->ajax = true;
		ob_start();
		try {
			return (string) @self::process('ProcessPageList')->execute();
		} finally {
			ob_end_clean();
			unset(wire('input')->get->id, wire('input')->get->render);
			wire('config')->ajax = false;
		}
	}

	/**
	 * Stores a page in the field page_reference of the host, as a superuser.
	 */
	private function storeReference(Page $host, Page $target): void {
		$previous = wire('user');
		wire('users')->setCurrentUser(self::superuser());
		try {
			$host = self::reload($host);
			$host->of(false);
			$host->page_reference = $target;
			wire('pages')->save($host, ['quiet' => true]);
		} finally {
			wire('users')->setCurrentUser($previous);
		}
		self::assertSame($target->id, (int) wire('database')->query('SELECT data FROM field_page_reference WHERE pages_id=' . (int) $host->id)->fetchColumn(), 'stored reference');
		wire('pages')->uncacheAll();
	}

	private function listerColumn(Page $host, string $fieldName): string {
		$lister = self::process('ProcessPageLister');
		$method = new \ReflectionMethod($lister, 'buildListerTableCol');
		$method->setAccessible(true);

		return (string) $method->invoke($lister, $host, [$fieldName => wire('fields')->get($fieldName)], $fieldName);
	}

	/**
	 * @param array<string, string> $query
	 */
	private function searchJson(array $query): string {
		foreach ($query as $key => $value) {
			wire('input')->get->$key = $value;
		}
		wire('config')->ajax = true;
		ob_start();
		try {
			$result = (string) @self::process('ProcessPageSearch')->executeFor();
		} finally {
			$result = ob_get_clean() . $result;
			wire('config')->ajax = false;
			foreach (array_keys($query) as $key) {
				unset(wire('input')->get->$key);
			}
		}

		return $result;
	}

	private function sortRequest(int $parentId, int $id): void {
		$post = wire('input')->post;
		// A valid token: without one ProcessPageSort stops before its own checks.
		$csrf = wire('session')->CSRF;
		$tokenName = $csrf->getTokenName();
		$post->$tokenName = $csrf->getTokenValue();
		$post->sort = (string) $id;
		$post->parent_id = (string) $parentId;
		$post->id = (string) $id;
		try {
			self::process('ProcessPageSort')->execute();
		} finally {
			unset($post->sort, $post->parent_id, $post->id, $post->$tokenName);
		}
	}

	/**
	 * Tag pages of the three fixture projects, by state.
	 *
	 * @return array<string, Page>
	 */
	private static function projectTags(): array {
		$tags = [];
		foreach (wire('pages')->find('template=tag, name^=' . Fixtures::SECRET_PREFIX . ', include=all') as $tag) {
			foreach (Fixtures::SECRET_PROJECT_TITLES as $state => $title) {
				if ($tag->name === self::page($state)->name) {
					$tags[$state] = $tag;
				}
			}
		}
		ksort($tags);

		return $tags;
	}

	private static function reload(Page $page): Page {
		return wire('pages')->get('id=' . $page->id . ', include=all');
	}

	private function withoutRedirects(callable $callback): string {
		$hook = wire('session')->addHookBefore('redirect', function (HookEvent $event): void {
			$event->replace = true;
			throw new \RuntimeException('Unexpected redirect.');
		});
		try {
			return (string) $callback();
		} finally {
			wire('session')->removeHook($hook);
		}
	}

	private function catchError(callable $callback): ?\Throwable {
		try {
			$callback();
		} catch (\Throwable $e) {
			return $e;
		}

		return null;
	}

	/**
	 * Inputfield of the field pageaccess_permissions on the public info page,
	 * with the given permission ids stored (in memory only), as the page
	 * editor builds it.
	 *
	 * @param int[] $stored
	 */
	private function permissionsInputfield(array $stored): \ProcessWire\InputfieldSelect {
		$page = self::page('public_info');
		$page->of(false);
		$page->set('pageaccess_permissions', $stored);
		$inputfield = wire('fields')->get('pageaccess_permissions')->getInputfield($page);
		self::assertInstanceOf(\ProcessWire\InputfieldSelect::class, $inputfield);
		$inputfield->attr('value', $page->getUnformatted('pageaccess_permissions'));

		return $inputfield;
	}

	/**
	 * Ids the field offers on a new page of a template that carries it, below
	 * the home page (outside of any project).
	 *
	 * @return int[]
	 */
	private function selectable(string $fieldName): array {
		$inputfield = $this->pageInputfield($fieldName, null);

		return $inputfield->getSelectablePages($inputfield->hasPage)->explode('id');
	}

	/**
	 * Inputfield of a page reference field on a new page of a template that
	 * carries the field, with the given stored value.
	 */
	private function pageInputfield(string $fieldName, Page|PageArray|null $value): \ProcessWire\InputfieldPage {
		$field = wire('fields')->get($fieldName);
		self::assertNotNull($field, 'Field ' . $fieldName . ' is missing.');
		$template = null;
		foreach (wire('templates') as $candidate) {
			if ($candidate->hasField($field)) {
				$template = $candidate;
				break;
			}
		}
		$host = new Page($template);
		$host->parent = wire('pages')->get('/');
		$inputfield = $field->getInputfield($host);
		$inputfield->set('hasPage', $host);
		if ($value !== null) {
			$inputfield->attr('value', $value);
		}

		return $inputfield;
	}

	private function setUnpublished(Page $project, bool $unpublished): void {
		$previous = wire('user');
		wire('users')->setCurrentUser(self::superuser());
		try {
			$project = wire('pages')->get('id=' . $project->id . ', include=all');
			$project->of(false);
			$unpublished ? $project->addStatus(Page::statusUnpublished) : $project->removeStatus(Page::statusUnpublished);
			wire('pages')->save($project, ['quiet' => true]);
		} finally {
			wire('users')->setCurrentUser($previous);
		}
		wire('pages')->uncacheAll();
	}

	/**
	 * Changes the release start in the database only, like time passing: no
	 * hook of a page save runs.
	 */
	private function setReleaseStartInDatabase(Page $project, int $time): void {
		$statement = wire('database')->prepare('UPDATE field_releasetime_start SET data=:data WHERE pages_id=:id');
		$statement->execute([':data' => date('Y-m-d H:i:s', $time), ':id' => $project->id]);
		self::assertSame(1, $statement->rowCount(), 'release start of ' . $project->id);
		wire('pages')->uncacheAll();
		wire('secretPages')->clearCache();
	}

	private static function assertDirectory(string $expected, Page $page, string $message): void {
		$config = wire('config');
		$public = is_dir($config->paths->files . $page->id);
		$secure = is_dir($config->paths->files . $config->pagefileSecurePathPrefix . $page->id);
		$actual = $public && $secure ? 'both' : ($public ? 'public' : ($secure ? 'secure' : 'none'));
		self::assertSame($expected, $actual, $message . ' (page ' . $page->id . ')');
	}

	private static function assertNoSecretProject(string $output, string $message): void {
		$body = str_replace('\/', '/', $output);
		foreach (self::SECRET_STATES as $state) {
			self::assertStringNotContainsString(Fixtures::SECRET_PROJECT_TITLES[$state], $body, $message);
			self::assertStringNotContainsString('/' . self::page($state)->name . '/', $body, $message);
		}
	}

	/**
	 * Ids of the secret projects and of their pages (without repeater items).
	 *
	 * @return int[]
	 */
	private static function secretIds(): array {
		$ids = [];
		foreach (self::SECRET_STATES as $state) {
			foreach (['', '_info', '_article', '_portrait'] as $suffix) {
				$ids[] = self::page($state . $suffix)->id;
			}
		}

		return $ids;
	}

	/**
	 * @return int[]
	 */
	private static function publicIds(): array {
		return array_map(fn (string $suffix) => self::page('public' . $suffix)->id, ['', '_info', '_article', '_portrait']);
	}

	/**
	 * @return int[]
	 */
	private static function ids(mixed $value): array {
		if ($value instanceof Page) {
			return $value->id ? [$value->id] : [];
		}

		return $value instanceof PageArray ? array_map('intval', $value->explode('id')) : [];
	}

	/**
	 * @param array<string, string> $values
	 */
	private static function input(array $values): WireInputData {
		return new WireInputData($values);
	}

	/**
	 * A fixture page, loaded again.
	 */
	private static function page(string $key): Page {
		return wire('pages')->get('id=' . self::$p[$key]->id . ', include=all');
	}

	private function asUser(string $who): void {
		// Find results stay in memory per selector, whoever asks.
		wire('pages')->uncacheAll();
		wire('users')->setCurrentUser(match ($who) {
			'guest' => wire('users')->getGuestUser(),
			'superuser' => self::superuser(),
			default => self::$users[$who],
		});
	}

	/**
	 * Makes this an admin request: the current page uses the template admin.
	 */
	private function inAdmin(): void {
		wire('pages')->uncacheAll();
		wire()->wire('page', wire('pages')->get((int) wire('config')->adminRootPageID));
	}

	private function notInAdmin(): void {
		wire('pages')->uncacheAll();
		wire()->wire('page', wire('pages')->get('/'));
	}

	/**
	 * A new instance of an admin process: the instances keep the page of an
	 * earlier call, and a request uses only one.
	 */
	private static function process(string $name): \ProcessWire\Module {
		$module = wire('modules')->getModule($name, ['noCache' => true]);
		self::assertNotNull($module, $name);

		return $module;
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

		return $users->get('id=' . $user->id);
	}

	private static function cleanUp(): void {
		wire('users')->setCurrentUser(self::superuser());
		Fixtures::deleteSecretProjectRoles();
		Fixtures::deleteSecretPagesTree();
		foreach (wire('users')->find('name^=' . self::USER_PREFIX . ', include=all') as $user) {
			wire('users')->delete($user);
		}
		self::$p = [];
		self::$r = [];
		self::$users = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		wire('pages')->uncacheAll();
	}
}
