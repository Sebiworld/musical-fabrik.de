<?php
namespace ProcessWire;

// The backend serves no HTML pages: the frontend is a separate app and gets
// page contents only through the API, which renders pages as JSON. Every
// other page request ends in the same 404 as an unknown URL, also for
// logged-in users. The hooks are added here (init) because ProcessWire
// resolves the requested page before the ready state.

// A page URL outside the admin resolves to no page, so ProcessWire answers it
// like an unknown URL. Without this, an existing page (also one a guest may
// not see) would answer a URL without trailing slash with a redirect and an
// unknown URL with 404, which tells whether a page exists. Requests for
// secured page files (`pagefileSecure`) keep their own access check, and
// URLs of the API and of path hooks match no page anyway.
$wire->addHookAfter('PagesRequest::getPage', function (HookEvent $event) {
	$page = $event->return;
	if (!($page instanceof Page) || !$page->id) {
		return;
	}

	$request = $event->object;
	if ($request->getFile()) {
		return;
	}
	if ($page->rootParent()->id === (int) $event->wire('config')->adminRootPageID) {
		return;
	}

	$event->return = $request->setPage($event->wire('pages')->newNullPage());
});

// Second line of defense for every page render: output is allowed for API
// requests (AppApi matches the request URL against its endpoint) and for
// Twack JSON output switched on by server code; request headers alone never
// allow it. The admin keeps working.
$renderOnlyForTheApi = function (HookEvent $event) {
	$page = $event->object;
	$options = $event->arguments(0);

	// $page->render('field_name') renders a single field, not the page.
	if (is_string($options) && $options !== '' && ctype_alnum(str_replace('_', '', $options))) {
		return;
	}
	if ($page->template->name === 'admin') {
		return;
	}

	$appApi = $event->wire('modules')->get('AppApi');
	if ($appApi instanceof AppApi && $appApi->isApiCall()) {
		return;
	}

	// JSON output that server code switched on with enableAjaxResponse()
	// (the page handler of the API, also when called in-process). Twack
	// also reports an ajax call for the client header X-Requested-With
	// ($config->ajax), so that case does not count.
	$twack = $event->wire('twack');
	if ($twack instanceof Twack && $twack->isTwackAjaxCall() && !$event->wire('config')->ajax) {
		return;
	}

	// ProcessPageView renders the 404 page after a Wire404Exception (status
	// 404 is already sent). Answer it with a short text instead of throwing
	// again, which would end in a 500.
	if ($page->id === (int) $event->wire('config')->http404PageID) {
		$event->replace = true;
		$event->cancelHooks = true;
		$event->return = '404 Not Found';
		return;
	}

	throw new Wire404Exception('Pages are only available through the API.');
};
// Priority 10: before other before-hooks with the default priority 100, e.g.
// the vote action of FieldtypeComments, which answers ajax requests itself.
// Page::render calls Page::renderPage (ProcessWire 3.0.253+), which is hooked
// as well in case it gets called directly: on the usual path the render hook
// already returned, threw or replaced the render, so renderPage either runs
// for an allowed request (the check passes again) or not at all.
$wire->addHookBefore('Page::render', $renderOnlyForTheApi, ['priority' => 10]);
$wire->addHookBefore('Page::renderPage', $renderOnlyForTheApi, ['priority' => 10]);

// Projects that are not released yet (unpublished, or release time not
// reached) are secret together with everything below them: only superusers
// and roles with "page-view-not-released" may see them (SecretPages). These
// hooks are added here (init), not in site/ready.php, so that they apply to
// the whole request.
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

// Secret pages in the admin: users who may not see them (SecretPages) find
// them nowhere and cannot change them.

