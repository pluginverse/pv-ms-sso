<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Integration;

use PV\MsSso\ClientFlow;
use PV\MsSso\KeyStore;
use PV\MsSso\SamlSettings;
use PV\MsSso\Settings;
use PV\MsSso\Ticket;
use PV\MsSso\TicketSigner;
use WP_Error;
use WP_UnitTestCase;

final class KeyStoreAndSettingsTest extends WP_UnitTestCase {

	public function testRenamedPluginReadsSettingsAndKeyFromExistingInstall(): void {
		$networkId   = get_current_network_id();
		$mainSiteId  = get_main_site_id( $networkId );
		$existingKey = str_repeat( 'ab', 32 );
		update_network_option( $networkId, 'pv_wpms_sso', [ 'button_label' => 'Existing SSO' ] );
		update_network_option( $networkId, 'pv_wpms_sso_saml', [ 'button_label' => 'Existing SAML' ] );
		update_blog_option( $mainSiteId, 'pv_wpms_sso_key', $existingKey );

		self::assertSame( 'Existing SSO', Settings::forNetwork( $networkId )['button_label'] );
		self::assertSame( 'Existing SAML', SamlSettings::forNetwork( $networkId )['button_label'] );
		self::assertSame( $existingKey, KeyStore::getForBlog( $mainSiteId ) );
	}

	public function testKeyIsGeneratedOnceAndStablePerIdpBlog(): void {
		$mainSiteId = get_main_site_id( get_current_network_id() );

		$firstRead  = KeyStore::getForBlog( $mainSiteId );
		$secondRead = KeyStore::getForBlog( $mainSiteId );

		self::assertSame( 64, strlen( $firstRead ) );
		self::assertSame( $firstRead, $secondRead );
	}

	public function testRotationChangesTheKey(): void {
		$mainSiteId = get_main_site_id( get_current_network_id() );

		$originalKey = KeyStore::getForBlog( $mainSiteId );
		$newKey      = KeyStore::rotateForBlog( $mainSiteId );

		self::assertNotSame( $originalKey, $newKey );
		self::assertSame( $newKey, KeyStore::getForBlog( $mainSiteId ) );
	}

	public function testFingerprintIsStableAndShort(): void {
		$key = str_repeat( 'ab', 32 );

		self::assertSame( KeyStore::fingerprint( $key ), KeyStore::fingerprint( $key ) );
		self::assertSame( 12, strlen( KeyStore::fingerprint( $key ) ) );
	}

	public function testSettingsRoundTripAndInvalidIdpFallsBackToMainSite(): void {
		$networkId = get_current_network_id();

		Settings::save(
			$networkId,
			[
				'enabled'       => false,
				'idp_blog_id'   => 999999, // does not exist
				'scope'         => Settings::SCOPE_SITE_MEMBERS,
				'button_label'  => 'Sign in with Acme',
			]
		);

		$settings = Settings::forNetwork( $networkId );

		self::assertFalse( $settings['enabled'] );
		self::assertSame( Settings::SCOPE_SITE_MEMBERS, $settings['scope'] );
		self::assertSame( 'Sign in with Acme', $settings['button_label'] );

		// An unusable designated site falls back to the network's main site.
		self::assertSame( get_main_site_id( $networkId ), Settings::resolveIdpBlogId( $networkId ) );

		Settings::save( $networkId, [ 'enabled' => true, 'idp_blog_id' => 0 ] );
	}

	public function testPartialSaveKeepsStoredValues(): void {
		$networkId = get_current_network_id();

		Settings::save( $networkId, [ 'scope' => Settings::SCOPE_SITE_MEMBERS, 'button_label' => 'Keep me' ] );
		Settings::save( $networkId, [ 'scope' => Settings::SCOPE_NETWORK_USERS ] );

		$settings = Settings::forNetwork( $networkId );
		self::assertSame( Settings::SCOPE_NETWORK_USERS, $settings['scope'] );
		self::assertSame( 'Keep me', $settings['button_label'] );

		Settings::save( $networkId, [ 'scope' => Settings::SCOPE_SUPER_ADMINS, 'button_label' => '' ] );
	}

