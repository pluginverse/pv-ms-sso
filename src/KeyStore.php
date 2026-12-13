<?php

declare( strict_types=1 );

namespace PV\MsSso;

use function _doing_it_wrong;
use function add_option;
use function apply_filters;
use function constant;
use function defined;
use function esc_html;
use function get_blog_option;
use function has_filter;
use function is_string;
use function preg_match;
use function restore_current_blog;
use function switch_to_blog;
use function update_option;

/**
 * The HMAC signing key for SSO tickets, stored as an autoload-off option on the
 * IdP site itself, so every network in the same database can read the same key.
 *
 * The pv_ms_sso/signing_key filter (for secret-vault functions or per-IdP keys)
 * and the PV_MS_SSO_KEY constant in wp-config override the stored key without
 * reading the database.
 */
final class KeyStore {

	public const OPTION_NAME        = 'pv_wpms_sso_key';
	public const CONSTANT_NAME      = 'PV_MS_SSO_KEY';
	public const SIGNING_KEY_FILTER = 'pv_ms_sso/signing_key';

	public const SOURCE_FILTER         = 'filter';
	public const SOURCE_INVALID_FILTER = 'invalid_filter';
	public const SOURCE_CONSTANT       = 'constant';
	public const SOURCE_DATABASE       = 'database';

	private const LEGACY_CONSTANT_NAME = 'PV_WPMS_SSO_KEY';
	private const KEY_HEX_LENGTH       = 64;
	private const FILTER_KEY_PATTERN   = '/^[0-9a-f]{' . self::KEY_HEX_LENGTH . '}$/D';
	// Preserve existing constant validation so secrets read with a trailing newline stay valid.
	private const CONSTANT_KEY_PATTERN = '/^[0-9a-f]{' . self::KEY_HEX_LENGTH . '}$/';

	/**
	 * Resolve the signing key and its source in a single lookup so callers that
	 * need both avoid invoking a vault-backed filter twice. Non-null invalid
	 * filter returns fail closed with an unpersisted random key and zero
	 * database reads or writes.
	 *
	 * @return array{key: string, source: 'filter'|'invalid_filter'|'constant'|'database'}
	 */
	public static function resolveForBlog( int $idpBlogId ): array {
		$configured = self::configuredKeyWithSource( $idpBlogId );
		if ( null !== $configured ) {
			return $configured;
		}

		$storedKey = get_blog_option( $idpBlogId, self::OPTION_NAME, '' );
		if ( is_string( $storedKey ) && self::KEY_HEX_LENGTH === strlen( $storedKey ) ) {
			return [
				'key'    => $storedKey,
				'source' => self::SOURCE_DATABASE,
			];
		}

		return [
			'key'    => self::storeFreshKeyForBlog( $idpBlogId ),
			'source' => self::SOURCE_DATABASE,
		];
	}

	public static function getForBlog( int $idpBlogId ): string {
		return self::resolveForBlog( $idpBlogId )['key'];
	}

	/**
	 * Generate and store a fresh key. Rotation invalidates every outstanding
	 * ticket (at most 60 seconds of them) for all networks trusting this site.
	 */
	public static function rotateForBlog( int $idpBlogId ): string {
		$configured = self::configuredKeyWithSource( $idpBlogId );
		if ( null !== $configured ) {
			if ( self::SOURCE_CONSTANT === $configured['source'] ) {
				_doing_it_wrong(
					__METHOD__,
					'The signing key is configured in wp-config. Change the configured key to rotate it.',
					'0.1.0'
				);
			} elseif ( self::SOURCE_INVALID_FILTER === $configured['source'] ) {
				_doing_it_wrong(
					__METHOD__,
					'The pv_ms_sso/signing_key filter returned an invalid value. Fix the filter instead of rotating the key.',
					'0.4.0'
				);
			} else {
				_doing_it_wrong(
					__METHOD__,
					'The signing key is configured via the pv_ms_sso/signing_key filter. Change the configured key to rotate it.',
					'0.4.0'
				);
			}

			return $configured['key'];
		}

		return self::storeFreshKeyForBlog( $idpBlogId );
	}