// Page reference fields offer only pages the user may see. A page that is
// stored already stays in the list (labelled by the placeholder below), or
// ProcessWire would drop it from the field on the next save. Priority 200:
// after the hook in site/ready.php that looks for the pages of a project
// without release time checks.
$wire->addHookAfter('InputfieldPage::getSelectablePages', function (HookEvent $event) use ($secretPages) {
	$selectable = $event->return;
	if (!($selectable instanceof PageArray) || $secretPages->maySee()) {
		return;
	}

	foreach ($selectable as $page) {
		if ($secretPages->hidesFrom($page)) {
			$selectable->remove($page);
		}
	}

	$stored = $event->object->attr('value');
	if ($stored instanceof Page) {
		$stored = $stored->id ? [$stored] : [];
	}
	foreach (is_iterable($stored) ? $stored : [] as $page) {
		if ($page instanceof Page && $page->id && !$selectable->has($page) && $secretPages->hidesFrom($page)) {
			$selectable->add($page);
		}
	}
	$event->return = $selectable;
}, ['priority' => 200]);

// A stored reference to a secret page shows a placeholder instead of its
// title (select, checkboxes, radios, asm select).
$wire->addHookAfter('InputfieldPage::renderPageLabel', function (HookEvent $event) use ($secretPages) {
	$page = $event->arguments(0);
	if ($page instanceof Page && $secretPages->hidesFrom($page)) {
		$event->return = $secretPages->getPlaceholderLabel();
	}
});

