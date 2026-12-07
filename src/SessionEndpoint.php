<?php

declare( strict_types=1 );

namespace PV\WpmsSso;

use function array_unique;
use function get_avatar_url;
use function get_blog_option;
use function get_network;
use function get_sites;
use function get_userdata;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function register_rest_route;
use function strtolower;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The session probe (IdP half): GET /wp-json/pv-wpms-sso/v1/session
 *
 * Lets a client site's login screen ask "does this browser already have a
 * validated session here, and may it SSO?" Credentialed cross-origin fetch;
 * data (display name, avatar) is only included for origins that are registered
 * sites of the install whose network designates this site as IdP. WordPress
 * core already sends credentialed CORS headers for REST GET requests, so this
 * origin allowlist is the actual data gate.
 */
final class SessionEndpoint {

	public const ROUTE = '/session';

	public static function registerRoutes(): void {
		register_rest_route(
			AuthorizeEndpoint::REST_NAMESPACE,
			self::ROUTE,
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'handleRequest' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'client_blog_id' => [
						'type'              => 'integer',
						'required'          => false,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);
	}

	public static function handleRequest( WP_REST_Request $request ): WP_REST_Response {
		$response = new WP_REST_Response( [ 'authenticated' => false ] );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Vary', 'Origin' );

		$originHeader = (string) $request->get_header( 'Origin' );
		$originParts  = self::parseOrigin( $originHeader );
		if ( null === $originParts ) {
			return $response;
		}

		$userId = TrustPolicy::currentSessionUserId();
		if ( 0 === $userId ) {
			return $response;
		}

		$rawClientBlogId = $request->get_param( 'client_blog_id' );
		if ( null !== $rawClientBlogId ) {
			$requestedBlogId  = is_numeric( $rawClientBlogId ) ? (int) $rawClientBlogId : 0;
			$candidateBlogIds = $requestedBlogId > 0 && self::blogMatchesOrigin( $requestedBlogId, $originHeader, $originParts['scheme'] )
				? [ $requestedBlogId ]
				: [];
		} else {
			$candidateBlogIds = self::blogIdsForOrigin( $originHeader, $originParts );
		}

		$matchedNetworkId = 0;
		foreach ( $candidateBlogIds as $clientBlogId ) {
			$clientNetworkId = TrustPolicy::trustedClientNetworkId( $clientBlogId );
			if ( 0 === $clientNetworkId ) {
				continue;
			}
			if ( TrustPolicy::userPassesClientScope( $userId, $clientBlogId, $clientNetworkId ) ) {
				$matchedNetworkId = $clientNetworkId;
				break;
			}
		}

		if ( 0 === $matchedNetworkId ) {
			return $response;
		}

		$user          = get_userdata( $userId );
		$avatarUrl     = false === $user ? false : get_avatar_url( $user->ID );
		$clientNetwork = get_network( $matchedNetworkId );

		$response->set_data(
			[
				'authenticated' => true,
				'display_name'  => false === $user ? '' : $user->display_name,
				'avatar_url'    => is_string( $avatarUrl ) ? $avatarUrl : '',
				'network_name'  => null === $clientNetwork ? '' : (string) $clientNetwork->site_name,
			]
		);

		return $response;
	}

	/**
	 * Parse an Origin header into its normalized scheme, host, and optional port.
	 *
	 * @return array{scheme: string, host: string, port: int|null}|null
	 */
	private static function parseOrigin( string $originHeader ): ?array {
		if ( '' === $originHeader ) {
			return null;
		}

		$originParts = wp_parse_url( $originHeader );
		if ( ! is_array( $originParts ) || ! isset( $originParts['scheme'], $originParts['host'] ) ) {
			return null;
		}

		if ( isset( $originParts['path'] ) || isset( $originParts['query'] ) || isset( $originParts['fragment'] )
			|| isset( $originParts['user'] ) || isset( $originParts['pass'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) $originParts['scheme'] );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return null;
		}

		return [
			'scheme' => $scheme,
			'host'   => strtolower( (string) $originParts['host'] ),
			'port'   => isset( $originParts['port'] ) ? (int) $originParts['port'] : null,
		];
	}

	private static function blogMatchesOrigin( int $blogId, string $originHeader, string $originScheme ): bool {
		$siteUrl = get_blog_option( $blogId, 'siteurl' );
		if ( ! is_string( $siteUrl ) ) {
			return false;
		}

		return RedirectGuard::urlMatchesSiteHost( $originHeader, $siteUrl )
			&& $originScheme === strtolower( (string) wp_parse_url( $siteUrl, PHP_URL_SCHEME ) );
	}

	/**
	 * Resolve every registered site matching the complete Origin (scheme, host,
	 * and port). Subdirectory sites share one origin, so callers without an
	 * explicit client_blog_id evaluate across all matching sites.
	 *
	 * @param array{scheme: string, host: string, port: int|null} $originParts
	 * @return array<int, int>
	 */
	private static function blogIdsForOrigin( string $originHeader, array $originParts ): array {
		$host         = $originParts['host'];
		$hostWithPort = null !== $originParts['port'] ? $host . ':' . $originParts['port'] : $host;
		$siteIds      = get_sites(
			[
				'domain__in' => array_unique( [ $host, $hostWithPort ] ),
				'number'     => 0,
				'fields'     => 'ids',
			]
		);

		$matched = [];
		foreach ( $siteIds as $siteId ) {
			$blogId = (int) $siteId;
			if ( self::blogMatchesOrigin( $blogId, $originHeader, $originParts['scheme'] ) ) {
				$matched[] = $blogId;
			}
		}

		return $matched;
	}
}
