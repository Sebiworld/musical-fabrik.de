<?php

declare(strict_types=1);
namespace Tests\Api;

use ProcessWire\Page;
use ProcessWire\User;
use Tests\Support\AccessTokens;
use Tests\Support\ApiTestCase;
use Tests\Support\Fixtures;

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