	public function testPartialSamlSaveKeepsStoredValues(): void {
		$networkId = get_current_network_id();

		SamlSettings::save( $networkId, [
			'enabled'       => true,
			'idp_entity_id' => 'https://idp.example.org/metadata',
			'idp_sso_url'   => 'https://idp.example.org/sso',
			'idp_x509cert'  => 'AAABBBCCC==',
		] );
		SamlSettings::save( $networkId, [ 'auto_provision' => false ] );

		$samlSettings = SamlSettings::forNetwork( $networkId );
		self::assertSame( 'https://idp.example.org/metadata', $samlSettings['idp_entity_id'] );
		self::assertSame( 'https://idp.example.org/sso', $samlSettings['idp_sso_url'] );
		self::assertSame( 'AAABBBCCC==', $samlSettings['idp_x509cert'] );
		self::assertFalse( $samlSettings['auto_provision'] );

		SamlSettings::save( $networkId, [ 'enabled' => false ] );
	}

	public function testSettingsFilterShortCircuitsWithoutDatabaseReadOrCacheLookup(): void {
		global $wpdb;

		$networkId = get_current_network_id();
		Settings::save(
			$networkId,
			[
				'enabled'      => false,
				'scope'        => Settings::SCOPE_NETWORK_USERS,
				'button_label' => 'Stored Label',
			]
		);

		$settingsFilter = static function ( $settings, int $requestedNetworkId ) use ( $networkId ) {
			if ( $requestedNetworkId !== $networkId ) {
				return null;
			}

			return [
				'scope'        => Settings::SCOPE_SITE_MEMBERS,
				'button_label' => 'Code Label',
			];
		};

		$optionReadCount = 0;
		$optionProbe     = static function ( $pre ) use ( &$optionReadCount ) {
			$optionReadCount++;

			return $pre;
		};

		add_filter( Settings::SETTINGS_FILTER, $settingsFilter, 10, 2 );
		add_filter( 'pre_site_option_' . Settings::OPTION_NAME, $optionProbe );
		try {
			wp_cache_flush();
			$queriesBefore = $wpdb->num_queries;

			$resolved = Settings::resolveForNetwork( $networkId );

			self::assertSame( 0, $optionReadCount );
			self::assertSame( $queriesBefore, $wpdb->num_queries );
			self::assertTrue( $resolved['filtered'] );
			self::assertSame( Settings::SOURCE_FILTER, $resolved['source'] );
			// Omitted keys take plugin defaults (enabled => true), never stored DB values.
			self::assertTrue( $resolved['settings']['enabled'] );
			self::assertSame( Settings::SCOPE_SITE_MEMBERS, $resolved['settings']['scope'] );
			self::assertSame( 'Code Label', $resolved['settings']['button_label'] );
			self::assertTrue( Settings::isFilteredForNetwork( $networkId ) );

			// Other networks where the filter returns null fall back to database storage.
			self::assertFalse( Settings::isFilteredForNetwork( $networkId + 999 ) );
		} finally {
			remove_filter( Settings::SETTINGS_FILTER, $settingsFilter, 10 );
			remove_filter( 'pre_site_option_' . Settings::OPTION_NAME, $optionProbe );
		}

		// Empty array from filter also short-circuits with defaults (enabled => true).
		$emptyFilter = static fn () => [];
		add_filter( Settings::SETTINGS_FILTER, $emptyFilter );
		try {
			$emptyResolved = Settings::resolveForNetwork( $networkId );
			self::assertTrue( $emptyResolved['filtered'] );
			self::assertTrue( $emptyResolved['settings']['enabled'] );
			self::assertSame( Settings::SCOPE_SUPER_ADMINS, $emptyResolved['settings']['scope'] );
		} finally {
			remove_filter( Settings::SETTINGS_FILTER, $emptyFilter );
		}

		// Stored DB values were untouched.
		$stored = Settings::forNetwork( $networkId );
		self::assertFalse( $stored['enabled'] );
		self::assertSame( 'Stored Label', $stored['button_label'] );

		Settings::save( $networkId, [ 'enabled' => true, 'scope' => Settings::SCOPE_SUPER_ADMINS, 'button_label' => '' ] );
	}

