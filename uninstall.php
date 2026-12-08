<?php
/**
 * Uninstall cleanup: removes every trace the plugin leaves in the database —
 * per-network settings, the IdP signing key and client state transients in
 * every site's options table, and the global single-use ticket registry.
 *
 * Network activation means the whole install, so cleanup walks every network
 * and site in the installation instead of touching only the current site.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

if ( is_multisite() ) {
	// Per-network settings (network SSO + SAML application).
	$pv_ms_sso_networks = get_networks( [ 'number' => 0 ] );
	if ( is_array( $pv_ms_sso_networks ) ) {
		foreach ( $pv_ms_sso_networks as $pv_ms_sso_network ) {
			delete_network_option( (int) $pv_ms_sso_network->id, 'pv_wpms_sso' );
			delete_network_option( (int) $pv_ms_sso_network->id, 'pv_wpms_sso_saml' );
		}
	}

	// Per-blog options: signing keys, client state, session hints, local-session hand-off, and SAML request transients.
	$pv_ms_sso_site_ids = get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	);
	if ( is_array( $pv_ms_sso_site_ids ) ) {
		foreach ( $pv_ms_sso_site_ids as $pv_ms_sso_site_id ) {
			$pv_ms_sso_blog_id = (int) $pv_ms_sso_site_id;
			delete_blog_option( $pv_ms_sso_blog_id, 'pv_wpms_sso_key' );

			$pv_ms_sso_option_table = $wpdb->get_blog_prefix( $pv_ms_sso_blog_id ) . 'options';

			// Direct query without caching is required: WordPress has no API to bulk-delete transients by prefix.
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i
					 WHERE option_name LIKE %s
					    OR option_name LIKE %s
					    OR option_name LIKE %s
					    OR option_name LIKE %s
					    OR option_name LIKE %s
					    OR option_name LIKE %s
					    OR option_name LIKE %s
					    OR option_name LIKE %s',
					$pv_ms_sso_option_table,
					$wpdb->esc_like( '_transient_pv_wpms_sso_state_' ) . '%',
					$wpdb->esc_like( '_transient_timeout_pv_wpms_sso_state_' ) . '%',
					$wpdb->esc_like( '_transient_pv_wpms_sso_hint_' ) . '%',
					$wpdb->esc_like( '_transient_timeout_pv_wpms_sso_hint_' ) . '%',
					$wpdb->esc_like( '_transient_pv_wpms_sso_bridge_' ) . '%',
					$wpdb->esc_like( '_transient_timeout_pv_wpms_sso_bridge_' ) . '%',
					$wpdb->esc_like( '_transient_pv_wpms_sso_saml_req_' ) . '%',
					$wpdb->esc_like( '_transient_timeout_pv_wpms_sso_saml_req_' ) . '%'
				)
			);
		}
	}
}

// Global single-use ticket registry: direct schema drop is intentional during plugin uninstall.
$pv_ms_sso_jti_table = $wpdb->base_prefix . 'pv_wpms_sso_jti';
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $pv_ms_sso_jti_table ) );
