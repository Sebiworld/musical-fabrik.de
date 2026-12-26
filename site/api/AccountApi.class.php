<?php
namespace ProcessWire;

require_once wire('config')->paths->templates . 'components/forms_component/form_submission_guard.class.php';
require_once __DIR__ . '/GeneralApi.class.php';

/**
 * Routes under `account`: self-registration with e-mail confirmation, and management of the own account.
 *
 * - The registration has no password: it waits in the MfAuth table until the link of the confirmation mail is used.
 *   The password is chosen on confirmation (`registration/confirm`), which creates the account.
 * - No account oracle: registration and resend answer alike for new addresses, addresses of existing accounts and
 *   addresses of admin accounts (status and body). An existing address gets a mail "you already have an account"
 *   instead of a confirmation mail.
 * - While the MfAuth setting "activate_registration" is off, `registration` and `registration/resend` do not exist
 *   and `registration/confirm` answers like an unknown route, except for the link of a registration that is still
 *   open.
 * - Spam protection: requests per client and route are limited (429 `too_many_requests`), mails per address as
 *   well, separately for password resets, security notices and all other mails (further requests are answered alike,
 *   without mail), and a filled honeypot input (`website`) is answered like success without doing anything.
 *   A saved password clears the counter of the password resets of the account (hook in MfAuth), so nobody who knew the
 *   old password can keep the owner from getting a new link. Mails about a completed change (address changed, account
 *   deleted) are not counted, so filled counters cannot hold them back.
 * - Responses contain only data of the own account.
 *
 * Account management (managementRoutes(), always available):
 * - Without login: password forgotten (`password-forgot`), new password with the link of that mail (`password-reset`),
 *   confirmation of a new e-mail address (`email-change/confirm`), which the previous address is told by mail.
 *   Password forgotten answers alike for addresses, user names, unknown logins and admin accounts; only active
 *   accounts without admin access get a link.
 * - With login (401 `user_not_logged_in` without): `profile`, `email-change`, `password-change`, `logout-all`,
 *   `delete`. Accounts with admin access (MfAuth::isAdminAccount()) change their address and password and are deleted
 *   in the admin only: 403 `account_managed_in_admin`, checked before the password.
 * - Links work once and stop working when the password or the address of the account changed meanwhile, or when the
 *   account became inactive or an admin account. Setting a password ends every login of the account (MfAuth hooks),
 *   a password change gives this device a new refresh token. Checking and setting a password happens under the lock of
 *   the account, so of two changes at the same time the second one meets the new password.
 * - "Every login" means the tokens of the app and the PHP sessions of the account, the admin included.
 * - Requests that check a password or send mails are limited per client and route like the registration.
 */
class AccountApi {
	/** Minimum length of a new password in characters. */
	const PASSWORD_MIN_LENGTH = 10;

	/** Requests per client and route within THROTTLE_WINDOW seconds. */
	const THROTTLE_LIMIT = 10;

	const THROTTLE_WINDOW = 3600;

	/** Cache prefix of the request counters per client. */
	const THROTTLE_PREFIX = 'account-requests-';

	/** Account mails per address and purpose within THROTTLE_WINDOW seconds. */
	const ADDRESS_LIMIT = 3;

	/** Purposes of the mail counters (part of the cache name): requests for one purpose never use up another. */
	const ADDRESS_QUOTA_OTHER = 0;

	const ADDRESS_QUOTA_PASSWORD_RESET = 1;

	const ADDRESS_QUOTA_SECURITY_NOTICE = 2;

	/** Cache prefix of the mail counters per address. */
	const ADDRESS_PREFIX = 'account-address-';

	/** Counter ids of the routes (part of the cache name). */
	const THROTTLE_REGISTRATION = 1;

	const THROTTLE_RESEND = 2;

	const THROTTLE_PASSWORD_FORGOT = 3;

	const THROTTLE_EMAIL_CHANGE = 4;

	const THROTTLE_PASSWORD_CHANGE = 5;

	const THROTTLE_DELETE = 6;

	/** Frontend paths of the links in the mails. */
	const CONFIRM_PATH = '/registrieren/bestaetigen';

	const PASSWORD_FORGOT_PATH = '/passwort-vergessen';

	const PASSWORD_RESET_PATH = '/passwort-zuruecksetzen';

	const EMAIL_CONFIRM_PATH = '/konto/email-bestaetigen';

	/** Page with the contact form; account mails link to it while it is public. */
	const CONTACT_PAGE_PATH = '/kontakt/';

	/** Earliest birthdate of a profile: 1900-01-01 00:00 UTC. */
	const BIRTHDATE_MIN = -2208988800;

	const NAME_MAX_LENGTH = 128;

	const EMAIL_MAX_LENGTH = 191;

	/**
	 * Routes of the group `account`. The registration routes exist only while registration is active; the
	 * confirmation stays, so that links of open registrations keep working. They work without login and skip the
	 * authentication, so a token that the client sends along (e.g. an expired one) never changes their answer.
	 */
	public static function routes(bool $registrationActive): array {
		$withoutLogin = ['handle_authentication' => false];
		$routes = [
			['OPTIONS', 'registration/confirm', ['POST']],
			['POST', 'registration/confirm', self::class, 'confirmRegistration', $withoutLogin],
		];

		if ($registrationActive) {
			array_unshift(
				$routes,
				['OPTIONS', 'registration', ['POST']],
				['POST', 'registration', self::class, 'register', $withoutLogin],
				['OPTIONS', 'registration/resend', ['POST']],
				['POST', 'registration/resend', self::class, 'resendRegistration', $withoutLogin]
			);
		}

		return $routes;
	}

	/**
	 * Routes of the account management in the group `account`. The routes without login skip the authentication, so
	 * their answer never depends on a token that the client sends along.
	 */
	public static function managementRoutes(): array {
		$withoutLogin = ['handle_authentication' => false];

		return [
			['OPTIONS', 'password-forgot', ['POST']],
			['POST', 'password-forgot', self::class, 'passwordForgot', $withoutLogin],
			['OPTIONS', 'password-reset', ['POST']],
			['POST', 'password-reset', self::class, 'passwordReset', $withoutLogin],
			['OPTIONS', 'email-change/confirm', ['POST']],
			['POST', 'email-change/confirm', self::class, 'confirmEmailChange', $withoutLogin],
			['OPTIONS', 'profile', ['POST']],
			['POST', 'profile', self::class, 'updateProfile'],
			['OPTIONS', 'email-change', ['POST']],
			['POST', 'email-change', self::class, 'requestEmailChange'],
			['OPTIONS', 'password-change', ['POST']],
			['POST', 'password-change', self::class, 'changePassword'],
			['OPTIONS', 'logout-all', ['POST']],
			['POST', 'logout-all', self::class, 'logoutAll'],
			['OPTIONS', 'delete', ['POST']],
			['POST', 'delete', self::class, 'deleteAccount'],
		];
	}

