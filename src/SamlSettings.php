<?php

declare( strict_types=1 );

namespace PV\MsSso;

use function _doing_it_wrong;
use function apply_filters;
use function array_diff;
use function array_key_exists;
use function array_keys;
use function array_map;
use function count;
use function esc_html;
use function filter_var;
use function get_current_network_id;
use function get_network_option;
use function has_filter;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function preg_replace;
use function trim;
use function update_network_option;
use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_BOOLEAN;

/**
 * Per-network external SSO (SAML) configuration, stored as the network
 * option "pv_wpms_sso_saml". One IdP per network in v1 (decision 0005).
 *
 * The SAML flow only runs on the network's identity site; these settings
 * describe the IdP application (OneLogin, Okta, ...).
 *
 * @phpstan-type RoleMap array<array-key, list<string>>
 * @phpstan-type SamlSettingsShape array{enabled: bool, idp_entity_id: string, idp_sso_url: string, idp_x509cert: string, button_label: string, auto_provision: bool, role_attribute: string, role_map: RoleMap}
 */
final class SamlSettings {

	public const OPTION_NAME     = 'pv_wpms_sso_saml';
	public const SETTINGS_FILTER = 'pv_ms_sso/saml_settings';

	public const SOURCE_FILTER         = 'filter';
	public const SOURCE_INVALID_FILTER = 'invalid_filter';
	public const SOURCE_DATABASE       = 'database';

	public const DEFAULT_ROLE_ATTRIBUTE = 'groups';

	/**
	 * @var SamlSettingsShape
	 */
	private const DEFAULTS = [
		'enabled'        => false,
		'idp_entity_id'  => '',
		'idp_sso_url'    => '',
		'idp_x509cert'   => '',
		'button_label'   => '',
		'auto_provision' => false,
		'role_attribute' => self::DEFAULT_ROLE_ATTRIBUTE,
		'role_map'       => [],
	];

	/**
	 * Pure: merges raw stored input with defaults and normalization. No WordPress calls.
	 *
	 * @param array<string, mixed> $rawSettings
	 * @return SamlSettingsShape
	 */
	public static function mergeWithDefaults( array $rawSettings ): array {
		return array_merge( self::DEFAULTS, [
			'enabled'        => self::boolSetting( $rawSettings, 'enabled', self::DEFAULTS['enabled'] ),
			'idp_entity_id'  => self::textSetting( $rawSettings, 'idp_entity_id' ),
			'idp_sso_url'    => self::textSetting( $rawSettings, 'idp_sso_url' ),
			'idp_x509cert'   => self::certSetting( $rawSettings ),
			'button_label'   => self::textSetting( $rawSettings, 'button_label' ),
			'auto_provision' => self::boolSetting( $rawSettings, 'auto_provision', self::DEFAULTS['auto_provision'] ),
			'role_attribute' => '' !== self::textSetting( $rawSettings, 'role_attribute' )
				? self::textSetting( $rawSettings, 'role_attribute' )
				: self::DEFAULT_ROLE_ATTRIBUTE,
			'role_map'       => self::roleMapSetting( $rawSettings ),
		] );
	}

	/**
	 * Resolve SAML settings and their source without reading the database when
	 * the short-circuit code filter responds. Non-null invalid filter returns
	 * fail closed with SAML disabled and zero database access.
	 *
	 * @return array{settings: SamlSettingsShape, filtered: bool, source: 'filter'|'invalid_filter'|'database'}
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
	 * @return SamlSettingsShape
	 */
	public static function forNetwork( int $networkId ): array {
		return self::resolveForNetwork( $networkId )['settings'];
	}

	public static function isFilteredForNetwork( int $networkId ): bool {
		return self::SOURCE_DATABASE !== self::readFilterForNetwork( $networkId )['source'];
	}

	/** @param array<string, mixed> $settings partial or complete settings; merged over the stored values */
	public static function save( int $networkId, array $settings ): bool {
		if ( self::isFilteredForNetwork( $networkId ) ) {
			_doing_it_wrong(
				__METHOD__,
				'External single sign-on (SAML) settings are configured via the pv_ms_sso/saml_settings filter and cannot be saved to the database.',
				'0.4.0'
			);

			return false;
		}

		/** @var array<string, mixed> $currentSettings */
		$currentSettings = self::mergeWithDefaults( self::storedRawSettings( $networkId ) );

		return update_network_option( $networkId, self::OPTION_NAME, self::mergeWithDefaults( array_merge( $currentSettings, $settings ) ) );
	}

	public static function isEnabled( ?int $networkId = null ): bool {
		return self::forNetwork( $networkId ?? get_current_network_id() )['enabled'];
	}

	/**
	 * Complete enough to run the flow: enabled plus the three IdP application
	 * values (entity ID, SSO redirect URL, signing certificate).
	 */
	public static function isConfigured( ?int $networkId = null ): bool {
		return self::settingsAreConfigured( self::forNetwork( $networkId ?? get_current_network_id() ) );
	}

	/**
	 * Pure: check whether normalized SAML settings are complete enough to run.
	 *
	 * @param SamlSettingsShape $settings
	 */
	public static function settingsAreConfigured( array $settings ): bool {
		return $settings['enabled']
			&& '' !== $settings['idp_entity_id']
			&& '' !== $settings['idp_sso_url']
			&& '' !== $settings['idp_x509cert'];
	}

