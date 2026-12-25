<?php
namespace ProcessWire;

// Projects that are not released yet (unpublished, or release time not
// reached) are secret together with everything below them: only superusers
// and roles with "page-view-not-released" may see them (SecretPages).
require_once $wire->config->paths->templates . 'utils/secret_pages.class.php';
$secretPages = $wire->wire(new SecretPages());
$wire->wire('secretPages', $secretPages);

// viewable() of ProcessWire only checks the status of the page itself, so the
// published pages of an unpublished project would be visible to everyone
// (PageAccessReleasetime already checks the release time of all parents).
// Other unpublished parents (e.g. a parent role) do not hide their children,
// as in ProcessWire. Pages of the admin tree (admin pages, users, roles,
// repeater items) keep their own rules: repeater items follow the page that
// holds them.
$wire->addHookAfter('Page::viewable', function (HookEvent $event) use ($secretPages) {
	if (!$event->return) {
		return;
	}

	// viewable($user) asks for another user than the current one.
	$user = $event->arguments(0) instanceof User ? $event->arguments(0) : null;
	if ($secretPages->hidesFrom($event->object, $user, false)) {
		$event->return = false;
	}
});

$wire->addHookAfter('InputfieldPage::getSelectablePages', function ($event) {
	if ($event->object->hasField == 'portraits' || $event->object->hasField == 'portrait') {
		$currentPage = $event->arguments('page');
		if ($currentPage instanceof RepeaterPage) {
			// Find Repeater parent
			$currentPage = $currentPage->getForPage();
		}

		$projectpage = $currentPage->closest('template.name=project|home');
		if (!($projectpage instanceof Page) || !$projectpage->id) {
			$projectpage = $event->pages->get('/');
		}
		$event->return = $projectpage->find('template.name=portrait, sort=title');
	} else if ($event->object->hasField == 'casts' || $event->object->hasField == 'cast') {
		$currentPage = $event->arguments('page');
		if ($currentPage instanceof RepeaterPage) {
			// Find Repeater parent
			$currentPage = $currentPage->getForPage();
		}

		$projectpage = $currentPage->closest('template.name=project|home');
		if (!($projectpage instanceof Page) || !$projectpage->id) {
			$projectpage = $event->pages->get('/');
		}
		$event->return = $projectpage->find('template.name=cast');
	} else if ($event->object->hasField == 'seasons') {
		$currentPage = $event->arguments('page');
		if ($currentPage instanceof RepeaterPage) {
			// Find Repeater parent
			$currentPage = $currentPage->getForPage();
		}

		$projectpage = $currentPage->closest('template.name=project|home');
		if (!($projectpage instanceof Page) || !$projectpage->id) {
			$projectpage = $event->pages->get('/');
		}
		$event->return = $projectpage->find('template.name=season');
	}
});


// Secret pages in the admin: users who may not see them (SecretPages) find
// them nowhere and cannot change them.

// Page reference fields offer only pages the user may see, and no role of a
// secret project (the roles of a user, the role filter of the Lister). A page
// that is stored already stays in the list (labelled by the placeholder
// below), or ProcessWire would drop it from the field on the next save (or,
// for roles, restore it with a message that names it). Priority 200: after
// the hooks above, which look for pages without release time checks.
$wire->addHookAfter('InputfieldPage::getSelectablePages', function (HookEvent $event) use ($secretPages) {
	$selectable = $event->return;
	if (!($selectable instanceof PageArray) || $secretPages->maySee()) {
		return;
	}

	foreach ($selectable as $page) {
		if ($secretPages->hidesNameFrom($page)) {
			$selectable->remove($page);
		}
	}

	$stored = $event->object->attr('value');
	if ($stored instanceof Page) {
		$stored = $stored->id ? [$stored] : [];
	}
	foreach (is_iterable($stored) ? $stored : [] as $page) {
		if ($page instanceof Page && $page->id && !$selectable->has($page) && $secretPages->hidesNameFrom($page)) {
			$selectable->add($page);
		}
	}
	$event->return = $selectable;
}, ['priority' => 200]);

// A stored reference to a secret page or to a role of a secret project shows
// a placeholder instead of its title or name (select, checkboxes, radios, asm
// select).
$wire->addHookAfter('InputfieldPage::renderPageLabel', function (HookEvent $event) use ($secretPages) {
	$page = $event->arguments(0);
	if ($page instanceof Page && $secretPages->hidesNameFrom($page)) {
		$event->return = $secretPages->getPlaceholderLabel();
	}
});

