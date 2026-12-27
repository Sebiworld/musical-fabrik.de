<?php

declare(strict_types=1);
namespace Tests\Support;

use ProcessWire\Comment;
use ProcessWire\Field;
use ProcessWire\HookEvent;
use ProcessWire\Page;
use ProcessWire\User;

use function ProcessWire\wire;

/**
 * Looks up the seed pages of the test database by path. IDs change every time
 * the test database is prepared, so tests must never hard-code them.
 */
final class Fixtures {
	public const CONTENT_PATH = '/test-fixture-content/';
	public const UNPUBLISHED_PATH = '/test-fixture-unpublished/';
	public const PROJECT_PATH = '/projekte/test-fixture-project/';
	public const ROLE_1_PATH = '/projekte/test-fixture-project/rollen/test-fixture-role-1/';
	public const ROLE_2_PATH = '/projekte/test-fixture-project/rollen/test-fixture-role-2/';
	public const ROLE_3_PATH = '/projekte/test-fixture-project/rollen/test-fixture-role-3/';
	public const PORTRAIT_1_PATH = '/projekte/test-fixture-project/mitwirkenden_portraits/test-fixture-portrait-1/';
	public const PORTRAIT_2_PATH = '/projekte/test-fixture-project/mitwirkenden_portraits/test-fixture-portrait-2/';

	/**
	 * Finds a seed page, including unpublished ones. Fails loudly when the
	 * seed is missing, so that a wrongly prepared database is not mistaken
	 * for a passing test.
	 */
	public static function page(string $path): Page {
		$page = wire('pages')->get('path=' . $path . ', include=all');
		if (!$page->id) {
			throw new \RuntimeException('Seed page not found: ' . $path . '. Is the test database prepared?');
		}

		return $page;
	}

	public const PERFORMANCE_PROJECT_NAME = 'test-fixture-performance-project';
	public const PERFORMANCE_LOCATION_NAME = 'test-fixture-performance-location';

	/**
	 * Creates a project with casts, seasons, portraits, roles and one event
	 * with several performances (time_period pages). Returns the created
	 * pages by key. Remove them again with deletePerformanceTree().
	 *
	 * Performances:
	 * - period_cast_a: released for guests, plays cast A, has a location and its own values
	 * - period_no_casts: released for guests, no casts, no location, no own values
	 * - period_not_for_guests: not released for guests
	 * - period_unpublished: released for guests, but unpublished
	 * - period_not_released: released for guests, but with a release time in the future
	 * - period_for_trash: released for guests, for tests that move it to the trash
	 *
	 * Admission minutes: the project has 90 (foyer) and 15 (hall), the event
	 * 45 (foyer) and no hall value, period_cast_a 20 (foyer) and 10 (hall).
	 *
	 * Roles:
	 * - role_mixed: entries for cast A, cast B and one without cast
	 * - role_cast_b: one entry for cast B only
	 * - role_other_season: one entry for a season the event is not part of
	 *
	 * @return array<string, Page>
	 */
	public static function createPerformanceTree(): array {
		self::deletePerformanceTree();

		$pages = wire('pages');
		$p = [];

		$p['project'] = self::newPage('project', $pages->get('template=projects_container'), self::PERFORMANCE_PROJECT_NAME, 'Test Fixture Performance Project', [
			'admission_minutes' => 90,
			'hall_admission_minutes' => 15,
		]);

		$casts = self::container('casts_container', $p['project'], 'besetzungen', 'Besetzungen');
		$p['cast_a'] = self::newPage('cast', $casts, 'test-fixture-cast-a', 'Test Cast A');
		$p['cast_b'] = self::newPage('cast', $casts, 'test-fixture-cast-b', 'Test Cast B');

		$seasons = self::container('seasons_container', $p['project'], 'staffeln', 'Staffeln');
		$p['season_1'] = self::newPage('season', $seasons, 'test-fixture-season-1', 'Test Season 1');
		$p['season_2'] = self::newPage('season', $seasons, 'test-fixture-season-2', 'Test Season 2');

		$portraits = self::container('portraits_container', $p['project'], 'portraits', 'Portraits');
		$p['portrait_a'] = self::newPage('portrait', $portraits, 'test-fixture-portrait-a', 'Test Portrait A');
		$p['portrait_b'] = self::newPage('portrait', $portraits, 'test-fixture-portrait-b', 'Test Portrait B');
		$p['portrait_c'] = self::newPage('portrait', $portraits, 'test-fixture-portrait-c', 'Test Portrait C');
		$p['portrait_d'] = self::newPage('portrait', $portraits, 'test-fixture-portrait-d', 'Test Portrait D');

		$roles = self::container('project_roles_container', $p['project'], 'rollen', 'Rollen');
		$p['roles_container'] = $roles;
		$p['role_mixed'] = self::newPage('project_role', $roles, 'test-fixture-role-mixed', 'Test Role Mixed');
		self::addParticipant($p['role_mixed'], 'cast', ['casts' => $p['cast_a'], 'portraits' => $p['portrait_a']]);
		self::addParticipant($p['role_mixed'], 'cast', ['casts' => $p['cast_b'], 'portraits' => $p['portrait_b']]);
		self::addParticipant($p['role_mixed'], 'portraits', ['portraits' => $p['portrait_c']]);
		$p['role_cast_b'] = self::newPage('project_role', $roles, 'test-fixture-role-cast-b', 'Test Role Cast B');
		self::addParticipant($p['role_cast_b'], 'cast', ['casts' => $p['cast_b'], 'portraits' => $p['portrait_b']]);
		$p['role_other_season'] = self::newPage('project_role', $roles, 'test-fixture-role-other-season', 'Test Role Other Season');
		self::addParticipant($p['role_other_season'], 'season', ['seasons' => $p['season_2'], 'portraits' => $p['portrait_d']]);

		$p['location'] = self::newPage('location', $pages->get('template=locations_container'), self::PERFORMANCE_LOCATION_NAME, 'Test Location', [
			'address' => '<p>Test Street 1</p>',
			'directions' => '<p>Test directions</p>',
		]);

		$events = self::container('events_container', $p['project'], 'termine', 'Termine');
		$p['event'] = self::newPage('event', $events, 'test-fixture-event', 'Test Event', [
			'seasons' => $p['season_1'],
			'admission_minutes' => 45,
			'visitor_info' => '<p>Event visitor info</p>',
			'datetime_from' => 1893484800,
			'datetime_until' => 1893495600,
		]);

		$category = $pages->get('template.name=event_category, name=auffuehrung, include=all');

		$p['period_cast_a'] = self::newPage('time_period', $p['event'], 'test-fixture-period-cast-a', 'Test Period Cast A', [
			'datetime_from' => 1893484800,
			'datetime_until' => 1893495600,
			'accessable_for_guests' => 1,
			'casts' => $p['cast_a'],
			'location' => $p['location'],
			'event_categories' => $category,
			'link' => 'https://tickets.example.org/test',
			'description_text' => '<p>Period description</p>',
			'admission_minutes' => 20,
			'hall_admission_minutes' => 10,
			'visitor_info' => '<p>Period visitor info</p>',
		]);
		$p['period_no_casts'] = self::newPage('time_period', $p['event'], 'test-fixture-period-no-casts', 'Test Period No Casts', [
			'datetime_from' => 1893488400,
			'accessable_for_guests' => 1,
		]);
		$p['period_not_for_guests'] = self::newPage('time_period', $p['event'], 'test-fixture-period-not-for-guests', 'Test Period Not For Guests', [
			'datetime_from' => 1893492000,
			'accessable_for_guests' => 0,
		]);
		$p['period_unpublished'] = self::newPage('time_period', $p['event'], 'test-fixture-period-unpublished', 'Test Period Unpublished', [
			'datetime_from' => 1893495600,
			'accessable_for_guests' => 1,
		], true);

		$p['period_not_released'] = self::newPage('time_period', $p['event'], 'test-fixture-period-not-released', 'Test Period Not Released', [
			'datetime_from' => 1893499200,
			'accessable_for_guests' => 1,
			'releasetime_start_activate' => 1,
			'releasetime_start' => 4102444800,
		]);
		$p['period_for_trash'] = self::newPage('time_period', $p['event'], 'test-fixture-period-for-trash', 'Test Period For Trash', [
			'datetime_from' => 1893502800,
			'accessable_for_guests' => 1,
		]);

		$p['event']->of(false);
		foreach (['period_cast_a', 'period_no_casts', 'period_not_for_guests', 'period_unpublished', 'period_not_released', 'period_for_trash'] as $key) {
			$p['event']->time_periods->add($p[$key]);
		}
		$pages->save($p['event'], ['quiet' => true]);

		return $p;
	}

	/**
	 * Removes the pages of createPerformanceTree(), also leftovers of an
	 * aborted earlier run.
	 */
	public static function deletePerformanceTree(): void {
		$pages = wire('pages');
		foreach ([
			'template=project, name=' . self::PERFORMANCE_PROJECT_NAME . ', include=all',
			'template=location, name=' . self::PERFORMANCE_LOCATION_NAME . ', include=all',
			// Saving a project creates a tag page with the project's name.
			'template=tag, name=' . self::PERFORMANCE_PROJECT_NAME . ', include=all',
		] as $selector) {
			foreach ($pages->find($selector) as $page) {
				$pages->delete($page, true);
			}
		}
	}

	public const ROLE_NESTED_PROJECT_NAME = 'test-fixture-role-nested-project';
	public const ROLE_INHERIT_PROJECT_NAME = 'test-fixture-role-inherit-project';
	public const ROLE_DISPLAY_FIELD = 'project_role_display';

	/**
	 * Makes sure the field project_role_display exists in the test database
	 * (select with the options group_image, portraits, by_cast, hidden, on
	 * project_role and project_roles_container, right after
	 * project_role_view_options). Does nothing when it exists already and
	 * refuses to touch any database other than mf_test.
	 */
	public static function ensureRoleDisplayField(): void {
		$database = wire('database')->query('SELECT DATABASE()')->fetchColumn();
		if ($database !== 'mf_test') {
			throw new \RuntimeException('Refusing to create a field outside of mf_test.');
		}

		$fields = wire('fields');
		$field = $fields->get(self::ROLE_DISPLAY_FIELD);
		if (!$field) {
			$field = new Field();
			$field->type = wire('modules')->get('FieldtypeOptions');
			$field->name = self::ROLE_DISPLAY_FIELD;
			$field->label = 'Display in overviews';
			$field->inputfieldClass = 'InputfieldSelect';
			$field->required = 0;
			$fields->save($field);
		}

		$optionValues = [];
		foreach ($field->type->manager->getOptions($field) as $option) {
			$optionValues[(int) $option->id] = $option->value;
		}
		if ($optionValues !== [1 => 'group_image', 2 => 'portraits', 3 => 'by_cast', 4 => 'hidden']) {
			$field->type->manager->setOptionsString($field, "1=group_image|Gruppenbild statt Einzelporträts\n2=portraits|Einzelporträts ohne Besetzungen\n3=by_cast|Nur nach Besetzung gruppiert\n4=hidden|In der Übersicht ausblenden", false);
			$fields->save($field);
		}

		foreach (['project_role', 'project_roles_container'] as $templateName) {
			$fieldgroup = wire('templates')->get($templateName)->fieldgroup;
			if ($fieldgroup->hasField($field)) {
				continue;
			}
			$after = $fieldgroup->getField('project_role_view_options', true);
			$fieldgroup->add($field);
			$fieldgroup->save();
			if (!$after) {
				continue;
			}

			// Fieldgroup::insertAfter() does not keep the field, so the position is set in the table.
			$database = wire('database');
			$sort = $database->prepare('SELECT sort FROM fieldgroups_fields WHERE fieldgroups_id = :group AND fields_id = :field');
			$sort->execute([':group' => $fieldgroup->id, ':field' => $after->id]);
			$position = (int) $sort->fetchColumn() + 1;
			$database->prepare('UPDATE fieldgroups_fields SET sort = sort + 1 WHERE fieldgroups_id = :group AND sort >= :position AND fields_id != :field')
				->execute([':group' => $fieldgroup->id, ':position' => $position, ':field' => $field->id]);
			$database->prepare('UPDATE fieldgroups_fields SET sort = :position WHERE fieldgroups_id = :group AND fields_id = :field')
				->execute([':group' => $fieldgroup->id, ':position' => $position, ':field' => $field->id]);
		}
	}

