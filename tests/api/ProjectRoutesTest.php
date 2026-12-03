<?php

declare(strict_types=1);
namespace Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use ProcessWire\Page;
use Tests\Support\ApiTestCase;
use Tests\Support\Fixtures;

/**
 * Routes `projects`, `project-roles` and `project-portraits` for the seed
 * project, requested without a session.
 */
final class ProjectRoutesTest extends ApiTestCase {
	/** @var array<string, Page>|null */
	private static ?array $roleTree = null;

	public static function tearDownAfterClass(): void {
		if (self::$roleTree !== null) {
			Fixtures::deleteRoleNestedTree();
			self::$roleTree = null;
		}
		parent::tearDownAfterClass();
	}

	public function testProjectListContainsTheSeedProject(): void {
		$project = Fixtures::page(Fixtures::PROJECT_PATH);

		$response = $this->apiRequest('GET', 'projects');

		self::assertSame(200, $response['status'], $response['raw']);
		self::assertArrayHasKey('hash', $response['json']);
		self::assertArrayHasKey((string) $project->id, $response['json']['projects']);
		self::assertSame('test-fixture-project', $response['json']['projects'][$project->id]['name']);
	}

	public function testProjectListLeavesOutUnpublishedPages(): void {
		$unpublished = Fixtures::page(Fixtures::UNPUBLISHED_PATH);

		$response = $this->apiRequest('GET', 'projects');

		self::assertSame(200, $response['status'], $response['raw']);
		self::assertArrayNotHasKey((string) $unpublished->id, $response['json']['projects']);
	}

	public function testProjectDetailHasTheExpectedShape(): void {
		$project = Fixtures::page(Fixtures::PROJECT_PATH);

		$response = $this->apiRequest('GET', 'projects/' . $project->id);

		self::assertSame(200, $response['status'], $response['raw']);
		$json = $response['json'];
		self::assertSame($project->id, $json['id']);
		self::assertSame('Test Fixture Project', $json['title']);
		self::assertSame('project', $json['template']['name']);
		self::assertNotEmpty($json['hash']);
		self::assertArrayHasKey('general', $json);
		self::assertArrayHasKey('images', $json);
		self::assertArrayHasKey('events', $json);
	}

	public function testProjectDetailHasTheSeoObject(): void {
		$project = Fixtures::page(Fixtures::PROJECT_PATH);

		$response = $this->apiRequest('GET', 'projects/' . $project->id);

		self::assertSame(200, $response['status'], $response['raw']);
		$seo = self::assertSeoShape($response['json']['seo'] ?? null, Fixtures::PROJECT_PATH);
		self::assertStringStartsWith('Test Fixture Project', $seo['title']);
	}

	public function testProjectDetailOfUnpublishedPageIsNotFoundLikeAnUnknownId(): void {
		$unpublished = Fixtures::page(Fixtures::UNPUBLISHED_PATH);

		$hidden = $this->apiRequest('GET', 'projects/' . $unpublished->id);
		$unknown = $this->apiRequest('GET', 'projects/2147483000');

		self::assertSame(404, $hidden['status'], $hidden['raw']);
		self::assertSame('not_found_exception', $hidden['json']['errorcode']);
		self::assertSame('Not Found.', $hidden['json']['error']);
		self::assertIndistinguishable($unknown, $hidden);
	}