	public static function isRegistrationActive(): bool {
		$modules = wire('modules');
		if (!$modules->isInstalled('MfAuth')) {
			return false;
		}
		$module = $modules->get('MfAuth');

		return $module instanceof MfAuth && $module->isRegistrationActive();
	}

	/**
	 * POST account/registration: first_name, last_name, email, privacy_accepted. A password is ignored; it is chosen
	 * on confirmation. Answers 202 {success: true} whether the address is new or belongs to an account.
	 */
	public static function register($data) {
		$input = self::checkThrottle(self::THROTTLE_REGISTRATION, fn () => self::validateRegistration($data));

		if (self::isHoneypotFilled($data) || !self::takeAddressQuota($input['email'])) {
			return self::accepted();
		}

		if (MfAuth::findUserIdByEmail($input['email']) > 0) {
			self::sendExistingAccountMail($input['email']);
			return self::accepted();
		}

		$token = MfAuth::saveRegistration([
			'email' => $input['email'],
			'first_name' => $input['first_name'],
			'last_name' => $input['last_name'],
		]);
		self::sendConfirmationMail($input['email'], $token);

		return self::accepted();
	}

	/**
	 * POST account/registration/resend: email. Always 202 {success: true} (except 429). An open registration gets a
	 * new confirmation link (the earlier one stops working), an existing account the mail "you already have an
	 * account", any other address nothing.
	 */
	public static function resendRegistration($data) {
		self::checkThrottle(self::THROTTLE_RESEND);

		$email = self::sanitizeEmail($data->email ?? null);
		if ($email === '' || self::isHoneypotFilled($data) || !self::takeAddressQuota($email)) {
			return self::accepted();
		}

		if (MfAuth::findUserIdByEmail($email) > 0) {
			self::sendExistingAccountMail($email);
			return self::accepted();
		}

		$token = MfAuth::renewRegistration($email);
		if ($token !== null) {
			self::sendConfirmationMail($email, $token);
		}

		return self::accepted();
	}

	/**
	 * POST account/registration/confirm: token, password. Creates the account of an open registration with this
	 * password and logs it in; answers like a login ({refresh_token, username}). Works while registration is switched
	 * off.
	 *
	 * The token is checked first, so the password rules cannot be probed without a valid link. A missing or unsuitable
	 * password gives 400 `invalid_parameters` and leaves the registration open, so the link can be used again.
	 */
	public static function confirmRegistration($data) {
		$token = isset($data->token) && is_string($data->token) ? trim($data->token) : '';
		if ($token === '' || !MfAuth::hasOpenRegistration($token)) {
			self::rejectToken();
		}

		$password = self::passwordFromRequest($data);
		$problem = self::passwordProblem($password);
		if ($problem !== null) {
			throw new AppApiException('Invalid parameters', 400, ['errorcode' => 'invalid_parameters', 'fields' => ['password' => $problem]]);
		}

		$user = self::createAccountOfRegistration($token, $password);
		if ($user === null) {
			self::rejectToken();
		}

		wire('log')->save(MfAuth::logName, 'Account ' . $user->id . ' created by registration.');

		return self::loginResponse($user);
	}

	/**
	 * Creates the account of an open registration. The registration row stays locked in a transaction until the
	 * account is saved and is removed only then, so parallel confirmations create one account and a failed save
	 * leaves the registration open for another try. The address is checked and saved under its lock
	 * (MfAuth::lockEmail()), so an e-mail change to the same address cannot slip in between. Returns null if the
	 * registration is gone or expired, if its address belongs to an account by now (the registration is removed) or
	 * if the account could not be saved or the address lock not be had (the registration stays open).
	 */
	protected static function createAccountOfRegistration(string $token, string $password): ?User {
		$database = wire('database');
		$user = null;
		$lockedEmail = null;
		$database->beginTransaction();
		try {
			$registration = MfAuth::lockRegistration($token);
			if ($registration === null) {
				$database->rollBack();
				return null;
			}

			if (!MfAuth::lockEmail($registration['email'])) {
				throw new WireException('The lock of the address could not be had.');
			}
			$lockedEmail = $registration['email'];

			if (MfAuth::findUserIdByEmail($registration['email']) > 0) {
				MfAuth::removeRegistration($registration['id']);
				$database->commit();
				wire('log')->save(MfAuth::logName, 'Registration not confirmed: the address belongs to an account by now.');
				return null;
			}

			$user = self::newAccount($registration, $password);
			wire('users')->save($user);
			MfAuth::removeRegistration($registration['id']);
			$database->commit();
		} catch (\Throwable $e) {
			if ($database->inTransaction()) {
				$database->rollBack();
			}
			// The page tables may not take part in the transaction (MyISAM): remove what was saved of the account.
			if ($user instanceof User && $user->id) {
				try {
					wire('users')->delete($user);
				} catch (\Throwable $deleteError) {
					wire('log')->save(MfAuth::logName, 'Account ' . (int) $user->id . ' of a failed registration could not be removed.');
				}
			}
			wire('pages')->uncacheAll();
			wire('log')->save(MfAuth::logName, 'Registration not confirmed: the account could not be saved (' . get_class($e) . ').');
			return null;
		} finally {
			if ($lockedEmail !== null) {
				MfAuth::unlockEmail($lockedEmail);
			}
		}

		return wire('users')->get('id=' . (int) $user->id);
	}

	// ---- Account management ------------------------------------------------------------------------------------

	/**
	 * POST account/password-forgot: login (e-mail address or user name). Always 202 {success: true} (except 429).
	 * An active account without admin access and with an address gets a link to set a new password (1 hour); unknown
	 * logins, inactive accounts and admin accounts get nothing. Everything that depends on the account runs after the
	 * response (MfAuth::afterResponse()), so neither the answer nor its time tells whether the account exists.
	 */
	public static function passwordForgot($data) {
		self::checkThrottle(self::THROTTLE_PASSWORD_FORGOT);

		$login = isset($data->login) && is_string($data->login) ? trim($data->login) : '';
		if ($login === '' || mb_strlen($login) > self::EMAIL_MAX_LENGTH || self::isHoneypotFilled($data)) {
			return self::accepted();
		}

		MfAuth::afterResponse(fn () => self::sendPasswordResetLink($login));

		return self::accepted();
	}