	/**
	 * Creates a project with a nested role tree for the effective `display`
	 * value of roles. Returns the created pages by key. Remove them again
	 * with deleteRoleNestedTree().
	 *
	 * Casts: cast_a, cast_hidden (unpublished), cast_b, in this order.
	 *
	 * Roles (display value in brackets, "-" = none):
	 * - role_a [-] (carries the legacy view option by_cast): entries for cast A
	 *   and cast B > role_a1 [-]
	 * - role_b [group_image] > role_b1 [-] (entry with a portrait) > role_b1a [-]
	 * - role_c [-] > role_c1 [hidden] > role_c1a [-]
	 * - role_d [portraits] > role_d1 [-] (entry for cast A)
	 * - role_e [by_cast] > role_e1 [hidden] > role_e1a [-]
	 *
	 * A second project (keys inherit_*) has a roles container with its own
	 * value: inherit_container [portraits] > inherit_role [-] >
	 * inherit_role_child [-].
	 *
	 * @return array<string, Page>
	 */
	public static function createRoleNestedTree(): array {
		self::deleteRoleNestedTree();
		self::ensureRoleDisplayField();

		$pages = wire('pages');
		$p = [];

		$p['project'] = self::newPage('project', $pages->get('template=projects_container'), self::ROLE_NESTED_PROJECT_NAME, 'Test Fixture Role Nested Project');
		$casts = self::container('casts_container', $p['project'], 'besetzungen', 'Besetzungen');
		$p['cast_a'] = self::newPage('cast', $casts, 'test-fixture-cast-a', 'Test Cast A');
		$p['cast_hidden'] = self::newPage('cast', $casts, 'test-fixture-cast-hidden', 'Test Cast Hidden', [], true);
		$p['cast_b'] = self::newPage('cast', $casts, 'test-fixture-cast-b', 'Test Cast B');
		$portraits = self::container('portraits_container', $p['project'], 'portraits', 'Portraits');
		$p['portrait_a'] = self::newPage('portrait', $portraits, 'test-fixture-portrait-a', 'Test Portrait A');
		$p['portrait_b'] = self::newPage('portrait', $portraits, 'test-fixture-portrait-b', 'Test Portrait B');

		$p['container'] = self::container('project_roles_container', $p['project'], 'rollen', 'Rollen');

		$p['role_a'] = self::newPage('project_role', $p['container'], 'test-fixture-role-a', 'Test Role A', ['project_role_view_options' => $pages->get('template=role_view_option, name=by_cast')]);
		$p['role_a1'] = self::newPage('project_role', $p['role_a'], 'test-fixture-role-a1', 'Test Role A1');
		self::addParticipant($p['role_a'], 'cast', ['casts' => $p['cast_a'], 'portraits' => $p['portrait_a']]);
		self::addParticipant($p['role_a'], 'cast', ['casts' => $p['cast_b'], 'portraits' => $p['portrait_b']]);

		$p['role_b'] = self::newPage('project_role', $p['container'], 'test-fixture-role-b', 'Test Role B', [self::ROLE_DISPLAY_FIELD => 1]);
		$p['role_b1'] = self::newPage('project_role', $p['role_b'], 'test-fixture-role-b1', 'Test Role B1');
		self::addParticipant($p['role_b1'], 'portraits', ['portraits' => $p['portrait_a']]);
		$p['role_b1a'] = self::newPage('project_role', $p['role_b1'], 'test-fixture-role-b1a', 'Test Role B1a');

		$p['role_c'] = self::newPage('project_role', $p['container'], 'test-fixture-role-c', 'Test Role C');
		$p['role_c1'] = self::newPage('project_role', $p['role_c'], 'test-fixture-role-c1', 'Test Role C1', [self::ROLE_DISPLAY_FIELD => 4]);
		$p['role_c1a'] = self::newPage('project_role', $p['role_c1'], 'test-fixture-role-c1a', 'Test Role C1a');

		$p['role_d'] = self::newPage('project_role', $p['container'], 'test-fixture-role-d', 'Test Role D', [self::ROLE_DISPLAY_FIELD => 2]);
		$p['role_d1'] = self::newPage('project_role', $p['role_d'], 'test-fixture-role-d1', 'Test Role D1');
		self::addParticipant($p['role_d1'], 'cast', ['casts' => $p['cast_a'], 'portraits' => $p['portrait_a']]);

		$p['role_e'] = self::newPage('project_role', $p['container'], 'test-fixture-role-e', 'Test Role E', [self::ROLE_DISPLAY_FIELD => 3]);
		$p['role_e1'] = self::newPage('project_role', $p['role_e'], 'test-fixture-role-e1', 'Test Role E1', [self::ROLE_DISPLAY_FIELD => 4]);
		$p['role_e1a'] = self::newPage('project_role', $p['role_e1'], 'test-fixture-role-e1a', 'Test Role E1a');

		$p['inherit_project'] = self::newPage('project', $pages->get('template=projects_container'), self::ROLE_INHERIT_PROJECT_NAME, 'Test Fixture Role Inherit Project');
		$p['inherit_container'] = self::container('project_roles_container', $p['inherit_project'], 'rollen', 'Rollen');
		$p['inherit_container']->of(false);
		$p['inherit_container']->set(self::ROLE_DISPLAY_FIELD, 2);
		$pages->save($p['inherit_container'], ['quiet' => true]);
		$p['inherit_role'] = self::newPage('project_role', $p['inherit_container'], 'test-fixture-role-inherit', 'Test Role Inherit');
		$p['inherit_role_child'] = self::newPage('project_role', $p['inherit_role'], 'test-fixture-role-inherit-child', 'Test Role Inherit Child');

		return $p;
	}

	/**
	 * Removes the pages of createRoleNestedTree(), also leftovers of an
	 * aborted earlier run.
	 */
	public static function deleteRoleNestedTree(): void {
		$pages = wire('pages');
		$names = self::ROLE_NESTED_PROJECT_NAME . '|' . self::ROLE_INHERIT_PROJECT_NAME;
		foreach ([
			'template=project, name=' . $names . ', include=all',
			// Saving a project creates a tag page with the project's name.
			'template=tag, name=' . $names . ', include=all',
		] as $selector) {
			foreach ($pages->find($selector) as $page) {
				$pages->delete($page, true);
			}
		}
	}

	public const NEXT_PROJECT_NAME = 'test-fixture-next-project';
	public const NEXT_OTHER_PROJECT_NAME = 'test-fixture-next-other-project';

	/**
	 * Creates two projects with performances for `performances/next`, with
	 * times relative to $base. Returns the created pages by key. Remove them
	 * again with deleteNextPerformanceTree().
	 *
	 * Project "next" (15 hall admission minutes, event with 45 foyer
	 * admission minutes, see resetNextAdmissionMinutes()):
	 * - next_main: visible, starts at $base + 2 h; tests move it
	 * - next_later: visible, starts at $base + 2 days
	 * - next_not_for_guests, next_unpublished, next_not_released,
	 *   next_other_category: hidden or no performance, all start at $base + 30 min
	 *   (inside the admission time of the event)
	 *
	 * Project "next other":
	 * - other_soon: visible, starts at $base + 1 h
	 *
	 * @return array<string, Page>
	 */
	public static function createNextPerformanceTree(int $base): array {
		self::deleteNextPerformanceTree();

		$pages = wire('pages');
		$p = [];
		$performance = $pages->get('template.name=event_category, name=auffuehrung, include=all');
		$otherCategory = $pages->get('template.name=event_category, name=generalprobe, include=all');
		if (!$performance->id || !$otherCategory->id) {
			throw new \RuntimeException('Event categories "auffuehrung" and "generalprobe" are required.');
		}

		$p['project'] = self::newPage('project', $pages->get('template=projects_container'), self::NEXT_PROJECT_NAME, 'Test Fixture Next Project', [
			'hall_admission_minutes' => 15,
		]);
		$events = self::container('events_container', $p['project'], 'termine', 'Termine');
		$p['event'] = self::newPage('event', $events, 'test-fixture-next-event', 'Test Next Event', [
			'admission_minutes' => 45,
			'datetime_from' => $base,
		]);

		$periods = [
			'next_main' => ['datetime_from' => $base + 7200, 'datetime_until' => $base + 14400],
			'next_later' => ['datetime_from' => $base + 172800],
			'next_not_for_guests' => ['datetime_from' => $base + 1800, 'accessable_for_guests' => 0],
			'next_unpublished' => ['datetime_from' => $base + 1800],
			'next_not_released' => ['datetime_from' => $base + 1800, 'releasetime_start_activate' => 1, 'releasetime_start' => 4102444800],
			'next_other_category' => ['datetime_from' => $base + 1800, 'event_categories' => $otherCategory],
		];
		foreach ($periods as $key => $values) {
			$p[$key] = self::newPage('time_period', $p['event'], 'test-fixture-' . str_replace('_', '-', $key), 'Test ' . $key, array_merge([
				'accessable_for_guests' => 1,
				'event_categories' => $performance,
			], $values), $key === 'next_unpublished');
		}

		$p['event']->of(false);
		foreach (array_keys($periods) as $key) {
			$p['event']->time_periods->add($p[$key]);
		}
		$pages->save($p['event'], ['quiet' => true]);

		$p['other_project'] = self::newPage('project', $pages->get('template=projects_container'), self::NEXT_OTHER_PROJECT_NAME, 'Test Fixture Next Other Project');
		$otherEvents = self::container('events_container', $p['other_project'], 'termine', 'Termine');
		$p['other_event'] = self::newPage('event', $otherEvents, 'test-fixture-next-other-event', 'Test Next Other Event', [
			'datetime_from' => $base + 3600,
		]);
		$p['other_soon'] = self::newPage('time_period', $p['other_event'], 'test-fixture-other-soon', 'Test other_soon', [
			'datetime_from' => $base + 3600,
			'accessable_for_guests' => 1,
			'event_categories' => $performance,
		]);
		$p['other_event']->of(false);
		$p['other_event']->time_periods->add($p['other_soon']);
		$pages->save($p['other_event'], ['quiet' => true]);

		return $p;
	}

	/**
	 * Sets the times of a performance. A $until of null clears the end.
	 */
	public static function setPerformanceTimes(Page $period, int $from, ?int $until): void {
		$period->of(false);
		$period->set('datetime_from', $from);
		$period->set('datetime_until', $until ?? '');
		wire('pages')->save($period, ['quiet' => true]);
	}

	/**
	 * Sets an integer field of a page. A $value of null clears it.
	 */
	public static function setInteger(Page $page, string $field, ?int $value): void {
		$page->of(false);
		$page->set($field, $value ?? '');
		wire('pages')->save($page, ['quiet' => true]);
	}

	/**
	 * Restores the admission minutes of createNextPerformanceTree(): 15 hall
	 * minutes on the project, 45 foyer minutes on the event, no values on the
	 * performances next_main and next_later.
	 *
	 * @param array<string, Page> $p
	 */
	public static function resetNextAdmissionMinutes(array $p): void {
		$values = [
			'project' => ['admission_minutes' => null, 'hall_admission_minutes' => 15],
			'event' => ['admission_minutes' => 45, 'hall_admission_minutes' => null],
			'next_main' => ['admission_minutes' => null, 'hall_admission_minutes' => null],
			'next_later' => ['admission_minutes' => null, 'hall_admission_minutes' => null],
		];
		foreach ($values as $key => $fields) {
			foreach ($fields as $field => $value) {
				self::setInteger($p[$key], $field, $value);
			}
		}
	}

	/**
	 * Removes the pages of createNextPerformanceTree(), also leftovers of an
	 * aborted earlier run.
	 */
	public static function deleteNextPerformanceTree(): void {
		$pages = wire('pages');
		foreach ([self::NEXT_PROJECT_NAME, self::NEXT_OTHER_PROJECT_NAME] as $name) {
			// Saving a project creates a tag page with the project's name.
			foreach ($pages->find('template=project|tag, name=' . $name . ', include=all') as $page) {
				$pages->delete($page, true);
			}
		}
	}

	public const CATEGORY_PROJECT_NAME = 'test-fixture-category-project';
	public const CATEGORY_NAME_PREFIX = 'test-fixture-category-';