	public static function fingerprint( string $signingKey ): string {
		return substr( hash( 'sha256', 'pv-wpms-sso:fingerprint:' . $signingKey ), 0, 12 );
	}

	/**
	 * Return where a non-database signing key comes from for this IdP site, or
	 * null when the database key is used.
	 *
	 * @return 'filter'|'invalid_filter'|'constant'|null
	 */
	public static function configuredKeySource( int $idpBlogId ): ?string {
		$configured = self::configuredKeyWithSource( $idpBlogId );

		return null !== $configured ? $configured['source'] : null;
	}

	private static function storeFreshKeyForBlog( int $idpBlogId ): string {
		$newKey = self::generate();

		switch_to_blog( $idpBlogId );
		if ( ! add_option( self::OPTION_NAME, $newKey, '', false ) ) {
			update_option( self::OPTION_NAME, $newKey );
		}
		restore_current_blog();

		return $newKey;
	}

	private static function generate(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/** @return array{key: string, source: 'filter'|'invalid_filter'|'constant'}|null */
	private static function configuredKeyWithSource( int $idpBlogId ): ?array {
		$filteredResult = self::filteredKeyWithSource( $idpBlogId );
		if ( null !== $filteredResult ) {
			return $filteredResult;
		}

		$constantKey = self::constantKey();
		if ( null !== $constantKey ) {
			return [
				'key'    => $constantKey,
				'source' => self::SOURCE_CONSTANT,
			];
		}

		return null;
	}

	/** @return array{key: string, source: 'filter'|'invalid_filter'}|null */
	private static function filteredKeyWithSource( int $idpBlogId ): ?array {
		if ( ! has_filter( self::SIGNING_KEY_FILTER ) ) {
			return null;
		}

		/**
		 * Short-circuit the HMAC signing key for an identity site before
		 * checking wp-config constants or reading the database.
		 *
		 * Receives (null, $idpBlogId). Return 64 lowercase hexadecimal
		 * characters (bin2hex(random_bytes(32))) to supply the signing key from
		 * code or a secret vault, or null to fall back to PV_MS_SSO_KEY or
		 * database storage. Any other non-null return fails closed without
		 * reading or writing the database.
		 */
		$filteredKey = apply_filters( self::SIGNING_KEY_FILTER, null, $idpBlogId );
		if ( null === $filteredKey ) {
			return null;
		}

		if ( ! is_string( $filteredKey ) || 1 !== preg_match( self::FILTER_KEY_PATTERN, $filteredKey ) ) {
			_doing_it_wrong(
				self::SIGNING_KEY_FILTER,
				'pv_ms_sso/signing_key must return null or 64 lowercase hexadecimal characters (bin2hex(random_bytes(32))).',
				'0.4.0'
			);

			return [
				'key'    => self::generate(),
				'source' => self::SOURCE_INVALID_FILTER,
			];
		}

		return [
			'key'    => $filteredKey,
			'source' => self::SOURCE_FILTER,
		];
	}

	private static function constantKey(): ?string {
		$constantName = defined( self::CONSTANT_NAME ) ? self::CONSTANT_NAME : self::LEGACY_CONSTANT_NAME;
		if ( ! defined( $constantName ) ) {
			return null;
		}

		$constantValue = constant( $constantName );
		$constantKey   = is_string( $constantValue ) ? $constantValue : '';
		if ( 1 !== preg_match( self::CONSTANT_KEY_PATTERN, $constantKey ) ) {
			_doing_it_wrong(
				esc_html( $constantName ),
				esc_html( $constantName . ' must be 64 hexadecimal characters (bin2hex(random_bytes(32))).' ),
				'0.1.0'
			);

			return null;
		}

		return $constantKey;
	}
}
