<?php

declare(strict_types=1);
namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ProcessWire\Fieldgroup;
use ProcessWire\Page;
use ProcessWire\Template;
use Tests\Support\Fixtures;

use function ProcessWire\wire;

/**
 * Output of the Twack component Alerts: shape of each alert, icon and color
 * values from fixed lists, and the linked project only when the current user
 * may view it.
 */
final class AlertsComponentTest extends TestCase {
	private const KEYS = ['id', 'title', 'text', 'severity', 'color', 'icon', 'closable'];

	/** @var array<string, Page> */
	private static array $pages = [];

	private const USER_PREFIX = 'test-fixture-alerts-user-';

	private static bool $outputFormatting = false;

	private static int $editorId = 0;

	public static function setUpBeforeClass(): void {
		try {
			self::$pages = Fixtures::createAlertTree();
		} catch (\Throwable $e) {
			Fixtures::deleteAlertTree();
			throw $e;
		}
		try {
			self::$editorId = self::newEditor();
		} catch (\Throwable $e) {
			self::deleteEditors();
			Fixtures::deleteAlertTree();
			throw $e;
		}
		// Load the pages again like a request does, with output formatting.
		self::$outputFormatting = (bool) wire('pages')->outputFormatting;
		wire('pages')->setOutputFormatting(true);
		wire('pages')->uncacheAll();
	}

	public static function tearDownAfterClass(): void {
		wire('pages')->setOutputFormatting(self::$outputFormatting);
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		self::deleteEditors();
		Fixtures::deleteAlertTree();
		self::$pages = [];
		self::$editorId = 0;
		// Pages loaded with output formatting must not reach later tests.
		wire('pages')->uncacheAll();
	}

	protected function setUp(): void {
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}

	protected function tearDown(): void {
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}

	public function testKeysMatchContract(): void {
		$alerts = $this->alerts();

		self::assertNotEmpty($alerts);
		foreach ($alerts as $alert) {
			$keys = array_keys($alert);
			self::assertSame(self::KEYS, array_values(array_diff($keys, ['project'])), 'Keys of alert ' . $alert['id']);
			self::assertArrayNotHasKey('type', $alert);
			self::assertArrayNotHasKey('classes', $alert);
		}
	}

	public function testUnpublishedAlertIsNotDelivered(): void {
		$ids = array_column($this->alerts(), 'id');

		self::assertContains(self::$pages['alert_icon']->id, $ids);
		self::assertNotContains(self::$pages['alert_unpublished']->id, $ids);
	}

	/**
	 * Without output formatting the loaded field value still holds the
	 * unpublished alert, so the component has to leave it out itself.
	 */
	public function testUnpublishedAlertIsNotDeliveredWithoutOutputFormatting(): void {
		$page = wire('pages')->get(self::$pages['page']->id);
		$page->of(false);
		try {
			self::assertContains(self::$pages['alert_unpublished']->id, $page->get('alerts')->explode('id'), 'The unformatted value must hold the unpublished alert.');
			$ids = array_column($this->alerts($page), 'id');
		} finally {
			$page->of(true);
		}

		self::assertContains(self::$pages['alert_icon']->id, $ids);
		self::assertNotContains(self::$pages['alert_unpublished']->id, $ids);
	}

