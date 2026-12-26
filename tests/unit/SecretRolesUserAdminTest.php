<?php

declare(strict_types=1);
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ProcessWire\Notice;
use ProcessWire\Page;
use ProcessWire\Role;
use ProcessWire\User;
use ProcessWire\WireInputData;
use Tests\Support\Fixtures;

use function ProcessWire\wire;

/**
 * Roles of secret projects in the user management of the admin: accounts
 * that may manage users ("user-admin") but may not see secret pages get no
 * name or title of such a role, neither in the roles field of the user
 * editor, the filter and the column of the user Lister, the plain user list,
 * the "Users" navigation nor in messages of a save. A user who holds such a
 * role keeps it when such an account saves the user. The table "Who can
 * access this page?" of the page editor lists no such role for editors
 * either. Superusers and roles with "page-view-not-released" see the names.
 */
final class SecretRolesUserAdminTest extends TestCase {
	private const PREFIX = 'test-fixture-secret-useradmin-';
	private const SECRET_STATES = ['not_released', 'unpublished'];

	/**
	 * A role of the secret project "not_released" whose name and title are
	 * common words of the user management (links "edit/?id=", column "Name").
	 */
	private const GENERIC_ROLE = 'edit';

	private const GENERIC_TITLE = 'Name';

	/** @var array<string, Page> */
	private static array $p = [];

	/** @var array<string, Page> roles and permissions of the projects */
	private static array $r = [];

	/** @var array<string, User> */
	private static array $users = [];

	/**
	 * Roles that only appear in the access settings of a template as roles that
	 * may add pages: "secret" (project "unpublished") and "public".
	 *
	 * @var array<string, Role>
	 */
	private static array $adders = [];

	/** @var array<string, mixed>|null access settings to restore, see grantAccessToFixtureRoles() */
	private ?array $templateAccess = null;

	private ?Page $previousPage = null;

	private mixed $previousProcess = null;

