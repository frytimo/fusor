<?php

namespace Frytimo\Fusor\resources\classes;

/**
 * Single logging path for Fusor.
 *
 * Messages go to syslog (ident 'FusionPBX Fusor', facility LOG_USER) and, when
 * FUSOR_LOG_FILE or the .env log_file setting is a path, are appended to that file.
 */
class fusor_logger {
	private const SYSLOG_IDENT = 'FusionPBX Fusor';

	private static bool $initialized = false;
	private static ?string $log_file = null;

	/**
	 * Open syslog and resolve the optional log file once per process.
	 *
	 * @return void
	 */
	public static function initialize(): void {
		if (self::$initialized) {
			return;
		}

		self::$initialized = true;
		$path = trim((string) (getenv('FUSOR_LOG_FILE') ?: ($_ENV['log_file'] ?? '')));
		self::$log_file = ($path === '' || $path === '/dev/null') ? null : $path;
		openlog(self::SYSLOG_IDENT, LOG_NDELAY | LOG_PID, LOG_USER);
	}

	public static function debug(string $message): void {
		self::log(LOG_DEBUG, $message);
	}

	public static function info(string $message): void {
		self::log(LOG_INFO, $message);
	}

	public static function notice(string $message): void {
		self::log(LOG_NOTICE, $message);
	}

	public static function warning(string $message): void {
		self::log(LOG_WARNING, $message);
	}

	public static function error(string $message): void {
		self::log(LOG_ERR, $message);
	}

	/**
	 * Log a message at the given syslog priority.
	 *
	 * @param int    $priority
	 * @param string $message
	 *
	 * @return void
	 */
	public static function log(int $priority, string $message): void {
		self::initialize();
		syslog($priority, '[fusor] ' . $message);

		if (self::$log_file === null) {
			return;
		}

		$name = match ($priority) {
			LOG_EMERG => 'EMERG',
			LOG_ALERT => 'ALERT',
			LOG_CRIT => 'CRIT',
			LOG_ERR => 'ERROR',
			LOG_WARNING => 'WARNING',
			LOG_NOTICE => 'NOTICE',
			LOG_INFO => 'INFO',
			LOG_DEBUG => 'DEBUG',
			default => 'UNKNOWN',
		};
		$line = '[' . date('Y-m-d H:i:s') . "] [{$name}] [pid " . (getmypid() ?: 'unknown') . "] {$message}" . PHP_EOL;
		@file_put_contents(self::$log_file, $line, FILE_APPEND | LOCK_EX);
	}

	/**
	 * Close the syslog connection.
	 *
	 * @return void
	 */
	public static function close(): void {
		if (self::$initialized) {
			closelog();
			self::$initialized = false;
		}
	}
}
