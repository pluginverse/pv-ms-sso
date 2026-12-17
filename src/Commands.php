<?php

declare( strict_types=1 );

namespace PV\MsSso;

use function count;
use function get_blog_details;
use function get_blog_option;
use function get_current_network_id;
use function get_site_url;
use function implode;
use function is_numeric;
use function is_string;
use function rest_url;
use function restore_current_blog;
use function set_url_scheme;
use function sprintf;
use function switch_to_blog;
use function wp_parse_url;
use const PHP_URL_SCHEME;
use WP_CLI;
use WP_Site;

/**
 * WP-CLI commands: `wp pv-ms-sso status` and `wp pv-ms-sso rotate-key`.
 * Registered from the main plugin file when WP_CLI is defined.
 */
final class Commands {

	/**
	 * Show the SSO configuration of a network.
	 *
	 * ## OPTIONS
	 *
	 * [--network_id=<id>]
	 * : Network to inspect. Default: the current network.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pv-ms-sso status
	 *     wp pv-ms-sso status --network_id=2
	 *
	 * @param array<int, string> $args       positional arguments (unused)
	 * @param array<string, string> $assocArgs flags
	 */
	public function status( array $args, array $assocArgs ): void {
		$networkId = self::idFromFlag( $assocArgs, 'network_id' ) ?? get_current_network_id();
		if ( $networkId <= 0 ) {
			WP_CLI::error( 'This network does not exist.' );
		}

		$resolvedSettings   = Settings::resolveForNetwork( $networkId );
		$settings           = $resolvedSettings['settings'];
		$settingsSourceNote = match ( $resolvedSettings['source'] ) {
			Settings::SOURCE_FILTER         => ' (from filter)',
			Settings::SOURCE_INVALID_FILTER => ' (invalid filter — failing closed)',
			default                         => ' (from database)',
		};

		if ( Settings::SOURCE_INVALID_FILTER === $resolvedSettings['source'] ) {
			WP_CLI::log( sprintf( 'Network %d%s', $networkId, $settingsSourceNote ) );
			WP_CLI::log( '  enabled: no' );
			WP_CLI::log( '  identity site: (unknown — settings filter returned an invalid value)' );
			WP_CLI::warning( 'pv_ms_sso/settings returned an invalid value; network SSO is disabled (failing closed).' );

			return;
		}

		$idpBlogId = Settings::resolveIdpBlogIdFromConfigured( $networkId, $settings['idp_blog_id'] );
		if ( ! self::siteExists( $idpBlogId ) ) {
			WP_CLI::error( sprintf( 'Network %d does not exist, or has no main site.', $networkId ) );
		}

		$rawIdpSiteUrl  = get_blog_option( $idpBlogId, 'siteurl', '' );
		$idpScheme      = is_string( $rawIdpSiteUrl ) ? wp_parse_url( $rawIdpSiteUrl, PHP_URL_SCHEME ) : null;
		$idpSiteUrl     = get_site_url( $idpBlogId );
		if ( 'https' === $idpScheme ) {
			$idpSiteUrl = set_url_scheme( $idpSiteUrl, 'https' );
		}

		$resolvedKey = KeyStore::resolveForBlog( $idpBlogId );
		if ( KeyStore::SOURCE_INVALID_FILTER === $resolvedKey['source'] ) {
			$keyStatusLine = '(invalid filter — failing closed)';
		} else {
			$keyFingerprint = KeyStore::fingerprint( $resolvedKey['key'] );
			$keySourceNote  = match ( $resolvedKey['source'] ) {
				KeyStore::SOURCE_FILTER   => ' (from filter)',
				KeyStore::SOURCE_CONSTANT => ' (from wp-config constant)',
				default                   => ' (from database)',
			};
			$keyStatusLine = $keyFingerprint . $keySourceNote;
		}

		WP_CLI::log( sprintf( 'Network %d%s', $networkId, $settingsSourceNote ) );
		WP_CLI::log( sprintf( '  enabled: %s', $settings['enabled'] ? 'yes' : 'no' ) );
		WP_CLI::log( sprintf( '  scope: %s', $settings['scope'] ) );
		WP_CLI::log( sprintf( '  automatic sign-in: %s', $settings['auto_sign_in'] ? 'yes' : 'no' ) );
		WP_CLI::log( sprintf( '  button label: %s', '' !== $settings['button_label'] ? $settings['button_label'] : '(default: "Sign in with {network name}")' ) );
		WP_CLI::log( sprintf( '  identity site: blog %d (%s)', $idpBlogId, $idpSiteUrl ) );
		WP_CLI::log( sprintf( '  signing key: %s', $keyStatusLine ) );

		$idpSite        = get_blog_details( $idpBlogId );
		$idpNetworkId   = $idpSite instanceof WP_Site ? (int) $idpSite->site_id : $networkId;
		$resolvedSaml   = SamlSettings::resolveForNetwork( $idpNetworkId );
		$samlSettings   = $resolvedSaml['settings'];
		$samlReady      = SamlSettings::settingsAreConfigured( $samlSettings );
		$samlSourceNote = match ( $resolvedSaml['source'] ) {
			SamlSettings::SOURCE_FILTER         => ' (from filter)',
			SamlSettings::SOURCE_INVALID_FILTER => ' (invalid filter — failing closed)',
			default                             => ' (from database)',
		};

		switch_to_blog( $idpBlogId );
		$metadataUrl = rest_url( AuthorizeEndpoint::REST_NAMESPACE . SamlMetadata::ROUTE );
		$acsUrl      = SamlProvider::acsUrl();
		$siteRoles   = RoleMapping::registeredRoles();
		restore_current_blog();

		if ( 'https' === $idpScheme ) {
			$acsUrl = set_url_scheme( $acsUrl, 'https' );
		}

		WP_CLI::log(
			sprintf(
				'  saml: %s%s%s',
				$samlSettings['enabled'] ? 'enabled' : 'disabled',
				$samlReady ? '' : ' (incomplete configuration)',
				$samlSourceNote
			)
		);
		WP_CLI::log( sprintf( '    sp metadata: %s', $metadataUrl ) );
		WP_CLI::log( sprintf( '    acs url: %s', $acsUrl ) );
		if ( '' !== $samlSettings['idp_entity_id'] ) {
			WP_CLI::log( sprintf( '    idp entity: %s', $samlSettings['idp_entity_id'] ) );
		}
		WP_CLI::log( sprintf( '    auto-provision: %s', $samlSettings['auto_provision'] ? 'on' : 'off' ) );
		WP_CLI::log(
			sprintf(
				'    roles from groups: %s',
				[] === $samlSettings['role_map']
					? 'off'
					: sprintf( '%d mapped, read from attribute "%s"', count( $samlSettings['role_map'] ), $samlSettings['role_attribute'] )
			)
		);

		$unregisteredRoles = RoleMapping::unregisteredRoles( $samlSettings['role_map'], $siteRoles );
		if ( [] !== $unregisteredRoles ) {
			WP_CLI::warning( sprintf( 'Groups are mapped to roles the identity site does not register, so nobody gets them: %s', implode( ', ', $unregisteredRoles ) ) );
		}

		if ( $idpNetworkId !== $networkId && ! SamlFlow::identitySiteRunsSaml( $idpBlogId, $idpNetworkId ) ) {
			WP_CLI::warning( 'SAML sign-in is not available through this identity site: its own network uses another identity site, or has single sign-on turned off.' );
		}

		if ( KeyStore::SOURCE_INVALID_FILTER === $resolvedKey['source'] ) {
			WP_CLI::warning( 'pv_ms_sso/signing_key returned an invalid value; tickets cannot be verified until it returns 64 lowercase hexadecimal characters.' );
		}
		if ( SamlSettings::SOURCE_INVALID_FILTER === $resolvedSaml['source'] ) {
			WP_CLI::warning( 'pv_ms_sso/saml_settings returned an invalid value; external SAML SSO is disabled (failing closed).' );
		}
		$idpNetworkSettingsHidden = $idpNetworkId === $networkId
			? Settings::SOURCE_FILTER === $resolvedSettings['source']
			: Settings::SOURCE_FILTER === Settings::filterSourceForNetwork( $idpNetworkId );
		if ( $idpNetworkSettingsHidden && SamlSettings::SOURCE_DATABASE === $resolvedSaml['source'] && $samlSettings['enabled'] ) {
			WP_CLI::warning( 'Settings → SSO is hidden on the identity site\'s network because pv_ms_sso/settings is active, while SAML is still enabled from the database. Configure SAML via pv_ms_sso/saml_settings as well.' );
		}
	}

