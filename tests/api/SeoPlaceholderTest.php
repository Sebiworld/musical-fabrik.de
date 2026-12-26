<?php

declare(strict_types=1);
namespace Tests\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use ProcessWire\Page;
use Tests\Support\ApiTestCase;
use Tests\Support\Fixtures;
use Tests\Support\SiteClient;

use function ProcessWire\wire;

/**
 * Placeholders in the SEO texts of a page, as guests get them: only simple
 * fields of the page itself and the meta title and description of its SEO
 * field are filled in, every other placeholder is removed. Creates its own
 * pages and accounts and removes them afterwards.
 */
final class SeoPlaceholderTest extends ApiTestCase {
	private const USER_NAME = 'test-fixture-seo-placeholder-admin';

	/** @var array<string, Page>|null */
	private static ?array $p = null;

	private static ?SiteClient $admin = null;

	private mixed $previousUser = null;

	protected function setUp(): void {
		parent::setUp();

		$this->previousUser = wire('user');
		wire('users')->setCurrentUser(wire('users')->get('roles=superuser, sort=id'));
		self::$p ??= Fixtures::createSeoPlaceholderTree();
	}

	protected function tearDown(): void {
		if ($this->previousUser !== null) {
			wire('users')->setCurrentUser($this->previousUser);
		}
	}

