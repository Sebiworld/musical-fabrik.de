<?php

declare(strict_types=1);
namespace Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use ProcessWire\Page;
use Tests\Support\ApiTestCase;
use Tests\Support\Fixtures;

use function ProcessWire\wire;

/**
 * Image sizes of the route `file/{id}` (ImageSizeService), requested as guest: every size the frontend asks for gives
 * an image that is wide enough, and all requests together create a fixed number of scaled files per image. Whether that
 * also holds for the copies as WebP only shows on a server that creates them. Creates its own page with files and
 * removes it afterwards.
 */
final class ImageSizesTest extends ApiTestCase {
	private const WIDTHS = [120, 200, 300, 400, 500, 600, 800, 1000, 1200, 1600, 1920, 2400, 3200, 3840];

	/** Widths of the frontend at single density; it also requests the double of each. */
	private const FRONTEND_WIDTHS = [
		96, 120, 200, 220, 260, 300, 310, 350, 360, 400, 420, 450, 500, 550, 600, 700, 800, 900, 1200, 1536, 1600, 1920,
	];

	/** A server without WebP support answers with the original format. */
	private const WEBP_TYPES = ['image/webp', 'image/jpeg'];

	private static ?Page $page = null;

	protected function setUp(): void {
		parent::setUp();
		self::$page ??= Fixtures::createImageSizesPage();
		$this->removeVariations();
	}

	public static function tearDownAfterClass(): void {
		if (self::$page !== null) {
			Fixtures::deleteImageSizesPage();
			self::$page = null;
		}
		parent::tearDownAfterClass();
	}

	public function testEveryWidthOfTheFrontendGivesAnImageThatIsWideEnough(): void {
		[$originalWidth, $originalHeight] = Fixtures::IMAGE_SIZES_IMAGE_SIZE;
		// Galleries also request 1000 and 2400.
		$widths = array_merge(self::FRONTEND_WIDTHS, array_map(fn (int $width) => $width * 2, self::FRONTEND_WIDTHS), [1000, 2400]);

		foreach (array_unique($widths) as $width) {
			$expected = min(array_filter(self::WIDTHS, fn (int $possible) => $possible >= $width));
			foreach (['' => ['image/jpeg'], '&webp=true' => self::WEBP_TYPES] as $query => $types) {
				$response = $this->request('&width=' . $width . $query . '&v=1.2');

				self::assertSame(200, $response['status'], $width . $query);
				$size = getimagesizefromstring($response['raw']);
				self::assertSame($expected, $size[0], $width . $query);
				self::assertEqualsWithDelta($expected * $originalHeight / $originalWidth, $size[1], 1, $width . $query);
				self::assertContains($size['mime'], $types, $width . $query);
				self::assertSame('public, max-age=31536000, immutable', $response['headers']['cache-control'] ?? null);
			}
		}
	}

	public function testGalleryPreviewKeepsItsHeight(): void {
		$response = $this->request('&height=300');

		self::assertSame(200, $response['status']);
		self::assertSame([3000, 300], array_slice(getimagesizefromstring($response['raw']), 0, 2));
	}

