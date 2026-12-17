<?php

declare( strict_types=1 );

namespace PV\MsSso;

use function add_filter;
use function add_query_arg;
use function array_key_exists;
use function do_action;
use function get_current_blog_id;
use function get_current_network_id;
use function get_current_user_id;
use function get_dashboard_url;
use function get_site_url;
use function hash_equals;
use function hash_hmac;
use function http_build_query;
use function is_int;
use function is_ssl;
use function is_string;
use function min;
use function nocache_headers;
use function remove_filter;
use function sanitize_text_field;
use function setcookie;
use function time;
use function wp_login_url;
use function wp_safe_redirect;
use function wp_set_auth_cookie;
use function wp_set_current_user;
use function wp_unslash;
use OneLogin\Saml2\AuthnRequest;
use OneLogin\Saml2\Error as SamlError;
use OneLogin\Saml2\Response as Saml2Response;
use OneLogin\Saml2\Settings as Saml2Settings;
use OneLogin\Saml2\Utils as SamlUtils;
use OneLogin\Saml2\ValidationError as SamlValidationError;

/**
 * The SAML SP half, running on the identity site only (decision 0005):
 * builds the AuthnRequest for the configured IdP (OneLogin, Okta, ...) and
 * consumes the POSTed SAML Response at the ACS. After a valid assertion the
 * user has a session on the identity site, and the existing ticket hand-off
 * (TicketIssuer) carries them to the client site they came from.
 *
 * Browser binding and replay closure (decision 0019): every AuthnRequest ID
 * (and optional client hand-off context) is stored in a 10-minute HMAC-SHA256
 * signed HttpOnly cookie (`pv_wpms_sso_saml_req`) with zero transient writes.
 * The ACS rejects any response whose cookie is missing, tampered, expired, or
 * bound to a different request ID before XML-DSig validation and before
 * atomically claiming the request ID in JtiTable.
 */
final class SamlProvider {

	public const ACS_ACTION          = 'pv_wpms_sso_saml_acs';
	public const REQUEST_COOKIE_NAME = 'pv_wpms_sso_saml_req';

	private const REQUEST_TTL_SECONDS = 600;

	/** Longest identity-site session from a SAML sign-in while groups are mapped to roles: 12 hours. */
	private const MAPPED_SESSION_SECONDS = 43200;
	private const CLOCK_SKEW_SECONDS  = 90;

	public const ERROR_INVALID_RESPONSE = 'saml_invalid_response';
	public const ERROR_UNKNOWN_USER     = 'saml_unknown_user';

	/**
	 * The php-saml SP settings for the identity site of the current network.
	 *
	 * @return array{strict: bool, debug: bool, sp: array{entityId: string, assertionConsumerService: array{url: string, binding: string}, NameIDFormat: string}, idp: array{entityId: string, singleSignOnService: array{url: string, binding: string}, x509cert: string}, security: array{wantMessagesSigned: bool, wantAssertionsSigned: bool, signatureAlgorithm: string}}
	 */
	public static function spSettingsArray(): array {
		$idpSettings = SamlSettings::forNetwork( get_current_network_id() );

		return [
			'strict' => true,
			'debug'  => false,
			'sp'     => [
				'entityId'                 => rest_url( AuthorizeEndpoint::REST_NAMESPACE . SamlMetadata::ROUTE ),
				'assertionConsumerService' => [
					'url'     => self::acsUrl(),
					'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST',
				],
				'NameIDFormat'             => 'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress',
			],
			'idp'    => [
				'entityId'            => $idpSettings['idp_entity_id'],
				'singleSignOnService' => [
					'url'     => $idpSettings['idp_sso_url'],
					'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
				],
				'x509cert'            => $idpSettings['idp_x509cert'],
			],
			'security' => [
				'wantMessagesSigned'   => true,
				'wantAssertionsSigned' => false,
				'signatureAlgorithm'   => 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256',
				// Some providers repeat the group attribute once per group; php-saml throws otherwise.
				'allowRepeatAttributeName' => true,
			],
		];
	}

