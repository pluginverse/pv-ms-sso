<?php

declare( strict_types=1 );

namespace PV\MsSso;

use WP_Error;
use WP_User;

/**
 * Proves a completed source login to the hub; never grants site membership.
 *
 * Decision 0019: zero anonymous transient writes. The source site signs a
 * 60-second HMAC `init` token in login_redirect; bridge_start verifies that
 * token before any user/site lookup, then stores the transaction in an
 * HMAC-signed HttpOnly cookie and passes it as `challenge` to bridge_prove.
 * Replay closure is enforced atomically in JtiTable upon completion.
 */
final class LocalSessionBridge {

	public const STATE_COOKIE    = 'pv_wpms_sso_bridge_state';
	public const HAND_OFF_FILTER = 'pv_ms_sso/hand_off_local_login';

	private const INIT_TTL_SECONDS    = 60;
	private const LIFETIME_SECONDS    = 600;
	private const CLOCK_SKEW_SECONDS  = 90;
	private const MAX_RETURN_LENGTH   = 1500;

	/**
	 * Filter: login_redirect. Arguments stay untyped: other plugins filter the
	 * same values, and a login must never fatal on an unexpected one.
	 *
	 * @param mixed $redirectTo
	 * @param mixed $requestedRedirectTo
	 * @param mixed $user
	 * @return mixed
	 */
	public static function filterLoginRedirect( $redirectTo, $requestedRedirectTo, $user ) {
		if ( ! is_string( $redirectTo ) || ! $user instanceof WP_User || ! ClientFlow::ssoAvailableForThisSite() ) {
			return $redirectTo;
		}
		$sourceBlogId = get_current_blog_id();
		$returnTo     = self::landingAfterLogin( $redirectTo, $user );
		if ( strlen( $returnTo ) > self::MAX_RETURN_LENGTH
			|| ! RedirectGuard::destinationAllowed( $returnTo, get_site_url( $sourceBlogId ) ) ) {
			return $redirectTo;
		}
		$hubBlogId = ClientFlow::idpBlogIdForThisSite();
		if ( ! self::userMayHandOff( $user, $sourceBlogId, get_current_network_id(), $hubBlogId ) ) {
			return $redirectTo;
		}
		$url = self::loginUrl(
			$hubBlogId,
			[
				'pv_wpms_sso' => 'bridge_start',
				'init'        => self::issueInitToken( $sourceBlogId, $hubBlogId, $user->ID, $returnTo ),
			]
		);
		RedirectGuard::allowSiteRedirect( $url, $hubBlogId );

		return $url;
	}

	/**
	 * Mint a short-lived (60s) HMAC-signed initiation token on the source site
	 * after a completed login, so bridge_start can authenticate the hand-off
	 * before looking up any user or site.
	 */
	public static function issueInitToken( int $sourceBlogId, int $hubBlogId, int $userId, string $returnTo, ?int $now = null ): string {
		$issuedAt = $now ?? time();

		return TicketSigner::signPayload(
			[
				'src' => $sourceBlogId,
				'hub' => $hubBlogId,
				'uid' => $userId,
				'ret' => $returnTo,
				'iat' => $issuedAt,
				'exp' => $issuedAt + self::INIT_TTL_SECONDS,
			],
			self::initKey( $hubBlogId )
		);
	}

	/**
	 * Decision 0011: only accounts that can plausibly reach another site leave
	 * their site after a local login. Site-local users never depend on the hub.
	 */
	private static function userMayHandOff( WP_User $user, int $sourceBlogId, int $sourceNetworkId, int $hubBlogId ): bool {
		$eligible = self::isSuperAdminUnderHub( $user, $sourceNetworkId, $hubBlogId )
			|| ( Settings::SCOPE_SUPER_ADMINS !== Settings::scope( $sourceNetworkId ) && count( get_blogs_of_user( $user->ID ) ) > 1 );

		/** Filter whether a completed local login is handed off to the identity site. */
		return (bool) apply_filters( self::HAND_OFF_FILTER, $eligible, $user, $sourceBlogId );
	}

