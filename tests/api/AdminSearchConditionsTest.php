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
 * Own conditions in the searches of the admin (Lister, page search) are about
 * pages only, over HTTP: for everybody but superusers, the answer depends
 * neither on API variables or types of fields nor on the data of an account.
 * The preview of the filters counts pages for superusers only. Pages can still
 * be found by their author, and users who manage accounts find accounts by mail
 * address. Creates its own pages and users and removes them afterwards.
 */
final class AdminSearchConditionsTest extends ApiTestCase {
	private const USER_PREFIX = 'test-fixture-conditions-';
	private const LISTER_PATH = '/redaktion/page/lister/';
	private const USERS_PATH = '/redaktion/access/users/';
	private const AJAX = ['X-Requested-With: XMLHttpRequest'];

	/** Data of the test account: values and other values, by field and column. */
	private const ACCOUNT_DATA = [
		'email.data' => ['mmm@example.test', 'xxx@example.test'],
		'contact_email.data' => ['mmm@example.test', 'xxx@example.test'],
		'nickname.data' => ['Mmm', 'Xxx'],
		'short_description.data' => ['Mmm', 'Xxx'],
		'birthdate.data' => ['2000-01-01 00:00:00', '1950-01-01 00:00:00'],
		'pass.data' => ['mmm', 'xxx'],
		'pass.salt' => ['mmm', 'xxx'],
	];

	/** @var array<string, Page>|null */
	private static ?array $p = null;

	/** @var array<string, SiteClient> */
	private static array $clients = [];

	protected function setUp(): void {
		parent::setUp();

		wire('users')->setCurrentUser(wire('users')->get('roles=superuser, sort=id'));
		if (self::$p === null) {
			try {
				Fixtures::deleteUsers(self::USER_PREFIX);
				self::$p = Fixtures::createSecretPagesTree();
				foreach (['editor' => ['redakteur'], 'previewer' => ['redakteur', 'project-previewer'], 'manager' => ['admin'], 'superuser' => ['superuser']] as $who => $roles) {
					self::$clients[$who] = Fixtures::createAdminClient(self::USER_PREFIX . $who, $roles);
					// The Lister prepares the filters in the session.
					self::assertSame(200, self::$clients[$who]->request(self::LISTER_PATH)['status'], $who);
				}
				$account = wire('users')->add(self::USER_PREFIX . 'account');
				$account->of(false);
				$account->pass = bin2hex(random_bytes(16));
				$account->first_name = 'Conditions';
				$account->last_name = 'Fixture';
				wire('users')->save($account);
				self::$p['account'] = $account;
				self::$p['public']->of(false);
				self::$p['public']->short_description = 'Conditions Fixture';
				self::$p['public']->save();
				Fixtures::addStoredReference(self::$p['public_article'], 'authors', $account);
				Fixtures::addStoredReference(self::$p['public_portrait'], 'user_accounts', $account);
				// ProcessWire limits the time when it compiles a changed file.
				set_time_limit(0);
			} catch (\Throwable $e) {
				self::cleanUp();
				throw $e;
			}
		}
	}

	protected function tearDown(): void {
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
		parent::tearDown();
	}

	public static function tearDownAfterClass(): void {
		self::cleanUp();
		parent::tearDownAfterClass();
	}

