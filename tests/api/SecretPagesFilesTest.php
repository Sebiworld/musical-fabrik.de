<?php

declare(strict_types=1);
namespace Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use ProcessWire\Page;
use ProcessWire\PagefilesManager;
use ProcessWire\User;
use Tests\Support\AccessTokens;
use Tests\Support\ApiTestCase;
use Tests\Support\Fixtures;
use Tests\Support\SiteClient;

use function ProcessWire\wire;

/**
 * Files of pages below a secret project (unpublished, or release time not
 * reached) lie in the secured files directory: their direct URL below
 * /site/assets/files/<id>/ gives guests no file, while the file route still
 * serves users who may see the page. A public project keeps public files.
 * When the release time passes, the first request moves the files back.
 * Creates its own pages and users and removes them afterwards.
 */
final class SecretPagesFilesTest extends ApiTestCase {
	private const USER_PREFIX = 'test-fixture-secret-files-';
	private const SECRET_STATES = ['not_released', 'unpublished'];

	/** @var array<string, Page>|null */
	private static ?array $p = null;

	/** @var array<string, int> */
	private static array $userIds = [];

	protected function setUp(): void {
		parent::setUp();

		if (self::$p === null) {
			wire('users')->setCurrentUser(self::superuser());
			try {
				self::$p = Fixtures::createSecretPagesTree();
				self::$userIds['editor'] = self::newUser('editor', 'redakteur')->id;
				self::$userIds['previewer'] = self::newUser('previewer', 'project-previewer')->id;
			} catch (\Throwable $e) {
				self::cleanUp();
				throw $e;
			}
		}

		// Every test starts with the files of the secret pages in the secured directory.
		wire('pages')->uncacheAll();
		foreach (self::SECRET_STATES as $state) {
			foreach (['_info' => Fixtures::SECRET_IMAGE, '_item' => Fixtures::SECRET_ITEM_IMAGE] as $suffix => $file) {
				$page = self::$p[$state . $suffix];
				PagefilesManager::_path(wire('pages')->get('id=' . $page->id . ', include=all'));
				self::assertFileExists(self::securePath($page) . $file, 'precondition ' . $state . $suffix);
			}
		}
	}

	public static function tearDownAfterClass(): void {
		self::cleanUp();
		parent::tearDownAfterClass();
	}

	public function testGuestsGetNoFileOfASecretProjectByItsDirectUrl(): void {
		foreach (self::SECRET_STATES as $state) {
			foreach (['_info' => Fixtures::SECRET_IMAGE, '_item' => Fixtures::SECRET_ITEM_IMAGE] as $suffix => $file) {
				$page = self::$p[$state . $suffix];
				self::assertFileExists(self::securePath($page) . $file, 'The file must be in the secured directory: ' . $state . $suffix);

				$response = $this->fileRequest($page->id . '/' . $file);
				self::assertSame(404, $response['status'], 'direct URL ' . $state . $suffix);
				self::assertStringNotContainsString('image/', $response['type'], 'direct URL ' . $state . $suffix);
			}
		}

		// Control: files of a public project stay public.
		foreach (['_info' => Fixtures::SECRET_IMAGE, '_item' => Fixtures::SECRET_ITEM_IMAGE] as $suffix => $file) {
			$response = $this->fileRequest(self::$p['public' . $suffix]->id . '/' . $file);
			self::assertSame(200, $response['status'], 'direct URL public' . $suffix);
			self::assertStringStartsWith('image/', $response['type'], 'direct URL public' . $suffix);
		}
	}