	public function testSettingsFilterUnknownKeyEmitsDoingItWrong(): void {
		$networkId  = get_current_network_id();
		$typoFilter = static fn () => [ 'enabeld' => false ];

		add_filter( Settings::SETTINGS_FILTER, $typoFilter );
		$this->setExpectedIncorrectUsage( Settings::SETTINGS_FILTER );
		try {
			$resolved = Settings::resolveForNetwork( $networkId );
			self::assertTrue( $resolved['filtered'] );
			self::assertSame( Settings::SOURCE_FILTER, $resolved['source'] );
			self::assertTrue( $resolved['settings']['enabled'] );
		} finally {
			remove_filter( Settings::SETTINGS_FILTER, $typoFilter );
		}
	}

	public function testSettingsFilterUnrecognizedBooleanFailsClosedWithDoingItWrong(): void {
		$networkId     = get_current_network_id();
		$badBoolFilter = static fn () => [ 'enabled' => 'disabled', 'auto_sign_in' => 'n' ];

		add_filter( Settings::SETTINGS_FILTER, $badBoolFilter );
		$this->setExpectedIncorrectUsage( Settings::SETTINGS_FILTER );
		try {
			$resolved = Settings::resolveForNetwork( $networkId );
			self::assertTrue( $resolved['filtered'] );
			self::assertFalse( $resolved['settings']['enabled'] );
			self::assertFalse( $resolved['settings']['auto_sign_in'] );
		} finally {
			remove_filter( Settings::SETTINGS_FILTER, $badBoolFilter );
		}
	}

	public function testSettingsSaveRefusesDatabaseWriteWhileFiltered(): void {
		$networkId = get_current_network_id();
		Settings::save( $networkId, [ 'button_label' => 'Before Filter' ] );

		$settingsFilter = static fn () => [ 'button_label' => 'From Code' ];
		add_filter( Settings::SETTINGS_FILTER, $settingsFilter );
		$this->setExpectedIncorrectUsage( Settings::class . '::save' );
		try {
			self::assertFalse( Settings::save( $networkId, [ 'button_label' => 'Attempted Write' ] ) );
		} finally {
			remove_filter( Settings::SETTINGS_FILTER, $settingsFilter );
		}

		self::assertSame( 'Before Filter', Settings::forNetwork( $networkId )['button_label'] );
		Settings::save( $networkId, [ 'button_label' => '' ] );
	}

	public function testInvalidSettingsFilterReturnFailsClosedWithoutDatabaseRead(): void {
		global $wpdb;

		$networkId = get_current_network_id();
		Settings::save( $networkId, [ 'enabled' => true, 'scope' => Settings::SCOPE_NETWORK_USERS, 'button_label' => 'Stored Fallback' ] );

		$optionReadCount = 0;
		$optionProbe     = static function ( $pre ) use ( &$optionReadCount ) {
			$optionReadCount++;

			return $pre;
		};

		$invalidFilter = static fn () => 'not-an-array';
		add_filter( Settings::SETTINGS_FILTER, $invalidFilter );
		add_filter( 'pre_site_option_' . Settings::OPTION_NAME, $optionProbe );
		$this->setExpectedIncorrectUsage( Settings::SETTINGS_FILTER );
		try {
			wp_cache_flush();
			$queriesBefore = $wpdb->num_queries;

			$resolved = Settings::resolveForNetwork( $networkId );
			self::assertSame( 0, $optionReadCount );
			self::assertSame( $queriesBefore, $wpdb->num_queries );
			self::assertTrue( $resolved['filtered'] );
			self::assertSame( Settings::SOURCE_INVALID_FILTER, $resolved['source'] );
			self::assertFalse( $resolved['settings']['enabled'] );
			self::assertSame( Settings::SCOPE_SUPER_ADMINS, $resolved['settings']['scope'] );
			self::assertTrue( Settings::isFilteredForNetwork( $networkId ) );
		} finally {
			remove_filter( Settings::SETTINGS_FILTER, $invalidFilter );
			remove_filter( 'pre_site_option_' . Settings::OPTION_NAME, $optionProbe );
		}

		Settings::save( $networkId, [ 'enabled' => true, 'scope' => Settings::SCOPE_SUPER_ADMINS, 'button_label' => '' ] );
	}

