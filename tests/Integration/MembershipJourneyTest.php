<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Integration;

use PV\MsSso\AuthorizeEndpoint;
use PV\MsSso\ClientFlow;
use PV\MsSso\SamlFlow;
use PV\MsSso\SamlSettings;
use PV\MsSso\Settings;
use PV\MsSso\Tests\Support\JourneyFixture;
use PV\MsSso\TrustPolicy;
use WP_REST_Request;
use WP_Error;

final class MembershipJourneyTest extends JourneyFixture {

	/**
	 * @group SSO-002
	 * @group SSO-003
	 * @group SSO-004
	 * @group SSO-007
	 * @dataProvider membershipExamples
	 */
	public function testOnlyExistingDestinationMembersCanCompleteSso( string $person, array $memberships, string $destination, bool $permitted ): void {
		foreach ( $memberships as $site ) {
			add_user_to_blog( $this->sites[ $site ], $this->users[ $person ], 'editor' );
		}
		$this->enter( 'Hub', $this->users[ $person ] );
		$request = new WP_REST_Request( 'GET', '/pv-wpms-sso/v1/authorize' );
		$request->set_param( 'client_blog_id', $this->sites[ $destination ] );
		$request->set_param( 'state', 'membership-state' );
		$location = AuthorizeEndpoint::handleRequest( $request )->get_headers()['Location'];
		parse_str( (string) parse_url( $location, PHP_URL_QUERY ), $arguments );
		if ( ! $permitted ) {
			self::assertSame( 'access_denied', $arguments['error'] );
			self::assertArrayNotHasKey( 'ticket', $arguments );
			return;
		}
		$this->enter( $destination );
		$ticket = ClientFlow::verifyAndConsumeTicket( $arguments['ticket'], 'membership-state' );
		self::assertNotInstanceOf( WP_Error::class, $ticket );
		self::assertSame( $this->users[ $person ], $ticket->userId );
	}

	public static function membershipExamples(): array {
		return [
			'site local stays local' => [ 'Casey', [ 'Northcoast' ], 'Southmountain', false ],
			'network local member' => [ 'Alex', [ 'Northcoast', 'Southmountain' ], 'Southmountain', true ],
			'network local unassigned site' => [ 'Alex', [ 'Northcoast', 'Southmountain' ], 'CoastExtra', false ],
			'network local cannot cross networks' => [ 'Alex', [ 'Northcoast', 'Southmountain' ], 'Ridgeview', false ],
			'cross network member' => [ 'Riley', [ 'Northcoast', 'Ridgeview' ], 'Ridgeview', true ],
		];
	}

	/**
	 * Super admins are listed per network, so the destination's list decides (decision 0022).
	 *
	 * @group SSO-013
	 * @group SSO-014
	 * @dataProvider scopesAdmittingSuperAdmins
	 */
	public function testDestinationNetworkDecidesWhoIsSuperAdmin( string $scope ): void {
		$coastNetworkId    = (int) get_site( $this->sites['Hub'] )->site_id;
		$mountainNetworkId = (int) get_site( $this->sites['Ridgeview'] )->site_id;
		update_network_option( $coastNetworkId, 'site_admins', [ $this->login( 'Alex' ) ] );
		update_network_option( $mountainNetworkId, 'site_admins', [ $this->login( 'Morgan' ) ] );
		foreach ( [ $coastNetworkId, $mountainNetworkId ] as $networkId ) {
			Settings::save( $networkId, [ 'scope' => $scope ] );
		}

		foreach ( [ 'Morgan' => 'Ridgeview', 'Alex' => 'Northcoast' ] as $superAdmin => $ownSite ) {
			$arguments = $this->authorizeFromHub( $superAdmin, $ownSite );
			self::assertArrayHasKey( 'ticket', $arguments, "$superAdmin must reach $ownSite." );
			$this->enter( $ownSite );
			$ticket = ClientFlow::verifyAndConsumeTicket( $arguments['ticket'], 'super-admin-state' );
			self::assertNotInstanceOf( WP_Error::class, $ticket );
			self::assertSame( $this->users[ $superAdmin ], $ticket->userId );
		}

		foreach ( [ 'Morgan' => 'Northcoast', 'Alex' => 'Ridgeview' ] as $superAdmin => $otherNetworksSite ) {
			$arguments = $this->authorizeFromHub( $superAdmin, $otherNetworksSite );
			self::assertArrayNotHasKey( 'ticket', $arguments, "$superAdmin must not get a ticket for $otherNetworksSite." );
			self::assertSame( 'access_denied', $arguments['error'] );
		}
	}