	/**
	 * Rotate the ticket signing key of an identity site.
	 *
	 * ## OPTIONS
	 *
	 * [--idp_blog_id=<id>]
	 * : Blog ID of the identity site. Default: the current network's resolved identity site.
	 *
	 * ## EXAMPLES
	 *
	 *     wp pv-ms-sso rotate-key
	 *     wp pv-ms-sso rotate-key --idp_blog_id=1
	 *
	 * @param array<int, string> $args       positional arguments (unused)
	 * @param array<string, string> $assocArgs flags
	 */
	public function rotate_key( array $args, array $assocArgs ): void {
		$idpBlogId = self::idFromFlag( $assocArgs, 'idp_blog_id' );
		if ( null === $idpBlogId ) {
			$currentNetworkId = get_current_network_id();
			$resolvedSettings = Settings::resolveForNetwork( $currentNetworkId );
			if ( Settings::SOURCE_INVALID_FILTER === $resolvedSettings['source'] ) {
				WP_CLI::error( 'pv_ms_sso/settings returned an invalid value; pass --idp_blog_id=<id> explicitly or fix the filter first.' );
			}
			$idpBlogId = Settings::resolveIdpBlogIdFromConfigured( $currentNetworkId, $resolvedSettings['settings']['idp_blog_id'] );
		}

		if ( ! self::siteExists( $idpBlogId ) ) {
			WP_CLI::error( 'This site does not exist.' );
		}

		$keySource = KeyStore::configuredKeySource( $idpBlogId );
		if ( KeyStore::SOURCE_INVALID_FILTER === $keySource ) {
			WP_CLI::error( 'The signing key filter returned an invalid value. Fix the pv_ms_sso/signing_key filter instead of rotating here.' );
		}
		if ( KeyStore::SOURCE_FILTER === $keySource ) {
			WP_CLI::error( 'The signing key is configured via a filter. Rotate it there.' );
		}
		if ( KeyStore::SOURCE_CONSTANT === $keySource ) {
			WP_CLI::error( 'The signing key is configured in wp-config. Rotate it there.' );
		}

		$newKey            = KeyStore::rotateForBlog( $idpBlogId );
		$newKeyFingerprint = KeyStore::fingerprint( $newKey );

		WP_CLI::success( sprintf( 'Rotated the signing key for blog %d. New fingerprint: %s', $idpBlogId, $newKeyFingerprint ) );
	}

	/**
	 * @param array<string, string> $assocArgs
	 * @return int|null null when the flag is absent, 0 when its value is not a number
	 */
	private static function idFromFlag( array $assocArgs, string $flagName ): ?int {
		if ( ! isset( $assocArgs[ $flagName ] ) ) {
			return null;
		}

		return is_numeric( $assocArgs[ $flagName ] ) ? (int) $assocArgs[ $flagName ] : 0;
	}

	/** Core reads 0 as the current site, which the caller did not name. */
	private static function siteExists( int $blogId ): bool {
		return $blogId > 0 && get_blog_details( $blogId ) instanceof WP_Site;
	}
}