// Locked or read-only page fields render their stored pages themselves.
$wire->addHookBefore('InputfieldPage::renderValue', function (HookEvent $event) use ($secretPages) {
	$inputfield = $event->object;
	$value = $inputfield->attr('value');
	if ($secretPages->withoutHiddenPages($value) === $value) {
		return;
	}

	$labelFormat = $inputfield->labelFieldName === '.' ? (string) $inputfield->labelFieldFormat : '';
	$labelField = $inputfield->labelFieldName && $inputfield->labelFieldName !== '.' ? $inputfield->labelFieldName : 'title';
	$sanitizer = $event->wire('sanitizer');
	$label = function (Page $page) use ($secretPages, $labelFormat, $labelField, $sanitizer): string {
		if ($secretPages->hidesNameFrom($page)) {
			return $sanitizer->entities($secretPages->getPlaceholderLabel());
		}
		$of = $page->of();
		$page->of(true);
		$text = $labelFormat ? $page->getText($labelFormat, true, true) : (string) $page->get($labelField . '|name');
		$page->of($of);

		return strlen($text) ? $text : (string) $page->name;
	};

	if ($value instanceof Page) {
		$out = $label($value);
	} else {
		$out = '<ul class="PageArray pw-bullets">';
		foreach ($value as $page) {
			$out .= '<li>' . $label($page) . '</li>';
		}
		$out .= '</ul>';
	}
	$event->replace = true;
	$event->return = $out;
});

// Formatted values of page reference fields (Lister columns, markup of
// field tags) leave out pages the user may not see, in the admin. Not for
// system fields: the permissions of roles are read through here while the
// permissions of the user are checked.
$wire->addHookAfter('FieldtypePage::formatValue', function (HookEvent $event) use ($secretPages) {
	static $running = false;
	$field = $event->arguments(1);
	if ($running || !($field instanceof Field) || ($field->flags & Field::flagSystem) || !$secretPages->isAdminRequest()) {
		return;
	}
	$running = true;
	try {
		$value = $event->return;
		$visible = $secretPages->withoutHiddenPages($value);
		if ($visible !== $value) {
			$event->return = $visible instanceof Page || $visible instanceof PageArray
				? $visible
				: $event->object->getBlankValue($event->arguments(0), $field);
		}
	} finally {
		$running = false;
	}
});

// Lister columns (also of system fields such as the roles of users) print
// stored page references through markupValue: without pages the user may
// not see, nor roles of secret projects. A column with a delimiter (the
// roles of users: ", ") renders each page on its own: while Lister renders
// its results, a hidden page becomes a marker, which is removed afterwards
// together with its delimiter.
$listerRendering = 0;
$wire->addHookBefore('ProcessPageLister::renderResults', function () use (&$listerRendering) {
	$listerRendering++;
});
$wire->addHookAfter('ProcessPageLister::renderResults', function (HookEvent $event) use (&$listerRendering, $secretPages) {
	$listerRendering = max(0, $listerRendering - 1);
	if (is_string($event->return)) {
		$delimiters = $event->object->delimiters;
		$event->return = $secretPages->removeListerMarkers($event->return, [...(is_array($delimiters) ? $delimiters : []), '<br />']);
	}
});
$wire->addHookBefore('FieldtypePage::markupValue', function (HookEvent $event) use ($secretPages, &$listerRendering) {
	$page = $event->arguments(0);
	$field = $event->arguments(1);
	if ($secretPages->maySee() || !($page instanceof Page) || !($field instanceof Field)) {
		return;
	}
	$value = $event->arguments(2) ?? $page->getFormatted($field->name);
	$visible = $secretPages->withoutHiddenPages($value);
	if ($visible !== $value) {
		if ($value instanceof Page && $listerRendering > 0) {
			$event->replace = true;
			$event->return = SecretPages::LISTER_MARKER;

			return;
		}
		$value = $visible instanceof Page || $visible instanceof PageArray ? $visible : $event->object->getBlankValue($page, $field);
	}
	$event->arguments(2, $value);
});

