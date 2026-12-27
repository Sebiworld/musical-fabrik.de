<?php
namespace ProcessWire;

/**
 * Projects that are not released yet are secret: a project (template
 * "project") is secret while it is unpublished or its release time
 * (PageAccessReleasetime) has not been reached. Everything below a secret
 * project is secret as well, also the repeater items of these pages. Other
 * unpublished parents (e.g. a parent role or a container) do not make their
 * children secret, as in ProcessWire.
 *
 * A page in the trash stays secret as long as the place it was trashed from is
 * secret. ProcessWire keeps this place in the name of the page; when it is not
 * known (any more), the page is treated as secret.
 *
 * Tag pages carry the title of a project: saving a page with tags below a
 * project gives it a tag named like the project (SebiMusicalFabrikFunctions).
 * A tag is secret while it is named like a secret project (and like no other
 * project), also when a public page uses it, or while pages below secret
 * projects use it and no other page does.
 *
 * Roles of a secret project (field "project") are secret as well, and so are
 * permissions that only such roles grant: their names and titles usually
 * carry the project. Such roles stay pages of the admin tree: only their names
 * and titles are hidden (hidesNameFrom()), assignments stay as they are.
 *
 * Only superusers and roles with "page-view-not-released" may see secret
 * pages. The hooks in site/init.php use this class as the one place that
 * decides what is secret. It is available as the API variable
 * `$secretPages`.
 */
class SecretPages extends Wire {
	const PROJECT_TEMPLATE = 'project';
	const TAG_TEMPLATE = 'tag';
	const TAGS_FIELD = 'tags';
	const LOG_NAME = 'secret-pages';
	const PERMISSION = 'page-view-not-released';
	const ROLE_PROJECT_FIELD = 'project';

	/** Id that no page has (highest value of the column). */
	const NO_PAGE_ID = 4294967295;

	/** Fields of accounts that searches of users in the admin may use: the public name. */
	const SEARCHABLE_ACCOUNT_FIELDS = ['first_name', 'last_name'];

	/**
	 * Marks the condition that restrictFindWhere() adds to the access check of
	 * PageFinder, so that it can be found and replaced again.
	 */
	const FIND_MARKER = '/*secret-projects*/';

	/**
	 * Marks a page that Lister leaves out of a column with a delimiter, until
	 * removeListerMarkers() takes it out together with its delimiter.
	 */
	const LISTER_MARKER = "\x1Fhidden-page\x1F";

	/** Prefix that turns the name of a type of fields into the name of an unknown field (maskFieldTypes()). */
	const FIELD_TYPE_MASK = 'unknown';

	/** @var int[]|null ids of the secret projects, null when not known yet */
	protected $secretProjectIds = null;

	/** @var int time until the ids of the secret projects stay valid */
	protected $secretProjectIdsValidUntil = 0;

	/** @var int[]|null ids of the secret tags, null when not known yet */
	protected $secretTagIds = null;

	/** @var int[]|null ids of the roles of secret projects, null when not known yet */
	protected $secretRoleIds = null;

	/** @var int[]|null ids of the permissions with hidden names, null when not known yet */
	protected $hiddenPermissionIds = null;

	/** @var int[]|null ids of the secret pages directly below the trash, null when not known yet */
	protected $secretTrashIds = null;

	/** @var int number of user searches running now (startUserSearch()) */
	protected $userSearches = 0;

	/** @var int[]|null ids the running user search leaves out, null when not known yet */
	protected $userSearchHiddenIds = null;

	/** @var int[]|null ids of the roles and permissions the running user search leaves out as target of a reference, null when not known yet */
	protected $userSearchHiddenNameIds = null;

	/** @var array<string, string[]>|null conditions that take the fields of accounts out of the running user search, null when not known yet */
	protected $accountFieldRestrictions = null;

	/**
	 * Whether the user may see secret pages: superusers and roles with
	 * "page-view-not-released".
	 * @param User|null $user default: the current user
	 * @return bool
	 */
	public function maySee(?User $user = null): bool {
		$user = $user instanceof User ? $user : $this->wire()->user;

		return $user->isSuperuser() || $user->hasPermission(self::PERMISSION);
	}

	/**
	 * Whether the page is a project that is unpublished or not released yet.
	 * @param Page $page
	 * @return bool
	 */
	public function isSecretProject(Page $page): bool {
		if (!$page->id || !$page->template || $page->template->name !== self::PROJECT_TEMPLATE) {
			return false;
		}

		return $page->isUnpublished() || $this->getReleaseStart($page) > time();
	}

	/**
	 * Whether the page is secret: it is a secret project or lies below one.
	 * Pages of the admin tree are not secret, except repeater items when
	 * $followRepeaters is true: they belong to the page that holds them.
	 * For pages in the trash see getSecretTrashIds().
	 * @param Page $page
	 * @param bool $followRepeaters check repeater items by the page that holds them
	 * @return bool
	 */
	public function isSecret(Page $page, bool $followRepeaters = true): bool {
		if ($page->id && $page->template && $page->template->name === self::TAG_TEMPLATE) {
			return in_array((int) $page->id, $this->getSecretTagIds(), true);
		}

		$adminRootId = (int) $this->wire()->config->adminRootPageID;
		$trashId = (int) $this->wire()->config->trashPageID;
		$item = $page;
		while ($item instanceof Page && $item->id) {
			if ($followRepeaters && $item instanceof RepeaterPage) {
				$item = $item->getForPage();
				continue;
			}
			if ($item->id === $adminRootId) {
				return false;
			}
			if ($this->isSecretProject($item)) {
				return true;
			}
			if ((int) $item->parent_id === $trashId) {
				return in_array((int) $item->id, $this->getSecretTrashIds(), true);
			}
			$item = $item->parent();
		}

		return false;
	}