	/**
	 * Conditions that are no conditions about a page, as pair: true and false.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function variables(): array {
		return [
			'setting' => ['id={article}, config.adminRootPageID=2', 'id={article}, config.adminRootPageID=3'],
			'setting, other value' => ['id={article}, config.adminRootPageID!=3', 'id={article}, config.adminRootPageID!=2'],
			'setting, negated' => ['id={article}, !config.adminRootPageID=3', 'id={article}, !config.adminRootPageID=2'],
			'setting, alternatives' => ['id={article}, (config.adminRootPageID=2), (id=99999999)', 'id={article}, (config.adminRootPageID=3), (id=99999999)'],
			'setting, of a reference' => ['id={article}, authors.config.adminRootPageID=2', 'id={article}, authors.config.adminRootPageID=3'],
			'user' => ['id={article}, user.template=user', 'id={article}, user.template=home'],
			'user, page of the user' => ['id={article}, user.template.name=user', 'id={article}, user.template.name=qqq'],
			'other variable' => ['id={article}, page.id!=0', 'id={article}, page.id=0'],
			'variable without property' => ['id={article}, user!=0', 'id={article}, user=0'],
		];
	}

	#[DataProvider('variables')]
	public function testConditionsAreAboutPagesOnly(string $first, string $second): void {
		foreach (['editor', 'previewer'] as $who) {
			$this->assertNoPreview($who, $first);
			$this->assertNoPreview($who, $second);
			self::assertSame($this->lister($who, $this->fill($second)), $this->lister($who, $this->fill($first)), $who . ', Lister');
			$names = ['.' => '-', '!=' => '!=', ', ' => '&'];
			self::assertSame($this->pageSearch($who, strtr($this->fill($second), $names)), $this->pageSearch($who, strtr($this->fill($first), $names)), $who . ', page search');
		}
	}

	/**
	 * Conditions about the type of a field ({type}), in every place a
	 * condition can stand.
	 *
	 * @return array<string, array{string}>
	 */
	public static function fieldTypes(): array {
		return [
			'type' => ['id={article}, {type}%=x'],
			'type, negated' => ['id={article}, !{type}=x'],
			'type and derived types' => ['id={article}, {type}.extends%=x'],
			'type, by field' => ['id={article}, {type}.fields%=x'],
			'type, part' => ['id={article}, {type}.data%=x'],
			'one of two' => ['id={article}, {type}|title%=x'],
			'one of two, second' => ['id={article}, title|{type}%=x'],
			'alternatives' => ['id={article}, ({type}%=x), (id=99999999)'],
			'named alternatives' => ['id={article}, a=({type}%=x), a=(id=99999999)'],
			'in brackets' => ['id={article}, authors=[{type}%=x]'],
			'custom' => ['id={article}, _custom="{type}%=x"'],
			'custom, nested' => ['id={article}, _custom="({type}%=x), (id=99999999)"'],
			'of a reference' => ['id={article}, authors.{type}%=x'],
			'of a reference of a reference' => ['id={article}, authors.roles.{type}%=x'],
			'of the parent' => ['id={article}, parent.{type}%=x'],
			'in brackets, alternatives' => ['id={article}, authors=[({type}%=x), (id>0)]'],
			'in brackets in brackets' => ['id={article}, parent=[children=[{type}%=x]]'],
			'after a text with a word of the Lister' => ['id={article}, title="sort=a", name="{type}=x, b="'],
			'order' => ['id={article}, sort={type}'],
			'order, descending' => ['id={article}, sort=-{type}.data'],
		];
	}

	/**
	 * A condition about a type of fields is answered like one about a field
	 * that does not exist, and the installed modules stay the same.
	 */
	#[DataProvider('fieldTypes')]
	public function testTypesOfFieldsAreNoConditions(string $condition): void {
		$stored = Fixtures::storedModules();
		$modules = fn (): array => array_column(Fixtures::storedModules()['modules'], 'class', 'id');
		$before = $modules();
		self::assertNotContains('FieldtypeDecimal', $before);
		try {
			foreach (['editor' => ['FieldtypeText', 'fieldtypetext', 'FieldtypeDecimal'], 'manager' => ['FieldtypeText']] as $who => $types) {
				$answers = function (string $name) use ($who, $condition): array {
					$filled = $this->fill(str_replace('{type}', $name, $condition));

					return [
						'preview' => str_replace($name, '{type}', (string) $this->preview($who, $filled)),
						'Lister' => $this->listerText($who, $filled, 'name', $name),
						'stored filters' => $this->listerText($who, null, 'name', $name),
						'order of the Lister' => $this->listerText($who, 'template=article|project, limit=50', $name, $name),
						'order of the Lister, descending' => $this->listerText($who, 'template=article|project, limit=50', "-$name.data", $name),
						'stored order' => $this->listerText($who, 'template=article|project, limit=50', null, $name),
						'page search' => $this->pageSearch($who, str_replace(', ', '&', $filled)),
					];
				};
				$expected = $answers('nosuchfield');
				foreach ($types as $type) {
					self::assertSame($expected, $answers($type), "$who, $type");
					self::assertSame($before, $modules(), "$who, $type, installed modules");
				}
			}
		} finally {
			Fixtures::restoreModules($stored);
		}
	}