	/**
	 * @group SSO-013
	 * @group SSO-014
	 * @dataProvider scopesAdmittingSuperAdmins
	 */
	public function testALeftoverNetworkSwitchDoesNotChangeWhoGetsIn( string $scope ): void {
		$coastNetworkId    = (int) get_site( $this->sites['Hub'] )->site_id;
		$mountainNetworkId = (int) get_site( $this->sites['Ridgeview'] )->site_id;
		update_network_option( $coastNetworkId, 'site_admins', [ $this->login( 'Alex' ) ] );
		update_network_option( $mountainNetworkId, 'site_admins', [ $this->login( 'Morgan' ), $this->login( 'Alex' ) ] );
		Settings::save( $mountainNetworkId, [ 'scope' => $scope ] );
		Settings::save( $coastNetworkId, [ 'scope' => $scope ] );
		$ownSuperAdmin    = $this->authorizeFromHub( 'Morgan', 'Ridgeview' )['ticket'];
		$formerSuperAdmin = $this->authorizeFromHub( 'Alex', 'Ridgeview' )['ticket'];
		update_network_option( $mountainNetworkId, 'site_admins', [ $this->login( 'Morgan' ) ] );

		$this->enter( 'Ridgeview' );
		$this->leaveNetworkSwitchedToThatOf( 'Hub' );

		$ticket = ClientFlow::verifyAndConsumeTicket( $ownSuperAdmin, 'super-admin-state' );
		self::assertNotInstanceOf( WP_Error::class, $ticket, 'A super admin of the site\'s own network must get in.' );
		$refused = ClientFlow::verifyAndConsumeTicket( $formerSuperAdmin, 'super-admin-state' );
		self::assertInstanceOf( WP_Error::class, $refused, 'A super admin of the other network must not get in.' );
		self::assertSame( ClientFlow::ERROR_NOT_ALLOWED, $refused->get_error_code() );
	}

	public function testALeftoverNetworkSwitchDoesNotChangeTheSettingsOfASite(): void {
		$coastNetworkId    = (int) get_site( $this->sites['Hub'] )->site_id;
		$mountainNetworkId = (int) get_site( $this->sites['Ridgeview'] )->site_id;
		Settings::save( $coastNetworkId, [ 'enabled' => false, 'idp_blog_id' => $this->sites['Northcoast'], 'auto_sign_in' => false, 'scope' => Settings::SCOPE_NETWORK_USERS ] );

		$this->enter( 'Ridgeview' );
		$this->leaveNetworkSwitchedToThatOf( 'Hub' );

		self::assertSame( $mountainNetworkId, Settings::networkIdOfThisSite() );
		self::assertTrue( Settings::isEnabled() );
		self::assertTrue( Settings::autoSignIn() );
		self::assertSame( Settings::SCOPE_SITE_MEMBERS, Settings::scope() );
		self::assertSame( $this->sites['Hub'], ClientFlow::idpBlogIdForThisSite() );
		self::assertTrue( ClientFlow::ssoAvailableForThisSite() );
		self::assertSame( $coastNetworkId, get_current_network_id(), 'The other code\'s switch must stay in place.' );
	}

	public static function scopesAdmittingSuperAdmins(): array {
		return [
			'super admins only'             => [ Settings::SCOPE_SUPER_ADMINS ],
			'site members and super admins' => [ Settings::SCOPE_SITE_MEMBERS ],
		];
	}

	public function testSuperAdminListFollowsWordPressForEveryNetwork(): void {
		$mountainNetworkId = (int) get_site( $this->sites['Ridgeview'] )->site_id;
		update_network_option( $mountainNetworkId, 'site_admins', [ $this->login( 'Morgan' ) ] );
		self::assertTrue( TrustPolicy::isSuperAdminOfNetwork( $this->users['Morgan'], $mountainNetworkId ) );
		self::assertFalse( TrustPolicy::isSuperAdminOfNetwork( $this->users['Morgan'], get_current_network_id() ) );
		self::assertFalse( TrustPolicy::isSuperAdminOfNetwork( 0, $mountainNetworkId ) );

		$originalOverride = $GLOBALS['super_admins'] ?? null;
		try {
			$GLOBALS['super_admins'] = [ $this->login( 'Alex' ) ];
			self::assertTrue( TrustPolicy::isSuperAdminOfNetwork( $this->users['Alex'], $mountainNetworkId ) );
			self::assertFalse( TrustPolicy::isSuperAdminOfNetwork( $this->users['Morgan'], $mountainNetworkId ) );
		} finally {
			$GLOBALS['super_admins'] = $originalOverride;
		}
	}

	public function testNobodyIsASuperAdminOfANetworkThatDoesNotExist(): void {
		// Core falls back to the current network for 0, and to the login "admin" for an unknown network.
		update_network_option( get_current_network_id(), 'site_admins', [ $this->login( 'Alex' ) ] );
		$admin = get_user_by( 'login', 'admin' );
		self::assertNotFalse( $admin );

		self::assertFalse( TrustPolicy::isSuperAdminOfNetwork( $this->users['Alex'], 0 ) );
		self::assertFalse( TrustPolicy::isSuperAdminOfNetwork( $admin->ID, 999999 ) );
	}

