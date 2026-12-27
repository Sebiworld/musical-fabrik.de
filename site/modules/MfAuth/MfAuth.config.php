<?php
namespace ProcessWire;

// Admin texts are English in the source and translated in the admin (Setup > Languages).
$config = [
	'activate_login' => [
		'type' => 'checkbox',
		'label' => __('Activate Login'),
		'notes' => __('Will activate the login functionality.')
	],
	'activate_registration' => [
		'type' => 'checkbox',
		'label' => __('Activate registration'),
		'notes' => __('Visitors can create an account themselves; the account is created when they confirm the link in their e-mail and choose a password. While this is off, the registration routes answer like unknown routes, but confirmation links of registrations that are still open keep working.'),
		'value' => 0
	],
];