	/**
	 * Creates a project with an events container for the event categories of
	 * the event list. Returns the created pages by key. Remove them again with
	 * deleteCategoryTree().
	 *
	 * Own event categories, each used by exactly one time period:
	 * - category_guest: on a period released for guests (event "event")
	 * - category_members: on a period not released for guests (event "event"),
	 *   and on a period released for guests below an unpublished event
	 * - category_not_released: on a period released for guests, but with a
	 *   release time in the future (event "event")
	 * - category_hidden: on a hidden period released for guests (event "event")
	 * - category_not_listed: on a period released for guests below the event,
	 *   but not in its field time_periods (event "event")
	 *
	 * @return array<string, Page>
	 */
	public static function createCategoryTree(): array {
		self::deleteCategoryTree();

		$pages = wire('pages');
		$p = [];

		$categories = $pages->get('template=event_categories_container, include=all');
		foreach (['guest', 'members', 'not_released', 'hidden', 'not_listed'] as $key) {
			$p['category_' . $key] = self::newPage('event_category', $categories, self::CATEGORY_NAME_PREFIX . str_replace('_', '-', $key), 'Test Category ' . $key);
		}

		$p['project'] = self::newPage('project', $pages->get('template=projects_container'), self::CATEGORY_PROJECT_NAME, 'Test Fixture Category Project');
		$p['events'] = self::container('events_container', $p['project'], 'termine', 'Termine');

		$p['event'] = self::newPage('event', $p['events'], 'test-fixture-category-event', 'Test Category Event', [
			'datetime_from' => 1893484800,
		]);
		$periods = [
			'period_guest' => ['accessable_for_guests' => 1, 'event_categories' => $p['category_guest']],
			'period_members' => ['accessable_for_guests' => 0, 'event_categories' => $p['category_members']],
			'period_not_released' => [
				'accessable_for_guests' => 1,
				'event_categories' => $p['category_not_released'],
				'releasetime_start_activate' => 1,
				'releasetime_start' => 4102444800,
			],
			'period_hidden' => ['accessable_for_guests' => 1, 'event_categories' => $p['category_hidden']],
		];
		$p['event']->of(false);
		foreach ($periods as $key => $values) {
			$p[$key] = self::newPage('time_period', $p['event'], 'test-fixture-category-' . str_replace('_', '-', $key), 'Test ' . $key, array_merge([
				'datetime_from' => 1893484800,
			], $values));
			$p['event']->time_periods->add($p[$key]);
		}
		$pages->save($p['event'], ['quiet' => true]);

		$p['period_hidden']->of(false);
		$p['period_hidden']->addStatus(Page::statusHidden);
		$pages->save($p['period_hidden'], ['quiet' => true]);

		$p['period_not_listed'] = self::newPage('time_period', $p['event'], 'test-fixture-category-period-not-listed', 'Test period_not_listed', [
			'datetime_from' => 1893484800,
			'accessable_for_guests' => 1,
			'event_categories' => $p['category_not_listed'],
		]);

		$p['event_unpublished'] = self::newPage('event', $p['events'], 'test-fixture-category-event-unpublished', 'Test Category Event Unpublished', [
			'datetime_from' => 1893484800,
		], true);
		$p['period_unpublished_event'] = self::newPage('time_period', $p['event_unpublished'], 'test-fixture-category-period-unpublished-event', 'Test period_unpublished_event', [
			'datetime_from' => 1893484800,
			'accessable_for_guests' => 1,
			'event_categories' => $p['category_members'],
		]);
		$p['event_unpublished']->of(false);
		$p['event_unpublished']->time_periods->add($p['period_unpublished_event']);
		$pages->save($p['event_unpublished'], ['quiet' => true]);

		return $p;
	}

	/**
	 * Removes the pages of createCategoryTree(), also leftovers of an aborted
	 * earlier run.
	 */
	public static function deleteCategoryTree(): void {
		$pages = wire('pages');
		foreach ([
			// Saving a project creates a tag page with the project's name.
			'template=project|tag, name=' . self::CATEGORY_PROJECT_NAME . ', include=all',
			'template=event_category, name^=' . self::CATEGORY_NAME_PREFIX . ', include=all',
		] as $selector) {
			foreach ($pages->find($selector) as $page) {
				$pages->delete($page, true);
			}
		}
	}

	public const FILE_PAGE_NAME = 'test-fixture-file-page';
	public const FILE_UNPUBLISHED_PAGE_NAME = 'test-fixture-file-unpublished';
	public const FILE_NOT_RELEASED_PAGE_NAME = 'test-fixture-file-not-released';
	public const FILE_BELOW_UNPUBLISHED_PAGE_NAME = 'test-fixture-file-below-unpublished';
	public const SMALL_IMAGE = 'test-fixture-small.jpg';
	public const LARGE_IMAGE = 'test-fixture-large.jpg';
	public const SMALL_IMAGE_SIZE = [600, 400];
	public const LARGE_IMAGE_SIZE = [5000, 200];

	/**
	 * Creates two pages with generated JPEG images for the file endpoint:
	 * - page: published, SMALL_IMAGE in main_image, LARGE_IMAGE in card_image
	 * - unpublished: unpublished, SMALL_IMAGE in main_image
	 * - not_released: published, release time in the future, SMALL_IMAGE in main_image
	 * - below_unpublished: published, below the page "unpublished", SMALL_IMAGE in main_image
	 * Remove them again with deleteFileTree().
	 *
	 * The test database shares site/assets/files with the development
	 * database. If the files directory of a new page already holds files, the
	 * page is renamed and left in place (deleting it would also delete that
	 * directory) and the run stops.
	 *
	 * @return array<string, Page>
	 */
	public static function createFileTree(): array {
		self::deleteFileTree();

		$root = wire('pages')->get('/');
		$tmp = sys_get_temp_dir() . '/mf-test-images-' . getmypid();
		if (!is_dir($tmp) && !mkdir($tmp, 0777, true)) {
			throw new \RuntimeException('Could not create ' . $tmp . '.');
		}
		$small = self::writeJpeg($tmp . '/' . self::SMALL_IMAGE, ...self::SMALL_IMAGE_SIZE);
		$large = self::writeJpeg($tmp . '/' . self::LARGE_IMAGE, ...self::LARGE_IMAGE_SIZE);

		$p = [];
		$p['page'] = self::newPage('default_page', $root, self::FILE_PAGE_NAME, 'Test Fixture File Page');
		$p['unpublished'] = self::newPage('default_page', $root, self::FILE_UNPUBLISHED_PAGE_NAME, 'Test Fixture File Unpublished', [], true);
		$p['not_released'] = self::newPage('default_page', $root, self::FILE_NOT_RELEASED_PAGE_NAME, 'Test Fixture File Not Released', [
			'releasetime_start_activate' => 1,
			'releasetime_start' => 4102444800,
		]);
		$p['below_unpublished'] = self::newPage('default_page', $p['unpublished'], self::FILE_BELOW_UNPUBLISHED_PAGE_NAME, 'Test Fixture File Below Unpublished');

		foreach ($p as $page) {
			self::assertFilesDirectoryIsFree($page);
		}

		self::addImage($p['page'], 'main_image', $small);
		self::addImage($p['page'], 'card_image', $large);
		self::addImage($p['unpublished'], 'main_image', $small);
		self::addImage($p['not_released'], 'main_image', $small);
		self::addImage($p['below_unpublished'], 'main_image', $small);

		unlink($small);
		unlink($large);
		rmdir($tmp);

		return $p;
	}

	/**
	 * Removes the pages of createFileTree(), also leftovers of an aborted
	 * earlier run. The page below "unpublished" goes together with it.
	 */
	public static function deleteFileTree(): void {
		$pages = wire('pages');
		foreach ([self::FILE_PAGE_NAME, self::FILE_UNPUBLISHED_PAGE_NAME, self::FILE_NOT_RELEASED_PAGE_NAME] as $name) {
			foreach ($pages->find('parent=1, name=' . $name . ', include=all') as $page) {
				$pages->delete($page, true);
			}
		}
	}

	public const IMAGE_SIZES_PAGE_NAME = 'test-fixture-image-sizes';
	public const IMAGE_SIZES_IMAGE = 'test-fixture-sizes.jpg';
	public const IMAGE_SIZES_IMAGE_SIZE = [4000, 400];
	public const IMAGE_SIZES_SVG = 'test-fixture-sizes.svg';
	public const IMAGE_SIZES_FILES = ['test-fixture-sizes.pdf', 'test-fixture-sizes.mp3'];

	/**
	 * Creates a published page for the image sizes of the file endpoint: a
	 * JPEG above the largest size (main_image), an SVG (card_image), a PDF
	 * and an audio file (files). Remove it again with deleteImageSizesPage().
	 */
	public static function createImageSizesPage(): Page {
		self::deleteImageSizesPage();
		$page = self::newPage('default_page', wire('pages')->get('/'), self::IMAGE_SIZES_PAGE_NAME, 'Test Fixture Image Sizes');
		self::addGeneratedImage($page, 'main_image', self::IMAGE_SIZES_IMAGE, ...self::IMAGE_SIZES_IMAGE_SIZE);
		self::addGeneratedFile($page, 'card_image', self::IMAGE_SIZES_SVG, '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="20" viewBox="0 0 40 20"><rect width="40" height="20"/></svg>');
		foreach (self::IMAGE_SIZES_FILES as $basename) {
			self::addGeneratedFile($page, 'files', $basename, 'content of ' . $basename);
		}

		return $page;
	}

	public static function deleteImageSizesPage(): void {
		foreach (wire('pages')->find('parent=1, name=' . self::IMAGE_SIZES_PAGE_NAME . ', include=all') as $page) {
			wire('pages')->delete($page, true);
		}
	}

	public const PORTRAITS_CONTAINER_PATH = '/projekte/test-fixture-project/mitwirkenden_portraits/';
	public const PORTRAIT_FIXTURE_PREFIX = 'test-fixture-portrait-access-';

	/**
	 * Creates portraits in the seed project for access checks:
	 * - visible: published, no release time
	 * - unpublished: unpublished
	 * - not_released: published, release time in the future
	 * - expired: published, release end in the past
	 * Remove them again with deletePortraitTree().
	 *
	 * @return array<string, Page>
	 */
	public static function createPortraitTree(): array {
		self::deletePortraitTree();

		$container = self::page(self::PORTRAITS_CONTAINER_PATH);
		$p = [];
		$p['visible'] = self::newPage('portrait', $container, self::PORTRAIT_FIXTURE_PREFIX . 'visible', 'Test Portrait Visible');
		$p['unpublished'] = self::newPage('portrait', $container, self::PORTRAIT_FIXTURE_PREFIX . 'unpublished', 'Test Portrait Unpublished', [], true);
		$p['not_released'] = self::newPage('portrait', $container, self::PORTRAIT_FIXTURE_PREFIX . 'not-released', 'Test Portrait Not Released', [
			'releasetime_start_activate' => 1,
			'releasetime_start' => 4102444800,
		]);
		$p['expired'] = self::newPage('portrait', $container, self::PORTRAIT_FIXTURE_PREFIX . 'expired', 'Test Portrait Expired', [
			'releasetime_end_activate' => 1,
			'releasetime_end' => 946684800,
		]);

		return $p;
	}

	/**
	 * Removes the pages of createPortraitTree(), also leftovers of an aborted
	 * earlier run.
	 */
	public static function deletePortraitTree(): void {
		$pages = wire('pages');
		foreach ($pages->find('template=portrait, name^=' . self::PORTRAIT_FIXTURE_PREFIX . ', include=all') as $page) {
			$pages->delete($page, true);
		}
	}

	public const GUEST_PREFIX = 'test-fixture-sec-';