	/**
	 * Ids of the secret pages directly below the trash, without tags (see
	 * getSecretTagIds()): the place they were trashed from is secret, also when
	 * it is in the trash itself, or it is unknown. A project of unknown origin
	 * is not secret, as it decides itself. Kept like getSecretProjectIds(), and
	 * until a page is moved or deleted.
	 * @return int[]
	 */
	public function getSecretTrashIds(): array {
		$projectIds = $this->getSecretProjectIds(); // forgets the ids when a release time was reached
		if ($this->secretTrashIds !== null) {
			return $this->secretTrashIds;
		}

		$database = $this->wire()->database;
		$trashId = (int) $this->wire()->config->trashPageID;
		$projectTemplateId = (int) ($this->wire()->templates->get(self::PROJECT_TEMPLATE)->id ?? 0);
		$tagTemplateId = (int) ($this->wire()->templates->get(self::TAG_TEMPLATE)->id ?? 0);
		$sql = 'SELECT id, parent_id, name, templates_id FROM pages WHERE ';
		$rows = $database->query($sql . "parent_id=$trashId AND templates_id!=$tagTemplateId")->fetchAll(\PDO::FETCH_UNIQUE);

		// All pages go up one step at a time, so the number of queries does not
		// depend on the number of pages.
		$ids = [];
		$position = array_combine(array_keys($rows), array_keys($rows));
		$steps = [];
		while ($position) {
			$missing = array_diff($position, array_keys($rows));
			if ($missing) {
				$rows += $database->query($sql . 'id IN (' . implode(',', $missing) . ')')->fetchAll(\PDO::FETCH_UNIQUE);
			}
			foreach ($position as $id => $current) {
				$row = $rows[$current] ?? null;
				$isTrashed = $row && (int) $row['parent_id'] === $trashId;
				$next = $isTrashed ? $this->getTrashOriginId($current, $row['name']) : (int) ($row['parent_id'] ?? 0);
				$isKnown = $row && (!$isTrashed || $next) && !isset($steps[$id][$current]);
				if (in_array($current, $projectIds, true) || (!$isKnown && (int) ($row['templates_id'] ?? 0) !== $projectTemplateId)) {
					$ids[] = $id;
				} elseif ($isKnown && $next) {
					$steps[$id][$current] = true;
					$position[$id] = $next;
					continue;
				}
				unset($position[$id]);
			}
		}

		return $this->secretTrashIds = $ids;
	}

	/**
	 * Keeps the place a page was trashed from in its name while the page is
	 * directly below the trash. PagesTrash::trash() does not write it when the
	 * name starts with the id of the page already, a move from below another
	 * page in the trash does not write it either, and a new name in the trash
	 * replaces it. The rest of the name stays, so a restore brings it back.
	 * Call before the page is saved. Names per language are not covered, the
	 * site has none.
	 * @param Page $page
	 */
	public function keepTrashOrigin(Page $page): void {
		$trashId = (int) $this->wire()->config->trashPageID;
		if ($page->isNew() || (int) $page->parent_id !== $trashId) {
			return;
		}

		// The stored values: parentPrevious and namePrevious stay at the first
		// change of a page object, also after it was saved.
		$id = (int) $page->id;
		$stored = $this->wire()->database->query("SELECT parent_id, name, sort FROM pages WHERE id=$id")->fetch(\PDO::FETCH_ASSOC);
		if (!$stored) {
			return;
		}

		$name = (string) $page->name;
		$parentId = (int) $stored['parent_id'];
		if ($parentId !== $trashId) {
			if (!preg_match("/^{$id}\\.{$parentId}\\.(?:-?\\d+)?_/", $name)) {
				$page->name = "$id.$parentId." . (int) $stored['sort'] . "_$name";
			}

			return;
		}

		$oldName = (string) $stored['name'];
		if ($name === $oldName || !$this->getTrashOriginId($id, $oldName)) {
			return;
		}
		if ($name === "{$id}_$oldName") {
			$page->name = $oldName; // trashed again, see getTrashOriginId()

			return;
		}

		// A missing sort value becomes 0, or ProcessWire could not read the name.
		$oldPrefix = preg_replace("/^((?:{$id}_)*{$id}\\.\\d+\\.(?:-?\\d+)?).*$/", '$1', $oldName);
		$prefix = str_ends_with($oldPrefix, '.') ? $oldPrefix . '0' : $oldPrefix;
		foreach (["{$oldPrefix}_", "{$prefix}_"] as $start) {
			if (strpos($name, $start) === 0) {
				$name = substr($name, strlen($start));
				break;
			}
		}
		$page->name = "{$prefix}_$name";
	}

	/**
	 * Id of the page that a page directly below the trash was trashed from.
	 * @param int $id
	 * @param string $name name of the page in the trash
	 * @return int 0 when the name does not tell it
	 */
	protected function getTrashOriginId(int $id, string $name): int {
		// "id.parentId.sort_name". ProcessWire leaves the sort value out for a
		// first child ("id.parentId._name"), and puts the id in front once more
		// when such a page is trashed again after a restore that failed.
		// PagesTrash::parseTrashPageName() reads neither, nor a sort value of -1,
		// nor a name that ends after the sort value.
		return preg_match("/^(?:{$id}_)*{$id}\\.(\\d+)\\.(?:-?\\d+)?(?:_|$)/", $name, $match) ? (int) $match[1] : 0;
	}

	/**
	 * Whether the page is secret and the user may not see it.
	 * @param Page $page
	 * @param User|null $user default: the current user
	 * @param bool $followRepeaters see isSecret()
	 * @return bool
	 */
	public function hidesFrom(Page $page, ?User $user = null, bool $followRepeaters = true): bool {
		return !$this->maySee($user) && $this->isSecret($page, $followRepeaters);
	}

