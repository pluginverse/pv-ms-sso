<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Integration;

use PV\MsSso\KeyStore;
use PV\MsSso\SamlSettings;
use PV\MsSso\Settings;
use PV\MsSso\SettingsPage;
use WP_UnitTestCase;

use function add_filter;
use function add_role;
use function delete_blog_option;
use function do_action;
use function get_blog_option;
use function get_current_network_id;
use function get_network_option;
use function has_action;
use function ob_get_clean;
use function ob_start;
use function remove_action;
use function remove_filter;
use function restore_current_blog;
use function switch_to_blog;
use function update_network_option;
use function wp_create_nonce;
use function wp_dequeue_script;
use function wp_deregister_script;
use function wp_script_is;
use function wp_set_current_user;

/**
 * The SAML form of the network settings screen, driven through
 * SettingsPage::render() the way wp-admin calls it. The identity site is a
 * designated site, not the site showing the screen.
 */
final class SettingsPageTest extends WP_UnitTestCase {

	private const NONCE_ACTION    = 'pv_wpms_sso_settings';
	private const STORED_ENTITY   = 'https://idp.example.org/saml/metadata/stored';
	private const POSTED_ENTITY   = 'https://idp.example.org/saml/metadata/posted';
	private const IDENTITY_ROLE   = 'Onboarding Manager';

