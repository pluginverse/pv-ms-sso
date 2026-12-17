<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Integration;

use PV\MsSso\KeyStore;
use PV\MsSso\LocalSessionBridge;
use PV\MsSso\Settings;
use PV\MsSso\Tests\Support\JourneyFixture;
use PV\MsSso\TicketSigner;
use WP_Error;

/** @group SSO-001 */
final class LocalSessionBridgeTest extends JourneyFixture {

	public function setUp(): void {
		parent::setUp();
		add_user_to_blog( $this->sites['Northcoast'], $this->users['Alex'], 'editor' );
		add_user_to_blog( $this->sites['Southmountain'], $this->users['Alex'], 'editor' );
	}

	/** @return array{state: string, cookie_value: string, challenge: string, source_blog_id: int, expires_at: int, redirect_to: string}|WP_Error */
	private function beginFor( int $sourceBlogId, int $userId, string $returnTo, ?int $now = null ): array|WP_Error {
		$initToken = LocalSessionBridge::issueInitToken( $sourceBlogId, $this->sites['Hub'], $userId, $returnTo, $now );
		$this->enter( 'Hub' );

		return LocalSessionBridge::beginFromInitToken( $initToken, $now );
	}

	/** @return array{state: string, cookie_value: string, challenge: string, source_blog_id: int, expires_at: int, redirect_to: string} */
	private function beginFlow(): array {
		$transaction = $this->beginFor(
			$this->sites['Northcoast'],
			$this->users['Alex'],
			get_site_url( $this->sites['Northcoast'] ) . '/wp-admin/edit.php'
		);
		self::assertIsArray( $transaction );

		return $transaction;
	}

	/** @param array{state: string, cookie_value: string, challenge: string, source_blog_id: int, expires_at: int, redirect_to: string} $transaction */
	private function proveFlow( array $transaction ): string {
		$this->enter( 'Northcoast', $this->users['Alex'] );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->users['Alex'], time() + 3600, 'logged_in' );
		$proved                      = LocalSessionBridge::prove( $this->sites['Hub'], $transaction['challenge'] );
		self::assertIsArray( $proved );
		self::assertSame( $transaction['state'], $proved['state'] );