	public function testReservedLoginNamesCoverNetworksWithoutAList(): void {
		$mountainNetworkId = (int) get_site( $this->sites['Ridgeview'] )->site_id;
		update_network_option( get_current_network_id(), 'site_admins', [ $this->login( 'Alex' ) ] );
		update_network_option( $mountainNetworkId, 'site_admins', [ $this->login( 'Morgan' ) ] );
		self::assertTrue( TrustPolicy::isSuperAdminLogin( strtoupper( $this->login( 'Morgan' ) ) ) );
		self::assertFalse( TrustPolicy::isSuperAdminLogin( 'admin' ) );

		delete_network_option( $mountainNetworkId, 'site_admins' );
		self::assertTrue( TrustPolicy::isSuperAdminLogin( 'admin' ) );
		self::assertFalse( TrustPolicy::isSuperAdminLogin( $this->login( 'Riley' ) ) );
	}

	/** @group SSO-015 */
	public function testAnAccountMarkedAsSpamGetsNoTicketAndCannotRedeemOne(): void {
		add_user_to_blog( $this->sites['Southmountain'], $this->users['Alex'], 'editor' );
		$earlierTicket = $this->authorizeFromHub( 'Alex', 'Southmountain' )['ticket'];

		wp_update_user( [ 'ID' => $this->users['Alex'], 'spam' => '1' ] );
		add_filter( TrustPolicy::USER_MAY_SSO_FILTER, '__return_true' );
		try {
			$arguments = $this->authorizeFromHub( 'Alex', 'Southmountain' );
			self::assertSame( 'access_denied', $arguments['error'] );
			self::assertArrayNotHasKey( 'ticket', $arguments );

			$this->enter( 'Southmountain' );
			$redeemed = ClientFlow::verifyAndConsumeTicket( $earlierTicket, 'super-admin-state' );
			self::assertInstanceOf( WP_Error::class, $redeemed );
			self::assertSame( ClientFlow::ERROR_NOT_ALLOWED, $redeemed->get_error_code() );
		} finally {
			remove_filter( TrustPolicy::USER_MAY_SSO_FILTER, '__return_true' );
		}
	}

	public function testSamlButtonShowsOnlyWhenTheIdentitySiteCanRunSaml(): void {
		$coastNetworkId    = (int) get_site( $this->sites['Hub'] )->site_id;
		$mountainNetworkId = (int) get_site( $this->sites['Ridgeview'] )->site_id;
		SamlSettings::save( $coastNetworkId, [ 'enabled' => true, 'idp_entity_id' => 'https://idp.example.test/metadata', 'idp_sso_url' => 'https://idp.example.test/sso', 'idp_x509cert' => 'CERT==' ] );

		$this->enter( 'Ridgeview' );
		self::assertTrue( SamlFlow::samlButtonAvailableForThisSite() );

		// A site of the other network that is not that network's own identity site.
		Settings::save( $mountainNetworkId, [ 'idp_blog_id' => $this->sites['Northcoast'] ] );
		self::assertFalse( SamlFlow::samlButtonAvailableForThisSite() );

		Settings::save( $mountainNetworkId, [ 'idp_blog_id' => $this->sites['Hub'] ] );
		Settings::save( $coastNetworkId, [ 'enabled' => false ] );
		self::assertFalse( SamlFlow::samlButtonAvailableForThisSite() );
	}

	private function login( string $person ): string {
		return get_userdata( $this->users[ $person ] )->user_login;
	}

	/** @return array<string, string> query arguments of the redirect back to the destination */
	private function authorizeFromHub( string $person, string $destination ): array {
		$this->enter( 'Hub', $this->users[ $person ] );
		$request = new WP_REST_Request( 'GET', '/pv-wpms-sso/v1/authorize' );
		$request->set_param( 'client_blog_id', $this->sites[ $destination ] );
		$request->set_param( 'state', 'super-admin-state' );
		parse_str( (string) parse_url( AuthorizeEndpoint::handleRequest( $request )->get_headers()['Location'], PHP_URL_QUERY ), $arguments );

		return $arguments;
	}

	/** @group SSO-008 */
	public function testRoleRemovedAfterMintIsRejectedAtRedemption(): void {
		add_user_to_blog( $this->sites['Ridgeview'], $this->users['Riley'], 'editor' );
		$this->enter( 'Hub', $this->users['Riley'] );
		$request = new WP_REST_Request( 'GET', '/pv-wpms-sso/v1/authorize' );
		$request->set_param( 'client_blog_id', $this->sites['Ridgeview'] );
		$request->set_param( 'state', 'revoked-state' );
		$location = AuthorizeEndpoint::handleRequest( $request )->get_headers()['Location'];
		parse_str( (string) parse_url( $location, PHP_URL_QUERY ), $arguments );
		remove_user_from_blog( $this->users['Riley'], $this->sites['Ridgeview'] );
		$this->enter( 'Ridgeview' );
		$result = ClientFlow::verifyAndConsumeTicket( $arguments['ticket'], 'revoked-state' );
		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( ClientFlow::ERROR_NOT_ALLOWED, $result->get_error_code() );
	}
}
