<?php

declare( strict_types=1 );

if ( ! class_exists( 'WP_CLI', false ) ) {
	/**
	 * Lightweight WP_CLI double for integration tests running outside the
	 * WP-CLI runtime.
	 */
	final class WP_CLI {
		/** @var array<int, string> */
		public static array $logs = [];

		/** @var array<int, string> */
		public static array $warnings = [];

		/** @var array<int, string> */
		public static array $successes = [];

		public static function reset(): void {
			self::$logs      = [];
			self::$warnings  = [];
			self::$successes = [];
		}

		public static function log( string $message ): void {
			self::$logs[] = $message;
		}

		public static function warning( string $message ): void {
			self::$warnings[] = $message;
		}

		public static function success( string $message ): void {
			self::$successes[] = $message;
		}

		public static function error( string $message ): never {
			throw new \RuntimeException( $message );
		}
	}
}