// The autocomplete input reads the titles of its stored pages itself.
$wire->addHookBefore('InputfieldPageAutocomplete::renderListItem', function (HookEvent $event) use ($secretPages) {
	if ($event->arguments(2) === 'itemTemplate') {
		return;
	}
	$page = $event->wire('pages')->get((int) $event->arguments(1));
	if ($page->id && $secretPages->hidesFrom($page)) {
		$event->arguments(0, $secretPages->getPlaceholderLabel());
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
		if ($secretPages->hidesFrom($page)) {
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

// Searches in the admin (quick search, Lister, autocomplete and link dialog,
// parent choice when adding a page) leave secret pages out. Only admin
// requests: the API checks viewable() of every page itself, and its counts
// and pages stay as they are.
$wire->addHookAfter('PageFinder::getQueryAllowedTemplatesWhere', function (HookEvent $event) use ($secretPages) {
	$event->return = $secretPages->restrictFindWhere((string) $event->return);
});

// The page search, the Lister and the filters of page lists search with
// conditions the user wrote. During these searches secret pages do not exist
// for users who may not see them, neither as result nor in a condition about
// another page. Finds of ProcessWire and of the site itself are not affected.
$wire->addHookAfter('PageFinder::getQuery', function (HookEvent $event) use ($secretPages) {
	if ($event->return instanceof DatabaseQuerySelect) {
		$secretPages->restrictUserSearch($event->return);
	}
});
// Conditions are about pages only: other names give the same error as a field
// that does not exist. PageFinder resolves types of fields before it looks for
// the name of a field.
$wire->addHookBefore('PageFinder::getQuery', function (HookEvent $event) use ($secretPages) {
	$selectors = $event->arguments(0);
	$name = $selectors instanceof Selectors ? $secretPages->findFieldTypeCondition($selectors) : '';
	if ($name !== '') {
		$event->object->syntaxError("Field does not exist: $name");
	}
});
$wire->addHookBefore('PageFinder::getQueryUnknownField', function (HookEvent $event) use ($secretPages) {
	if (!$secretPages->isSearchableName((string) $event->arguments(0))) {
		$event->replace = true;
		$event->return = false;
	}
});
foreach (['ProcessPageLister::getSelector', 'ProcessPageLister::findResults', 'InputfieldSelector::render'] as $method) {
	$wire->addHookBefore($method, function () use ($secretPages) {
		$secretPages->startUserSearch();
	});
	$wire->addHookAfter($method, function () use ($secretPages) {
		$secretPages->endUserSearch();
	});
}
// The Lister resolves types of fields while it prepares its stored conditions
// and order, before PageFinder gets them. It works with unknown names meanwhile.
$listerSession = [];
$wire->addHookBefore('ProcessPageLister::getSelector', function (HookEvent $event) use ($secretPages, &$listerSession) {
	$listerSession = [];
	foreach (['selector', 'sort'] as $key) {
		$value = (string) $event->object->sessionGet($key);
		$masked = $secretPages->maskFieldTypes($value);
		if ($masked !== $value) {
			$listerSession[$key] = $value;
			$event->object->sessionSet($key, $masked);
		}
	}
});
$wire->addHookAfter('ProcessPageLister::getSelector', function (HookEvent $event) use ($secretPages, &$listerSession) {
	if (!$listerSession) {
		return;
	}
	foreach ($listerSession as $key => $value) {
		$event->object->sessionSet($key, $value);
	}
	$listerSession = [];
	$event->return = $secretPages->restoreFieldTypes((string) $event->return);
});
$isPageSearch = function () use ($wire): bool {
	return $wire->page && (string) $wire->page->get('process') === 'ProcessPageSearch';
};
$wire->addHookBefore('ProcessController::execute', function () use ($secretPages, $isPageSearch) {
	if ($isPageSearch()) {
		$secretPages->startUserSearch();
	}
});
$wire->addHookAfter('ProcessController::execute', function () use ($secretPages, $isPageSearch) {
	if ($isPageSearch()) {
		$secretPages->endUserSearch();
	}
});
// InputfieldSelector answers the requests of the filters while the modules get
// ready, and ends the request. site/ready.php ends this search otherwise.
if ($wire->config->ajax && $wire->input->get('InputfieldSelector')) {
	$secretPages->startUserSearch();
}
// After an exception the hooks above do not end the search.
$wire->addHookBefore('ProcessPageView::finished', function () use ($secretPages) {
	$secretPages->endUserSearch(true);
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
// Files in the trash are not public either: a page trashed below a secret
// project is no longer below it. ProcessWire moves the directories of its
// children before they get the status of the trash, but isTrash() also looks
// at the parents.
$wire->addHookAfter('Page::isPublic', function (HookEvent $event) use ($secretPages) {
	if ($event->return && ($event->object->isTrash() || $secretPages->isSecret($event->object))) {
		$event->return = false;
	}
});

// ProcessWire moves a directory only when the files of that page are used. A
// change of a project moves the directories of all its pages at once, and
// forgets the known secret projects.
// Tags and pages with tags decide which tags are secret.
$decidesOnTags = function (Page $page): bool {
	return $page->template->name === SecretPages::PROJECT_TEMPLATE
		|| $page->template->name === SecretPages::TAG_TEMPLATE
		|| $page->template->hasField(SecretPages::TAGS_FIELD);
};
$wire->addHookAfter('Pages::saved', function (HookEvent $event) use ($secretPages, $decidesOnTags) {
	$page = $event->arguments(0);
	if (!($page instanceof Page) || !$page->template || !$decidesOnTags($page)) {
		return;
	}
	$secretPages->clearCache();
	if ($page->template->name === SecretPages::PROJECT_TEMPLATE) {
		$secretPages->syncFileDirectories($page);
	}
});
// A page that moves (also to and from the trash) takes the directories of its
// whole branch along. ProcessWire itself leaves out the repeater items.
// Projects are covered by the hook above. A move to or from the trash also
// changes which pages in the trash are secret.
$wire->addHookAfter('Pages::moved', function (HookEvent $event) use ($secretPages) {
	$secretPages->clearCache();
	$page = $event->arguments(0);
	if ($page instanceof Page && $page->template && $page->template->name !== SecretPages::PROJECT_TEMPLATE) {
		$secretPages->syncFileDirectories($page);
	}
});
$wire->addHookAfter('Pages::savedField', function (HookEvent $event) use ($secretPages, $decidesOnTags) {
	$page = $event->arguments(0);
	if ($page instanceof Page && $page->template && $decidesOnTags($page)) {
		$secretPages->clearCache();
	}
});
// The name of a page in the trash tells where it came from, which decides
// whether it is secret.
$wire->addHookBefore('Pages::saveReady', function (HookEvent $event) use ($secretPages) {
	$secretPages->keepTrashOrigin($event->arguments(0));
});
// Any deleted page can be the place that a page in the trash came from.
$wire->addHookAfter('Pages::deleted', function () use ($secretPages) {
	$secretPages->clearCache();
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