	/**
	 * Creates pages for the guest visibility of lists and cards. Remove them
	 * again with deleteGuestVisibilityTree(). Permission locks are set
	 * without any permission, so nobody but a superuser may see those pages.
	 *
	 * Project "project" with:
	 * - event: published, datetime_from 2030, title with "Qzvisible", seasons
	 *   season_visible and season_not_released, with the periods (time_period,
	 *   category auffuehrung): period_guest (released for guests, casts
	 *   cast_visible and cast_not_released, legacy field cast
	 *   cast_not_released),
	 *   period_members (not released for
	 *   guests), period_not_released (release time in the future),
	 *   period_hidden (hidden), period_permlocked (permission lock)
	 * - event_early: published, datetime_from 2029, title with "Aearly",
	 *   with one period for guests (period_early)
	 * - event_unpublished ("Qzunpublished"), event_not_released
	 *   ("Qzunreleased", release time in the future) and event_permlocked
	 *   ("Qzlocked", permission lock), each with one period for guests
	 * - portrait_visible, portrait_not_released, portrait_permlocked
	 * - cast_visible, cast_not_released, season_visible, season_not_released
	 * - role with three entries: all three portraits; cast_visible and
	 *   cast_not_released with portrait_visible; season_visible and
	 *   season_not_released with portrait_visible
	 * - cast_unpublished (unpublished)
	 * - role_hidden_only with three entries for portrait_member (published):
	 *   one only in cast_not_released, one only in season_not_released, one
	 *   only in cast_unpublished
	 *
	 * Below the home page: "locked" (password locked page), "open" (control
	 * page) and "grid_host", whose section "grid" (pages grid) references
	 * both.
	 *
	 * @return array<string, Page>
	 */
	public static function createGuestVisibilityTree(): array {
		self::deleteGuestVisibilityTree();

		$pages = wire('pages');
		$prefix = self::GUEST_PREFIX;
		$notReleased = ['releasetime_start_activate' => 1, 'releasetime_start' => 4102444800];
		$permLocked = ['pageaccess_permissions_activate' => 1];
		$p = [];

		// Saving a project creates a tag page named after its title, which
		// gives it the same name as the project here.
		$p['project'] = self::newPage('project', $pages->get('template=projects_container'), $prefix . 'project', 'Test Fixture Sec Project');

		$casts = self::container('casts_container', $p['project'], 'besetzungen', 'Besetzungen');
		$p['cast_visible'] = self::newPage('cast', $casts, $prefix . 'cast-visible', 'Test Cast Visible');
		$p['cast_not_released'] = self::newPage('cast', $casts, $prefix . 'cast-not-released', 'Test Cast Not Released', $notReleased);
		$p['cast_unpublished'] = self::newPage('cast', $casts, $prefix . 'cast-unpublished', 'Test Cast Unpublished', [], true);

		$seasons = self::container('seasons_container', $p['project'], 'staffeln', 'Staffeln');
		$p['season_visible'] = self::newPage('season', $seasons, $prefix . 'season-visible', 'Test Season Visible');
		$p['season_not_released'] = self::newPage('season', $seasons, $prefix . 'season-not-released', 'Test Season Not Released', $notReleased);

		$portraits = self::container('portraits_container', $p['project'], 'portraits', 'Portraits');
		$p['portrait_visible'] = self::newPage('portrait', $portraits, $prefix . 'portrait-visible', 'Test Portrait Visible');
		$p['portrait_not_released'] = self::newPage('portrait', $portraits, $prefix . 'portrait-not-released', 'Test Portrait Not Released', $notReleased);
		$p['portrait_permlocked'] = self::newPage('portrait', $portraits, $prefix . 'portrait-permlocked', 'Test Portrait Permlocked', $permLocked);

		$roles = self::container('project_roles_container', $p['project'], 'rollen', 'Rollen');
		$p['roles_container'] = $roles;
		$p['role'] = self::newPage('project_role', $roles, $prefix . 'role', 'Test Role');
		$allPortraits = new \ProcessWire\PageArray();
		$allPortraits->add([$p['portrait_visible'], $p['portrait_not_released'], $p['portrait_permlocked']]);
		self::addParticipant($p['role'], 'portraits', ['portraits' => $allPortraits]);
		$bothCasts = new \ProcessWire\PageArray();
		$bothCasts->add([$p['cast_visible'], $p['cast_not_released']]);
		self::addParticipant($p['role'], 'cast', ['casts' => $bothCasts, 'portraits' => $p['portrait_visible']]);
		$bothSeasons = new \ProcessWire\PageArray();
		$bothSeasons->add([$p['season_visible'], $p['season_not_released']]);
		self::addParticipant($p['role'], 'season', ['seasons' => $bothSeasons, 'portraits' => $p['portrait_visible']]);
		$p['portrait_member'] = self::newPage('portrait', $portraits, $prefix . 'portrait-member', 'Test Portrait Member');
		$p['role_hidden_only'] = self::newPage('project_role', $roles, $prefix . 'role-hidden-only', 'Test Role Hidden Only');
		self::addParticipant($p['role_hidden_only'], 'cast', ['casts' => $p['cast_not_released'], 'portraits' => $p['portrait_member']]);
		self::addParticipant($p['role_hidden_only'], 'season', ['seasons' => $p['season_not_released'], 'portraits' => $p['portrait_member']]);
		self::addParticipant($p['role_hidden_only'], 'cast', ['casts' => $p['cast_unpublished'], 'portraits' => $p['portrait_member']]);

		$events = self::container('events_container', $p['project'], 'termine', 'Termine');
		$p['events'] = $events;
		$category = $pages->get('template.name=event_category, name=auffuehrung, include=all');

		$eventSeasons = new \ProcessWire\PageArray();
		$eventSeasons->add([$p['season_visible'], $p['season_not_released']]);
		$p['event'] = self::newPage('event', $events, $prefix . 'event', 'Test Event Qzvisible', ['datetime_from' => 1893484800, 'seasons' => $eventSeasons]);
		$periodCasts = new \ProcessWire\PageArray();
		$periodCasts->add([$p['cast_visible'], $p['cast_not_released']]);
		$periods = [
			'period_guest' => [
				'accessable_for_guests' => 1,
				'casts' => $periodCasts,
				'cast' => $p['cast_not_released'],
			],
			'period_members' => ['accessable_for_guests' => 0],
			'period_not_released' => ['accessable_for_guests' => 1] + $notReleased,
			'period_hidden' => ['accessable_for_guests' => 1],
			'period_permlocked' => ['accessable_for_guests' => 1] + $permLocked,
		];
		$offset = 0;
		foreach ($periods as $key => $values) {
			$p[$key] = self::newPage('time_period', $p['event'], $prefix . str_replace('_', '-', $key), 'Test ' . $key, [
				'datetime_from' => 1893484800 + 3600 * $offset++,
				'event_categories' => $category,
			] + $values);
		}
		$p['period_hidden']->of(false);
		$p['period_hidden']->addStatus(Page::statusHidden);
		$pages->save($p['period_hidden'], ['quiet' => true]);
		self::addPeriods($p['event'], array_map(fn ($key) => $p[$key], array_keys($periods)));

		foreach ([
			'event_early' => ['Test Event Aearly', 1861948800, [], false],
			'event_unpublished' => ['Test Event Qzunpublished', 1893484800, [], true],
			'event_not_released' => ['Test Event Qzunreleased', 1893484800, $notReleased, false],
			'event_permlocked' => ['Test Event Qzlocked', 1893484800, $permLocked, false],
		] as $key => [$title, $from, $values, $unpublished]) {
			$p[$key] = self::newPage('event', $events, $prefix . str_replace('_', '-', $key), $title, ['datetime_from' => $from] + $values, $unpublished);
			$periodKey = $key === 'event_early' ? 'period_early' : $key . '_period';
			$p[$periodKey] = self::newPage('time_period', $p[$key], $prefix . str_replace('_', '-', $periodKey), 'Test ' . $periodKey, [
				'datetime_from' => $from,
				'accessable_for_guests' => 1,
				'event_categories' => $category,
			]);
			self::addPeriods($p[$key], [$p[$periodKey]]);
		}

		$root = $pages->get('/');
		$p['locked'] = self::newPage('default_page', $root, $prefix . 'locked', 'Test Fixture Sec Locked', [
			'pageaccess_password_activate' => 1,
			'pageaccess_password' => bin2hex(random_bytes(12)),
			'intro' => 'Test Locked Grid Intro',
		]);
		$p['open'] = self::newPage('default_page', $root, $prefix . 'open', 'Test Fixture Sec Open', ['intro' => 'Test Open Grid Intro']);
		$sectionsParent = $pages->get((int) wire('fields')->get('onepage_elements')->parent_id);
		$p['grid'] = self::newPage('section_pages_grid', $sectionsParent, $prefix . 'grid', 'Test Grid');
		$p['grid']->of(false);
		$p['grid']->page_references->add($p['locked']);
		$p['grid']->page_references->add($p['open']);
		$pages->save($p['grid'], ['quiet' => true]);
		$p['grid_host'] = self::newPage('default_page', $root, $prefix . 'grid-host', 'Test Fixture Sec Grid Host');
		$p['grid_host']->of(false);
		$p['grid_host']->onepage_elements->add($p['grid']);
		$pages->save($p['grid_host'], ['quiet' => true]);

		return $p;
	}

	/**
	 * Removes the pages of createGuestVisibilityTree(), also leftovers of an
	 * aborted earlier run. The tag page of the project has the same name
	 * prefix.
	 */
	public static function deleteGuestVisibilityTree(): void {
		$pages = wire('pages');
		foreach ($pages->find('name^=' . self::GUEST_PREFIX . ', include=all, sort=id') as $page) {
			// Children are removed together with their parent.
			if ($pages->get('id=' . $page->id . ', include=all')->id) {
				$pages->delete($page, true);
			}
		}
	}

	public const UNPUBLISHED_PROJECT_NAME = 'test-fixture-unpublished-project';

	/**
	 * Creates an unpublished project. Remove it again with
	 * deleteUnpublishedProject().
	 */
	public static function createUnpublishedProject(): Page {
		self::deleteUnpublishedProject();

		return self::newPage('project', wire('pages')->get('template=projects_container'), self::UNPUBLISHED_PROJECT_NAME, 'Test Fixture Unpublished Project', [], true);
	}

	/**
	 * Removes the page of createUnpublishedProject(), also leftovers of an
	 * aborted earlier run.
	 */
	public static function deleteUnpublishedProject(): void {
		$pages = wire('pages');
		// Saving a project creates a tag page with the project's name.
		foreach ($pages->find('template=project|tag, name=' . self::UNPUBLISHED_PROJECT_NAME . ', include=all') as $page) {
			$pages->delete($page, true);
		}
	}

	public const SEO_MAINTAINED_NAME = 'test-fixture-seo-maintained';
	public const SEO_PLAIN_NAME = 'test-fixture-seo-plain';
	public const SEO_NO_IMAGE_NAME = 'test-fixture-seo-no-image';
	public const SEO_IMAGE = 'test-fixture-seo-wide.jpg';
	public const SEO_IMAGE_SIZE = [2000, 1000];

	/**
	 * Creates pages below the home page for the SEO output:
	 * - maintained: own meta title, description, canonical URL and robots
	 *   noindex in the SeoMaestro field `seo`
	 * - plain: no meta values maintained in `seo`, but robots noindex and
	 *   nofollow switched off and the sitemap switched on; an intro with HTML
	 *   and entities and a wide main image (SEO_IMAGE)
	 * - no_image: nothing maintained, no intro, no image
	 * Remove them again with deleteSeoTree().
	 *
	 * @return array<string, Page>
	 */
	public static function createSeoTree(): array {
		self::deleteSeoTree();

		$root = wire('pages')->get('/');
		$p = [];
		$p['maintained'] = self::newPage('default_page', $root, self::SEO_MAINTAINED_NAME, 'Test Fixture SEO Maintained');
		$p['plain'] = self::newPage('default_page', $root, self::SEO_PLAIN_NAME, 'Test Fixture SEO Plain', [
			'intro' => '<p>Erster&nbsp;Satz &amp; <strong>zweiter</strong> Satz.</p>',
		]);
		$p['no_image'] = self::newPage('default_page', $root, self::SEO_NO_IMAGE_NAME, 'Test Fixture SEO No Image');

		$maintained = $p['maintained'];
		$maintained->of(false);
		$maintained->seo->meta->title = 'Tom & Jerry „Grüße“';
		$maintained->seo->meta->description = 'Eigene Beschreibung & mehr';
		$maintained->seo->meta->canonicalUrl = '/eigener-pfad?x=1';
		$maintained->seo->robots->noIndex = 1;
		wire('pages')->save($maintained, ['quiet' => true]);

		$plain = $p['plain'];
		$plain->of(false);
		$plain->seo->robots->noIndex = 0;
		$plain->seo->robots->noFollow = 0;
		$plain->seo->sitemap->include = 1;
		wire('pages')->save($plain, ['quiet' => true]);

		self::addGeneratedImage($p['plain'], 'main_image', self::SEO_IMAGE, ...self::SEO_IMAGE_SIZE);

		return $p;
	}

	/**
	 * Removes the pages of createSeoTree(), also leftovers of an aborted
	 * earlier run.
	 */
	public static function deleteSeoTree(): void {
		$pages = wire('pages');
		foreach ([self::SEO_MAINTAINED_NAME, self::SEO_PLAIN_NAME, self::SEO_NO_IMAGE_NAME] as $name) {
			foreach ($pages->find('parent=1, name=' . $name . ', include=all') as $page) {
				$pages->delete($page, true);
			}
		}
	}

