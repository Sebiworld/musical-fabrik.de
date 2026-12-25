<?php

declare(strict_types=1);
namespace Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use ProcessWire\Page;
use ProcessWire\User;
use Tests\Support\ApiTestCase;
use Tests\Support\Fixtures;
use Tests\Support\SiteClient;

use function ProcessWire\wire;

/**
 * Filters of the page search in the admin, asked over HTTP like the browser
 * does: the options and the title search of page reference fields leave out
 * projects that are not released or unpublished, their pages and their tags,
 * for editors without "page-view-not-released". Users with the permission get
 * them. Creates its own pages and users and removes them afterwards.
 */
final class SecretPagesAdminFilterTest extends ApiTestCase {
	private const USER_PREFIX = 'test-fixture-secret-filter-';
	private const SECRET_STATES = ['not_released', 'unpublished'];
	private const LISTER_PATH = '/redaktion/page/lister/';

	/** @var array<string, Page>|null */
	private static ?array $p = null;

	/** @var array<string, SiteClient> */
	private static array $clients = [];

	protected function setUp(): void {
		parent::setUp();

		if (self::$p === null) {
			wire('users')->setCurrentUser(self::superuser());
			try {
				Fixtures::ensureAlertFields();
				self::$p = Fixtures::createSecretPagesTree();
				self::$clients['editor'] = Fixtures::createAdminClient(self::USER_PREFIX . 'editor', ['redakteur']);
				self::$clients['previewer'] = Fixtures::createAdminClient(self::USER_PREFIX . 'previewer', ['redakteur', 'project-previewer']);
			} catch (\Throwable $e) {
				self::cleanUp();
				throw $e;
			}
		}
	}

	public static function tearDownAfterClass(): void {
		self::cleanUp();
		parent::tearDownAfterClass();
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function pageFilters(): array {
		return [
			'tags' => ['tags'],
			'project' => ['project'],
			'project of an alert' => [Fixtures::ALERT_PROJECT_FIELD],
		];
	}

	#[DataProvider('pageFilters')]
	public function testFilterOptionsNameNoSecretProject(string $field): void {
		$editor = $this->filterRequest('editor', 'opval', $field);
		self::assertStringContainsString('<select', $editor);
		$this->assertNoSecretPage($editor, 'editor');
		self::assertStringContainsString(Fixtures::SECRET_PROJECT_TITLES['public'], $editor, 'editor');

		$previewer = $this->filterRequest('previewer', 'opval', $field);
		self::assertStringContainsString(Fixtures::SECRET_PROJECT_TITLES['not_released'], $previewer, 'previewer');
		self::assertStringContainsString(Fixtures::SECRET_PROJECT_TITLES['public'], $previewer, 'previewer');
	}

	public function testTitleSearchOfAFilterFindsNoSecretPage(): void {
		$secretIds = $this->ids(self::SECRET_STATES);
		$publicIds = $this->ids(['public']);

		$editor = $this->titleSearch('editor', 'Test Fixture Secret');
		self::assertSame([], array_values(array_intersect($editor['ids'], $secretIds)), 'editor');
		self::assertSame($publicIds, array_values(array_intersect($publicIds, $editor['ids'])), 'editor, public pages');
		$this->assertNoSecretPage($editor['raw'], 'editor');

		$previewer = $this->titleSearch('previewer', 'Test Fixture Secret');
		$notReleasedIds = $this->ids(['not_released']);
		self::assertSame($notReleasedIds, array_values(array_intersect($notReleasedIds, $previewer['ids'])), 'previewer');

		foreach (self::SECRET_STATES as $state) {
			self::assertSame([], $this->titleSearch('editor', Fixtures::SECRET_PROJECT_TITLES[$state])['ids'], 'editor, whole title, ' . $state);
		}
	}

	/**
	 * Answer of the filter script for one field.
	 */
	private function filterRequest(string $who, string $action, string $field, string $query = ''): string {
		$client = self::$clients[$who];
		// The page of the search prepares the filters in the session.
		$page = $client->request(self::LISTER_PATH);
		self::assertSame(200, $page['status'], $who . ' may use the page search');

		$response = $client->request(
			self::LISTER_PATH . '?' . http_build_query(array_filter(['InputfieldSelector' => $action, 'name' => 'filters', 'field' => $field, 'q' => $query])),
			['X-Requested-With: XMLHttpRequest']
		);
		self::assertSame(200, $response['status'], $who . ', ' . $field);

		return $response['raw'];
	}

	/**
	 * Pages that the title search of a page reference filter offers.
	 *
	 * @return array{ids: int[], raw: string}
	 */
	private function titleSearch(string $who, string $query): array {
		$raw = $this->filterRequest($who, 'autocomplete', 'portraits', $query);
		$json = json_decode($raw, true);
		self::assertSame(1, $json['status'] ?? null, $who . ': ' . substr($raw, 0, 300));

		return ['ids' => array_map(fn (array $item) => (int) $item['value'], $json['items']), 'raw' => (string) json_encode($json['items'])];
	}

	private function assertNoSecretPage(string $output, string $message): void {
		foreach (self::SECRET_STATES as $state) {
			self::assertStringNotContainsString(Fixtures::SECRET_PROJECT_TITLES[$state], $output, $message);
			self::assertStringNotContainsString(self::$p[$state]->name, $output, $message);
			self::assertDoesNotMatchRegularExpression('/value=[\'"]?' . self::$p[$state]->id . '\b/', $output, $message);
		}
	}

	/**
	 * Ids of the project, its page, article and portrait.
	 *
	 * @param string[] $states
	 * @return int[]
	 */
	private function ids(array $states): array {
		$ids = [];
		foreach ($states as $state) {
			foreach (['', '_info', '_article', '_portrait'] as $suffix) {
				$ids[] = self::$p[$state . $suffix]->id;
			}
		}

		return $ids;
	}

	private static function superuser(): User {
		$user = wire('users')->get('roles=superuser, sort=id');
		if (!$user->id) {
			throw new \RuntimeException('The test needs a superuser.');
		}

		return $user;
	}

	private static function cleanUp(): void {
		wire('users')->setCurrentUser(self::superuser());
		Fixtures::deleteSecretPagesTree();
		Fixtures::deleteUsers(self::USER_PREFIX);
		self::$p = null;
		self::$clients = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}
}