	/**
	 * Sends a link to set a new password to the account of a login, if it is an active account without admin access
	 * and with an address, within the mail limit of the address.
	 */
	protected static function sendPasswordResetLink(string $login): void {
		$user = self::findAccountByLogin($login);
		$email = $user !== null ? trim((string) $user->email) : '';
		if ($user === null || $email === '' || !MfAuth::isActiveAccount($user) || MfAuth::isAdminAccount($user)) {
			return;
		}
		if (!self::takeAddressQuota($email, self::ADDRESS_QUOTA_PASSWORD_RESET)) {
			return;
		}

		$token = MfAuth::issueToken(MfAuth::TOKEN_PASSWORD_RESET, [
			'user' => (int) $user->id,
			'fp' => MfAuth::accountFingerprint($user),
		], MfAuth::PASSWORD_RESET_TTL);
		self::sendPasswordResetMail($user, $email, $token);
	}

	/**
	 * POST account/password-reset: token, password. Sets the new password and ends every login of the account.
	 * The token is checked first, so the password rules cannot be probed without a valid link; a missing or unsuitable
	 * password gives 400 `invalid_parameters` and leaves the link usable. Without the lock of the account the link is not
	 * used up either and the answer is 400 `token_invalid`.
	 */
	public static function passwordReset($data) {
		$token = self::tokenFromRequest($data);
		$user = $token !== '' ? self::accountOfToken(MfAuth::peekToken(MfAuth::TOKEN_PASSWORD_RESET, $token)) : null;
		if ($user === null) {
			self::invalidToken();
		}

		$password = self::passwordFromRequest($data);
		$problem = self::passwordProblem($password);
		if ($problem !== null) {
			throw new AppApiException('Invalid parameters', 400, ['errorcode' => 'invalid_parameters', 'fields' => ['password' => $problem]]);
		}

		$id = (int) $user->id;
		if (!MfAuth::lockAccount($id)) {
			self::invalidToken();
		}
		try {
			$user = self::accountOfToken(MfAuth::consumeToken(MfAuth::TOKEN_PASSWORD_RESET, $token));
			if ($user === null) {
				self::invalidToken();
			}
			self::savePassword($user, $password);
		} finally {
			MfAuth::unlockAccount($id);
		}
		wire('log')->save(MfAuth::logName, 'Password of account ' . $user->id . ' reset with a link.');

		return ['success' => true];
	}

	/**
	 * POST account/profile: first_name, last_name, birthdate (Unix seconds, or null to remove it). Fields that are
	 * not sent stay as they are. Answers like GET auth. Allowed for every account, admin accounts included.
	 */
	public static function updateProfile($data) {
		$user = self::requireLogin();
		// The router passes an empty request as array.
		$data = is_object($data) ? $data : (object) (array) $data;
		$sanitizer = wire('sanitizer');
		$fields = [];
		$changes = [];

		foreach (['first_name', 'last_name'] as $key) {
			if (!property_exists($data, $key)) {
				continue;
			}
			$value = is_string($data->{$key}) ? trim($sanitizer->text($data->{$key}, ['maxLength' => self::NAME_MAX_LENGTH])) : '';
			if ($value === '') {
				$fields[$key] = 'required';
			} else {
				$changes[$key] = $value;
			}
		}

		if (property_exists($data, 'birthdate')) {
			$birthdate = self::birthdateFromRequest($data->birthdate);
			if ($birthdate === false) {
				$fields['birthdate'] = 'invalid_date';
			} else {
				$changes['birthdate'] = $birthdate ?? '';
			}
		}

		if (!empty($fields)) {
			throw new AppApiException('Invalid parameters', 400, ['errorcode' => 'invalid_parameters', 'fields' => $fields]);
		}

		if (!empty($changes)) {
			self::saveAccountFields($user, $changes);
		}

		return GeneralApi::currentUser((object) []);
	}

	/**
	 * POST account/email-change: email, password. Answers 202 {success: true} whether the address is free or
	 * belongs to an account. A free address gets a confirmation link (24 hours), a taken one the mail "you already
	 * have an account"; the current address gets a notice. The address changes only with the confirmation. What
	 * depends on the new address runs after the response (MfAuth::afterResponse()).
	 */
	public static function requestEmailChange($data) {
		$user = self::requireLogin();
		$input = self::checkThrottle(self::THROTTLE_EMAIL_CHANGE, function () use ($user, $data): array {
			self::rejectAdminAccount($user);

			$fields = [];
			$rawEmail = isset($data->email) && is_string($data->email) ? trim($data->email) : '';
			$email = self::sanitizeEmail($rawEmail);
			if ($rawEmail === '') {
				$fields['email'] = 'required';
			} elseif ($email === '') {
				$fields['email'] = 'invalid_email';
			} elseif ($email === MfAuth::normalizeEmail((string) $user->email)) {
				$fields['email'] = 'same_email';
			}
			$password = self::bodyString($data, 'password');
			if ($password === '') {
				$fields['password'] = 'required';
			}
			if (!empty($fields)) {
				throw new AppApiException('Invalid parameters', 400, ['errorcode' => 'invalid_parameters', 'fields' => $fields]);
			}

			return ['email' => $email, 'password' => $password];
		});
		$fingerprint = self::checkPassword($user, $input['password']);

		MfAuth::afterResponse(fn () => self::sendEmailChangeMails($user, $input['email'], $fingerprint));

		return self::accepted();
	}

	/**
	 * Mails of an e-mail change, each within the mail limit of its address: a confirmation link to a free new
	 * address or the mail "you already have an account" to a taken one, and a notice to the current address. The link
	 * carries the fingerprint of the account from the password check, so a password set since then makes it unusable.
	 */
	protected static function sendEmailChangeMails(User $user, string $email, string $fingerprint): void {
		if (self::takeAddressQuota($email)) {
			if (MfAuth::findUserIdByEmail($email, (int) $user->id) > 0) {
				self::sendEmailTakenMail($email);
			} else {
				$token = MfAuth::issueToken(MfAuth::TOKEN_EMAIL_CHANGE, [
					'user' => (int) $user->id,
					'email' => $email,
					'fp' => $fingerprint,
				], MfAuth::EMAIL_CHANGE_TTL);
				self::sendEmailConfirmMail($email, $token);
			}
		}

		$currentEmail = trim((string) $user->email);
		if ($currentEmail !== '' && self::takeAddressQuota($currentEmail, self::ADDRESS_QUOTA_SECURITY_NOTICE)) {
			self::sendEmailChangeNotice($user, $currentEmail);
		}
	}