	public static function acsUrl(): string {
		return add_query_arg( 'action', self::ACS_ACTION, wp_login_url() );
	}

	/**
	 * SP-initiated flow: build the IdP redirect URL carrying the deflated
	 * AuthnRequest and the HMAC-signed browser cookie binding the request ID
	 * and client context. Zero database or transient writes.
	 *
	 * @param int|null $clientBlogId the originating site, when started from a client
	 * @return array{redirect_url: string, cookie_value: string, expires_at: int}
	 */
	public static function startRequest( ?int $clientBlogId, string $state, ?int $now = null ): array {
		if ( null !== $clientBlogId && 0 === TrustPolicy::trustedClientNetworkId( $clientBlogId ) ) {
			return [
				'redirect_url' => self::loginErrorUrl( wp_login_url(), AuthorizeEndpoint::ERROR_UNTRUSTED_CLIENT ),
				'cookie_value' => '',
				'expires_at'   => 0,
			];
		}

		try {
			$settings     = new Saml2Settings( self::spSettingsArray() );
			$authnRequest = new AuthnRequest( $settings );
		} catch ( SamlError $exception ) {
			return [
				'redirect_url' => self::loginErrorUrl( wp_login_url(), self::ERROR_INVALID_RESPONSE ),
				'cookie_value' => '',
				'expires_at'   => 0,
			];
		}

		$idpSsoUrl = $settings->getIdPSSOUrl();
		if ( ! is_string( $idpSsoUrl ) || '' === $idpSsoUrl ) {
			return [
				'redirect_url' => self::loginErrorUrl( wp_login_url(), self::ERROR_INVALID_RESPONSE ),
				'cookie_value' => '',
				'expires_at'   => 0,
			];
		}

		$expiresAt   = ( $now ?? time() ) + self::REQUEST_TTL_SECONDS;
		$cookieValue = TicketSigner::signPayload(
			[
				'id' => $authnRequest->getId(),
				'b'  => get_current_blog_id(),
				'c'  => $clientBlogId,
				's'  => $state,
				'e'  => $expiresAt,
			],
			self::requestSigningKey()
		);

		$redirectParameters = [ 'SAMLRequest' => $authnRequest->getRequest() ];
		if ( null !== $clientBlogId ) {
			$redirectParameters['RelayState'] = http_build_query(
				[
					'client_blog_id' => $clientBlogId,
					'state'          => $state,
				]
			);
		}

		// $stay = true: the URL is returned, WordPress sends the redirect.
		return [
			'redirect_url' => SamlUtils::redirect( $idpSsoUrl, $redirectParameters, true ),
			'cookie_value' => $cookieValue,
			'expires_at'   => $expiresAt,
		];
	}

	/** @param int|null $clientBlogId the originating site, when started from a client */
	public static function start( ?int $clientBlogId, string $state ): never {
		$started   = self::startRequest( $clientBlogId, $state );
		$idpSsoUrl = SamlSettings::forNetwork( get_current_network_id() )['idp_sso_url'];

		if ( '' !== $started['cookie_value'] ) {
			self::setRequestCookie( $started['cookie_value'], $started['expires_at'] );
		}

		if ( '' !== $idpSsoUrl ) {
			RedirectGuard::allowUrlHostRedirect( $started['redirect_url'], $idpSsoUrl );
		}
		nocache_headers();
		wp_safe_redirect( $started['redirect_url'] );
		exit;
	}