	public const SEO_PLACEHOLDER_PREFIX = 'test-fixture-seo-placeholder-';
	public const SEO_PLACEHOLDER_EMAIL = 'test-fixture-seo-placeholder@example.com';
	public const SEO_PLACEHOLDER_SECRET_TITLE = 'Test Fixture SEO Placeholder Secret Project';
	public const SEO_PLACEHOLDER_PASSWORD = 'test-fixture-seo-page-password';
	public const SEO_PLACEHOLDER_IMAGE = 'test-fixture-seo-placeholder.jpg';

	/**
	 * Creates pages for the placeholders in the field `seo`, all created by
	 * an account of its own ("author", with SEO_PLACEHOLDER_EMAIL):
	 * - project: published, with intro and main image; its page reference
	 *   field points to the project "secret"
	 * - secret: project that is not released yet, next to "project"
	 * - page: page below "project", with SEO_PLACEHOLDER_PASSWORD, not active
	 * - area: page with a free text
	 * Remove them again with deleteSeoPlaceholderTree().
	 *
	 * @return array<string, Page>
	 */
	public static function createSeoPlaceholderTree(): array {
		self::deleteSeoPlaceholderTree();

		$pages = wire('pages');
		$users = wire('users');
		$name = self::SEO_PLACEHOLDER_PREFIX;

		$author = $users->add($name . 'author');
		$author->of(false);
		$author->email = self::SEO_PLACEHOLDER_EMAIL;
		$author->pass = bin2hex(random_bytes(16));
		$author->addRole('superuser');
		$users->save($author);
		$p = ['author' => $author];

		$previous = wire('user');
		$users->setCurrentUser($author);
		try {
			$projects = $pages->get('template=projects_container');
			$p['secret'] = self::newPage('project', $projects, $name . 'secret', self::SEO_PLACEHOLDER_SECRET_TITLE, [
				'releasetime_start_activate' => 1,
				'releasetime_start' => 4102444800,
			]);
			$p['project'] = self::newPage('project', $projects, $name . 'project', 'Test Fixture SEO Placeholder Project', [
				'intro' => '<p>Eigene Einleitung.</p>',
				'page_reference' => $p['secret'],
			]);
			self::addGeneratedImage($p['project'], 'main_image', self::SEO_PLACEHOLDER_IMAGE, 400, 300);
			$p['page'] = self::newPage('default_page', $p['project'], $name . 'page', 'Test Fixture SEO Placeholder Page', [
				'pageaccess_password' => self::SEO_PLACEHOLDER_PASSWORD,
			]);
			$p['area'] = self::newPage('area', $pages->get('template=area')->parent, $name . 'area', 'Test Fixture SEO Placeholder Area', [
				'freetext' => '<p>Eigener Freitext.</p>',
			]);
		} finally {
			$users->setCurrentUser($previous);
		}

		return $p;
	}

	/**
	 * Stores values in the field `seo` of a page and returns the page, loaded
	 * again. Keys like "meta_description"; everything else gets inherited.
	 *
	 * @param array<string, string> $values
	 */
	public static function setSeoValues(Page $page, array $values): Page {
		$pages = wire('pages');
		$pages->uncacheAll();
		$page = $pages->get('id=' . $page->id . ', include=all');
		$page->of(false);
		foreach (['meta_title', 'meta_description', 'opengraph_title', 'opengraph_description', 'opengraph_image'] as $key) {
			[$group, $name] = explode('_', $key);
			$page->seo->get($group)->set($name, $values[$key] ?? 'inherit');
		}
		$pages->save($page, ['quiet' => true]);
		$pages->uncacheAll();

		return $pages->get('id=' . $page->id . ', include=all');
	}

	/**
	 * Rows of the installed modules and of the caches about them, for
	 * restoreModules().
	 *
	 * @return array<string, array<int|string, array<string, mixed>>> rows by table and key
	 */
	public static function storedModules(): array {
		$rows = [];
		foreach (['modules' => ['id', '1'], 'caches' => ['name', "name LIKE 'Modules%'"]] as $table => [$key, $where]) {
			$rows[$table] = [];
			foreach (wire('database')->query("SELECT * FROM `$table` WHERE $where ORDER BY `$key`")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
				$rows[$table][$row[$key]] = $row;
			}
		}

		return $rows;
	}