	/**
	 * POST account/email-change/confirm: token. Sets the new address of the link. 400 `token_invalid` if the link is
	 * unusable, or if the address belongs to another account by now (nothing changes).
	 *
	 * The address is checked and saved under its lock (MfAuth::lockEmail()), so of two confirmations (or a
	 * registration) for the same address only one gets it. Without the lock the link is not used up and the answer is
	 * 400 `token_invalid` as well.
	 *
	 * Afterwards the previous address gets a mail. It has no counter: every change needs a link that works once, and an
	 * address gets this mail only when the account leaves it, so it cannot be used to flood an address.
	 */
	public static function confirmEmailChange($data) {
		$token = self::tokenFromRequest($data);
		$link = $token !== '' ? MfAuth::peekToken(MfAuth::TOKEN_EMAIL_CHANGE, $token) : null;
		$email = is_string($link['email'] ?? null) ? self::sanitizeEmail($link['email']) : '';
		if ($email === '' || !MfAuth::lockEmail($email)) {
			self::invalidToken();
		}

		try {
			$payload = MfAuth::consumeToken(MfAuth::TOKEN_EMAIL_CHANGE, $token);
			$user = self::accountOfToken($payload);
			if ($user === null || ($payload['email'] ?? null) !== $link['email'] || MfAuth::findUserIdByEmail($email, (int) $user->id) > 0) {
				self::invalidToken();
			}

			// The stored address, not the one of an account object that is already loaded.
			$previousEmail = trim((string) wire('pages')->getFresh((int) $user->id)->getUnformatted('email'));
			try {
				self::saveAccountFields($user, ['email' => $email]);
			} catch (WireException $e) {
				// The unique address check of MfAuth: taken in the meantime.
				wire('pages')->uncacheAll();
				self::invalidToken();
			}
		} finally {
			MfAuth::unlockEmail($email);
		}
		wire('log')->save(MfAuth::logName, 'E-mail address of account ' . $user->id . ' changed with a link.');

		if ($previousEmail !== '') {
			try {
				MfAuth::afterResponse(fn () => self::sendEmailChangeDoneMail($user, $previousEmail));
			} catch (\Throwable $e) {
				// Without PHP-FPM the mail is sent at once. The address is changed, whatever happens to the mail.
				wire('log')->save(MfAuth::logName, 'Account mail failed: email-change-done (' . get_class($e) . ')');
			}
		}

		return ['success' => true];
	}

	/**
	 * POST account/password-change: current_password, password. Sets the new password, ends every login of the
	 * account and answers like a login ({refresh_token, username}) with a new refresh token for this device. Of two
	 * changes at the same time the second one gets 403 `wrong_password`; if the lock of the account cannot be had, the
	 * answer is 429 `too_many_requests`.
	 */
	public static function changePassword($data) {
		$user = self::requireLogin();
		$input = self::checkThrottle(self::THROTTLE_PASSWORD_CHANGE, function () use ($user, $data): array {
			self::rejectAdminAccount($user);

			$fields = [];
			$current = self::bodyString($data, 'current_password');
			if ($current === '') {
				$fields['current_password'] = 'required';
			}
			$password = self::passwordFromRequest($data);
			$problem = self::passwordProblem($password);
			if ($problem !== null) {
				$fields['password'] = $problem;
			}
			if (!empty($fields)) {
				throw new AppApiException('Invalid parameters', 400, ['errorcode' => 'invalid_parameters', 'fields' => $fields]);
			}

			return ['current' => $current, 'password' => $password];
		});
		$id = (int) $user->id;
		if (!MfAuth::lockAccount($id)) {
			self::tooManyRequests(1);
		}
		try {
			self::checkPassword($user, $input['current']);
			self::savePassword($user, $input['password']);
			wire('log')->save(MfAuth::logName, 'Password of account ' . $id . ' changed in the app.');

			return self::loginResponse($user);
		} finally {
			MfAuth::unlockAccount($id);
		}
	}

	/**
	 * POST account/logout-all: ends every login of the account, this one included: the tokens in all applications and
	 * the PHP sessions, also those of the admin (MfAuth::revokeLogins()).
	 */
	public static function logoutAll($data) {
		$user = self::requireLogin();
		$count = wire('modules')->get('MfAuth')->revokeLogins((int) $user->id, 'logged out everywhere');
		wire('log')->save(MfAuth::logName, 'Account ' . $user->id . ' logged out everywhere (' . $count . ').');

		return ['success' => true];
	}

	/**
	 * POST account/delete: password. Deletes the account at once. ProcessWire removes the references of page fields
	 * to it (e.g. portrait.user_accounts), MfAuth ends its logins; a mail to its address confirms the deletion.
	 */
	public static function deleteAccount($data) {
		$user = self::requireLogin();
		$password = self::checkThrottle(self::THROTTLE_DELETE, function () use ($user, $data): string {
			self::rejectAdminAccount($user);
			if (!wire('pages')->isDeleteable($user)) {
				throw new ForbiddenException('The account is managed in the admin', 403, ['errorcode' => 'account_managed_in_admin']);
			}
			$password = self::bodyString($data, 'password');
			if ($password === '') {
				throw new AppApiException('Invalid parameters', 400, ['errorcode' => 'invalid_parameters', 'fields' => ['password' => 'required']]);
			}

			return $password;
		});
		self::checkPassword($user, $password);

		$id = (int) $user->id;
		$email = trim((string) $user->email);
		$firstName = self::storedFirstName($user);
		// The logins end before the deletion, so they are gone even if a hook of the deletion fails.
		$count = Auth::revokeAllTokens($user);
		$users = wire('users');
		$users->setCurrentUser($users->getGuestUser());
		try {
			$users->delete($user);
		} catch (\Throwable $e) {
			wire('log')->save(MfAuth::logName, 'Account ' . $id . ' could not be deleted (' . get_class($e) . ').');
			throw new InternalServererrorException('The account could not be deleted', 500);
		}
		wire('pages')->uncacheAll();
		wire('log')->save(MfAuth::logName, 'Account ' . $id . ' deleted by its owner (logins ended: ' . $count . ').');

		if ($email !== '') {
			self::sendAccountDeletedMail($email, $firstName);
		}

		return ['success' => true];
	}

	/**
	 * The logged-in account, or AuthException 401 `user_not_logged_in`.
	 */
	protected static function requireLogin(): User {
		$user = wire('user');
		if (!$user instanceof User || !$user->isLoggedIn()) {
			throw new AuthException('User is not logged in', 401, ['errorcode' => 'user_not_logged_in']);
		}

		return $user;
	}

	protected static function rejectAdminAccount(User $user): void {
		if (MfAuth::isAdminAccount($user)) {
			throw new ForbiddenException('The account is managed in the admin', 403, ['errorcode' => 'account_managed_in_admin']);
		}
	}

