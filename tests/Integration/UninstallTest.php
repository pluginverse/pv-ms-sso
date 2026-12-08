<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Integration;

use PV\MsSso\JtiTable;
use WP_UnitTestCase;

final class UninstallTest extends WP_UnitTestCase {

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