	public function testSamlSettingsFilterShortCircuitsWithoutDatabaseRead(): void {
		global $wpdb;

		$networkId = get_current_network_id();
		SamlSettings::save(
			$networkId,
			[
				'enabled'        => false,
				'idp_entity_id'  => 'https://stored.example.org/metadata',
				'auto_provision' => true,
			]
		);

		$samlFilter = static function ( $settings, int $requestedNetworkId ) use ( $networkId ) {
			if ( $requestedNetworkId !== $networkId ) {
				return null;
			}

			return [
				'enabled'       => true,
				'idp_entity_id' => 'https://vault.example.org/metadata',
				'idp_sso_url'   => 'https://vault.example.org/sso',
				'idp_x509cert'  => "-----BEGIN CERTIFICATE-----\nVAULTCERT==\n-----END CERTIFICATE-----",
			];
		};

		$optionReadCount = 0;
		$optionProbe     = static function ( $pre ) use ( &$optionReadCount ) {
			$optionReadCount++;

			return $pre;
		};

		add_filter( SamlSettings::SETTINGS_FILTER, $samlFilter, 10, 2 );
		add_filter( 'pre_site_option_' . SamlSettings::OPTION_NAME, $optionProbe );
		try {
			wp_cache_flush();
			$queriesBefore = $wpdb->num_queries;

			$resolved = SamlSettings::resolveForNetwork( $networkId );

			self::assertSame( 0, $optionReadCount );
			self::assertSame( $queriesBefore, $wpdb->num_queries );
			self::assertTrue( $resolved['filtered'] );
			self::assertSame( SamlSettings::SOURCE_FILTER, $resolved['source'] );
			self::assertTrue( SamlSettings::settingsAreConfigured( $resolved['settings'] ) );
			self::assertSame( 'https://vault.example.org/metadata', $resolved['settings']['idp_entity_id'] );
			self::assertSame( 'VAULTCERT==', $resolved['settings']['idp_x509cert'] );
			// Omitted keys take plugin defaults (auto_provision => false), never stored DB values.
			self::assertFalse( $resolved['settings']['auto_provision'] );
			self::assertFalse( SamlSettings::isFilteredForNetwork( $networkId + 999 ) );
		} finally {
			remove_filter( SamlSettings::SETTINGS_FILTER, $samlFilter, 10 );
			remove_filter( 'pre_site_option_' . SamlSettings::OPTION_NAME, $optionProbe );
		}

		self::assertSame( 'https://stored.example.org/metadata', SamlSettings::forNetwork( $networkId )['idp_entity_id'] );
		SamlSettings::save( $networkId, [ 'enabled' => false, 'idp_entity_id' => '', 'auto_provision' => false ] );
	}

	public function testSamlSettingsFilterUnknownKeyEmitsDoingItWrong(): void {
		$networkId  = get_current_network_id();
		$typoFilter = static fn () => [ 'auto_provison' => true ];

		add_filter( SamlSettings::SETTINGS_FILTER, $typoFilter );
		$this->setExpectedIncorrectUsage( SamlSettings::SETTINGS_FILTER );
		try {
			$resolved = SamlSettings::resolveForNetwork( $networkId );
			self::assertTrue( $resolved['filtered'] );
			self::assertFalse( $resolved['settings']['auto_provision'] );
		} finally {
			remove_filter( SamlSettings::SETTINGS_FILTER, $typoFilter );
		}
	}

	public function testSamlSettingsFilterUnrecognizedBooleanFailsClosedWithDoingItWrong(): void {
		$networkId     = get_current_network_id();
		$badBoolFilter = static fn () => [ 'enabled' => 'disabled', 'auto_provision' => 'n' ];

		add_filter( SamlSettings::SETTINGS_FILTER, $badBoolFilter );
		$this->setExpectedIncorrectUsage( SamlSettings::SETTINGS_FILTER );
		try {
			$resolved = SamlSettings::resolveForNetwork( $networkId );
			self::assertTrue( $resolved['filtered'] );
			self::assertFalse( $resolved['settings']['enabled'] );
			self::assertFalse( $resolved['settings']['auto_provision'] );
		} finally {
			remove_filter( SamlSettings::SETTINGS_FILTER, $badBoolFilter );
		}
	}