	public static function tearDownAfterClass(): void {
		$previous = wire('user');
		wire('users')->setCurrentUser(wire('users')->get('roles=superuser, sort=id'));
		try {
			Fixtures::deleteSeoPlaceholderTree();
			Fixtures::deleteUsers(self::USER_NAME);
		} finally {
			self::$p = null;
			self::$admin = null;
			wire('users')->setCurrentUser($previous);
		}
		parent::tearDownAfterClass();
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function removedPlaceholders(): array {
		return [
			'account' => ['project', '{createdUser.email}'],
			'account, second field' => ['project', '{createdUser.pass}'],
			'account without field' => ['project', '{createdUser}'],
			'other pages' => ['project', '{siblings}'],
			'field of other pages' => ['project', '{prev.title}{next.title}'],
			'parent' => ['page', '{parent}'],
			'field of the parent' => ['page', '{parent.title}'],
			'children' => ['project', '{children}'],
			'page reference' => ['project', '{page_reference}'],
			'field of a page reference' => ['project', '{page_reference.title}'],
			'alternatives' => ['project', '{siblings|title}'],
			'alternatives after an empty field' => ['page', '{intro|parent}'],
			'page setting' => ['project', '{path}'],
			'system or access field' => ['page', '{pageaccess_password}'],
			'other value of the SEO field' => ['project', '{seo.opengraph.type}'],
			'nested braces' => ['project', '{created{unknown}User.email}'],
		];
	}

	#[DataProvider('removedPlaceholders')]
	public function testOtherPlaceholdersAreRemoved(string $key, string $placeholder): void {
		$page = Fixtures::setSeoValues(self::$p[$key], [
			'meta_title' => 'Titel ' . $placeholder,
			'meta_description' => 'Anfang ' . $placeholder . ' Ende',
		]);

		$response = $this->apiRequest('GET', 'tpage/' . $page->id);

		self::assertSame(200, $response['status'], substr($response['raw'], 0, 300));
		self::assertSame('Anfang Ende', $response['json']['seo']['description']);
		self::assertSame($this->formatTitle('Titel'), $this->singleSpaces($response['json']['seo']['title']));
		self::assertStringNotContainsString(Fixtures::SEO_PLACEHOLDER_EMAIL, $response['raw']);
		self::assertStringNotContainsString(Fixtures::SEO_PLACEHOLDER_SECRET_TITLE, $response['raw']);
	}

	public function testLinkPreviewHasTheSameTexts(): void {
		$page = Fixtures::setSeoValues(self::$p['project'], [
			'meta_title' => 'Titel {createdUser.email}{siblings}',
			'meta_description' => 'Anfang {createdUser.email}{createdUser.pass}{siblings} Ende',
		]);

		$response = (new SiteClient())->request('/link-preview/?path=' . rawurlencode('/projekte/' . $page->name . '/'));

		self::assertSame(200, $response['status']);
		self::assertStringContainsString('Anfang Ende', $response['raw']);
		self::assertStringNotContainsString(Fixtures::SEO_PLACEHOLDER_EMAIL, $response['raw']);
		self::assertStringNotContainsString(Fixtures::SEO_PLACEHOLDER_SECRET_TITLE, $response['raw']);
	}

	/**
	 * @return array<string, array{string, array<string, string>, string, string}>
	 */
	public static function keptPlaceholders(): array {
		return [
			'defaults of the field' => ['project', [], 'Test Fixture SEO Placeholder Project', 'Eigene Einleitung.'],
			'default with free text' => ['area', [], 'Test Fixture SEO Placeholder Area', 'Eigener Freitext.'],
			'title and intro' => ['project', ['meta_title' => 'Neu: {title}', 'meta_description' => '{title} – {intro}'], 'Neu: Test Fixture SEO Placeholder Project', 'Test Fixture SEO Placeholder Project – Eigene Einleitung.'],
			'free text' => ['area', ['meta_description' => 'Mehr: {freetext}'], 'Test Fixture SEO Placeholder Area', 'Mehr: Eigener Freitext.'],
			'text with braces that is no placeholder' => ['project', ['meta_description' => 'Für {alle, die singen}'], 'Test Fixture SEO Placeholder Project', 'Für {alle, die singen}'],
			'meta title in the description' => ['project', ['meta_title' => 'Eigener Titel', 'meta_description' => 'Zu: {seo.meta.title}'], 'Eigener Titel', null],
		];
	}

	#[DataProvider('keptPlaceholders')]
	public function testOwnFieldsAreFilledIn(string $key, array $values, string $title, ?string $description): void {
		$page = Fixtures::setSeoValues(self::$p[$key], $values);

		$response = $this->apiRequest('GET', 'tpage/' . $page->id);

		self::assertSame(200, $response['status'], substr($response['raw'], 0, 300));
		self::assertSame($this->formatTitle($title), $response['json']['seo']['title']);
		self::assertSame($description ?? 'Zu: ' . $this->formatTitle($title), $response['json']['seo']['description']);
	}

	/**
	 * Values that name themselves or each other. Expected: title, description
	 * (null: the text with the formatted title).
	 *
	 * @return array<string, array{array<string, string>, string, string|null}>
	 */
	public static function valuesThatNameEachOther(): array {
		return [
			'title in the title' => [['meta_title' => 'Titel {seo.meta.title}'], 'Titel', 'Eigene Einleitung.'],
			'description in the description' => [['meta_description' => 'Text {seo.meta.description}'], 'Test Fixture SEO Placeholder Project', 'Text'],
			'both in each other' => [['meta_title' => 'Titel {seo.meta.description}', 'meta_description' => 'Text {seo.meta.title}'], 'Titel', null],
		];
	}

	/**
	 * @param array<string, string> $values
	 */
	#[DataProvider('valuesThatNameEachOther')]
	public function testValuesThatNameEachOtherKeepTheirOtherText(array $values, string $title, ?string $description): void {
		$page = Fixtures::setSeoValues(self::$p['project'], $values);

		$response = $this->apiRequest('GET', 'tpage/' . $page->id);

		self::assertSame(200, $response['status'], substr($response['raw'], 0, 300));
		self::assertSame($this->formatTitle($title), $this->singleSpaces($response['json']['seo']['title']));
		self::assertSame($description ?? 'Text ' . $this->formatTitle($title), $this->singleSpaces($response['json']['seo']['description']));

		// The project can be edited, the form shows the text without the placeholder.
		$form = self::adminClient()->request('/redaktion/page/edit/?id=' . $page->id);
		self::assertSame(200, $form['status']);
		self::assertStringContainsString("id='ProcessPageEdit'", str_replace('"', "'", $form['raw']));
		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="UTF-8">' . $form['raw']);
		$input = $document->getElementById('Inputfield_seo_' . array_key_first($values));
		self::assertNotNull($input, 'The form has the input.');
		self::assertSame(strtok(reset($values), ' '), trim($input->getAttribute('value') . $input->textContent));
	}

	public function testMainImageStaysThePreviewImage(): void {
		foreach ([[], ['opengraph_image' => '{main_image}']] as $values) {
			$page = Fixtures::setSeoValues(self::$p['project'], $values);
			$response = $this->apiRequest('GET', 'tpage/' . $page->id);
			self::assertStringEndsWith('/' . Fixtures::SEO_PLACEHOLDER_IMAGE, (string) $response['json']['seo']['image']);
		}
	}

	private static function adminClient(): SiteClient {
		return self::$admin ??= Fixtures::createAdminClient(self::USER_NAME, ['superuser']);
	}

	private function singleSpaces(string $text): string {
		return (string) preg_replace('/ +/', ' ', $text);
	}

	private function formatTitle(string $title): string {
		return str_replace('{meta_title}', $title, (string) wire('fields')->get('seo')->get('meta_title_format'));
	}
}
