<?php

declare( strict_types=1 );

namespace PV\MsSso;

use WP_Error;
use WP_User;

/** Proves a completed source login to the hub; never grants site membership. */
final class LocalSessionBridge {

	public const TRANSIENT_PREFIX = 'pv_wpms_sso_bridge_';
	public const STATE_COOKIE = 'pv_wpms_sso_bridge_state';
	public const HAND_OFF_FILTER = 'pv_ms_sso/hand_off_local_login';
	private const LIFETIME_SECONDS = 600;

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
		$returnTo = self::landingAfterLogin( $redirectTo, $user );
		if ( ! RedirectGuard::destinationAllowed( $returnTo, get_site_url( $sourceBlogId ) ) ) {
			return $redirectTo;
		}
		$hubBlogId = ClientFlow::idpBlogIdForThisSite();
		if ( ! self::userMayHandOff( $user, $sourceBlogId, get_current_network_id(), $hubBlogId ) ) {
			return $redirectTo;
		}
		$url = self::loginUrl( $hubBlogId, [
			'pv_wpms_sso' => 'bridge_start',
			'source_blog_id' => $sourceBlogId,
			'user_id' => $user->ID,
			'return_to' => rawurlencode( $returnTo ),
		] );
		RedirectGuard::allowSiteRedirect( $url, $hubBlogId );
		return $url;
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
			$networkId = (int) $networkId;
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

	/** @return array{state:string,expires_at:int,redirect_to:string}|WP_Error */
	public static function begin( int $sourceBlogId, int $expectedUserId, string $returnTo ): array|WP_Error {
		$hubBlogId = get_current_blog_id();
		$sourceNetworkId = TrustPolicy::trustedClientNetworkId( $sourceBlogId );
		$user = get_userdata( $expectedUserId );
		if ( $sourceBlogId === $hubBlogId || 0 === $sourceNetworkId || ! $user instanceof WP_User
			|| ! self::userMayHandOff( $user, $sourceBlogId, $sourceNetworkId, $hubBlogId )
			|| ! RedirectGuard::destinationAllowed( $returnTo, get_site_url( $sourceBlogId ) ) ) {
			return self::error();
		}
		$state = bin2hex( random_bytes( 32 ) );
		$expiresAt = time() + self::LIFETIME_SECONDS;
		$returnTo = '' === $returnTo ? get_site_url( $sourceBlogId ) . '/wp-admin/' : $returnTo;
		$sourceUrl = get_site_url( $sourceBlogId );
		if ( str_starts_with( $returnTo, '/' ) ) {
			$port = wp_parse_url( $sourceUrl, PHP_URL_PORT );
			$returnTo = wp_parse_url( $sourceUrl, PHP_URL_SCHEME ) . '://' . wp_parse_url( $sourceUrl, PHP_URL_HOST )
				. ( null !== $port ? ':' . $port : '' ) . $returnTo;
		} elseif ( ! RedirectGuard::urlMatchesSiteHost( $returnTo, $sourceUrl ) ) {
			return self::error();
		}
		set_transient( self::stateKey( $state ), [
			'source_blog_id' => $sourceBlogId,
			'user_id' => $expectedUserId,
			'return_to' => $returnTo,
			'expires_at' => $expiresAt,
		], self::LIFETIME_SECONDS );
		return [ 'state' => $state, 'expires_at' => $expiresAt, 'redirect_to' => self::loginUrl( $sourceBlogId, [
			'pv_wpms_sso' => 'bridge_prove', 'hub_blog_id' => $hubBlogId, 'state' => $state,
		] ) ];
	}

	/** @return string|WP_Error signed proof; requires a real post-login browser cookie */
	public static function prove( int $hubBlogId, string $state ): string|WP_Error {
		$sourceBlogId = get_current_blog_id();
		if ( ! Settings::isEnabled() || $hubBlogId !== ClientFlow::idpBlogIdForThisSite() || $sourceBlogId === $hubBlogId ) {
			return self::error();
		}
		switch_to_blog( $hubBlogId );
		$transaction = self::transaction( $state );
		restore_current_blog();
		$cookieUserId = wp_validate_auth_cookie( '', 'logged_in' );
		if ( null === $transaction || $transaction['source_blog_id'] !== $sourceBlogId || ! $cookieUserId
			|| $transaction['user_id'] !== $cookieUserId || get_current_user_id() !== $cookieUserId ) {
			return self::error();
		}
		$user = get_userdata( $cookieUserId );
		if ( ! $user instanceof WP_User || ! self::userMayHandOff( $user, $sourceBlogId, get_current_network_id(), $hubBlogId ) ) {
			return self::error();
		}
		$issuedAt = time();
		$ticket = new Ticket(
			issuerBlogId: $sourceBlogId, audienceBlogId: $hubBlogId, userId: $user->ID,
			userLogin: $user->user_login, userEmail: $user->user_email, displayName: $user->display_name,
			avatarUrl: '', state: $state, ticketId: bin2hex( random_bytes( 16 ) ),
			issuedAt: $issuedAt, expiresAt: $issuedAt + TicketSigner::TICKET_TTL_SECONDS,
		);
		return TicketSigner::issue( $ticket, self::proofKey( $hubBlogId ) );
	}