	/**
	 * The filters of a bookmark are answered like filters of the user.
	 */
	public function testTypesOfFieldsInABookmarkAreNoConditions(): void {
		$stored = Fixtures::storedModules();
		$modules = fn (): array => array_column(Fixtures::storedModules()['modules'], 'class', 'id');
		$before = $modules();
		try {
			$answers = [];
			foreach (['nosuchfield', 'FieldtypeText', 'FieldtypeDecimal'] as $name) {
				$settings = wire('modules')->getConfig('ProcessPageLister');
				$settings['bookmarks']['_' . wire('pages')->get('/redaktion/page/lister/')->id] = [
					1 => ['title' => 'Test Fixture', 'selector' => $this->fill("id={article}, $name%=x"), 'sort' => 'name', 'columns' => ['title']],
					2 => ['title' => 'Test Fixture', 'selector' => 'template=article, limit=50', 'sort' => "-$name", 'columns' => ['title']],
				];
				wire('modules')->saveConfig('ProcessPageLister', $settings);
				foreach ([1, 2] as $id) {
					$page = self::$clients['editor']->request(self::LISTER_PATH . '?bookmark=' . $id);
					self::assertSame(200, $page['status']);
					self::assertStringContainsString('Test Fixture', $page['raw'], 'The bookmark is not active.');
					$answers[$name][$id] = $this->listerText('editor', null, null, $name);
				}
				self::assertSame($before, $modules(), "$name, installed modules");
			}
			self::assertStringContainsString('{type}', $answers['nosuchfield'][1]);
			self::assertSame($answers['nosuchfield'], $answers['FieldtypeText']);
			self::assertSame($answers['nosuchfield'], $answers['FieldtypeDecimal']);
		} finally {
			Fixtures::restoreModules($stored);
		}
	}

	/**
	 * The name stays as the user wrote it, in the stored filters as well.
	 */
	public function testFiltersWithATypeOfFieldsStayAsWritten(): void {
		$stored = Fixtures::storedModules();
		try {
			$condition = $this->fill('id={article}, FieldtypeText%=x, title%=unknownFieldtype');
			$answer = $this->listerText('editor', $condition, 'FieldtypeText');
			self::assertStringContainsString('FieldtypeText', $answer);
			self::assertStringNotContainsString('unknownFieldtypeText', $answer);

			$page = html_entity_decode(self::$clients['editor']->request(self::LISTER_PATH)['raw']);
			self::assertStringContainsString('title%=unknownFieldtype', $page);
			self::assertStringNotContainsString('unknownFieldtypeText', $page);
		} finally {
			Fixtures::restoreModules($stored);
		}
	}

	/**
	 * Control: superusers search by the type of a field as before.
	 */
	public function testSuperusersSearchByTheTypeOfAField(): void {
		$condition = $this->fill('id={article}, FieldtypePage=' . self::$p['account']->id);
		self::assertSame(1, $this->preview('superuser', $condition));
		self::assertSame([self::$p['public_article']->id], $this->lister('superuser', $condition));
		$this->assertNoPreview('editor', $condition);
		self::assertSame([], $this->lister('editor', $condition));
		self::assertStringContainsString('FieldtypePage', $this->listerText('editor', $condition, 'name'));
	}

