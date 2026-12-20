<?php
namespace ProcessWire;

class Alerts extends TwackComponent {
	/**
	 * Icon names an alert may carry (values of the field alert_icon).
	 */
	const ICONS = ['calendar', 'ticket', 'star', 'megaphone', 'musical-notes', 'people', 'gift', 'heart', 'mail', 'time', 'information-circle', 'warning'];

	/**
	 * Theme colors an alert may carry (values of the field theme_color).
	 */
	const COLORS = ['primary', 'secondary', 'success', 'warning', 'error', 'info'];

	const SEVERITIES = ['success', 'info', 'warning', 'error'];

	/**
	 * Keys of the project output (see ProjectService::getProjectAjax()) that
	 * an alert delivers.
	 */
	const PROJECT_KEYS = ['id', 'title', 'logo_square', 'theme_vars'];

	public function __construct($args) {
		parent::__construct($args);

		if (!isset($args['useField']) || !is_string($args['useField']) || empty($args['useField'])) {
			$args['useField'] = 'alerts';
		}
		if (!wire('fields')->get($args['useField'])) {
			throw new ComponentNotInitializedException('Alerts', 'There is no field with the name "%1$s"!', $args['useField']);
		}

		$this->fieldName = $args['useField'];
	}

	public function getAjax($ajaxArgs = []) {
		$output = [];

		if ($this->page->template->hasField($this->fieldName)) {
			foreach ($this->page->get($this->fieldName) as $alert) {
				$item = $this->getAlertOutput($alert);
				if ($item !== null) {
					$output[] = $item;
				}
			}
		}

		return $output;
	}

	/**
	 * Output of one alert, or null if it is unpublished. The loaded field
	 * value leaves out unpublished alerts only with output formatting.
	 * @param Page $alert
	 * @return array|null
	 */
	public function getAlertOutput(Page $alert) {
		if (!$alert->id || $alert->isUnpublished()) {
			return null;
		}

		$item = [
			'id' => $alert->id,
			'title' => $alert->title,
			'text' => AppApi::replaceRootLinksInText($alert->text),
			'severity' => $this->getOptionValue($alert, 'alert_severity', self::SEVERITIES),
			'color' => $this->getOptionValue($alert, 'theme_color', self::COLORS),
			'icon' => $this->getIcon($alert),
			'closable' => $alert->template->hasField('closable') && (bool) $alert->closable,
		];

		$project = $this->getProjectOutput($alert);
		if ($project !== null) {
			$item['project'] = $project;
		}

		return $item;
	}

	/**
	 * Value of a single select options field, or null if the alert's template
	 * lacks the field, nothing is selected or the value is not one of $allowed.
	 * @param Page $alert
	 * @param string $fieldName
	 * @param string[] $allowed
	 * @return string|null
	 */
	protected function getOptionValue(Page $alert, $fieldName, array $allowed) {
		if (!$alert->template->hasField($fieldName)) {
			return null;
		}

		$value = $alert->get($fieldName);
		if ($value instanceof SelectableOptionArray) {
			$value = $value->first();
		}
		if (!($value instanceof SelectableOption)) {
			return null;
		}

		return in_array($value->value, $allowed, true) ? $value->value : null;
	}

	/**
	 * Icon from alert_icon. While alert_icon is empty or missing on the
	 * alert's template, a value of the older field ionicon is used if it is
	 * one of the known icons.
	 * @param Page $alert
	 * @return string|null
	 */
	protected function getIcon(Page $alert) {
		$icon = $this->getOptionValue($alert, 'alert_icon', self::ICONS);
		if ($icon !== null) {
			return $icon;
		}

		if (!$alert->template->hasField('ionicon')) {
			return null;
		}

		$legacy = trim((string) $alert->get('ionicon'));

		return in_array($legacy, self::ICONS, true) ? $legacy : null;
	}

	/**
	 * The project linked in alert_project, reduced to PROJECT_KEYS, or null if
	 * there is none, it is unpublished (left out of the loaded field value)
	 * or the current user may not view it. Visibility is decided on every
	 * call, since the loaded field value may stay in memory across users.
	 * @param Page $alert
	 * @return array|null
	 */
	protected function getProjectOutput(Page $alert) {
		if (!$alert->template->hasField('alert_project')) {
			return null;
		}

		$project = $alert->get('alert_project');
		if (!($project instanceof Page) || !$project->id || $project->template->name !== 'project' || !$project->viewable()) {
			return null;
		}

		// Only the keys of PROJECT_KEYS, not the whole project output.
		$output = [
			'id' => $project->id,
			'title' => $project->title,
		];

		if ($project->template->hasField('logo_square') && $project->logo_square) {
			$output['logo_square'] = AppApi::getAjaxOf($project->logo_square);
		}

		if ($project->template->hasField('theme_vars') && $project->theme_vars) {
			$output['theme_vars'] = AppApi::getAjaxOf($project->theme_vars);
		}

		return $output;
	}
}
