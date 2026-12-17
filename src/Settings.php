<?php

declare( strict_types=1 );

namespace PV\MsSso;

use function _doing_it_wrong;
use function apply_filters;
use function array_diff;
use function array_key_exists;
use function array_keys;
use function array_map;
use function esc_html;
use function filter_var;
use function get_blog_details;
use function get_current_network_id;
use function get_main_site_id;
use function get_network_option;
use function get_site;
use function has_filter;
use function implode;
use function is_array;
use function is_bool;
use function update_network_option;
use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_BOOLEAN;
use WP_Site;

/**
 * Per-network SSO configuration, stored as the network option "pv_wpms_sso".
 *
 * One settings row per network; a network pointing its idp_blog_id at a site of
 * another network (same database) is what makes cross-network SSO work.
 */
final class Settings {

	public const OPTION_NAME     = 'pv_wpms_sso';
	public const SETTINGS_FILTER = 'pv_ms_sso/settings';

	public const SOURCE_FILTER         = 'filter';
	public const SOURCE_INVALID_FILTER = 'invalid_filter';
	public const SOURCE_DATABASE       = 'database';

	public const SCOPE_SUPER_ADMINS  = 'super_admins';
	public const SCOPE_SITE_MEMBERS  = 'site_members';
	public const SCOPE_NETWORK_USERS = 'network_users';

	private const SCOPES = [
		self::SCOPE_SUPER_ADMINS,
		self::SCOPE_SITE_MEMBERS,
		self::SCOPE_NETWORK_USERS,
	];

	/**
	 * @var array{enabled: bool, idp_blog_id: int, scope: string, button_label: string, auto_sign_in: bool}
	 */
	private const DEFAULTS = [
		'enabled'       => true,
		'idp_blog_id'   => 0,
		'scope'         => self::SCOPE_SUPER_ADMINS,
		'button_label'  => '',
		'auto_sign_in'  => true,
	];

	/**
	 * Pure: merges raw stored input with defaults and validation. No WordPress calls.
	 *
	 * @param array<string, mixed> $rawSettings
	 * @return array{enabled: bool, idp_blog_id: int, scope: string, button_label: string, auto_sign_in: bool}
	 */
	public static function mergeWithDefaults( array $rawSettings ): array {
		$scope = isset( $rawSettings['scope'] ) && is_string( $rawSettings['scope'] )
			? $rawSettings['scope']
			: '';

		return array_merge( self::DEFAULTS, [
			'enabled'       => self::boolSetting( $rawSettings, 'enabled', self::DEFAULTS['enabled'] ),
			'idp_blog_id'   => self::intSetting( $rawSettings, 'idp_blog_id' ),
			'scope'         => in_array( $scope, self::SCOPES, true ) ? $scope : self::DEFAULTS['scope'],
			'button_label'  => isset( $rawSettings['button_label'] ) && is_string( $rawSettings['button_label'] )
				? trim( $rawSettings['button_label'] )
				: self::DEFAULTS['button_label'],
			'auto_sign_in'  => self::boolSetting( $rawSettings, 'auto_sign_in', self::DEFAULTS['auto_sign_in'] ),
		] );
	}

	/** @param array<string, mixed> $rawSettings */
	private static function boolSetting( array $rawSettings, string $settingName, bool $default ): bool {
		if ( ! array_key_exists( $settingName, $rawSettings ) ) {
			return $default;
		}

		$parsed = filter_var( $rawSettings[ $settingName ], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );

		return is_bool( $parsed ) ? $parsed : $default;
	}

	/** @param array<string, mixed> $rawSettings */
	private static function intSetting( array $rawSettings, string $settingName ): int {
		$value = $rawSettings[ $settingName ] ?? 0;

		return max( 0, is_numeric( $value ) ? (int) $value : 0 );
	}

	/**
	 * Resolve network settings and their source without reading the database
	 * when the short-circuit code filter responds. Non-null invalid filter
	 * returns fail closed with SSO disabled and zero database access.
	 *
	 * @return array{settings: array{enabled: bool, idp_blog_id: int, scope: string, button_label: string, auto_sign_in: bool}, filtered: bool, source: 'filter'|'invalid_filter'|'database'}
	 */
	public static function resolveForNetwork( int $networkId ): array {
		$filterResult = self::readFilterForNetwork( $networkId );
		if ( self::SOURCE_FILTER === $filterResult['source'] ) {
			return [
				'settings' => self::mergeWithDefaults( $filterResult['settings'] ),
				'filtered' => true,
				'source'   => self::SOURCE_FILTER,
			];
		}
		if ( self::SOURCE_INVALID_FILTER === $filterResult['source'] ) {
			return [
				'settings' => self::mergeWithDefaults( [ 'enabled' => false ] ),
				'filtered' => true,
				'source'   => self::SOURCE_INVALID_FILTER,
			];
		}

		return [
			'settings' => self::mergeWithDefaults( self::storedRawSettings( $networkId ) ),
			'filtered' => false,
			'source'   => self::SOURCE_DATABASE,
		];
	}

	/**
	 * @return array{enabled: bool, idp_blog_id: int, scope: string, button_label: string, auto_sign_in: bool}
	 */
	public static function forNetwork( int $networkId ): array {
		return self::resolveForNetwork( $networkId )['settings'];
	}

	public static function isFilteredForNetwork( int $networkId ): bool {
		return self::SOURCE_DATABASE !== self::readFilterForNetwork( $networkId )['source'];
	}

	/** @return 'filter'|'invalid_filter'|'database' */
	public static function filterSourceForNetwork( int $networkId ): string {
		return self::readFilterForNetwork( $networkId )['source'];
	}

