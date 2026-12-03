<?php
namespace ProcessWire;

/**
 * Provides methods for reading contributions
 */
class ProjectRolesService extends TwackComponent {
	/** @var array<string, array<int, int>> position by page id among the visible siblings, per user and parent */
	private array $siblingIds = [];

	protected $projectPage;
	protected $portraitsContainer;

	/**
	 * Results of visibility checks within this request, by check, user and
	 * page. Cleared whenever a page is saved or deleted.
	 * @var array<string, bool>
	 */
	protected $visibilityCache = [];

	public function __construct($args) {
		parent::__construct($args);

		$this->projectPage = $this->page;
		if ($this->projectPage->template->name != 'project') {
			$this->projectPage = $this->page->closest('template.name^=project, template.name!=project_role, template.name!=project_roles_container, template.name!=projects_container');
		}

		if (isset($args['projectPage']) && $args['projectPage'] instanceof Page && $args['projectPage']->id) {
			$this->projectPage = $args['projectPage'];
		}

		if (!($this->projectPage instanceof Page) || !$this->projectPage->id) {
			$this->projectPage = wire('pages')->get('/');
		}

		$this->portraitsContainer = wire('pages')->find('template.name=portraits_container, include=hidden, has_parent=' . $this->projectPage->id);

		$this->wire('pages')->addHookAfter('savedPageOrField', $this, 'clearVisibilityCache');
		$this->wire('pages')->addHookAfter('deleted', $this, 'clearVisibilityCache');
	}

	/**
	 * Empties the cache of visibility checks (hooked to page saves and deletes).
	 */
	public function clearVisibilityCache($event = null) {
		$this->visibilityCache = [];
		$this->siblingIds = [];
	}

	/**
	 * Runs a visibility check once per request for the same check, user and page.
	 * @param string $check name of the check
	 * @param Page $page
	 * @param callable $callback returns the result
	 * @return bool
	 */
	protected function cachedVisibility($check, Page $page, callable $callback) {
		$key = $check . ':' . wire('user')->id . ':' . $page->id;
		if (!array_key_exists($key, $this->visibilityCache)) {
			$this->visibilityCache[$key] = (bool) $callback();
		}

		return $this->visibilityCache[$key];
	}

	/**
	 * May the current user see a portrait, cast or season referenced by a
	 * role or a performance? These templates have no template file, so
	 * viewable() is checked without it. This applies release times and
	 * permission locks of the page and its parents.
	 * @param Page $page
	 * @return bool
	 */
	public function isVisibleReference($page) {
		if (!($page instanceof Page) || !$page->id || $page->isTrash()) {
			return false;
		}

		return $this->cachedVisibility('reference', $page, function () use ($page) {
			return $page->viewable(false);
		});
	}

	/**
	 * Keeps the pages of isVisibleReference(), e.g. for the cast and season
	 * links of a performance.
	 * @param PageArray|Page[] $pages
	 * @return Page[]
	 */
	public function filterVisibleReferences($pages) {
		if ($pages instanceof PageArray) {
			$pages = $pages->getArray();
		}

		if (!is_array($pages)) {
			return [];
		}

		return array_values(array_filter($pages, function ($page) {
			return $this->isVisibleReference($page);
		}));
	}

