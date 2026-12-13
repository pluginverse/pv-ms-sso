<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Integration;

use PV\MsSso\SamlSettings;
use PV\MsSso\Settings;
use PV\MsSso\SettingsPage;
use WP_UnitTestCase;

use function add_role;
use function get_current_network_id;
use function ob_get_clean;
use function ob_start;
use function restore_current_blog;
use function switch_to_blog;
use function wp_create_nonce;
use function wp_set_current_user;

/**
 * The SAML form of the network settings screen, driven through
 * SettingsPage::render() the way wp-admin calls it. The identity site is a
 * designated site with a role of its own, so the tests prove the role list
 * comes from the identity site and not from the site showing the screen.
 */
final class SettingsPageTest extends WP_UnitTestCase {

	private const NONCE_ACTION    = 'pv_wpms_sso_settings';
	private const STORED_ENTITY   = 'https://idp.example.org/saml/metadata/stored';
	private const POSTED_ENTITY   = 'https://idp.example.org/saml/metadata/posted';
	private const IDENTITY_ROLE   = 'Onboarding Manager';
	private const UNREGISTERED    = 'retired_role';
	private const ROLE_PLACEHOLDER = '<option value="" selected disabled>';

	private int $superAdminUserId;
	private int $identityBlogId;
	private string $originalRequestMethod;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once ABSPATH . 'wp-admin/includes/template.php';
	}

	public function setUp(): void {
		parent::setUp();

		$this->originalRequestMethod = (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' );

		$this->superAdminUserId = self::factory()->user->create( [ 'user_login' => 'settings_super_admin' ] );
		grant_super_admin( $this->superAdminUserId );
		wp_set_current_user( $this->superAdminUserId );

		$this->identityBlogId = self::factory()->blog->create( [ 'path' => '/settings-identity/' ] );
		switch_to_blog( $this->identityBlogId );
		add_role( self::IDENTITY_ROLE, 'Onboarding manager' );
		restore_current_blog();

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
				'default_role'   => SamlSettings::DEFAULT_ROLE,
			]
		);
	}

	public function tearDown(): void {
		$_POST                     = [];
		$_REQUEST                  = [];
		$_SERVER['REQUEST_METHOD'] = $this->originalRequestMethod;

		revoke_super_admin( $this->superAdminUserId );
		wp_delete_site( $this->identityBlogId );

		parent::tearDown();
	}

	public function testRoleChoiceListsTheRolesRegisteredOnTheIdentitySite(): void {
		$html = $this->renderSettingsPage();

		self::assertStringContainsString( 'id="pv-ms-sso-saml-role"', $html );
		self::assertStringContainsString( '<option value="administrator"', $html );
		self::assertStringContainsString( '<option value="' . self::IDENTITY_ROLE . '"', $html );
		self::assertMatchesRegularExpression( '/<option value="subscriber"\s+selected/', $html );
		self::assertStringNotContainsString( self::ROLE_PLACEHOLDER, $html );
		self::assertStringNotContainsString( 'is no longer registered on the identity site', $html );
	}

	public function testSavingAnUnregisteredRoleSavesNothingAndShowsAnError(): void {
		$html = $this->postSamlForm( self::UNREGISTERED );

		self::assertStringContainsString( 'notice-error', $html );
		self::assertStringContainsString( 'is not registered on the identity site. SAML settings were not saved.', $html );

		$stored = SamlSettings::forNetwork( get_current_network_id() );
		self::assertSame( self::STORED_ENTITY, $stored['idp_entity_id'] );
		self::assertFalse( $stored['auto_provision'] );
		self::assertSame( SamlSettings::DEFAULT_ROLE, $stored['default_role'] );
	}

	/**
	 * @dataProvider registeredRoleProvider
	 */
	public function testSavingARegisteredRoleStoresIt( string $role ): void {
		$html = $this->postSamlForm( $role );

		self::assertStringContainsString( 'SAML settings saved.', $html );

		$stored = SamlSettings::forNetwork( get_current_network_id() );
		self::assertSame( self::POSTED_ENTITY, $stored['idp_entity_id'] );
		self::assertTrue( $stored['auto_provision'] );
		self::assertSame( $role, $stored['default_role'] );
	}

	/** @return array<string, array{string}> */
	public static function registeredRoleProvider(): array {
		return [
			'administrator'                    => [ 'administrator' ],
			'role another plugin registered'   => [ self::IDENTITY_ROLE ],
		];
	}

	public function testWarnsWhenProvisioningIsOnAndTheStoredRoleIsNoLongerRegistered(): void {
		SamlSettings::save(
			get_current_network_id(),
			[ 'auto_provision' => true, 'default_role' => self::UNREGISTERED ]
		);

		$html = $this->renderSettingsPage();

		self::assertStringContainsString( 'notice-warning', $html );
		self::assertStringContainsString( 'is no longer registered on the identity site', $html );
		self::assertStringContainsString( self::UNREGISTERED, $html );
		// No registered role is preselected, so saving cannot pick one by accident.
		self::assertStringContainsString( self::ROLE_PLACEHOLDER, $html );
		self::assertDoesNotMatchRegularExpression( '/<option value="[^"]+"\s+selected/', $this->roleSelectHtml( $html ) );
	}

	public function testDoesNotWarnAboutAnUnregisteredRoleWhileProvisioningIsOff(): void {
		SamlSettings::save(
			get_current_network_id(),
			[ 'auto_provision' => false, 'default_role' => self::UNREGISTERED ]
		);

		$html = $this->renderSettingsPage();

		self::assertStringNotContainsString( 'is no longer registered on the identity site', $html );
		self::assertStringContainsString( self::ROLE_PLACEHOLDER, $html );
	}

	private function postSamlForm( string $role ): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'action'              => 'save_saml_settings',
			'saml_idp_entity_id'  => self::POSTED_ENTITY,
			'saml_auto_provision' => '1',
			'saml_default_role'   => $role,
		];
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

	private function roleSelectHtml( string $html ): string {
		$matched = preg_match( '/<select name="saml_default_role".*?<\/select>/s', $html, $matches );

		self::assertSame( 1, $matched );

		return $matches[0];
	}
}
