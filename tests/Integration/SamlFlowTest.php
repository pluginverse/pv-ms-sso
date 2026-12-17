<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Integration;

use PV\MsSso\KeyStore;
use PV\MsSso\LoginScreen;
use PV\MsSso\SamlFlow;
use PV\MsSso\SamlMetadata;
use PV\MsSso\SamlProvider;
use PV\MsSso\SamlSettings;
use PV\MsSso\SessionCheck;
use PV\MsSso\Settings;
use PV\MsSso\TicketSigner;
use PV\MsSso\TrustPolicy;
use PV\MsSso\Tests\Support\SignedSamlResponse;
use PV\MsSso\UserMapping;
use OneLogin\Saml2\Utils as SamlUtils;
use WP_REST_Response;
use WP_UnitTestCase;

use function base64_decode;
use function base64_encode;
use function get_current_network_id;
use function get_main_site_id;
use function gzinflate;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function openssl_x509_export;
use function parse_url;
use function preg_match;
use function preg_replace;
use function restore_current_blog;
use function switch_to_blog;
use function time;
use const OPENSSL_KEYTYPE_RSA;

/**
 * SAML flow against the multisite test install. A throwaway RSA keypair acts
 * as the IdP; responses are signed with OneLogin\Saml2\Utils::addSign, so the
 * full XML-DSig validation path runs for real.
 */
final class SamlFlowTest extends WP_UnitTestCase {

	private const IDP_ENTITY_ID = 'https://app.onelogin.com/saml/metadata/123456';
	private const IDP_SSO_URL   = 'https://example.onelogin.com/trust/saml2/http-redirect/sso/123456';
	private const CLIENT_STATE  = 'saml-client-state-1';

	private static string $trustedPrivateKeyPem;
	private static string $trustedCertificatePem;
	private static string $trustedCertificateBody;
	private static string $untrustedPrivateKeyPem;
	private static string $untrustedCertificatePem;

