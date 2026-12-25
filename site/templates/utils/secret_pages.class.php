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
 * Tag pages carry the title of a project: saving a page with tags below a
 * project gives it a tag named like the project (SebiMusicalFabrikFunctions).
 * A tag is secret while pages below secret projects use it and no other page
 * does.
 *
 * Roles of a secret project (field "project") are secret as well, and so are
 * permissions that only such roles grant: their names and titles usually
 * carry the project. Such roles stay pages of the admin tree: only their names
 * and titles are hidden (hidesNameFrom()), assignments stay as they are.
 *
 * Only superusers and roles with "page-view-not-released" may see secret
 * pages. The hooks in site/ready.php use this class as the one place that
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

	/**
	 * Marks the condition that restrictFindWhere() adds to the access check of
	 * PageFinder, so that it can be found and replaced again.
	 */
	const FIND_MARKER = '/*secret-projects*/';

	/** @var int[]|null ids of the secret projects, null when not known yet */
	protected $secretProjectIds = null;

	/** @var int time until the ids of the secret projects stay valid */
	protected $secretProjectIdsValidUntil = 0;

	/** @var int[]|null ids of the secret tags, null when not known yet */
	protected $secretTagIds = null;

	/** @var int[]|null ids of the roles of secret projects, null when not known yet */
	protected $secretRoleIds = null;

	/**
	 * Marks a page that Lister leaves out of a column with a delimiter, until
	 * removeListerMarkers() takes it out together with its delimiter.
	 */
	const LISTER_MARKER = "\x1Fhidden-page\x1F";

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
	 * @param Page $page
	 * @param bool $followRepeaters check repeater items by the page that holds them
	 * @return bool
	 */
	public function isSecret(Page $page, bool $followRepeaters = true): bool {
		if ($page->id && $page->template && $page->template->name === self::TAG_TEMPLATE) {
			return in_array((int) $page->id, $this->getSecretTagIds(), true);
		}

		$adminRootId = (int) $this->wire()->config->adminRootPageID;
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
			$item = $item->parent();
		}

		return false;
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
	 * page, or a role of a secret project (isSecretRole()). Roles belong to the
	 * admin tree and are no secret pages, so this changes nothing about what
	 * the user may do with them, only what the admin shows.
	 * @param Page $page
	 * @param User|null $user default: the current user
	 * @return bool
	 */
	public function hidesNameFrom(Page $page, ?User $user = null): bool {
		if ($this->maySee($user)) {
			return false;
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
		foreach ($this->wire()->pages->find('template=' . self::PROJECT_TEMPLATE . ', include=all') as $project) {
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

		return $ids;
	}

	/**
	 * Ids of the secret tags: tags that pages below secret projects use, and
	 * no other page. A tag that a page outside these projects uses shows its
	 * title there anyway. Kept like getSecretProjectIds(), and until a page
	 * with tags is saved or deleted.
	 * @return int[]
	 */
	public function getSecretTagIds(): array {
		$projectIds = $this->getSecretProjectIds();
		if ($this->secretTagIds !== null) {
			return $this->secretTagIds;
		}

		$this->secretTagIds = [];
		$field = $this->wire()->fields->get(self::TAGS_FIELD);
		$tagTemplate = $this->wire()->templates->get(self::TAG_TEMPLATE);
		if (!$projectIds || !$field || !$tagTemplate) {
			return $this->secretTagIds;
		}

		// Ids only, no access check: this runs inside the access check of PageFinder.
		$secretPageIds = $projectIds;
		foreach ($projectIds as $projectId) {
			$secretPageIds = array_merge($secretPageIds, $this->wire()->pages->findIDs('has_parent=' . $projectId . ', include=all'));
		}
		$secretPageIds = implode(',', array_map('intval', $secretPageIds));

		$table = $this->wire()->database->escapeTable($field->getTable());
		$sql = "SELECT DISTINCT tags.data FROM `$table` tags JOIN pages ON pages.id=tags.data"
			. ' WHERE pages.templates_id=' . (int) $tagTemplate->id . " AND tags.pages_id IN ($secretPageIds)"
			. " AND tags.data NOT IN (SELECT others.data FROM `$table` others WHERE others.pages_id NOT IN ($secretPageIds))";
		$this->secretTagIds = array_map('intval', $this->wire()->database->query($sql)->fetchAll(\PDO::FETCH_COLUMN));

		return $this->secretTagIds;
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
		$project = $this->wire()->pages->get('id=' . $projectId . ', include=all');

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

		$ids = [];
		foreach ($this->getRoleProjectIds() as $roleId => $projectId) {
			$project = $this->wire()->pages->get('id=' . $projectId . ', include=all');
			if ($project->id && $this->isSecret($project)) {
				$ids[] = $roleId;
			}
		}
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
			$role = $this->wire()->roles->get($id);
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
	 * Forgets the ids of the secret projects, tags and roles (after a project,
	 * a page with tags or a role changed).
	 */
	public function clearCache(): void {
		$this->secretProjectIds = null;
		$this->secretProjectIdsValidUntil = 0;
		$this->secretTagIds = null;
		$this->secretRoleIds = null;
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
	 * that secret projects and all pages below them are not found, for users
	 * who may not see them, in admin requests only. Finds without access check
	 * (include=all, check_access=0) do not get here.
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

		$ids = $this->getSecretProjectIds();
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
	 * Moves the file directories of a project, of all pages below it and of
	 * their repeater items to the place that matches their visibility now:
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

		$ids = array_merge([(int) $project->id], array_map('intval', $pages->findIDs('has_parent=' . $project->id . ', include=all')));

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
