<?php
namespace ProcessWire;

require_once wire('config')->paths->AppApi . 'vendor/autoload.php';
require_once wire('config')->paths->AppApi . 'classes/AppApiHelper.php';

require_once __DIR__ . '/AppApiTest.class.php';
require_once __DIR__ . '/GeneralApi.class.php';
require_once __DIR__ . '/ConfigApi.class.php';
require_once __DIR__ . '/ProjectApi.class.php';
require_once __DIR__ . '/ProjectRolesApi.class.php';
require_once __DIR__ . '/PageListApi.class.php';
require_once __DIR__ . '/PerformanceApi.class.php';
require_once __DIR__ . '/PageUnlockApi.class.php';
require_once __DIR__ . '/AccountApi.class.php';

// Route tpage (module Twack >= 2.4.0): answer pages the user may not view with 404 like missing pages.
if (property_exists(TwackApiAccess::class, 'hideInaccessiblePages')) {
	TwackApiAccess::$hideInaccessiblePages = true;
}

$routes = [
	'auth' => [
		['GET', '', GeneralApi::class, 'currentUser', [], [
			// documentation
			'summary' => 'Get the current user',
			'description' => 'Get the user from the current session. Roles of projects that are not released yet, and permissions that only these roles grant, are left out for users who may not see such projects.',
			'tags' => ['Authentication'],
			'security' => [
				['apiKey' => []],
				['bearerAuth' => []]
			],
			'parameters' => [],
			'responses' => [
				'200' => [
					'description' => 'Successfull operation',
					'content' => [
						'application/json' => [
							'schema' => [
								'required' => ['id', 'name', 'loggedIn', 'roles', 'permissions'],
								'type' => 'object',
								'properties' => [
									'id' => [
										'type' => 'integer',
										'format' => 'int64',
										'example' => 42
									],
									'name' => [
										'type' => 'string',
										'example' => 'sebi'
									],
									'email' => [
										'type' => 'string',
										'description' => 'Login address of the account (empty for guests)'
									],
									'account_managed_in_admin' => [
										'type' => 'boolean',
										'description' => 'Superuser or a role with page-edit: address, password and deletion are handled in the admin'
									],
									'loggedIn' => [
										'type' => 'boolean'
									],
									'nickname' => [
										'type' => 'string',
										'example' => 'Sebi'
									],
									'roles' => [
										'type' => 'array',
										'items' => [
											'required' => ['id', 'name'],
											'type' => 'object',
											'properties' => [
												'id' => [
													'type' => 'integer',
													'format' => 'int64',
													'example' => 42
												],
												'name' => [
													'type' => 'string',
													'example' => 'guest'
												],
												'title' => [
													'type' => 'string',
													'example' => 'Guest'
												],
												'description' => [
													'type' => 'string',
													'example' => 'This is the guest role.'
												],
											]
										]
									],
									'permissions' => [
										'type' => 'array',
										'items' => [
											'required' => ['id', 'name'],
											'type' => 'object',
											'properties' => [
												'id' => [
													'type' => 'integer',
													'format' => 'int64',
													'example' => 42
												],
												'name' => [
													'type' => 'string',
													'example' => 'page-view'
												],
												'title' => [
													'type' => 'string',
													'example' => 'Page: View'
												],
											]
										]
									]
								]
							]
						]
					]
				]
			]
		]],
	],

	'configuration' => [
		['OPTIONS', '', ['GET'], [], []],
		['GET', '', ConfigApi::class, 'getConfiguration'],
	],

	'menues' => [
		['OPTIONS', '', ['GET'], [], []],
		['GET', '', ConfigApi::class, 'getMenues'],
	],

	'projects' => [
		['OPTIONS', '', ['GET'], [], []],
		['GET', '', ProjectApi::class, 'getProjects'],
		['OPTIONS', '{id:\d+}', ['GET']],
		['GET', '{id:\d+}', ProjectApi::class, 'getProjectDetail']
	],

	'page-list' => [
		'items' => [
			['OPTIONS', '', ['GET'], [], []],
			['GET', '', PageListApi::class, 'getPageListItems'],
			['OPTIONS', '{id:\d+}', ['GET']],
			['GET', '{id:\d+}', PageListApi::class, 'getPageListItems']
		],
	],

	'project-roles' => [
		['OPTIONS', '', ['GET'], [], []],
		['GET', '', ProjectRolesApi::class, 'getProjectRoles'],
		['OPTIONS', '{id:\d+}', ['GET']],
		['GET', '{id:\d+}', ProjectRolesApi::class, 'getProjectRoles']
	],

	'performances' => [
		['OPTIONS', 'next', ['GET']],
		['GET', 'next', PerformanceApi::class, 'getNextPerformances'],
		['OPTIONS', '{id:\d+}', ['GET']],
		['GET', '{id:\d+}', PerformanceApi::class, 'getPerformance']
	],

	'project-portraits' => [
		['OPTIONS', '', ['GET'], [], []],
		['GET', '', ProjectRolesApi::class, 'getProjectPortraits']
	],

	'page-unlock' => [
		['OPTIONS', '{id:\d+}', ['POST']],
		['POST', '{id:\d+}', PageUnlockApi::class, 'unlockPage']
	],

	// Self-registration: the registration routes exist only while the MfAuth setting "activate_registration" is on.
	// Account management (password, address, profile, logout everywhere, deletion) is always available.
	'account' => array_merge(AccountApi::routes(AccountApi::isRegistrationActive()), AccountApi::managementRoutes())
];
