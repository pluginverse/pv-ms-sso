<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Integration;

use PV\MsSso\JtiTable;
use PV\MsSso\SamlSettings;
use PV\MsSso\Settings;
use WP_UnitTestCase;

final class UninstallTest extends WP_UnitTestCase {

	public function testUninstallRemovesNetworkSettingsAllSiteKeysAndTransients(): void {
		global $wpdb;

		$networkId  = get_current_network_id();
		$mainSiteId = get_main_site_id( $networkId );
		$subsiteId  = self::factory()->blog->create( [ 'path' => '/uninstall-subsite/' ] );

		try {
			Settings::save( $networkId, [ 'enabled' => true, 'button_label' => 'Remove me' ] );
			SamlSettings::save( $networkId, [ 'enabled' => true, 'idp_entity_id' => 'https://idp.example.test/metadata' ] );

			$transientNames = [
				'pv_wpms_sso_state_uninstall',
				'pv_wpms_sso_hint_uninstall',
				'pv_wpms_sso_bridge_uninstall',
				'pv_wpms_sso_saml_req_uninstall',
			];

			foreach ( [ $mainSiteId, $subsiteId ] as $blogId ) {
				update_blog_option( $blogId, 'pv_wpms_sso_key', str_repeat( 'ab', 32 ) );
				switch_to_blog( $blogId );
				foreach ( $transientNames as $transientName ) {
					set_transient( $transientName, 'value', 600 );
				}
				restore_current_blog();
			}

			update_blog_option( $mainSiteId, 'pv_ms_sso_unrelated_sentinel', 'keep' );

			$this->uninstallPlugin();

			self::assertFalse( get_network_option( $networkId, 'pv_wpms_sso', false ) );
			self::assertFalse( get_network_option( $networkId, 'pv_wpms_sso_saml', false ) );
			self::assertFalse( get_blog_option( $mainSiteId, 'pv_wpms_sso_key', false ) );
			self::assertFalse( get_blog_option( $subsiteId, 'pv_wpms_sso_key', false ) );
			self::assertSame( 'keep', get_blog_option( $mainSiteId, 'pv_ms_sso_unrelated_sentinel', false ) );

			foreach ( [ $mainSiteId, $subsiteId ] as $blogId ) {
				$optionTable = $wpdb->get_blog_prefix( $blogId ) . 'options';
				$remaining   = (int) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COUNT(*) FROM %i
						 WHERE option_name LIKE %s
						    OR option_name LIKE %s
						    OR option_name LIKE %s
						    OR option_name LIKE %s
						    OR option_name LIKE %s
						    OR option_name LIKE %s
						    OR option_name LIKE %s
						    OR option_name LIKE %s',
						$optionTable,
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
				self::assertSame( 0, $remaining, "Expected all plugin transients removed from blog {$blogId}." );
			}
		} finally {
			delete_blog_option( $mainSiteId, 'pv_ms_sso_unrelated_sentinel' );
			wp_delete_site( $subsiteId );
		}
	}

	public function testUninstallDropsReplayTable(): void {
		global $wpdb;

		// WP_UnitTestCase rewrites DROP TABLE to DROP TEMPORARY TABLE during the test.
		$createReplayTableFixture = $wpdb->prepare(
			'CREATE TEMPORARY TABLE %i (fixture_id int)',
			JtiTable::tableName()
		);

		try {
			self::assertNotFalse( $wpdb->query( $createReplayTableFixture ), 'Could not create the temporary replay table.' );
			$this->uninstallPlugin();

			// SHOW TABLES omits temporary tables. Creating the same name again proves the drop succeeded.
			self::assertNotFalse( $wpdb->query( $createReplayTableFixture ), 'Uninstall left the temporary replay table in place.' );
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TEMPORARY TABLE IF EXISTS %i', JtiTable::tableName() ) );
		}
	}

	private function uninstallPlugin(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'pv-ms-sso/pv-ms-sso.php' );
		}

		require dirname( __DIR__, 2 ) . '/uninstall.php';
	}
}
