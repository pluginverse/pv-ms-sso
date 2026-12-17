<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Integration;

use PV\MsSso\Commands;
use PV\MsSso\KeyStore;
use PV\MsSso\SamlSettings;
use PV\MsSso\Settings;
use RuntimeException;
use WP_CLI;
use WP_UnitTestCase;

use function add_filter;
use function delete_blog_option;
use function get_blog_option;
use function get_current_network_id;
use function get_main_site_id;
use function implode;
use function remove_filter;
use function set_url_scheme;
use function update_blog_option;

require_once dirname( __DIR__ ) . '/Support/WpCliStub.php';

final class CommandsTest extends WP_UnitTestCase {

	private int $identityBlogId;

	public function setUp(): void {
		parent::setUp();

		WP_CLI::reset();
		$this->identityBlogId = self::factory()->blog->create( [ 'path' => '/cli-identity/' ] );
		Settings::save(
			get_current_network_id(),
			[ 'enabled' => true, 'idp_blog_id' => $this->identityBlogId, 'scope' => Settings::SCOPE_SUPER_ADMINS ]
		);
		SamlSettings::save(
			get_current_network_id(),
			[ 'enabled' => false, 'idp_entity_id' => '', 'idp_sso_url' => '', 'idp_x509cert' => '' ]
		);
	}

	public function tearDown(): void {
		wp_delete_site( $this->identityBlogId );
		Settings::save(
			get_current_network_id(),
			[ 'enabled' => true, 'idp_blog_id' => 0, 'scope' => Settings::SCOPE_SUPER_ADMINS ]
		);
		SamlSettings::save(
			get_current_network_id(),
			[ 'enabled' => false, 'idp_entity_id' => '', 'idp_sso_url' => '', 'idp_x509cert' => '' ]
		);
		WP_CLI::reset();

		parent::tearDown();
	}

	public function testStatusReportsDatabaseSourcesAndPreservesHttpsAcsScheme(): void {
		update_blog_option( $this->identityBlogId, 'siteurl', 'https://identity.example.test/cli-identity' );
		update_blog_option( $this->identityBlogId, 'home', 'https://identity.example.test/cli-identity' );

		$commands = new Commands();
		$commands->status( [], [] );

		$output = implode( "\n", WP_CLI::$logs );
		self::assertStringContainsString( '(from database)', $output );
		self::assertStringContainsString( 'sp metadata: https://identity.example.test/cli-identity/wp-json/pv-wpms-sso/v1/saml/metadata', $output );
		self::assertStringContainsString( 'acs url: https://identity.example.test/cli-identity/wp-login.php?action=pv_wpms_sso_saml_acs', $output );
		self::assertSame( [], WP_CLI::$warnings );
	}

	public function testStatusReportsMappedGroupsAndWarnsAboutUnregisteredRoles(): void {
		$commands = new Commands();
		$commands->status( [], [] );
		self::assertStringContainsString( 'roles from groups: off', implode( "\n", WP_CLI::$logs ) );
		self::assertSame( [], WP_CLI::$warnings );

		WP_CLI::reset();
		SamlSettings::save(
			get_current_network_id(),
			[ 'role_attribute' => 'memberOf', 'role_map' => [ 'SEO' => [ 'editor' ], 'Support' => [ 'editor', 'retired_role' ] ] ]
		);
		$commands->status( [], [] );
		SamlSettings::save( get_current_network_id(), [ 'role_attribute' => '', 'role_map' => [] ] );

		self::assertStringContainsString( 'roles from groups: 2 mapped, read from attribute "memberOf"', implode( "\n", WP_CLI::$logs ) );
		self::assertCount( 1, WP_CLI::$warnings );
		self::assertStringContainsString( 'nobody gets them: retired_role', WP_CLI::$warnings[0] );
	}