		return $proved['proof'];
	}

	public function testCompletedLocalLoginEstablishesMatchingIdentityAndReturnsToOriginalPathWithoutTransients(): void {
		$transientsWritten = [];
		$transientWatcher  = static function ( string $transient ) use ( &$transientsWritten ): void {
			$transientsWritten[] = $transient;
		};
		add_action( 'setted_transient', $transientWatcher );
		try {
			$transaction = $this->beginFlow();
			$proof       = $this->proveFlow( $transaction );
			$this->enter( 'Hub' );
			$result = LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $proof );
		} finally {
			remove_action( 'setted_transient', $transientWatcher );
		}

		self::assertSame( [], $transientsWritten );
		self::assertIsArray( $result );
		self::assertSame( $this->users['Alex'], $result['user_id'] );
		self::assertSame( $this->sites['Northcoast'], $result['source_blog_id'] );
		self::assertSame( get_site_url( $this->sites['Northcoast'] ) . '/wp-admin/edit.php', $result['redirect_to'] );
		self::assertFalse( is_user_member_of_blog( $this->users['Alex'], $this->sites['Hub'] ) );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $proof ) );
	}

	public function testUnsignedTamperedExpiredOrCrossKeyInitTokensAreRejected(): void {
		$this->enter( 'Hub' );
		$now          = time();
		$returnTo     = get_site_url( $this->sites['Northcoast'] ) . '/wp-admin/';
		$validInit    = LocalSessionBridge::issueInitToken( $this->sites['Northcoast'], $this->sites['Hub'], $this->users['Alex'], $returnTo, $now );
		$expiredInit  = LocalSessionBridge::issueInitToken( $this->sites['Northcoast'], $this->sites['Hub'], $this->users['Alex'], $returnTo, $now - 61 );
		$futureInit   = LocalSessionBridge::issueInitToken( $this->sites['Northcoast'], $this->sites['Hub'], $this->users['Alex'], $returnTo, $now + 120 );
		$wrongHubInit = LocalSessionBridge::issueInitToken( $this->sites['Northcoast'], $this->sites['Northcoast'], $this->users['Alex'], $returnTo, $now );
		$rawKeyInit   = TicketSigner::signPayload(
			[
				'src' => $this->sites['Northcoast'],
				'hub' => $this->sites['Hub'],
				'uid' => $this->users['Alex'],
				'ret' => $returnTo,
				'iat' => $now,
				'exp' => $now + 60,
			],
			KeyStore::getForBlog( $this->sites['Hub'] )
		);

		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::beginFromInitToken( '', $now ) );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::beginFromInitToken( 'not-a-token', $now ) );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::beginFromInitToken( $validInit . 'x', $now ) );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::beginFromInitToken( $expiredInit, $now ) );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::beginFromInitToken( $futureInit, $now ) );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::beginFromInitToken( $wrongHubInit, $now ) );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::beginFromInitToken( $rawKeyInit, $now ) );
	}

	/** @group SSO-005 */
	public function testCurrentUserWithoutValidLoginCookieCannotProveSession(): void {
		$transaction = $this->beginFlow();
		$this->enter( 'Northcoast', $this->users['Alex'] );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::prove( $this->sites['Hub'], $transaction['challenge'] ) );
	}

	public function testCookieFromAnotherAccountCannotSatisfyExpectedUser(): void {
		$transaction = $this->beginFlow();
		$this->enter( 'Northcoast', $this->users['Morgan'] );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->users['Morgan'], time() + 3600, 'logged_in' );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::prove( $this->sites['Hub'], $transaction['challenge'] ) );
	}

	public function testCookieMismatchOrTamperingDoesNotConsumeLegitimateTransaction(): void {
		$transaction = $this->beginFlow();
		$proof       = $this->proveFlow( $transaction );
		$this->enter( 'Hub' );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $transaction['state'], 'wrong-cookie', $proof ) );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'] . 'x', $proof ) );
		self::assertIsArray( LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $proof ) );
	}

	/** @group SSO-006 */
	public function testDifferentHubIdentityIsNotReplaced(): void {
		$transaction = $this->beginFlow();
		$proof       = $this->proveFlow( $transaction );
		$this->enter( 'Hub', $this->users['Morgan'] );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $proof ) );
		self::assertSame( $this->users['Morgan'], get_current_user_id() );
	}

	public function testMatchingHubIdentityCanContinue(): void {
		$transaction = $this->beginFlow();
		$proof       = $this->proveFlow( $transaction );
		$this->enter( 'Hub', $this->users['Alex'] );
		self::assertIsArray( LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $proof ) );
	}

	public function testRemovedSourceTrustInvalidatesPreviouslyIssuedProof(): void {
		$transaction = $this->beginFlow();
		$proof       = $this->proveFlow( $transaction );
		$this->enter( 'Hub' );
		Settings::save( get_current_network_id(), [ 'enabled' => false ] );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $proof ) );
	}

	public function testProofCannotBeUsedForAnotherTransaction(): void {
		$first  = $this->beginFlow();
		$second = $this->beginFlow();
		$proof  = $this->proveFlow( $first );
		$this->enter( 'Hub' );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $second['state'], $second['cookie_value'], $proof ) );
	}

	public function testOrdinaryTicketSigningKeyCannotAuthenticateLocalProofOrChallenge(): void {
		$transaction   = $this->beginFlow();
		$proof         = $this->proveFlow( $transaction );
		$derivedKey    = hash_hmac( 'sha256', 'pv-wpms-sso/local-session/v1', KeyStore::getForBlog( $this->sites['Hub'] ) );
		$claims        = TicketSigner::verify( $proof, $derivedKey, time() );
		$ordinaryToken = TicketSigner::issue( $claims, KeyStore::getForBlog( $this->sites['Hub'] ) );
		$this->enter( 'Hub' );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $ordinaryToken ) );

		$rawChallenge = TicketSigner::signPayload(
			[
				's'   => $transaction['state'],
				'src' => $this->sites['Northcoast'],
				'hub' => $this->sites['Hub'],
				'uid' => $this->users['Alex'],
				'ret' => get_site_url( $this->sites['Northcoast'] ) . '/wp-admin/edit.php',
				'e'   => $transaction['expires_at'],
			],
			KeyStore::getForBlog( $this->sites['Hub'] )
		);
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $transaction['state'], $rawChallenge, $proof ) );

		$this->enter( 'Northcoast', $this->users['Alex'] );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->users['Alex'], time() + 3600, 'logged_in' );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::prove( $this->sites['Hub'], $rawChallenge ) );
	}

	public function testExpiredTransactionCannotBeProvedOrCompleted(): void {
		$transaction = $this->beginFlow();
		$proof       = $this->proveFlow( $transaction );

		$this->enter( 'Northcoast', $this->users['Alex'] );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->users['Alex'], time() + 3600, 'logged_in' );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::prove( $this->sites['Hub'], $transaction['challenge'], $transaction['expires_at'] + 1 ) );

		$this->enter( 'Hub' );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $proof, $transaction['expires_at'] + 1 ) );
	}

	public function testForeignReturnUrlIsRejected(): void {
		self::assertInstanceOf( WP_Error::class, $this->beginFor( $this->sites['Northcoast'], $this->users['Alex'], 'https://attacker.test/' ) );
	}

	public function testRootRelativeSubdirectoryReturnPathIsNotDuplicated(): void {
		update_blog_details( $this->sites['Northcoast'], [ 'path' => '/northcoast/' ] );
		update_blog_option( $this->sites['Northcoast'], 'siteurl', 'https://northcoast.test:9443/northcoast' );
		$transaction = $this->beginFor( $this->sites['Northcoast'], $this->users['Alex'], '/northcoast/wp-admin/edit.php' );
		self::assertIsArray( $transaction );
		$proof = $this->proveFlow( $transaction );
		$this->enter( 'Hub' );
		$result = LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $proof );
		self::assertIsArray( $result );
		self::assertSame( get_site_url( $this->sites['Northcoast'] ) . '/wp-admin/edit.php', $result['redirect_to'] );
	}

	public function testAtomicClaimRejectsReplayWithTheSameSignedCookie(): void {
		$transaction = $this->beginFlow();
		$proof       = $this->proveFlow( $transaction );
		$this->enter( 'Hub' );
		self::assertIsArray( LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $proof ) );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $proof ) );
	}

	/** @dataProvider invalidProofClaims */
	public function testInvalidProofClaimsCannotEstablishHubSession( string $claimName, int|string $value ): void {
		$transaction          = $this->beginFlow();
		$proof                = $this->proveFlow( $transaction );
		$key                  = hash_hmac( 'sha256', 'pv-wpms-sso/local-session/v1', KeyStore::getForBlog( $this->sites['Hub'] ) );
		$claims               = TicketSigner::verify( $proof, $key, time() )->toClaims();
		$claims[ $claimName ] = $value;
		$forged               = TicketSigner::issue( \PV\MsSso\Ticket::fromClaims( $claims ), $key );
		$this->enter( 'Hub' );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $forged ) );
	}

	public static function invalidProofClaims(): array {
		return [
			'wrong source'   => [ 'iss', 999999 ],
			'wrong audience' => [ 'aud', 999999 ],
			'wrong user'     => [ 'sub', 999999 ],
			'changed login'  => [ 'login', 'renamed-user' ],
			'wrong state'    => [ 'state', 'another-state' ],
			'expired proof'  => [ 'exp', 1 ],
			'future proof'   => [ 'iat', PHP_INT_MAX ],
		];
	}

	/** @return array{user_id: int, source_blog_id: int, redirect_to: string} */
	private function completeHandOffFromLoginRedirect( string $person, string $redirectTo ): array {
		$userId = $this->users[ $person ];
		$this->enter( 'Northcoast', $userId );
		$url = LocalSessionBridge::filterLoginRedirect( $redirectTo, $redirectTo, get_userdata( $userId ) );
		self::assertIsString( $url );
		self::assertStringStartsWith( get_site_url( $this->sites['Hub'] ) . '/wp-login.php?', $url );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $arguments );
		self::assertSame( 'bridge_start', $arguments['pv_wpms_sso'] ?? null );
		self::assertArrayHasKey( 'init', $arguments );
		self::assertArrayNotHasKey( 'user_id', $arguments );
		self::assertArrayNotHasKey( 'return_to', $arguments );

		$this->enter( 'Hub' );
		$transaction = LocalSessionBridge::beginFromInitToken( (string) $arguments['init'] );
		self::assertIsArray( $transaction );

		$this->enter( 'Northcoast', $userId );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $userId, time() + 3600, 'logged_in' );
		$proved                      = LocalSessionBridge::prove( $this->sites['Hub'], $transaction['challenge'] );
		self::assertIsArray( $proved );

		$this->enter( 'Hub' );
		$completed = LocalSessionBridge::complete( $proved['state'], $transaction['cookie_value'], $proved['proof'] );
		self::assertIsArray( $completed );

		return $completed;
	}

	public function testLoginRedirectKeepsEveryQueryArgumentOfTheReturnUrl(): void {
		add_user_to_blog( $this->sites['Northcoast'], $this->users['Alex'], 'editor' );
		add_user_to_blog( $this->sites['Southmountain'], $this->users['Alex'], 'editor' );
		$this->enter( 'Northcoast' );
		$returnTo  = admin_url( 'edit.php?post_type=page&paged=2&user_id=999999&pv_wpms_sso=start' );
		$completed = $this->completeHandOffFromLoginRedirect( 'Alex', $returnTo );
		self::assertSame( $returnTo, $completed['redirect_to'] );
		self::assertSame( $this->users['Alex'], $completed['user_id'] );
	}

	public function testDefaultLandingKeepsCoreRuleForMembersWhoCannotEdit(): void {
		foreach ( [ 'Northcoast', 'Southmountain' ] as $site ) {
			add_user_to_blog( $this->sites[ $site ], $this->users['Casey'], 'subscriber' );
			add_user_to_blog( $this->sites[ $site ], $this->users['Alex'], 'editor' );
		}
		$this->enter( 'Northcoast' );
		$northcoastAdmin   = admin_url();
		$northcoastProfile = admin_url( 'profile.php' );
		self::assertSame( $northcoastProfile, $this->completeHandOffFromLoginRedirect( 'Casey', $northcoastAdmin )['redirect_to'] );
		self::assertSame( $northcoastAdmin, $this->completeHandOffFromLoginRedirect( 'Alex', $northcoastAdmin )['redirect_to'] );
	}

	public function testAccountWithoutAnySiteKeepsCoreLandingOnAnotherHost(): void {
		$this->enter( 'Northcoast', $this->users['Riley'] );
		self::assertSame( admin_url(), LocalSessionBridge::filterLoginRedirect( admin_url(), '', get_userdata( $this->users['Riley'] ) ) );
	}

	public function testUnexpectedLoginRedirectValuesPassThrough(): void {
		$this->enter( 'Northcoast', $this->users['Alex'] );
		self::assertNull( LocalSessionBridge::filterLoginRedirect( null, null, get_userdata( $this->users['Alex'] ) ) );
		self::assertSame( admin_url(), LocalSessionBridge::filterLoginRedirect( admin_url(), '', new WP_Error( 'failed' ) ) );
	}

	private function redirectAfterLogin( string $person ): string {
		$this->enter( 'Northcoast', $this->users[ $person ] );

		return (string) LocalSessionBridge::filterLoginRedirect( admin_url(), '', get_userdata( $this->users[ $person ] ) );
	}

	/** @group SSO-009 */
	public function testSiteLocalMemberIsNotSentToTheIdentitySite(): void {
		add_user_to_blog( $this->sites['Northcoast'], $this->users['Casey'], 'editor' );
		$this->enter( 'Northcoast' );
		self::assertSame( admin_url(), $this->redirectAfterLogin( 'Casey' ) );
	}

	/** @group SSO-009 */
	public function testMemberOfSeveralSitesIsHandedOffUnlessScopeIsSuperAdminsOnly(): void {
		add_user_to_blog( $this->sites['Northcoast'], $this->users['Riley'], 'editor' );
		add_user_to_blog( $this->sites['Ridgeview'], $this->users['Riley'], 'editor' );
		self::assertStringContainsString( 'bridge_start', $this->redirectAfterLogin( 'Riley' ) );
		Settings::save( get_current_network_id(), [ 'scope' => Settings::SCOPE_SUPER_ADMINS ] );
		self::assertStringNotContainsString( 'bridge_start', $this->redirectAfterLogin( 'Riley' ) );
	}

	/** @group SSO-009 */
	public function testSuperAdminIsHandedOffWithoutAnyMembership(): void {
		Settings::save( get_current_network_id(), [ 'scope' => Settings::SCOPE_SUPER_ADMINS ] );
		grant_super_admin( $this->users['Morgan'] );
		self::assertStringContainsString( 'bridge_start', $this->redirectAfterLogin( 'Morgan' ) );
	}

	/** @group SSO-009 */
	public function testSuperAdminOfAnotherNetworkUsingTheSameHubIsHandedOff(): void {
		add_user_to_blog( $this->sites['Northcoast'], $this->users['Morgan'], 'editor' );
		$mountainNetworkId = (int) get_site( $this->sites['Ridgeview'] )->site_id;
		update_network_option( $mountainNetworkId, 'site_admins', [ get_userdata( $this->users['Morgan'] )->user_login ] );
		self::assertStringContainsString( 'bridge_start', $this->redirectAfterLogin( 'Morgan' ) );
		Settings::save( $mountainNetworkId, [ 'enabled' => false ] );
		self::assertStringNotContainsString( 'bridge_start', $this->redirectAfterLogin( 'Morgan' ) );
	}

	/** @group SSO-009 */
	public function testALeftoverNetworkSwitchDoesNotChangeWhoIsHandedOff(): void {
		add_user_to_blog( $this->sites['Northcoast'], $this->users['Riley'], 'editor' );
		add_user_to_blog( $this->sites['Ridgeview'], $this->users['Riley'], 'editor' );
		$mountainNetworkId = (int) get_site( $this->sites['Ridgeview'] )->site_id;
		Settings::save( $mountainNetworkId, [ 'scope' => Settings::SCOPE_SUPER_ADMINS ] );

		$this->enter( 'Northcoast', $this->users['Riley'] );
		$this->leaveNetworkSwitchedToThatOf( 'Ridgeview' );

		self::assertStringContainsString( 'bridge_start', (string) LocalSessionBridge::filterLoginRedirect( admin_url(), '', get_userdata( $this->users['Riley'] ) ) );
	}

	/** @group SSO-009 */
	public function testPlatformFilterDecidesHandOff(): void {
		add_user_to_blog( $this->sites['Northcoast'], $this->users['Casey'], 'editor' );
		add_filter( LocalSessionBridge::HAND_OFF_FILTER, '__return_true' );
		self::assertStringContainsString( 'bridge_start', $this->redirectAfterLogin( 'Casey' ) );
		remove_filter( LocalSessionBridge::HAND_OFF_FILTER, '__return_true' );
		add_user_to_blog( $this->sites['Southmountain'], $this->users['Casey'], 'editor' );
		add_filter( LocalSessionBridge::HAND_OFF_FILTER, '__return_false' );
		self::assertStringNotContainsString( 'bridge_start', $this->redirectAfterLogin( 'Casey' ) );
	}

	public function testArchivedSourceCannotEstablishHubSession(): void {
		$transaction = $this->beginFlow();
		$proof       = $this->proveFlow( $transaction );
		update_blog_details( $this->sites['Northcoast'], [ 'archived' => 1 ] );
		$this->enter( 'Hub' );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $proof ) );
	}

	/** @group SSO-009 */
	public function testSiteLocalMemberCannotBeginHubHandOffDirectly(): void {
		add_user_to_blog( $this->sites['Northcoast'], $this->users['Casey'], 'editor' );
		self::assertInstanceOf(
			WP_Error::class,
			$this->beginFor( $this->sites['Northcoast'], $this->users['Casey'], get_site_url( $this->sites['Northcoast'] ) . '/wp-admin/' )
		);
	}

	/** @group SSO-009 */
	public function testLosingMultiSiteEligibilityBeforeCompletionRefusesHubHandOff(): void {
		$transaction = $this->beginFlow();
		$proof       = $this->proveFlow( $transaction );
		remove_user_from_blog( $this->users['Alex'], $this->sites['Southmountain'] );
		$this->enter( 'Hub' );
		self::assertInstanceOf( WP_Error::class, LocalSessionBridge::complete( $transaction['state'], $transaction['cookie_value'], $proof ) );
	}

	/** @group SSO-009 */
	public function testPlatformFilterControlsDirectHubBegin(): void {
		add_user_to_blog( $this->sites['Northcoast'], $this->users['Casey'], 'editor' );
		add_filter( LocalSessionBridge::HAND_OFF_FILTER, '__return_true' );
		$allowed = $this->beginFor( $this->sites['Northcoast'], $this->users['Casey'], get_site_url( $this->sites['Northcoast'] ) . '/wp-admin/' );
		remove_filter( LocalSessionBridge::HAND_OFF_FILTER, '__return_true' );
		self::assertIsArray( $allowed );

		add_filter( LocalSessionBridge::HAND_OFF_FILTER, '__return_false' );
		$denied = $this->beginFor( $this->sites['Northcoast'], $this->users['Alex'], get_site_url( $this->sites['Northcoast'] ) . '/wp-admin/' );
		remove_filter( LocalSessionBridge::HAND_OFF_FILTER, '__return_false' );
		self::assertInstanceOf( WP_Error::class, $denied );
	}
}