	public static function setUpBeforeClass(): void {
		wire('users')->setCurrentUser(self::superuser());
		try {
			self::cleanUp();
			wire('users')->setCurrentUser(self::superuser());
			self::$p = Fixtures::createSecretPagesTree();
			self::$r = Fixtures::createSecretProjectRoles(self::$p);
			$manage = ['page-edit', 'user-admin', 'user-admin-all'];
			self::$users['manager'] = self::newUser('manager', [self::newRole('manager', [...$manage, 'page-lister'])]);
			self::$users['nolister'] = self::newUser('nolister', [self::newRole('nolister', $manage)]);
			// Manages only users with the role "redakteur" (user-admin-all is installed).
			self::$users['limited'] = self::newUser('limited', [self::newRole('limited', ['page-edit', 'user-admin', 'user-admin-redakteur', 'page-lister'])]);
			self::$users['seer'] = self::newUser('seer', [self::newRole('seer', [...$manage, 'page-lister', 'page-view-not-released'])]);
			self::$users['plainseer'] = self::newUser('plainseer', [self::newRole('plainseer', [...$manage, 'page-view-not-released'])]);
			// Edits pages like the role "redakteur" (page-publish is installed).
			self::$users['pageseer'] = self::newUser('pageseer', [self::newRole('pageseer', ['page-view', 'page-edit', 'page-publish', 'page-view-not-released'])]);
			self::$users['editor'] = self::newUser('editor', [wire('roles')->get('redakteur')]);
			self::$r['role_generic'] = self::newGenericRole();
			self::$adders['secret'] = self::newRole('adder-secret', ['page-view'], self::$p['unpublished']);
			self::$adders['public'] = self::newRole('adder-public', ['page-view'], self::$p['public']);
			self::$users['member'] = self::newUser('member', [
				wire('roles')->get('redakteur'),
				self::$r['role_not_released'],
				self::$r['role_unpublished'],
				self::$r['role_public'],
				self::$r['role_generic'],
			]);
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
		$this->previousProcess = wire('process');
		wire('pages')->uncacheAll();
	}

	protected function tearDown(): void {
		$this->restoreTemplateAccess();
		foreach (['id', 'renderInputfieldAjax'] as $key) {
			wire('input')->get->remove($key);
		}
		wire()->wire('page', $this->previousPage);
		wire()->wire('process', $this->previousProcess);
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		wire('config')->ajax = false;
	}

	public function testTestSetupHasTheAccountsAndSecretRoles(): void {
		$ids = array_map(fn (User $user) => $user->id, [...array_values(self::$users), self::superuser()]);
		self::assertSame($ids, array_values(array_unique($ids)), 'All accounts must be different users.');
		self::assertNotSame(0, wire('permissions')->get('user-admin-all')->id, 'The permission user-admin-all must be installed.');

		foreach (['manager', 'nolister', 'limited', 'editor'] as $who) {
			$user = self::$users[$who];
			self::assertFalse($user->isSuperuser(), $who);
			self::assertFalse($user->hasPermission('page-view-not-released'), $who);
		}
		foreach (['manager', 'nolister', 'limited', 'seer'] as $who) {
			self::assertTrue(self::$users[$who]->hasPermission('user-admin'), $who);
		}
		self::assertTrue(self::$users['manager']->hasPermission('page-lister'));
		self::assertFalse(self::$users['nolister']->hasPermission('page-lister'));
		self::assertFalse(self::$users['limited']->hasPermission('user-admin-all'));
		self::assertFalse(self::$users['editor']->hasPermission('user-admin'));
		self::assertTrue(self::$users['seer']->hasPermission('page-view-not-released'));

		$secretPages = wire('secretPages');
		foreach (self::SECRET_STATES as $state) {
			self::assertTrue($secretPages->isSecretRole(self::role($state)), $state);
			self::assertContains(self::role($state)->id, self::storedRoleIds(self::$users['member']), $state);
		}
		self::assertFalse($secretPages->isSecretRole(self::role('public')));
		self::assertTrue($secretPages->isSecretRole(self::role('generic')));
		self::assertEqualsCanonicalizing(
			[self::role('not_released')->id, self::role('unpublished')->id, self::role('generic')->id],
			array_values(array_intersect($secretPages->getSecretRoleIds(), self::allFixtureRoleIds())),
			'secret roles among the fixture roles'
		);
	}

	public function testUserEditorShowsNoSecretRoleButKeepsTheStoredOnes(): void {
		$placeholder = wire('secretPages')->getPlaceholderLabel();
		foreach (['manager', 'limited'] as $who) {
			$this->asUser($who);
			$this->inAdmin();
			$inputfield = $this->rolesInputfield(self::$users['member']);
			$output = $inputfield->render();
			self::assertStringContainsString(self::role('public')->name, $output, 'The instrument: ' . $who . ' sees the names of other roles.');
			self::assertNoSecretRole($output, $who . ', user editor');
			self::assertStringContainsString($placeholder, $output, $who . ': the stored secret roles stay with the placeholder.');

			// A user without secret roles is not offered any either.
			$output = $this->rolesInputfield(self::$users['editor'])->render();
			self::assertNoSecretRole($output, $who . ', user editor of a user without secret roles');
			self::assertStringNotContainsString($placeholder, $output, $who);
			foreach (self::SECRET_STATES as $state) {
				self::assertStringNotContainsString("value='" . self::role($state)->id . "'", $output, $who . ' ' . $state);
			}
		}

		foreach (['seer', 'superuser'] as $who) {
			$this->asUser($who);
			$this->inAdmin();
			$output = $this->rolesInputfield(self::$users['editor'])->render();
			foreach (self::SECRET_STATES as $state) {
				self::assertStringContainsString(self::role($state)->name, $output, $who . ' ' . $state);
			}
			self::assertStringNotContainsString($placeholder, $this->rolesInputfield(self::$users['member'])->render(), $who);
		}
	}

	public function testSavingAUserKeepsItsSecretRoles(): void {
		$member = self::$users['member'];
		$this->asUser('manager');
		$this->inAdmin();
		$process = $this->userProcess();
		try {
			$inputfield = $this->rolesInputfield($member);
			// As a browser sends the form: every checked box.
			preg_match_all("/<input[^>]*checked[^>]*value='(\\d+)'|<input[^>]*value='(\\d+)'[^>]*checked/", $inputfield->render(), $matches);
			$posted = array_values(array_filter(array_merge($matches[1], $matches[2])));
			self::assertNotEmpty($posted, 'The instrument: the form has checked roles.');
			$values = ['roles' => $posted];
			$inputfield->processInput(new WireInputData($values));

			$user = self::reload($member);
			$user->of(false);
			$user->setQuietly('_rolesPrevious', clone $user->roles);
			$user->roles = $inputfield->attr('value');
			wire('pages')->save($user);
		} finally {
			$this->removeHooksOf($process);
		}

		$stored = self::storedRoleIds($member);
		foreach (['not_released', 'unpublished', 'public'] as $state) {
			self::assertContains(self::role($state)->id, $stored, 'role ' . $state . ' after saving');
		}
		self::assertContains(wire('roles')->get('redakteur')->id, $stored);
	}

	public function testSaveMessagesNameNoSecretRole(): void {
		$member = self::$users['member'];
		$this->asUser('limited');
		$this->inAdmin();
		$notices = wire('notices');
		$before = $notices->count();
		$process = $this->userProcess();
		try {
			self::assertTrue(self::reload($member)->editable(), 'The limited account may edit the member (role redakteur).');
			// A changed request removes a secret role that the account may not assign.
			$user = self::reload($member);
			$user->of(false);
			$user->setQuietly('_rolesPrevious', clone $user->roles);
			$user->roles->remove(self::role('not_released'));
			$user->roles->remove(self::role('unpublished'));
			$user->roles->remove(self::role('generic'));
			wire('pages')->save($user);
		} finally {
			$this->removeHooksOf($process);
		}

		$texts = [];
		foreach ($notices->slice($before) as $notice) {
			self::assertInstanceOf(Notice::class, $notice);
			$texts[] = (string) $notice->text;
		}
		$output = implode("\n", $texts);
		self::assertNotSame('', $output, 'The instrument: ProcessWire reports the role it restored.');
		self::assertNoSecretRole($output, 'save messages');
		self::assertDoesNotMatchRegularExpression('/(?<![\w-])' . self::GENERIC_ROLE . '(?![\w-])/', $output, 'save messages: name of the generic role');
		self::assertContains(self::role('generic')->id, self::storedRoleIds($member), 'ProcessWire keeps the generic role');

		// Other messages stay, even with the name of a secret role as a word.
		$secretPages = wire('secretPages');
		$process = wire('modules')->getModule('ProcessUser', ['noInit' => true]);
		foreach (['Role ' . self::GENERIC_ROLE . ' may not be added because of edit/?id=1', 'Open edit/?id=1 to ' . self::GENERIC_ROLE . ' the user.'] as $other) {
			self::assertSame($other, $secretPages->maskSecretRoleInUserMessage($other));
		}
		self::assertSame(
			sprintf($process->_('You are not allowed to remove role: %s'), $secretPages->getPlaceholderLabel()),
			$secretPages->maskSecretRoleInUserMessage(sprintf($process->_('You are not allowed to remove role: %s'), self::GENERIC_ROLE))
		);
		$stored = self::storedRoleIds($member);
		foreach (self::SECRET_STATES as $state) {
			self::assertContains(self::role($state)->id, $stored, 'ProcessWire keeps the role ' . $state);
		}
	}

	public function testListerFilterOffersNoSecretRole(): void {
		foreach (['manager', 'editor'] as $who) {
			$this->asUser($who);
			$this->inAdmin();
			$output = $this->listerRoleFilter();
			self::assertStringContainsString(self::role('public')->name, $output, 'The instrument: ' . $who . ' gets the role options.');
			self::assertNoSecretRole($output, $who . ', Lister filter');
		}
		foreach (['seer', 'superuser'] as $who) {
			$this->asUser($who);
			$this->inAdmin();
			$output = $this->listerRoleFilter();
			foreach (self::SECRET_STATES as $state) {
				self::assertStringContainsString(self::role($state)->name, $output, $who . ' ' . $state);
			}
		}
	}

	public function testListerColumnShowsNoSecretRole(): void {
		$this->asUser('manager');
		$this->inAdmin();
		$output = $this->listerColumn(self::reload(self::$users['member']), 'roles');
		self::assertStringContainsString(self::role('public')->name, $output, 'The instrument: the column lists the roles.');
		self::assertNoSecretRole($output, 'Lister column');

		$this->asUser('seer');
		$this->inAdmin();
		$output = $this->listerColumn(self::reload(self::$users['member']), 'roles');
		foreach (self::SECRET_STATES as $state) {
			self::assertStringContainsString(self::role($state)->name, $output, 'seer ' . $state);
		}
	}

	public function testListerOfTheUserManagementLeavesSecretRolesOut(): void {
		// ProcessUser renders the column roles with the delimiter ", ", one role at a time.
		$public = self::role('public')->name;
		$this->asUser('manager');
		$this->inAdmin();
		$output = $this->userLister();
		self::assertStringContainsString(self::$users['member']->name, $output, 'The instrument: the Lister lists the member.');
		self::assertStringContainsString('redakteur, ' . $public, $output, 'The visible roles follow each other with one delimiter.');
		self::assertNoSecretRole($output, 'Lister of the user management');
		self::assertStringNotContainsString(', , ', $output, 'no empty entry');
		self::assertDoesNotMatchRegularExpression('#, \s*</td>#', $output, 'no delimiter at the end');
		self::assertDoesNotMatchRegularExpression('#<td>\s*, #', $output, 'no delimiter at the start');
		self::assertStringNotContainsString(\ProcessWire\SecretPages::LISTER_MARKER, $output);
		self::assertStringNotContainsString(', ' . self::GENERIC_ROLE, $output, 'name of the generic role');

		$this->asUser('seer');
		$this->inAdmin();
		$output = $this->userLister();
		foreach (self::SECRET_STATES as $state) {
			self::assertStringContainsString(self::role($state)->name, $output, 'seer ' . $state);
		}
		self::assertStringContainsString(', ' . self::GENERIC_ROLE, $output, 'seer: generic role');
	}

	public function testUserListMasksOnlyTheLinesOfSecretRoles(): void {
		$this->asUser('plainseer');
		$this->inAdmin();
		$seen = $this->plainUserList();
		self::assertStringContainsString('(' . self::GENERIC_ROLE . ')</span>', $seen, 'The instrument: the seer sees the generic role.');

		$this->asUser('nolister');
		$this->inAdmin();
		$output = $this->plainUserList();
		self::assertStringNotContainsString('(' . self::GENERIC_ROLE . ')</span>', $output);
		self::assertSame(substr_count($seen, "'edit/?id="), substr_count($output, "'edit/?id="), 'The links to the users stay.');
		self::assertSame(substr_count($seen, self::GENERIC_TITLE) - 1, substr_count($output, self::GENERIC_TITLE), 'Only the title of the role is replaced (column header stays).');
		self::assertStringContainsString(self::$users['member']->name, $output);
	}

	public function testSecretRolesAreKeptUntilARoleChanges(): void {
		wire('users')->setCurrentUser(self::superuser());
		$secretPages = wire('secretPages');
		$public = self::role('public');
		self::assertNotContains($public->id, $secretPages->getSecretRoleIds());
		$table = wire('fields')->get('project')->getTable();
		wire('database')->exec("UPDATE `$table` SET data=" . (int) self::$p['not_released']->id . ' WHERE pages_id=' . (int) $public->id);
		try {
			self::assertNotContains($public->id, $secretPages->getSecretRoleIds(), 'kept: no query per call');
			self::assertFalse($secretPages->isSecretRole($public), 'kept for the single role as well');

			$role = self::role('public');
			$role->of(false);
			$role->project = self::$p['not_released'];
			wire('roles')->save($role);
			self::assertContains($public->id, $secretPages->getSecretRoleIds(), 'Saving a role forgets the known secret roles.');
		} finally {
			$role = self::role('public');
			$role->of(false);
			$role->project = self::$p['public'];
			wire('roles')->save($role);
		}
		self::assertNotContains($public->id, $secretPages->getSecretRoleIds());
	}

	/**
	 * A search with conditions of the user leaves out secret projects. Which
	 * roles belong to them stays known, also when this is asked again during
	 * the search.
	 */
	public function testSecretRolesStayKnownDuringASearch(): void {
		$secretPages = wire('secretPages');
		$expected = $secretPages->getSecretRoleIds();
		foreach (self::SECRET_STATES as $state) {
			self::assertContains(self::role($state)->id, $expected, $state);
		}

		$this->asUser('manager');
		$this->inAdmin();
		$selector = 'template=project, id=' . self::$p['not_released']->id . ', include=all';
		self::assertSame(1, wire('pages')->count($selector), 'before the search');
		$secretPages->startUserSearch();
		try {
			self::assertSame(0, wire('pages')->count($selector), 'The search leaves out the project.');
			$secretPages->clearCache();
			wire('pages')->uncacheAll();
			self::assertSame($expected, $secretPages->getSecretRoleIds());
		} finally {
			$secretPages->endUserSearch();
			$secretPages->clearCache();
		}
	}

	/**
	 * ProcessWire reads roles and permissions by name while it checks the
	 * access of a user: a permission that is not found counts as not
	 * installed, and that can allow more. A search changes nothing about it.
	 */
	public function testASearchStillFindsRolesAndPermissions(): void {
		$items = array_filter(self::$r, fn (Page $item) => in_array($item->template->name, ['role', 'permission'], true));
		self::assertArrayHasKey('permission_loose', $items);
		$secretPages = wire('secretPages');
		$this->asUser('manager');
		$this->inAdmin();
		$secretPages->startUserSearch();
		try {
			foreach ($items as $key => $item) {
				$type = $item instanceof Role ? 'roles' : 'permissions';
				self::assertSame($item->id, wire($type)->get($item->name)->id, $key);
			}
			$all = [];
			foreach (wire('permissions') as $permission) {
				$all[] = $permission->id;
			}
			self::assertContains(self::$r['permission_loose']->id, $all, 'list of all permissions');
		} finally {
			$secretPages->endUserSearch();
		}
	}

	public function testHiddenPermissionsAreKeptUntilARoleOrPermissionChanges(): void {
		wire('users')->setCurrentUser(self::superuser());
		$isHidden = fn (Page $permission): bool => in_array($permission->id, wire('secretPages')->getHiddenPermissionIds(), true);
		foreach (self::SECRET_STATES as $state) {
			self::assertTrue($isHidden(self::$r['permission_' . $state]), $state);
		}
		self::assertFalse($isHidden(self::$r['permission_public']), 'public');
		$loose = self::$r['permission_loose'];
		self::assertTrue($isHidden($loose), 'no role grants it');

		$change = function (string $method) use ($loose): void {
			$role = self::role('public');
			$role->of(false);
			$role->$method($loose);
			wire('roles')->save($role);
		};
		$change('addPermission');
		try {
			self::assertFalse($isHidden($loose), 'a role of a public project grants it');
		} finally {
			$change('removePermission');
		}
		self::assertTrue($isHidden($loose), 'no role grants it any more');

		$new = wire('permissions')->add(Fixtures::SECRET_ROLE_PREFIX . 'permission-new');
		try {
			self::assertTrue($isHidden($new), 'new permission');
		} finally {
			wire('permissions')->delete($new);
		}
		self::assertFalse($isHidden($new), 'deleted permission');
	}

	/**
	 * The field "permissions" outside of a search: options and labels.
	 */
	public function testPermissionsFieldNamesNoPermissionOfASecretProject(): void {
		$hidden = [self::$r['permission_not_released'], self::$r['permission_unpublished'], self::$r['permission_loose']];
		$shown = [self::$r['permission_public'], self::$r['permission_shared']];
		$placeholder = wire('secretPages')->getPlaceholderLabel();
		$role = self::role('not_released');
		foreach (['manager' => true, 'seer' => false] as $who => $hides) {
			$this->asUser($who);
			$this->inAdmin();
			$inputfield = wire('fields')->get('permissions')->getInputfield($role);
			self::assertInstanceOf(\ProcessWire\InputfieldPage::class, $inputfield);
			$offered = $inputfield->getSelectablePages($role)->explode('id');
			foreach ($hidden as $permission) {
				self::assertSame(!$hides, in_array($permission->id, $offered, true), $who . ', ' . $permission->name);
				self::assertSame($hides, $inputfield->getPageLabel($permission) === $placeholder, $who . ', label, ' . $permission->name);
			}
			foreach ($shown as $permission) {
				self::assertContains($permission->id, $offered, $who . ', ' . $permission->name);
				self::assertNotSame($placeholder, $inputfield->getPageLabel($permission), $who . ', label, ' . $permission->name);
			}
		}
	}

	public function testUserListWithoutListerShowsNoSecretRole(): void {
		self::assertContains('roles', (array) wire('modules')->getConfig('ProcessUser', 'showFields'), 'The user list shows the column roles.');

		$this->asUser('nolister');
		$this->inAdmin();
		$output = $this->plainUserList();
		self::assertStringContainsString(self::$users['member']->name, $output, 'The instrument: the list shows the member.');
		self::assertStringContainsString(self::role('public')->name, $output, 'The instrument: the list shows the roles of the member.');
		self::assertNoSecretRole($output, 'user list without Lister');

		$this->asUser('seer');
		$this->inAdmin();
		$output = $this->plainUserList();
		foreach (self::SECRET_STATES as $state) {
			self::assertStringContainsString(self::role($state)->name, $output, 'seer ' . $state);
		}
	}

	public function testUsersNavigationListsNoSecretRole(): void {
		$this->asUser('manager');
		$this->inAdmin();
		$output = $this->navigation();
		self::assertStringContainsString(self::role('public')->name, $output, 'The instrument: the navigation lists roles.');
		self::assertNoSecretRole($output, 'Users navigation');
		foreach (self::SECRET_STATES as $state) {
			self::assertStringNotContainsString('roles=' . self::role($state)->id, $output, $state);
		}

		foreach (['seer', 'superuser'] as $who) {
			$this->asUser($who);
			$this->inAdmin();
			$output = $this->navigation();
			foreach (self::SECRET_STATES as $state) {
				self::assertStringContainsString(self::role($state)->name, $output, $who . ' ' . $state);
			}
		}
	}

	public function testRoleSearchesFindNoRoleForNonSuperusers(): void {
		// Role pages belong to the admin tree: searches with access check do
		// not find them for other users than superusers.
		$this->asUser('manager');
		$this->inAdmin();
		$output = $this->listerAutocomplete();
		self::assertStringContainsString('"status":1', $output);
		self::assertNoSecretRole($output, 'Lister autocomplete');

		$this->asUser('superuser');
		$this->inAdmin();
		self::assertStringContainsString(self::role('not_released')->name, $this->listerAutocomplete(), 'The instrument: superusers find the roles.');
	}

	public function testAccessTableOfThePageEditorListsNoSecretRole(): void {
		$this->grantAccessToFixtureRoles();
		$secret = [
			self::role('not_released')->name,
			self::role('unpublished')->name,
			self::GENERIC_ROLE,
			self::$adders['secret']->name,
		];
		$public = [self::role('public')->name, self::$adders['public']->name, 'redakteur', 'superuser'];

		$this->asUser('superuser');
		$all = $this->accessTable();
		foreach ([...$secret, ...$public] as $name) {
			self::assertArrayHasKey($name, $all, 'The instrument: superusers see the role ' . $name);
		}
		self::assertSame('add', $all[self::$adders['secret']->name], 'The instrument: listed only because it may add pages.');
		self::assertContains('edit', explode(', ', $all['redakteur']), 'The instrument: the permission edit is listed.');

		$this->asUser('pageseer');
		self::assertSame($all, $this->accessTable(), 'page-view-not-released: the same table as for superusers');

		$this->asUser('editor');
		$rows = $this->accessTable($output);
		// All other roles with the same permissions, in the same order: also
		// the permission "edit", which is the name of a secret role.
		self::assertSame(array_diff_key($all, array_flip($secret)), $rows);
		self::assertCount(count($all) - count($secret), $rows);
		self::assertNoSecretRole($output, 'access table');
		self::assertStringNotContainsString(self::$adders['secret']->name, $output);
		self::assertStringNotContainsString(wire('secretPages')->getPlaceholderLabel(), $output, 'no placeholder');
	}

	public function testAccessTableChangesNoAccess(): void {
		$this->grantAccessToFixtureRoles();
		$before = $this->access();
		self::assertContains(self::role('not_released')->id, $before['roles']['view'], 'The instrument: a secret role has access.');
		self::assertContains(self::$adders['secret']->id, $before['roles']['add'], 'The instrument: a secret role may add pages.');
		self::assertTrue($before['editor']['editable'], 'The instrument: the editor may edit the page.');
		self::assertTrue($before['pageseer']['editable'], 'The instrument: page-view-not-released');
		self::assertFalse($before['nolister']['editable'], 'The instrument: other accounts may not.');

		foreach (['editor', 'pageseer', 'superuser'] as $who) {
			$this->asUser($who);
			self::assertNotSame([], $this->accessTable());
			self::assertSame($before, $this->access(), 'access after the table for ' . $who);
		}

		// Only the access table loses rows, no other table of the admin.
		$this->asUser('editor');
		$this->accessTable();
		$table = wire('modules')->get('MarkupAdminDataTable');
		$table->row([self::GENERIC_ROLE, 'other table']);
		self::assertStringContainsString('<td>' . self::GENERIC_ROLE . '</td>', $table->render());
	}

	/**
	 * Gives roles of the fixtures access to the home page, in memory only: the
	 * template is not saved. tearDown() takes it back.
	 */
	private function grantAccessToFixtureRoles(): void {
		wire('users')->setCurrentUser(self::superuser());
		$template = wire('pages')->get('/')->template;
		self::assertTrue((bool) $template->useRoles);
		$this->templateAccess = [
			'roles' => $template->roles,
			'editRoles' => $template->editRoles,
			'addRoles' => $template->addRoles,
		];

		$pageSeer = wire('roles')->get(self::PREFIX . 'role-pageseer');
		$roles = clone $template->roles;
		foreach ([self::role('not_released'), self::role('generic'), self::role('public'), self::role('unpublished'), $pageSeer] as $role) {
			$roles->add($role);
		}
		$template->roles = $roles;
		$template->editRoles = [...$template->editRoles, $pageSeer->id];
		$template->addRoles = [...$template->addRoles, self::$adders['secret']->id, self::$adders['public']->id];
	}

	private function restoreTemplateAccess(): void {
		if ($this->templateAccess === null) {
			return;
		}
		$template = wire('pages')->get('/')->template;
		foreach ($this->templateAccess as $key => $value) {
			$template->set($key, $value);
		}
		$template->resetTrackChanges();
		$this->templateAccess = null;
	}

	/**
	 * The table "Who can access this page?" of the home page, as the page
	 * editor loads it when the box is opened: what they can do by role name.
	 *
	 * @param string|null $output label, table and notes of the box
	 * @return array<string, string>
	 */
	private function accessTable(?string &$output = null): array {
		$this->inAdmin();
		wire('input')->get->set('id', 1);
		wire('input')->get->set('renderInputfieldAjax', 'ProcessPageEditRoles');
		$process = wire('modules')->getModule('ProcessPageEdit', ['noCache' => true]);
		self::assertInstanceOf(\ProcessWire\ProcessPageEdit::class, $process);
		// The form ends an Ajax request itself (exit) after rendering this box.
		$form = $process->buildForm(wire('modules')->get('InputfieldForm'));
		$inputfield = $form->getChildByName('ProcessPageEditRoles');
		self::assertInstanceOf(\ProcessWire\InputfieldMarkup::class, $inputfield);
		$output = $inputfield->label . $inputfield->render() . $inputfield->notes;

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="utf-8"?>' . $output);
		$rows = [];
		foreach ((new \DOMXPath($document))->query('//table/tbody/tr') as $row) {
			$cells = [];
			foreach ($row->getElementsByTagName('td') as $cell) {
				$cells[] = trim($cell->textContent);
			}
			self::assertCount(2, $cells);
			self::assertNotSame('', $cells[0], 'no empty row');
			self::assertArrayNotHasKey($cells[0], $rows);
			$rows[$cells[0]] = $cells[1];
		}

		return $rows;
	}

	/**
	 * Everything that decides who may do what with the home page: the roles of
	 * its template (loaded and stored) and the result for each account.
	 *
	 * @return array<string, mixed>
	 */
	private function access(): array {
		$current = wire('user');
		$page = wire('pages')->get('/');
		$access = [
			'stored' => wire('database')->query('SELECT data FROM templates WHERE id=' . (int) $page->template->id)->fetchColumn(),
			'template' => [$page->template->roles->explode('id'), $page->template->editRoles, $page->template->addRoles, $page->template->createRoles],
		];
		foreach (['view', 'edit', 'add', 'create'] as $type) {
			$access['roles'][$type] = $page->getAccessRoles($type)->explode('id');
		}
		foreach (['editor', 'nolister', 'pageseer', 'member', 'superuser', 'guest'] as $who) {
			$user = match ($who) {
				'superuser' => self::superuser(),
				'guest' => wire('users')->getGuestUser(),
				default => self::$users[$who],
			};
			wire('users')->setCurrentUser($user);
			$permissions = $user->getPermissions($page)->explode('name');
			sort($permissions);
			$access[$who] = [
				'viewable' => $page->viewable(),
				'editable' => $page->editable(),
				'addable' => $page->addable(),
				'publishable' => $page->publishable(),
				'permissions' => $permissions,
			];
		}
		wire('users')->setCurrentUser($current);

		return $access;
	}

	private function rolesInputfield(User $user): \ProcessWire\InputfieldPage {
		$user = self::reload($user);
		$inputfield = $user->getInputfields()->getChildByName('roles');
		self::assertInstanceOf(\ProcessWire\InputfieldPage::class, $inputfield);

		return $inputfield;
	}

	private function listerRoleFilter(): string {
		$selector = wire('modules')->getModule('InputfieldSelector', ['noCache' => true]);
		$selector->attr('name', 'filters');
		$selector->attr('value', 'template=user, roles=');
		$selector->render();
		$method = new \ReflectionMethod($selector, 'renderOpval');
		$method->setAccessible(true);

		return (string) $method->invoke($selector, 'roles', 'page', '=', '');
	}

	private function listerAutocomplete(): string {
		$selector = wire('modules')->getModule('InputfieldSelector', ['noCache' => true]);
		$method = new \ReflectionMethod($selector, 'renderAutocompleteJSON');
		$method->setAccessible(true);

		return (string) @$method->invoke($selector, 'roles', 'test-fixture');
	}

	private function listerColumn(Page $host, string $fieldName): string {
		$lister = wire('modules')->getModule('ProcessPageLister', ['noCache' => true]);
		$method = new \ReflectionMethod($lister, 'buildListerTableCol');
		$method->setAccessible(true);

		return (string) $method->invoke($lister, $host, [$fieldName => wire('fields')->get($fieldName)], $fieldName);
	}

	private function userLister(): string {
		$process = $this->userProcess();
		try {
			$lister = $process->getLister();
			self::assertInstanceOf(\ProcessWire\ProcessPageLister::class, $lister);

			return (string) $lister->renderResults('template=user, id=' . self::$users['member']->id . ', include=all');
		} finally {
			$this->removeHooksOf($process);
		}
	}

	private function plainUserList(): string {
		$process = $this->userProcess();
		try {
			return (string) $process->executeList();
		} finally {
			$this->removeHooksOf($process);
		}
	}

	private function navigation(): string {
		$process = $this->userProcess();
		try {
			// More users than this lists the roles instead of the users.
			$process->maxAjaxQty = 1;
			$result = $process->executeNavJSON();

			return is_array($result) ? (string) json_encode($result) : (string) $result;
		} finally {
			$this->removeHooksOf($process);
		}
	}

	/**
	 * A new instance of ProcessUser as the current process, on its admin page.
	 */
	private function userProcess(): \ProcessWire\ProcessUser {
		$adminPage = wire('pages')->get('template=admin, process=ProcessUser, include=all');
		self::assertNotSame(0, $adminPage->id);
		wire()->wire('page', $adminPage);
		$process = wire('modules')->getModule('ProcessUser', ['noCache' => true]);
		self::assertInstanceOf(\ProcessWire\ProcessUser::class, $process);
		wire()->wire('process', $process);

		return $process;
	}

	/**
	 * ProcessUser::init() hooks into Pages::save for every instance.
	 */
	private function removeHooksOf(object $process): void {
		foreach (wire('pages')->getHooks('save') as $hook) {
			if (($hook['toObject'] ?? null) === $process) {
				wire('pages')->removeHook($hook['id']);
			}
		}
	}

	private static function assertNoSecretRole(string $output, string $message): void {
		$body = str_replace('\/', '/', $output);
		foreach (self::SECRET_STATES as $state) {
			$role = self::role($state);
			self::assertStringNotContainsString($role->name, $body, $message . ': name of the role ' . $state);
			self::assertStringNotContainsString(Fixtures::SECRET_PROJECT_TITLES[$state], $body, $message . ': project ' . $state);
			self::assertStringNotContainsString(htmlspecialchars(Fixtures::SECRET_PROJECT_TITLES[$state], ENT_QUOTES), $body, $message . ': project ' . $state);
		}
	}

	/**
	 * A role of the project "not_released" named like GENERIC_ROLE. A leftover
	 * of an aborted run (same project prefix) is replaced; any other role with
	 * this name stops the test.
	 */
	private static function newGenericRole(): Role {
		$roles = wire('roles');
		if ($roles->get(self::GENERIC_ROLE)->id) {
			throw new \RuntimeException('A role named ' . self::GENERIC_ROLE . ' exists already.');
		}
		$role = $roles->add(self::GENERIC_ROLE);
		$role->of(false);
		$role->title = self::GENERIC_TITLE;
		$role->project = self::$p['not_released'];
		$role->addPermission('page-view');
		$roles->save($role);

		return $roles->get('id=' . $role->id);
	}

	private static function role(string $state): Role {
		$role = wire('roles')->get((int) self::$r['role_' . $state]->id);
		self::assertInstanceOf(Role::class, $role);

		return $role;
	}

	/**
	 * Roles of the user as stored in the database.
	 *
	 * @return int[]
	 */
	private static function storedRoleIds(User $user): array {
		$table = wire('fields')->get('roles')->getTable();

		return array_map('intval', wire('database')->query("SELECT data FROM `$table` WHERE pages_id=" . (int) $user->id)->fetchAll(\PDO::FETCH_COLUMN));
	}

	/**
	 * @return int[]
	 */
	private static function allFixtureRoleIds(): array {
		return array_map(fn (Page $role) => (int) $role->id, array_filter(self::$r, fn (Page $item) => $item instanceof Role));
	}

	private static function reload(User $user): User {
		wire('pages')->uncache($user);

		return wire('users')->get('id=' . $user->id);
	}

	private function asUser(string $who): void {
		wire('pages')->uncacheAll();
		wire('users')->setCurrentUser($who === 'superuser' ? self::superuser() : self::reload(self::$users[$who]));
	}

	private function inAdmin(): void {
		wire('pages')->uncacheAll();
		wire()->wire('page', wire('pages')->get((int) wire('config')->adminRootPageID));
	}

	private static function superuser(): User {
		$user = wire('users')->get('roles=superuser, sort=id');
		if (!$user->id) {
			throw new \RuntimeException('The test needs a superuser.');
		}

		return $user;
	}

	/**
	 * @param string[] $permissions
	 */
	private static function newRole(string $suffix, array $permissions, ?Page $project = null): Role {
		$roles = wire('roles');
		$role = $roles->add(self::PREFIX . 'role-' . $suffix);
		$role->of(false);
		foreach ($permissions as $name) {
			if (!wire('permissions')->get($name)->id) {
				throw new \RuntimeException('Permission ' . $name . ' not found.');
			}
			$role->addPermission($name);
		}
		if ($project) {
			$role->project = $project;
		}
		$roles->save($role);

		return $roles->get('id=' . $role->id);
	}

	/**
	 * @param Role[] $roles
	 */
	private static function newUser(string $suffix, array $roles): User {
		$users = wire('users');
		$user = $users->add(self::PREFIX . $suffix);
		$user->of(false);
		foreach ($roles as $role) {
			if (!$role->id) {
				throw new \RuntimeException('Role not found for ' . $suffix . '.');
			}
			$user->addRole($role);
		}
		$users->save($user);

		return $users->get('id=' . $user->id);
	}

	private static function cleanUp(): void {
		wire('users')->setCurrentUser(self::superuser());
		foreach (wire('users')->find('name^=' . self::PREFIX . ', include=all') as $user) {
			wire('users')->delete($user);
		}
		foreach (wire('roles')->find('name^=' . self::PREFIX . ', include=all') as $role) {
			wire('roles')->delete($role);
		}
		$generic = wire('roles')->get(self::GENERIC_ROLE);
		$genericProject = $generic->id ? wire('secretPages')->getRoleProject($generic) : null;
		if ($genericProject && str_starts_with((string) $genericProject->name, Fixtures::SECRET_PREFIX)) {
			wire('roles')->delete($generic);
		}
		Fixtures::deleteSecretProjectRoles();
		Fixtures::deleteSecretPagesTree();
		self::$p = [];
		self::$r = [];
		self::$users = [];
		self::$adders = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		wire('pages')->uncacheAll();
	}
}