	public function testStatusDoesNotDowngradeHttpsLoginUrlWhenSiteurlIsHttp(): void {
		update_blog_option( $this->identityBlogId, 'siteurl', 'http://identity.example.test/cli-identity' );
		update_blog_option( $this->identityBlogId, 'home', 'http://identity.example.test/cli-identity' );

		$forceHttpsLogin = static fn ( string $url ): string => set_url_scheme( $url, 'https' );
		add_filter( 'login_url', $forceHttpsLogin );
		try {
			$commands = new Commands();
			$commands->status( [], [] );

			$output = implode( "\n", WP_CLI::$logs );
			self::assertStringContainsString( 'acs url: https://identity.example.test/cli-identity/wp-login.php?action=pv_wpms_sso_saml_acs', $output );
		} finally {
			remove_filter( 'login_url', $forceHttpsLogin );
		}
	}

	public function testStatusReportsFilteredSourcesWithoutWarnings(): void {
		$identityBlogId = $this->identityBlogId;
		$vaultKey       = str_repeat( '7a', 32 );
		$settingsFilter = static fn () => [ 'enabled' => true, 'idp_blog_id' => $identityBlogId, 'scope' => Settings::SCOPE_SITE_MEMBERS ];
		$samlFilter     = static fn () => [
			'enabled'       => true,
			'idp_entity_id' => 'https://idp.example.test/metadata',
			'idp_sso_url'   => 'https://idp.example.test/sso',
			'idp_x509cert'  => 'CERTDATA==',
		];
		$keyFilter      = static fn () => $vaultKey;

		add_filter( Settings::SETTINGS_FILTER, $settingsFilter );
		add_filter( SamlSettings::SETTINGS_FILTER, $samlFilter );
		add_filter( KeyStore::SIGNING_KEY_FILTER, $keyFilter );
		try {
			$commands = new Commands();
			$commands->status( [], [] );

			$output = implode( "\n", WP_CLI::$logs );
			self::assertStringContainsString( sprintf( 'Network %d (from filter)', get_current_network_id() ), $output );
			self::assertStringContainsString( 'signing key: ' . KeyStore::fingerprint( $vaultKey ) . ' (from filter)', $output );
			self::assertStringContainsString( 'saml: enabled (from filter)', $output );
			self::assertSame( [], WP_CLI::$warnings );
		} finally {
			remove_filter( Settings::SETTINGS_FILTER, $settingsFilter );
			remove_filter( SamlSettings::SETTINGS_FILTER, $samlFilter );
			remove_filter( KeyStore::SIGNING_KEY_FILTER, $keyFilter );
		}
	}

	public function testStatusWarnsWhenIdpNetworkIsFilteredAndSamlIsEnabledInDatabase(): void {
		SamlSettings::save(
			get_current_network_id(),
			[
				'enabled'       => true,
				'idp_entity_id' => 'https://db-idp.example.test/metadata',
				'idp_sso_url'   => 'https://db-idp.example.test/sso',
				'idp_x509cert'  => 'DBCERT==',
			]
		);

		$identityBlogId = $this->identityBlogId;
		$settingsFilter = static fn () => [ 'enabled' => true, 'idp_blog_id' => $identityBlogId ];
		add_filter( Settings::SETTINGS_FILTER, $settingsFilter );
		try {
			$commands = new Commands();
			$commands->status( [], [] );

			$warnings = implode( "\n", WP_CLI::$warnings );
			self::assertStringContainsString( 'SAML is still enabled from the database', $warnings );
		} finally {
			remove_filter( Settings::SETTINGS_FILTER, $settingsFilter );
		}
	}

	public function testStatusDoesNotWarnAcrossNetworksWhenIdpNetworkIsUnfiltered(): void {
		$idpNetworkId    = get_current_network_id();
		$clientNetworkId = $idpNetworkId + 1;
		$identityBlogId  = $this->identityBlogId;

		SamlSettings::save(
			$idpNetworkId,
			[
				'enabled'       => true,
				'idp_entity_id' => 'https://db-idp.example.test/metadata',
				'idp_sso_url'   => 'https://db-idp.example.test/sso',
				'idp_x509cert'  => 'DBCERT==',
			]
		);

		// Only the client network is filtered; the IdP network still has its Settings -> SSO screen.
		$settingsFilter = static fn ( $settings, int $networkId ) => $networkId === $clientNetworkId
			? [ 'enabled' => true, 'idp_blog_id' => $identityBlogId ]
			: null;

		add_filter( Settings::SETTINGS_FILTER, $settingsFilter, 10, 2 );
		try {
			$commands = new Commands();
			$commands->status( [], [ 'network_id' => (string) $clientNetworkId ] );

			self::assertSame( [], WP_CLI::$warnings );
		} finally {
			remove_filter( Settings::SETTINGS_FILTER, $settingsFilter, 10 );
		}
	}

