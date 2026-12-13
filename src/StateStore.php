<?php

declare( strict_types=1 );

namespace PV\MsSso;

use function bin2hex;
use function get_current_blog_id;
use function hash_equals;
use function hash_hmac;
use function is_int;
use function is_ssl;
use function is_string;
use function preg_match;
use function random_bytes;
use function setcookie;
use function strlen;
use function time;

/**
 * Client-side state binding (decision 0019): a random 256-bit state and the
 * validated post-login destination live in an HMAC-SHA256 signed HttpOnly
 * cookie with zero database or transient writes. When the browser returns from
 * the IdP, the query state must match the verified cookie state; single-use
 * replay closure is enforced by JtiTable after ticket verification.
 */
final class StateStore {

	public const STATE_COOKIE_NAME  = 'pv_wpms_sso_state';
	public const STATE_TTL_SECONDS  = 600;
	private const CLOCK_SKEW_SECONDS = 90;
	private const MAX_REDIRECT_LENGTH = 1500;

	/**
	 * @return array{state: string, cookie_value: string, expires_at: int}
	 */
	public static function create( string $redirectTo, ?int $now = null ): array {
		$state           = bin2hex( random_bytes( 32 ) );
		$expiresAt       = ( $now ?? time() ) + self::STATE_TTL_SECONDS;
		$boundedRedirect = strlen( $redirectTo ) <= self::MAX_REDIRECT_LENGTH ? $redirectTo : '';

		$cookieValue = TicketSigner::signPayload(
			[
				's' => $state,
				'b' => get_current_blog_id(),
				'r' => $boundedRedirect,
				'e' => $expiresAt,
			],
			self::signingKey()
		);

		return [
			'state'        => $state,
			'cookie_value' => $cookieValue,
			'expires_at'   => $expiresAt,
		];
	}

	/**
	 * Verify the signed state cookie against the returning query state.
	 *
	 * @return string|null the validated redirect target ('' when none stored), null on failure
	 */
	public static function validate( string $stateFromQuery, string $cookieValue, ?int $now = null ): ?string {
		if ( '' === $stateFromQuery || '' === $cookieValue || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $stateFromQuery ) ) {
			return null;
		}

		$payload = TicketSigner::verifyPayload( $cookieValue, self::signingKey() );
		if ( null === $payload ) {
			return null;
		}

		$storedState = $payload['s'] ?? null;
		$blogId      = $payload['b'] ?? null;
		$redirectTo  = $payload['r'] ?? null;
		$expiresAt   = $payload['e'] ?? null;

		if ( ! is_string( $storedState ) || ! is_int( $blogId ) || ! is_string( $redirectTo ) || ! is_int( $expiresAt ) ) {
			return null;
		}

		if ( get_current_blog_id() !== $blogId || ! hash_equals( $storedState, $stateFromQuery ) ) {
			return null;
		}

		$currentTime = $now ?? time();
		if ( $expiresAt < $currentTime || $expiresAt > $currentTime + self::STATE_TTL_SECONDS + self::CLOCK_SKEW_SECONDS ) {
			return null;
		}

		return $redirectTo;
	}

	public static function clearCookie(): void {
		setcookie(
			self::STATE_COOKIE_NAME,
			'',
			[
				'expires'  => time() - 3600,
				'path'     => ClientFlow::currentSiteCookiePath(),
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			]
		);
	}

	private static function signingKey(): string {
		return hash_hmac(
			'sha256',
			'pv-wpms-sso/client-state/v1',
			KeyStore::getForBlog( ClientFlow::idpBlogIdForThisSite() )
		);
	}
}
