<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Integration;

use PV\MsSso\Commands;
use PV\MsSso\KeyStore;
use PV\MsSso\Settings;
use PV\MsSso\SettingsPage;
use RuntimeException;
use WP_CLI;
use WP_UnitTestCase;

use function add_filter;
use function define;
use function delete_blog_option;
use function get_blog_option;
use function get_current_network_id;
use function get_main_site_id;
use function grant_super_admin;
use function implode;
use function ob_get_clean;
use function ob_start;
use function remove_filter;
use function revoke_super_admin;
use function wp_create_nonce;
use function wp_set_current_user;

/**
 * Isolated-process tests for PV_MS_SSO_KEY constants so define() never leaks
 * into the rest of the PHPUnit suite.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class KeyStoreConstantTest extends WP_UnitTestCase {

	private const NONCE_ACTION = 'pv_wpms_sso_settings';

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once dirname( __DIR__ ) . '/Support/WpCliStub.php';
	}

	public function testConstantSourcePrecedenceSettingsPageAndCommands(): void {
		$constantKey = str_repeat( '9c', 32 );
		$filterKey   = str_repeat( '0d', 32 );
		define( KeyStore::CONSTANT_NAME, $constantKey );

		$networkId  = get_current_network_id();
		$mainSiteId = get_main_site_id( $networkId );
		delete_blog_option( $mainSiteId, KeyStore::OPTION_NAME );

		// Constant resolves cleanly without DB reads/writes.
		$resolved = KeyStore::resolveForBlog( $mainSiteId );
		self::assertSame( $constantKey, $resolved['key'] );
		self::assertSame( KeyStore::SOURCE_CONSTANT, $resolved['source'] );
		self::assertSame( KeyStore::SOURCE_CONSTANT, KeyStore::configuredKeySource( $mainSiteId ) );
		self::assertSame( '', get_blog_option( $mainSiteId, KeyStore::OPTION_NAME, '' ) );

		// Filter takes precedence over constant when returning a key, and falls back to constant on null.
		$overrideFilter = static fn ( $key, int $blogId ) => $blogId === $mainSiteId ? $filterKey : null;
		add_filter( KeyStore::SIGNING_KEY_FILTER, $overrideFilter, 10, 2 );
		try {
			$fromFilter = KeyStore::resolveForBlog( $mainSiteId );
			self::assertSame( $filterKey, $fromFilter['key'] );
			self::assertSame( KeyStore::SOURCE_FILTER, $fromFilter['source'] );

			$fallbackToConstant = KeyStore::resolveForBlog( $mainSiteId + 999 );
			self::assertSame( $constantKey, $fallbackToConstant['key'] );
			self::assertSame( KeyStore::SOURCE_CONSTANT, $fallbackToConstant['source'] );
		} finally {
			remove_filter( KeyStore::SIGNING_KEY_FILTER, $overrideFilter, 10 );
		}

		// SettingsPage shows wp-config notice and refuses rotate_key POST.
		$adminUserId = self::factory()->user->create( [ 'user_login' => 'constant_key_admin' ] );
		grant_super_admin( $adminUserId );
		wp_set_current_user( $adminUserId );
		Settings::save( $networkId, [ 'idp_blog_id' => 0 ] );

		try {
			$_SERVER['REQUEST_METHOD'] = 'GET';
			ob_start();
			try {
				SettingsPage::render();
			} finally {
				$getHtml = (string) ob_get_clean();
			}
			self::assertStringContainsString( KeyStore::fingerprint( $constantKey ), $getHtml );
			self::assertStringContainsString( 'The signing key is configured in wp-config. Rotate it there.', $getHtml );
			self::assertStringNotContainsString( 'value="rotate_key"', $getHtml );

			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = [ 'action' => 'rotate_key' ];
			$_REQUEST                  = [ '_wpnonce' => wp_create_nonce( self::NONCE_ACTION ) ];
			ob_start();
			try {
				SettingsPage::render();
			} finally {
				$postHtml = (string) ob_get_clean();
			}
			self::assertStringContainsString( 'notice-error', $postHtml );
			self::assertStringContainsString( 'The signing key is configured in wp-config. Rotate it there.', $postHtml );
		} finally {
			$_POST    = [];
			$_REQUEST = [];
			revoke_super_admin( $adminUserId );
		}

		// WP-CLI status reports constant source and rotate_key refuses rotation.
		WP_CLI::reset();
		$commands = new Commands();
		$commands->status( [], [] );
		self::assertStringContainsString(
			'signing key: ' . KeyStore::fingerprint( $constantKey ) . ' (from wp-config constant)',
			implode( "\n", WP_CLI::$logs )
		);

		$errorMessage = '';
		try {
			$commands->rotate_key( [], [ 'idp_blog_id' => (string) $mainSiteId ] );
		} catch ( RuntimeException $exception ) {
			$errorMessage = $exception->getMessage();
		}
		self::assertSame( 'The signing key is configured in wp-config. Rotate it there.', $errorMessage );
		self::assertSame( '', get_blog_option( $mainSiteId, KeyStore::OPTION_NAME, '' ) );
	}

	public function testConstantPreservesTrailingNewlineBackwardCompatibility(): void {
		$legacyNewlineKey = str_repeat( 'ab', 32 ) . "\n";
		define( KeyStore::CONSTANT_NAME, $legacyNewlineKey );

		$mainSiteId = get_main_site_id( get_current_network_id() );
		$resolved   = KeyStore::resolveForBlog( $mainSiteId );

		self::assertSame( $legacyNewlineKey, $resolved['key'] );
		self::assertSame( KeyStore::SOURCE_CONSTANT, $resolved['source'] );
	}
}