	public function testProjectRolesListRolesAndTheirPortraits(): void {
		$project = Fixtures::page(Fixtures::PROJECT_PATH);
		$role1 = Fixtures::page(Fixtures::ROLE_1_PATH);
		$role2 = Fixtures::page(Fixtures::ROLE_2_PATH);
		$role3 = Fixtures::page(Fixtures::ROLE_3_PATH);
		$portrait1 = Fixtures::page(Fixtures::PORTRAIT_1_PATH);
		$portrait2 = Fixtures::page(Fixtures::PORTRAIT_2_PATH);

		$response = $this->apiRequest('GET', 'project-roles/' . $project->id);

		self::assertSame(200, $response['status'], $response['raw']);
		$json = $response['json'];
		self::assertSame($this->sorted([$role1->id, $role2->id, $role3->id]), $this->sortedKeys($json['roles']));
		self::assertSame('project_role', $json['roles'][$role1->id]['template']['name']);
		self::assertSame('Test Fixture Role 1', $json['roles'][$role1->id]['title']);
		self::assertSame(
			[$portrait1->id, $portrait2->id],
			$this->sorted($json['roles'][$role1->id]['participants'][0]['portrait_ids'])
		);
		self::assertSame([$portrait2->id], $json['roles'][$role2->id]['participants'][0]['portrait_ids']);
		self::assertSame([$portrait1->id, $portrait2->id], $this->sortedKeys($json['portraits']));
		self::assertArrayHasKey('seasons', $json);
		self::assertArrayHasKey('casts', $json);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function rolePagePaths(): array {
		return [
			'role' => [Fixtures::ROLE_1_PATH, 'project_role'],
			'roles container' => [dirname(Fixtures::ROLE_1_PATH) . '/', 'project_roles_container'],
		];
	}

	#[DataProvider('rolePagePaths')]
	public function testRolePageAnswersWithJson(string $path, string $template): void {
		$page = Fixtures::page($path);

		$response = $this->apiRequest('GET', 'tpage' . $path);

		self::assertSame(200, $response['status'], $response['raw']);
		self::assertIsArray($response['json'], $response['raw']);
		self::assertSame($page->id, $response['json']['id']);
		self::assertSame($template, $response['json']['template']['name']);
		self::assertNotEmpty($response['json']['hash']);
	}

	public function testProjectRolesOfUnpublishedPageAreNotFoundLikeAnUnknownId(): void {
		$unpublished = Fixtures::page(Fixtures::UNPUBLISHED_PATH);

		$hidden = $this->apiRequest('GET', 'project-roles/' . $unpublished->id);
		$unknown = $this->apiRequest('GET', 'project-roles/2147483000');

		self::assertSame(404, $hidden['status'], $hidden['raw']);
		self::assertSame('not_found_exception', $hidden['json']['errorcode']);
		self::assertSame('Not Found.', $hidden['json']['error']);
		self::assertIndistinguishable($unknown, $hidden);
	}

	public function testProjectRolesOfUnknownIdAreNotFound(): void {
		$response = $this->apiRequest('GET', 'project-roles/2147483000');

		self::assertSame(404, $response['status'], $response['raw']);
		self::assertSame('not_found_exception', $response['json']['errorcode']);
	}

	public function testProjectPortraitsReturnTheRequestedPortraits(): void {
		$portrait1 = Fixtures::page(Fixtures::PORTRAIT_1_PATH);
		$portrait2 = Fixtures::page(Fixtures::PORTRAIT_2_PATH);

		$response = $this->apiRequest('GET', 'project-portraits?ids=' . $portrait1->id . ',' . $portrait2->id);

		self::assertSame(200, $response['status'], $response['raw']);
		$json = $response['json'];
		self::assertSame([$portrait1->id, $portrait2->id], $this->sorted($json['ids']));
		self::assertSame([$portrait1->id, $portrait2->id], $this->sortedKeys($json['portraits']));
		self::assertSame('Test Portrait 1', $json['portraits'][$portrait1->id]['title']);
		self::assertSame('Test', $json['portraits'][$portrait1->id]['first_name']);
		self::assertNotEmpty($json['hash']);
	}

	public function testProjectPortraitsWithoutIdsAreEmpty(): void {
		$response = $this->apiRequest('GET', 'project-portraits');

		self::assertSame(200, $response['status'], $response['raw']);
		self::assertSame([], $response['json']['ids']);
		self::assertSame([], $response['json']['portraits']);
	}

	public function testDisplayOwnValue(): void {
		$roles = $this->nestedRoles();

		self::assertSame('group_image', $roles[self::$roleTree['role_b']->id]['display']);
		self::assertSame('portraits', $roles[self::$roleTree['role_d']->id]['display']);
		self::assertSame('by_cast', $roles[self::$roleTree['role_e']->id]['display']);
	}

	public function testDisplayInherited(): void {
		$roles = $this->nestedRoles();

		self::assertSame('group_image', $roles[self::$roleTree['role_b1']->id]['display']);
		self::assertSame('group_image', $roles[self::$roleTree['role_b1a']->id]['display']);
		self::assertSame('portraits', $roles[self::$roleTree['role_d1']->id]['display']);
	}

	public function testDisplayInheritedFromTheRolesContainer(): void {
		$this->nestedRoles();

		$response = $this->apiRequest('GET', 'project-roles/' . self::$roleTree['inherit_container']->id);

		self::assertSame(200, $response['status'], $response['raw']);
		$roles = $response['json']['roles'];
		self::assertSame('portraits', $roles[self::$roleTree['inherit_container']->id]['display']);
		self::assertSame('portraits', $roles[self::$roleTree['inherit_role']->id]['display']);
		self::assertSame('portraits', $roles[self::$roleTree['inherit_role_child']->id]['display']);
	}

	public function testHiddenNotInherited(): void {
		$roles = $this->nestedRoles();

		self::assertSame('hidden', $roles[self::$roleTree['role_c1']->id]['display']);
		self::assertArrayNotHasKey('display', $roles[self::$roleTree['role_c1a']->id]);
		// A hidden ancestor is skipped, the next one with a value applies.
		self::assertSame('by_cast', $roles[self::$roleTree['role_e1a']->id]['display']);
	}

	public function testDisplayMissingWhenUnset(): void {
		$roles = $this->nestedRoles();

		self::assertArrayNotHasKey('display', $roles[self::$roleTree['role_a']->id]);
		self::assertArrayNotHasKey('display', $roles[self::$roleTree['role_a1']->id]);
		self::assertArrayNotHasKey('display', $roles[self::$roleTree['role_c']->id]);
		self::assertArrayNotHasKey('display', $roles[self::$roleTree['container']->id] ?? []);
	}

	public function testViewTypeRemoved(): void {
		$roles = $this->nestedRoles();

		self::assertNotEmpty($roles);
		foreach ($roles as $id => $role) {
			self::assertArrayNotHasKey('view_type', $role, 'role ' . $id);
		}
	}

	public function testCastSortFollowsTheAdminOrderNotTheId(): void {
		$this->nestedRoles();
		$castA = self::$roleTree['cast_a'];
		$castB = self::$roleTree['cast_b'];
		self::assertLessThan($castB->id, $castA->id, 'cast A is the older page');

		// Admin order: the younger cast B in front of the older cast A.
		\ProcessWire\wire('pages')->sort($castB, 0);

		$response = $this->apiRequest('GET', 'project-roles/' . self::$roleTree['container']->id);

		self::assertSame(200, $response['status'], $response['raw']);
		$casts = $response['json']['casts'];
		self::assertSame(0, $casts[$castB->id]['sort']);
		self::assertSame(1, $casts[$castA->id]['sort']);
	}

	public function testCastSortLeavesOutCastsTheUserMayNotSee(): void {
		$this->nestedRoles();
		$pages = \ProcessWire\wire('pages');
		$castHidden = self::$roleTree['cast_hidden'];
		self::assertTrue($castHidden->isUnpublished(), 'the cast between A and B is unpublished');

		// Admin order: cast A, the unpublished cast, cast B.
		$pages->sort(self::$roleTree['cast_a'], 0);
		$pages->sort($castHidden, 1);
		$pages->sort(self::$roleTree['cast_b'], 2);

		$response = $this->apiRequest('GET', 'project-roles/' . self::$roleTree['container']->id);

		self::assertSame(200, $response['status'], $response['raw']);
		$casts = $response['json']['casts'];
		self::assertArrayNotHasKey($castHidden->id, $casts);
		self::assertSame(0, $casts[self::$roleTree['cast_a']->id]['sort']);
		self::assertSame(1, $casts[self::$roleTree['cast_b']->id]['sort']);
	}

	/**
	 * Roles of the nested fixture project as returned for its roles container.
	 *
	 * @return array<int|string, array<string, mixed>>
	 */
	private function nestedRoles(): array {
		if (self::$roleTree === null) {
			self::$roleTree = Fixtures::createRoleNestedTree();
		}

		$response = $this->apiRequest('GET', 'project-roles/' . self::$roleTree['container']->id);

		self::assertSame(200, $response['status'], $response['raw']);
		$expected = [];
		foreach (self::$roleTree as $page) {
			if (in_array($page->template->name, ['project_role', 'project_roles_container'], true) && $page->closest('template=project')->id === self::$roleTree['project']->id) {
				$expected[] = $page->id;
			}
		}
		self::assertSame($this->sorted($expected), $this->sortedKeys($response['json']['roles']), 'every role of the tree is part of the answer');

		return $response['json']['roles'];
	}

	/**
	 * @return list<int>
	 */
	private function sortedKeys(array $map): array {
		return $this->sorted(array_map('intval', array_keys($map)));
	}

	/**
	 * @return list<int>
	 */
	private function sorted(array $ids): array {
		$ids = array_map('intval', $ids);
		sort($ids);

		return $ids;
	}
}