	/**
	 * ACS core: verify the browser-bound request cookie, validate the POSTed
	 * response, map the user, and compute where to go next — the client
	 * callback with a fresh ticket (client start), or the dashboard (IdP-local
	 * start). The wrapper sets the cookies and sends the redirect.
	 *
	 * @return array{user_id: int, redirect_url: string, client_blog_id?: int} user_id 0 when SAML
	 *         authentication itself failed; the authenticated user_id once the identity-site
	 *         login succeeded (even when destination scope refuses a client ticket).
	 */
	public static function processSamlResponse( string $base64Response, string $requestCookie, ?int $now = null ): array {
		$requestPayload = self::verifyRequestCookie( $requestCookie, $now ?? time() );
		if ( null === $requestPayload ) {
			return [ 'user_id' => 0, 'redirect_url' => self::loginErrorUrl( wp_login_url(), self::ERROR_INVALID_RESPONSE ) ];
		}

		try {
			$settings = new Saml2Settings( self::spSettingsArray() );
			$response = new Saml2Response( $settings, $base64Response );
		} catch ( SamlError | SamlValidationError $exception ) {
			return [ 'user_id' => 0, 'redirect_url' => self::loginErrorUrl( wp_login_url(), self::ERROR_INVALID_RESPONSE ) ];
		}

		// Browser binding: the response must answer the exact unexpired AuthnRequest
		// stored in this browser's signed cookie, checked before signature validation
		// and before claiming JtiTable so forged or cross-browser POSTs cannot burn a live flow.
		$documentElement = $response->getXMLDocument()->documentElement;
		$inResponseTo    = $documentElement instanceof \DOMElement ? $documentElement->getAttribute( 'InResponseTo' ) : '';

		if ( '' === $inResponseTo || ! hash_equals( $requestPayload['request_id'], $inResponseTo ) ) {
			return [ 'user_id' => 0, 'redirect_url' => self::loginErrorUrl( wp_login_url(), self::ERROR_INVALID_RESPONSE ) ];
		}

		if ( ! $response->isValid( $inResponseTo ) ) {
			/** Keep the reason visible to admins in the debug log, never to the browser. */
			do_action( 'pv_ms_sso/saml_validation_failed', $response->getError( false ), get_current_user_id() );

			return [ 'user_id' => 0, 'redirect_url' => self::loginErrorUrl( wp_login_url(), self::ERROR_INVALID_RESPONSE ) ];
		}

		// Claim atomically only after cookie binding and XML-DSig validation succeed,
		// so an unsigned or wrong-key POST cannot burn a pending request and concurrent
		// copies of a valid response cannot both pass.
		if ( ! JtiTable::claimTicketId( 'saml-req:' . $inResponseTo, $requestPayload['expires_at'] ) ) {
			return [ 'user_id' => 0, 'redirect_url' => self::loginErrorUrl( wp_login_url(), self::ERROR_INVALID_RESPONSE ) ];
		}

		try {
			/** @var array<string, array<int, string>> $attributes */
			$attributes = $response->getAttributes();
			$nameId     = $response->getNameId();
		} catch ( \Exception $exception ) {
			// A valid signature does not mean a usable NameID: it can be missing, empty, or encrypted.
			do_action( 'pv_ms_sso/saml_validation_failed', $exception->getMessage(), get_current_user_id() );

			return [ 'user_id' => 0, 'redirect_url' => self::loginErrorUrl( wp_login_url(), self::ERROR_INVALID_RESPONSE ) ];
		}

		$emailAddress = UserMapping::emailAddressFromAssertion( $nameId, $attributes );
		if ( '' === $emailAddress ) {
			return [ 'user_id' => 0, 'redirect_url' => self::loginErrorUrl( wp_login_url(), self::ERROR_UNKNOWN_USER ) ];
		}

		$samlSettings = SamlSettings::forNetwork( get_current_network_id() );
		$userId       = UserMapping::findExistingUserIdByEmail( $emailAddress );
		if ( 0 === $userId && $samlSettings['auto_provision'] ) {
			$userId = UserMapping::provisionUser( $emailAddress, $attributes );
		}

		if ( 0 === $userId ) {
			return [ 'user_id' => 0, 'redirect_url' => self::loginErrorUrl( wp_login_url(), self::ERROR_UNKNOWN_USER ) ];
		}

		if ( TrustPolicy::accountIsBlocked( $userId ) ) {
			return [ 'user_id' => 0, 'redirect_url' => self::loginErrorUrl( wp_login_url(), AuthorizeEndpoint::ERROR_ACCESS_DENIED ) ];
		}

		RoleMapping::apply(
			$userId,
			UserMapping::attributeValues( $attributes, $samlSettings['role_attribute'] ),
			$samlSettings['role_map']
		);

		/**
		 * Fires after a successful SAML login on the identity site, once mapped
		 * roles are applied. $attributes holds the verified assertion's attributes
		 * as name => list of values, with names spelled as the provider sent them.
		 */
		do_action( 'pv_ms_sso/saml_login', $userId, get_current_blog_id(), $attributes );

		$storedClientBlogId = $requestPayload['client_blog_id'];
		$storedState        = $requestPayload['state'];

		if ( null !== $storedClientBlogId && $storedClientBlogId > 0 ) {
			$clientNetworkId = TrustPolicy::trustedClientNetworkId( $storedClientBlogId );
			if ( 0 === $clientNetworkId ) {
				$clientSiteUrl = get_site_url( $storedClientBlogId );
				if ( '' === $clientSiteUrl ) {
					return [
						'user_id'      => $userId,
						'redirect_url' => self::loginErrorUrl( wp_login_url(), AuthorizeEndpoint::ERROR_UNTRUSTED_CLIENT ),
					];
				}

				return [
					'user_id'        => $userId,
					'client_blog_id' => $storedClientBlogId,
					'redirect_url'   => self::loginErrorUrl(
						$clientSiteUrl . '/wp-login.php',
						AuthorizeEndpoint::ERROR_UNTRUSTED_CLIENT
					),
				];
			}

			if ( ! TrustPolicy::userPassesClientScope( $userId, $storedClientBlogId, $clientNetworkId ) ) {
				return [
					'user_id'        => $userId,
					'client_blog_id' => $storedClientBlogId,
					'redirect_url'   => self::loginErrorUrl(
						self::clientLoginUrl( $storedClientBlogId ),
						AuthorizeEndpoint::ERROR_ACCESS_DENIED
					),
				];
			}

			$callbackUrl = TicketIssuer::issueTicketCallbackUrl( $userId, $storedClientBlogId, $storedState );
			if ( '' !== $callbackUrl ) {
				return [ 'user_id' => $userId, 'redirect_url' => $callbackUrl, 'client_blog_id' => $storedClientBlogId ];
			}
		}

		return [ 'user_id' => $userId, 'redirect_url' => get_dashboard_url( $userId ) ];
	}

