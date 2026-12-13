<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Integration;

use PV\MsSso\AuthorizeEndpoint;
use PV\MsSso\ClientFlow;
use PV\MsSso\LoginScreen;
use PV\MsSso\SessionCheck;
use PV\MsSso\Settings;
use PV\MsSso\Tests\Support\JourneyFixture;
use PV\MsSso\Ticket;
use WP_REST_Request;

/** @group SSO-010 */
final class SessionCheckFlowTest extends JourneyFixture {

	public function tearDown(): void {
		unset(
			$_GET[ SessionCheck::RESULT_PARAM ],
			$_GET['redirect_to'],
			$_GET['loggedout'],
			$_GET['reauth'],
			$_GET['action'],
			$_GET[ LoginScreen::ERROR_PARAM ]
		);
		remove_filter( 'site_url', [ LoginScreen::class, 'filterLoginPostUrl' ], 20 );
		remove_filter( SessionCheck::ENABLED_FILTER, '__return_false' );
		wp_dequeue_style( LoginScreen::STYLE_HANDLE );
		wp_deregister_style( LoginScreen::STYLE_HANDLE );
		wp_dequeue_script( LoginScreen::PROBE_SCRIPT_HANDLE );
		wp_deregister_script( LoginScreen::PROBE_SCRIPT_HANDLE );
		parent::tearDown();
	}

	/** @return array<string, string> query arguments of the redirect back to the client */
	private function silentAuthorize( string $person, string $destination ): array {
		$this->enter( 'Hub', '' === $person ? 0 : $this->users[ $person ] );
		$request = new WP_REST_Request( 'GET', '/pv-wpms-sso/v1/authorize' );
		$request->set_param( 'client_blog_id', $this->sites[ $destination ] );
		$request->set_param( 'state', 'check-state' );
		$request->set_param( 'prompt', 'none' );
		$location = AuthorizeEndpoint::handleRequest( $request )->get_headers()['Location'];
		self::assertStringStartsWith( get_site_url( $this->sites[ $destination ] ) . '/wp-login.php?', $location );
		parse_str( (string) parse_url( $location, PHP_URL_QUERY ), $arguments );
		return $arguments;
	}

	/** @group SSO-012 */
	public function testSilentAuthorizeNeverAsksAnAnonymousVisitorToSignIn(): void {
		$arguments = $this->silentAuthorize( '', 'Southmountain' );
		self::assertSame( 'no_session', $arguments['error'] );
		self::assertSame( 'callback', $arguments['pv_wpms_sso'] );
		self::assertArrayNotHasKey( 'ticket', $arguments );
	}

	/** @group SSO-011 */
	public function testSilentAuthorizeDoesNotExplainARefusal(): void {
		add_user_to_blog( $this->sites['Northcoast'], $this->users['Casey'], 'editor' );
		$arguments = $this->silentAuthorize( 'Casey', 'Southmountain' );
		self::assertSame( 'no_session', $arguments['error'] );
		self::assertArrayNotHasKey( 'ticket', $arguments );
	}

	public function testSilentAuthorizeIssuesARedeemableTicketForASessionInScope(): void {
		add_user_to_blog( $this->sites['Southmountain'], $this->users['Alex'], 'editor' );
		$arguments = $this->silentAuthorize( 'Alex', 'Southmountain' );
		self::assertArrayNotHasKey( 'error', $arguments );
		$this->enter( 'Southmountain' );
		$ticket = ClientFlow::verifyAndConsumeTicket( $arguments['ticket'], 'check-state' );
		self::assertInstanceOf( Ticket::class, $ticket );
		self::assertSame( $this->users['Alex'], $ticket->userId );
	}