	/**
	 * Core treats 0 as "the current one", so a wrong ID must not report on, or
	 * rotate the key of, the current network and site.
	 *
	 * @dataProvider unknownIdProvider
	 */
	public function testUnknownNetworksAndSitesAreRefused( string $unknownId ): void {
		$mainSiteId = get_main_site_id( get_current_network_id() );
		$keyBefore  = KeyStore::getForBlog( $mainSiteId );

		foreach ( [ [ 'status', 'network_id' ], [ 'rotate_key', 'idp_blog_id' ] ] as [ $command, $flag ] ) {
			$errorMessage = '';
			try {
				( new Commands() )->$command( [], [ $flag => $unknownId ] );
			} catch ( RuntimeException $exception ) {
				$errorMessage = $exception->getMessage();
			}
			self::assertStringContainsString( 'does not exist', $errorMessage );
		}

		self::assertSame( [], WP_CLI::$logs );
		self::assertSame( [], WP_CLI::$successes );
		self::assertSame( $keyBefore, KeyStore::getForBlog( $mainSiteId ) );
	}

	/** @return array<string, array{string}> */
	public static function unknownIdProvider(): array {
		return [ 'zero' => [ '0' ], 'negative' => [ '-1' ], 'unused' => [ '999999' ], 'not a number' => [ 'abc' ] ];
	}

	public function testStatusWarnsWhenTheIdentitySiteOfAnotherNetworkCannotRunSaml(): void {
		$clientNetworkId = self::factory()->network->create( [ 'domain' => 'cli-client.test', 'path' => '/' ] );
		$otherSiteId     = self::factory()->blog->create( [ 'path' => '/cli-not-identity/' ] );
		Settings::save( $clientNetworkId, [ 'enabled' => true, 'idp_blog_id' => $otherSiteId ] );

		( new Commands() )->status( [], [ 'network_id' => (string) $clientNetworkId ] );

		self::assertStringContainsString( 'SAML sign-in is not available through this identity site', implode( "\n", WP_CLI::$warnings ) );
	}

	public function testStatusStopsEarlyWithoutDatabaseKeyWriteOnInvalidSettingsFilter(): void {
		$mainSiteId = get_main_site_id( get_current_network_id() );
		delete_blog_option( $mainSiteId, KeyStore::OPTION_NAME );

		$invalidSettings = static fn () => false;
		add_filter( Settings::SETTINGS_FILTER, $invalidSettings );
		$this->setExpectedIncorrectUsage( Settings::SETTINGS_FILTER );
		try {
			$commands = new Commands();
			$commands->status( [], [] );

			$output   = implode( "\n", WP_CLI::$logs );
			$warnings = implode( "\n", WP_CLI::$warnings );

			self::assertStringContainsString( '(invalid filter — failing closed)', $output );
			self::assertStringContainsString( 'identity site: (unknown — settings filter returned an invalid value)', $output );
			self::assertStringNotContainsString( 'signing key:', $output );
			self::assertStringContainsString( 'pv_ms_sso/settings returned an invalid value', $warnings );
			self::assertSame( '', get_blog_option( $mainSiteId, KeyStore::OPTION_NAME, '' ) );
		} finally {
			remove_filter( Settings::SETTINGS_FILTER, $invalidSettings );
		}
	}

