<?php

declare(strict_types=1);
namespace Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use ProcessWire\Page;
use Tests\Support\AccessTokens;
use Tests\Support\ApiTestCase;
use Tests\Support\Fixtures;

use function ProcessWire\wire;

/**
 * The ticket page of a project (`events.ticket_page` of the project route) is
 * only named to users who may see it. For everybody else the answer is the
 * same as for a project without ticket page. Creates its own pages and a user
 * and removes them afterwards.
 */
final class TicketPageVisibilityTest extends ApiTestCase {
	private const USER_NAME = 'test-fixture-ticket-page-previewer';

	/** @var array<string, Page>|null */
	private static ?array $p = null;

	private static int $previewerId = 0;

	protected function setUp(): void {
		parent::setUp();

		wire('users')->setCurrentUser(wire('users')->get('roles=superuser, sort=id'));
		if (self::$p === null) {
			self::$p = Fixtures::createSecretPagesTree();
			Fixtures::deleteUsers(self::USER_NAME);
			$user = wire('users')->add(self::USER_NAME);
			$user->of(false);
			$user->addRole('project-previewer');
			wire('users')->save($user);
			self::$previewerId = $user->id;
		}
	}

	protected function tearDown(): void {
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		parent::tearDown();
	}

	public static function tearDownAfterClass(): void {
		wire('users')->setCurrentUser(wire('users')->get('roles=superuser, sort=id'));
		try {
			Fixtures::deleteSecretPagesTree();
			Fixtures::deleteUsers(self::USER_NAME);
			AccessTokens::deleteAll();
		} finally {
			self::$p = null;
			wire('users')->setCurrentUser(wire('users')->getGuestUser());
		}
		parent::tearDownAfterClass();
	}

	/**
	 * @return array<string, array{string, bool, bool}>
	 */
	public static function ticketPages(): array {
		return [
			'project that is not released' => ['not_released', false, true],
			'page of a project that is not released' => ['not_released_info', false, true],
			// Page reference fields leave out unpublished pages for everybody.
			'unpublished project' => ['unpublished', false, false],
			'page of an unpublished project' => ['unpublished_info', false, true],
			'public page' => ['public_info', true, true],
		];
	}

	#[DataProvider('ticketPages')]
	public function testTicketPageIsNamedToUsersWhoMaySeeIt(string $key, bool $guest, bool $previewer): void {
		$target = self::$p[$key];
		Fixtures::storePageReference(self::$p['public'], null);
		$without = $this->ticketPage([]);

		Fixtures::storePageReference(self::$p['public'], $target);

		$clients = [
			'guest' => [[], $guest],
			'previewer' => [[AccessTokens::authorizationHeader(self::$previewerId)], $previewer],
		];
		foreach ($clients as $who => [$headers, $isNamed]) {
			$ticketPage = $this->ticketPage($headers, $raw);
			if ($isNamed) {
				self::assertSame($target->id, $ticketPage['id'] ?? null, $who);
				self::assertSame((string) $target->title, $ticketPage['title'] ?? null, $who);
			} else {
				self::assertSame($without, $ticketPage, $who);
				self::assertStringNotContainsString($target->name, $raw, $who);
			}
		}
	}

	/**
	 * `events.ticket_page` of the public project.
	 *
	 * @param string[] $headers
	 */
	private function ticketPage(array $headers, ?string &$raw = null): mixed {
		$response = $this->apiRequest('GET', 'projects/' . self::$p['public']->id, $headers);
		$raw = $response['raw'];
		self::assertSame(200, $response['status'], substr($raw, 0, 300));
		self::assertArrayHasKey('ticket_page', $response['json']['events'] ?? []);

		return $response['json']['events']['ticket_page'];
	}
}