	/**
	 * Checks the password of the logged-in account against the stored one, or ForbiddenException 403 `wrong_password`.
	 * Returns the fingerprint of the account (MfAuth::accountFingerprint()) from before the check: if another request
	 * changes the password meanwhile, the check fails or the fingerprint is outdated, never neither.
	 */
	protected static function checkPassword(User $user, string $password): string {
		$fingerprint = MfAuth::accountFingerprint($user);
		if (!MfAuth::storedPassword($user)->matches($password)) {
			wire('log')->save(MfAuth::logName, 'Wrong password for account ' . $user->id . ' in the app.');
			throw new ForbiddenException('Wrong password', 403, ['errorcode' => 'wrong_password']);
		}

		return $fingerprint;
	}

	/**
	 * Saves a new password; the MfAuth hook of the save ends every login of the account. The salt is cleared first,
	 * so the password gets a new hash even when it stays the same: the hook sees a password change and open links of
	 * the account (MfAuth::accountFingerprint()) stop working.
	 */
	protected static function savePassword(User $user, string $password): void {
		$outputFormatting = $user->of(false);
		$user->pass->salt = '';
		self::saveAccountFields($user, ['pass' => $password]);
		$user->of($outputFormatting);
	}

	/**
	 * Sets and saves single fields of an existing account. Everything else keeps its value in the database: saving the
	 * whole account would also write its status and name as they were when this request loaded it, over a change made
	 * since then. The hooks of a saved field run (MfAuth ends logins and checks the address there), the ones of a saved
	 * page (Pages::saveReady, Pages::saved) do not.
	 *
	 * @param array<string, mixed> $values field name => value
	 */
	protected static function saveAccountFields(User $user, array $values): void {
		$outputFormatting = $user->of();
		$user->of(false);
		foreach ($values as $name => $value) {
			$user->set($name, $value);
			wire('pages')->saveField($user, $name);
		}
		$user->of($outputFormatting);
		// Pages::saved() does this for a saved page.
		wire('cache')->maintenance($user);
	}

	/**
	 * The active account without admin access that a token payload belongs to, if the payload still matches it
	 * (password and address unchanged); null otherwise.
	 */
	protected static function accountOfToken(?array $payload): ?User {
		$id = is_array($payload) && is_int($payload['user'] ?? null) ? $payload['user'] : 0;
		$fingerprint = is_array($payload) && is_string($payload['fp'] ?? null) ? $payload['fp'] : '';
		if ($id < 1 || $fingerprint === '') {
			return null;
		}

		wire('pages')->uncache($id);
		$user = wire('users')->get('id=' . $id . ', include=all');
		if (!$user instanceof User || !$user->id || !MfAuth::isActiveAccount($user) || MfAuth::isAdminAccount($user)) {
			return null;
		}

		return hash_equals(MfAuth::accountFingerprint($user), $fingerprint) ? $user : null;
	}

	/**
	 * The account of a login: by e-mail address if it contains an @, else by user name; null if there is none.
	 */
	protected static function findAccountByLogin(string $login): ?User {
		$users = wire('users');
		if (str_contains($login, '@')) {
			$email = self::sanitizeEmail($login);
			$id = $email !== '' ? MfAuth::findUserIdByEmail($email) : 0;
		} else {
			$sanitizer = wire('sanitizer');
			$name = $sanitizer->pageNameUTF8($login);
			$id = $name !== '' ? (int) $users->get('name=' . $sanitizer->selectorValue($name) . ', include=all')->id : 0;
		}
		if ($id < 1) {
			return null;
		}
		$user = $users->get('id=' . $id . ', include=all');

		return $user instanceof User && $user->id ? $user : null;
	}

	/**
	 * Birthdate of a request: Unix seconds (integer or digits), null or '' to remove it, false if invalid. A day up to
	 * today is valid, whatever the time of day: the client sends the picked day at noon UTC, so today may still lie
	 * ahead. Days are compared in the time zone of the server, in which the birthdate is shown.
	 * @param int|null $now Unix seconds of now, default: time()
	 */
	protected static function birthdateFromRequest(mixed $value, ?int $now = null): int|false|null {
		if ($value === null || $value === '') {
			return null;
		}
		if (is_string($value) && preg_match('/^-?\d{1,12}$/', trim($value))) {
			$value = (int) trim($value);
		}
		if (!is_int($value) || $value < self::BIRTHDATE_MIN || self::serverDay($value) > self::serverDay($now ?? time())) {
			return false;
		}

		return $value;
	}

	/**
	 * Calendar day of a Unix time in the time zone of the server, as a number (YYYYMMDD) that sorts like the days.
	 */
	protected static function serverDay(int $time): int {
		$date = (new \DateTimeImmutable('@' . $time))->setTimezone(new \DateTimeZone(date_default_timezone_get()));

		return (int) $date->format('Ymd');
	}

	protected static function tokenFromRequest($data): string {
		return isset($data->token) && is_string($data->token) ? trim($data->token) : '';
	}

	/**
	 * A string value of the request body. A value in the URL query is ignored, since URLs end up in logs.
	 */
	protected static function bodyString($data, string $key): string {
		if (is_array($_GET) && array_key_exists($key, $_GET)) {
			return '';
		}

		return isset($data->{$key}) && is_string($data->{$key}) ? $data->{$key} : '';
	}

	protected static function invalidToken(): never {
		throw new AppApiException('Invalid token', 400, ['errorcode' => 'token_invalid']);
	}

	/**
	 * Validated input of a registration, or AppApiException 400 `invalid_parameters` with a code per field:
	 * `required`, `invalid_email`, `privacy_not_accepted`.
	 *
	 * @return array{first_name: string, last_name: string, email: string}
	 */
	protected static function validateRegistration($data): array {
		$sanitizer = wire('sanitizer');
		$fields = [];

		$names = [];
		foreach (['first_name', 'last_name'] as $key) {
			$value = isset($data->{$key}) && is_string($data->{$key}) ? $data->{$key} : '';
			$names[$key] = $sanitizer->text($value, ['maxLength' => self::NAME_MAX_LENGTH]);
			if (trim($names[$key]) === '') {
				$fields[$key] = 'required';
			}
		}

		$rawEmail = isset($data->email) && is_string($data->email) ? trim($data->email) : '';
		$email = self::sanitizeEmail($rawEmail);
		if ($rawEmail === '') {
			$fields['email'] = 'required';
		} elseif ($email === '') {
			$fields['email'] = 'invalid_email';
		}

		if (!self::isAccepted($data->privacy_accepted ?? null)) {
			$fields['privacy_accepted'] = 'privacy_not_accepted';
		}

		if (!empty($fields)) {
			throw new AppApiException('Invalid parameters', 400, ['errorcode' => 'invalid_parameters', 'fields' => $fields]);
		}

		return [
			'first_name' => trim($names['first_name']),
			'last_name' => trim($names['last_name']),
			'email' => $email,
		];
	}