// The user management names roles where no field is involved: the user list
// without Lister (names and titles of the roles of each user), the "Users"
// navigation (one entry per role) and messages of ProcessUser on a save (a
// role that may not be added or removed). Accounts that may not see secret pages get no
// name or title of a role of a secret project there. What they may assign
// stays as it is.
$wire->addHookAfter('ProcessUser::executeList', function (HookEvent $event) use ($secretPages) {
	if (is_string($event->return)) {
		$event->return = $secretPages->maskSecretRolesInUserList($event->return);
	}
});
$wire->addHookAfter('ProcessUser::executeNavJSON', function (HookEvent $event) use ($secretPages) {
	$out = $event->return;
	if ($secretPages->maySee() || (!is_array($out) && !is_string($out))) {
		return;
	}
	$secretUrls = array_map(fn (int $id) => '?roles=' . $id, $secretPages->getSecretRoleIds());
	$data = is_array($out) ? $out : json_decode($out, true);
	if (!$secretUrls || !is_array($data) || !isset($data['list']) || !is_array($data['list'])) {
		return;
	}
	$data['list'] = array_values(array_filter(
		$data['list'],
		fn ($item) => !is_array($item) || !in_array($item['url'] ?? '', $secretUrls, true)
	));
	$event->return = is_array($out) ? $data : json_encode($data);
});
$wire->addHookAfter('Pages::save', function (HookEvent $event) use ($secretPages) {
	if (!($event->arguments(0) instanceof User) || $secretPages->maySee()) {
		return;
	}
	foreach ($event->wire('notices') as $notice) {
		if ($notice instanceof Notice && $notice->class === 'ProcessUser' && is_string($notice->text)) {
			$notice->text = $secretPages->maskSecretRoleInUserMessage($notice->text);
		}
	}
});

// The page editor lists the roles that may access the page ("Who can access
// this page?"), taken from the access settings of the template. Users who may
// not see secret pages get this table without the roles of secret projects.
// Only the rows of the table change, right before it is rendered:
// Page::getAccessRoles() and the template decide the access of everybody and
// stay as they are.
$buildingAccessTable = 0;
$wire->addHookBefore('ProcessPageEdit::buildFormRoles', function () use (&$buildingAccessTable) {
	$buildingAccessTable++;
});
$wire->addHookAfter('ProcessPageEdit::buildFormRoles', function () use (&$buildingAccessTable) {
	$buildingAccessTable = max(0, $buildingAccessTable - 1);
});
$wire->addHookBefore('MarkupAdminDataTable::render', function (HookEvent $event) use (&$buildingAccessTable, $secretPages) {
	if ($buildingAccessTable > 0) {
		$secretPages->removeSecretRoleRows($event->object);
	}
});

// The page search of the admin (autocomplete, ?get=<field>) returns stored
// page references of its matches unformatted. Pages the user may not see are
// taken out of its JSON answer.
$wire->addHookAfter('ProcessPageSearch::executeFor', function (HookEvent $event) use ($secretPages) {
	$out = $event->return;
	if ($secretPages->maySee() || !is_string($out) || !$event->wire('config')->ajax) {
		return;
	}
	$data = json_decode($out, true);
	if (!is_array($data) || !isset($data['matches']) || !is_array($data['matches'])) {
		return;
	}

	$pages = $event->wire('pages');
	$isHidden = function ($item) use ($pages, $secretPages): bool {
		return is_array($item) && isset($item['id'], $item['template'], $item['path'])
			&& $secretPages->hidesFrom($pages->get((int) $item['id']));
	};
	$clean = function (array $values) use (&$clean, $isHidden): array {
		$isList = array_is_list($values);
		foreach ($values as $key => $item) {
			if ($isHidden($item)) {
				if ($isList) {
					unset($values[$key]);
				} else {
					$values[$key] = null;
				}
			} elseif (is_array($item)) {
				$values[$key] = $clean($item);
			}
		}

		return $isList ? array_values($values) : $values;
	};
	foreach ($data['matches'] as $index => $match) {
		if (!is_array($match)) {
			continue;
		}
		foreach ($match as $key => $item) {
			if (in_array($key, ['id', 'parent_id', 'template', 'path', 'name'], true)) {
				continue;
			}
			if ($isHidden($item)) {
				$data['matches'][$index][$key] = null;
			} elseif (is_array($item)) {
				$data['matches'][$index][$key] = $clean($item);
			}
		}
	}
	$event->return = json_encode($data);
});