	private int $superAdminUserId;
	private int $clientBlogId;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		[ self::$trustedPrivateKeyPem, self::$trustedCertificatePem, self::$trustedCertificateBody ]   = self::generateKeyPair();
		[ self::$untrustedPrivateKeyPem, self::$untrustedCertificatePem ]                                = self::generateKeyPair();
	}

	public function setUp(): void {
		parent::setUp();

		$this->superAdminUserId = self::factory()->user->create( [ 'user_login' => 'saml_super_admin' ] );
		grant_super_admin( $this->superAdminUserId );
		$this->clientBlogId = self::factory()->blog->create( [ 'path' => '/saml-client/' ] );

		Settings::save(
			get_current_network_id(),
			[ 'enabled' => true, 'idp_blog_id' => 0, 'scope' => Settings::SCOPE_NETWORK_USERS ]
		);
		SamlSettings::save(
			get_current_network_id(),
			[
				'enabled'        => true,
				'idp_entity_id'  => self::IDP_ENTITY_ID,
				'idp_sso_url'    => self::IDP_SSO_URL,
				'idp_x509cert'   => self::$trustedCertificateBody,
				'auto_provision' => true,
			]
		);
	}

	public function tearDown(): void {
		revoke_super_admin( $this->superAdminUserId );
		wp_delete_site( $this->clientBlogId );

		parent::tearDown();
	}

	private function becomeIdpSite(): void {
		switch_to_blog( get_main_site_id( get_current_network_id() ) );
	}

	public function testLoginScreenRendersBothSsoButtonsInDarkMode(): void {
		$darkMode = fn ( bool $enabled, int $blogId ): bool => $this->clientBlogId === $blogId;
		add_filter( 'pv_ms_sso/dark_mode', $darkMode, 10, 2 );
		add_filter( SessionCheck::ENABLED_FILTER, '__return_false' );
		switch_to_blog( $this->clientBlogId );
		ob_start();
		try {
			LoginScreen::render();
		} finally {
			$html = (string) ob_get_clean();
			restore_current_blog();
			remove_filter( SessionCheck::ENABLED_FILTER, '__return_false' );
			remove_filter( 'pv_ms_sso/dark_mode', $darkMode );
		}

		self::assertStringContainsString( 'id="pv-ms-sso" class="pv-ms-sso pv-ms-sso-dark"', $html );
		self::assertStringContainsString( 'id="pv-ms-sso-button"', $html );
		self::assertStringContainsString( 'id="pv-ms-sso-saml-button"', $html );
	}

	public function testMetadataIsServedOnTheIdentitySite(): void {
		$this->becomeIdpSite();

		$result = SamlMetadata::handleRequest();

		self::assertInstanceOf( WP_REST_Response::class, $result );
		self::assertSame( 200, $result->get_status() );

		$metadataXml = (string) $result->get_data();
		self::assertStringContainsString( 'EntityDescriptor', $metadataXml );
		self::assertStringContainsString( SamlProvider::acsUrl(), $metadataXml );
		self::assertStringContainsString( 'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress', $metadataXml );

		restore_current_blog();
	}

	public function testStartBuildsASignedAuthnRequestRedirectWithoutWritingTransients(): void {
		$this->becomeIdpSite();

		$transientsWritten = [];
		$transientWatcher  = static function ( string $transient ) use ( &$transientsWritten ): void {
			$transientsWritten[] = $transient;
		};
		add_action( 'setted_transient', $transientWatcher );
		try {
			$started = SamlProvider::startRequest( $this->clientBlogId, self::CLIENT_STATE );
		} finally {
			remove_action( 'setted_transient', $transientWatcher );
		}

		self::assertSame( [], $transientsWritten );
		self::assertStringContainsString( 'example.onelogin.com', $started['redirect_url'] );
		self::assertStringContainsString( 'SAMLRequest=', $started['redirect_url'] );
		self::assertStringContainsString( 'RelayState=', $started['redirect_url'] );
		self::assertStringContainsString( 'client_blog_id=' . $this->clientBlogId, rawurldecode( $started['redirect_url'] ) );
		self::assertNotSame( '', $started['cookie_value'] );
		self::assertGreaterThan( time(), $started['expires_at'] );

		$requestId = $this->storedRequestIdFromStartUrl( $started['redirect_url'] );
		self::assertNotSame( '', $requestId );

		restore_current_blog();
	}

	public function testStartRedirectPermitsOnlyConfiguredIdpHost(): void {
		$this->becomeIdpSite();

		$started     = SamlProvider::startRequest( $this->clientBlogId, self::CLIENT_STATE );
		$redirectUrl = $started['redirect_url'];
		self::assertSame( 'blocked', wp_validate_redirect( $redirectUrl, 'blocked' ) );
		self::assertTrue( \PV\MsSso\RedirectGuard::allowUrlHostRedirect( $redirectUrl, self::IDP_SSO_URL ) );
		self::assertSame( $redirectUrl, wp_validate_redirect( $redirectUrl, 'blocked' ) );
		self::assertFalse( \PV\MsSso\RedirectGuard::allowUrlHostRedirect( 'https://attacker.test/sso', self::IDP_SSO_URL ) );
		self::assertSame( 'blocked', wp_validate_redirect( 'https://attacker.test/sso', 'blocked' ) );

		restore_current_blog();
	}

	/** @group SAML-001 */
	public function testAcsRoundTripIssuesTicketToTheClientSite(): void {
		$this->becomeIdpSite();

		[ $requestId, $cookieValue ] = $this->startRequestForClient();
		$samlResponse                = $this->buildSignedResponse( $requestId, 'brand.new.user@example.org' );

		$result = SamlProvider::processSamlResponse( $samlResponse, $cookieValue );

		self::assertGreaterThan( 0, $result['user_id'] );
		$provisionedUser = get_userdata( $result['user_id'] );
		self::assertNotFalse( $provisionedUser );
		self::assertSame( 'brand.new.user@example.org', $provisionedUser->user_email );

		self::assertStringContainsString( 'pv_wpms_sso=callback', $result['redirect_url'] );
		self::assertStringContainsString( 'state=' . self::CLIENT_STATE, $result['redirect_url'] );

		// The ticket must verify and be audience-bound to the client blog.
		parse_str( (string) parse_url( $result['redirect_url'], PHP_URL_QUERY ), $callbackArguments );
		$ticket = TicketSigner::verify(
			(string) $callbackArguments['ticket'],
			KeyStore::getForBlog( get_main_site_id( get_current_network_id() ) ),
			time()
		);
		self::assertSame( $this->clientBlogId, $ticket->audienceBlogId );
		self::assertSame( $result['user_id'], $ticket->userId );
		self::assertSame( self::CLIENT_STATE, $ticket->state );

		restore_current_blog();
	}

	public function testAcsRejectsReplayedResponse(): void {
		$this->becomeIdpSite();

		[ $requestId, $cookieValue ] = $this->startRequestForClient();
		$samlResponse                = $this->buildSignedResponse( $requestId, 'replay.user@example.org' );

		$first  = SamlProvider::processSamlResponse( $samlResponse, $cookieValue );
		$second = SamlProvider::processSamlResponse( $samlResponse, $cookieValue );

		self::assertGreaterThan( 0, $first['user_id'] );
		self::assertSame( 0, $second['user_id'] );
		self::assertStringContainsString( SamlProvider::ERROR_INVALID_RESPONSE, $second['redirect_url'] );

		restore_current_blog();
	}

	/** @group SAML-001 */
	public function testAcsCallbackPermitsOnlyItsRegisteredMappedSite(): void {
		update_blog_details( $this->clientBlogId, [ 'domain' => 'mapped-client.test' ] );
		update_blog_option( $this->clientBlogId, 'siteurl', 'https://mapped-client.test' );
		$this->becomeIdpSite();
		[ $requestId, $cookieValue ] = $this->startRequestForClient();
		$result                      = SamlProvider::processSamlResponse( $this->buildSignedResponse( $requestId, 'mapped.member@example.org' ), $cookieValue );
		self::assertSame( $this->clientBlogId, $result['client_blog_id'] );
		self::assertSame( 'blocked', wp_validate_redirect( $result['redirect_url'], 'blocked' ) );
		self::assertTrue( \PV\MsSso\RedirectGuard::allowSiteRedirect( $result['redirect_url'], $result['client_blog_id'] ) );
		self::assertSame( $result['redirect_url'], wp_validate_redirect( $result['redirect_url'], 'blocked' ) );
		self::assertFalse( \PV\MsSso\RedirectGuard::allowSiteRedirect( 'https://attacker.test/', $result['client_blog_id'] ) );
		self::assertSame( 'blocked', wp_validate_redirect( 'https://attacker.test/', 'blocked' ) );
		restore_current_blog();
	}

	public function testAcsRejectsResponseToUnknownRequest(): void {
		$this->becomeIdpSite();

		[ , $cookieValue ] = $this->startRequestForClient();
		$samlResponse      = $this->buildSignedResponse( '_never_issued_request', 'unknown.request@example.org' );
		$result            = SamlProvider::processSamlResponse( $samlResponse, $cookieValue );

		self::assertSame( 0, $result['user_id'] );
		self::assertStringContainsString( SamlProvider::ERROR_INVALID_RESPONSE, $result['redirect_url'] );

		restore_current_blog();
	}

	public function testAcsRejectsMissingTamperedExpiredAndCrossBrowserCookiesWithoutBurningRequest(): void {
		$this->becomeIdpSite();

		[ $victimRequestId, $victimCookie, $victimExpiresAt ] = $this->startRequestForClient();
		[ $attackerRequestId, $attackerCookie ]               = $this->startRequestForClient();

		$victimResponse   = $this->buildSignedResponse( $victimRequestId, 'victim.user@example.org' );
		$attackerResponse = $this->buildSignedResponse( $attackerRequestId, 'attacker.user@example.org' );

		// Missing cookie (login CSRF from a victim browser with no pending SAML start).
		$missingCookie = SamlProvider::processSamlResponse( $attackerResponse, '' );
		self::assertSame( 0, $missingCookie['user_id'] );
		self::assertStringContainsString( SamlProvider::ERROR_INVALID_RESPONSE, $missingCookie['redirect_url'] );

		// Tampered cookie signature.
		$tamperedCookie = SamlProvider::processSamlResponse( $victimResponse, $victimCookie . 'x' );
		self::assertSame( 0, $tamperedCookie['user_id'] );
		self::assertStringContainsString( SamlProvider::ERROR_INVALID_RESPONSE, $tamperedCookie['redirect_url'] );

		// Cookie signed with raw IdP key instead of derived saml-req key.
		$rawKeyCookie = TicketSigner::signPayload(
			[
				'id' => $victimRequestId,
				'b'  => get_current_blog_id(),
				'c'  => $this->clientBlogId,
				's'  => self::CLIENT_STATE,
				'e'  => $victimExpiresAt,
			],
			KeyStore::getForBlog( get_current_blog_id() )
		);
		$wrongKeyResult = SamlProvider::processSamlResponse( $victimResponse, $rawKeyCookie );
		self::assertSame( 0, $wrongKeyResult['user_id'] );

		// Expired cookie.
		$expiredResult = SamlProvider::processSamlResponse( $victimResponse, $victimCookie, $victimExpiresAt + 1 );
		self::assertSame( 0, $expiredResult['user_id'] );
		self::assertStringContainsString( SamlProvider::ERROR_INVALID_RESPONSE, $expiredResult['redirect_url'] );

		// Cross-browser mismatch: attacker's response posted with victim's cookie must fail and not burn either request.
		$mismatchResult = SamlProvider::processSamlResponse( $attackerResponse, $victimCookie );
		self::assertSame( 0, $mismatchResult['user_id'] );
		self::assertStringContainsString( SamlProvider::ERROR_INVALID_RESPONSE, $mismatchResult['redirect_url'] );

		// Victim's genuine response with victim's genuine cookie still succeeds.
		$validVictim = SamlProvider::processSamlResponse( $victimResponse, $victimCookie );
		self::assertGreaterThan( 0, $validVictim['user_id'] );
		self::assertStringContainsString( 'ticket=', $validVictim['redirect_url'] );

		// Attacker's own cookie still works only in the browser that holds it.
		$validAttacker = SamlProvider::processSamlResponse( $attackerResponse, $attackerCookie );
		self::assertGreaterThan( 0, $validAttacker['user_id'] );

		restore_current_blog();
	}

	public function testIdentitySiteSamlStartRequiresMatchingBrowserCookie(): void {
		$this->becomeIdpSite();

		$started   = SamlProvider::startRequest( null, '' );
		$requestId = $this->storedRequestIdFromStartUrl( $started['redirect_url'] );
		$response  = $this->buildSignedResponse( $requestId, 'idp.local@example.org' );

		$withoutCookie = SamlProvider::processSamlResponse( $response, '' );
		self::assertSame( 0, $withoutCookie['user_id'] );
		self::assertStringContainsString( SamlProvider::ERROR_INVALID_RESPONSE, $withoutCookie['redirect_url'] );

		$withCookie = SamlProvider::processSamlResponse( $response, $started['cookie_value'] );
		self::assertGreaterThan( 0, $withCookie['user_id'] );
		self::assertArrayNotHasKey( 'client_blog_id', $withCookie );

		restore_current_blog();
	}

	public function testSamlFlowNoOpsOnIdentitySiteWhenNetworkSsoIsDisabled(): void {
		$this->becomeIdpSite();
		Settings::save( get_current_network_id(), [ 'enabled' => false ] );

		try {
			$_GET['action'] = SamlFlow::START_ACTION;
			SamlFlow::handleRequest();

			$_GET['action'] = SamlProvider::ACS_ACTION;
			SamlFlow::handleRequest();

			self::assertFalse( SamlFlow::samlButtonAvailableForThisSite() );
		} finally {
			unset( $_GET['action'] );
			restore_current_blog();
		}
	}

	public function testAcsRejectsWrongSigningKey(): void {
		$this->becomeIdpSite();

		[ $requestId, $cookieValue ] = $this->startRequestForClient();
		$samlResponse                = $this->buildSignedResponse(
			$requestId,
			'wrong.key@example.org',
			self::$untrustedPrivateKeyPem,
			self::$untrustedCertificatePem
		);

		$result = SamlProvider::processSamlResponse( $samlResponse, $cookieValue );

		self::assertSame( 0, $result['user_id'] );
		self::assertStringContainsString( SamlProvider::ERROR_INVALID_RESPONSE, $result['redirect_url'] );

		// A wrong-key POST must not burn the legitimate pending AuthnRequest.
		$validResponse = $this->buildSignedResponse( $requestId, 'real.user@example.org' );
		$validResult   = SamlProvider::processSamlResponse( $validResponse, $cookieValue );
		self::assertGreaterThan( 0, $validResult['user_id'] );
		self::assertStringContainsString( 'ticket=', $validResult['redirect_url'] );

		restore_current_blog();
	}

	public function testAcsAtomicClaimBlocksReplayWithTheSameCookie(): void {
		$this->becomeIdpSite();

		[ $requestId, $cookieValue ] = $this->startRequestForClient();
		$response                    = $this->buildSignedResponse( $requestId, 'atomic.replay@example.org' );

		$first = SamlProvider::processSamlResponse( $response, $cookieValue );
		self::assertGreaterThan( 0, $first['user_id'] );

		$second = SamlProvider::processSamlResponse( $response, $cookieValue );
		self::assertSame( 0, $second['user_id'] );
		self::assertStringContainsString( SamlProvider::ERROR_INVALID_RESPONSE, $second['redirect_url'] );

		restore_current_blog();
	}

	/** @group SAML-002 */
	public function testAcsScopeDenialEstablishesIdentityUserWhileRefusingClient(): void {
		$memberUserId = self::factory()->user->create(
			[
				'user_login' => 'saml_scoped_out',
				'user_email' => 'scoped.out@example.org',
			]
		);
		Settings::save(
			get_current_network_id(),
			[ 'enabled' => true, 'idp_blog_id' => 0, 'scope' => Settings::SCOPE_SUPER_ADMINS ]
		);

		$firedUserIds = [];
		$listener     = static function ( int $userId ) use ( &$firedUserIds ): void {
			$firedUserIds[] = $userId;
		};
		add_action( 'pv_ms_sso/saml_login', $listener );

		$this->becomeIdpSite();
		[ $requestId, $cookieValue ] = $this->startRequestForClient();
		$samlResponse                = $this->buildSignedResponse( $requestId, 'scoped.out@example.org' );
		$result                      = SamlProvider::processSamlResponse( $samlResponse, $cookieValue );
		restore_current_blog();
		remove_action( 'pv_ms_sso/saml_login', $listener );

		self::assertSame( [ $memberUserId ], $firedUserIds );
		self::assertSame( $memberUserId, $result['user_id'] );
		self::assertSame( $this->clientBlogId, $result['client_blog_id'] ?? null );
		self::assertStringContainsString( 'pv_wpms_sso_error=access_denied', $result['redirect_url'] );
		self::assertStringNotContainsString( 'ticket=', $result['redirect_url'] );
	}

	public function testAcsRejectsForeignAudience(): void {
		$this->becomeIdpSite();

		[ $requestId, $cookieValue ] = $this->startRequestForClient();
		$samlResponse                = $this->buildSignedResponse(
			$requestId,
			'foreign.audience@example.org',
			self::$trustedPrivateKeyPem,
			self::$trustedCertificatePem,
			'https://somebody-else.example.net/sp'
		);

		$result = SamlProvider::processSamlResponse( $samlResponse, $cookieValue );

		self::assertSame( 0, $result['user_id'] );
		self::assertStringContainsString( SamlProvider::ERROR_INVALID_RESPONSE, $result['redirect_url'] );

		restore_current_blog();
	}

	/** @group SAML-003 */
	public function testAcsRefusesUnknownUserWithoutProvisioning(): void {
		$this->becomeIdpSite();
		SamlSettings::save( get_current_network_id(), [ 'auto_provision' => false ] );

		[ $requestId, $cookieValue ] = $this->startRequestForClient();
		$samlResponse                = $this->buildSignedResponse( $requestId, 'not.provisioned@example.org' );
		$result                      = SamlProvider::processSamlResponse( $samlResponse, $cookieValue );

		self::assertSame( 0, $result['user_id'] );
		self::assertStringContainsString( SamlProvider::ERROR_UNKNOWN_USER, $result['redirect_url'] );

		restore_current_blog();
	}

	public function testAcsCreatesASubscriberEvenWhenAnEarlierVersionStoredAnotherRole(): void {
		$storedSettings = get_network_option( get_current_network_id(), SamlSettings::OPTION_NAME );
		self::assertIsArray( $storedSettings );
		update_network_option(
			get_current_network_id(),
			SamlSettings::OPTION_NAME,
			array_merge( $storedSettings, [ 'default_role' => 'administrator' ] )
		);

		self::assertSame( [ 'subscriber' ], $this->rolesAfterSamlSignIn( 'new.person@example.org' ) );
	}

	public function testAcsCreatesASubscriberEvenWhenCodeReturnsAnotherRole(): void {
		$samlFilter = static fn (): array => [
			'enabled'        => true,
			'idp_entity_id'  => self::IDP_ENTITY_ID,
			'idp_sso_url'    => self::IDP_SSO_URL,
			'idp_x509cert'   => self::$trustedCertificateBody,
			'auto_provision' => true,
			'default_role'   => 'administrator',
		];

		$this->setExpectedIncorrectUsage( SamlSettings::SETTINGS_FILTER );
		add_filter( SamlSettings::SETTINGS_FILTER, $samlFilter );
		try {
			self::assertSame( [ 'subscriber' ], $this->rolesAfterSamlSignIn( 'new.person@example.org' ) );
		} finally {
			remove_filter( SamlSettings::SETTINGS_FILTER, $samlFilter );
		}
	}

	/**
	 * WordPress lists super admins by login name, and a listed name may have no
	 * account: WP Multi Network puts "admin" on the list of every new network.
	 */
	public function testANewAccountNeverGetsTheLoginNameOfASuperAdminOfAnyNetwork(): void {
		$otherNetworkId = self::factory()->network->create( [ 'domain' => 'other-network.test', 'path' => '/' ] );
		update_network_option( $otherNetworkId, 'site_admins', [ 'unclaimed.owner', 'unclaimed.owner-1' ] );

		self::assertSame( [ 'subscriber' ], $this->rolesAfterSamlSignIn( 'Unclaimed.Owner@example.org' ) );

		$newUser = get_user_by( 'email', 'Unclaimed.Owner@example.org' );
		self::assertNotFalse( $newUser );
		self::assertSame( 'unclaimed.owner-2', $newUser->user_login );
		self::assertFalse( TrustPolicy::isSuperAdminOfNetwork( $newUser->ID, $otherNetworkId ) );
	}

	public function testANewAccountNeverGetsALoginNameFromTheSuperAdminOverride(): void {
		$originalOverride = $GLOBALS['super_admins'] ?? null;
		try {
			$GLOBALS['super_admins'] = [ 'configured.owner' ];
			$newUser                 = get_userdata( UserMapping::provisionUser( 'configured.owner@example.org', [] ) );
		} finally {
			$GLOBALS['super_admins'] = $originalOverride;
		}

		self::assertNotFalse( $newUser );
		self::assertSame( 'configured.owner-1', $newUser->user_login );
	}

	public function testAnAccountMarkedAsSpamCannotSignIn(): void {
		$this->mapGroupsToRoles();
		$userId = $this->createIdentitySiteUser( 'blocked.person@example.org', 'author' );
		wp_update_user( [ 'ID' => $userId, 'spam' => '1' ] );
		$signIns  = 0;
		$listener = static function () use ( &$signIns ): void {
			$signIns++;
		};

		add_action( 'pv_ms_sso/saml_login', $listener );
		$this->becomeIdpSite();
		try {
			[ $requestId, $cookieValue ] = $this->startRequestForClient();
			$result                      = SamlProvider::processSamlResponse( $this->buildSignedResponse( $requestId, 'blocked.person@example.org' ), $cookieValue );
			$roles                       = array_values( ( new \WP_User( $userId ) )->roles );
		} finally {
			restore_current_blog();
			remove_action( 'pv_ms_sso/saml_login', $listener );
		}

		self::assertSame( 0, $result['user_id'] );
		self::assertStringContainsString( 'pv_wpms_sso_error=access_denied', $result['redirect_url'] );
		self::assertSame( [ 'author' ], $roles );
		self::assertSame( 0, $signIns );
	}

	/** @dataProvider unusableNameIdProvider */
	public function testASignedResponseWithoutAUsableNameIdIsRefusedAndReported( string $nameIdXml, string $expectedReason ): void {
		$reasons  = [];
		$listener = static function ( ?string $reason ) use ( &$reasons ): void {
			$reasons[] = $reason;
		};

		add_action( 'pv_ms_sso/saml_validation_failed', $listener );
		$this->becomeIdpSite();
		try {
			[ $requestId, $cookieValue ] = $this->startRequestForClient();
			$samlResponse                = SignedSamlResponse::build( $requestId, 'nameless@example.org', self::$trustedPrivateKeyPem, self::$trustedCertificatePem, null, [], $nameIdXml );
			$result                      = SamlProvider::processSamlResponse( $samlResponse, $cookieValue );
		} finally {
			restore_current_blog();
			remove_action( 'pv_ms_sso/saml_validation_failed', $listener );
		}

		self::assertSame( 0, $result['user_id'] );
		self::assertStringContainsString( SamlProvider::ERROR_INVALID_RESPONSE, $result['redirect_url'] );
		self::assertSame( [ $expectedReason ], $reasons );
	}

	/** @return array<string, array{string, string}> */
	public static function unusableNameIdProvider(): array {
		return [
			'missing'   => [ '', 'NameID not found in the assertion of the Response' ],
			'empty'     => [ '<saml:NameID/>', 'An empty NameID value found' ],
			'encrypted' => [ '<saml:EncryptedID><xenc:EncryptedData xmlns:xenc="http://www.w3.org/2001/04/xmlenc#"><xenc:CipherData><xenc:CipherValue>AA==</xenc:CipherValue></xenc:CipherData></xenc:EncryptedData></saml:EncryptedID>', 'No private key available, check settings' ],
		];
	}

	public function testAcsLeavesTheRoleOfAnExistingAccountAlone(): void {
		$this->becomeIdpSite();
		self::factory()->user->create( [ 'user_email' => 'existing.editor@example.org', 'role' => 'editor' ] );
		restore_current_blog();

		self::assertSame( [ 'editor' ], $this->rolesAfterSamlSignIn( 'existing.editor@example.org' ) );
	}

	public function testACodeGrantedRoleOnTheLoginActionIsInPlaceAfterSignIn(): void {
		$grantRole = static function ( int $userId ): void {
			$user = get_userdata( $userId );
			self::assertNotFalse( $user );
			$user->set_role( 'administrator' );
		};

		add_action( 'pv_ms_sso/saml_login', $grantRole );
		try {
			self::assertSame( [ 'administrator' ], $this->rolesAfterSamlSignIn( 'new.site.admin@example.org' ) );
		} finally {
			remove_action( 'pv_ms_sso/saml_login', $grantRole );
		}
	}

	public function testAcsCreatesAnAccountWithoutCapabilitiesWhenSubscriberIsNotRegistered(): void {
		$this->becomeIdpSite();
		remove_role( 'subscriber' );
		try {
			self::assertSame( [], $this->rolesAfterSamlSignIn( 'new.person@example.org' ) );

			$provisionedUser = get_user_by( 'email', 'new.person@example.org' );
			self::assertNotFalse( $provisionedUser );
			self::assertFalse( $provisionedUser->has_cap( 'read' ) );
		} finally {
			add_role( 'subscriber', 'Subscriber', [ 'read' => true, 'level_0' => true ] );
			restore_current_blog();
		}
	}

	public function testEmailMappingPrefersNameIdThenAttributes(): void {
		self::assertSame(
			'nameid@example.org',
			UserMapping::emailAddressFromAssertion( 'nameid@example.org', [] )
		);
		self::assertSame(
			'attribute@example.org',
			UserMapping::emailAddressFromAssertion( 'opaque-name-id-value', [ 'mail' => [ 'attribute@example.org' ] ] )
		);
		self::assertSame(
			'',
			UserMapping::emailAddressFromAssertion( 'opaque-name-id-value', [ 'phone' => [ '+15550100' ] ] )
		);
	}

	private function mapGroupsToRoles(): void {
		SamlSettings::save(
			get_current_network_id(),
			[
				'role_attribute' => 'groups',
				'role_map'       => [
					'Technical Support' => [ 'editor', 'author' ],
					'SEO'               => [ 'editor', 'contributor' ],
					'Network Admins'    => [ 'administrator' ],
					'Retired Team'      => [ 'retired_role' ],
				],
			]
		);
	}

	private function createIdentitySiteUser( string $emailAddress, string $role ): int {
		$this->becomeIdpSite();
		$userId = self::factory()->user->create( [ 'user_email' => $emailAddress, 'role' => $role ] );
		restore_current_blog();

		return $userId;
	}

	public function testMappedGroupsGiveANewAccountAllOfTheirRoles(): void {
		$this->mapGroupsToRoles();

		self::assertSame(
			[ 'editor', 'author', 'contributor' ],
			$this->rolesAfterSamlSignIn( 'new.person@example.org', [ [ 'groups', [ 'All Staff', 'SEO', 'Technical Support' ] ] ] )
		);
	}

	/** @group SAML-004 */
	public function testEverySignInReplacesTheRolesOfAnExistingAccount(): void {
		$this->mapGroupsToRoles();
		$this->createIdentitySiteUser( 'moving.person@example.org', 'administrator' );

		self::assertSame( [ 'editor', 'contributor' ], $this->rolesAfterSamlSignIn( 'moving.person@example.org', [ [ 'groups', [ 'SEO' ] ] ] ) );
		self::assertSame( [ 'administrator' ], $this->rolesAfterSamlSignIn( 'moving.person@example.org', [ [ 'groups', [ 'Network Admins' ] ] ] ) );
		self::assertSame( [ 'editor', 'author' ], $this->rolesAfterSamlSignIn( 'moving.person@example.org', [ [ 'groups', [ 'Technical Support' ] ] ] ) );
	}

	/**
	 * @dataProvider unmappedGroupProvider
	 * @param array<int, array{string, array<int, string>}> $extraAttributes
	 */
	public function testAPersonWithoutAMappedGroupBecomesASubscriber( array $extraAttributes ): void {
		$this->mapGroupsToRoles();
		$this->createIdentitySiteUser( 'former.admin@example.org', 'administrator' );

		self::assertSame( [ 'subscriber' ], $this->rolesAfterSamlSignIn( 'former.admin@example.org', $extraAttributes ) );
	}

	/** @return array<string, array{array<int, array{string, array<int, string>}>}> */
	public static function unmappedGroupProvider(): array {
		return [
			'no group attribute'             => [ [] ],
			'empty group attribute'          => [ [ [ 'groups', [] ] ] ],
			'only unmapped groups'           => [ [ [ 'groups', [ 'All Staff' ] ] ] ],
			'mapped group in other capitals' => [ [ [ 'groups', [ 'network admins' ] ] ] ],
			'mapped group in another attribute' => [ [ [ 'department', [ 'Network Admins' ] ] ] ],
			'mapped role is not registered'  => [ [ [ 'groups', [ 'Retired Team' ] ] ] ],
		];
	}

	/**
	 * @dataProvider severalSpellingsProvider
	 * @param array<int, array{string, array<int, string>}> $extraAttributes
	 */
	public function testGroupsCountInEverySpellingOfTheAttribute( array $extraAttributes ): void {
		$this->mapGroupsToRoles();

		self::assertSame( [ 'editor', 'contributor', 'administrator' ], $this->rolesAfterSamlSignIn( 'spelled@example.org', $extraAttributes ) );
	}

	/** @return array<string, array{array<int, array{string, array<int, string>}>}> */
	public static function severalSpellingsProvider(): array {
		return [
			'two other spellings'            => [ [ [ 'Groups', [ 'SEO' ] ], [ 'GROUPS', [ 'Network Admins' ] ] ] ],
			'the exact spelling is empty'    => [ [ [ 'groups', [] ], [ 'Groups', [ 'SEO', 'Network Admins' ] ] ] ],
			'the exact spelling and another' => [ [ [ 'groups', [ 'SEO' ] ], [ 'Groups', [ 'Network Admins' ] ] ] ],
		];
	}

	public function testARegisteredRoleIsGivenWhenAnotherRoleOfTheGroupIsNot(): void {
		SamlSettings::save( get_current_network_id(), [ 'role_map' => [ 'SEO' => [ 'retired_role', 'editor' ] ] ] );

		self::assertSame( [ 'editor' ], $this->rolesAfterSamlSignIn( 'partly.mapped@example.org', [ [ 'groups', [ 'SEO' ] ] ] ) );
	}

	public function testCapabilitiesGrantedToAPersonSurviveARoleChange(): void {
		$this->mapGroupsToRoles();
		$userId = $this->createIdentitySiteUser( 'trusted.person@example.org', 'administrator' );
		$this->becomeIdpSite();
		( new \WP_User( $userId ) )->add_cap( 'manage_dns' );
		restore_current_blog();

		self::assertSame( [ 'subscriber' ], $this->rolesAfterSamlSignIn( 'trusted.person@example.org' ) );

		$this->becomeIdpSite();
		$hasGrantedCapability = ( new \WP_User( $userId ) )->has_cap( 'manage_dns' );
		restore_current_blog();
		self::assertTrue( $hasGrantedCapability );
	}

	public function testWithoutASubscriberRoleAPersonWithoutAMappedGroupHasNoRole(): void {
		$this->mapGroupsToRoles();
		$userId      = $this->createIdentitySiteUser( 'former.admin@example.org', 'administrator' );
		$roleChanges = 0;
		$listener    = static function () use ( &$roleChanges ): void {
			$roleChanges++;
		};

		$this->becomeIdpSite();
		remove_role( 'subscriber' );
		add_action( 'set_user_role', $listener );
		try {
			self::assertSame( [], $this->rolesAfterSamlSignIn( 'former.admin@example.org' ) );
			self::assertSame( [], $this->rolesAfterSamlSignIn( 'former.admin@example.org' ) );
			self::assertSame( [], ( new \WP_User( $userId ) )->caps );
		} finally {
			remove_action( 'set_user_role', $listener );
			add_role( 'subscriber', 'Subscriber', [ 'read' => true, 'level_0' => true ] );
			restore_current_blog();
		}

		self::assertSame( 1, $roleChanges );
	}

	public function testTheMapAppliesToASuperAdminOfAnotherNetwork(): void {
		$this->mapGroupsToRoles();
		$userId         = $this->createIdentitySiteUser( 'other.owner@example.org', 'administrator' );
		$otherNetworkId = self::factory()->network->create( [ 'domain' => 'owned-elsewhere.test', 'path' => '/' ] );
		update_network_option( $otherNetworkId, 'site_admins', [ (string) get_userdata( $userId )->user_login ] );

		self::assertSame( [ 'editor', 'contributor' ], $this->rolesAfterSamlSignIn( 'other.owner@example.org', [ [ 'groups', [ 'SEO' ] ] ] ) );
		self::assertTrue( TrustPolicy::isSuperAdminOfNetwork( $userId, $otherNetworkId ) );
	}

	public function testGroupsMatchWhenTheProviderRepeatsTheAttribute(): void {
		$this->mapGroupsToRoles();

		self::assertSame(
			[ 'editor', 'author', 'contributor' ],
			$this->rolesAfterSamlSignIn( 'repeated@example.org', [ [ 'Groups', [ 'SEO' ] ], [ 'Groups', [ 'Technical Support' ] ] ] )
		);
	}

	public function testAnEmptyMapLeavesExistingRolesAlone(): void {
		$this->createIdentitySiteUser( 'hand.managed@example.org', 'administrator' );

		self::assertSame( [ 'administrator' ], $this->rolesAfterSamlSignIn( 'hand.managed@example.org', [ [ 'groups', [ 'SEO' ] ] ] ) );
	}

	public function testASuperAdminKeepsTheirRoles(): void {
		$this->mapGroupsToRoles();
		$userId = $this->createIdentitySiteUser( 'network.owner@example.org', 'administrator' );
		grant_super_admin( $userId );
		try {
			self::assertSame( [ 'administrator' ], $this->rolesAfterSamlSignIn( 'network.owner@example.org', [ [ 'groups', [ 'SEO' ] ] ] ) );
		} finally {
			revoke_super_admin( $userId );
		}
	}

	/** Other code called WP Multi Network's switch_to_network() and did not switch back. */
	public function testALeftoverNetworkSwitchDoesNotChangeASamlSignIn(): void {
		$this->mapGroupsToRoles();
		$ownerId        = $this->createIdentitySiteUser( 'network.owner@example.org', 'administrator' );
		$otherOwnerId   = $this->createIdentitySiteUser( 'other.owner@example.org', 'administrator' );
		$otherNetworkId = self::factory()->network->create( [ 'domain' => 'switched-to.test', 'path' => '/' ] );
		update_network_option( $otherNetworkId, 'site_admins', [ get_userdata( $otherOwnerId )->user_login ] );
		grant_super_admin( $ownerId );
		$originalNetwork = get_network();

		$this->becomeIdpSite();
		$GLOBALS['current_site'] = get_network( $otherNetworkId );
		try {
			$roles = [];
			foreach ( [ 'network.owner@example.org', 'other.owner@example.org' ] as $emailAddress ) {
				[ $requestId, $cookieValue ] = $this->startRequestForClient();
				$result                      = SamlProvider::processSamlResponse( $this->buildSignedResponse( $requestId, $emailAddress ), $cookieValue );
				$roles[ $emailAddress ]      = array_values( ( new \WP_User( $result['user_id'] ) )->roles );
			}
		} finally {
			$GLOBALS['current_site'] = $originalNetwork;
			restore_current_blog();
			revoke_super_admin( $ownerId );
		}

		self::assertSame(
			[
				'network.owner@example.org' => [ 'administrator' ],
				'other.owner@example.org'   => [ 'subscriber' ],
			],
			$roles
		);
	}

	public function testMappingNeverMakesASuperAdmin(): void {
		$this->mapGroupsToRoles();

		$this->rolesAfterSamlSignIn( 'mapped.admin@example.org', [ [ 'groups', [ 'Network Admins' ] ] ] );

		$mappedAdmin = get_user_by( 'email', 'mapped.admin@example.org' );
		self::assertNotFalse( $mappedAdmin );
		self::assertFalse( is_super_admin( $mappedAdmin->ID ) );
	}

	public function testMappingOnlyChangesRolesOnTheIdentitySite(): void {
		$this->mapGroupsToRoles();
		$userId = $this->createIdentitySiteUser( 'client.author@example.org', 'author' );
		add_user_to_blog( $this->clientBlogId, $userId, 'author' );

		self::assertSame( [ 'administrator' ], $this->rolesAfterSamlSignIn( 'client.author@example.org', [ [ 'groups', [ 'Network Admins' ] ] ] ) );

		switch_to_blog( $this->clientBlogId );
		$clientRoles = array_values( ( new \WP_User( $userId ) )->roles );
		restore_current_blog();
		self::assertSame( [ 'author' ], $clientRoles );
	}

	public function testAnUnchangedAccountIsNotWrittenAgain(): void {
		$this->mapGroupsToRoles();
		$groups = [ [ 'groups', [ 'SEO' ] ] ];
		$this->rolesAfterSamlSignIn( 'steady.person@example.org', $groups );

		$roleChanges = 0;
		$listener    = static function () use ( &$roleChanges ): void {
			$roleChanges++;
		};
		add_action( 'set_user_role', $listener );
		add_action( 'add_user_role', $listener );
		add_action( 'remove_user_role', $listener );
		try {
			self::assertSame( [ 'editor', 'contributor' ], $this->rolesAfterSamlSignIn( 'steady.person@example.org', $groups ) );
		} finally {
			remove_action( 'set_user_role', $listener );
			remove_action( 'add_user_role', $listener );
			remove_action( 'remove_user_role', $listener );
		}

		self::assertSame( 0, $roleChanges );
	}

	public function testLoginActionRunsAfterTheMapAndReceivesTheAttributes(): void {
		$this->mapGroupsToRoles();
		$received = [];
		$listener = static function ( int $userId, int $blogId, array $attributes ) use ( &$received ): void {
			$user     = get_userdata( $userId );
			$received = [ false === $user ? [] : array_values( $user->roles ), $attributes['groups'] ?? null ];
		};

		add_action( 'pv_ms_sso/saml_login', $listener, 10, 3 );
		try {
			$this->rolesAfterSamlSignIn( 'listened@example.org', [ [ 'groups', [ 'SEO', 'All Staff' ] ] ] );
		} finally {
			remove_action( 'pv_ms_sso/saml_login', $listener, 10 );
		}

		self::assertSame( [ [ 'editor', 'contributor' ], [ 'SEO', 'All Staff' ] ], $received );
	}

	public function testAnInvalidMapFromCodeIsReportedAndGrantsNothing(): void {
		$samlFilter = static fn (): array => [
			'enabled'        => true,
			'idp_entity_id'  => self::IDP_ENTITY_ID,
			'idp_sso_url'    => self::IDP_SSO_URL,
			'idp_x509cert'   => self::$trustedCertificateBody,
			'auto_provision' => true,
			'role_map'       => [ 'SEO' => [ 'editor' ], 'Network Admins' => 'administrator' ],
		];

		$this->setExpectedIncorrectUsage( SamlSettings::SETTINGS_FILTER );
		add_filter( SamlSettings::SETTINGS_FILTER, $samlFilter );
		try {
			self::assertSame( [ 'subscriber' ], $this->rolesAfterSamlSignIn( 'coded.admin@example.org', [ [ 'groups', [ 'Network Admins' ] ] ] ) );
			self::assertSame( [ 'editor' ], $this->rolesAfterSamlSignIn( 'coded.seo@example.org', [ [ 'groups', [ 'SEO' ] ] ] ) );
		} finally {
			remove_filter( SamlSettings::SETTINGS_FILTER, $samlFilter );
		}
	}

	/**
	 * @dataProvider partlyInvalidMapProvider
	 * @param array<string, mixed> $roleMap
	 */
	public function testAnyIgnoredPartOfAMapFromCodeIsReported( array $roleMap ): void {
		$samlFilter = static fn (): array => [ 'role_map' => $roleMap ];

		$this->setExpectedIncorrectUsage( SamlSettings::SETTINGS_FILTER );
		add_filter( SamlSettings::SETTINGS_FILTER, $samlFilter );
		try {
			self::assertSame( [ 'SEO' => [ 'editor' ] ], SamlSettings::forNetwork( get_current_network_id() )['role_map'] );
		} finally {
			remove_filter( SamlSettings::SETTINGS_FILTER, $samlFilter );
		}
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function partlyInvalidMapProvider(): array {
		return [
			'a role that is not text'         => [ [ 'SEO' => [ 'editor', 123 ] ] ],
			'a list inside the list'          => [ [ 'SEO' => [ 'editor', [ 'administrator' ] ] ] ],
			'an empty role'                   => [ [ 'SEO' => [ 'editor', '' ] ] ],
			'two names that differ in spaces' => [ [ ' SEO' => [ 'administrator' ], 'SEO' => [ 'editor' ] ] ],
		];
	}

	/**
	 * @dataProvider sessionLengthProvider
	 */
	public function testAMapLimitsTheIdentitySiteSession( bool $mapped, ?int $siteLimit, int $expectedSeconds ): void {
		if ( $mapped ) {
			$this->mapGroupsToRoles();
		}
		$userId         = $this->createIdentitySiteUser( 'session.person@example.org', 'editor' );
		$siteFilter     = static fn ( int $seconds ): int => $siteLimit ?? $seconds;
		$sessionSeconds = 0;
		$listener       = static function ( string $cookie, int $expire, int $expiration ) use ( &$sessionSeconds ): void {
			$sessionSeconds = $expiration - time();
		};

		add_filter( 'send_auth_cookies', '__return_false' );
		add_filter( 'auth_cookie_expiration', $siteFilter );
		add_action( 'set_logged_in_cookie', $listener, 10, 3 );
		$this->becomeIdpSite();
		try {
			SamlProvider::openIdentitySiteSession( $userId );
		} finally {
			restore_current_blog();
			remove_filter( 'send_auth_cookies', '__return_false' );
			remove_filter( 'auth_cookie_expiration', $siteFilter );
			remove_action( 'set_logged_in_cookie', $listener );
		}

		self::assertEqualsWithDelta( $expectedSeconds, $sessionSeconds, 5 );
		self::assertSame( 14 * DAY_IN_SECONDS, apply_filters( 'auth_cookie_expiration', 14 * DAY_IN_SECONDS, $userId, true ) );
	}

	/** @return array<string, array{bool, int|null, int}> */
	public static function sessionLengthProvider(): array {
		return [
			'no map keeps the WordPress default' => [ false, null, 14 * 86400 ],
			'map limits it to 12 hours'          => [ true, null, 12 * 3600 ],
			'map keeps a shorter site limit'     => [ true, 3600, 3600 ],
		];
	}

	public function testAcsNamesANewAccountFromTheDisplayNameAttribute(): void {
		// The signed response carries displayName="Provisioned User", spelled the way providers send it.
		$this->rolesAfterSamlSignIn( 'named.person@example.org' );

		$provisionedUser = get_user_by( 'email', 'named.person@example.org' );
		self::assertNotFalse( $provisionedUser );
		self::assertSame( 'Provisioned User', $provisionedUser->display_name );
	}

	public function testProvisioningReadsFirstAndLastNameInAnyCapitalization(): void {
		$userId = UserMapping::provisionUser(
			'ada.lovelace@example.org',
			[ 'firstName' => [ 'Ada' ], 'LastName' => [ 'Lovelace' ] ]
		);

		$provisionedUser = get_userdata( $userId );
		self::assertNotFalse( $provisionedUser );
		self::assertSame( 'Ada', $provisionedUser->first_name );
		self::assertSame( 'Lovelace', $provisionedUser->last_name );
		self::assertSame( 'Ada Lovelace', $provisionedUser->display_name );
	}

	public function testEmailMappingReadsAttributeNamesInAnyCapitalization(): void {
		self::assertSame(
			'attribute@example.org',
			UserMapping::emailAddressFromAssertion( 'opaque-name-id-value', [ 'Email' => [ 'attribute@example.org' ] ] )
		);
	}

	public function testEmailMappingPrefersTheLowercaseNameWhenBothArePresent(): void {
		foreach ( [
			[ 'email' => [ 'lowercase@example.org' ], 'Email' => [ 'capitalized@example.org' ] ],
			[ 'Email' => [ 'capitalized@example.org' ], 'email' => [ 'lowercase@example.org' ] ],
		] as $attributes ) {
			self::assertSame(
				'lowercase@example.org',
				UserMapping::emailAddressFromAssertion( 'opaque-name-id-value', $attributes )
			);
		}
	}

	/**
	 * Sign in through a signed response and return the account's roles on the identity site.
	 *
	 * @param array<int, array{string, array<int, string>}> $extraAttributes
	 * @return array<int, string>
	 */
	private function rolesAfterSamlSignIn( string $emailAddress, array $extraAttributes = [] ): array {
		$this->becomeIdpSite();
		try {
			[ $requestId, $cookieValue ] = $this->startRequestForClient();
			$samlResponse                = SignedSamlResponse::build( $requestId, $emailAddress, self::$trustedPrivateKeyPem, self::$trustedCertificatePem, null, $extraAttributes );
			$result                      = SamlProvider::processSamlResponse( $samlResponse, $cookieValue );

			self::assertGreaterThan( 0, $result['user_id'] );
			$signedInUser = get_userdata( $result['user_id'] );
			self::assertNotFalse( $signedInUser );
			self::assertSame( $emailAddress, $signedInUser->user_email );

			return array_values( $signedInUser->roles );
		} finally {
			restore_current_blog();
		}
	}

	private static function generateKeyPair(): array {
        return \PV\MsSso\Tests\Support\SignedSamlResponse::generateKeyPair();
    }

	/**
	 * Start the flow for the client blog and return [requestId, cookieValue, expiresAt].
	 *
	 * @return array{0: string, 1: string, 2: int}
	 */
	private function startRequestForClient(): array {
		$started = SamlProvider::startRequest( $this->clientBlogId, self::CLIENT_STATE );

		return [
			$this->storedRequestIdFromStartUrl( $started['redirect_url'] ),
			$started['cookie_value'],
			$started['expires_at'],
		];
	}

	private function storedRequestIdFromStartUrl( string $redirectUrl ): string {
		parse_str( (string) parse_url( $redirectUrl, PHP_URL_QUERY ), $redirectArguments );

		$deflatedRequest = base64_decode( (string) ( $redirectArguments['SAMLRequest'] ?? '' ), true );
		$requestXml      = false === $deflatedRequest ? '' : gzinflate( $deflatedRequest );

		self::assertIsString( $requestXml );
		self::assertNotFalse( $requestXml );

		$matched = preg_match( '/ID="([^"]+)"/', $requestXml, $matches );

		return 1 === $matched ? $matches[1] : '';
	}

	/**
	 * A realistic signed SAMLResponse answering our request, message-signed
	 * (wantMessagesSigned) with the given key.
	 */
	private function buildSignedResponse( string $requestId, string $emailAddress, ?string $signingKeyPem = null, ?string $signingCertificatePem = null, ?string $audienceOverride = null ): string {
        return \PV\MsSso\Tests\Support\SignedSamlResponse::build( $requestId, $emailAddress, $signingKeyPem ?? self::$trustedPrivateKeyPem, $signingCertificatePem ?? self::$trustedCertificatePem, $audienceOverride );
    }
}