	/**
	 * Whether the user may not see the name or title of the page: a secret
	 * page, a role of a secret project (isSecretRole()) or a permission that
	 * may carry the name of one (getHiddenPermissionIds()). Roles and
	 * permissions belong to the admin tree and are no secret pages, so this
	 * changes nothing about what the user may do with them, only what the
	 * admin shows.
	 * @param Page $page
	 * @param User|null $user default: the current user
	 * @return bool
	 */
	public function hidesNameFrom(Page $page, ?User $user = null): bool {
		if ($this->maySee($user)) {
			return false;
		}

		if ($page instanceof Permission) {
			return in_array((int) $page->id, $this->getHiddenPermissionIds(), true);
		}

		return $page instanceof Role ? $this->isSecretRole($page) : $this->isSecret($page);
	}

	/**
	 * Ids of all secret projects (also in the trash). Kept until a project is
	 * saved or deleted (clearCache()) or the next release time is reached.
	 * @return int[]
	 */
	public function getSecretProjectIds(): array {
		$now = time();
		if ($this->secretProjectIds !== null && $now < $this->secretProjectIdsValidUntil) {
			return $this->secretProjectIds;
		}

		$ids = [];
		$validUntil = PHP_INT_MAX;
		// include=all: no access check, so this find never comes back here.
		foreach ($this->outsideUserSearch(fn () => $this->wire()->pages->find('template=' . self::PROJECT_TEMPLATE . ', include=all')->getArray()) as $project) {
			if ($this->isSecretProject($project)) {
				$ids[] = (int) $project->id;
			}
			$start = $this->getReleaseStart($project);
			if ($start > $now && $start < $validUntil) {
				$validUntil = $start;
			}
		}

		$this->secretProjectIds = $ids;
		$this->secretProjectIdsValidUntil = $validUntil;
		$this->secretTagIds = null;
		$this->secretRoleIds = null;
		$this->hiddenPermissionIds = null;
		$this->secretTrashIds = null;

		return $ids;
	}