// The page list multiple select reads the titles of its stored pages itself.
$wire->addHookAfter('InputfieldPageListSelectMultiple::render', function (HookEvent $event) use ($secretPages) {
	$value = $event->object->attr('value');
	if ($secretPages->maySee() || !is_array($value)) {
		return;
	}

	$out = (string) $event->return;
	$placeholder = $event->wire('sanitizer')->entities($secretPages->getPlaceholderLabel());
	foreach ($value as $id) {
		$page = $event->wire('pages')->get((int) $id);
		if (!$page->id || !$secretPages->hidesFrom($page)) {
			continue;
		}
		$out = preg_replace(
			"#(<span class='itemValue'>" . (int) $page->id . "</span><span class='itemLabel'>).*?(</span>)#s",
			'${1}' . $placeholder . '${2}',
			$out
		);
	}
	$event->return = $out;
});

// The choice of permissions (field type of the module PageAccessPermissions)
// names every permission, also those that only roles of secret projects grant
// (their names carry the project) and those that no role grants (nothing ties
// them to a project). Users who may not see secret pages do not get them as
// options. A permission that the page stores already stays chosen with the
// placeholder label, so saving the page keeps it.
$wire->addHookAfter('Field::getInputfield', function (HookEvent $event) use ($secretPages) {
	$field = $event->object;
	$inputfield = $event->return;
	if (!($inputfield instanceof InputfieldSelect) || !($field->type instanceof FieldtypePageAccessPermissions) || $secretPages->maySee()) {
		return;
	}
	$hidden = array_unique(array_merge($secretPages->getSecretPermissionIds(), $secretPages->getUnassignedPermissionIds()));
	if (!$hidden) {
		return;
	}

	$stored = [];
	$page = $event->arguments(0);
	if ($page instanceof Page && $page->template && $page->template->hasField($field)) {
		foreach ((array) $page->getUnformatted($field->name) as $item) {
			$stored[] = $item instanceof Page ? (int) $item->id : (int) $item;
		}
	}
	foreach ($hidden as $id) {
		if (in_array($id, $stored, true)) {
			$inputfield->optionLabel($id, $secretPages->getPlaceholderLabel());
		} else {
			$inputfield->removeOption($id);
		}
	}
});

// Searches in the admin (quick search, Lister, autocomplete and link dialog,
// parent choice when adding a page) leave secret pages out. Only admin
// requests: the API checks viewable() of every page itself, and its counts
// and pages stay as they are.
$wire->addHookAfter('PageFinder::getQueryAllowedTemplatesWhere', function (HookEvent $event) use ($secretPages) {
	$event->return = $secretPages->restrictFindWhere((string) $event->return);
});

// Secret pages cannot be listed, edited, cloned or get children. Moving,
// sorting, publishing, trashing and deleting depend on editable() in
// ProcessWire. Listing covers pages below an unpublished project, which
// ProcessWire and PageAccessReleasetime would still list.
foreach (['listable', 'editable', 'addable', 'cloneable'] as $permission) {
	$wire->addHookAfter('Page::' . $permission, function (HookEvent $event) use ($secretPages) {
		if ($event->return && $secretPages->hidesFrom($event->object)) {
			$event->return = false;
		}
	});
}

// The image dialog of the editor checks only "page-view" of the page whose
// images it shows.
$denySecretImages = function (HookEvent $event) use ($secretPages) {
	$property = new \ReflectionProperty($event->object, 'masterPage');
	$property->setAccessible(true);
	$page = $property->getValue($event->object);
	if ($page instanceof Page && $page->id && $secretPages->hidesFrom($page)) {
		throw new WirePermissionException($secretPages->getNoAccessMessage());
	}
};
foreach (['execute', 'executeEdit', 'executeResize', 'executeVariations'] as $method) {
	$wire->addHookBefore('ProcessPageEditImageSelect::' . $method, $denySecretImages);
}

// The page tree names the URL of a page that the user may not list. It gets
// a message without the page instead, the same for every such page.
$wire->addHookBefore('ProcessPageList::execute', function (HookEvent $event) use ($secretPages) {
	$id = (int) $event->object->id;
	if (!$id) {
		$id = (int) $event->wire('input')->get('id');
	}
	$page = $event->wire('pages')->get('id=' . ($id > 0 ? $id : 1) . ', status<' . Page::statusMax);
	if (!$page->id || !$page->listable()) {
		throw new WirePermissionException($secretPages->getNoAccessMessage());
	}
});