	/**
	 * ACS (POST target): validate the browser-bound cookie and SAML response,
	 * set the identity site's cookies, and redirect — to the originating client
	 * via ticket, or to this site's dashboard when the flow started here.
	 */
	public static function consumeAcs(): never {
		// Cross-site SAML 2.0 HTTP-POST ACS from an external IdP cannot carry a WordPress nonce.
		// Forgery, login CSRF, and replay are blocked by the HMAC-signed HttpOnly request cookie,
		// strict XML-DSig verification, InResponseTo matching, and atomic JTI claiming.
		$postedResponse = isset( $_POST['SAMLResponse'] ) && is_string( $_POST['SAMLResponse'] )
			? sanitize_text_field( wp_unslash( $_POST['SAMLResponse'] ) )
			: '';
		$requestCookie = isset( $_COOKIE[ self::REQUEST_COOKIE_NAME ] ) && is_string( $_COOKIE[ self::REQUEST_COOKIE_NAME ] )
			? sanitize_text_field( wp_unslash( $_COOKIE[ self::REQUEST_COOKIE_NAME ] ) )
			: '';

		$result = self::processSamlResponse( $postedResponse, $requestCookie );

		if ( $result['user_id'] > 0 ) {
			self::setRequestCookie( '', time() - 3600 );
			self::openIdentitySiteSession( $result['user_id'] );
		}

		if ( isset( $result['client_blog_id'] ) ) {
			RedirectGuard::allowSiteRedirect( $result['redirect_url'], $result['client_blog_id'] );
		}
		nocache_headers();
		wp_safe_redirect( $result['redirect_url'] );
		exit;
	}

