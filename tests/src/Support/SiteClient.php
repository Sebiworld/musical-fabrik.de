<?php

declare(strict_types=1);
namespace Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Requests to the test server below the site root, outside the API endpoint:
 * page files and the admin. A client keeps its cookies like a browser, so it
 * stays a guest until login() succeeds.
 */
final class SiteClient {
	private const ADMIN_PATH = '/redaktion/';

	private \CurlHandle $handle;

	public function __construct() {
		$this->handle = curl_init();
		// Cookies are kept in memory only.
		curl_setopt($this->handle, CURLOPT_COOKIEFILE, '');
	}

	/**
	 * Root URL of the test server, without trailing slash.
	 */
	public static function siteUrl(): string {
		$apiUrl = getenv('MF_TEST_API_URL') ?: 'https://127.0.0.1:8001/api/';

		return (string) preg_replace('#/api/?$#', '', rtrim($apiUrl, '/'));
	}

	/**
	 * Logs the account in through the login form of the admin.
	 */
	public function login(string $name, string $password): void {
		$form = $this->request(self::ADMIN_PATH);
		Assert::assertSame(200, $form['status'], 'login form');
		preg_match_all('#<input\b[^>]*\btype=[\'"]hidden[\'"][^>]*>#i', $form['raw'], $inputs);
		$fields = [];
		foreach ($inputs[0] as $input) {
			if (preg_match('#\bname=[\'"]([^\'"]+)[\'"]#', $input, $field) && preg_match('#\bvalue=[\'"]([^\'"]*)[\'"]#', $input, $value)) {
				$fields[$field[1]] = html_entity_decode($value[1], ENT_QUOTES);
			}
		}
		$fields['login_name'] = $name;
		$fields['login_pass'] = $password;
		$fields['login_submit'] = '1';
		$this->request(self::ADMIN_PATH, [], http_build_query($fields));

		$admin = $this->request(self::ADMIN_PATH);
		Assert::assertStringNotContainsString('name="login_pass"', $admin['raw'], 'The login of the test account failed.');
	}

	/**
	 * GET request, or POST when $body is given. Redirects are followed.
	 *
	 * @param string[] $headers
	 * @return array{status: int, type: string, raw: string}
	 */
	public function request(string $path, array $headers = [], ?string $body = null): array {
		curl_setopt_array($this->handle, [
			CURLOPT_URL => self::siteUrl() . $path,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS => 3,
			CURLOPT_SSL_VERIFYPEER => false,
			CURLOPT_SSL_VERIFYHOST => false,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => 60,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_HTTPGET => true,
		]);
		if ($body !== null) {
			curl_setopt($this->handle, CURLOPT_POST, true);
			curl_setopt($this->handle, CURLOPT_POSTFIELDS, $body);
		}
		$raw = curl_exec($this->handle);

		return [
			'status' => (int) curl_getinfo($this->handle, CURLINFO_HTTP_CODE),
			'type' => (string) curl_getinfo($this->handle, CURLINFO_CONTENT_TYPE),
			'raw' => (string) $raw,
		];
	}
}