	public function testSamlSettingsSaveRefusesDatabaseWriteWhileFiltered(): void {
		$networkId = get_current_network_id();
		SamlSettings::save( $networkId, [ 'idp_entity_id' => 'https://stored.example.org/original' ] );

		$samlFilter = static fn () => [ 'idp_entity_id' => 'https://vault.example.org/filtered' ];
		add_filter( SamlSettings::SETTINGS_FILTER, $samlFilter );
		$this->setExpectedIncorrectUsage( SamlSettings::class . '::save' );
		try {
			self::assertFalse( SamlSettings::save( $networkId, [ 'idp_entity_id' => 'https://attempted.example.org/write' ] ) );
		} finally {
			remove_filter( SamlSettings::SETTINGS_FILTER, $samlFilter );
		}

		self::assertSame( 'https://stored.example.org/original', SamlSettings::forNetwork( $networkId )['idp_entity_id'] );
		SamlSettings::save( $networkId, [ 'idp_entity_id' => '' ] );
	}

	public function testInvalidSamlSettingsFilterReturnFailsClosedWithoutDatabaseRead(): void {
		global $wpdb;

		$networkId = get_current_network_id();
		SamlSettings::save(
			$networkId,
			[
				'enabled'       => true,
				'idp_entity_id' => 'https://stored.example.org/fallback',
				'idp_sso_url'   => 'https://stored.example.org/sso',
				'idp_x509cert'  => 'STOREDCERT==',
			]
		);

		$optionReadCount = 0;
		$optionProbe     = static function ( $pre ) use ( &$optionReadCount ) {
			$optionReadCount++;

			return $pre;
		};

		$invalidFilter = static fn () => false;
		add_filter( SamlSettings::SETTINGS_FILTER, $invalidFilter );
		add_filter( 'pre_site_option_' . SamlSettings::OPTION_NAME, $optionProbe );
		$this->setExpectedIncorrectUsage( SamlSettings::SETTINGS_FILTER );
		try {
			wp_cache_flush();
			$queriesBefore = $wpdb->num_queries;

			$resolved = SamlSettings::resolveForNetwork( $networkId );
			self::assertSame( 0, $optionReadCount );
			self::assertSame( $queriesBefore, $wpdb->num_queries );
			self::assertTrue( $resolved['filtered'] );
			self::assertSame( SamlSettings::SOURCE_INVALID_FILTER, $resolved['source'] );
			self::assertFalse( $resolved['settings']['enabled'] );
			self::assertSame( '', $resolved['settings']['idp_entity_id'] );
			self::assertFalse( SamlSettings::isConfigured( $networkId ) );
		} finally {
			remove_filter( SamlSettings::SETTINGS_FILTER, $invalidFilter );
			remove_filter( 'pre_site_option_' . SamlSettings::OPTION_NAME, $optionProbe );
		}

		SamlSettings::save( $networkId, [ 'enabled' => false, 'idp_entity_id' => '', 'idp_sso_url' => '', 'idp_x509cert' => '' ] );
	}