	/**
	 * Roles are compared with the identity provider only when someone signs in,
	 * so a group map limits how long one sign-in lasts. A shorter limit set by
	 * the site stays in force.
	 */
	public static function openIdentitySiteSession( int $userId ): void {
		$limitSession = static fn ( int $seconds ): int => min( $seconds, self::MAPPED_SESSION_SECONDS );
		$rolesMapped  = [] !== SamlSettings::forNetwork( get_current_network_id() )['role_map'];

		if ( $rolesMapped ) {
			add_filter( 'auth_cookie_expiration', $limitSession, PHP_INT_MAX );
		}

		wp_set_current_user( $userId );
		wp_set_auth_cookie( $userId, true, is_ssl() );

		remove_filter( 'auth_cookie_expiration', $limitSession, PHP_INT_MAX );
	}

	/**
	 * @return array{request_id: string, client_blog_id: int|null, state: string, expires_at: int}|null
	 */
	private static function verifyRequestCookie( string $cookieValue, int $now ): ?array {
		if ( '' === $cookieValue ) {
			return null;
		}

		$payload = TicketSigner::verifyPayload( $cookieValue, self::requestSigningKey() );
		if ( null === $payload ) {
			return null;
		}

		$requestId    = $payload['id'] ?? null;
		$blogId       = $payload['b'] ?? null;
		$clientBlogId = array_key_exists( 'c', $payload ) ? $payload['c'] : false;
		$state        = $payload['s'] ?? null;
		$expiresAt    = $payload['e'] ?? null;

		if ( ! is_string( $requestId ) || '' === $requestId
			|| ! is_int( $blogId ) || get_current_blog_id() !== $blogId
			|| ( null !== $clientBlogId && ( ! is_int( $clientBlogId ) || $clientBlogId <= 0 ) )
			|| ! is_string( $state )
			|| ! is_int( $expiresAt ) ) {
			return null;
		}

		if ( $expiresAt <= $now || $expiresAt > $now + self::REQUEST_TTL_SECONDS + self::CLOCK_SKEW_SECONDS ) {
			return null;
		}

		return [
			'request_id'     => $requestId,
			'client_blog_id' => $clientBlogId,
			'state'          => $state,
			'expires_at'     => $expiresAt,
		];
	}

	private static function requestSigningKey(): string {
		return hash_hmac( 'sha256', 'pv-wpms-sso/saml-req/v1', KeyStore::getForBlog( get_current_blog_id() ) );
	}

	/**
	 * External SAML IdPs POST cross-site to the ACS URL, so browsers require
	 * SameSite=None; Secure on HTTPS to send the binding cookie. Non-HTTPS dev
	 * installs fall back to Lax because browsers reject SameSite=None without Secure.
	 */
	private static function setRequestCookie( string $value, int $expiresAt ): void {
		$secure = is_ssl();

		setcookie(
			self::REQUEST_COOKIE_NAME,
			$value,
			[
				'expires'  => $expiresAt,
				'path'     => ClientFlow::currentSiteCookiePath(),
				'secure'   => $secure,
				'httponly' => true,
				'samesite' => $secure ? 'None' : 'Lax',
			]
		);
	}

	private static function clientLoginUrl( int $clientBlogId ): string {
		return get_site_url( $clientBlogId ) . '/wp-login.php';
	}

	private static function loginErrorUrl( string $loginUrl, string $errorCode ): string {
		return add_query_arg( [ LoginScreen::ERROR_PARAM => $errorCode ], $loginUrl );
	}
}