	/**
	 * Is the participant entry (of a role) only for casts or only for seasons
	 * that the current user may not see? Whether the entry names any is read
	 * from the stored references, which also count unpublished pages (the
	 * loaded field value leaves them out for guests); what counts as seen is
	 * what the output shows (formatted value, visible pages only). Entries
	 * without any cast or season are not, they apply to all.
	 * @param Page $participant
	 * @return bool
	 */
	public function isForHiddenReferencesOnly($participant) {
		foreach (['seasons', 'casts'] as $fieldName) {
			if (!$participant->hasField($fieldName) || $this->countStoredReferences($participant, $fieldName) === 0) {
				continue;
			}

			$shown = $participant->get($fieldName);
			if (!($shown instanceof PageArray) || empty($this->filterVisibleReferences($shown))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Number of existing pages stored in a page reference field of a page,
	 * whatever their status.
	 * @param Page $page
	 * @param string $fieldName
	 * @return int
	 */
	protected function countStoredReferences(Page $page, $fieldName) {
		$field = $this->wire('fields')->get($fieldName);
		if (!($field instanceof Field) || !($field->type instanceof FieldtypePage)) {
			return 0;
		}

		$table = $this->wire('database')->escapeTable($field->getTable());
		$query = $this->wire('database')->prepare("SELECT COUNT(*) FROM `$table` AS f JOIN pages AS p ON p.id = f.data WHERE f.pages_id = :id");
		$query->bindValue(':id', (int) $page->id, \PDO::PARAM_INT);
		$query->execute();

		return (int) $query->fetchColumn();
	}

	public function getProjectCastAjax($page) {
		if (!($page instanceof Page) || !$page->id) {
			return null; // Skip if cast not found
		}

		if ($page->template->name != 'cast') {
			return null; // Skip if not a cast
		}

		if (!$this->isVisibleReference($page)) {
			return null;
		}

		$castOutput = AppApi::getAjaxOf($page);
		if (isset($castOutput['created'])) {
			unset($castOutput['created']);
		}
		if (isset($castOutput['modified'])) {
			unset($castOutput['modified']);
		}
		if (isset($castOutput['template'])) {
			unset($castOutput['template']);
		}

		if (!empty($page['text'])) {
			$castOutput['description'] = $page['text'];
		}

		$castOutput['sort'] = $this->getAdminPosition($page);

		$castOutput['hash'] = md5(json_encode($castOutput));

		return $castOutput;
	}

	/**
	 * Position of a page among the siblings the current user may see
	 * (isVisibleReference()), in the order the admin shows them (the parent's
	 * sortfield), starting at 0. Siblings the user may not see are left out,
	 * so the position does not reveal them.
	 */
	private function getAdminPosition(Page $page): int {
		$key = $this->wire('user')->id . ':' . $page->parent->id;
		if (!isset($this->siblingIds[$key])) {
			$siblings = $this->wire('pages')->find('parent=' . $page->parent->id . ', include=all');
			$visibleIds = array_map(fn (Page $sibling) => (int) $sibling->id, $this->filterVisibleReferences($siblings));
			$this->siblingIds[$key] = array_flip($visibleIds);
		}

		return $this->siblingIds[$key][$page->id] ?? 0;
	}

	public function getProjectSeasonAjax($page) {
		if (!($page instanceof Page) || !$page->id) {
			return null; // Skip if season not found
		}

		if ($page->template->name != 'season') {
			return null; // Skip if not a season
		}

		if (!$this->isVisibleReference($page)) {
			return null;
		}

		$seasonOutput = AppApi::getAjaxOf($page);
		if (isset($seasonOutput['created'])) {
			unset($seasonOutput['created']);
		}
		if (isset($seasonOutput['modified'])) {
			unset($seasonOutput['modified']);
		}
		if (isset($seasonOutput['template'])) {
			unset($seasonOutput['template']);
		}

		$seasonOutput['hash'] = md5(json_encode($seasonOutput));

		return $seasonOutput;
	}

	public function getProjectPortraitAjax($page) {
		if (!($page instanceof Page) || !$page->id) {
			return null; // Skip if portrait not found
		}

		if ($page->template->name != 'portrait') {
			return null; // Skip if not a portrait
		}

		if (!$this->isVisibleReference($page)) {
			return null;
		}

		$portraitOutput = AppApi::getAjaxOf($page);

		if (isset($portraitOutput['created'])) {
			unset($portraitOutput['created']);
		}
		if (isset($portraitOutput['modified'])) {
			unset($portraitOutput['modified']);
		}
		if (isset($portraitOutput['template'])) {
			unset($portraitOutput['template']);
		}

		if (!empty($page['main_image'])) {
			$portraitOutput['main_image'] = AppApi::getAjaxOf($page['main_image']);
		}

		if (!empty($page['first_name'])) {
			$portraitOutput['first_name'] = $page['first_name'];

			include __DIR__ . '/../utils/names_male.php';
			include __DIR__ . '/../utils/names_female.php';

			if (!empty($namesMale) || !empty($namesFemale)) {
				$firstNameParts = explode(' ', $page['first_name']);
				foreach ($firstNameParts as $fmPart) {
					if (empty($fmPart) || !is_string($fmPart)) {
						continue;
					}

					$firstNamePartsDash = explode('-', $fmPart);
					foreach ($firstNamePartsDash as $fmPartDash) {
						if (empty($fmPartDash) || !is_string($fmPartDash)) {
							continue;
						}

						if (is_array($namesMale) && in_array(strtolower($fmPartDash), $namesMale)) {
							$portraitOutput['portrait_mode'] = 'male';
							continue 2;
						} else if (is_array($namesFemale) && in_array(strtolower($fmPartDash), $namesFemale)) {
							$portraitOutput['portrait_mode'] = 'female';
							continue 2;
						}
					}
				}
			}
		}

		if (!empty($page['last_name'])) {
			$portraitOutput['last_name'] = $page['last_name'];
		}

		if (!empty($page['title_separable'])) {
			$portraitOutput['title_separable'] = $page['title_separable'];
		}

		if (!empty($page['intro'])) {
			$portraitOutput['intro'] = $page['intro'];
		}

		if (!empty($page['user_accounts'])) {
			$portraitOutput['user_ids'] = [];
			foreach ($page['user_accounts'] as $userAccount) {
				$portraitOutput['user_ids'][] = $userAccount->id;
			}
		}

		$portraitOutput['hash'] = md5(json_encode($portraitOutput));

		return $portraitOutput;
	}

	/**
	 * Display mode of a role in overviews: its own value of the field
	 * project_role_display, otherwise the one of the closest ancestor role or
	 * roles container that has one. "hidden" applies to the role itself only
	 * and is skipped on the way up. Null means automatic.
	 */
	private function getEffectiveDisplay(Page $projectRole): ?string {
		$allowed = ['group_image', 'portraits', 'by_cast', 'hidden'];
		$templates = ['project_role', 'project_roles_container'];

		for ($page = $projectRole; $page->id && in_array($page->template->name, $templates, true); $page = $page->parent) {
			if (!$page->template->hasField('project_role_display')) {
				continue;
			}

			$option = $page->get('project_role_display');
			$value = ($option && $option->id) ? (string) $option->value : '';
			if (!in_array($value, $allowed, true)) {
				continue;
			}

			if ($value === 'hidden' && $page->id !== $projectRole->id) {
				continue;
			}

			return $value;
		}

		return null;
	}

	public function getProjectRoleAjax($projectRole) {
		if (!($projectRole instanceof Page) || !$projectRole->id) {
			return null; // Skip if projectRole not found
		}

		if ($projectRole->template->name != 'project_role' && $projectRole->template->name != 'project_roles_container') {
			return null; // Skip if not a projectRole
		}

		if (!$projectRole->viewable()) {
			return null; // Skip roles that are not viewable
		}

		$output = [
			'roles' => [],
			'seasons' => [],
			'casts' => [],
			'portraits' => [],
		];

		$roleOutput = AppApi::getAjaxOf($projectRole);
		if (isset($roleOutput['created'])) {
			unset($roleOutput['created']);
		}
		if (isset($roleOutput['modified'])) {
			unset($roleOutput['modified']);
		}

		if (!empty($projectRole['headline'])) {
			$roleOutput['headline'] = $projectRole['headline'];
		}

		if (!empty($projectRole['main_image'])) {
			$roleOutput['main_image'] = AppApi::getAjaxOf($projectRole['main_image']);
		}

		if (!empty($projectRole['dont_crop_main_image'])) {
			$roleOutput['dont_crop_main_image'] = $projectRole['dont_crop_main_image'];
		}

		if (!empty($projectRole['text'])) {
			$roleOutput['description'] = $projectRole['text'];
		}

		if (!empty($projectRole['amount'])) {
			$roleOutput['amount'] = $projectRole['amount'];
		}

		$display = $this->getEffectiveDisplay($projectRole);
		if ($display !== null) {
			$roleOutput['display'] = $display;
		}

		if ($projectRole->template->hasField('participants')) {
			$roleOutput['participants'] = [];
			foreach ($projectRole->participants as $participant) {
				if (empty($projectRole->participants)) {
					continue;
				}

				// Empty cast_ids or season_ids mean "all casts" or "all seasons",
				// so an entry for hidden casts or seasons only is left out:
				if ($this->isForHiddenReferencesOnly($participant)) {
					continue;
				}

				$participantOutput = [
					'portrait_ids' => [],
				];

				foreach ($participant->portraits as $portrait) {
					if (!($portrait instanceof Page) || !$portrait->id) {
						continue; // Skip if portrait not found
					}

					if (!isset($output['portraits'][$portrait->id])) {
						$portraitOutput = $this->getProjectPortraitAjax($portrait);

						if (empty($portraitOutput)) {
							continue; // Skip if portrait not found or not visible
						}

						$output['portraits'][$portrait->id] = $portraitOutput;
					}

					$participantOutput['portrait_ids'][] = $portrait->id;
				}

				if (!empty($participant->seasons)) {
					$participantOutput['season_ids'] = [];

					foreach ($participant->seasons as $season) {
						if (!($season instanceof Page) || !$season->id) {
							continue; // Skip if season not found
						}

						if (!isset($output['seasons'][$season->id])) {
							$seasonOutput = $this->getProjectSeasonAjax($season);
							if (empty($seasonOutput)) {
								continue; // Skip if season not found or not visible
							}

							$output['seasons'][$season->id] = $seasonOutput;
						}

						$participantOutput['season_ids'][] = $season->id;
					}
				}

				if (!empty($participant->casts)) {
					$participantOutput['cast_ids'] = [];

					foreach ($participant->casts as $cast) {
						if (!($cast instanceof Page) || !$cast->id) {
							continue; // Skip if cast not found
						}

						if (!isset($output['casts'][$cast->id])) {
							$castOutput = $this->getProjectCastAjax($cast);

							if (empty($castOutput)) {
								continue; // Skip if cast not found or not visible
							}

							$output['casts'][$cast->id] = $castOutput;
						}

						$participantOutput['cast_ids'][] = $cast->id;
					}
				}

				if (!empty($participant['amount_positions_available'])) {
					$participantOutput['amount_positions_available'] = $participant['amount_positions_available'];
				}


				$roleOutput['participants'][] = $participantOutput;
			}
		}

		$childRoles = $projectRole->children('template.name=project_role');
		if (!empty($childRoles)) {
			$roleOutput['child_ids'] = [];
			foreach ($childRoles as $childRole) {
				if (!($childRole instanceof Page) || !$childRole->id) {
					continue; // Skip if cast not found
				}

				if (!$childRole->viewable()) {
					continue; // Skip roles that are not viewable
				}

				$roleOutput['child_ids'][] = $childRole->id;
			}
		}

		$roleOutput['hash'] = md5(json_encode($roleOutput));

		$output['roles'][$projectRole->id] = $roleOutput;

		return $output;
	}

	public function getProjectRoles($parentPage = false) {
		if (!($parentPage instanceof Page) || !$parentPage->id) {
			$parentPage = $this->projectPage;
		}

		if (!($parentPage instanceof Page) || !$parentPage->id) {
			throw new NotFoundException();
		}

		$output = [
			'roles' => [],
			'seasons' => [],
			'casts' => [],
			'portraits' => [],
			'child_ids' => []
		];

		$roleOutput = $this->getProjectRoleAjax($parentPage);
		if (!empty($roleOutput)) {
			if (is_array($roleOutput['roles'])) {
				foreach ($roleOutput['roles'] as $id => $role) {
					if (!empty($output['roles'][$id])) {
						continue;
					}

					$output['roles'][$id] = $role;
				}
			}

			if (is_array($roleOutput['casts'])) {
				foreach ($roleOutput['casts'] as $id => $cast) {
					if (!empty($output['casts'][$id])) {
						continue;
					}

					$output['casts'][$id] = $cast;
				}
			}

			if (is_array($roleOutput['seasons'])) {
				foreach ($roleOutput['seasons'] as $id => $season) {
					if (!empty($output['seasons'][$id])) {
						continue;
					}

					$output['seasons'][$id] = $season;
				}
			}

			if (is_array($roleOutput['portraits'])) {
				foreach ($roleOutput['portraits'] as $id => $portrait) {
					if (!empty($output['portraits'][$id])) {
						continue;
					}

					$output['portraits'][$id] = $portrait;
				}
			}
		} else {
			$childRoles = $parentPage->children('template.name=project_role');
			if (!empty($childRoles)) {
				foreach ($childRoles as $childRole) {
					if (!($childRole instanceof Page) || !$childRole->id) {
						continue; // Skip if cast not found
					}

					if (!$childRole->viewable()) {
						continue; // Skip roles that are not viewable
					}

					$output['child_ids'][] = $childRole->id;
				}
			}
		}

		foreach ($parentPage->find('template.name=project_role') as $projectRole) {
			if (!($projectRole instanceof Page) || !$projectRole->id) {
				return null; // Skip if projectRole not found
			}

			if (!$projectRole->viewable()) {
				continue; // Skip roles that are not viewable
			}

			$roleOutput = $this->getProjectRoleAjax($projectRole);

			if (empty($roleOutput)) {
				continue; // Skip if role not found
			}

			if (is_array($roleOutput['roles'])) {
				foreach ($roleOutput['roles'] as $id => $role) {
					if (!empty($output['roles'][$id])) {
						continue;
					}

					$output['roles'][$id] = $role;
				}
			}

			if (is_array($roleOutput['casts'])) {
				foreach ($roleOutput['casts'] as $id => $cast) {
					if (!empty($output['casts'][$id])) {
						continue;
					}

					$output['casts'][$id] = $cast;
				}
			}

			if (is_array($roleOutput['seasons'])) {
				foreach ($roleOutput['seasons'] as $id => $season) {
					if (!empty($output['seasons'][$id])) {
						continue;
					}

					$output['seasons'][$id] = $season;
				}
			}

			if (is_array($roleOutput['portraits'])) {
				foreach ($roleOutput['portraits'] as $id => $portrait) {
					if (!empty($output['portraits'][$id])) {
						continue;
					}

					$output['portraits'][$id] = $portrait;
				}
			}
		}

		return $output;
	}

	/**
	 * Reduces the output of getProjectRoles() to the participants of one
	 * performance. A participant entry stays if it names no casts or one of
	 * $castIds, and no seasons or one of $seasonIds. An empty $castIds or
	 * $seasonIds does not filter on that criterion. Roles stay in the tree
	 * even without entries; portraits and seasons are reduced to the ones
	 * still referenced, casts to the ones in $castIds.
	 * Entries for hidden casts or seasons only are already left out by
	 * getProjectRoleAjax().
	 * @param array $output result of getProjectRoles()
	 * @param int[] $castIds
	 * @param int[] $seasonIds
	 * @return array
	 */
	public function filterProjectRoles($output, $castIds = [], $seasonIds = []) {
		$castIds = array_map('intval', is_array($castIds) ? $castIds : []);
		$seasonIds = array_map('intval', is_array($seasonIds) ? $seasonIds : []);

		$matches = function ($participant, $key, $allowedIds) {
			if (empty($allowedIds) || empty($participant[$key])) {
				return true;
			}

			return !empty(array_intersect(array_map('intval', $participant[$key]), $allowedIds));
		};

		$usedPortraitIds = [];
		$usedSeasonIds = [];
		$usedCastIds = [];

		foreach ($output['roles'] as $roleId => $role) {
			if (!isset($role['participants']) || !is_array($role['participants'])) {
				continue;
			}

			$participants = [];
			foreach ($role['participants'] as $participant) {
				if (!$matches($participant, 'cast_ids', $castIds) || !$matches($participant, 'season_ids', $seasonIds)) {
					continue;
				}

				$participants[] = $participant;
				$usedPortraitIds = array_merge($usedPortraitIds, $participant['portrait_ids'] ?? []);
				$usedSeasonIds = array_merge($usedSeasonIds, $participant['season_ids'] ?? []);
				$usedCastIds = array_merge($usedCastIds, $participant['cast_ids'] ?? []);
			}

			if ($participants === $role['participants']) {
				continue;
			}

			$role['participants'] = $participants;
			unset($role['hash']);
			$role['hash'] = md5(json_encode($role));
			$output['roles'][$roleId] = $role;
		}

		$keepKeys = function ($map, $ids) {
			if (!is_array($map)) {
				return [];
			}

			return array_intersect_key($map, array_flip(array_map('intval', $ids)));
		};

		$output['portraits'] = $keepKeys($output['portraits'] ?? [], $usedPortraitIds);
		$output['seasons'] = $keepKeys($output['seasons'] ?? [], $usedSeasonIds);
		$output['casts'] = $keepKeys($output['casts'] ?? [], empty($castIds) ? $usedCastIds : $castIds);

		return $output;
	}

	public function getProjectPortraits($ids = []) {
		$output = [
			'portraits' => [],
			'ids' => $ids
		];

		foreach ($ids as $id) {
			$portrait = wire('pages')->findOne('id=' . $id, ['template.name=portrait']);
			$portraitOutput = $this->getProjectPortraitAjax($portrait);

			if (empty($portraitOutput)) {
				continue; // Skip if portrait not found
			}

			$output['portraits'][$portrait->id] = $portraitOutput;
		}

		$output['hash'] = md5(json_encode($output));

		return $output;
	}

	/**
	 * Returns the available casts
	 * @return PageArray
	 */
	public function getCasts() {
		$container = $this->projectPage->find('template.name=casts_container, include=hidden');
		$pages     = new PageArray();
		if ($container instanceof PageArray && count($container) > 0) {
			foreach ($container as $page) {
				$pages->add($page->children('template.name=cast'));
			}
		}
		return $pages;
	}

	/**
	 * Returns the number of contributors for a role side
	 * @param  Page $projectRolePage
	 * @return
	 */
	public function getParticipantsNumber($projectRolePage = false) {
		if (!($projectRolePage instanceof Page) || !$projectRolePage->id) {
			$projectRolePage = wire('pages')->get('/');
		}

		// Of all roles for which no fixed number has been specified, the corresponding portraits are counted:
		$subrolesWithoutCount = $projectRolePage->find('template.name=project_role, amount=""');
		$amount               = wire('pages')->find('template.name=portrait, project_roles.project_role.parent=' . $subrolesWithoutCount->implode('|', 'id'))->count;

		foreach ($projectRolePage->find('template.name=project_role, amount>0') as $subrolesWithCount) {
			$amount += $subrolesWithCount->amount;
		}

		return $amount;
	}
}