	public function testSigningKeyFilterShortCircuitsPerIdpBlogWithoutDatabaseReadOrWrite(): void {
		global $wpdb;

		$mainSiteId   = get_main_site_id( get_current_network_id() );
		$secondBlogId = self::factory()->blog->create( [ 'path' => '/second-idp/' ] );
		$firstKey     = str_repeat( '1a', 32 );
		$secondKey    = str_repeat( '2b', 32 );

		try {
			delete_blog_option( $mainSiteId, KeyStore::OPTION_NAME );
			delete_blog_option( $secondBlogId, KeyStore::OPTION_NAME );

			$keyFilter = static function ( $key, int $idpBlogId ) use ( $mainSiteId, $secondBlogId, $firstKey, $secondKey ) {
				return match ( $idpBlogId ) {
					$mainSiteId   => $firstKey,
					$secondBlogId => $secondKey,
					default       => null,
				};
			};

			$optionReadCount = 0;
			$optionProbe     = static function ( $pre ) use ( &$optionReadCount ) {
				$optionReadCount++;

				return $pre;
			};

			add_filter( KeyStore::SIGNING_KEY_FILTER, $keyFilter, 10, 2 );
			add_filter( 'pre_option_' . KeyStore::OPTION_NAME, $optionProbe );
			try {
				wp_cache_flush();
				$queriesBefore = $wpdb->num_queries;

				$resolvedFirst  = KeyStore::resolveForBlog( $mainSiteId );
				$resolvedSecond = KeyStore::resolveForBlog( $secondBlogId );

				self::assertSame( 0, $optionReadCount );
				self::assertSame( $queriesBefore, $wpdb->num_queries );
				self::assertSame( $firstKey, $resolvedFirst['key'] );
				self::assertSame( KeyStore::SOURCE_FILTER, $resolvedFirst['source'] );
				self::assertSame( $secondKey, $resolvedSecond['key'] );
				self::assertSame( KeyStore::SOURCE_FILTER, $resolvedSecond['source'] );
				self::assertSame( KeyStore::SOURCE_FILTER, KeyStore::configuredKeySource( $mainSiteId ) );
				self::assertNull( KeyStore::configuredKeySource( $secondBlogId + 999 ) );
			} finally {
				remove_filter( KeyStore::SIGNING_KEY_FILTER, $keyFilter, 10 );
				remove_filter( 'pre_option_' . KeyStore::OPTION_NAME, $optionProbe );
			}

			// No key was generated or persisted in wp_options while filtered.
			self::assertSame( '', get_blog_option( $mainSiteId, KeyStore::OPTION_NAME, '' ) );
			self::assertSame( '', get_blog_option( $secondBlogId, KeyStore::OPTION_NAME, '' ) );
		} finally {
			wp_delete_site( $secondBlogId );
		}
	}

	public function testSigningKeyFilterRoundTripsTicketAndInvalidKeyFailsClosed(): void {
		$networkId   = get_current_network_id();
		$mainSiteId  = get_main_site_id( $networkId );
		$clientId    = self::factory()->blog->create( [ 'path' => '/filtered-key-client/' ] );
		$superAdmin  = self::factory()->user->create( [ 'user_login' => 'filtered_key_admin' ] );
		$vaultKey    = str_repeat( '6f', 32 );
		$state       = str_repeat( 'a', 64 );

		grant_super_admin( $superAdmin );
		delete_blog_option( $mainSiteId, KeyStore::OPTION_NAME );

		try {
			$validFilter = static fn () => $vaultKey;
			add_filter( KeyStore::SIGNING_KEY_FILTER, $validFilter );
			try {
				$user   = get_userdata( $superAdmin );
				self::assertNotFalse( $user );

				$now    = time();
				$ticket = new Ticket(
					$mainSiteId,
					$clientId,
					$superAdmin,
					$user->user_login,
					$user->user_email,
					$user->display_name,
					'',
					$state,
					bin2hex( random_bytes( 16 ) ),
					$now,
					$now + 60
				);
				$token = TicketSigner::issue( $ticket, KeyStore::getForBlog( $mainSiteId ) );

				switch_to_blog( $clientId );
				try {
					$redeemed = ClientFlow::verifyAndConsumeTicket( $token, $state );
				} finally {
					restore_current_blog();
				}

				self::assertInstanceOf( Ticket::class, $redeemed );
				self::assertSame( $superAdmin, $redeemed->userId );
				self::assertSame( '', get_blog_option( $mainSiteId, KeyStore::OPTION_NAME, '' ) );
			} finally {
				remove_filter( KeyStore::SIGNING_KEY_FILTER, $validFilter );
			}

			// A vault miss returning '' must fail closed on ticket verification without reading or writing DB keys.
			$brokenFilter = static fn () => '';
			add_filter( KeyStore::SIGNING_KEY_FILTER, $brokenFilter );
			$this->setExpectedIncorrectUsage( KeyStore::SIGNING_KEY_FILTER );
			try {
				$now    = time();
				$ticket = new Ticket(
					$mainSiteId,
					$clientId,
					$superAdmin,
					'filtered_key_admin',
					'filtered_key_admin@example.org',
					'Admin',
					'',
					$state,
					bin2hex( random_bytes( 16 ) ),
					$now,
					$now + 60
				);
				$token = TicketSigner::issue( $ticket, $vaultKey );

				switch_to_blog( $clientId );
				try {
					$rejected = ClientFlow::verifyAndConsumeTicket( $token, $state );
				} finally {
					restore_current_blog();
				}

				self::assertInstanceOf( WP_Error::class, $rejected );
				self::assertSame( ClientFlow::ERROR_INVALID_TICKET, $rejected->get_error_code() );
				self::assertSame( '', get_blog_option( $mainSiteId, KeyStore::OPTION_NAME, '' ) );
			} finally {
				remove_filter( KeyStore::SIGNING_KEY_FILTER, $brokenFilter );
			}
		} finally {
			revoke_super_admin( $superAdmin );
			wp_delete_site( $clientId );
		}
	}

