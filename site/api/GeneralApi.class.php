<?php
namespace ProcessWire;

class GeneralApi {
	/**
	 * The current user. Roles of secret projects (SecretPages) and permissions
	 * that only these roles grant stay hidden from users who may not see
	 * secret pages, also from those who hold such a role: they get them when
	 * the project is released. A permission that any other role of the user
	 * grants stays, also when that role is not shown (api_visible).
	 */
	public static function currentUser($data) {
		$user = wire('user');
		$output = [
			'id' => $user->id,
			'name' => $user->name,
			'email' => (string) $user->email,
			'contact_email' => $user->contact_email,
			'account_managed_in_admin' => MfAuth::isAdminAccount($user),
			'isLoggedIn' => $user->isLoggedIn(),
			'first_name' => $user->first_name,
			'last_name' => $user->last_name,
			'nickname' => $user->short_description,
			'birthdate' => $user->birthdate,
			'description' => $user->description_text,
			'roles' => [],
			'permissions' => []
		];

		$secretPages = wire('secretPages');
		$hideSecrets = !$secretPages->maySee($user);
		$openRoles = [];
		foreach ($user->roles as $item) {
			if ($hideSecrets && $secretPages->isSecretRole($item)) {
				continue;
			}
			$openRoles[] = $item;
			if ($item->template->hasField('api_visible') && !$item->api_visible) {
				continue;
			}
			$output['roles'][] = [
				'id' => $item->id,
				'name' => $item->name,
				'title' => $item->title,
				'description' => $item->short_description,
				'project_id' => !empty($item->project->id) ? $item->project->id : null
			];
		}

		foreach ($user->getPermissions() as $item) {
			if ($item->template->hasField('api_visible') && !$item->api_visible) {
				continue;
			}
			if ($hideSecrets && !self::grantsAny($openRoles, $item)) {
				continue;
			}
			$output['permissions'][] = [
				'id' => $item->id,
				'name' => $item->name,
				'title' => $item->title
			];
		}

		$output['hash'] = md5(json_encode($output));
		if (!empty($data->hash) && $output['hash'] === $data->hash) {
			throw new AppApiException('No new contents', 204, ['errorcode' => 'no_new_contents']);
		}

		return $output;
	}

	/**
	 * Whether one of the roles grants the permission.
	 * @param Role[] $roles
	 * @param Permission $permission
	 * @return bool
	 */
	protected static function grantsAny(array $roles, Permission $permission): bool {
		foreach ($roles as $role) {
			if ($role->permissions->has($permission)) {
				return true;
			}
		}

		return false;
	}
}