	public function testStatusWarnsAndOmitsFakeFingerprintOnInvalidKeyAndSamlFilters(): void {
		$invalidSaml = static fn () => 'invalid';
		$invalidKey  = static fn () => '';

		add_filter( SamlSettings::SETTINGS_FILTER, $invalidSaml );
		add_filter( KeyStore::SIGNING_KEY_FILTER, $invalidKey );
		$this->setExpectedIncorrectUsage( SamlSettings::SETTINGS_FILTER );
		$this->setExpectedIncorrectUsage( KeyStore::SIGNING_KEY_FILTER );
		try {
			$commands = new Commands();
			$commands->status( [], [] );

			$output   = implode( "\n", WP_CLI::$logs );
			$warnings = implode( "\n", WP_CLI::$warnings );

			self::assertStringContainsString( 'signing key: (invalid filter — failing closed)', $output );
			self::assertStringContainsString( 'pv_ms_sso/signing_key returned an invalid value', $warnings );
			self::assertStringContainsString( 'pv_ms_sso/saml_settings returned an invalid value', $warnings );
		} finally {
			remove_filter( SamlSettings::SETTINGS_FILTER, $invalidSaml );
			remove_filter( KeyStore::SIGNING_KEY_FILTER, $invalidKey );
		}
	}

	public function testRotateKeyRotatesDatabaseKeyAndRefusesFilteredOrInvalidConfigurations(): void {
		$mainSiteId = get_main_site_id( get_current_network_id() );
		$beforeKey  = KeyStore::getForBlog( $mainSiteId );

		$commands = new Commands();
		$commands->rotate_key( [], [ 'idp_blog_id' => (string) $mainSiteId ] );

		self::assertNotSame( $beforeKey, KeyStore::getForBlog( $mainSiteId ) );
		self::assertCount( 1, WP_CLI::$successes );

		// Invalid settings filter without explicit --idp_blog_id refuses rotation rather than rotating the main site.
		delete_blog_option( $mainSiteId, KeyStore::OPTION_NAME );
		$invalidSettings = static fn () => false;
		add_filter( Settings::SETTINGS_FILTER, $invalidSettings );
		$this->setExpectedIncorrectUsage( Settings::SETTINGS_FILTER );
		try {
			$errorMessage = '';
			try {
				$commands->rotate_key( [], [] );
			} catch ( RuntimeException $exception ) {
				$errorMessage = $exception->getMessage();
			}

			self::assertStringContainsString( 'pass --idp_blog_id=<id> explicitly', $errorMessage );
			self::assertSame( '', get_blog_option( $mainSiteId, KeyStore::OPTION_NAME, '' ) );
		} finally {
			remove_filter( Settings::SETTINGS_FILTER, $invalidSettings );
		}

		// Valid signing key filter blocks rotation without writing wp_options.
		$keyFilter = static fn () => str_repeat( '8b', 32 );
		add_filter( KeyStore::SIGNING_KEY_FILTER, $keyFilter );
		try {
			$errorMessage = '';
			try {
				$commands->rotate_key( [], [ 'idp_blog_id' => (string) $mainSiteId ] );
			} catch ( RuntimeException $exception ) {
				$errorMessage = $exception->getMessage();
			}

			self::assertSame( 'The signing key is configured via a filter. Rotate it there.', $errorMessage );
			self::assertSame( '', get_blog_option( $mainSiteId, KeyStore::OPTION_NAME, '' ) );
		} finally {
			remove_filter( KeyStore::SIGNING_KEY_FILTER, $keyFilter );
		}

		// Invalid signing key filter blocks rotation with an explicit fix message.
		$invalidKeyFilter = static fn () => '';
		add_filter( KeyStore::SIGNING_KEY_FILTER, $invalidKeyFilter );
		$this->setExpectedIncorrectUsage( KeyStore::SIGNING_KEY_FILTER );
		try {
			$errorMessage = '';
			try {
				$commands->rotate_key( [], [ 'idp_blog_id' => (string) $mainSiteId ] );
			} catch ( RuntimeException $exception ) {
				$errorMessage = $exception->getMessage();
			}

			self::assertStringContainsString( 'Fix the pv_ms_sso/signing_key filter instead of rotating here.', $errorMessage );
			self::assertSame( '', get_blog_option( $mainSiteId, KeyStore::OPTION_NAME, '' ) );
		} finally {
			remove_filter( KeyStore::SIGNING_KEY_FILTER, $invalidKeyFilter );
		}
	}
}