	/**
	 * Puts back the rows of storedModules() and removes newer ones.
	 *
	 * @param array<string, array<int|string, array<string, mixed>>> $stored
	 */
	public static function restoreModules(array $stored): void {
		$database = wire('database');
		foreach (self::storedModules() as $table => $rows) {
			$key = $table === 'modules' ? 'id' : 'name';
			foreach (array_diff_key($rows, $stored[$table]) as $id => $row) {
				$database->prepare("DELETE FROM `$table` WHERE `$key`=:id")->execute([':id' => $id]);
			}
			foreach ($stored[$table] as $id => $row) {
				if (($rows[$id] ?? null) === $row) {
					continue;
				}
				$columns = implode(',', array_map(fn (string $column): string => "`$column`", array_keys($row)));
				$database->prepare("REPLACE INTO `$table` ($columns) VALUES (" . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
			}
		}
	}

	/**
	 * Adds a page to a page reference field with several pages directly in the
	 * database, without the hooks of a save.
	 */
	public static function addStoredReference(Page $page, string $field, Page $target): void {
		$database = wire('database');
		$table = $database->escapeTable(wire('fields')->get($field)->getTable());
		$id = (int) $page->id;
		$sort = (int) $database->query("SELECT COALESCE(MAX(sort) + 1, 0) FROM `$table` WHERE pages_id=$id")->fetchColumn();
		$database->prepare("INSERT INTO `$table` (pages_id, data, sort) VALUES ($id, :target, $sort)")->execute([':target' => $target->id]);
	}

	/**
	 * Public pages with tags below the public project of
	 * createSecretPagesTree(), by template: "article", "default_page", "event",
	 * "gallery". Each has the tag of its project. Keys "tag_<state>": the tags
	 * of the projects, "tag_other": a tag with a title of its own. Removed by
	 * deleteSecretPagesTree().
	 *
	 * @param array<string, Page> $p pages of createSecretPagesTree()
	 * @return array<string, Page>
	 */
	public static function createTaggedPages(array $p): array {
		$pages = wire('pages');
		$project = $p['public'];
		$tagged = [];
		foreach (array_keys(self::SECRET_PROJECT_TITLES) as $state) {
			// Saving a page below a project gives it the tag of the project.
			$p[$state . '_article']->save();
			$tagged['tag_' . $state] = $pages->get('template=tag, name=' . $p[$state]->name . ', include=all');
			if (!$tagged['tag_' . $state]->id) {
				throw new \RuntimeException('Tag of ' . $state . ' not found.');
			}
		}
		$tagged['tag_other'] = self::newPage('tag', $pages->get('template=tags_container'), self::SECRET_PREFIX . 'other-tag', 'Test Fixture Secret Other Tag');

		$tagged['article'] = $p['public_article'];
		$tagged['default_page'] = $p['public_info'];
		$tagged['event'] = self::newPage('event', self::container('events_container', $project, 'termine', 'Termine'), self::SECRET_PREFIX . 'public-event', 'Test Fixture Secret Event');
		$period = self::newPage('time_period', $tagged['event'], self::SECRET_PREFIX . 'public-period', 'Test Fixture Secret Period', [
			'datetime_from' => 1893484800,
			'accessable_for_guests' => 1,
		]);
		$tagged['event']->of(false);
		$tagged['event']->time_periods->add($period);
		$pages->save($tagged['event']);
		$tagged['gallery'] = self::newPage('gallery', self::container('galleries_container', $project, 'galerien', 'Galerien'), self::SECRET_PREFIX . 'public-gallery', 'Test Fixture Secret Gallery');

		return $tagged;
	}

	/**
	 * Stores the target of the field "page_reference" of a page directly in
	 * the database, also one that ProcessWire would not take over on a save.
	 */
	public static function storePageReference(Page $page, ?Page $target): void {
		$database = wire('database');
		$database->prepare('DELETE FROM field_page_reference WHERE pages_id=:id')->execute([':id' => $page->id]);
		if ($target) {
			$database->prepare('INSERT INTO field_page_reference (pages_id, data, sort) VALUES (:id, :target, 0)')->execute([':id' => $page->id, ':target' => $target->id]);
		}
	}

	/**
	 * Creates an account with the roles and returns a client that is logged in
	 * to the admin with it. An account of an earlier run is replaced. Remove
	 * it again with deleteUsers().
	 *
	 * @param string[] $roles
	 */
	public static function createAdminClient(string $name, array $roles): SiteClient {
		self::deleteUsers($name);
		$password = bin2hex(random_bytes(16));
		$user = wire('users')->add($name);
		$user->of(false);
		$user->pass = $password;
		foreach ($roles as $role) {
			if (!wire('roles')->get($role)->id) {
				throw new \RuntimeException('Role ' . $role . ' not found.');
			}
			$user->addRole($role);
		}
		wire('users')->save($user);

		$client = new SiteClient();
		$client->login($name, $password);

		return $client;
	}

	/**
	 * Deletes the accounts whose name starts with the prefix.
	 */
	public static function deleteUsers(string $prefix): void {
		foreach (wire('users')->find('name^=' . $prefix . ', include=all') as $user) {
			wire('users')->delete($user);
		}
	}

	/**
	 * Removes the pages and the account of createSeoPlaceholderTree(), also
	 * leftovers of an aborted earlier run.
	 */
	public static function deleteSeoPlaceholderTree(): void {
		self::deleteByPrefix(self::SEO_PLACEHOLDER_PREFIX);
		foreach (wire('pages')->find('template=area, name=' . self::SEO_PLACEHOLDER_PREFIX . 'area, include=all') as $page) {
			wire('pages')->delete($page, true);
		}
		foreach (wire('users')->find('name=' . self::SEO_PLACEHOLDER_PREFIX . 'author, include=all') as $user) {
			wire('users')->delete($user);
		}
	}

	public const RELEASE_PREFIX = 'test-fixture-release-';
	public const RELEASE_PROJECT_IMAGE = 'test-fixture-release-project.jpg';

	/**
	 * Creates a project that is not released yet (release time in the
	 * future), as a project in preparation, with pages below it:
	 * - project: release time in the future, main image RELEASE_PROJECT_IMAGE
	 * - info: page below the project
	 * - article: article in the news container of the project
	 * - gallery: gallery in the gallery container of the project
	 * - event, period: event with a performance released for guests
	 * - control: released page below the home page
	 * All pages with the SeoMaestro field are switched into the sitemap and
	 * not to noindex. Remove them again with deleteReleaseTree().
	 *
	 * @return array<string, Page>
	 */
	public static function createReleaseTree(): array {
		self::deleteReleaseTree();

		$pages = wire('pages');
		$p = [];
		$p['project'] = self::newPage('project', $pages->get('template=projects_container'), self::RELEASE_PREFIX . 'project', 'Test Fixture Release Project', [
			'releasetime_start_activate' => 1,
			'releasetime_start' => 4102444800,
		]);
		self::addGeneratedImage($p['project'], 'main_image', self::RELEASE_PROJECT_IMAGE, 1600, 900);

		$p['info'] = self::newPage('default_page', $p['project'], self::RELEASE_PREFIX . 'info', 'Test Fixture Release Info');
		$articles = self::container('articles_container', $p['project'], 'aktuelles', 'Aktuelles');
		$p['article'] = self::newPage('article', $articles, self::RELEASE_PREFIX . 'article', 'Test Fixture Release Article');
		$galleries = self::container('galleries_container', $p['project'], 'galerie', 'Galerie');
		$p['gallery'] = self::newPage('gallery', $galleries, self::RELEASE_PREFIX . 'gallery', 'Test Fixture Release Gallery');

		$events = self::container('events_container', $p['project'], 'termine', 'Termine');
		$p['event'] = self::newPage('event', $events, self::RELEASE_PREFIX . 'event', 'Test Fixture Release Event', [
			'datetime_from' => 1893484800,
		]);
		$p['period'] = self::newPage('time_period', $p['event'], self::RELEASE_PREFIX . 'period', 'Test Fixture Release Period', [
			'datetime_from' => 1893484800,
			'accessable_for_guests' => 1,
			'event_categories' => $pages->get('template.name=event_category, name=auffuehrung, include=all'),
		]);
		$p['event']->of(false);
		$p['event']->time_periods->add($p['period']);
		$pages->save($p['event'], ['quiet' => true]);

		$p['control'] = self::newPage('default_page', $pages->get('/'), self::RELEASE_PREFIX . 'control', 'Test Fixture Release Control');

		foreach ($p as $page) {
			if (!$page->template->hasField('seo')) {
				continue;
			}
			$page->of(false);
			// Set on the field value, since the group setters store 'inherit' as 0.
			$page->seo->set('sitemap_include', '1');
			$page->seo->set('robots_noIndex', '0');
			$page->trackChange('seo');
			$pages->save($page, ['quiet' => true]);
		}

		return $p;
	}

	/**
	 * Removes the pages of createReleaseTree(), also leftovers of an aborted
	 * earlier run.
	 */
	public static function deleteReleaseTree(): void {
		$pages = wire('pages');
		foreach ([
			'template=project|default_page, name^=' . self::RELEASE_PREFIX . ', include=all',
			// Saving a project creates a tag page with the project's name.
			'template=tag, name=' . self::RELEASE_PREFIX . 'project, include=all',
		] as $selector) {
			foreach ($pages->find($selector) as $page) {
				if ($pages->get('id=' . $page->id . ', include=all')->id) {
					$pages->delete($page, true);
				}
			}
		}
	}

	public const SECRET_PREFIX = 'test-fixture-secret-';
	public const SECRET_IMAGE = 'test-fixture-secret-image.jpg';
	public const SECRET_ITEM_IMAGE = 'test-fixture-secret-item.jpg';
	public const SECRET_PROJECT_TITLES = [
		'not_released' => 'Test Fixture Secret Not Released Project',
		'unpublished' => 'Test Fixture Secret Unpublished Project',
		'public' => 'Test Fixture Secret Public Project',
	];

	/**
	 * Creates three projects with the same pages below them, for the rules of
	 * secret projects (SecretPages). Keys:
	 * - "<state>": the project, title from SECRET_PROJECT_TITLES
	 *   - not_released: published, release time in the future
	 *   - unpublished: unpublished, no release time
	 *   - public: published, no release time (control)
	 * - "<state>_info": page below the project with SECRET_IMAGE in main_image
	 * - "<state>_item": contents item of the info page with SECRET_ITEM_IMAGE
	 * - "<state>_article": article in the news container, a page without
	 *   children
	 * - "<state>_portrait": portrait in the portraits container
	 * Remove them again with deleteSecretPagesTree().
	 *
	 * @return array<string, Page>
	 */
	public static function createSecretPagesTree(): array {
		self::deleteSecretPagesTree();

		$pages = wire('pages');
		$p = [];
		foreach (self::SECRET_PROJECT_TITLES as $state => $title) {
			$name = self::SECRET_PREFIX . str_replace('_', '-', $state);
			$values = $state === 'not_released' ? ['releasetime_start_activate' => 1, 'releasetime_start' => 4102444800] : [];
			$project = self::newPage('project', $pages->get('template=projects_container'), $name . '-project', $title, $values, $state === 'unpublished');
			$p[$state] = $project;

			$info = self::newPage('default_page', $project, $name . '-info', 'Test Fixture Secret Info');
			self::addGeneratedImage($info, 'main_image', self::SECRET_IMAGE, 300, 200);
			$info = $pages->get('id=' . $info->id . ', include=all');
			$info->of(false);
			$item = $info->contents->getNewItem();
			$item->of(false);
			// Matrix type with an image field.
			$item->repeater_matrix_type = 6;
			$item->save();
			$pages->save($info, ['quiet' => true]);
			self::addGeneratedImage($item, 'image', self::SECRET_ITEM_IMAGE, 320, 200);
			$p[$state . '_info'] = $pages->get('id=' . $info->id . ', include=all');
			$p[$state . '_item'] = $pages->get('id=' . $item->id . ', include=all');

			$articles = self::container('articles_container', $project, 'aktuelles', 'Aktuelles');
			$p[$state . '_article'] = self::newPage('article', $articles, $name . '-article', 'Test Fixture Secret Article');
			$portraits = self::container('portraits_container', $project, 'portraits', 'Portraits');
			$p[$state . '_portrait'] = self::newPage('portrait', $portraits, $name . '-portrait', 'Test Fixture Secret Portrait');
		}

		return $p;
	}

	/**
	 * Removes the pages of createSecretPagesTree(), also leftovers of an
	 * aborted earlier run. The tag pages of the projects have the same name
	 * prefix.
	 */
	public static function deleteSecretPagesTree(): void {
		self::deleteByPrefix(self::SECRET_PREFIX);
	}

	public const SECRET_ROLE_PREFIX = 'test-fixture-access-secret-';
	public const SECRET_NESTED_TITLE = 'Test Fixture Secret Nested Project';

	/**
	 * Roles of the projects of createSecretPagesTree(), as project roles are
	 * set up: per state a role with the project in its field "project", shown
	 * in the API, that grants "page-view", a permission of its own and a
	 * permission that all three roles grant. Titles of roles and permissions
	 * contain the title of the project. Keys: "role_<state>",
	 * "permission_<state>", "permission_shared". Also:
	 * - "role_unlisted": role without project, not shown in the API
	 *   (api_visible off), that grants "permission_unlisted" (shown)
	 * - "permission_loose": permission that no role grants
	 * - with $nested: "nested", a published project below the project
	 *   "not_released" (title SECRET_NESTED_TITLE), with "role_nested" and
	 *   "permission_nested" like the roles of the states
	 * Remove them again with deleteSecretProjectRoles(), before the projects.
	 *
	 * @param array<string, Page> $tree result of createSecretPagesTree()
	 * @return array<string, Page>
	 */
	public static function createSecretProjectRoles(array $tree, bool $nested = false): array {
		self::deleteSecretProjectRoles();

		$permissions = wire('permissions');
		$roles = wire('roles');
		$newPermission = function (string $name, string $title) use ($permissions): Page {
			$permission = $permissions->add(self::SECRET_ROLE_PREFIX . 'permission-' . $name);
			$permission->of(false);
			$permission->title = $title;
			$permission->api_visible = 1;
			$permissions->save($permission);

			return $permission;
		};

		$r = ['permission_shared' => $newPermission('shared', 'Test Fixture Shared Permission')];
		$projects = array_intersect_key($tree, self::SECRET_PROJECT_TITLES);
		if ($nested) {
			$r['nested'] = self::newPage('project', $tree['not_released'], self::SECRET_PREFIX . 'nested-project', self::SECRET_NESTED_TITLE);
			$projects['nested'] = $r['nested'];
		}
		foreach ($projects as $state => $project) {
			$name = str_replace('_', '-', $state);
			$r['permission_' . $state] = $newPermission($name, 'Members of ' . $project->title);

			$role = $roles->add(self::SECRET_ROLE_PREFIX . 'role-' . $name);
			$role->of(false);
			$role->title = 'Cast of ' . $project->title;
			$role->short_description = 'Takes part in ' . $project->title;
			$role->api_visible = 1;
			$role->project = $project;
			$role->addPermission('page-view');
			$role->addPermission($r['permission_' . $state]);
			$role->addPermission($r['permission_shared']);
			$roles->save($role);
			$r['role_' . $state] = $roles->get('id=' . $role->id);
		}

		$r['permission_unlisted'] = $newPermission('unlisted', 'Test Fixture Unlisted Permission');
		$role = $roles->add(self::SECRET_ROLE_PREFIX . 'role-unlisted');
		$role->of(false);
		$role->title = 'Test Fixture Unlisted Role';
		$role->api_visible = 0;
		$role->addPermission('page-view');
		$role->addPermission($r['permission_unlisted']);
		$roles->save($role);
		$r['role_unlisted'] = $roles->get('id=' . $role->id);
		$r['permission_loose'] = $newPermission('loose', 'Test Fixture Loose Permission');

		return $r;
	}

	/**
	 * Removes the roles and permissions of createSecretProjectRoles(), also
	 * leftovers of an aborted earlier run. Accounts that hold the roles must
	 * be removed first.
	 */
	public static function deleteSecretProjectRoles(): void {
		foreach (['roles', 'permissions'] as $type) {
			$items = wire($type);
			foreach ($items->find('name^=' . self::SECRET_ROLE_PREFIX . ', include=all') as $item) {
				$items->delete($item);
			}
		}
	}

	public const UNPUB_REFS_PREFIX = 'test-fixture-unpub-refs-';
	public const FORMS_CLEANUP_PREFIX = 'test-fixture-forms-cleanup-';

	/**
	 * A published project with an event (multi page field "seasons") and
	 * three pages below the project to reference. Keys: "project", "event",
	 * "unpublished" (status unpublished), "published", "other". Remove them
	 * again with deleteUnpublishedReferencesTree().
	 *
	 * @return array<string, Page>
	 */
	public static function createUnpublishedReferencesTree(): array {
		self::deleteUnpublishedReferencesTree();

		$pages = wire('pages');
		$project = self::newPage('project', $pages->get('template=projects_container'), self::UNPUB_REFS_PREFIX . 'project', 'Test Fixture Unpub Refs Project');
		$events = self::container('events_container', $project, 'termine', 'Termine');
		$p = [
			'project' => $project,
			'event' => self::newPage('event', $events, self::UNPUB_REFS_PREFIX . 'event', 'Test Fixture Unpub Refs Event'),
		];
		foreach (['unpublished' => true, 'published' => false, 'other' => false] as $key => $unpublished) {
			$p[$key] = self::newPage('default_page', $project, self::UNPUB_REFS_PREFIX . $key, 'Test Fixture Unpub Refs ' . ucfirst($key), [], $unpublished);
		}

		return $p;
	}

	/**
	 * Removes the pages of createUnpublishedReferencesTree(), also leftovers.
	 */
	public static function deleteUnpublishedReferencesTree(): void {
		self::deleteByPrefix(self::UNPUB_REFS_PREFIX);
	}

	/**
	 * Two projects ("not_released": release time in the future, "public"),
	 * each with a forms container (cleanup on) that holds a contact form entry
	 * created three weeks ago and one created now. Keys: "<state>",
	 * "<state>_container", "<state>_old", "<state>_new". Remove them again with
	 * deleteFormsCleanupTree().
	 *
	 * @return array<string, Page>
	 */
	public static function createFormsCleanupTree(): array {
		self::deleteFormsCleanupTree();

		$pages = wire('pages');
		$p = [];
		foreach (['not_released', 'public'] as $state) {
			$name = self::FORMS_CLEANUP_PREFIX . str_replace('_', '-', $state);
			$values = $state === 'not_released' ? ['releasetime_start_activate' => 1, 'releasetime_start' => 4102444800] : [];
			$project = self::newPage('project', $pages->get('template=projects_container'), $name . '-project', 'Test Fixture Forms Cleanup ' . ucfirst(str_replace('_', ' ', $state)), $values);
			$container = self::container('forms_container', $project, 'formulare', 'Formulare');
			$container->of(false);
			$container->cleanup = 1;
			$pages->save($container, ['quiet' => true]);

			$old = self::newPage('form_contact', $container, $name . '-old', 'Test Fixture Forms Cleanup Old');
			$old->created = strtotime('-3 weeks');
			$pages->save($old, ['quiet' => true]);

			$p[$state] = $project;
			$p[$state . '_container'] = $container;
			$p[$state . '_old'] = $old;
			$p[$state . '_new'] = self::newPage('form_contact', $container, $name . '-new', 'Test Fixture Forms Cleanup New');
		}

		return $p;
	}

	/**
	 * Removes the pages of createFormsCleanupTree(), also leftovers.
	 */
	public static function deleteFormsCleanupTree(): void {
		self::deleteByPrefix(self::FORMS_CLEANUP_PREFIX);
	}

	/**
	 * Deletes projects and tag pages whose name starts with the prefix, with
	 * everything below them.
	 */
	private static function deleteByPrefix(string $prefix): void {
		$pages = wire('pages');
		foreach ($pages->find('template=project|tag, name^=' . $prefix . ', include=all, sort=id') as $page) {
			if ($pages->get('id=' . $page->id . ', include=all')->id) {
				$pages->delete($page, true);
			}
		}
	}

	public const LINK_PREVIEW_PREFIX = 'test-fixture-link-preview-';
	public const LINK_PREVIEW_SPECIAL_TITLE = 'Zitat "A" & B < C';
	public const LINK_PREVIEW_SPECIAL_DESCRIPTION = 'Text "x" & y < z';

	/**
	 * Creates pages below the home page for link previews:
	 * - special: published, title and SEO description with quotes, ampersand and less-than sign
	 * - hidden: published and hidden (shown like in the frontend)
	 * - not_released: published, release time in the future
	 * - permissions: published, locked by PageAccessPermissions without any permission
	 * - password: published, locked by a password
	 * - hidden_child, password_child: published children of hidden and password
	 * - unpublished_role: unpublished role in the seed project, with the
	 *   published role role_child below it
	 * Remove them again with deleteLinkPreviewTree().
	 *
	 * @return array<string, Page>
	 */
	public static function createLinkPreviewTree(): array {
		self::deleteLinkPreviewTree();

		$root = wire('pages')->get('/');
		$p = [];
		$p['special'] = self::newPage('default_page', $root, self::LINK_PREVIEW_PREFIX . 'special', self::LINK_PREVIEW_SPECIAL_TITLE);
		$p['hidden'] = self::newPage('default_page', $root, self::LINK_PREVIEW_PREFIX . 'hidden', 'Test Link Preview Hidden');
		$p['not_released'] = self::newPage('default_page', $root, self::LINK_PREVIEW_PREFIX . 'not-released', 'Test Link Preview Not Released', [
			'releasetime_start_activate' => 1,
			'releasetime_start' => 4102444800,
		]);
		$p['permissions'] = self::newPage('default_page', $root, self::LINK_PREVIEW_PREFIX . 'permissions', 'Test Link Preview Permissions', [
			'pageaccess_permissions_activate' => 1,
		]);
		$p['password'] = self::newPage('default_page', $root, self::LINK_PREVIEW_PREFIX . 'password', 'Test Link Preview Password', [
			'pageaccess_password_activate' => 1,
			'pageaccess_password' => bin2hex(random_bytes(8)),
		]);

		$p['hidden_child'] = self::newPage('default_page', $p['hidden'], self::LINK_PREVIEW_PREFIX . 'hidden-child', 'Test Link Preview Hidden Child');
		$p['password_child'] = self::newPage('default_page', $p['password'], self::LINK_PREVIEW_PREFIX . 'password-child', 'Test Link Preview Password Child');
		$p['unpublished_role'] = self::newPage('project_role', self::page(dirname(self::ROLE_1_PATH) . '/'), self::LINK_PREVIEW_PREFIX . 'unpublished-role', 'Test Link Preview Unpublished Role', [], true);
		$p['role_child'] = self::newPage('project_role', $p['unpublished_role'], self::LINK_PREVIEW_PREFIX . 'role-child', 'Test Link Preview Role Child');

		$special = $p['special'];
		$special->of(false);
		$special->seo->meta->description = self::LINK_PREVIEW_SPECIAL_DESCRIPTION;
		wire('pages')->save($special, ['quiet' => true]);

		$hidden = $p['hidden'];
		$hidden->of(false);
		$hidden->addStatus(Page::statusHidden);
		wire('pages')->save($hidden, ['quiet' => true]);

		return $p;
	}

	/**
	 * Removes the pages of createLinkPreviewTree(), also leftovers of an
	 * aborted earlier run.
	 */
	public static function deleteLinkPreviewTree(): void {
		$pages = wire('pages');
		foreach ($pages->find('name^=' . self::LINK_PREVIEW_PREFIX . ', include=all, sort=id') as $page) {
			// Children are removed together with their parent.
			if ($pages->get('id=' . $page->id . ', include=all')->id) {
				$pages->delete($page, true);
			}
		}
	}

	public const LOCKED_PREFIX = 'test-fixture-locked-';
	public const LOCKED_PROJECT_COLOR = 'A1B2C3';
	public const LOCKED_INTRO = 'Test Locked Intro';
	public const LOCKED_MAIN_IMAGE = 'test-fixture-locked-main.jpg';
	public const LOCKED_ITEM_IMAGE = 'test-fixture-locked-item.jpg';

	/**
	 * Creates password locked pages with the given passwords:
	 * - project: published project with a color (not locked)
	 * - page: published, locked with $password, below the project, with
	 *   datetime_from, intro, LOCKED_MAIN_IMAGE in main_image and a content
	 *   block of the type image with LOCKED_ITEM_IMAGE (a repeater page)
	 * - item: the repeater page of that content block
	 * - child: published, not locked, below page
	 * - other: published, locked with $otherPassword, below the home page
	 * - hidden: unpublished, locked with $otherPassword, below the home page
	 * Remove them again with deleteLockedTree().
	 *
	 * @return array<string, Page>
	 */
	public static function createLockedTree(string $password, string $otherPassword): array {
		self::deleteLockedTree();

		$pages = wire('pages');
		$root = $pages->get('/');
		$p = [];

		$p['project'] = self::newPage('project', $pages->get('template=projects_container'), self::LOCKED_PREFIX . 'project', 'Test Fixture Locked Project', [
			'color' => self::LOCKED_PROJECT_COLOR,
		]);
		$p['page'] = self::newPage('default_page', $p['project'], self::LOCKED_PREFIX . 'page', 'Test Fixture Locked Page', [
			'pageaccess_password_activate' => 1,
			'pageaccess_password' => $password,
			'datetime_from' => 1700000000,
			'intro' => self::LOCKED_INTRO,
		]);
		$p['child'] = self::newPage('default_page', $p['page'], self::LOCKED_PREFIX . 'child', 'Test Fixture Locked Child');
		$p['other'] = self::newPage('default_page', $root, self::LOCKED_PREFIX . 'other', 'Test Fixture Locked Other', [
			'pageaccess_password_activate' => 1,
			'pageaccess_password' => $otherPassword,
		]);
		$p['hidden'] = self::newPage('default_page', $root, self::LOCKED_PREFIX . 'hidden', 'Test Fixture Locked Hidden', [
			'pageaccess_password_activate' => 1,
			'pageaccess_password' => $otherPassword,
		], true);

		self::addGeneratedImage($p['page'], 'main_image', self::LOCKED_MAIN_IMAGE, 300, 200);

		$page = $p['page'];
		$page->of(false);
		$item = $page->contents->getNew();
		$item->setMatrixType('image');
		$item->save();
		$pages->save($page, ['quiet' => true]);
		self::addGeneratedImage($item, 'image', self::LOCKED_ITEM_IMAGE, 300, 200);
		$p['item'] = $item;

		return $p;
	}

	/**
	 * Sets the password of a page of createLockedTree().
	 */
	public static function setLockedPassword(Page $page, string $password): void {
		$page->of(false);
		$page->pageaccess_password = $password;
		wire('pages')->save($page, ['quiet' => true]);
	}

	/**
	 * Removes the pages of createLockedTree(), also leftovers of an aborted
	 * earlier run.
	 */
	public static function deleteLockedTree(): void {
		$pages = wire('pages');
		foreach ([
			'name^=' . self::LOCKED_PREFIX . ', include=all, sort=id',
			// Saving a project creates a tag page with the project's name.
			'template=tag, name=' . self::LOCKED_PREFIX . 'project, include=all',
		] as $selector) {
			foreach ($pages->find($selector) as $page) {
				// Children are removed together with their parent.
				if ($pages->get('id=' . $page->id . ', include=all')->id) {
					$pages->delete($page, true);
				}
			}
		}
	}

	public const HTML_PREFIX = 'test-fixture-html-';
	public const HTML_ADMIN_NAME = 'test-fixture-html-admin';

	/**
	 * Creates pages below the home page for page requests outside the API:
	 * - locked: published, locked with a password
	 * - not_released: published, release time in the future
	 * - article: published article below /aktuelles/ with one approved
	 *   comment (field `comments`, votes enabled)
	 * Remove them again with deleteHtmlRequestTree().
	 *
	 * @return array<string, Page>
	 */
	public static function createHtmlRequestTree(string $password): array {
		self::deleteHtmlRequestTree();

		$pages = wire('pages');
		$root = $pages->get('/');

		$p = [
			'locked' => self::newPage('default_page', $root, self::HTML_PREFIX . 'locked', 'Test Fixture Html Locked', [
				'pageaccess_password_activate' => 1,
				'pageaccess_password' => $password,
			]),
			'not_released' => self::newPage('default_page', $root, self::HTML_PREFIX . 'not-released', 'Test Fixture Html Not Released', [
				'releasetime_start_activate' => 1,
				'releasetime_start' => 4102444800,
			]),
			'article' => self::newPage('article', $pages->get('path=/aktuelles/, template=articles_container'), self::HTML_PREFIX . 'article', 'Test Fixture Html Article'),
		];

		$article = $p['article'];
		$article->of(false);
		$comment = new Comment();
		$comment->text = 'Test Fixture Html Comment';
		$comment->cite = 'Test Fixture';
		$comment->email = 'test-fixture-html@example.invalid';
		$article->comments->add($comment);
		// Adding a comment mails the notification addresses of the field, and
		// approving it may notify subscribers; test comments must not send
		// mail. Besides the admin notification itself, WireMail::send() is
		// replaced for every mailer meanwhile, so no other mail can leave this
		// process either.
		$noMail = wire()->addHookBefore('CommentNotifications::sendAdminNotificationEmail', function (HookEvent $event): void {
			$event->replace = true;
			$event->return = false;
		});
		$noWireMail = wire()->addHookBefore('WireMail::send', function (HookEvent $event): void {
			$event->replace = true;
			$event->return = 0;
		});
		try {
			$pages->save($article, ['quiet' => true]);
			if (!$comment->id) {
				throw new \RuntimeException('The test comment was not saved.');
			}
			// New comments are stored as pending; approve it like the admin does.
			$field = wire('fields')->get('comments');
			$field->type->updateComment($article, $field, $comment, ['status' => Comment::statusApproved]);
		} finally {
			wire()->removeHook($noMail);
			wire()->removeHook($noWireMail);
		}

		return $p;
	}

	/**
	 * Ids of the comments on the article of createHtmlRequestTree().
	 *
	 * @return int[]
	 */
	public static function htmlArticleCommentIds(): array {
		$article = wire('pages')->get('template=article, name=' . self::HTML_PREFIX . 'article, include=all');
		if (!$article->id) {
			return [];
		}
		$query = wire('database')->prepare('SELECT id FROM `' . wire('fields')->get('comments')->getTable() . '` WHERE pages_id=:id ORDER BY id');
		$query->bindValue(':id', $article->id, \PDO::PARAM_INT);
		$query->execute();

		return array_map('intval', $query->fetchAll(\PDO::FETCH_COLUMN));
	}

	/**
	 * Number of votes stored for the given comments.
	 *
	 * @param int[] $commentIds
	 */
	public static function commentVoteCount(array $commentIds): int {
		if (!$commentIds) {
			return 0;
		}
		$table = wire('fields')->get('comments')->getTable() . '_votes';

		return (int) wire('database')->query('SELECT COUNT(*) FROM `' . $table . '` WHERE comment_id IN (' . implode(',', array_map('intval', $commentIds)) . ')')->fetchColumn();
	}

	/**
	 * Removes the pages of createHtmlRequestTree(), also leftovers of an
	 * aborted earlier run.
	 */
	public static function deleteHtmlRequestTree(): void {
		$commentIds = self::htmlArticleCommentIds();
		if ($commentIds) {
			// Votes are not removed together with the page.
			$table = wire('fields')->get('comments')->getTable() . '_votes';
			wire('database')->exec('DELETE FROM `' . $table . '` WHERE comment_id IN (' . implode(',', $commentIds) . ')');
		}

		$pages = wire('pages');
		foreach ($pages->find('template=default_page|article, name^=' . self::HTML_PREFIX . ', include=all') as $page) {
			$pages->delete($page, true);
		}
	}

	/**
	 * Creates a superuser account (HTML_ADMIN_NAME) with the given password,
	 * for logins through the admin login form. Remove it again with
	 * deleteHtmlAdmin().
	 */
	public static function createHtmlAdmin(string $password): User {
		self::deleteHtmlAdmin();

		$users = wire('users');
		$user = $users->add(self::HTML_ADMIN_NAME);
		$user->of(false);
		$user->pass = $password;
		$user->addRole('superuser');
		$users->save($user);

		return $user;
	}

	/**
	 * Removes the account of createHtmlAdmin(), also a leftover of an aborted
	 * earlier run.
	 */
	public static function deleteHtmlAdmin(): void {
		$users = wire('users');
		$user = $users->get('name=' . self::HTML_ADMIN_NAME . ', include=all');
		if ($user->id) {
			$users->delete($user);
		}
	}

	public const ALERTS_PREFIX = 'test-fixture-alerts';
	public const ALERT_PROJECT_FIELD = 'alert_project';
	public const ALERT_ICON_FIELD = 'alert_icon';
	public const ALERT_ICON_OPTIONS = "1=calendar|Kalender\n2=ticket|Ticket\n3=star|Stern\n4=megaphone|Megafon\n5=musical-notes|Noten\n6=people|Personen\n7=gift|Geschenk\n8=heart|Herz\n9=mail|Brief\n10=time|Uhr\n11=information-circle|Info\n12=warning|Warnung";

	/**
	 * Makes sure the fields alert_project (single page reference to a
	 * project, NullPage when empty) and alert_icon (select with twelve icon
	 * names) exist in the test database. Both are added to repeater_alerts,
	 * only alert_icon to repeater_global_alerts. Does nothing when this is
	 * done already and refuses to touch any database other than mf_test.
	 */
	public static function ensureAlertFields(): void {
		$database = wire('database')->query('SELECT DATABASE()')->fetchColumn();
		if ($database !== 'mf_test') {
			throw new \RuntimeException('Refusing to create a field outside of mf_test.');
		}

		$fields = wire('fields');

		$projectField = $fields->get(self::ALERT_PROJECT_FIELD);
		if (!$projectField) {
			$projectField = new Field();
			$projectField->type = wire('modules')->get('FieldtypePage');
			$projectField->name = self::ALERT_PROJECT_FIELD;
			$projectField->label = 'Project';
			$projectField->derefAsPage = \ProcessWire\FieldtypePage::derefAsPageOrNullPage;
			$projectField->template_id = wire('templates')->get('project')->id;
			$projectField->inputfield = 'InputfieldSelect';
			$projectField->labelFieldName = 'title';
			$fields->save($projectField);
		}

		$iconField = $fields->get(self::ALERT_ICON_FIELD);
		if (!$iconField) {
			$iconField = new Field();
			$iconField->type = wire('modules')->get('FieldtypeOptions');
			$iconField->name = self::ALERT_ICON_FIELD;
			$iconField->label = 'Icon';
			$iconField->inputfieldClass = 'InputfieldSelect';
			$iconField->required = 0;
			$fields->save($iconField);
		}

		$optionValues = [];
		foreach ($iconField->type->manager->getOptions($iconField) as $option) {
			$optionValues[(int) $option->id] = $option->value;
		}
		$expected = [];
		foreach (explode("\n", self::ALERT_ICON_OPTIONS) as $line) {
			[$id, $rest] = explode('=', $line, 2);
			$expected[(int) $id] = explode('|', $rest, 2)[0];
		}
		if ($optionValues !== $expected) {
			$iconField->type->manager->setOptionsString($iconField, self::ALERT_ICON_OPTIONS, false);
			$fields->save($iconField);
		}

		foreach ([
			'repeater_alerts' => [$projectField, $iconField],
			'repeater_global_alerts' => [$iconField],
		] as $templateName => $templateFields) {
			$fieldgroup = wire('templates')->get($templateName)->fieldgroup;
			$changed = false;
			foreach ($templateFields as $field) {
				if (!$fieldgroup->hasField($field)) {
					$fieldgroup->add($field);
					$changed = true;
				}
			}
			if ($changed) {
				$fieldgroup->save();
			}
		}
	}

	/**
	 * Creates a page below the home page with alerts, and the projects they
	 * link to. Returns the created pages by key. Remove them again with
	 * deleteAlertTree().
	 *
	 * Projects:
	 * - project: published, with a square logo, theme vars ("main" =
	 *   #cc272a) and one global alert (global: icon ticket)
	 * - project_unpublished: unpublished
	 * - project_unreleased: release time in the future
	 *
	 * Alerts on page (field alerts):
	 * - alert_visible_project: links project
	 * - alert_unpublished_project: links project_unpublished
	 * - alert_unreleased_project: links project_unreleased
	 * - alert_icon: alert_icon calendar
	 * - alert_ionicon: no alert_icon, ionicon star
	 * - alert_ionicon_outside: no alert_icon, ionicon logo-facebook
	 * - alert_legacy_color: theme_color bg
	 * - alert_severity: alert_severity warning, nothing else
	 * - alert_unpublished: unpublished alert
	 *
	 * @return array<string, Page>
	 */
	public static function createAlertTree(): array {
		self::deleteAlertTree();
		self::ensureAlertFields();

		$pages = wire('pages');
		$projects = $pages->get('template=projects_container');
		$p = [];

		// Saving a project creates a tag page named after its title, which
		// gives it the same name prefix here.
		$p['project'] = self::newPage('project', $projects, self::ALERTS_PREFIX . '-project', 'Test Fixture Alerts Project');
		self::addGeneratedImage($p['project'], 'logo_square', self::ALERTS_PREFIX . '-logo.jpg', 400, 400);
		$p['project']->of(false);
		$row = $p['project']->theme_vars->makeBlankItem();
		$row->name = 'main';
		$row->value = '#cc272a';
		$p['project']->theme_vars->add($row);
		$pages->save($p['project'], ['quiet' => true]);

		$p['project_unpublished'] = self::newPage('project', $projects, self::ALERTS_PREFIX . '-unpublished-project', 'Test Fixture Alerts Unpublished Project', [], true);
		$p['project_unreleased'] = self::newPage('project', $projects, self::ALERTS_PREFIX . '-unreleased-project', 'Test Fixture Alerts Unreleased Project', [
			'releasetime_start_activate' => 1,
			'releasetime_start' => 4102444800,
		]);

		$p['page'] = self::newPage('default_page', $pages->get('/'), self::ALERTS_PREFIX, 'Test Fixture Alerts');

		$alerts = [
			'alert_visible_project' => [self::ALERT_PROJECT_FIELD => $p['project']],
			'alert_unpublished_project' => [self::ALERT_PROJECT_FIELD => $p['project_unpublished']],
			'alert_unreleased_project' => [self::ALERT_PROJECT_FIELD => $p['project_unreleased']],
			'alert_icon' => [self::ALERT_ICON_FIELD => self::optionId(self::ALERT_ICON_FIELD, 'calendar')],
			'alert_ionicon' => ['ionicon' => 'star'],
			'alert_ionicon_outside' => ['ionicon' => 'logo-facebook'],
			'alert_legacy_color' => ['theme_color' => self::optionId('theme_color', 'bg')],
			'alert_severity' => ['alert_severity' => self::optionId('alert_severity', 'warning')],
			'alert_unpublished' => [],
		];
		foreach ($alerts as $key => $values) {
			$p[$key] = self::addAlert($p['page'], 'alerts', 'Test ' . $key, $values, $key === 'alert_unpublished');
		}

		$p['global'] = self::addAlert($p['project'], 'global_alerts', 'Test global alert', [
			self::ALERT_ICON_FIELD => self::optionId(self::ALERT_ICON_FIELD, 'ticket'),
		]);

		return $p;
	}

	/**
	 * Removes the pages of createAlertTree(), also leftovers of an aborted
	 * earlier run. Repeater items go together with their page.
	 */
	public static function deleteAlertTree(): void {
		$pages = wire('pages');
		foreach ($pages->find('template=project|default_page|tag, name^=' . self::ALERTS_PREFIX . ', include=all, sort=id') as $page) {
			if ($pages->get('id=' . $page->id . ', include=all')->id) {
				$pages->delete($page, true);
			}
		}
	}

	/**
	 * Id of the option with the given value of an options field.
	 */
	private static function optionId(string $fieldName, string $value): int {
		$field = wire('fields')->get($fieldName);
		foreach ($field->type->manager->getOptions($field) as $option) {
			if ($option->value === $value) {
				return (int) $option->id;
			}
		}

		throw new \RuntimeException('Option ' . $value . ' of field ' . $fieldName . ' not found.');
	}

	private static function addAlert(Page $page, string $fieldName, string $title, array $values, bool $unpublished = false): Page {
		$page->of(false);
		$item = $page->get($fieldName)->getNew();
		$item->title = $title;
		$item->text = '<p>' . $title . '</p>';
		foreach ($values as $field => $value) {
			if (!$item->template->hasField($field)) {
				throw new \RuntimeException('Field ' . $field . ' is missing on template ' . $item->template->name . '.');
			}
			$item->set($field, $value);
		}
		if ($unpublished) {
			$item->addStatus(Page::statusUnpublished);
		}
		$item->save();
		wire('pages')->save($page, ['quiet' => true]);

		return $item;
	}

	/**
	 * Adds a generated JPEG of the given size to an image field of a test
	 * page. Stops (see assertFilesDirectoryIsFree()) if the files directory
	 * of the page already holds files of another page.
	 */
	public static function addGeneratedImage(Page $page, string $field, string $basename, int $width, int $height): void {
		self::assertFilesDirectoryIsFree($page);

		$tmp = sys_get_temp_dir() . '/mf-test-images-' . getmypid();
		if (!is_dir($tmp) && !mkdir($tmp, 0777, true)) {
			throw new \RuntimeException('Could not create ' . $tmp . '.');
		}
		$path = self::writeJpeg($tmp . '/' . $basename, $width, $height);
		self::addImage($page, $field, $path);
		unlink($path);
		@rmdir($tmp);
	}

	/**
	 * Adds a file with this content to a file or image field of a page that has no files yet, or only files of this
	 * method and addGeneratedImage().
	 */
	public static function addGeneratedFile(Page $page, string $field, string $basename, string $content): void {
		if (count($page->filesManager->getFiles()) === 0) {
			self::assertFilesDirectoryIsFree($page);
		}

		$path = sys_get_temp_dir() . '/' . $basename;
		file_put_contents($path, $content);
		self::addImage($page, $field, $path);
		unlink($path);
	}

	private static function assertFilesDirectoryIsFree(Page $page): void {
		$base = wire('config')->paths->files;
		$securePrefix = (string) wire('config')->pagefileSecurePathPrefix;
		foreach (array_unique([$base . $page->id . '/', $base . '.' . $page->id . '/', $base . $securePrefix . $page->id . '/']) as $dir) {
			if (is_dir($dir) && count(array_diff(scandir($dir), ['.', '..'])) > 0) {
				$page->of(false);
				$page->name = 'test-fixture-file-id-conflict-' . $page->id;
				wire('pages')->save($page, ['quiet' => true]);
				throw new \RuntimeException('The files directory ' . $dir . ' of the new test page ' . $page->id
					. ' already holds files. The page was renamed and left in place so that the directory is not deleted.');
			}
		}
	}

	private static function writeJpeg(string $path, int $width, int $height): string {
		$image = imagecreatetruecolor($width, $height);
		imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, imagecolorallocate($image, 40, 120, 200));
		imagejpeg($image, $path, 80);
		imagedestroy($image);

		return $path;
	}