	/**
	 * The network the current site belongs to. get_current_network_id() answers
	 * for whatever network was switched to last, and code that calls WP Multi
	 * Network's switch_to_network() may not have switched back. A sign-in must
	 * not follow another network's settings or super admins because of that.
	 */
	public static function networkIdOfThisSite(): int {
		$site = get_site();

		return $site instanceof WP_Site && (int) $site->site_id > 0 ? (int) $site->site_id : get_current_network_id();
	}

	public static function isEnabled( ?int $networkId = null ): bool {
		return self::forNetwork( $networkId ?? self::networkIdOfThisSite() )['enabled'];
	}

	/** Sign in at once when the login-page session check finds a session (decision 0012). */
	public static function autoSignIn( ?int $networkId = null ): bool {
		return self::forNetwork( $networkId ?? self::networkIdOfThisSite() )['auto_sign_in'];
	}

	public static function scope( ?int $networkId = null ): string {
		return self::forNetwork( $networkId ?? self::networkIdOfThisSite() )['scope'];
	}

	/**
	 * Resolve the blog ID of the identity site for a network: the configured
	 * designated site when it exists and is usable, otherwise the network's
	 * main site (idp_blog_id = 0 means "root site of this network").
	 */
	public static function resolveIdpBlogId( int $networkId ): int {
		return self::resolveIdpBlogIdFromConfigured( $networkId, self::forNetwork( $networkId )['idp_blog_id'] );
	}

	/**
	 * Resolve the identity site blog ID from an already-loaded idp_blog_id value
	 * without invoking the settings filter again.
	 */
	public static function resolveIdpBlogIdFromConfigured( int $networkId, int $configuredIdpBlogId ): int {
		if ( $configuredIdpBlogId > 0 ) {
			$site = get_blog_details( $configuredIdpBlogId );
			if ( $site instanceof WP_Site && self::siteIsUsable( $site ) ) {
				return (int) $site->blog_id;
			}
		}

		return (int) get_main_site_id( $networkId );
	}

	/**
	 * @param array<string, mixed> $settings partial or complete settings;
	 *                                       merged over the stored values
	 */
	public static function save( int $networkId, array $settings ): bool {
		if ( self::isFilteredForNetwork( $networkId ) ) {
			_doing_it_wrong(
				__METHOD__,
				'Network SSO settings are configured via the pv_ms_sso/settings filter and cannot be saved to the database.',
				'0.4.0'
			);

			return false;
		}

		/** @var array<string, mixed> $currentSettings */
		$currentSettings = self::mergeWithDefaults( self::storedRawSettings( $networkId ) );

		return update_network_option( $networkId, self::OPTION_NAME, self::mergeWithDefaults( array_merge( $currentSettings, $settings ) ) );
	}

	/** @return array{source: 'filter'|'invalid_filter'|'database', settings: array<string, mixed>} */
	private static function readFilterForNetwork( int $networkId ): array {
		if ( ! has_filter( self::SETTINGS_FILTER ) ) {
			return [ 'source' => self::SOURCE_DATABASE, 'settings' => [] ];
		}

		/**
		 * Short-circuit network SSO settings before reading the database.
		 *
		 * Receives (null, $networkId). Return an associative array of settings
		 * (omitted keys take plugin defaults) to configure this network from
		 * code without querying wp_sitemeta, or null to fall back to the
		 * stored network option. Non-null invalid returns fail closed.
		 */
		$filteredRaw = apply_filters( self::SETTINGS_FILTER, null, $networkId );
		if ( null === $filteredRaw ) {
			return [ 'source' => self::SOURCE_DATABASE, 'settings' => [] ];
		}

		if ( ! is_array( $filteredRaw ) ) {
			_doing_it_wrong(
				'pv_ms_sso/settings',
				'pv_ms_sso/settings must return an array or null.',
				'0.4.0'
			);

			return [ 'source' => self::SOURCE_INVALID_FILTER, 'settings' => [] ];
		}

		$unknownKeys = array_diff( array_keys( $filteredRaw ), array_keys( self::DEFAULTS ) );
		if ( [] !== $unknownKeys ) {
			_doing_it_wrong(
				'pv_ms_sso/settings',
				esc_html( 'Unknown settings key(s) returned by pv_ms_sso/settings: ' . implode( ', ', array_map( 'strval', $unknownKeys ) ) . '.' ),
				'0.4.0'
			);
		}

		foreach ( [ 'enabled', 'auto_sign_in' ] as $booleanKey ) {
			if ( array_key_exists( $booleanKey, $filteredRaw )
				&& ! is_bool( filter_var( $filteredRaw[ $booleanKey ], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ) ) {
				_doing_it_wrong(
					'pv_ms_sso/settings',
					esc_html( 'Invalid boolean value for "' . $booleanKey . '" returned by pv_ms_sso/settings; failing closed to false.' ),
					'0.4.0'
				);
				$filteredRaw[ $booleanKey ] = false;
			}
		}

		/** @var array<string, mixed> $filteredRaw */
		return [ 'source' => self::SOURCE_FILTER, 'settings' => $filteredRaw ];
	}

	/** @return array<string, mixed> */
	private static function storedRawSettings( int $networkId ): array {
		$storedSettings = get_network_option( $networkId, self::OPTION_NAME, [] );

		/** @var array<string, mixed> $rawSettings */
		$rawSettings = is_array( $storedSettings ) ? $storedSettings : [];

		return $rawSettings;
	}

	private static function siteIsUsable( WP_Site $site ): bool {
		return '1' !== (string) $site->deleted
			&& '1' !== (string) $site->archived
			&& '1' !== (string) $site->spam;
	}
}