	/**
	 * Users who manage accounts search them by mail address, not by password.
	 */
	public function testAccountManagersFindAccountsByMail(): void {
		$passwords = ['pass^=mm', 'pass=mmm', 'pass!=mmm', '!pass=mmm', 'pass<p', 'pass>p', 'pass.salt^=mm', 'pass.salt=mmm', 'pass.salt!=mmm', 'pass|email^=mm, email^=qqq'];
		$answers = [];
		foreach ([1, 0] as $variant) {
			$this->storeAccountData($variant);
			foreach ($passwords as $condition) {
				$answers[$variant]["accounts: $condition"] = $this->findsAccount('manager', $condition);
				$answers[$variant]["accounts, order: $condition"] = $this->lister('manager', $this->fill('id={article}, authors.' . $condition));
			}
			foreach (['authors.pass', '-authors.pass'] as $sort) {
				$answers[$variant]["order: $sort"] = $this->lister('manager', 'template=article, limit=50', $sort);
			}
			foreach (['pass', '-pass'] as $sort) {
				$answers[$variant]["accounts, order: $sort"] = $this->accountList('manager', 'name^=' . self::USER_PREFIX, $sort);
			}
		}
		self::assertSame($answers[0], $answers[1], 'conditions about passwords');
		self::assertTrue($this->findsAccount('manager', 'name^=' . self::USER_PREFIX));

		foreach (['email=mmm@example.test', 'email^=mmm', 'email%=mm@example', 'contact_email=mmm@example.test'] as $condition) {
			self::assertTrue($this->findsAccount('manager', $condition), $condition);
			self::assertFalse($this->findsAccount('manager', str_replace('mm', 'qq', $condition)), $condition);
			self::assertFalse($this->findsAccount('editor', $condition), 'editor, ' . $condition);
		}
		// Accounts are no pages these users may view: only superusers find other
		// pages by the data of an account.
		$condition = $this->fill('id={article}, authors.email^=mmm');
		foreach (['manager', 'editor'] as $who) {
			$this->assertNoPreview($who, $condition);
			self::assertSame([], $this->lister($who, $condition), $who);
		}
		self::assertSame(1, $this->preview('superuser', $condition));
		self::assertSame([self::$p['public_article']->id], $this->lister('superuser', $condition));
	}

	/**
	 * Asks for every condition and order twice, with different data in the
	 * account: the answers are the same.
	 */
	public function testAnswersDoNotDependOnTheDataOfAnAccount(): void {
		$conditions = [];
		foreach (['id={article}, authors', 'id={portrait}, user_accounts'] as $field) {
			foreach (['email', 'contact_email', 'nickname', 'short_description', 'birthdate', 'pass', 'pass.salt'] as $subfield) {
				$value = $subfield === 'birthdate' ? '1980-01-01' : 'p';
				foreach (['<', '<=', '>', '>='] as $operator) {
					$conditions[] = "$field.$subfield$operator\"$value\"";
				}
				if ($subfield === 'birthdate') {
					continue;
				}
				$whole = str_contains($subfield, 'email') ? 'mmm@example.test' : 'mmm';
				foreach (["$field.$subfield=\"$whole\"", "$field.$subfield!=\"$whole\"", str_replace(', ', ', !', $field) . ".$subfield=\"$whole\"", "$field.$subfield^=\"mm\"", "$field.$subfield%=\"mm\"", "$field.$subfield^=\"mm\", include=all"] as $condition) {
					$conditions[] = $condition;
				}
			}
		}
		$conditions[] = 'id={article}, (authors.email^=mm), (id=99999999)';
		$conditions[] = 'id={article}, (authors.nickname=mmm), (id=99999999)';
		$sorts = ['authors.email', '-authors.email', 'authors.pass', '-authors.pass', 'authors.nickname', '-authors.birthdate', '-authors.short_description', 'authors.contact_email'];

		$answers = [];
		foreach ([0, 1] as $variant) {
			$this->storeAccountData($variant);
			foreach (['editor', 'previewer', 'superuser'] as $who) {
				foreach ($conditions as $number => $condition) {
					if ($who === 'superuser') {
						$answers[$who][$variant]["preview: $condition"] = $this->preview($who, $this->fill($condition));
					} elseif ($number % 10 === 0) {
						$this->assertNoPreview($who, $condition);
					}
				}
				foreach ($who === 'superuser' ? array_slice($conditions, 0, 24) : $conditions as $condition) {
					$answers[$who][$variant]["Lister: $condition"] = $this->lister($who, $this->fill($condition));
				}
				foreach (['id={article}&authors-email^=mm', 'id={article}&authors-email=mmm@example.test', 'id={portrait}&user_accounts-email^=mm', 'id={article}&authors-nickname=mmm'] as $query) {
					$answers[$who][$variant]["page search: $query"] = $this->pageSearch($who, $this->fill($query));
				}
				foreach ($sorts as $sort) {
					$answers[$who][$variant]["order: $sort"] = $this->lister($who, 'template=article, limit=50', $sort);
				}
			}
		}

		$different = fn (string $who): array => array_keys(array_filter($answers[$who][0], fn ($answer, $key) => $answer !== $answers[$who][1][$key], ARRAY_FILTER_USE_BOTH));
		self::assertSame([], $different('editor'), 'editor');
		self::assertSame([], $different('previewer'), 'previewer');
		// Control: superusers search accounts as before.
		self::assertContains('preview: id={article}, authors.email^="mm"', $different('superuser'));
		self::assertContains('Lister: id={article}, authors.email^="mm"', $different('superuser'));
		self::assertContains('order: -authors.email', $different('superuser'));
	}