	/**
	 * Every request gets the same answer.
	 */
	public function testRepeatedGuestRequestsGetNoFileOfASecretProject(): void {
		foreach (self::SECRET_STATES as $state) {
			$page = self::$p[$state . '_info'];

			foreach ([Fixtures::SECRET_IMAGE, Fixtures::SECRET_IMAGE, 'test-fixture-unknown.jpg', Fixtures::SECRET_IMAGE] as $index => $file) {
				$response = $this->fileRequest($page->id . '/' . $file);
				self::assertSame(404, $response['status'], $state . ' request ' . $index);
				self::assertStringNotContainsString('image/', $response['type'], $state . ' request ' . $index);
			}
			self::assertOnlySecured($page, $state);
		}

		// Control: the files of a public project stay available.
		$page = self::$p['public_info'];
		foreach (['first', 'second', 'third'] as $request) {
			$response = $this->fileRequest($page->id . '/' . Fixtures::SECRET_IMAGE);
			self::assertSame(200, $response['status'], 'public, ' . $request . ' request');
			self::assertStringStartsWith('image/', $response['type'], 'public, ' . $request . ' request');
		}
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function secretFiles(): array {
		return [
			'page of a project that is not released' => ['not_released_info', Fixtures::SECRET_IMAGE],
			'content item of a project that is not released' => ['not_released_item', Fixtures::SECRET_ITEM_IMAGE],
			'page of an unpublished project' => ['unpublished_info', Fixtures::SECRET_IMAGE],
			'content item of an unpublished project' => ['unpublished_item', Fixtures::SECRET_ITEM_IMAGE],
		];
	}

	/**
	 * The files stay in the secured directory. The modification time of the
	 * files directory tells whether something was moved.
	 */
	#[DataProvider('secretFiles')]
	public function testFilesOfASecretProjectStaySecured(string $key, string $file): void {
		$files = rtrim(wire('config')->paths->files, '/');
		$before = time() - 3600;
		self::assertTrue(touch($files, $before));

		$response = $this->fileRequest(self::$p[$key]->id . '/' . $file);

		clearstatcache();
		self::assertSame(404, $response['status']);
		self::assertSame($before, filemtime($files), 'A files directory was moved.');
		self::assertOnlySecured(self::$p[$key], $key);
	}

	#[DataProvider('secretFiles')]
	public function testManyGuestRequestsGetNoFileOfASecretProject(string $key, string $file): void {
		$responses = $this->parallelFileRequests(self::$p[$key]->id . '/' . $file, 30);

		self::assertSame([404 => 30], array_count_values(array_column($responses, 'status')));
		self::assertSame([], array_filter($responses, fn (array $response) => str_starts_with($response['type'], 'image/')));
		self::assertOnlySecured(self::$p[$key], $key);
	}

	public function testLoggedInUsersWhoMaySeeThePageGetTheFileByItsDirectUrl(): void {
		$previewer = $this->loggedInClient('previewer');
		$editor = $this->loggedInClient('editor');

		foreach (self::SECRET_STATES as $state) {
			$page = self::$p[$state . '_info'];
			$path = '/site/assets/files/' . $page->id . '/' . Fixtures::SECRET_IMAGE;

			$response = $previewer->request($path);
			self::assertSame(200, $response['status'], 'previewer ' . $state);
			self::assertStringStartsWith('image/', $response['type'], 'previewer ' . $state);

			$response = $editor->request($path);
			self::assertSame(404, $response['status'], 'editor ' . $state);
			self::assertStringNotContainsString('image/', $response['type'], 'editor ' . $state);

			self::assertOnlySecured($page, $state);
		}
	}

	public function testTheFileRouteServesUsersWhoMaySeeThePage(): void {
		foreach (self::SECRET_STATES as $state) {
			$path = 'file/' . self::$p[$state . '_info']->id . '?file=' . Fixtures::SECRET_IMAGE . '&v=abc123';

			foreach ($this->viewers(['guest', 'editor']) as $who => $headers) {
				$response = $this->apiRequest('GET', $path, $headers);
				self::assertSame(404, $response['status'], $who . ' ' . $state);
			}
			foreach ($this->viewers(['superuser', 'previewer']) as $who => $headers) {
				$response = $this->apiRequest('GET', $path, $headers);
				self::assertSame(200, $response['status'], $who . ' ' . $state . ': ' . substr($response['raw'], 0, 300));
				self::assertStringStartsWith('image/', $response['headers']['content-type'] ?? '', $who . ' ' . $state);
			}
		}
	}

	public function testFilesBecomePublicWhenTheReleaseTimePasses(): void {
		$project = self::$p['not_released'];
		$info = self::$p['not_released_info'];
		self::setReleaseStartInDatabase($project, time() - 3600);
		try {
			self::assertFileExists(self::securePath($info) . Fixtures::SECRET_IMAGE, 'Nothing moves the files before the first request.');

			$response = $this->fileRequest($info->id . '/' . Fixtures::SECRET_IMAGE);
			self::assertSame(200, $response['status'], 'direct URL after the release time');
			self::assertStringStartsWith('image/', $response['type']);
			self::assertFileExists(self::publicPath($info) . Fixtures::SECRET_IMAGE, 'The request moves the files back.');
		} finally {
			self::setReleaseStartInDatabase($project, 4102444800);
			$previous = wire('user');
			wire('users')->setCurrentUser(self::superuser());
			try {
				$project = wire('pages')->get('id=' . $project->id . ', include=all');
				$project->of(false);
				wire('pages')->save($project, ['quiet' => true]);
			} finally {
				wire('users')->setCurrentUser($previous);
			}
		}

		// Saving the project moves the files of its pages back into the secured directory.
		self::assertFileExists(self::securePath($info) . Fixtures::SECRET_IMAGE);
		self::assertSame(404, $this->fileRequest($info->id . '/' . Fixtures::SECRET_IMAGE)['status']);
	}

	/**
	 * GET of /site/assets/files/<path> on the test server, as a guest,
	 * following redirects.
	 *
	 * @return array{status: int, type: string}
	 */
	private function fileRequest(string $path): array {
		$base = preg_replace('#/api/?$#', '/', getenv('MF_TEST_API_URL') ?: 'https://127.0.0.1:8001/api/');
		$ch = curl_init($base . 'site/assets/files/' . $path);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS => 3,
			CURLOPT_SSL_VERIFYPEER => false,
			CURLOPT_SSL_VERIFYHOST => false,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => 30,
		]);
		curl_exec($ch);
		$result = ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'type' => (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE)];
		curl_close($ch);

		return $result;
	}

	/**
	 * Several guest requests for the same file.
	 *
	 * @return array<int, array{status: int, type: string}>
	 */
	private function parallelFileRequests(string $path, int $count): array {
		$multi = curl_multi_init();
		$handles = [];
		for ($i = 0; $i < $count; $i++) {
			$handles[$i] = curl_init(SiteClient::siteUrl() . '/site/assets/files/' . $path);
			curl_setopt_array($handles[$i], [
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_SSL_VERIFYPEER => false,
				CURLOPT_SSL_VERIFYHOST => false,
				CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_TIMEOUT => 60,
				CURLOPT_FRESH_CONNECT => true,
				CURLOPT_FORBID_REUSE => true,
			]);
			curl_multi_add_handle($multi, $handles[$i]);
		}
		do {
			$result = curl_multi_exec($multi, $running);
			if ($running) {
				curl_multi_select($multi, 1.0);
			}
		} while ($running && $result === CURLM_OK);

		$responses = [];
		foreach ($handles as $i => $handle) {
			$responses[$i] = ['status' => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE), 'type' => (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE)];
			curl_multi_remove_handle($multi, $handle);
			curl_close($handle);
		}
		curl_multi_close($multi);

		return $responses;
	}

	/**
	 * A client with a session of the test user (key of $userIds).
	 */
	private function loggedInClient(string $key): SiteClient {
		$password = bin2hex(random_bytes(16));
		$previous = wire('user');
		wire('users')->setCurrentUser(self::superuser());
		try {
			$user = wire('users')->get('id=' . self::$userIds[$key]);
			$user->of(false);
			$user->pass = $password;
			wire('users')->save($user);
		} finally {
			wire('users')->setCurrentUser($previous);
		}
		$client = new SiteClient();
		$client->login($user->name, $password);

		return $client;
	}

	private static function assertOnlySecured(Page $page, string $message): void {
		clearstatcache();
		self::assertDirectoryExists(self::securePath($page), $message);
		self::assertDirectoryDoesNotExist(self::publicPath($page), $message);
	}

	private static function publicPath(Page $page): string {
		return wire('config')->paths->files . $page->id . '/';
	}

	private static function securePath(Page $page): string {
		return wire('config')->paths->files . wire('config')->pagefileSecurePathPrefix . $page->id . '/';
	}

	/**
	 * Changes the release start in the database only, like time passing: no
	 * hook of a page save runs.
	 */
	private static function setReleaseStartInDatabase(Page $project, int $time): void {
		$statement = wire('database')->prepare('UPDATE field_releasetime_start SET data=:data WHERE pages_id=:id');
		$statement->execute([':data' => date('Y-m-d H:i:s', $time), ':id' => $project->id]);
		self::assertSame(1, $statement->rowCount(), 'release start of ' . $project->id);
		wire('pages')->uncacheAll();
		wire('secretPages')->clearCache();
	}

	/**
	 * Request headers by viewer: guest (API key only), editor (role
	 * redakteur), previewer (role project-previewer), superuser.
	 *
	 * @param string[] $who
	 * @return array<string, string[]>
	 */
	private function viewers(array $who): array {
		$headers = [];
		foreach ($who as $key) {
			$headers[$key] = match ($key) {
				'guest' => [],
				'superuser' => [AccessTokens::authorizationHeader(AccessTokens::superuserId())],
				default => [AccessTokens::authorizationHeader(self::$userIds[$key])],
			};
		}

		return $headers;
	}

	private static function superuser(): User {
		$user = wire('users')->get('roles=superuser, sort=id');
		if (!$user->id) {
			throw new \RuntimeException('The test needs a superuser.');
		}

		return $user;
	}

	private static function newUser(string $suffix, string $role): User {
		if (!wire('roles')->get($role)->id) {
			throw new \RuntimeException('Role ' . $role . ' not found.');
		}
		$users = wire('users');
		foreach ($users->find('name=' . self::USER_PREFIX . $suffix . ', include=all') as $existing) {
			$users->delete($existing);
		}
		$user = $users->add(self::USER_PREFIX . $suffix);
		$user->of(false);
		$user->addRole($role);
		$users->save($user);

		return $users->get('id=' . $user->id);
	}

	private static function cleanUp(): void {
		wire('users')->setCurrentUser(self::superuser());
		Fixtures::deleteSecretPagesTree();
		foreach (wire('users')->find('name^=' . self::USER_PREFIX . ', include=all') as $user) {
			wire('users')->delete($user);
		}
		AccessTokens::deleteAll();
		self::$p = null;
		self::$userIds = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}
}