	/**
	 * Alert templates on a server before the admin steps of the new fields:
	 * no alert_icon and no alert_project, an icon only in ionicon and an old
	 * theme color. Built in memory, nothing is saved.
	 */
	public function testAlertTemplateWithoutNewFields(): void {
		$fieldgroup = new Fieldgroup();
		$fieldgroup->name = 'test-fixture-alert-without-new-fields';
		foreach (['title', 'text', 'alert_severity', 'theme_color', 'alert_type', 'ionicon', 'closable', 'classes'] as $name) {
			$field = wire('fields')->get($name);
			self::assertNotNull($field, 'Field ' . $name . ' must exist.');
			$fieldgroup->add($field);
		}
		$template = new Template();
		$template->name = 'test-fixture-alert-without-new-fields';
		$template->setFieldgroup($fieldgroup);
		self::assertFalse($template->hasField(Fixtures::ALERT_ICON_FIELD));
		self::assertFalse($template->hasField(Fixtures::ALERT_PROJECT_FIELD));

		$alert = new Page($template);
		$alert->of(false);
		$alert->id = 999999999;
		$alert->title = 'Test transition alert';
		$alert->ionicon = 'star';
		$alert->theme_color = self::optionId('theme_color', 'bg');
		$alert->alert_severity = self::optionId('alert_severity', 'warning');
		$alert->of(true);

		$warnings = [];
		set_error_handler(function (int $level, string $message, string $file, int $line) use (&$warnings): bool {
			$warnings[] = $message . ' in ' . $file . ':' . $line;

			return true;
		});
		try {
			$component = wire('twack')->getNewComponent('Alerts', ['directory' => 'partials', 'page' => wire('pages')->get(self::$pages['page']->id), 'useField' => 'alerts']);
			$output = $component->getAlertOutput($alert);
		} finally {
			restore_error_handler();
		}

		self::assertSame([], $warnings);
		self::assertIsArray($output);
		self::assertSame(self::KEYS, array_keys($output));
		self::assertSame('star', $output['icon']);
		self::assertNull($output['color']);
		self::assertSame('warning', $output['severity']);
	}

	public function testVisibleProjectIsDelivered(): void {
		$alert = $this->alert('alert_visible_project');

		self::assertArrayHasKey('project', $alert);
		self::assertSame(['id', 'title', 'logo_square', 'theme_vars'], array_keys($alert['project']));
		self::assertSame(self::$pages['project']->id, $alert['project']['id']);
		self::assertSame('Test Fixture Alerts Project', $alert['project']['title']);
		self::assertSame(Fixtures::ALERTS_PREFIX . '-logo.jpg', $alert['project']['logo_square']['basename']);
		self::assertSame([['name' => 'main', 'value' => '#cc272a']], array_map(
			fn ($row) => ['name' => $row['name'], 'value' => $row['value']],
			$alert['project']['theme_vars']
		));
	}

	public function testHiddenProjectIsOmitted(): void {
		self::assertArrayNotHasKey('project', $this->alert('alert_unpublished_project'));
		self::assertArrayNotHasKey('project', $this->alert('alert_unreleased_project'));
	}

	public function testUnpublishedProjectIsOmittedForSuperuser(): void {
		wire('users')->setCurrentUser($this->superuser());

		self::assertArrayNotHasKey('project', $this->alert('alert_unpublished_project'));
	}

	/**
	 * An editor without page-view-not-released gets the visible project, but
	 * neither the one that is not released yet nor the unpublished one.
	 */
	public function testEditorWithoutPermissionGetsNoSecretProject(): void {
		$editor = wire('users')->get('id=' . self::$editorId);
		self::assertTrue($editor->id > 0, 'The test editor must exist.');
		self::assertTrue($editor->hasRole('redakteur'));
		self::assertFalse($editor->hasPermission('page-view-not-released'), 'The editor must not see pages that are not released.');
		wire('users')->setCurrentUser($editor);
		wire('pages')->uncacheAll();

		$alerts = $this->alerts();

		self::assertArrayHasKey('project', $this->find($alerts, 'alert_visible_project'), 'Positive control: the visible project.');
		self::assertArrayNotHasKey('project', $this->find($alerts, 'alert_unreleased_project'));
		self::assertArrayNotHasKey('project', $this->find($alerts, 'alert_unpublished_project'));
		self::assertStringNotContainsString('Test Fixture Alerts Unreleased', json_encode($alerts));
		self::assertStringNotContainsString('Test Fixture Alerts Unpublished', json_encode($alerts));
	}