	public function testCheckUrlAsksTheDesignatedIdentitySiteWithoutPrompt(): void {
		$this->enter( 'Ridgeview' );
		$url = ClientFlow::authorizeUrl( 'check-state', true );
		self::assertStringStartsWith( get_site_url( $this->sites['Hub'] ), $url );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $arguments );
		self::assertSame( 'none', $arguments['prompt'] );
		self::assertSame( (string) $this->sites['Ridgeview'], $arguments['client_blog_id'] );
		self::assertStringNotContainsString( 'prompt', ClientFlow::authorizeUrl( 'check-state' ) );
	}

	public function testCheckRunsOnClientSitesOnlyAndCanBeTurnedOff(): void {
		$this->enter( 'Hub' );
		self::assertFalse( SessionCheck::enabledForThisSite() );
		$this->enter( 'Southmountain' );
		self::assertTrue( SessionCheck::enabledForThisSite() );
		add_filter( SessionCheck::ENABLED_FILTER, '__return_false' );
		self::assertFalse( SessionCheck::enabledForThisSite() );
		remove_filter( SessionCheck::ENABLED_FILTER, '__return_false' );
		Settings::save( get_current_network_id(), [ 'enabled' => false ] );
		self::assertFalse( SessionCheck::enabledForThisSite() );
	}

	public function testAutomaticSignInIsANetworkSettingThatDefaultsOn(): void {
		$this->enter( 'Southmountain' );
		self::assertTrue( Settings::autoSignIn() );
		Settings::save( get_current_network_id(), [ 'auto_sign_in' => false ] );
		self::assertFalse( Settings::autoSignIn() );
		self::assertTrue( Settings::autoSignIn( (int) get_site( $this->sites['Ridgeview'] )->site_id ) );
	}

	public function testReturnUrlCarriesResultDestinationAndLogoutNotice(): void {
		$this->enter( 'Southmountain' );
		$destination = admin_url( 'edit.php?post_type=page&paged=2' );
		$url = SessionCheck::loginUrl( [ 'redirect_to' => $destination, 'auto_sign_in' => true, 'after_logout' => true ], SessionCheck::RESULT_NONE );
		self::assertStringStartsWith( wp_login_url(), $url );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $arguments );
		self::assertSame( [ 'pv_wpms_sso_checked' => 'none', 'redirect_to' => $destination, 'loggedout' => 'true' ], $arguments );
		self::assertFalse( SessionCheck::requestIsPlainLoginForm( 'GET', $arguments ) );
	}

	private function renderedLoginScreen( string $checkResult ): string {
		$this->enter( 'Southmountain' );
		if ( '' !== $checkResult ) {
			$_GET[ SessionCheck::RESULT_PARAM ] = $checkResult;
		}
		ob_start();
		LoginScreen::render();
		return (string) ob_get_clean();
	}

	/** @group SSO-011 */
	public function testLoginScreenHasNoNetworkButtonWithoutAVouchedSession(): void {
		self::assertStringNotContainsString( 'pv-ms-sso-button', $this->renderedLoginScreen( SessionCheck::RESULT_NONE ) );
		self::assertStringNotContainsString( 'pv-ms-sso-button', $this->renderedLoginScreen( str_repeat( 'a', 32 ) ) );
	}

	public function testLoginScreenOffersOneClickForAVouchedSession(): void {
		$this->enter( 'Southmountain' );
		$token = SessionCheck::storeHint( new Ticket(
			issuerBlogId: $this->sites['Hub'], audienceBlogId: $this->sites['Southmountain'], userId: $this->users['Alex'],
			userLogin: 'alex', userEmail: 'alex@example.test', displayName: 'Alex <b>Rivera</b>',
			avatarUrl: 'https://avatars.example.test/alex.png', state: 'check-state', ticketId: 'jti', issuedAt: time(), expiresAt: time() + 60,
		) );
		$html = $this->renderedLoginScreen( $token );
		self::assertStringContainsString( 'id="pv-ms-sso" class="pv-ms-sso"', $html );
		self::assertStringContainsString( 'id="pv-ms-sso-button"', $html );
		self::assertStringContainsString( 'Continue as Alex &lt;b&gt;Rivera&lt;/b&gt;', $html );
		self::assertStringContainsString( 'src="https://avatars.example.test/alex.png"', $html );
		self::assertStringContainsString( 'pv_wpms_sso=start', $html );
		self::assertStringNotContainsString( 'data-probe-url', $html );
	}

	public function testDisablingTheCheckRestoresTheAlwaysVisibleButton(): void {
		add_filter( SessionCheck::ENABLED_FILTER, '__return_false' );
		$html = $this->renderedLoginScreen( '' );
		self::assertStringContainsString( 'id="pv-ms-sso-button"', $html );
		self::assertStringContainsString( 'data-probe-url', $html );
		self::assertStringContainsString( 'client_blog_id=' . $this->sites['Southmountain'], $html );
		self::assertStringNotContainsString( '<style', $html );
		self::assertStringNotContainsString( '<script', $html );
	}

	public function testLoginAssetsEnqueueOnlyWhenButtonsAndProbeActuallyRender(): void {
		$this->enter( 'Southmountain' );

		// No vouched session and no SAML: enqueue neither style nor script.
		$_GET[ SessionCheck::RESULT_PARAM ] = SessionCheck::RESULT_NONE;
		LoginScreen::enqueueAssets();
		self::assertFalse( wp_style_is( LoginScreen::STYLE_HANDLE, 'enqueued' ) );
		self::assertFalse( wp_script_is( LoginScreen::PROBE_SCRIPT_HANDLE, 'enqueued' ) );

		// Vouched session hint: enqueue style only (button is already personalized, no probe needed).
		$token = SessionCheck::storeHint( new Ticket(
			issuerBlogId: $this->sites['Hub'], audienceBlogId: $this->sites['Southmountain'], userId: $this->users['Alex'],
			userLogin: 'alex', userEmail: 'alex@example.test', displayName: 'Alex Rivera',
			avatarUrl: '', state: 'check-state', ticketId: 'jti-assets', issuedAt: time(), expiresAt: time() + 60,
		) );
		$_GET[ SessionCheck::RESULT_PARAM ] = $token;
		LoginScreen::enqueueAssets();
		self::assertTrue( wp_style_is( LoginScreen::STYLE_HANDLE, 'enqueued' ) );
		self::assertFalse( wp_script_is( LoginScreen::PROBE_SCRIPT_HANDLE, 'enqueued' ) );

		$hintHtml = $this->renderedLoginScreen( $token );
		self::assertStringNotContainsString( '<style', $hintHtml );
		self::assertStringNotContainsString( '<script', $hintHtml );

		// Session check disabled: enqueue both style and probe script.
		wp_dequeue_style( LoginScreen::STYLE_HANDLE );
		unset( $_GET[ SessionCheck::RESULT_PARAM ] );
		add_filter( SessionCheck::ENABLED_FILTER, '__return_false' );
		LoginScreen::enqueueAssets();
		self::assertTrue( wp_style_is( LoginScreen::STYLE_HANDLE, 'enqueued' ) );
		self::assertTrue( wp_script_is( LoginScreen::PROBE_SCRIPT_HANDLE, 'enqueued' ) );

		// Non-default wp-login action (e.g. lostpassword): enqueue neither.
		wp_dequeue_style( LoginScreen::STYLE_HANDLE );
		wp_dequeue_script( LoginScreen::PROBE_SCRIPT_HANDLE );
		$_GET['action'] = 'lostpassword';
		LoginScreen::enqueueAssets();
		self::assertFalse( wp_style_is( LoginScreen::STYLE_HANDLE, 'enqueued' ) );
		self::assertFalse( wp_script_is( LoginScreen::PROBE_SCRIPT_HANDLE, 'enqueued' ) );
	}

	public function testLoginPostUrlPreservesSsoStateAndRedirectToAcrossOtherPluginQueryStrings(): void {
		$this->enter( 'Southmountain' );
		$destination = admin_url( 'edit.php?post_type=page&paged=2' );
		$_GET[ SessionCheck::RESULT_PARAM ] = SessionCheck::RESULT_NONE;
		$_GET['redirect_to']                = wp_slash( $destination );
		$_GET['loggedout']                  = 'true';
		$_GET['reauth']                     = '1';
		$_GET[ LoginScreen::ERROR_PARAM ]   = 'access_denied';

		$beforeFilter = static function ( string $url, string $path, ?string $scheme ): string {
			if ( 'login_post' === $scheme ) {
				return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . 'pbhs_key';
			}
			return $url;
		};
		$afterFilter = static function ( string $url, string $path, ?string $scheme ): string {
			if ( 'login_post' === $scheme ) {
				return add_query_arg( 'after_param', '1', $url );
			}
			return $url;
		};
		add_filter( 'site_url', $beforeFilter, 10, 3 );
		add_filter( 'site_url', $afterFilter, 30, 3 );

		try {
			do_action( 'login_form_login' );
			$actionUrl = site_url( 'wp-login.php', 'login_post' );

			parse_str( (string) parse_url( $actionUrl, PHP_URL_QUERY ), $arguments );
			self::assertArrayHasKey( 'pbhs_key', $arguments );
			self::assertSame( SessionCheck::RESULT_NONE, $arguments[ SessionCheck::RESULT_PARAM ] ?? null );
			self::assertSame( $destination, $arguments['redirect_to'] ?? null );
			self::assertSame( '1', $arguments['after_param'] ?? null );
			self::assertArrayNotHasKey( 'loggedout', $arguments );
			self::assertArrayNotHasKey( 'reauth', $arguments );
			self::assertArrayNotHasKey( LoginScreen::ERROR_PARAM, $arguments );
		} finally {
			remove_filter( 'site_url', $beforeFilter, 10 );
			remove_filter( 'site_url', $afterFilter, 30 );
		}
	}

	public function testLoginPostUrlHandlesEmptyTrailingQuestionMarkAndDoesNotOverwriteExistingRedirectTo(): void {
		$this->enter( 'Southmountain' );
		$_GET[ SessionCheck::RESULT_PARAM ] = SessionCheck::RESULT_NONE;
		$_GET['redirect_to']                = admin_url();

		$emptyKeyFilter = static fn ( string $url, string $path, ?string $scheme ): string => 'login_post' === $scheme ? $url . '?' : $url;
		add_filter( 'site_url', $emptyKeyFilter, 10, 3 );

		try {
			do_action( 'login_form_login' );
			$actionUrl = site_url( 'wp-login.php', 'login_post' );
			self::assertStringNotContainsString( '?&', $actionUrl );
			parse_str( (string) parse_url( $actionUrl, PHP_URL_QUERY ), $arguments );
			self::assertSame( SessionCheck::RESULT_NONE, $arguments[ SessionCheck::RESULT_PARAM ] ?? null );
			self::assertSame( admin_url(), $arguments['redirect_to'] ?? null );
		} finally {
			remove_filter( 'site_url', $emptyKeyFilter, 10 );
		}

		$customRedirect = get_site_url( $this->sites['Southmountain'], '/custom/' );
		$otherRedirectFilter = static fn ( string $url, string $path, ?string $scheme ): string => 'login_post' === $scheme
			? add_query_arg( 'redirect_to', rawurlencode( $customRedirect ), $url )
			: $url;
		add_filter( 'site_url', $otherRedirectFilter, 10, 3 );

		try {
			$actionUrl = site_url( 'wp-login.php', 'login_post' );
			parse_str( (string) parse_url( $actionUrl, PHP_URL_QUERY ), $arguments );
			self::assertSame( $customRedirect, $arguments['redirect_to'] ?? null );
			self::assertSame( SessionCheck::RESULT_NONE, $arguments[ SessionCheck::RESULT_PARAM ] ?? null );
		} finally {
			remove_filter( 'site_url', $otherRedirectFilter, 10 );
		}
	}

	public function testLoginPostUrlLeavesOtherSchemesPathsBlogsUntrustedTargetsAndDisabledNetworksUntouched(): void {
		$this->enter( 'Southmountain' );
		$_GET[ SessionCheck::RESULT_PARAM ] = SessionCheck::RESULT_NONE;
		$_GET['redirect_to']                = 'https://evil.example.test/phish';

		do_action( 'login_form_login' );

		// Untrusted redirect_to is omitted while valid checked state remains.
		$actionUrl = site_url( 'wp-login.php', 'login_post' );
		parse_str( (string) parse_url( $actionUrl, PHP_URL_QUERY ), $arguments );
		self::assertSame( SessionCheck::RESULT_NONE, $arguments[ SessionCheck::RESULT_PARAM ] ?? null );
		self::assertArrayNotHasKey( 'redirect_to', $arguments );

		// Other schemes, paths, and blogs are never modified.
		self::assertStringNotContainsString( SessionCheck::RESULT_PARAM, site_url( 'wp-login.php', 'login' ) );
		self::assertStringNotContainsString( SessionCheck::RESULT_PARAM, site_url( 'wp-login.php?action=register', 'login_post' ) );
		self::assertStringNotContainsString( SessionCheck::RESULT_PARAM, site_url( 'wp-login.php?action=confirm_admin_email', 'login_post' ) );
		self::assertStringNotContainsString( SessionCheck::RESULT_PARAM, site_url( 'wp-login.php?action=postpass', 'login_post' ) );
		self::assertStringNotContainsString( SessionCheck::RESULT_PARAM, get_site_url( $this->sites['Hub'], 'wp-login.php', 'login_post' ) );

		// Disabled network does not register the site_url filter.
		remove_filter( 'site_url', [ LoginScreen::class, 'filterLoginPostUrl' ], 20 );
		Settings::save( get_current_network_id(), [ 'enabled' => false ] );
		$_GET['redirect_to'] = admin_url();
		do_action( 'login_form_login' );
		self::assertFalse( has_filter( 'site_url', [ LoginScreen::class, 'filterLoginPostUrl' ] ) );
		self::assertStringNotContainsString( SessionCheck::RESULT_PARAM, site_url( 'wp-login.php', 'login_post' ) );
	}

	public function testFailedPostRoundTripKeepsHintButtonAndDestination(): void {
		$this->enter( 'Southmountain' );
		$destination = admin_url( 'edit.php' );
		$token       = SessionCheck::storeHint( new Ticket(
			issuerBlogId: $this->sites['Hub'], audienceBlogId: $this->sites['Southmountain'], userId: $this->users['Alex'],
			userLogin: 'alex', userEmail: 'alex@example.test', displayName: 'Alex Rivera',
			avatarUrl: '', state: 'check-state', ticketId: 'jti-post', issuedAt: time(), expiresAt: time() + 60,
		) );

		$_GET[ SessionCheck::RESULT_PARAM ] = $token;
		$_GET['redirect_to']                = $destination;
		do_action( 'login_form_login' );

		$postActionUrl = site_url( 'wp-login.php', 'login_post' );
		parse_str( (string) parse_url( $postActionUrl, PHP_URL_QUERY ), $postQuery );

		// Simulate the browser POSTing to the form action and wp-login.php re-rendering on error.
		$_GET[ SessionCheck::RESULT_PARAM ] = $postQuery[ SessionCheck::RESULT_PARAM ] ?? '';
		$_GET['redirect_to']                = $postQuery['redirect_to'] ?? '';

		ob_start();
		LoginScreen::render();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Continue as Alex Rivera', $html );
		self::assertStringContainsString( 'redirect_to=' . $destination, $html );
		self::assertSame( $postActionUrl, site_url( 'wp-login.php', 'login_post' ) );
	}

	public function testIdentitySiteLoginPostPreservesAuthorizeRedirectTo(): void {
		$this->enter( 'Hub' );
		$authorizeUrl        = rest_url( 'pv-wpms-sso/v1/authorize' ) . '?client_blog_id=' . $this->sites['Southmountain'] . '&state=abc123';
		$_GET['redirect_to'] = $authorizeUrl;

		do_action( 'login_form_login' );
		$actionUrl = site_url( 'wp-login.php', 'login_post' );

		parse_str( (string) parse_url( $actionUrl, PHP_URL_QUERY ), $arguments );
		self::assertSame( $authorizeUrl, $arguments['redirect_to'] ?? null );
		self::assertArrayNotHasKey( SessionCheck::RESULT_PARAM, $arguments );
	}
}