	/** @return array{source: 'filter'|'invalid_filter'|'database', settings: array<string, mixed>} */
	private static function readFilterForNetwork( int $networkId ): array {
		if ( ! has_filter( self::SETTINGS_FILTER ) ) {
			return [ 'source' => self::SOURCE_DATABASE, 'settings' => [] ];
		}

		/**
		 * Short-circuit SAML settings before reading the database.
		 *
		 * Receives (null, $networkId). Return an associative array of settings
		 * (omitted keys take plugin defaults) to configure this network's SAML
		 * IdP from code without querying wp_sitemeta, or null to fall back to
		 * stored settings. Non-null invalid returns fail closed.
		 */
		$filteredRaw = apply_filters( self::SETTINGS_FILTER, null, $networkId );
		if ( null === $filteredRaw ) {
			return [ 'source' => self::SOURCE_DATABASE, 'settings' => [] ];
		}

		if ( ! is_array( $filteredRaw ) ) {
			_doing_it_wrong(
				'pv_ms_sso/saml_settings',
				'pv_ms_sso/saml_settings must return an array or null.',
				'0.4.0'
			);

			return [ 'source' => self::SOURCE_INVALID_FILTER, 'settings' => [] ];
		}

		$unknownKeys = array_diff( array_keys( $filteredRaw ), array_keys( self::DEFAULTS ) );
		if ( [] !== $unknownKeys ) {
			_doing_it_wrong(
				'pv_ms_sso/saml_settings',
				esc_html( 'Unknown settings key(s) returned by pv_ms_sso/saml_settings: ' . implode( ', ', array_map( 'strval', $unknownKeys ) ) . '.' ),
				'0.4.0'
			);
		}

		foreach ( [ 'enabled', 'auto_provision' ] as $booleanKey ) {
			if ( array_key_exists( $booleanKey, $filteredRaw )
				&& ! is_bool( filter_var( $filteredRaw[ $booleanKey ], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ) ) {
				_doing_it_wrong(
					'pv_ms_sso/saml_settings',
					esc_html( 'Invalid boolean value for "' . $booleanKey . '" returned by pv_ms_sso/saml_settings; failing closed to false.' ),
					'0.4.0'
				);
				$filteredRaw[ $booleanKey ] = false;
			}
		}

		/** @var array<string, mixed> $filteredRaw */
		$filteredRoleMap = $filteredRaw['role_map'] ?? [];
		if ( ! is_array( $filteredRoleMap ) || count( $filteredRoleMap, COUNT_RECURSIVE ) !== count( self::roleMapSetting( $filteredRaw ), COUNT_RECURSIVE ) ) {
			_doing_it_wrong(
				'pv_ms_sso/saml_settings',
				'role_map returned by pv_ms_sso/saml_settings must map each group name to a list of role names; other entries are ignored.',
				'0.5.0'
			);
		}

		return [ 'source' => self::SOURCE_FILTER, 'settings' => $filteredRaw ];
	}

	/** @return array<string, mixed> */
	private static function storedRawSettings( int $networkId ): array {
		$storedSettings = get_network_option( $networkId, self::OPTION_NAME, [] );

		/** @var array<string, mixed> $rawSettings */
		$rawSettings = is_array( $storedSettings ) ? $storedSettings : [];

		return $rawSettings;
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
	private static function textSetting( array $rawSettings, string $settingName ): string {
		$value = $rawSettings[ $settingName ] ?? '';

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * Group name => role names. Entries without a name or a role are dropped.
	 *
	 * @param array<string, mixed> $rawSettings
	 * @return RoleMap
	 */
	private static function roleMapSetting( array $rawSettings ): array {
		$rawRoleMap = $rawSettings['role_map'] ?? [];
		if ( ! is_array( $rawRoleMap ) ) {
			return [];
		}

		$roleMap = [];
		foreach ( $rawRoleMap as $rawGroupName => $rawRoleNames ) {
			$groupName = trim( (string) $rawGroupName );
			if ( '' === $groupName || ! is_array( $rawRoleNames ) ) {
				continue;
			}

			$roleNames = [];
			foreach ( $rawRoleNames as $rawRoleName ) {
				$roleName = is_string( $rawRoleName ) ? trim( $rawRoleName ) : '';
				if ( '' !== $roleName && ! in_array( $roleName, $roleNames, true ) ) {
					$roleNames[] = $roleName;
				}
			}

			if ( [] !== $roleNames ) {
				$roleMap[ $groupName ] = $roleNames;
			}
		}

		return $roleMap;
	}

	/** @param array<string, mixed> $rawSettings */
	private static function certSetting( array $rawSettings ): string {
		$certificate = self::textSetting( $rawSettings, 'idp_x509cert' );

		// Collapse to the base64 body: IdP dashboards hand out PEM, bare base64,
		// or base64 with line breaks.
		$collapsed = (string) preg_replace( '/-----[^-]+-----|\s+/', '', $certificate );

		return '' === $collapsed ? '' : $collapsed;
	}
}