	public function testGuestAfterSuperuser(): void {
		$asGuestBefore = $this->alerts();
		wire('users')->setCurrentUser($this->superuser());
		$asSuperuser = $this->alerts();
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		$asGuest = $this->alerts();

		$superuserAlert = $this->find($asSuperuser, 'alert_unreleased_project');
		self::assertArrayHasKey('project', $superuserAlert, 'as superuser');
		self::assertSame(self::$pages['project_unreleased']->id, $superuserAlert['project']['id']);
		self::assertArrayNotHasKey('project', $this->find($asGuestBefore, 'alert_unreleased_project'), 'as guest before superuser');
		self::assertArrayNotHasKey('project', $this->find($asGuest, 'alert_unreleased_project'), 'as guest after superuser');
	}

	public function testIconFromList(): void {
		self::assertSame('calendar', $this->alert('alert_icon')['icon']);
	}

	public function testIconFallsBackToIonicon(): void {
		self::assertSame('star', $this->alert('alert_ionicon')['icon']);
	}

	public function testIconOutsideListIsNull(): void {
		self::assertNull($this->alert('alert_ionicon_outside')['icon']);
	}

	public function testLegacyColorIsNull(): void {
		self::assertNull($this->alert('alert_legacy_color')['color']);
	}

	public function testSeverityIsDelivered(): void {
		$alert = $this->alert('alert_severity');

		self::assertSame('warning', $alert['severity']);
		self::assertNull($alert['color']);
		self::assertNull($alert['icon']);
		self::assertFalse($alert['closable']);
	}

	public function testGlobalAlertsWithoutProjectField(): void {
		self::assertFalse(wire('templates')->get('repeater_global_alerts')->hasField(Fixtures::ALERT_PROJECT_FIELD));
		$project = wire('pages')->get(self::$pages['project']->id);

		$warnings = [];
		set_error_handler(function (int $level, string $message, string $file, int $line) use (&$warnings): bool {
			$warnings[] = $message . ' in ' . $file . ':' . $line;

			return true;
		});
		try {
			$alerts = $this->alerts($project, 'global_alerts');
		} finally {
			restore_error_handler();
		}

		self::assertSame([], $warnings);
		self::assertSame([self::$pages['global']->id], array_column($alerts, 'id'));
		self::assertSame(self::KEYS, array_keys($alerts[0]));
		self::assertSame('ticket', $alerts[0]['icon']);
	}

	private static function newEditor(): int {
		self::deleteEditors();
		$users = wire('users');
		$user = $users->add(self::USER_PREFIX . 'editor');
		$user->of(false);
		$user->addRole('redakteur');
		$users->save($user);

		return $user->id;
	}

	private static function deleteEditors(): void {
		$users = wire('users');
		foreach ($users->find('name^=' . self::USER_PREFIX . ', include=all') as $user) {
			$users->delete($user);
		}
	}

	private static function optionId(string $fieldName, string $value): int {
		$field = wire('fields')->get($fieldName);
		foreach ($field->type->manager->getOptions($field) as $option) {
			if ($option->value === $value) {
				return (int) $option->id;
			}
		}

		self::fail('Option ' . $value . ' of field ' . $fieldName . ' not found.');
	}

	private function superuser(): \ProcessWire\User {
		$superuser = wire('users')->get('roles=superuser, sort=id');
		self::assertTrue($superuser->id > 0, 'The test needs a superuser.');
		self::assertTrue($superuser->hasPermission('page-view-not-released'), 'The superuser must see pages that are not released.');

		return $superuser;
	}

	/**
	 * Alerts of a page as the component delivers them.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function alerts(?Page $page = null, string $field = 'alerts'): array {
		$page ??= wire('pages')->get(self::$pages['page']->id);
		$component = wire('twack')->getNewComponent('Alerts', ['directory' => 'partials', 'page' => $page, 'useField' => $field]);

		return $component->getAjax();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function alert(string $key): array {
		return $this->find($this->alerts(), $key);
	}

	/**
	 * @param array<int, array<string, mixed>> $alerts
	 * @return array<string, mixed>
	 */
	private function find(array $alerts, string $key): array {
		foreach ($alerts as $alert) {
			if ($alert['id'] === self::$pages[$key]->id) {
				return $alert;
			}
		}

		self::fail('Alert ' . $key . ' not delivered.');
	}
}