	private int $superAdminUserId;
	private int $identityBlogId;
	private string $originalRequestMethod;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
	}

	public function setUp(): void {
		parent::setUp();

		$this->originalRequestMethod = (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' );

		$this->superAdminUserId = self::factory()->user->create( [ 'user_login' => 'settings_super_admin' ] );
		grant_super_admin( $this->superAdminUserId );
		wp_set_current_user( $this->superAdminUserId );

		$this->identityBlogId = self::factory()->blog->create( [ 'path' => '/settings-identity/' ] );

		Settings::save(
			get_current_network_id(),
			[ 'enabled' => true, 'idp_blog_id' => $this->identityBlogId, 'scope' => Settings::SCOPE_NETWORK_USERS ]
		);
		SamlSettings::save(
			get_current_network_id(),
			[
				'enabled'        => false,
				'idp_entity_id'  => self::STORED_ENTITY,
				'auto_provision' => false,
			]
		);
	}

	public function tearDown(): void {
		$_POST                     = [];
		$_REQUEST                  = [];
		$_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;

		revoke_super_admin( $this->superAdminUserId );
		wp_delete_site( $this->identityBlogId );

		remove_action( 'admin_enqueue_scripts', [ SettingsPage::class, 'enqueueAssets' ] );
		wp_dequeue_script( SettingsPage::SCRIPT_HANDLE );
		wp_deregister_script( SettingsPage::SCRIPT_HANDLE );

		parent::tearDown();
	}

	public function testSamlFormOffersNoRoleForEveryoneAndSaysNewAccountsAreSubscribers(): void {
		$html = $this->renderSettingsPage();

		self::assertStringContainsString( 'name="saml_auto_provision"', $html );
		self::assertStringContainsString( 'New accounts are Subscribers on the identity site, unless', $html );
		self::assertStringNotContainsString( 'saml_default_role', $html );
	}

	public function testSavingTheSamlFormStoresItAndIgnoresAPostedRole(): void {
		$html = $this->postSamlForm( [ 'saml_default_role' => 'administrator' ] );

		self::assertStringContainsString( 'SAML settings saved.', $html );

		$storedSettings = get_network_option( get_current_network_id(), SamlSettings::OPTION_NAME );
		self::assertIsArray( $storedSettings );
		self::assertSame( self::POSTED_ENTITY, $storedSettings['idp_entity_id'] );
		self::assertTrue( $storedSettings['auto_provision'] );
		self::assertArrayNotHasKey( 'default_role', $storedSettings );
	}

	public function testGroupTableOffersTheRolesRegisteredOnTheIdentitySite(): void {
		switch_to_blog( $this->identityBlogId );
		add_role( self::IDENTITY_ROLE, 'Onboarding manager' );
		restore_current_blog();

		$html = $this->renderSettingsPage();

		// The empty row and the template for new rows.
		self::assertStringContainsString( 'name="saml_role_map[0][group]" value=""', $html );
		self::assertStringContainsString( 'name="saml_role_map[__ROW__][group]"', $html );
		self::assertStringContainsString( 'value="administrator"', $html );
		self::assertStringContainsString( 'value="' . self::IDENTITY_ROLE . '"', $html );
		self::assertStringContainsString( 'every sign-in through your provider replaces the person', $html );
	}

	public function testSavingTheGroupTableStoresEveryCompleteRow(): void {
		switch_to_blog( $this->identityBlogId );
		add_role( self::IDENTITY_ROLE, 'Onboarding manager' );
		restore_current_blog();

		$html = $this->postSamlForm( [
			'saml_role_attribute' => 'memberOf',
			'saml_role_map'       => [
				'0' => [ 'group' => ' Technical Support ', 'roles' => [ 'editor', self::IDENTITY_ROLE ] ],
				'3' => [ 'group' => "R&D \\\"Core\\\"", 'roles' => [ 'author' ] ],
				'4' => [ 'group' => 'Technical Support', 'roles' => [ 'editor', 'author' ] ],
				'5' => [ 'group' => '' ],
			],
		] );

		self::assertStringContainsString( 'SAML settings saved.', $html );
		$stored = SamlSettings::forNetwork( get_current_network_id() );
		self::assertSame( 'memberOf', $stored['role_attribute'] );
		self::assertSame(
			[
				'Technical Support' => [ 'editor', self::IDENTITY_ROLE, 'author' ],
				'R&D "Core"'        => [ 'author' ],
			],
			$stored['role_map']
		);

		self::assertStringContainsString( 'name="saml_role_map[0][group]" value="Technical Support"', $html );
		self::assertStringContainsString( 'name="saml_role_map[1][group]" value="R&amp;D &quot;Core&quot;"', $html );
		self::assertStringContainsString( 'name="saml_role_map[2][group]" value=""', $html );
		self::assertMatchesRegularExpression( '/name="saml_role_map\[0\]\[roles\]\[\]" value="editor"\s+checked/', $html );
		self::assertDoesNotMatchRegularExpression( '/name="saml_role_map\[0\]\[roles\]\[\]" value="administrator"\s+checked/', $html );
	}

	public function testClearingTheGroupTableTurnsTheMapOff(): void {
		SamlSettings::save( get_current_network_id(), [ 'role_map' => [ 'SEO' => [ 'editor' ] ] ] );

		$this->postSamlForm( [ 'saml_role_map' => [ [ 'group' => '' ] ] ] );

		self::assertSame( [], SamlSettings::forNetwork( get_current_network_id() )['role_map'] );
	}

	/**
	 * @dataProvider refusedGroupRowProvider
	 * @param array<string, mixed> $row
	 */
	public function testAnIncompleteGroupRowSavesNothingAndKeepsWhatWasTyped( array $row, string $expectedError, string $expectedField ): void {
		$html = $this->postSamlForm( [ 'saml_role_map' => [ $row ] ] );

		self::assertStringContainsString( 'notice-error', $html );
		self::assertStringContainsString( $expectedError, $html );
		self::assertStringContainsString( 'SAML settings were not saved.', $html );
		self::assertStringContainsString( $expectedField, $html );
		self::assertStringContainsString( 'value="' . self::POSTED_ENTITY . '"', $html );

		$stored = SamlSettings::forNetwork( get_current_network_id() );
		self::assertSame( self::STORED_ENTITY, $stored['idp_entity_id'] );
		self::assertSame( [], $stored['role_map'] );
	}

	/** @return array<string, array{array<string, mixed>, string, string}> */
	public static function refusedGroupRowProvider(): array {
		return [
			'group without a role'   => [ [ 'group' => 'SEO' ], 'Choose at least one role for the group &quot;SEO&quot;', 'name="saml_role_map[0][group]" value="SEO"' ],
			'role without a group'   => [ [ 'group' => '', 'roles' => [ 'editor' ] ], 'Enter the group name for every row that has a role', 'name="saml_role_map[0][roles][]" value="editor"  checked' ],
			'role not on the site'   => [ [ 'group' => 'SEO', 'roles' => [ 'retired_role' ] ], 'These roles are not registered on the identity site: retired_role.', 'name="saml_role_map[0][group]" value="SEO"' ],
		];
	}

	/**
	 * Sanitizing would turn these into the name of another, usually wider group.
	 *
	 * @dataProvider alteredNameProvider
	 */
	public function testANameThatCannotBeStoredUnchangedIsRefusedAndKeptAsTyped( string $typedName ): void {
		$this->postSamlForm( [ 'saml_role_map' => [ [ 'group' => 'SEO', 'roles' => [ 'editor' ] ] ] ] );

		$html = $this->postSamlForm( [ 'saml_role_map' => [ [ 'group' => ' ' . $typedName, 'roles' => [ 'administrator' ] ] ] ] );
		self::assertStringContainsString( 'WordPress would change the name &quot;' . esc_html( $typedName ) . '&quot;', $html );
		self::assertStringContainsString( 'name="saml_role_map[0][group]" value="' . esc_attr( $typedName ) . '"', $html );

		$html = $this->postSamlForm( [ 'saml_role_attribute' => $typedName ] );
		self::assertStringContainsString( 'WordPress would change the name &quot;' . esc_html( $typedName ) . '&quot;', $html );
		self::assertStringContainsString( 'id="pv-ms-sso-saml-role-attribute" value="' . esc_attr( $typedName ) . '"', $html );

		$stored = SamlSettings::forNetwork( get_current_network_id() );
		self::assertSame( [ 'SEO' => [ 'editor' ] ], $stored['role_map'] );
		self::assertSame( SamlSettings::DEFAULT_ROLE_ATTRIBUTE, $stored['role_attribute'] );
	}

	/** @return array<string, array{string}> */
	public static function alteredNameProvider(): array {
		return [
			'angle brackets'  => [ 'Staff <Admins>' ],
			'percent code'    => [ 'Staff %ab' ],
			'repeated spaces' => [ 'Site  Admins' ],
		];
	}

	/** @dataProvider unusableSiteFlagProvider */
	public function testAnUnusableSiteIsRefusedAsIdentitySite( string $siteFlag ): void {
		$unusableBlogId = self::factory()->blog->create( [ 'path' => '/unusable-identity/' ] );
		update_blog_status( $unusableBlogId, $siteFlag, '1' );

		$html = $this->postForm( [ 'action' => 'save_settings', 'enabled' => '1', 'idp_source' => 'designated', 'idp_blog_id' => (string) $unusableBlogId, 'scope' => Settings::SCOPE_NETWORK_USERS ] );

		self::assertStringContainsString( 'does not exist, or is archived, deleted, or marked as spam', $html );
		self::assertSame( $this->identityBlogId, Settings::forNetwork( get_current_network_id() )['idp_blog_id'] );
	}

	/** @return array<string, array{string}> */
	public static function unusableSiteFlagProvider(): array {
		return [ 'archived' => [ 'archived' ], 'deleted' => [ 'deleted' ], 'spam' => [ 'spam' ] ];
	}

	public function testSaysWhenTheIdentitySiteOfAnotherNetworkCannotRunSaml(): void {
		$otherNetworkId = self::factory()->network->create( [ 'domain' => 'saml-elsewhere.test', 'path' => '/' ] );
		$otherMainSite  = self::factory()->blog->create( [ 'domain' => 'saml-elsewhere.test', 'path' => '/', 'site_id' => $otherNetworkId ] );
		$otherSubsite   = self::factory()->blog->create( [ 'domain' => 'saml-elsewhere.test', 'path' => '/team/', 'site_id' => $otherNetworkId ] );
		update_network_option( $otherNetworkId, 'main_site', $otherMainSite );
		$notice = 'SAML sign-in is not available through this identity site';

		Settings::save( $otherNetworkId, [ 'enabled' => true, 'idp_blog_id' => $otherMainSite ] );
		Settings::save( get_current_network_id(), [ 'idp_blog_id' => $otherSubsite ] );
		self::assertStringContainsString( $notice, $this->renderSettingsPage() );

		Settings::save( get_current_network_id(), [ 'idp_blog_id' => $otherMainSite ] );
		self::assertStringNotContainsString( $notice, $this->renderSettingsPage() );
	}

	public function testWarnsAboutMappedRolesTheIdentitySiteDoesNotRegister(): void {
		SamlSettings::save( get_current_network_id(), [ 'role_map' => [ 'SEO' => [ 'editor', 'retired_role' ] ] ] );

		$html = $this->renderSettingsPage();

		self::assertStringContainsString( 'mapped to roles the identity site does not register', $html );
		self::assertStringContainsString( '<code>retired_role</code>', $html );
	}

	public function testRotateKeyConfirmationUsesDataAttributeAndEnqueuedScript(): void {
		global $submenu, $_registered_pages, $admin_page_hooks;

		$html = $this->renderSettingsPage();
		self::assertStringContainsString( 'data-pv-ms-sso-confirm="', $html );
		self::assertStringNotContainsString( 'onsubmit=', $html );

		$originalSubmenu         = $submenu;
		$originalRegisteredPages = $_registered_pages;
		$originalAdminPageHooks  = $admin_page_hooks;
		$expectedHook            = 'settings_page_' . SettingsPage::MENU_SLUG;

		try {
			$submenu                             = [];
			$_registered_pages                   = [];
			$admin_page_hooks['settings.php']    = 'settings';

			SettingsPage::register();

			// Asset enqueue callback is not attached until the SSO screen itself loads.
			self::assertFalse( has_action( 'admin_enqueue_scripts', [ SettingsPage::class, 'enqueueAssets' ] ) );
			self::assertNotFalse( has_action( 'load-' . $expectedHook, [ SettingsPage::class, 'registerAssetsHook' ] ) );

			do_action( 'load-' . $expectedHook );
			self::assertNotFalse( has_action( 'admin_enqueue_scripts', [ SettingsPage::class, 'enqueueAssets' ] ) );

			SettingsPage::enqueueAssets();
			self::assertTrue( wp_script_is( SettingsPage::SCRIPT_HANDLE, 'enqueued' ) );
		} finally {
			remove_action( 'load-' . $expectedHook, [ SettingsPage::class, 'registerAssetsHook' ] );
			$submenu          = $originalSubmenu;
			$_registered_pages = $originalRegisteredPages;
			$admin_page_hooks = $originalAdminPageHooks;
		}
	}

	public function testMenuRegistrationIsSkippedWhenSettingsAreFilteredForCurrentNetwork(): void {
		global $submenu, $_registered_pages;

		$originalSubmenu         = $submenu;
		$originalRegisteredPages = $_registered_pages;
		$networkId               = get_current_network_id();

		try {
			// Without filter: menu item is registered.
			$submenu            = [];
			$_registered_pages  = [];
			SettingsPage::register();
			self::assertTrue( $this->submenuContainsSlug( $submenu, SettingsPage::MENU_SLUG ) );

			// With filter returning an array for this network: menu item is omitted.
			$filterForCurrent = static fn ( $settings, int $id ) => $id === $networkId ? [ 'enabled' => true ] : null;
			add_filter( Settings::SETTINGS_FILTER, $filterForCurrent, 10, 2 );
			try {
				$submenu           = [];
				$_registered_pages = [];
				SettingsPage::register();
				self::assertFalse( $this->submenuContainsSlug( $submenu, SettingsPage::MENU_SLUG ) );
			} finally {
				remove_filter( Settings::SETTINGS_FILTER, $filterForCurrent, 10 );
			}

			// With filter returning null for this network (e.g. another network is filtered): menu item is registered.
			$filterForOther = static fn ( $settings, int $id ) => $id === ( $networkId + 1 ) ? [ 'enabled' => true ] : null;
			add_filter( Settings::SETTINGS_FILTER, $filterForOther, 10, 2 );
			try {
				$submenu           = [];
				$_registered_pages = [];
				SettingsPage::register();
				self::assertTrue( $this->submenuContainsSlug( $submenu, SettingsPage::MENU_SLUG ) );
			} finally {
				remove_filter( Settings::SETTINGS_FILTER, $filterForOther, 10 );
			}

			// With filter returning an invalid non-null value: menu item stays registered so admins see the error notice.
			$invalidFilter = static fn () => false;
			add_filter( Settings::SETTINGS_FILTER, $invalidFilter );
			$this->setExpectedIncorrectUsage( Settings::SETTINGS_FILTER );
			try {
				$submenu           = [];
				$_registered_pages = [];
				SettingsPage::register();
				self::assertTrue( $this->submenuContainsSlug( $submenu, SettingsPage::MENU_SLUG ) );

				$invalidHtml = $this->renderSettingsPage();
				self::assertStringContainsString( 'notice-error', $invalidHtml );
				self::assertStringContainsString( 'Network single sign-on is disabled because the pv_ms_sso/settings filter returned an invalid value.', $invalidHtml );
				self::assertStringNotContainsString( '<form', $invalidHtml );
			} finally {
				remove_filter( Settings::SETTINGS_FILTER, $invalidFilter );
			}
		} finally {
			$submenu           = $originalSubmenu;
			$_registered_pages = $originalRegisteredPages;
		}
	}

	public function testDirectRenderWhenSettingsAreFilteredShowsNoFormsAndRefusesPosts(): void {
		$networkId      = get_current_network_id();
		$settingsFilter = static fn () => [ 'enabled' => true, 'scope' => Settings::SCOPE_SITE_MEMBERS ];

		add_filter( Settings::SETTINGS_FILTER, $settingsFilter );
		try {
			$getHtml = $this->renderSettingsPage();
			self::assertStringContainsString( 'Network single sign-on settings are configured in code.', $getHtml );
			self::assertStringNotContainsString( '<form', $getHtml );

			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = [
				'action'       => 'save_settings',
				'button_label' => 'Should Not Save',
			];
			$_REQUEST                  = [ '_wpnonce' => wp_create_nonce( self::NONCE_ACTION ) ];

			$postHtml = $this->renderSettingsPage();
			self::assertStringContainsString( 'notice-error', $postHtml );
			self::assertStringContainsString( 'Network single sign-on settings are configured in code and cannot be saved here.', $postHtml );
			self::assertStringNotContainsString( '<form', $postHtml );
		} finally {
			remove_filter( Settings::SETTINGS_FILTER, $settingsFilter );
		}

		self::assertSame( '', Settings::forNetwork( $networkId )['button_label'] );
	}

	public function testSamlSectionHidesFormKeepsUrlsAndRefusesPostWhenOnlySamlIsFiltered(): void {
		$samlFilter = static fn () => [
			'enabled'        => true,
			'idp_entity_id'  => 'https://vault.example.org/metadata',
			'idp_sso_url'    => 'https://vault.example.org/sso',
			'idp_x509cert'   => 'VAULTCERT==',
			'auto_provision' => true,
		];

		add_filter( SamlSettings::SETTINGS_FILTER, $samlFilter );
		try {
			$html = $this->renderSettingsPage();

			// Network SSO form stays editable.
			self::assertStringContainsString( 'value="save_settings"', $html );
			// SAML URLs stay visible, but the SAML form is replaced.
			self::assertStringContainsString( 'SAML metadata (entity ID)', $html );
			self::assertStringContainsString( 'ACS (response) URL', $html );
			self::assertStringContainsString( 'External single sign-on (SAML) settings are configured in code.', $html );
			self::assertStringNotContainsString( 'value="save_saml_settings"', $html );

			$postHtml = $this->postSamlForm();
			self::assertStringContainsString( 'notice-error', $postHtml );
			self::assertStringContainsString( 'External single sign-on (SAML) settings are configured in code and cannot be saved here.', $postHtml );
		} finally {
			remove_filter( SamlSettings::SETTINGS_FILTER, $samlFilter );
		}

		self::assertSame( self::STORED_ENTITY, SamlSettings::forNetwork( get_current_network_id() )['idp_entity_id'] );
	}

	public function testSigningKeySectionHidesRotationCallsFilterOnceAndRefusesPostWhenKeyIsFiltered(): void {
		$filteredKey  = str_repeat( '5e', 32 );
		$invokeCount  = 0;
		$keyFilter    = static function () use ( $filteredKey, &$invokeCount ): string {
			$invokeCount++;

			return $filteredKey;
		};

		delete_blog_option( $this->identityBlogId, KeyStore::OPTION_NAME );

		add_filter( KeyStore::SIGNING_KEY_FILTER, $keyFilter );
		try {
			$html = $this->renderSettingsPage();

			self::assertSame( 1, $invokeCount );
			self::assertStringContainsString( KeyStore::fingerprint( $filteredKey ), $html );
			self::assertStringContainsString( 'The signing key is configured via a filter. Rotate it there.', $html );
			self::assertStringNotContainsString( 'value="rotate_key"', $html );

			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = [ 'action' => 'rotate_key' ];
			$_REQUEST                  = [ '_wpnonce' => wp_create_nonce( self::NONCE_ACTION ) ];

			$postHtml = $this->renderSettingsPage();
			self::assertStringContainsString( 'notice-error', $postHtml );
			self::assertStringContainsString( 'The signing key is configured via a filter. Rotate it there.', $postHtml );
		} finally {
			remove_filter( KeyStore::SIGNING_KEY_FILTER, $keyFilter );
		}

		self::assertSame( '', get_blog_option( $this->identityBlogId, KeyStore::OPTION_NAME, '' ) );
	}

	public function testInvalidSamlAndSigningKeyFiltersShowErrorNoticesAndRefusePosts(): void {
		delete_blog_option( $this->identityBlogId, KeyStore::OPTION_NAME );

		$invalidSamlFilter = static fn () => false;
		$invalidKeyFilter  = static fn () => '';

		add_filter( SamlSettings::SETTINGS_FILTER, $invalidSamlFilter );
		add_filter( KeyStore::SIGNING_KEY_FILTER, $invalidKeyFilter );
		$this->setExpectedIncorrectUsage( SamlSettings::SETTINGS_FILTER );
		$this->setExpectedIncorrectUsage( KeyStore::SIGNING_KEY_FILTER );
		try {
			$html = $this->renderSettingsPage();

			self::assertStringContainsString( 'The signing key filter returned an invalid value.', $html );
			self::assertStringNotContainsString( 'Current key fingerprint:', $html );
			self::assertStringNotContainsString( 'value="rotate_key"', $html );
			self::assertStringContainsString( 'External single sign-on (SAML) is disabled because the pv_ms_sso/saml_settings filter returned an invalid value.', $html );
			self::assertStringNotContainsString( 'value="save_saml_settings"', $html );

			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = [ 'action' => 'rotate_key' ];
			$_REQUEST                  = [ '_wpnonce' => wp_create_nonce( self::NONCE_ACTION ) ];
			$rotatePostHtml            = $this->renderSettingsPage();
			self::assertStringContainsString( 'Fix the pv_ms_sso/signing_key filter instead of rotating here.', $rotatePostHtml );

			$samlPostHtml = $this->postSamlForm();
			self::assertStringContainsString( 'External single sign-on (SAML) settings are configured in code and cannot be saved here.', $samlPostHtml );
		} finally {
			remove_filter( SamlSettings::SETTINGS_FILTER, $invalidSamlFilter );
			remove_filter( KeyStore::SIGNING_KEY_FILTER, $invalidKeyFilter );
		}

		self::assertSame( '', get_blog_option( $this->identityBlogId, KeyStore::OPTION_NAME, '' ) );
		self::assertSame( self::STORED_ENTITY, SamlSettings::forNetwork( get_current_network_id() )['idp_entity_id'] );
	}

	public function testCrossNetworkAdminMustBeSuperAdminOfTargetNetworkForSamlAndKeyRotation(): void {
		$currentNetworkId = get_current_network_id();
		$otherNetworkId   = (int) self::factory()->network->create( [ 'domain' => 'other-idp.test', 'path' => '/' ] );
		$otherIdpBlogId   = (int) self::factory()->blog->create( [ 'domain' => 'other-idp.test', 'path' => '/', 'site_id' => $otherNetworkId ] );

		try {
			Settings::save( $currentNetworkId, [ 'enabled' => true, 'idp_blog_id' => $otherIdpBlogId ] );
			SamlSettings::save(
				$otherNetworkId,
				[
					'enabled'        => false,
					'idp_entity_id'  => self::STORED_ENTITY,
					'auto_provision' => false,
					]
			);
			$originalKey = KeyStore::getForBlog( $otherIdpBlogId );
			update_network_option( $otherNetworkId, 'site_admins', [ 'some_other_admin' ] );

			// Super admin of current network only: cannot see or submit cross-network key rotation or SAML form.
			$html = $this->renderSettingsPage();
			self::assertStringContainsString( 'value="save_settings"', $html );
			self::assertStringContainsString( 'only super admins of that network may rotate its signing key.', $html );
			self::assertStringNotContainsString( 'value="rotate_key"', $html );
			self::assertStringContainsString( 'only super admins of that network may edit its SAML application.', $html );
			self::assertStringNotContainsString( 'value="save_saml_settings"', $html );

			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = [ 'action' => 'rotate_key' ];
			$_REQUEST                  = [ '_wpnonce' => wp_create_nonce( self::NONCE_ACTION ) ];
			$rotateRefusedHtml         = $this->renderSettingsPage();
			self::assertStringContainsString( 'notice-error', $rotateRefusedHtml );
			self::assertStringContainsString( 'only super admins of that network may rotate its signing key.', $rotateRefusedHtml );
			self::assertSame( $originalKey, KeyStore::getForBlog( $otherIdpBlogId ) );

			$samlRefusedHtml = $this->postSamlForm();
			self::assertStringContainsString( 'notice-error', $samlRefusedHtml );
			self::assertStringContainsString( 'only super admins of that network may edit its SAML application.', $samlRefusedHtml );
			self::assertSame( self::STORED_ENTITY, SamlSettings::forNetwork( $otherNetworkId )['idp_entity_id'] );

			// Once granted super admin on the target network, both UI forms and POSTs succeed.
			update_network_option( $otherNetworkId, 'site_admins', [ 'settings_super_admin' ] );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_POST                     = [];
			$_REQUEST                  = [];

			$allowedHtml = $this->renderSettingsPage();
			self::assertStringContainsString( 'value="rotate_key"', $allowedHtml );
			self::assertStringContainsString( 'value="save_saml_settings"', $allowedHtml );

			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = [ 'action' => 'rotate_key' ];
			$_REQUEST                  = [ '_wpnonce' => wp_create_nonce( self::NONCE_ACTION ) ];
			$rotateAllowedHtml         = $this->renderSettingsPage();
			self::assertStringContainsString( 'Signing key rotated.', $rotateAllowedHtml );
			self::assertNotSame( $originalKey, KeyStore::getForBlog( $otherIdpBlogId ) );

			$samlAllowedHtml = $this->postSamlForm();
			self::assertStringContainsString( 'SAML settings saved.', $samlAllowedHtml );
			self::assertSame( self::POSTED_ENTITY, SamlSettings::forNetwork( $otherNetworkId )['idp_entity_id'] );
		} finally {
			wp_delete_site( $otherIdpBlogId );
		}
	}

	public function testUnknownPostActionIsRefusedWithoutSavingSettings(): void {
		$networkId = get_current_network_id();
		Settings::save( $networkId, [ 'button_label' => 'Keep Existing Label' ] );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'action'       => 'unexpected_action',
			'button_label' => 'Should Not Overwrite',
		];
		$_REQUEST                  = [ '_wpnonce' => wp_create_nonce( self::NONCE_ACTION ) ];

		$html = $this->renderSettingsPage();
		self::assertStringContainsString( 'notice-error', $html );
		self::assertStringContainsString( 'Unknown settings action. Settings were not saved.', $html );
		self::assertSame( 'Keep Existing Label', Settings::forNetwork( $networkId )['button_label'] );
	}

	public function testSingleSiteNoticeRendersOnlyForUsersWhoCanActivatePlugins(): void {
		ob_start();
		\PV\MsSso\single_site_notice();
		$adminNotice = (string) ob_get_clean();
		self::assertStringContainsString( 'requires WordPress Multisite', $adminNotice );

		$subscriberId = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriberId );
		try {
			ob_start();
			\PV\MsSso\single_site_notice();
			$subscriberNotice = (string) ob_get_clean();
			self::assertSame( '', $subscriberNotice );
		} finally {
			wp_set_current_user( $this->superAdminUserId );
		}
	}

	/** @param mixed $submenu */
	private function submenuContainsSlug( $submenu, string $slug ): bool {
		if ( ! is_array( $submenu ) || ! isset( $submenu['settings.php'] ) || ! is_array( $submenu['settings.php'] ) ) {
			return false;
		}

		foreach ( $submenu['settings.php'] as $item ) {
			if ( is_array( $item ) && isset( $item[2] ) && $slug === $item[2] ) {
				return true;
			}
		}

		return false;
	}

	/** @param array<string, mixed> $extraFields */
	private function postSamlForm( array $extraFields = [] ): string {
		return $this->postForm(
			array_merge(
				[
					'action'              => 'save_saml_settings',
					'saml_idp_entity_id'  => self::POSTED_ENTITY,
					'saml_auto_provision' => '1',
				],
				$extraFields
			)
		);
	}

	/** @param array<string, mixed> $fields */
	private function postForm( array $fields ): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = $fields;
		$_REQUEST                  = [ '_wpnonce' => wp_create_nonce( self::NONCE_ACTION ) ];

		return $this->renderSettingsPage();
	}

	private function renderSettingsPage(): string {
		ob_start();
		try {
			SettingsPage::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}
}