	public function testRequestsCreateAFixedNumberOfScaledFilesPerImage(): void {
		$before = $this->files();
		$widths = array_merge(range(1, 40), range(90, 3840, 75), self::WIDTHS, [3839, 3840]);
		foreach ($widths as $i => $width) {
			$format = ['', '&webp=true', '&webpAdd=true', '&webp=1&webpAdd=1'][$i % 4];
			self::assertSame(200, $this->request('&width=' . $width . $format)['status'], (string) $width);
		}
		foreach (self::WIDTHS as $width) {
			$this->request('&width=' . $width . '&webp=true');
			// The name of a variation stands for its original.
			$this->request('&width=' . ($width - 1), 'test-fixture-sizes.0x300.jpg');
		}
		foreach (['&height=300', '&height=300&webp=true', '&webp=true', ''] as $query) {
			self::assertSame(200, $this->request($query)['status'], $query);
		}

		$created = array_values(array_diff($this->files(), $before));

		$sizes = ['test-fixture-sizes.0x300'];
		foreach (self::WIDTHS as $width) {
			$sizes[] = 'test-fixture-sizes.' . $width . 'x0';
		}
		self::assertEqualsCanonicalizing(array_map(fn (string $size) => $size . '.jpg', $sizes), preg_grep('/\.jpg$/', $created));
		// Copies as WebP: one per size and one of the original, or none on a server without WebP support.
		$copies = preg_grep('/\.jpg$/', $created, PREG_GREP_INVERT);
		self::assertContains(count($copies), [0, count($sizes) + 1], implode(', ', $copies));
		self::assertSame([], array_values(array_diff($copies, ['test-fixture-sizes.webp'], array_map(fn (string $size) => $size . '.webp', $sizes))));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function impossibleSizes(): array {
		return [
			'width above the largest one' => ['width=3841'],
			'huge width' => ['width=2000000000'],
			'another height' => ['height=299'],
			'width and height' => ['width=300&height=300'],
			'maxwidth' => ['maxwidth=300'],
			'maxheight' => ['maxheight=300'],
			'maxwidth next to a width' => ['width=300&maxwidth=200'],
			'crop' => ['width=300&height=300&cropx=1&cropy=1'],
			'only crop' => ['cropx=5'],
			'crop next to a width' => ['width=300&cropy=5'],
		];
	}

	#[DataProvider('impossibleSizes')]
	public function testOtherSizesAreRefusedWithoutAFile(string $query): void {
		$before = $this->files();

		$response = $this->request('&' . $query . '&webp=true');

		self::assertSame(400, $response['status'], substr($response['raw'], 0, 300));
		self::assertSame('bad_request_exception', $response['json']['errorcode'] ?? null);
		self::assertSame($before, $this->files());
	}

	public function testRequestsWithoutAUsableSizeGiveTheOriginal(): void {
		$original = $this->request('');
		self::assertSame(200, $original['status']);
		self::assertSame(Fixtures::IMAGE_SIZES_IMAGE_SIZE, array_slice(getimagesizefromstring($original['raw']), 0, 2));

		foreach (['&width=0', '&width=', '&width=abc', '&height=0&width=0', '&cropx=0'] as $query) {
			$response = $this->request($query);
			self::assertSame(200, $response['status'], $query);
			self::assertSame(sha1($original['raw']), sha1($response['raw']), $query);
		}
	}

	public function testOtherFilesIgnoreTheSize(): void {
		foreach (array_merge(Fixtures::IMAGE_SIZES_FILES, [Fixtures::IMAGE_SIZES_SVG]) as $basename) {
			$plain = $this->request('', $basename);
			self::assertSame(200, $plain['status'], $basename);
			foreach (['&width=333', '&height=300'] as $query) {
				$response = $this->request($query, $basename);
				self::assertSame(200, $response['status'], $basename . $query);
				self::assertSame(sha1($plain['raw']), sha1($response['raw']), $basename . $query);
			}
		}
		foreach (Fixtures::IMAGE_SIZES_FILES as $basename) {
			self::assertSame(200, $this->request('&width=99999&cropx=1&cropy=1', $basename)['status'], $basename);
		}
		self::assertSame(404, $this->request('&width=99999', 'unknown.jpg')['status']);
	}

	public function testAFileAddressWithAnotherSizeCreatesNothing(): void {
		$before = $this->files();
		$url = self::$page->filesManager()->url() . 'test-fixture-sizes.777x0.jpg';

		$response = (new \Tests\Support\SiteClient())->request($url);

		self::assertSame(404, $response['status']);
		self::assertSame($before, $this->files());
	}

	public function testHiddenPagesAnswerImpossibleSizesLikeAnUnknownPage(): void {
		self::$page->of(false);
		self::$page->addStatus(Page::statusUnpublished);
		wire('pages')->save(self::$page, ['quiet' => true]);
		try {
			foreach (['', '&width=333', '&width=99999', '&width=50&height=50&cropx=1&cropy=1'] as $query) {
				$hidden = $this->request($query);
				$unknown = $this->apiRequest('GET', 'file/999999999?file=' . Fixtures::IMAGE_SIZES_IMAGE . $query);
				self::assertSame(404, $hidden['status'], $query);
				self::assertSame([$unknown['status'], $unknown['json']['errorcode'], $unknown['json']['error']], [$hidden['status'], $hidden['json']['errorcode'], $hidden['json']['error']], $query);
			}
		} finally {
			self::$page->removeStatus(Page::statusUnpublished);
			wire('pages')->save(self::$page, ['quiet' => true]);
		}
	}

	/**
	 * @return array{status: int, json: mixed, raw: string, headers: array<string, string>}
	 */
	private function request(string $query, string $basename = Fixtures::IMAGE_SIZES_IMAGE): array {
		return $this->apiRequest('GET', 'file/' . self::$page->id . '?file=' . $basename . $query);
	}

	/**
	 * @return string[] names of all files of the test page, sorted
	 */
	private function files(): array {
		clearstatcache();
		$files = array_values(array_diff(scandir(self::$page->filesManager()->path()), ['.', '..']));
		sort($files);

		return $files;
	}

	private function removeVariations(): void {
		$path = self::$page->filesManager()->path();
		$keep = array_merge([Fixtures::IMAGE_SIZES_IMAGE, Fixtures::IMAGE_SIZES_SVG], Fixtures::IMAGE_SIZES_FILES);
		foreach ($this->files() as $file) {
			if (!in_array($file, $keep, true) && str_starts_with($file, 'test-fixture-sizes.')) {
				unlink($path . $file);
			}
		}
	}
}