	/**
	 * Pages are found by their author. Data of the author, also the name, is a
	 * condition about an account, which only superusers may view.
	 */
	public function testConditionsAboutTheAuthorOfAPageStay(): void {
		$article = [self::$p['public_article']->id];
		foreach (['editor', 'previewer', 'superuser'] as $who) {
			$conditions = [
				'authors=' . self::$p['account']->id => $article,
				'authors=' . self::$p['account']->name => $article,
				'authors.count=1' => $article,
				'authors!=""' => $article,
				'authors=99999999' => [],
			];
			foreach (['authors.name^=' . self::$p['account']->name, 'authors.first_name=Conditions', 'authors.last_name%=Fixture'] as $condition) {
				$conditions[$condition] = $who === 'superuser' ? $article : [];
			}
			foreach ($conditions as $condition => $found) {
				$this->assertPreview($who, $this->fill('id={article}, ' . $condition), count($found));
				self::assertSame($found, $this->lister($who, $this->fill('id={article}, ' . $condition)), $who . ', Lister, ' . $condition);
			}
			// A field that accounts and pages have
			foreach (['Conditions' => [self::$p['public']->id], 'Something' => []] as $text => $found) {
				$condition = 'id=' . self::$p['public']->id . ', short_description%="' . $text . '"';
				$this->assertPreview($who, $condition, count($found));
				self::assertSame($found, $this->lister($who, $condition), $who . ', description of a project, ' . $text);
			}
		}
	}

	public function testSuperusersFindAccountsByMailInTheUserList(): void {
		$this->storeAccountData(0);
		foreach (['mmm@example.test' => true, 'qqq@example.test' => false] as $mail => $found) {
			self::assertSame($found, $this->findsAccount('superuser', 'email=' . $mail), $mail);
		}
	}

	/**
	 * Whether the user list shows the test account for a condition.
	 */
	private function findsAccount(string $who, string $condition): bool {
		return in_array((int) self::$p['account']->id, $this->accountList($who, $condition), true);
	}

	/**
	 * Ids of the accounts the user list shows, in their order.
	 *
	 * @return int[]
	 */
	private function accountList(string $who, string $condition, string $sort = 'name'): array {
		self::$clients[$who]->request(self::USERS_PATH);
		$list = self::$clients[$who]->request(self::USERS_PATH, self::AJAX, http_build_query(['render_results' => 1, 'filters' => $condition, 'sort' => $sort, 'columns' => ['name'], 'reset_total' => 1]));
		preg_match_all('/id=[\'"]page(\d+)[\'"]/', $list['raw'], $ids);

		return array_map('intval', array_values(array_unique($ids[1])));
	}

	private function storeAccountData(int $variant): void {
		$database = wire('database');
		foreach (self::ACCOUNT_DATA as $name => $values) {
			[$field, $column] = explode('.', $name);
			$table = 'field_' . $field;
			$id = (int) self::$p['account']->id;
			if (!$database->query("SELECT COUNT(*) FROM `$table` WHERE pages_id=$id")->fetchColumn()) {
				$database->prepare("INSERT INTO `$table` (pages_id, data) VALUES ($id, :value)")->execute([':value' => $values[$variant]]);
			}
			$database->prepare("UPDATE `$table` SET `$column`=:value WHERE pages_id=$id")->execute([':value' => $values[$variant]]);
		}
	}