	/**
	 * Ids of the secret tags: tags named like a secret project and like no
	 * other project, whoever uses them, and tags that pages below secret
	 * projects use, and no other page. Kept like getSecretProjectIds(), and
	 * until a tag or a page with tags is saved or deleted.
	 * @return int[]
	 */
	public function getSecretTagIds(): array {
		$projectIds = $this->getSecretProjectIds();
		if ($this->secretTagIds !== null) {
			return $this->secretTagIds;
		}

		$field = $this->wire()->fields->get(self::TAGS_FIELD);
		$tagTemplate = $this->wire()->templates->get(self::TAG_TEMPLATE);
		$secretIds = array_merge($projectIds, $this->getSecretTrashIds());
		if (!$secretIds || !$field || !$tagTemplate) {
			return $this->secretTagIds = [];
		}

		$secretPageIds = implode(',', $this->getBranchIds($secretIds));

		$table = $this->wire()->database->escapeTable($field->getTable());
		$sql = "SELECT DISTINCT tags.data FROM `$table` tags JOIN pages ON pages.id=tags.data"
			. ' WHERE pages.templates_id=' . (int) $tagTemplate->id . " AND tags.pages_id IN ($secretPageIds)"
			. " AND tags.data NOT IN (SELECT others.data FROM `$table` others WHERE others.pages_id NOT IN ($secretPageIds))";
		$tagIds = array_map('intval', $this->wire()->database->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
		$this->secretTagIds = array_values(array_unique(array_merge($tagIds, $this->getTagIdsNamedLike($projectIds))));

		return $this->secretTagIds;
	}

	/**
	 * Ids of the tags that have the title of one of the projects and of no
	 * other project outside the trash. Upper and lower case, space around a
	 * title and repeated space make no difference.
	 * @param int[] $projectIds
	 * @return int[]
	 */
	protected function getTagIdsNamedLike(array $projectIds): array {
		$field = $this->wire()->fields->get('title');
		$projectTemplate = $this->wire()->templates->get(self::PROJECT_TEMPLATE);
		$tagTemplate = $this->wire()->templates->get(self::TAG_TEMPLATE);
		if (!$field || !$projectTemplate || !$tagTemplate) {
			return [];
		}

		$titles = ['tags' => [], 'projects' => [], 'others' => []];
		$sql = 'SELECT pages.id, pages.templates_id, pages.status, titles.data FROM `' . $this->wire()->database->escapeTable($field->getTable()) . '` titles'
			. ' JOIN pages ON pages.id=titles.pages_id WHERE pages.templates_id IN (' . (int) $projectTemplate->id . ',' . (int) $tagTemplate->id . ')';
		foreach ($this->wire()->database->query($sql)->fetchAll(\PDO::FETCH_NUM) as [$id, $templateId, $status, $title]) {
			$title = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $title)));
			if ($title === '') {
				continue;
			}
			if ((int) $templateId === (int) $tagTemplate->id) {
				$titles['tags'][(int) $id] = $title;
			} elseif (in_array((int) $id, $projectIds, true)) {
				$titles['projects'][] = $title;
			} elseif ((int) $status < Page::statusTrash) {
				$titles['others'][] = $title;
			}
		}

		return array_keys(array_intersect($titles['tags'], array_diff($titles['projects'], $titles['others'])));
	}

	/**
	 * Tags to filter pages by, as a request names them (id, name or path): a
	 * tag that the current user may not see is replaced by one of the same kind
	 * that does not exist. All others stay as they are.
	 * @param array $tags
	 * @return array
	 */
	public function withoutHiddenTagFilters(array $tags): array {
		$hidden = $this->maySee() ? [] : $this->getSecretTagIds();
		if (!$hidden) {
			return $tags;
		}

		return array_map(function ($tag) use ($hidden) {
			return is_scalar($tag) ? $this->withoutHiddenTagFilter((string) $tag, $hidden) : $tag;
		}, $tags);
	}

	/**
	 * One value of withoutHiddenTagFilters(), read like PageFinder reads it.
	 * @param string $tag
	 * @param int[] $hidden ids of the tags the user may not see
	 * @return string
	 */
	protected function withoutHiddenTagFilter(string $tag, array $hidden): string {
		$pages = $this->wire()->pages;
		$sanitizer = $this->wire()->sanitizer;
		$value = (string) $sanitizer->selectorValue($tag, ['useQuotes' => false]);
		if (ctype_digit(str_replace(',', '', $value))) {
			return (string) preg_replace('/(?<!\d)(0*)(?:' . implode('|', $hidden) . ')(?!\d)/', '${1}' . self::NO_PAGE_ID, $tag);
		}
		if (strpos($value, '/') !== false) {
			try {
				$id = strpos($value, '/') === 0 ? (int) $pages->get($value)->id : 0;
			} catch (WireException $e) {
				$id = 0; // not a path
			}

			// The database compares a value that starts with a number as this number.
			return in_array($id, $hidden, true) || in_array((float) $value, array_map('floatval', $hidden), true) ? '/' . self::NO_PAGE_ID . '/' : $tag;
		}
		$name = $sanitizer->pageName($value);
		$ids = $name === '' ? [] : array_map('intval', $pages->findIDs('name=' . $name . ', include=all'));

		return array_intersect($ids, $hidden) ? 'no-page-' . self::NO_PAGE_ID : $tag;
	}

	/**
	 * Project stored in the field "project" of a role, whatever its status: the
	 * loaded value of the field leaves out unpublished pages.
	 * @param Page $role
	 * @return Page|null null when the role stores no existing project
	 */
	public function getRoleProject(Page $role): ?Page {
		$projectId = $this->getRoleProjectIds([(int) $role->id])[(int) $role->id] ?? 0;
		if (!$projectId) {
			return null;
		}
		$project = $this->outsideUserSearch(fn () => $this->wire()->pages->get('id=' . $projectId . ', include=all'));

		return $project->id ? $project : null;
	}

	/**
	 * Whether the role belongs to a secret project (field "project"). Such
	 * roles, and permissions that only they grant, usually carry the title or
	 * name of the project.
	 * @param Page $role
	 * @return bool
	 */
	public function isSecretRole(Page $role): bool {
		return in_array((int) $role->id, $this->getSecretRoleIds(), true);
	}

	/**
	 * Ids of the roles of secret projects (isSecretRole()). Kept like
	 * getSecretProjectIds(), and until a role is saved or deleted.
	 * @return int[]
	 */
	public function getSecretRoleIds(): array {
		$this->getSecretProjectIds();
		if ($this->secretRoleIds !== null) {
			return $this->secretRoleIds;
		}

		$isSecretProject = function (int $projectId): bool {
			$project = $this->wire()->pages->get('id=' . $projectId . ', include=all');

			return $project->id && $this->isSecret($project);
		};
		$ids = $this->outsideUserSearch(fn () => array_keys(array_filter($this->getRoleProjectIds(), $isSecretProject)));
		sort($ids);
		$this->secretRoleIds = $ids;

		return $ids;
	}

	/**
	 * Replaces the roles of secret projects in the role column of the user list
	 * of ProcessUser without Lister with the placeholder label, for users who
	 * may not see them. Each role is a line of its table cell: "title
	 * <span class="detail">(name)</span>", or only its name (when the first
	 * role has no title). Only such a whole
	 * line is replaced, so a name or title that is a common word stays
	 * everywhere else, whatever the language of the title.
	 * @param string $html output of ProcessUser::executeList()
	 * @return string
	 */
	public function maskSecretRolesInUserList(string $html): string {
		if ($html === '' || $this->maySee()) {
			return $html;
		}

		$placeholder = htmlspecialchars($this->getPlaceholderLabel(), ENT_QUOTES, 'UTF-8');
		foreach ($this->getSecretRoleNames() as $name) {
			$encoded = preg_quote(htmlentities($name, ENT_QUOTES, 'UTF-8'), '#');
			$masked = preg_replace(
				[
					'#(<td>|\n)[^<\n]*<span class="detail">\(' . $encoded . '\)</span>#u',
					'#(<td>|\n)' . $encoded . '(?=\r?\n|</td>)#u',
				],
				'${1}' . $placeholder,
				$html
			);
			if ($masked !== null) {
				$html = $masked;
			}
		}

		return $html;
	}

	/**
	 * Replaces the name of a role of a secret project in a message of
	 * ProcessUser on a save (a role that may not be added or removed) with the
	 * placeholder label, for users who may not see it. Only these messages,
	 * compared as a whole, are changed: any other message stays as it is, even
	 * if it contains the name of such a role as a word.
	 * @param string $text
	 * @return string
	 */
	public function maskSecretRoleInUserMessage(string $text): string {
		if ($text === '' || $this->maySee()) {
			return $text;
		}

		$process = $this->wire()->modules->getModule('ProcessUser', ['noInit' => true, 'noPermissionCheck' => true]);
		$formats = ['Role %s may not be added', 'Role %s may not be removed'];
		if ($process instanceof Wire) {
			$formats[] = $process->_('You are not allowed to remove role: %s');
			$formats[] = $process->_('You are not allowed to add role: %s');
		}
		foreach ($this->getSecretRoleNames() as $name) {
			foreach ($formats as $format) {
				if ($text === sprintf($format, $name)) {
					return sprintf($format, $this->getPlaceholderLabel());
				}
			}
		}

		return $text;
	}

	/**
	 * Removes the pages that Lister marked as hidden from its output, together
	 * with one of the delimiters next to them.
	 * @param string $html
	 * @param string[] $delimiters delimiters of the Lister columns
	 * @return string
	 */
	public function removeListerMarkers(string $html, array $delimiters): string {
		if (strpos($html, self::LISTER_MARKER) === false) {
			return $html;
		}
		foreach (array_unique(array_filter(array_map('strval', $delimiters), 'strlen')) as $delimiter) {
			$html = str_replace([self::LISTER_MARKER . $delimiter, $delimiter . self::LISTER_MARKER], '', $html);
		}

		return str_replace(self::LISTER_MARKER, '', $html);
	}

	/**
	 * Removes the rows of roles of secret projects from the table "Who can
	 * access this page?" of the page editor before it is rendered, for users
	 * who may not see them. The first cell of each row is the name of a role.
	 * Only whole rows are removed, by comparing this cell as a whole, so names
	 * that are common words stay everywhere else (role "edit", permission
	 * "edit").
	 * @param MarkupAdminDataTable $table
	 */
	public function removeSecretRoleRows(MarkupAdminDataTable $table): void {
		if ($this->maySee()) {
			return;
		}
		$names = $this->getSecretRoleNames();
		if (!$names) {
			return;
		}

		// The rows can be read, but the table has no method to remove one. The
		// keys stay: classes and attributes of rows refer to them.
		$property = new \ReflectionProperty(MarkupAdminDataTable::class, 'rows');
		$property->setAccessible(true);
		$property->setValue($table, array_filter(
			$property->getValue($table),
			fn ($row) => !is_array($row) || !in_array(reset($row), $names, true)
		));
	}

	/**
	 * Names of the roles of secret projects, longest first.
	 * @return string[]
	 */
	protected function getSecretRoleNames(): array {
		$names = [];
		foreach ($this->getSecretRoleIds() as $id) {
			$role = $this->outsideUserSearch(fn () => $this->wire()->roles->get($id));
			if ($role->id && strlen((string) $role->name)) {
				$names[] = (string) $role->name;
			}
		}
		usort($names, fn (string $a, string $b) => strlen($b) <=> strlen($a));

		return $names;
	}

	/**
	 * Ids of the permissions that roles of secret projects grant and no other
	 * role does. A permission that no role grants is not secret: nothing ties
	 * it to a project.
	 * @return int[]
	 */
	public function getSecretPermissionIds(): array {
		$secretRoles = array_fill_keys($this->getSecretRoleIds(), true);
		$field = $this->wire()->fields->get('permissions');
		$roleTemplate = $this->wire()->roles->getTemplate();
		if (!$secretRoles || !$field || !$roleTemplate) {
			return [];
		}

		$table = $this->wire()->database->escapeTable($field->getTable());
		$query = $this->wire()->database->query("SELECT f.pages_id, f.data FROM `$table` f JOIN pages roles ON roles.id=f.pages_id"
			. ' WHERE roles.templates_id=' . (int) $roleTemplate->id);
		$secret = [];
		$other = [];
		foreach ($query->fetchAll(\PDO::FETCH_NUM) as [$roleId, $permissionId]) {
			if (isset($secretRoles[(int) $roleId])) {
				$secret[(int) $permissionId] = true;
			} else {
				$other[(int) $permissionId] = true;
			}
		}
		$ids = array_keys(array_diff_key($secret, $other));
		sort($ids);

		return $ids;
	}

	/**
	 * Ids of the permissions that no role grants. Nothing ties them to a
	 * project, so their names may still carry one.
	 * @return int[]
	 */
	public function getUnassignedPermissionIds(): array {
		$field = $this->wire()->fields->get('permissions');
		$roleTemplate = $this->wire()->roles->getTemplate();
		$permissionTemplate = $this->wire()->permissions->getTemplate();
		if (!$field || !$roleTemplate || !$permissionTemplate) {
			return [];
		}

		$table = $this->wire()->database->escapeTable($field->getTable());
		$sql = 'SELECT permissions.id FROM pages permissions WHERE permissions.templates_id=' . (int) $permissionTemplate->id
			. " AND permissions.id NOT IN (SELECT f.data FROM `$table` f JOIN pages roles ON roles.id=f.pages_id"
			. ' WHERE roles.templates_id=' . (int) $roleTemplate->id . ') ORDER BY permissions.id';

		return array_map('intval', $this->wire()->database->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
	}

	/**
	 * Ids of the permissions whose names users who may not see secret pages do
	 * not get: those of secret projects (getSecretPermissionIds()) and those
	 * that no role grants (getUnassignedPermissionIds()). Kept like
	 * getSecretRoleIds(), and until a permission is saved or deleted.
	 * @return int[]
	 */
	public function getHiddenPermissionIds(): array {
		$this->getSecretProjectIds();

		return $this->hiddenPermissionIds ??= array_values(array_unique(array_merge($this->getSecretPermissionIds(), $this->getUnassignedPermissionIds())));
	}

	/**
	 * Projects stored in the field "project" of roles, by role id. Only
	 * references to existing pages.
	 * @param int[]|null $roleIds default: all roles
	 * @return array<int, int>
	 */
	protected function getRoleProjectIds(?array $roleIds = null): array {
		$field = $this->wire()->fields->get(self::ROLE_PROJECT_FIELD);
		$roleTemplate = $this->wire()->roles->getTemplate();
		if (!$field || !$roleTemplate || !$roleTemplate->hasField($field)) {
			return [];
		}

		$table = $this->wire()->database->escapeTable($field->getTable());
		$sql = "SELECT f.pages_id, f.data FROM `$table` f JOIN pages roles ON roles.id=f.pages_id JOIN pages projects ON projects.id=f.data"
			. ' WHERE roles.templates_id=' . (int) $roleTemplate->id;
		if ($roleIds !== null) {
			$roleIds = array_filter(array_map('intval', $roleIds));
			if (!$roleIds) {
				return [];
			}
			$sql .= ' AND f.pages_id IN (' . implode(',', $roleIds) . ')';
		}

		$ids = [];
		foreach ($this->wire()->database->query($sql)->fetchAll(\PDO::FETCH_NUM) as [$roleId, $projectId]) {
			$ids[(int) $roleId] = (int) $projectId;
		}

		return $ids;
	}

	/**
	 * Forgets the ids of the secret projects, tags, roles, permissions and pages
	 * in the trash (after a page changed that decides on them).
	 */
	public function clearCache(): void {
		$this->secretProjectIds = null;
		$this->secretProjectIdsValidUntil = 0;
		$this->secretTagIds = null;
		$this->secretRoleIds = null;
		$this->hiddenPermissionIds = null;
		$this->secretTrashIds = null;
	}

	/**
	 * Removes the pages that the current user may not see (hidesNameFrom())
	 * from a value of a page reference field. Returns the value itself when
	 * nothing is removed, else a copy (Page: null).
	 * @param Page|PageArray|mixed $value
	 * @return Page|PageArray|mixed|null
	 */
	public function withoutHiddenPages($value) {
		if ($this->maySee()) {
			return $value;
		}
		if ($value instanceof Page) {
			return $value->id && $this->hidesNameFrom($value) ? null : $value;
		}
		if (!($value instanceof PageArray)) {
			return $value;
		}

		$hidden = [];
		foreach ($value as $page) {
			if ($page instanceof Page && $page->id && $this->hidesNameFrom($page)) {
				$hidden[] = $page;
			}
		}
		if (!$hidden) {
			return $value;
		}

		$copy = clone $value;
		$copy->setTrackChanges(false);
		foreach ($hidden as $page) {
			$copy->remove($page);
		}
		$copy->resetTrackChanges(true);

		return $copy;
	}

	/**
	 * Adds to the access condition of PageFinder (getQueryAllowedTemplatesWhere)
	 * that secret projects, secret pages in the trash and all pages below them
	 * are not found, for users who may not see them, in admin requests only.
	 * Finds without access check do not get here; for searches of users see
	 * restrictUserSearch().
	 *
	 * PageFinder keeps the returned condition per user and passes it in again
	 * on the next find, so an earlier addition is removed first. Only the
	 * template condition gets the addition, not the one for inherited access.
	 * pages_parents only lists pages that have children, so pages without
	 * children are matched through their parent.
	 * @param string $where SQL condition of PageFinder
	 * @return string
	 */
	public function restrictFindWhere(string $where): string {
		$pos = strpos($where, ' AND ' . self::FIND_MARKER);
		if ($pos !== false) {
			$where = substr($where, 0, $pos);
		}

		if (strpos($where, 'pages.templates_id') !== 0 || !$this->isAdminRequest() || $this->maySee()) {
			return $where;
		}

		$ids = array_merge($this->getSecretProjectIds(), $this->getSecretTrashIds());
		if (!$ids) {
			return $where;
		}

		$in = implode(',', $ids);
		$tags = $this->getSecretTagIds();
		$tagCondition = $tags ? ' AND pages.id NOT IN (' . implode(',', $tags) . ')' : '';

		return $where . ' AND ' . self::FIND_MARKER . " (pages.id NOT IN ($in) AND pages.parent_id NOT IN ($in)"
			. " AND pages.parent_id NOT IN (SELECT pages_id FROM pages_parents WHERE parents_id IN ($in))$tagCondition)";
	}

	/**
	 * Begins a search with conditions that a user wrote (page search, Lister,
	 * filters): until endUserSearch(), restrictUserSearch() applies to every
	 * find, and conditions are about pages only (isSearchableName()).
	 * Searches of ProcessWire and of the site itself run outside, so they
	 * keep finding all pages.
	 */
	public function startUserSearch(): void {
		$this->userSearches++;
	}

	/**
	 * Ends the search of startUserSearch().
	 * @param bool $all end also the searches around it
	 */
	public function endUserSearch(bool $all = false): void {
		$this->userSearches = $all ? 0 : max(0, $this->userSearches - 1);
		if (!$this->userSearches) {
			$this->userSearchHiddenIds = null;
			$this->userSearchHiddenNameIds = null;
			$this->accountFieldRestrictions = null;
		}
	}

	/**
	 * Runs finds that are no part of the running user search.
	 * @param callable(): mixed $callback
	 * @return mixed
	 */
	protected function outsideUserSearch(callable $callback) {
		$userSearches = $this->userSearches;
		$this->userSearches = 0;
		try {
			return $callback();
		} finally {
			$this->userSearches = $userSearches;
		}
	}

	/**
	 * Makes a query of PageFinder treat secret pages as if they did not exist,
	 * during a user search and for users who may not see them: they are not
	 * found, and as target of a page reference, as child or for the order of
	 * the result they do not count. Works for every status and access mode of
	 * the search. PageFinder runs a query of its own for most conditions on
	 * other pages, which gets here as well.
	 *
	 * Roles and permissions with hidden names (hidesNameFrom()) do not count as
	 * target of a page reference either. They are still found: ProcessWire
	 * reads permissions by name while it checks the access of the user, and
	 * takes one that is not found for one that is not installed.
	 *
	 * For everybody but superusers, the fields of accounts count as empty,
	 * except SEARCHABLE_ACCOUNT_FIELDS: pages can be searched by the name of
	 * an author, not by the data of the account. Users who manage accounts
	 * can search all their fields but passwords.
	 * @param DatabaseQuerySelect $query
	 */
	public function restrictUserSearch(DatabaseQuerySelect $query): void {
		if (!$this->isUserSearch()) {
			return;
		}

		$restrictions = $this->accountFieldRestrictions ??= $this->outsideUserSearch(fn () => $this->getAccountFieldRestrictions());
		$ids = $this->userSearchHiddenIds ??= $this->outsideUserSearch(fn () => $this->getUserSearchHiddenIds());
		$nameIds = $this->userSearchHiddenNameIds ??= $this->outsideUserSearch(fn () => $this->maySee() ? [] : array_merge($this->getSecretRoleIds(), $this->getHiddenPermissionIds()));
		if ($ids) {
			$query->where('pages.id NOT IN (' . implode(',', $ids) . ')');
			$restrictions['pages'][] = 'id NOT IN (' . implode(',', $ids) . ')';
		}
		if ($ids || $nameIds) {
			$in = implode(',', array_merge($ids, $nameIds));
			foreach ($this->getPageReferenceColumns() as $table => $column) {
				$restrictions[$table][] = "$column NOT IN ($in)";
			}
		}
		if (!$restrictions) {
			return;
		}

		// Condition for the rows of a table, '' when all rows count
		$condition = function (string $table, string $alias) use ($restrictions): string {
			return implode(' AND ', array_map(fn (string $sql): string => "$alias.$sql", $restrictions[strtolower($table)] ?? []));
		};
		foreach (['join', 'leftjoin', 'where'] as $type) {
			$parts = [];
			foreach ($query->get($type) as $sql) {
				// "<table> AS <alias> ON <condition>"
				if ($type !== 'where' && preg_match('/^\s*(\w+) AS (\w+) ON (.*)$/s', $sql, $match) && $condition($match[1], $match[2])) {
					$sql = "$match[1] AS $match[2] ON ($match[3]) AND " . $condition($match[1], $match[2]);
				}
				// "(SELECT ... FROM <table> AS <alias> GROUP BY ...": number of children or references
				$sql = preg_replace_callback('/\bFROM (\w+) AS (\w+)(\s+GROUP BY\b)/', function (array $match) use ($condition) {
					$where = $condition($match[1], $match[2]);

					return $where ? "FROM $match[1] AS $match[2] WHERE $where$match[3]" : $match[0];
				}, $sql);
				// "(SELECT COUNT(*) FROM <table> WHERE <table>.pages_id=pages.id AND ...": page that is not referenced
				$parts[] = preg_replace_callback('/\bFROM (\w+) WHERE \1\.pages_id=pages\.id\b/', function (array $match) use ($condition) {
					$where = $condition($match[1], $match[1]);

					return $where ? "$match[0] AND $where" : $match[0];
				}, $sql);
			}
			$query->set($type, $parts);
		}
	}

	/**
	 * Whether a condition of a search may begin with the name. Conditions are
	 * about pages only: during a user search, PageFinder gets no API variables
	 * and no types of fields, except for superusers.
	 * @param string $name first part of the name of a condition
	 * @return bool
	 */
	public function isSearchableName(string $name): bool {
		if (!$this->isUserSearch() || $this->wire()->user->isSuperuser()) {
			return true;
		}

		return !$this->isFieldTypeName($name) && $this->wire($name) === null;
	}

	/**
	 * Name of the first condition about a type of fields that may not be used
	 * in the running search (isSearchableName()), without a part after a dot.
	 * Includes the conditions in "_custom", which PageFinder adds to the others.
	 * @param Selectors $selectors
	 * @return string empty when there is none
	 */
	public function findFieldTypeCondition(Selectors $selectors): string {
		if (!$this->isUserSearch()) {
			return '';
		}

		foreach ($selectors as $selector) {
			foreach ($selector->fields() as $name) {
				$name = strtok((string) $name, '.');
				if ($name && $this->isFieldTypeName($name) && !$this->isSearchableName($name)) {
					return $name;
				}
			}
			if ($selector->field() === '_custom') {
				$name = $this->findFieldTypeCondition($this->wire(new Selectors($selector->value())));
				if ($name !== '') {
					return $name;
				}
			}
		}

		return '';
	}

	/**
	 * Text of a condition or an order in which the names of types of fields are
	 * names of unknown fields, for code that resolves types of fields before
	 * PageFinder gets the conditions. Unchanged when the running search may use
	 * them (isSearchableName()). restoreFieldTypes() is the way back.
	 * @param string $text
	 * @return string
	 */
	public function maskFieldTypes(string $text): string {
		if ($this->isSearchableName('Fieldtype')) {
			return $text;
		}

		return (string) preg_replace('/(?=Fieldtype)/i', self::FIELD_TYPE_MASK, $text);
	}

	/**
	 * Undoes maskFieldTypes().
	 * @param string $text
	 * @return string
	 */
	public function restoreFieldTypes(string $text): string {
		return (string) preg_replace('/' . self::FIELD_TYPE_MASK . '(?=Fieldtype)/i', '', $text);
	}

	/**
	 * Whether PageFinder takes a name for a type of fields ("FieldtypeText").
	 * @param string $name
	 * @return bool
	 */
	protected function isFieldTypeName(string $name): bool {
		return stripos($name, 'Fieldtype') === 0;
	}

	/**
	 * Whether a search with conditions of a user runs now, in the admin.
	 * @return bool
	 */
	protected function isUserSearch(): bool {
		// The page of the request, and with it the user, is not known from the start.
		return $this->userSearches > 0 && $this->isAdminRequest();
	}

	/**
	 * Conditions that take the fields of accounts out of a search, by lowercase
	 * table. Users who manage accounts can search them by all fields but
	 * passwords. Empty for superusers.
	 * @return array<string, string[]>
	 */
	protected function getAccountFieldRestrictions(): array {
		$user = $this->wire()->user;
		if ($user->isSuperuser()) {
			return [];
		}

		$templateIds = implode(',', array_map('intval', $this->wire()->config->userTemplateIDs));
		$managesAccounts = $user->hasPermission('user-admin');
		$restrictions = [];
		foreach ($this->wire()->config->userTemplateIDs as $templateId) {
			$template = $this->wire()->templates->get((int) $templateId);
			foreach ($template ? $template->fieldgroup : [] as $field) {
				$isSearchable = $managesAccounts || in_array($field->name, self::SEARCHABLE_ACCOUNT_FIELDS, true);
				if (!$isSearchable || $field->type instanceof FieldtypePassword) {
					$restrictions[strtolower($field->getTable())] = ["pages_id NOT IN (SELECT id FROM pages WHERE templates_id IN ($templateIds))"];
				}
			}
		}

		return $restrictions;
	}

	/**
	 * Ids of all secret pages for the running user search: the projects and the
	 * secret pages in the trash, the pages below them with their repeater items,
	 * and the tags. Empty when the user may see them.
	 * @return int[]
	 */
	protected function getUserSearchHiddenIds(): array {
		if ($this->maySee()) {
			return [];
		}
		$ids = $this->getPageIdsBelow(array_merge($this->getSecretProjectIds(), $this->getSecretTrashIds()));

		return array_values(array_unique(array_merge($this->getSecretTagIds(), $ids)));
	}

	/**
	 * Column with the id of a page, by lowercase table: the tables of all
	 * fields that hold other pages.
	 * @return array<string, string>
	 */
	protected function getPageReferenceColumns(): array {
		$columns = [];
		foreach ($this->wire()->fields as $field) {
			if ($field->type instanceof FieldtypePage || $field->type instanceof FieldtypePageTable) {
				$columns[strtolower($field->getTable())] = 'data';
			}
		}

		return $columns;
	}

	/**
	 * The given ids with the ids of all pages below them, in one query:
	 * pages_parents only lists pages that have children, so their children are
	 * added.
	 * @param int[] $parentIds not empty
	 * @return int[]
	 */
	protected function getBranchIds(array $parentIds): array {
		$in = implode(',', array_map('intval', $parentIds));
		$sql = "SELECT id FROM pages WHERE id IN ($in) OR parent_id IN ($in) UNION SELECT pages.id FROM pages"
			. " JOIN pages_parents ON pages_parents.pages_id=pages.parent_id WHERE pages_parents.parents_id IN ($in)";

		return array_map('intval', $this->wire()->database->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
	}

	/**
	 * The given ids with the ids of all pages below them and of their repeater
	 * items.
	 * @param int[] $parentIds
	 * @return int[]
	 */
	protected function getPageIdsBelow(array $parentIds): array {
		if (!$parentIds) {
			return [];
		}

		$pages = $this->wire()->pages;
		$ids = $this->getBranchIds($parentIds);

		// Repeater items live below admin pages named "for-page-<id>" of the
		// page that holds them, items of nested repeaters likewise.
		$owners = $ids;
		while ($owners) {
			$items = [];
			foreach (array_chunk($owners, 200) as $chunk) {
				$holderIds = $pages->findIDs('template=admin, name=for-page-' . implode('|for-page-', $chunk) . ', include=all');
				if ($holderIds) {
					$items = array_merge($items, $pages->findIDs('parent_id=' . implode('|', $holderIds) . ', include=all'));
				}
			}
			$owners = array_values(array_diff(array_map('intval', $items), $ids));
			$ids = array_merge($ids, $owners);
		}

		return $ids;
	}

	/**
	 * Whether the current request is an admin request (the requested page uses
	 * the template "admin").
	 * @return bool
	 */
	public function isAdminRequest(): bool {
		$page = $this->wire()->page;

		return $page instanceof Page && $page->id && $page->template && $page->template->name === 'admin';
	}

	/**
	 * Label that replaces the title of a secret page for users who may not see
	 * it, e.g. for a stored page reference.
	 * @return string
	 */
	public function getPlaceholderLabel(): string {
		return $this->_('Hidden page');
	}

	/**
	 * Message for pages the user may not list or open in the admin. It is the
	 * same for secret pages and for any other page the user may not see.
	 * @return string
	 */
	public function getNoAccessMessage(): string {
		return $this->_('You do not have access to this page.');
	}

	/**
	 * Moves the file directories of a project (or of another page that was
	 * moved), of all pages below it and of their repeater items to the place
	 * that matches their visibility now:
	 * ProcessWire renames a directory (with or without the prefix of
	 * $config->pagefileSecure) only when the files path of that page is used.
	 * Without this, the pages below a project that just became secret would
	 * keep their public directories until someone uses their files.
	 *
	 * Nothing is deleted. When both directories exist, or the directory could
	 * not be moved, ProcessWire keeps using one of them and leaves the other as
	 * it is: this is written to the log "secret-pages" (ids only).
	 * @param Page $project
	 * @return int[] ids of the pages whose directory was renamed
	 */
	public function syncFileDirectories(Page $project): array {
		$config = $this->wire()->config;
		$pages = $this->wire()->pages;
		if (!$project->id || !$config->pagefileSecure) {
			return [];
		}

		$ids = $this->getPageIdsBelow([(int) $project->id]);
		$base = $config->paths->files;
		$prefix = strlen((string) $config->pagefileSecurePathPrefix) ? $config->pagefileSecurePathPrefix : PagefilesManager::defaultSecurePathPrefix;
		$renamed = [];
		foreach ($ids as $id) {
			$public = $base . $id . '/';
			$secure = $base . $prefix . $id . '/';
			$wasPublic = is_dir($public);
			if (!$wasPublic && !is_dir($secure) && !$config->pagefileExtendedPaths) {
				continue;
			}
			$page = $pages->get($id);
			if (!$page->id) {
				continue;
			}
			PagefilesManager::_path($page);
			$isPublic = is_dir($public);
			$isSecure = is_dir($secure);
			if ($wasPublic !== $isPublic) {
				$renamed[] = $id;
			}

			$wantsSecure = $page->secureFiles();
			if ($isPublic && $isSecure) {
				$this->wire()->log->save(self::LOG_NAME, sprintf(
					'Page %d has two files directories (public: %d files, secured: %d files). ProcessWire uses the %s one, the other one stays as it is.',
					$id,
					count(glob($public . '*') ?: []),
					count(glob($secure . '*') ?: []),
					$wantsSecure ? 'secured' : 'public'
				));
			} elseif ($wantsSecure ? $isPublic : $isSecure) {
				$this->wire()->log->save(self::LOG_NAME, sprintf(
					'Page %d: its files directory could not be moved to the %s place.',
					$id,
					$wantsSecure ? 'secured' : 'public'
				));
			}
		}

		return $renamed;
	}

	/**
	 * Release start of a page when it is switched on, else 0.
	 * @param Page $page
	 * @return int
	 */
	protected function getReleaseStart(Page $page): int {
		$template = $page->template;
		if (!$template->hasField('releasetime_start')) {
			return 0;
		}
		if ($template->hasField('releasetime_start_activate') && !$page->getUnformatted('releasetime_start_activate')) {
			return 0;
		}

		return (int) $page->getUnformatted('releasetime_start');
	}
}