	/**
	 * Code of the problem with a new password (`required`, `password_edge_spaces`, `password_too_short`), or null if it
	 * can be used. Passwords are stored without surrounding whitespace, so a password that starts or ends with it could
	 * not be used to log in as typed.
	 */
	protected static function passwordProblem(string $password): ?string {
		if ($password === '') {
			return 'required';
		}
		if (self::hasEdgeSpaces($password)) {
			return 'password_edge_spaces';
		}
		if (mb_strlen($password) < self::PASSWORD_MIN_LENGTH) {
			return 'password_too_short';
		}

		return null;
	}

	/**
	 * Whether a text starts or ends with whitespace as String.prototype.trim() of JavaScript removes it (Unicode spaces,
	 * line breaks and the byte order mark included), or with a character that trim() of PHP removes.
	 */
	protected static function hasEdgeSpaces(string $text): bool {
		$space = '[\x{9}-\x{D}\x{20}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

		return trim($text) !== $text || preg_match('/^' . $space . '|' . $space . '$/Du', $text) === 1;
	}

	/**
	 * The password of the request body. A password in the URL query is ignored, since URLs end up in logs.
	 */
	protected static function passwordFromRequest($data): string {
		return self::bodyString($data, 'password');
	}

	/**
	 * Valid, normalized e-mail address, or '' if the value is no valid address. Addresses that need quotes or contain
	 * characters with a meaning in mail headers (`"<>,;()\[]`, whitespace, control characters) count as invalid: they are
	 * formally possible, but WireMail reads them as something other than one plain address.
	 */
	protected static function sanitizeEmail($value): string {
		if (!is_string($value)) {
			return '';
		}
		$value = trim($value);
		if ($value === '' || strlen($value) > self::EMAIL_MAX_LENGTH) {
			return '';
		}
		// Not 0: a match, or no valid UTF-8.
		if (preg_match('/["<>,;()\\\\\[\]\p{Z}\p{C}]/u', $value) !== 0) {
			return '';
		}
		$email = wire('sanitizer')->email($value);

		return is_string($email) && $email !== '' && strcasecmp($email, $value) === 0 ? MfAuth::normalizeEmail($email) : '';
	}