	public function testSigningKeyRotationIsRefusedWhileFiltered(): void {
		$mainSiteId  = get_main_site_id( get_current_network_id() );
		$filteredKey = str_repeat( '3c', 32 );
		delete_blog_option( $mainSiteId, KeyStore::OPTION_NAME );

		$keyFilter = static fn () => $filteredKey;
		add_filter( KeyStore::SIGNING_KEY_FILTER, $keyFilter );
		$this->setExpectedIncorrectUsage( KeyStore::class . '::rotateForBlog' );
		try {
			self::assertSame( $filteredKey, KeyStore::rotateForBlog( $mainSiteId ) );
		} finally {
			remove_filter( KeyStore::SIGNING_KEY_FILTER, $keyFilter );
		}

		self::assertSame( '', get_blog_option( $mainSiteId, KeyStore::OPTION_NAME, '' ) );
	}

	/**
	 * @dataProvider invalidSigningKeyProvider
	 * @param mixed $invalidValue
	 */
	public function testInvalidSigningKeyFilterValuesFailClosedWithoutDatabaseAccess( $invalidValue ): void {
		global $wpdb;

		$mainSiteId = get_main_site_id( get_current_network_id() );
		$storedKey  = str_repeat( '4d', 32 );
		update_blog_option( $mainSiteId, KeyStore::OPTION_NAME, $storedKey );

		$optionReadCount = 0;
		$optionProbe     = static function ( $pre ) use ( &$optionReadCount ) {
			$optionReadCount++;

			return $pre;
		};

		$keyFilter = static fn () => $invalidValue;
		add_filter( KeyStore::SIGNING_KEY_FILTER, $keyFilter );
		add_filter( 'pre_option_' . KeyStore::OPTION_NAME, $optionProbe );
		$this->setExpectedIncorrectUsage( KeyStore::SIGNING_KEY_FILTER );
		try {
			wp_cache_flush();
			$queriesBefore = $wpdb->num_queries;

			$first  = KeyStore::resolveForBlog( $mainSiteId );
			$second = KeyStore::resolveForBlog( $mainSiteId );

			self::assertSame( 0, $optionReadCount );
			self::assertSame( $queriesBefore, $wpdb->num_queries );
			self::assertSame( KeyStore::SOURCE_INVALID_FILTER, $first['source'] );
			self::assertSame( KeyStore::SOURCE_INVALID_FILTER, $second['source'] );
			self::assertNotSame( $storedKey, $first['key'] );
			self::assertNotSame( $first['key'], $second['key'] );
			self::assertSame( KeyStore::SOURCE_INVALID_FILTER, KeyStore::configuredKeySource( $mainSiteId ) );
		} finally {
			remove_filter( KeyStore::SIGNING_KEY_FILTER, $keyFilter );
			remove_filter( 'pre_option_' . KeyStore::OPTION_NAME, $optionProbe );
		}

		// Stored DB key was never overwritten.
		self::assertSame( $storedKey, get_blog_option( $mainSiteId, KeyStore::OPTION_NAME, '' ) );
	}

	/** @return array<string, array{mixed}> */
	public static function invalidSigningKeyProvider(): array {
		return [
			'empty string'     => [ '' ],
			'too short'        => [ 'abcd' ],
			'64-char non-hex'  => [ str_repeat( 'zz', 32 ) ],
			'65-char hex'      => [ str_repeat( 'a', 65 ) ],
			'uppercase hex'    => [ str_repeat( 'AB', 32 ) ],
			'trailing newline' => [ str_repeat( 'ab', 32 ) . "\n" ],
			'boolean false'    => [ false ],
			'array'            => [ [] ],
			'integer'          => [ 12345 ],
		];
	}
}