// Adding a page to a parent and moving or sorting pages name the path of a
// parent the user may not add to. Parents the user may not list get the same
// message as the page tree instead.
$denyUnlistedParent = function (int $parentId) use ($secretPages, $wire): void {
	if ($parentId < 1) {
		return;
	}
	$parent = $wire->pages->get('id=' . $parentId . ', status<' . Page::statusMax);
	if (!$parent->id || !$parent->listable()) {
		throw new WirePermissionException($secretPages->getNoAccessMessage());
	}
};
$wire->addHookBefore('ProcessPageAdd::execute', function (HookEvent $event) use ($denyUnlistedParent) {
	$input = $event->wire('input');
	$denyUnlistedParent((int) ($input->post('parent_id') ?: $input->get('parent_id')));
});
$wire->addHookBefore('ProcessPageSort::execute', function (HookEvent $event) use ($denyUnlistedParent) {
	$input = $event->wire('input');
	$denyUnlistedParent((int) $input->post('parent_id'));
	$denyUnlistedParent((int) $input->post('id'));
});

// Files of secret pages are not public: with $config->pagefileSecure,
// ProcessWire moves their directory to the secured one (prefix "-"), which the
// web server does not deliver. Repeater items ask the page that holds them.
$wire->addHookAfter('Page::isPublic', function (HookEvent $event) use ($secretPages) {
	if ($event->return && $secretPages->isSecret($event->object)) {
		$event->return = false;
	}
});

// ProcessWire moves a directory only when the files of that page are used. A
// change of a project moves the directories of all its pages at once, and
// forgets the known secret projects.
// Pages with tags decide which tags are secret, roles (field "project") which
// roles are secret.
$wire->addHookAfter('Pages::saved', function (HookEvent $event) use ($secretPages) {
	$page = $event->arguments(0);
	if (!($page instanceof Page) || !$page->template) {
		return;
	}
	if ($page->template->name === SecretPages::PROJECT_TEMPLATE) {
		$secretPages->clearCache();
		$secretPages->syncFileDirectories($page);
	} elseif ($page->template->hasField(SecretPages::TAGS_FIELD) || $page instanceof Role) {
		$secretPages->clearCache();
	}
});
$wire->addHookAfter('Pages::deleted', function (HookEvent $event) use ($secretPages) {
	$page = $event->arguments(0);
	if ($page instanceof Page && $page->template
		&& ($page->template->name === SecretPages::PROJECT_TEMPLATE || $page->template->hasField(SecretPages::TAGS_FIELD) || $page instanceof Role)) {
		$secretPages->clearCache();
	}
});

// ProcessWire loads page reference fields without unpublished pages (unless
// the field allows them), so they never reach the editor, and the next save of
// the field removed them from the database. Stored unpublished pages stay
// stored; what the field returns stays as it is. Not for system fields.
$wire->addHookAfter('FieldtypePage::sleepValue', function (HookEvent $event) {
	$page = $event->arguments(0);
	$field = $event->arguments(1);
	if (!($page instanceof Page) || !$page->id || !($field instanceof Field) || ($field->flags & Field::flagSystem)) {
		return;
	}
	$context = $field->hasContext($page) ? $field->getContext($page) : $field;
	if ($context->get('allowUnpub')) {
		return;
	}

	$database = $event->wire('database');
	$table = $database->escapeTable($field->getTable());
	$query = $database->prepare("SELECT data FROM `$table` WHERE pages_id=:id ORDER BY sort");
	$query->execute([':id' => (int) $page->id]);
	$stored = array_map('intval', $query->fetchAll(\PDO::FETCH_COLUMN));
	$ids = array_map('intval', (array) $event->return);
	$missing = array_values(array_diff($stored, $ids));
	if (!$missing) {
		return;
	}

	$isSingle = $context->get('derefAsPage') > 0;
	if ($isSingle && $ids) {
		// A single page field got another page: that one replaces the stored one.
		return;
	}
	$kept = [];
	foreach ($event->wire('pages')->getById($missing, ['getNumChildren' => false]) as $missingPage) {
		if ($missingPage->hasStatus(Page::statusUnpublished) && !$missingPage->isTrash()) {
			$kept[] = (int) $missingPage->id;
		}
	}
	if (!$kept) {
		return;
	}
	if ($isSingle) {
		$event->return = [reset($kept)];

		return;
	}

	// Keep them at their stored places.
	foreach ($stored as $position => $id) {
		if (in_array($id, $kept, true)) {
			array_splice($ids, min($position, count($ids)), 0, [$id]);
		}
	}
	$event->return = $ids;
});