	private static function addImage(Page $page, string $field, string $path): void {
		$page->of(false);
		$page->get($field)->add($path);
		wire('pages')->save($page, ['quiet' => true]);
	}

	private static function newPage(string $template, Page $parent, string $name, string $title, array $values = [], bool $unpublished = false): Page {
		if (!$parent->id) {
			throw new \RuntimeException('Parent page for ' . $name . ' not found.');
		}

		$page = new Page();
		$page->template = $template;
		$page->parent = $parent;
		$page->name = $name;
		$page->title = $title;
		$page->of(false);
		foreach ($values as $field => $value) {
			if (!$page->template->hasField($field)) {
				throw new \RuntimeException('Field ' . $field . ' is missing on template ' . $template . '.');
			}
			$page->set($field, $value);
		}
		if ($unpublished) {
			$page->addStatus(Page::statusUnpublished);
		}
		wire('pages')->save($page, ['quiet' => true]);

		return $page;
	}

	/**
	 * Returns the container below the project, creating it if the project
	 * did not get one on creation.
	 */
	private static function container(string $template, Page $parent, string $name, string $title): Page {
		$existing = $parent->child('template=' . $template . ', include=all');
		if ($existing->id) {
			return $existing;
		}

		return self::newPage($template, $parent, $name, $title);
	}

	/**
	 * Adds time periods to the field time_periods of an event.
	 *
	 * @param Page[] $periods
	 */
	private static function addPeriods(Page $event, array $periods): void {
		$event->of(false);
		foreach ($periods as $period) {
			$event->time_periods->add($period);
		}
		wire('pages')->save($event, ['quiet' => true]);
	}

	private static function addParticipant(Page $role, string $matrixType, array $values): void {
		$role->of(false);
		$item = $role->participants->getNew();
		$item->setMatrixType($matrixType);
		foreach ($values as $field => $value) {
			$item->set($field, $value);
		}
		$item->save();
		wire('pages')->save($role, ['quiet' => true]);
	}
}
