<?php

declare(strict_types=1);
namespace Tests\Support;

use ProcessWire\MfAuth;

use function ProcessWire\wire;

/**
 * Sets tables of MfAuth aside for tests that need a database without them. The names of the backups are fixed, so the
 * bootstrap of the next run puts them back if a run was aborted in between.
 */
final class MfAuthTables {
	private const TABLES = [MfAuth::tableRegistrations, MfAuth::tableSessions];

	private const SUFFIX = '_test_backup';

	public static function setAside(string $table): void {
		wire('database')->exec('RENAME TABLE `' . $table . '` TO `' . $table . self::SUFFIX . '`');
	}

	/**
	 * Puts every table back that is set aside, in place of one that was created meanwhile.
	 */
	public static function putBack(): void {
		$database = wire('database');
		foreach (self::TABLES as $table) {
			$backup = $table . self::SUFFIX;
			if ($database->query('SHOW TABLES LIKE ' . $database->quote($backup))->rowCount() === 0) {
				continue;
			}
			$database->exec('DROP TABLE IF EXISTS `' . $table . '`');
			$database->exec('RENAME TABLE `' . $backup . '` TO `' . $table . '`');
		}
	}
}
