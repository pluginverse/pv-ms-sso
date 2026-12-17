<?php

declare( strict_types=1 );

namespace PV\MsSso;

use function apply_filters;
use function array_filter;
use function array_map;
use function array_values;
use function get_blog_details;
use function get_current_blog_id;
use function get_network;
use function get_network_option;
use function get_networks;
use function get_userdata;
use function in_array;
use function is_array;
use function is_user_member_of_blog;
use function is_wp_error;
use function strtolower;
use function wp_authenticate_spam_check;
use WP_Site;

/**
 * The trust rule shared by every IdP-side decision (decision 0003/0004):
 * a blog is a trusted SSO client only when its own network designates the
 * current site as IdP, and a user passes that network's scope.
 */
final class TrustPolicy {

	public const USER_MAY_SSO_FILTER = 'pv_ms_sso/user_may_sso';

	/**
	 * SSO GETs are top-level redirects or an origin-gated probe, not WordPress
	 * REST mutations. Core clears nonce-less REST auth; validate the actual
	 * login cookie here without authenticating unrelated REST requests.
	 */
	public static function currentSessionUserId(): int {
		return get_current_user_id() ?: (int) wp_validate_auth_cookie( '', 'logged_in' );
	}

	/**
	 * @return int the client blog's network ID, 0 when the blog is unknown or
	 *             its network does not designate this site as its IdP.
	 */
	public static function trustedClientNetworkId( int $clientBlogId ): int {
		$clientSite = get_blog_details( $clientBlogId );
		if ( ! $clientSite instanceof WP_Site || $clientSite->archived || $clientSite->deleted || $clientSite->spam ) {
			return 0;
		}

		$clientNetworkId = (int) $clientSite->site_id;

		if ( ! Settings::isEnabled( $clientNetworkId ) ) {
			return 0;
		}

		if ( Settings::resolveIdpBlogId( $clientNetworkId ) !== get_current_blog_id() ) {
			return 0;
		}

		return $clientNetworkId;
	}

	/**
	 * What core's is_super_admin() answers for the current network, for any
	 * network of the install. Users are shared by all networks, but each network
	 * keeps its own list of super admins; a $super_admins override in
	 * wp-config.php applies to every network.
	 */
	public static function isSuperAdminOfNetwork( int $userId, int $networkId ): bool {
		$user = get_userdata( $userId );
		if ( false === $user ) {
			return false;
		}

		return in_array( $user->user_login, self::superAdminLogins( $networkId ), true );
	}

	/**
	 * Whether any network lists this login name as a super admin. The name may
	 * have no account: WP Multi Network puts "admin" on every new network's list.
	 */
	public static function isSuperAdminLogin( string $userLogin ): bool {
		$networkIds = get_networks( [ 'fields' => 'ids' ] );
		foreach ( is_array( $networkIds ) ? $networkIds : [] as $networkId ) {
			if ( in_array( strtolower( $userLogin ), array_map( 'strtolower', self::superAdminLogins( (int) $networkId ) ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/** @return list<string> */
	private static function superAdminLogins( int $networkId ): array {
		// Core reads the current network's options for 0, and nobody runs a deleted network.
		if ( $networkId <= 0 || null === get_network( $networkId ) ) {
			return [];
		}

		// 'admin' is core's own default for a network without a list.
		$superAdminLogins = $GLOBALS['super_admins'] ?? get_network_option( $networkId, 'site_admins', [ 'admin' ] );

		return is_array( $superAdminLogins ) ? array_values( array_filter( $superAdminLogins, 'is_string' ) ) : [];
	}

	/**
	 * Whether WordPress refuses this account's password because a super admin
	 * marked it as spam. Single sign-on must not be a way around that (decision 0023).
	 */
	public static function accountIsBlocked( int $userId ): bool {
		$user = get_userdata( $userId );

		return false !== $user && is_wp_error( wp_authenticate_spam_check( $user ) );
	}

	/**
	 * Scope check against a client network's settings. That network's own list
	 * decides who is a super admin, as it does again at redemption (decision 0022).
	 */
	public static function userPassesClientScope( int $userId, int $clientBlogId, int $clientNetworkId ): bool {
		if ( self::accountIsBlocked( $userId ) ) {
			return false;
		}

		$facts = [
			'is_super_admin' => self::isSuperAdminOfNetwork( $userId, $clientNetworkId ),
			'is_site_member' => is_user_member_of_blog( $userId, $clientBlogId ),
			'user_exists'    => (bool) get_userdata( $userId ),
		];

		return (bool) apply_filters(
			self::USER_MAY_SSO_FILTER,
			ScopePolicy::userPassesScope( Settings::scope( $clientNetworkId ), $facts ),
			$userId,
			$clientBlogId
		);
	}
}