// Add the brand name after the title.
$wire->addHookAfter('SeoMaestro::renderSeoDataValue', function (HookEvent $event) {
	$group = $event->arguments(0);
	$name = $event->arguments(1);
	$value = $event->arguments(2);

	// Insert default values if empty:
	if (empty($value)) {
		if ($name === 'image') {
			$value = '/site/templates/assets/static_img/mf_hero.jpg';
			$event->return = $value;
		} elseif ($group === 'meta' && $name === 'description') {
			$value = 'Der Musical-Fabrik e.V. ist ein gemeinnütziger Verein, der generations-, interessen- und grenzübergreifend Menschen die Gelegenheit gibt, ihr Können auszuleben.';
			$event->return = $value;
		}
	}

	if ($group === 'meta' && $name === 'title') {
		$event->return = htmlspecialchars(strip_tags($value));
	} elseif ($name === 'description') {
		$event->return = htmlspecialchars(trim(str_replace('&nbsp;', ' ', strip_tags($value))));
	}
});

// Servers with $config->noindex (e.g. test servers) render every page as
// noindex, nofollow and leave it out of the sitemap. Only the rendered values
// change, the stored settings of the field stay as they are.
if ($wire->config->noindex === true) {
	$wire->addHookAfter('SeoMaestro::renderSeoDataValue', function (HookEvent $event) {
		$group = $event->arguments(0);
		$name = $event->arguments(1);

		if ($group === 'robots' && ($name === 'noIndex' || $name === 'noFollow')) {
			$event->return = 1;
		} elseif ($group === 'sitemap' && $name === 'include') {
			$event->return = 0;
		}
	});
}

// Performances have no page of their own in the frontend tree, so they are
// added to the sitemap of SeoMaestro with their frontend URL.
$wire->addHookAfter('SeoMaestro::sitemapItems', function (HookEvent $event) {
	$items = $event->return;
	$seoService = $event->wire('modules')->get('Twack')->getService('SeoService');
	foreach ($seoService->getPerformanceSitemapItems() as $item) {
		$items[] = $item;
	}
	$event->return = $items;
});

// The sitemap lists only public pages, by the same rule as the link preview:
// SeoMaestro itself would also list pages below an unpublished parent.
$wire->addHookAfter('SeoMaestro::sitemapAlwaysExclude', function (HookEvent $event) {
	$excluded = $event->return;
	$excluded->import($event->wire('modules')->get('Twack')->getService('SeoService')->getNotPublicSitemapPages());
	$event->return = $excluded;
});

// The sitemap file follows every change of a page: the change marks it as
// outdated, and the end of the next web request rewrites it (SitemapService).
$markSitemapOutdated = function (HookEvent $event) {
	$page = $event->arguments(0);
	$sitemap = $event->wire('modules')->get('Twack')->getService('SitemapService');
	if ($page instanceof Page && $sitemap->isRelevantChange($page)) {
		$sitemap->markOutdated();
	}
};
$wire->addHookAfter('Pages::saved', $markSitemapOutdated);
$wire->addHookAfter('Pages::deleted', $markSitemapOutdated);

// Runs after exit() as well, which ends API requests. SitemapService decides
// whether this request may write the sitemap: after sending the response
// (FastCGI), otherwise only in admin requests.
register_shutdown_function(function () use ($wire) {
	if (PHP_SAPI === 'cli') {
		return;
	}
	try {
		$wire->wire('modules')->get('Twack')->getService('SitemapService')->refreshAtEndOfRequest();
	} catch (\Throwable $e) {
		$wire->wire('log')->save('sitemap', 'Sitemap not refreshed: ' . $e->getMessage());
	}
});

// Link preview services run no JavaScript and only see the shell of the
// frontend. The web server sends their requests here with the frontend path
// in `path`, and they get the title, description and image of that page.
$wire->addHook('/link-preview/', function (HookEvent $event) {
	$service = $event->wire('modules')->get('Twack')->getService('LinkPreviewService');

	return $service->renderResponse($event->wire('input')->get('path'));
});