	/** @return array{user_id:int,redirect_to:string}|WP_Error */
	public static function complete( string $state, string $cookieState, string $proof ): array|WP_Error {
		if ( '' === $state || ! hash_equals( $state, $cookieState ) ) {
			return self::error();
		}
		$transaction = self::transaction( $state );
		$sourceNetworkId = null === $transaction ? 0 : TrustPolicy::trustedClientNetworkId( $transaction['source_blog_id'] );
		if ( null === $transaction || 0 === $sourceNetworkId ) {
			return self::error();
		}
		$hubBlogId = get_current_blog_id();
		try {
			$ticket = TicketSigner::verify( $proof, self::proofKey( $hubBlogId ), time() );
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
		delete_transient( self::stateKey( $state ) );
		return [ 'user_id' => $ticket->userId, 'redirect_to' => $transaction['return_to'] ];
	}

	public static function handleRequest(): void {
		$action = self::queryText( 'pv_wpms_sso' );
		if ( ! in_array( $action, [ 'bridge_start', 'bridge_prove', 'bridge_complete' ], true ) ) {
			return;
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		if ( 'bridge_start' === $action ) {
			$sourceBlogId = (int) self::queryText( 'source_blog_id' );
			$result = self::begin( $sourceBlogId, (int) self::queryText( 'user_id' ), self::queryUrl( 'return_to' ) );
			if ( ! is_wp_error( $result ) ) {
				self::stateCookie( $result['state'], $result['expires_at'] );
				self::redirect( $result['redirect_to'], $sourceBlogId );
			}
		} elseif ( 'bridge_prove' === $action ) {
			$hubBlogId = (int) self::queryText( 'hub_blog_id' );
			$state = self::queryText( 'state' );
			$result = self::prove( $hubBlogId, $state );
			if ( ! is_wp_error( $result ) ) {
				self::redirect( self::loginUrl( $hubBlogId, [ 'pv_wpms_sso' => 'bridge_complete', 'state' => $state, 'proof' => $result ] ), $hubBlogId );
			}
		} else {
			$cookie = isset( $_COOKIE[ self::STATE_COOKIE ] ) && is_string( $_COOKIE[ self::STATE_COOKIE ] )
				? sanitize_text_field( wp_unslash( $_COOKIE[ self::STATE_COOKIE ] ) )
				: '';
			$state = self::queryText( 'state' );
			$transaction = self::transaction( $state );
			$result = self::complete( $state, $cookie, self::queryText( 'proof' ) );
			if ( ! is_wp_error( $result ) && null !== $transaction ) {
				self::stateCookie( '', time() - 3600 );
				wp_set_current_user( $result['user_id'] );
				wp_set_auth_cookie( $result['user_id'], true, is_ssl() );
				self::redirect( $result['redirect_to'], $transaction['source_blog_id'] );
			}
		}
		$error = is_wp_error( $result ) ? $result : self::error();
		wp_die( esc_html( $error->get_error_message() ), esc_html__( 'Single sign-on setup failed', 'pv-ms-sso' ), [ 'response' => 403 ] );
	}

	/** @param array<string,int|string> $arguments */
	private static function loginUrl( int $blogId, array $arguments ): string {
		return add_query_arg( $arguments, get_site_url( $blogId ) . '/wp-login.php' );
	}

	/** @return array{source_blog_id:int,user_id:int,return_to:string,expires_at:int}|null */
	private static function transaction( string $state ): ?array {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $state ) ) {
			return null;
		}
		$stored = get_transient( self::stateKey( $state ) );
		if ( ! is_array( $stored ) || ! isset( $stored['source_blog_id'], $stored['user_id'], $stored['return_to'], $stored['expires_at'] )
			|| ! is_int( $stored['source_blog_id'] ) || ! is_int( $stored['user_id'] ) || ! is_string( $stored['return_to'] )
			|| ! is_int( $stored['expires_at'] ) || $stored['expires_at'] <= time() ) {
			return null;
		}
		return [ 'source_blog_id' => $stored['source_blog_id'], 'user_id' => $stored['user_id'], 'return_to' => $stored['return_to'], 'expires_at' => $stored['expires_at'] ];
	}

	private static function stateKey( string $state ): string {
		return self::TRANSIENT_PREFIX . hash( 'sha256', $state );
	}

	private static function proofKey( int $hubBlogId ): string {
		return hash_hmac( 'sha256', 'pv-wpms-sso/local-session/v1', KeyStore::getForBlog( $hubBlogId ) );
	}

	private static function error(): WP_Error {
		return new WP_Error( 'bridge_failed', __( 'Single sign-on setup could not be completed. Your local sign-in is still active. Return to your original site, or sign in at the identity site to use SSO.', 'pv-ms-sso' ) );
	}

	private static function queryText( string $name ): string {
		// Cross-domain local-session hand-off redirects cannot carry a WordPress nonce;
		// completion requires matching HttpOnly cookie state, a signed source-cookie proof, and an atomic JTI claim.
		if ( ! isset( $_GET[ $name ] ) || ! is_string( $_GET[ $name ] ) ) {
			return '';
		}

		return sanitize_text_field( wp_unslash( $_GET[ $name ] ) );
	}

	private static function queryUrl( string $name ): string {
		// Cross-domain local-session hand-off redirects cannot carry a WordPress nonce;
		// return_to is validated against the trusted source site host through RedirectGuard.
		if ( ! isset( $_GET[ $name ] ) || ! is_string( $_GET[ $name ] ) ) {
			return '';
		}

		return esc_url_raw( wp_unslash( $_GET[ $name ] ) );
	}

	private static function stateCookie( string $value, int $expiresAt ): void {
		setcookie( self::STATE_COOKIE, $value, [ 'expires' => $expiresAt, 'path' => get_site()->path ?? '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ] );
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