	private function fill(string $condition): string {
		return strtr($condition, ['{article}' => self::$p['public_article']->id, '{portrait}' => self::$p['public_portrait']->id]);
	}

	/**
	 * The preview counts pages for superusers and tells other users nothing.
	 */
	private function assertPreview(string $who, string $condition, int $count): void {
		if ($who === 'superuser') {
			self::assertSame($count, $this->preview($who, $condition), $who . ', preview, ' . $condition);
		} else {
			$this->assertNoPreview($who, $condition);
		}
	}

	/**
	 * The preview gives the same answer without a number for every condition.
	 */
	private function assertNoPreview(string $who, string $condition): void {
		$answer = $this->preview($who, $this->fill($condition));
		self::assertIsString($answer, $who . ', preview, ' . $condition);
		self::assertDoesNotMatchRegularExpression('/\d/', $answer, $who . ', preview, ' . $condition);
		self::assertSame($this->preview($who, 'id=99999999'), $answer, $who . ', preview, ' . $condition);
	}

	/**
	 * Text of the preview: number of matches or an error, without names of the condition.
	 */
	private function preview(string $who, string $condition): int|string {
		$response = self::$clients[$who]->request(self::LISTER_PATH . '?InputfieldSelector=test&name=filters', self::AJAX, http_build_query(['selector' => $condition]));
		self::assertSame(200, $response['status'], $who . ', ' . $condition);
		$text = trim(strip_tags($response['raw']));

		return preg_match('/(\d+) (?:pages?|Seiten?)\b/', $text, $match) ? (int) $match[1] : trim(str_replace($condition, '', html_entity_decode($text)));
	}

	/**
	 * Ids of the pages the Lister shows, in their order.
	 *
	 * @return int[]
	 */
	private function lister(string $who, string $condition, string $sort = 'name'): array {
		$response = self::$clients[$who]->request(
			self::LISTER_PATH,
			self::AJAX,
			http_build_query(['render_results' => 1, 'filters' => $condition, 'sort' => $sort, 'columns' => ['title', 'template'], 'reset_total' => 1])
		);
		self::assertSame(200, $response['status'], $who . ', ' . $condition);
		preg_match_all('/id=[\'"]page(\d+)[\'"]/', $response['raw'], $ids);

		return array_map('intval', array_values(array_unique($ids[1])));
	}

	/**
	 * Whole answer of the Lister without the security token, with a placeholder
	 * for a name. Without filters or order it uses the stored ones.
	 */
	private function listerText(string $who, ?string $condition, ?string $sort, string $name = ''): string {
		$response = self::$clients[$who]->request(
			self::LISTER_PATH,
			self::AJAX,
			http_build_query(['render_results' => 1, 'columns' => ['title', 'template'], 'reset_total' => 1] + ($condition === null ? [] : ['filters' => $condition]) + ($sort === null ? [] : ['sort' => $sort]))
		);
		self::assertSame(200, $response['status'], $who . ', ' . $condition);
		self::assertStringContainsString('lister_headline', $response['raw'], $who . ', ' . $condition);
		$text = (string) preg_replace("/<input[^>]*name='TOKEN[^>]*>/", '', $response['raw']);

		return $name === '' ? $text : str_replace($name, '{type}', $text);
	}

	/**
	 * Ids the page search finds.
	 *
	 * @return array{int, string}
	 */
	private function pageSearch(string $who, string $query): array {
		$response = self::$clients[$who]->request('/redaktion/page/search/for?' . str_replace(['"', ' ', '<', '>'], ['%22', '%20', '%3C', '%3E'], $query), self::AJAX);
		self::assertSame(200, $response['status'], $who . ', ' . $query);
		$json = json_decode($response['raw'], true);

		return [(int) ($json['total'] ?? -1), implode(',', array_column($json['matches'] ?? [], 'id'))];
	}

	private static function cleanUp(): void {
		wire('users')->setCurrentUser(wire('users')->get('roles=superuser, sort=id'));
		Fixtures::deleteSecretPagesTree();
		Fixtures::deleteUsers(self::USER_PREFIX);
		self::$p = null;
		self::$clients = [];
		wire('users')->setCurrentUser(wire('users')->getGuestUser());
	}
}