// "View" in the admin opens the page in the frontend: the backend renders no
// pages. Pages of the admin tree keep their own view, pages in the trash have
// no frontend counterpart and get no view link. Page::url and friends stay
// untouched, because API fields, sitemap and link previews depend on them.
$frontendViewService = function (HookEvent $event) {
	return $event->wire('modules')->get('Twack')->getService('SeoService');
};

$wire->addHookAfter('ProcessPageListActions::getActions', function (HookEvent $event) use ($frontendViewService) {
	$page = $event->arguments(0);
	$actions = $event->return;
	if (!is_array($actions) || !isset($actions['view']) || !($page instanceof Page)) {
		return;
	}

	$service = $frontendViewService($event);
	if ($service->isAdminPage($page)) {
		return;
	}
	if ($service->hasFrontendUrl($page)) {
		$actions['view']['url'] = $service->getFrontendUrl($page);
	} else {
		unset($actions['view']);
	}
	$event->return = $actions;
});

// The view tab of the page editor.
$wire->addHookBefore('ProcessPageEdit::buildFormView', function (HookEvent $event) use ($frontendViewService) {
	$page = $event->object->getPage();
	$service = $frontendViewService($event);
	if ($service->isAdminPage($page)) {
		return;
	}
	if ($service->hasFrontendUrl($page)) {
		$event->arguments(0, $service->getFrontendUrl($page));
	} else {
		$event->replace = true;
	}
});

// The entries of the view dropdown (panel, modal, new tab, exit and view).
$wire->addHookAfter('ProcessPageEdit::getViewActions', function (HookEvent $event) use ($frontendViewService) {
	$editor = $event->object;
	$page = $editor->getPage();
	$service = $frontendViewService($event);
	if ($service->isAdminPage($page) || $event->arguments(1)) {
		return;
	}
	if (!$service->hasFrontendUrl($page)) {
		$event->return = [];
		return;
	}

	$oldUrl = $editor->getViewUrl();
	$newUrl = $service->getFrontendUrl($page);
	$actions = [];
	foreach ($event->return as $name => $action) {
		// A draft page gets "?draft=1" appended to the view URL.
		$actions[$name] = str_replace(["'" . $oldUrl . "?draft=1'", "'" . $oldUrl . "'"], ["'" . $newUrl . "'", "'" . $newUrl . "'"], $action);
	}
	$event->return = $actions;
});

// "Save + View" redirects to the frontend, and is not offered without one.
$wire->addHookAfter('ProcessPageEdit::processSubmitAction', function (HookEvent $event) use ($frontendViewService) {
	if ($event->arguments(0) !== 'view') {
		return;
	}
	$editor = $event->object;
	$page = $editor->getPage();
	$service = $frontendViewService($event);
	if ($service->isAdminPage($page) || !$service->hasFrontendUrl($page)) {
		return;
	}
	$editor->setRedirectUrl($service->getFrontendUrl($page));
});

$wire->addHookAfter('ProcessPageEdit::getSubmitActions', function (HookEvent $event) use ($frontendViewService) {
	$page = $event->object->getPage();
	$actions = $event->return;
	$service = $frontendViewService($event);
	if (!isset($actions['view']) || $service->isAdminPage($page) || $service->hasFrontendUrl($page)) {
		return;
	}
	unset($actions['view']);
	$event->return = $actions;
});

// Files of pages that are not public (in preparation, locked, below an
// unpublished parent) are not stored by any cache, also not in the browser
// of a user who may see them. AppApiFile sets its own Cache-Control header
// right before it sends the file, so the header is replaced when the
// response headers go out. Error responses keep their headers.
$wire->addHookAfter('AppApiFile::isFileAccessible', function (HookEvent $event) {
	$accessPage = $event->arguments(1);
	if (!$event->return || !($accessPage instanceof Page)) {
		return;
	}

	$visibility = $event->wire('modules')->get('Twack')->getService('PublicVisibilityService');
	if ($visibility->isPublicPage($accessPage)) {
		return;
	}

	header_register_callback(function () {
		if (in_array(http_response_code(), [200, 206, 304], true)) {
			header('Cache-Control: private, no-store');
		}
	});
});