	/** Super admin status is per network: check the source network and every enabled network using this hub. */
	private static function isSuperAdminUnderHub( WP_User $user, int $sourceNetworkId, int $hubBlogId ): bool {
		if ( get_current_network_id() === $sourceNetworkId && is_super_admin( $user->ID ) ) {
			return true;
		}
		if ( isset( $GLOBALS['super_admins'] ) && is_array( $GLOBALS['super_admins'] )
			&& in_array( $user->user_login, $GLOBALS['super_admins'], true ) ) {
			return true;
		}
		$networkIds = get_networks( [ 'fields' => 'ids' ] );
		foreach ( is_array( $networkIds ) ? $networkIds : [] as $networkId ) {
			$networkId        = (int) $networkId;
			$superAdminLogins = get_network_option( $networkId, 'site_admins', [] );
			if ( is_array( $superAdminLogins ) && in_array( $user->user_login, $superAdminLogins, true )
				&& Settings::isEnabled( $networkId ) && Settings::resolveIdpBlogId( $networkId ) === $hubBlogId ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * wp-login.php picks a landing page for the default destination (no site:
	 * user admin; no role here: own dashboard; cannot edit: profile). Replacing
	 * the destination skips that, so apply the same rules to the return URL.
	 * Landings on another host fail the caller's check and leave core in charge.
	 */
	private static function landingAfterLogin( string $redirectTo, WP_User $user ): string {
		if ( ! in_array( $redirectTo, [ '', 'wp-admin/', admin_url() ], true ) ) {
			return $redirectTo;
		}
		if ( ! get_active_blog_for_user( $user->ID ) && ! is_super_admin( $user->ID ) ) {
			return user_admin_url();
		}
		if ( ! $user->has_cap( 'read' ) ) {
			return get_dashboard_url( $user->ID );
		}

		return $user->has_cap( 'edit_posts' ) ? admin_url() : admin_url( 'profile.php' );
	}

	/**
	 * Verify the source-signed init token first (before any user/site lookup)
	 * and create the HMAC-signed browser transaction token with zero transient
	 * writes.
	 *
	 * @return array{state: string, cookie_value: string, challenge: string, source_blog_id: int, expires_at: int, redirect_to: string}|WP_Error
	 */
	public static function beginFromInitToken( string $initToken, ?int $now = null ): array|WP_Error {
		$hubBlogId   = get_current_blog_id();
		$currentTime = $now ?? time();

		$payload = TicketSigner::verifyPayload( $initToken, self::initKey( $hubBlogId ) );
		if ( null === $payload ) {
			return self::error();
		}

		$sourceBlogId   = $payload['src'] ?? null;
		$tokenHubBlogId = $payload['hub'] ?? null;
		$expectedUserId = $payload['uid'] ?? null;
		$returnTo       = $payload['ret'] ?? null;
		$issuedAt       = $payload['iat'] ?? null;
		$expiresAt      = $payload['exp'] ?? null;

		if ( ! is_int( $sourceBlogId ) || $sourceBlogId <= 0
			|| ! is_int( $tokenHubBlogId ) || $tokenHubBlogId !== $hubBlogId
			|| ! is_int( $expectedUserId ) || $expectedUserId <= 0
			|| ! is_string( $returnTo ) || strlen( $returnTo ) > self::MAX_RETURN_LENGTH
			|| ! is_int( $issuedAt ) || ! is_int( $expiresAt ) ) {
			return self::error();
		}

		if ( $issuedAt > $currentTime + self::CLOCK_SKEW_SECONDS
			|| $expiresAt < $currentTime
			|| $expiresAt < $issuedAt
			|| $expiresAt > $issuedAt + self::INIT_TTL_SECONDS ) {
			return self::error();
		}

		$sourceNetworkId = TrustPolicy::trustedClientNetworkId( $sourceBlogId );
		$user            = get_userdata( $expectedUserId );
		if ( $sourceBlogId === $hubBlogId || 0 === $sourceNetworkId || ! $user instanceof WP_User
			|| ! self::userMayHandOff( $user, $sourceBlogId, $sourceNetworkId, $hubBlogId )
			|| ! RedirectGuard::destinationAllowed( $returnTo, get_site_url( $sourceBlogId ) ) ) {
			return self::error();
		}

		$sourceUrl = get_site_url( $sourceBlogId );
		$returnTo  = '' === $returnTo ? $sourceUrl . '/wp-admin/' : $returnTo;
		if ( str_starts_with( $returnTo, '/' ) ) {
			$port     = wp_parse_url( $sourceUrl, PHP_URL_PORT );
			$returnTo = wp_parse_url( $sourceUrl, PHP_URL_SCHEME ) . '://' . wp_parse_url( $sourceUrl, PHP_URL_HOST )
				. ( null !== $port ? ':' . $port : '' ) . $returnTo;
		} elseif ( ! RedirectGuard::urlMatchesSiteHost( $returnTo, $sourceUrl ) ) {
			return self::error();
		}

		$state            = bin2hex( random_bytes( 32 ) );
		$txExpiresAt      = $currentTime + self::LIFETIME_SECONDS;
		$transactionToken = TicketSigner::signPayload(
			[
				's'   => $state,
				'src' => $sourceBlogId,
				'hub' => $hubBlogId,
				'uid' => $expectedUserId,
				'ret' => $returnTo,
				'e'   => $txExpiresAt,
			],
			self::stateSigningKey( $hubBlogId )
		);

		return [
			'state'          => $state,
			'cookie_value'   => $transactionToken,
			'challenge'      => $transactionToken,
			'source_blog_id' => $sourceBlogId,
			'expires_at'     => $txExpiresAt,
			'redirect_to'    => self::loginUrl(
				$sourceBlogId,
				[
					'pv_wpms_sso' => 'bridge_prove',
					'hub_blog_id' => $hubBlogId,
					'challenge'   => $transactionToken,
				]
			),
		];
	}

	/**
	 * Prove the source site's current browser session for the signed challenge.
	 * Requires a real post-login logged_in cookie matching the expected user.
	 *
	 * @return array{state: string, proof: string}|WP_Error
	 */
	public static function prove( int $hubBlogId, string $challenge, ?int $now = null ): array|WP_Error {
		$sourceBlogId = get_current_blog_id();
		if ( ! Settings::isEnabled() || $hubBlogId !== ClientFlow::idpBlogIdForThisSite() || $sourceBlogId === $hubBlogId ) {
			return self::error();
		}

		$currentTime = $now ?? time();
		$transaction = self::verifyTransactionToken( $challenge, $hubBlogId, $currentTime );
		$cookieUserId = wp_validate_auth_cookie( '', 'logged_in' );
		if ( null === $transaction || $transaction['source_blog_id'] !== $sourceBlogId || ! $cookieUserId
			|| $transaction['user_id'] !== $cookieUserId || get_current_user_id() !== $cookieUserId ) {
			return self::error();
		}

		$user = get_userdata( $cookieUserId );
		if ( ! $user instanceof WP_User || ! self::userMayHandOff( $user, $sourceBlogId, get_current_network_id(), $hubBlogId ) ) {
			return self::error();
		}

		$ticket = new Ticket(
			issuerBlogId: $sourceBlogId,
			audienceBlogId: $hubBlogId,
			userId: $user->ID,
			userLogin: $user->user_login,
			userEmail: $user->user_email,
			displayName: $user->display_name,
			avatarUrl: '',
			state: $transaction['state'],
			ticketId: bin2hex( random_bytes( 16 ) ),
			issuedAt: $currentTime,
			expiresAt: $currentTime + TicketSigner::TICKET_TTL_SECONDS,
		);

		return [
			'state' => $transaction['state'],
			'proof' => TicketSigner::issue( $ticket, self::proofKey( $hubBlogId ) ),
		];
	}

	/**
	 * Complete the hand-off on the hub: verify the signed HttpOnly state cookie,
	 * query state, source-signed proof, eligibility, hub account conflict, and
	 * atomic single-use JTI claim.
	 *
	 * @return array{user_id: int, source_blog_id: int, redirect_to: string}|WP_Error
	 */
	public static function complete( string $state, string $cookieToken, string $proof, ?int $now = null ): array|WP_Error {
		if ( '' === $state || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $state ) || '' === $cookieToken ) {
			return self::error();
		}

		$hubBlogId   = get_current_blog_id();
		$currentTime = $now ?? time();
		$transaction = self::verifyTransactionToken( $cookieToken, $hubBlogId, $currentTime );
		if ( null === $transaction || ! hash_equals( $transaction['state'], $state ) ) {
			return self::error();
		}

		$sourceNetworkId = TrustPolicy::trustedClientNetworkId( $transaction['source_blog_id'] );
		if ( 0 === $sourceNetworkId ) {
			return self::error();
		}

		try {
			$ticket = TicketSigner::verify( $proof, self::proofKey( $hubBlogId ), $currentTime );
		} catch ( InvalidTicketException | \JsonException $exception ) {
			return self::error();
		}

		$user = get_userdata( $ticket->userId );
		if ( $ticket->issuerBlogId !== $transaction['source_blog_id'] || $ticket->audienceBlogId !== $hubBlogId
			|| $ticket->userId !== $transaction['user_id'] || ! hash_equals( $state, $ticket->state )
			|| ! $user instanceof WP_User || ! hash_equals( $user->user_login, $ticket->userLogin )
			|| ! self::userMayHandOff( $user, $transaction['source_blog_id'], $sourceNetworkId, $hubBlogId )
			|| ! RedirectGuard::destinationAllowed( $transaction['return_to'], get_site_url( $transaction['source_blog_id'] ) ) ) {
			return self::error();
		}

		$hubUserId = get_current_user_id();
		if ( 0 !== $hubUserId && $hubUserId !== $ticket->userId ) {
			return new WP_Error( 'bridge_account_conflict', __( 'A different account is signed into the identity site. Sign out there before trying SSO again. Your local sign-in is still active.', 'pv-ms-sso' ) );
		}

		// Claim the transaction atomically, not just the proof: concurrent proofs for
		// the same browser transaction must not both establish sessions.
		if ( ! JtiTable::claimTicketId( 'local-session:' . $state, $transaction['expires_at'] ) ) {
			return self::error();
		}

		return [
			'user_id'        => $ticket->userId,
			'source_blog_id' => $transaction['source_blog_id'],
			'redirect_to'    => $transaction['return_to'],
		];
	}

	public static function handleRequest(): void {
		$action = self::queryText( 'pv_wpms_sso' );
		if ( ! in_array( $action, [ 'bridge_start', 'bridge_prove', 'bridge_complete' ], true ) ) {
			return;
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		if ( 'bridge_start' === $action ) {
			$result = self::beginFromInitToken( self::queryText( 'init' ) );
			if ( ! is_wp_error( $result ) ) {
				self::stateCookie( $result['cookie_value'], $result['expires_at'] );
				self::redirect( $result['redirect_to'], $result['source_blog_id'] );
			}
		} elseif ( 'bridge_prove' === $action ) {
			$hubBlogId = (int) self::queryText( 'hub_blog_id' );
			$result    = self::prove( $hubBlogId, self::queryText( 'challenge' ) );
			if ( ! is_wp_error( $result ) ) {
				self::redirect(
					self::loginUrl(
						$hubBlogId,
						[
							'pv_wpms_sso' => 'bridge_complete',
							'state'       => $result['state'],
							'proof'       => $result['proof'],
						]
					),
					$hubBlogId
				);
			}
		} else {
			$cookie = isset( $_COOKIE[ self::STATE_COOKIE ] ) && is_string( $_COOKIE[ self::STATE_COOKIE ] )
				? sanitize_text_field( wp_unslash( $_COOKIE[ self::STATE_COOKIE ] ) )
				: '';
			$result = self::complete( self::queryText( 'state' ), $cookie, self::queryText( 'proof' ) );
			if ( ! is_wp_error( $result ) ) {
				self::stateCookie( '', time() - 3600 );
				wp_set_current_user( $result['user_id'] );
				wp_set_auth_cookie( $result['user_id'], true, is_ssl() );
				self::redirect( $result['redirect_to'], $result['source_blog_id'] );
			}
		}
		wp_die( esc_html( $result->get_error_message() ), esc_html__( 'Single sign-on setup failed', 'pv-ms-sso' ), [ 'response' => 403 ] );
	}

	/** @param array<string, int|string> $arguments */
	private static function loginUrl( int $blogId, array $arguments ): string {
		return add_query_arg( $arguments, get_site_url( $blogId ) . '/wp-login.php' );
	}

	/** @return array{state: string, source_blog_id: int, user_id: int, return_to: string, expires_at: int}|null */
	private static function verifyTransactionToken( string $token, int $expectedHubBlogId, int $now ): ?array {
		if ( '' === $token ) {
			return null;
		}

		$payload = TicketSigner::verifyPayload( $token, self::stateSigningKey( $expectedHubBlogId ) );
		if ( null === $payload ) {
			return null;
		}

		$state          = $payload['s'] ?? null;
		$sourceBlogId   = $payload['src'] ?? null;
		$tokenHubBlogId = $payload['hub'] ?? null;
		$userId         = $payload['uid'] ?? null;
		$returnTo       = $payload['ret'] ?? null;
		$expiresAt      = $payload['e'] ?? null;

		if ( ! is_string( $state ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $state )
			|| ! is_int( $sourceBlogId ) || $sourceBlogId <= 0
			|| ! is_int( $tokenHubBlogId ) || $tokenHubBlogId !== $expectedHubBlogId
			|| ! is_int( $userId ) || $userId <= 0
			|| ! is_string( $returnTo )
			|| ! is_int( $expiresAt ) ) {
			return null;
		}

		if ( $expiresAt <= $now || $expiresAt > $now + self::LIFETIME_SECONDS + self::CLOCK_SKEW_SECONDS ) {
			return null;
		}

		return [
			'state'          => $state,
			'source_blog_id' => $sourceBlogId,
			'user_id'        => $userId,
			'return_to'      => $returnTo,
			'expires_at'     => $expiresAt,
		];
	}

	private static function initKey( int $hubBlogId ): string {
		return hash_hmac( 'sha256', 'pv-wpms-sso/local-session-init/v1', KeyStore::getForBlog( $hubBlogId ) );
	}

	private static function stateSigningKey( int $hubBlogId ): string {
		return hash_hmac( 'sha256', 'pv-wpms-sso/local-session-state/v1', KeyStore::getForBlog( $hubBlogId ) );
	}

	private static function proofKey( int $hubBlogId ): string {
		return hash_hmac( 'sha256', 'pv-wpms-sso/local-session/v1', KeyStore::getForBlog( $hubBlogId ) );
	}

	private static function error(): WP_Error {
		return new WP_Error( 'bridge_failed', __( 'Single sign-on setup could not be completed. Your local sign-in is still active. Return to your original site, or sign in at the identity site to use SSO.', 'pv-ms-sso' ) );
	}

	private static function queryText( string $name ): string {
		// Cross-domain local-session hand-off redirects cannot carry a WordPress nonce;
		// initiation requires a source-signed HMAC token and completion requires a verified
		// HttpOnly state cookie, a signed source-cookie proof, and an atomic JTI claim.
		if ( ! isset( $_GET[ $name ] ) || ! is_string( $_GET[ $name ] ) ) {
			return '';
		}

		return sanitize_text_field( wp_unslash( $_GET[ $name ] ) );
	}

	private static function stateCookie( string $value, int $expiresAt ): void {
		setcookie(
			self::STATE_COOKIE,
			$value,
			[
				'expires'  => $expiresAt,
				'path'     => ClientFlow::currentSiteCookiePath(),
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			]
		);
	}

	private static function redirect( string $url, int $blogId ): never {
		if ( ! RedirectGuard::destinationAllowed( $url, get_site_url( $blogId ) ) ) {
			wp_die( esc_html__( 'Invalid SSO destination.', 'pv-ms-sso' ) );
		}
		RedirectGuard::allowSiteRedirect( $url, $blogId );
		wp_safe_redirect( $url );
		exit;
	}
}