	protected static function isAccepted($value): bool {
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value)) {
			return $value === 1;
		}

		return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
	}

	protected static function isHoneypotFilled($data): bool {
		$value = $data->{FormSubmissionGuard::HONEYPOT_FIELD} ?? null;
		if (is_array($value) || is_object($value)) {
			return !empty((array) $value);
		}

		return trim((string) $value) !== '';
	}

	/**
	 * Limits the requests of a client per route: AppApiException 429 `too_many_requests` with Retry-After once the
	 * limit is reached. A request counts unless the validator throws; returns the result of the validator.
	 */
	protected static function checkThrottle(int $route, ?callable $validator = null): mixed {
		$guard = new FormSubmissionGuard($route, FormSubmissionGuard::clientIp($_SERVER), self::THROTTLE_LIMIT, self::THROTTLE_WINDOW, self::THROTTLE_PREFIX);
		if (!$guard->lock() || $guard->isLimitReached()) {
			$retryAfter = max(1, $guard->retryAfter());
			$guard->unlock();
			self::tooManyRequests($retryAfter);
		}

		try {
			$result = $validator !== null ? $validator() : null;
			$guard->recordSubmission();
		} finally {
			$guard->unlock();
		}

		return $result;
	}

	protected static function tooManyRequests(int $retryAfter): never {
		if (!headers_sent()) {
			header('Retry-After: ' . $retryAfter);
		}
		throw new AppApiException('Too many requests. Please try again later.', 429, ['errorcode' => 'too_many_requests']);
	}

	/**
	 * Counts an account mail for an address. False once the address got ADDRESS_LIMIT mails of this purpose
	 * (ADDRESS_QUOTA_*) within the window.
	 */
	protected static function takeAddressQuota(string $email, int $purpose = self::ADDRESS_QUOTA_OTHER): bool {
		$guard = self::addressGuard($email, $purpose);
		// Check and count under a lock, so parallel requests for one address cannot all pass the check. Without the
		// lock no mail is sent.
		if (!$guard->lock()) {
			return false;
		}
		try {
			if ($guard->isLimitReached()) {
				return false;
			}
			$guard->recordSubmission();
		} finally {
			$guard->unlock();
		}

		return true;
	}

	/**
	 * Clears the counter of the password reset mails for an address, so the next request sends a link again. MfAuth
	 * calls it after the password of an account was saved. The other counters of the address stay.
	 */
	public static function clearPasswordResetQuota(string $email): void {
		self::addressGuard($email, self::ADDRESS_QUOTA_PASSWORD_RESET)->clear();
	}

	protected static function addressGuard(string $email, int $purpose): FormSubmissionGuard {
		return new FormSubmissionGuard($purpose, MfAuth::normalizeEmail($email), self::ADDRESS_LIMIT, self::THROTTLE_WINDOW, self::ADDRESS_PREFIX);
	}

	protected static function accepted(): array {
		return ['success' => true, 'responseCode' => 202];
	}

	/**
	 * An unusable token: 400 `token_invalid`, or the answer of an unknown route while registration is switched off.
	 */
	protected static function rejectToken(): never {
		if (!self::isRegistrationActive()) {
			// The router's own exception, so status, body and origin match an unknown route exactly.
			(new Router())->handle([\FastRoute\Dispatcher::NOT_FOUND]);
		}

		throw new AppApiException('Invalid token', 400, ['errorcode' => 'token_invalid']);
	}

	/**
	 * A new, unsaved account of a registration, with role app-user only.
	 *
	 * @param array{id: int, email: string, first_name: string, last_name: string} $registration
	 */
	protected static function newAccount(array $registration, string $password): User {
		$users = wire('users');
		$user = wire('pages')->newPage([
			'template' => $users->getTemplate(),
			'pageClass' => $users->getPageClass(),
		]);
		$user->of(false);
		$user->parent = $users->getParent();
		$user->name = self::uniqueUserName($registration['first_name'], $registration['last_name']);
		$user->email = $registration['email'];
		$user->first_name = $registration['first_name'];
		$user->last_name = $registration['last_name'];
		$user->pass = $password;
		$user->addRole('guest');
		$user->addRole(MfAuth::REGISTRATION_ROLE);

		return $user;
	}

	/**
	 * User name from first and last name, with a number appended while the name is taken. It contains no dots: AppApi
	 * looks up a login by user name first and turns the @ of an e-mail address into a hyphen for it. Every address
	 * contains a dot, so no address is read as the name of another account.
	 */
	protected static function uniqueUserName(string $firstName, string $lastName): string {
		$sanitizer = wire('sanitizer');
		$base = $sanitizer->pageName(trim($firstName . ' ' . $lastName), Sanitizer::translate, 40);
		$base = trim((string) preg_replace('/[-_]*\.[-_.]*/', '-', $base), '-_');
		if ($base === '') {
			$base = 'user';
		}

		$users = wire('users');
		for ($number = 1; $number <= 50; $number++) {
			$name = $number === 1 ? $base : $base . '-' . $number;
			if (!$users->get('name=' . $sanitizer->selectorValue($name) . ', include=all')->id) {
				return $name;
			}
		}

		return $base . '-' . bin2hex(random_bytes(4));
	}

	/**
	 * Answer of a successful login for the new account, as AppApi answers a login of this application.
	 */
	protected static function loginResponse(User $user): array {
		$auth = Auth::getInstance();
		$application = $auth->getApplication();
		wire('users')->setCurrentUser($user);

		if ($application instanceof Application && $application->getAuthtype() === Application::authtypeSession) {
			wire('session')->forceLogin($user);
			return ['success' => true, 'username' => $user->name];
		}
		if ($application instanceof Application && $application->getAuthtype() === Application::authtypeSingleJWT) {
			return ['jwt' => $auth->createSingleJWTToken(), 'username' => $user->name];
		}

		return ['refresh_token' => $auth->createRefreshToken(), 'username' => $user->name];
	}

	/**
	 * Mails go to addresses that anybody can enter, so they contain no text from the request.
	 */
	protected static function sendConfirmationMail(string $email, string $token): void {
		$base = self::mailBaseUrl('registration-confirm');
		if ($base === null) {
			return;
		}
		$link = $base . self::CONFIRM_PATH . '?token=' . rawurlencode($token);
		$site = self::siteName($base);

		$subject = sprintf(__('Bestätige deine Registrierung bei %s'), $site);
		$greeting = __('Hallo,');
		$intro = sprintf(__('du hast dich bei %s registriert. Bitte bestätige deine E-Mail-Adresse mit diesem Link und lege dein Passwort fest:'), $site);
		$validity = __('Der Link ist 24 Stunden gültig. Erst mit der Bestätigung wird dein Konto angelegt.');
		$ignore = __('Hast du dich nicht registriert? Dann ignorier diese Mail einfach.');

		MfAuth::sendMail(
			'registration-confirm',
			$email,
			$subject,
			self::plainMail([$greeting, $intro, $link, $validity, $ignore]),
			self::htmlMail([$greeting, $intro], $link, [$validity, $ignore])
		);
	}

	protected static function sendExistingAccountMail(string $email): void {
		$base = self::mailBaseUrl('registration-existing-account');
		if ($base === null) {
			return;
		}
		$link = $base . self::PASSWORD_FORGOT_PATH;
		$site = self::siteName($base);

		$subject = sprintf(__('Du hast schon ein Konto bei %s'), $site);
		$greeting = __('Hallo,');
		$intro = sprintf(__('mit deiner E-Mail-Adresse wollte sich gerade jemand bei %s registrieren. Für diese Adresse gibt es aber schon ein Konto.'), $site);
		$forgot = __('Wenn du dein Passwort vergessen hast, kannst du hier ein neues festlegen:');
		$ignore = __('Wenn du das nicht warst, kannst du diese E-Mail ignorieren.');

		MfAuth::sendMail(
			'registration-existing-account',
			$email,
			$subject,
			self::plainMail([$greeting, $intro, $forgot, $link, $ignore]),
			self::htmlMail([$greeting, $intro, $forgot], $link, [$ignore])
		);
	}

	protected static function sendPasswordResetMail(User $user, string $email, string $token): void {
		$base = self::mailBaseUrl('password-reset');
		if ($base === null) {
			return;
		}
		$link = $base . self::PASSWORD_RESET_PATH . '?token=' . rawurlencode($token);
		$site = self::siteName($base);

		$subject = sprintf(__('Neues Passwort für dein Konto bei %s'), $site);
		$greeting = self::greeting(self::storedFirstName($user));
		$intro = sprintf(__('für dein Konto bei %s wurde ein neues Passwort angefordert. Mit diesem Link kannst du es festlegen:'), $site);
		$validity = __('Der Link ist eine Stunde gültig und funktioniert nur einmal.');
		$ignore = __('Hast du kein neues Passwort angefordert? Dann ignorier diese Mail einfach, dein Passwort bleibt, wie es ist.');

		MfAuth::sendMail(
			'password-reset',
			$email,
			$subject,
			self::plainMail([$greeting, $intro, $link, $validity, $ignore]),
			self::htmlMail([$greeting, $intro], $link, [$validity, $ignore])
		);
	}

	/**
	 * Confirmation link to a new address. The address was typed by the logged-in user and may belong to someone
	 * else, so the mail does not name the account.
	 */
	protected static function sendEmailConfirmMail(string $email, string $token): void {
		$base = self::mailBaseUrl('email-change-confirm');
		if ($base === null) {
			return;
		}
		$link = $base . self::EMAIL_CONFIRM_PATH . '?token=' . rawurlencode($token);
		$site = self::siteName($base);

		$subject = sprintf(__('Bestätige deine neue E-Mail-Adresse bei %s'), $site);
		$greeting = __('Hallo,');
		$intro = sprintf(__('diese E-Mail-Adresse soll künftig für ein Konto bei %s gelten. Bitte bestätige sie mit diesem Link:'), $site);
		$validity = __('Der Link ist 24 Stunden gültig. Erst mit der Bestätigung gilt die neue Adresse.');
		$ignore = __('Hast du das nicht angefordert? Dann ignorier diese Mail einfach.');

		MfAuth::sendMail(
			'email-change-confirm',
			$email,
			$subject,
			self::plainMail([$greeting, $intro, $link, $validity, $ignore]),
			self::htmlMail([$greeting, $intro], $link, [$validity, $ignore])
		);
	}

	/**
	 * Mail to a new address that already belongs to an account, instead of a confirmation link.
	 */
	protected static function sendEmailTakenMail(string $email): void {
		$base = self::mailBaseUrl('email-change-existing-account');
		if ($base === null) {
			return;
		}
		$link = $base . self::PASSWORD_FORGOT_PATH;
		$site = self::siteName($base);

		$subject = sprintf(__('Du hast schon ein Konto bei %s'), $site);
		$greeting = __('Hallo,');
		$intro = sprintf(__('diese E-Mail-Adresse sollte gerade für ein Konto bei %s eingetragen werden. Für diese Adresse gibt es aber schon ein Konto.'), $site);
		$forgot = __('Wenn du dein Passwort vergessen hast, kannst du hier ein neues festlegen:');
		$ignore = __('Wenn du das nicht warst, kannst du diese E-Mail ignorieren.');

		MfAuth::sendMail(
			'email-change-existing-account',
			$email,
			$subject,
			self::plainMail([$greeting, $intro, $forgot, $link, $ignore]),
			self::htmlMail([$greeting, $intro, $forgot], $link, [$ignore])
		);
	}

	/**
	 * Notice to the current address that a change was requested. It does not contain the new address.
	 */
	protected static function sendEmailChangeNotice(User $user, string $email): void {
		$base = self::mailBaseUrl('email-change-notice');
		if ($base === null) {
			return;
		}
		$link = $base . self::PASSWORD_FORGOT_PATH;
		$site = self::siteName($base);

		$subject = sprintf(__('Neue E-Mail-Adresse für dein Konto bei %s angefordert'), $site);
		$greeting = self::greeting(self::storedFirstName($user));
		$intro = sprintf(__('für dein Konto bei %s wurde gerade eine neue E-Mail-Adresse angefordert. Sie gilt erst, wenn sie über den Link bestätigt wird, den wir an die neue Adresse geschickt haben.'), $site);
		$warning = __('Warst du das nicht? Dann lege bitte gleich ein neues Passwort fest. Damit werden alle Anmeldungen beendet und die Änderung kann nicht mehr bestätigt werden:');

		MfAuth::sendMail(
			'email-change-notice',
			$email,
			$subject,
			self::plainMail([$greeting, $intro, $warning, $link]),
			self::htmlMail([$greeting, $intro, $warning], $link, [])
		);
	}

	/**
	 * Mail to the previous address after a change. It does not contain the new address and does not offer a new
	 * password: this address no longer belongs to the account, so it would not get a link.
	 */
	protected static function sendEmailChangeDoneMail(User $user, string $email): void {
		$base = self::mailBaseUrl('email-change-done');
		if ($base === null) {
			return;
		}
		$link = self::contactUrl($base);
		$site = self::siteName($base);

		$subject = sprintf(__('Die E-Mail-Adresse deines Kontos bei %s wurde geändert'), $site);
		$greeting = self::greeting(self::storedFirstName($user));
		$intro = sprintf(__('für dein Konto bei %s gilt jetzt eine neue E-Mail-Adresse. An deine bisherige Adresse schicken wir dir deshalb keine Mails zu deinem Konto mehr.'), $site);
		$warning = $link !== null
			? __('Warst du das nicht? Dann melde dich bitte gleich über unsere Kontaktseite bei uns:')
			: __('Warst du das nicht? Dann melde dich bitte gleich bei uns.');

		MfAuth::sendMail(
			'email-change-done',
			$email,
			$subject,
			self::plainMail(array_filter([$greeting, $intro, $warning, $link])),
			self::htmlMail([$greeting, $intro, $warning], $link, [])
		);
	}

	/**
	 * Frontend URL of the contact page, or null if it is missing or not public.
	 */
	protected static function contactUrl(string $base): ?string {
		$page = wire('pages')->get(self::CONTACT_PAGE_PATH);
		if (!$page->id || !wire('modules')->get('Twack')->getService('PublicVisibilityService')->isPublicPage($page)) {
			return null;
		}

		return $base . self::CONTACT_PAGE_PATH;
	}

	protected static function sendAccountDeletedMail(string $email, string $firstName): void {
		$base = self::mailBaseUrl('account-deleted');
		if ($base === null) {
			return;
		}
		$site = self::siteName($base);

		$subject = sprintf(__('Dein Konto bei %s wurde gelöscht'), $site);
		$greeting = self::greeting($firstName);
		$intro = sprintf(__('dein Konto bei %s wurde gerade gelöscht. Alle Anmeldungen damit sind beendet.'), $site);
		$note = __('Diese E-Mail ist nur eine Bestätigung, du musst nichts weiter tun.');

		MfAuth::sendMail(
			'account-deleted',
			$email,
			$subject,
			self::plainMail([$greeting, $intro, $note]),
			self::htmlMail([$greeting, $intro, $note], null, [])
		);
	}

	/**
	 * The stored first name of an account for the greeting of its mails (the only text of an account in a mail).
	 */
	protected static function storedFirstName(User $user): string {
		return trim(wire('sanitizer')->text((string) $user->getUnformatted('first_name'), ['maxLength' => self::NAME_MAX_LENGTH]));
	}

	protected static function greeting(string $firstName): string {
		return $firstName !== '' ? sprintf(__('Hallo %s,'), $firstName) : __('Hallo,');
	}

	/**
	 * @param string[] $paragraphs
	 */
	protected static function plainMail(array $paragraphs): string {
		return implode("\r\n\r\n", $paragraphs) . "\r\n";
	}

	/**
	 * @param string[] $before Paragraphs before the link
	 * @param string|null $link Link, or null for a mail without link
	 * @param string[] $after Paragraphs after the link
	 */
	protected static function htmlMail(array $before, ?string $link, array $after): string {
		$sanitizer = wire('sanitizer');
		$html = '';
		foreach ($before as $paragraph) {
			$html .= '<p>' . $sanitizer->entities($paragraph) . '</p>';
		}
		if ($link !== null) {
			$html .= '<p><a href="' . $sanitizer->entities($link) . '">' . $sanitizer->entities($link) . '</a></p>';
		}
		foreach ($after as $paragraph) {
			$html .= '<p>' . $sanitizer->entities($paragraph) . '</p>';
		}

		return $html;
	}

	/**
	 * Base URL for the links of an account mail (MfAuth::frontendBaseUrl()), or null if none is configured: then the
	 * mail is not sent and the log notes its type. The answer to the client stays the same.
	 */
	protected static function mailBaseUrl(string $type): ?string {
		$base = MfAuth::frontendBaseUrl();
		if ($base === '') {
			wire('log')->save(MfAuth::logName, 'Account mail not sent (no frontend base URL configured): ' . $type);
			return null;
		}

		return $base;
	}

	/**
	 * Name of the site for mail subjects: the short text of the configuration page, else the host of the frontend
	 * base URL (never the host of the request).
	 */
	protected static function siteName(string $baseUrl): string {
		$configPage = wire('pages')->get('template.name=configuration');
		if ($configPage->id && $configPage->template->hasField('short_text') && trim((string) $configPage->short_text) !== '') {
			return trim((string) $configPage->short_text);
		}

		return (string) parse_url($baseUrl, PHP_URL_HOST);
	}
}
