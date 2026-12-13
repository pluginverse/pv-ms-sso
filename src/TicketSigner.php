<?php

declare( strict_types=1 );

namespace PV\MsSso;

use function base64_decode;
use function base64_encode;
use function count;
use function explode;
use function hash_equals;
use function hash_hmac;
use function json_decode;
use function json_encode;
use const JSON_THROW_ON_ERROR;

/**
 * Issues and verifies HMAC-SHA256 signed SSO tickets.
 *
 * Token shape: base64url(json payload) + "." + base64url(hmac_sha256(key, payload)).
 * Signature and expiry are checked here; issuer, audience, state, and single-use
 * (jti) are the redeeming side's job, because they need request context.
 */
final class TicketSigner {

	public const TICKET_TTL_SECONDS = 60;
	private const CLOCK_SKEW_SECONDS = 90;

	public static function issue( Ticket $ticket, string $signingKey ): string {
		return self::signPayload( $ticket->toClaims(), $signingKey );
	}

	/**
	 * Sign an arbitrary JSON-serializable payload with HMAC-SHA256.
	 *
	 * @param array<string, mixed> $payload
	 */
	public static function signPayload( array $payload, string $signingKey ): string {
		$encodedPayload = self::base64UrlEncode( json_encode( $payload, JSON_THROW_ON_ERROR ) );
		$signature      = self::base64UrlEncode( hash_hmac( 'sha256', $encodedPayload, $signingKey, true ) );

		return $encodedPayload . '.' . $signature;
	}

	/**
	 * Verify a token produced by signPayload() and decode its JSON object.
	 *
	 * @return array<string, mixed>|null null when malformed or signature does not match
	 */
	public static function verifyPayload( string $token, string $signingKey ): ?array {
		$tokenParts = explode( '.', $token );
		if ( 2 !== count( $tokenParts ) ) {
			return null;
		}

		[ $payloadPart, $signaturePart ] = $tokenParts;
		if ( '' === $payloadPart || '' === $signaturePart ) {
			return null;
		}

		$expectedSignature = hash_hmac( 'sha256', $payloadPart, $signingKey, true );
		if ( ! hash_equals( $expectedSignature, self::base64UrlDecode( $signaturePart ) ) ) {
			return null;
		}

		$decoded = json_decode( self::base64UrlDecode( $payloadPart ), true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}

		/** @var array<string, mixed> $decoded */
		return $decoded;
	}

	/**
	 * @throws InvalidTicketException when the token is malformed, the signature
	 * does not match the key, or it is expired / not yet valid at $now.
	 */
	public static function verify( string $token, string $signingKey, int $now ): Ticket {
		$tokenParts = explode( '.', $token );
		if ( 2 !== count( $tokenParts ) ) {
			throw InvalidTicketException::forReason( InvalidTicketException::REASON_MALFORMED, 'expected two dot-separated parts' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is handled at its output boundary.
		}

		[ $payloadPart, $signaturePart ] = $tokenParts;

		$expectedSignature = hash_hmac( 'sha256', $payloadPart, $signingKey, true );
		if ( ! hash_equals( $expectedSignature, self::base64UrlDecode( $signaturePart ) ) ) {
			throw InvalidTicketException::forReason( InvalidTicketException::REASON_SIGNATURE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is handled at its output boundary.
		}

		$decodedClaims = json_decode( self::base64UrlDecode( $payloadPart ), true, 512, JSON_THROW_ON_ERROR );
		if ( ! is_array( $decodedClaims ) ) {
			throw InvalidTicketException::forReason( InvalidTicketException::REASON_MALFORMED, 'payload is not a JSON object' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is handled at its output boundary.
		}

		/** @var array<string, mixed> $claims */
		$claims = $decodedClaims;
		$ticket = Ticket::fromClaims( $claims );

		if ( $ticket->issuedAt > $now + self::CLOCK_SKEW_SECONDS ) {
			throw InvalidTicketException::forReason( InvalidTicketException::REASON_NOT_YET_VALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is handled at its output boundary.
		}

		if ( $ticket->expiresAt < $now ) {
			throw InvalidTicketException::forReason( InvalidTicketException::REASON_EXPIRED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is handled at its output boundary.
		}

		if ( $ticket->expiresAt < $ticket->issuedAt || $ticket->expiresAt > $ticket->issuedAt + self::TICKET_TTL_SECONDS ) {
			throw InvalidTicketException::forReason( InvalidTicketException::REASON_MALFORMED, 'ticket lifetime exceeds maximum TTL' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is handled at its output boundary.
		}

		return $ticket;
	}

	private static function base64UrlEncode( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), [ '+' => '-', '/' => '_', '=' => '' ] ), '=' );
	}

	private static function base64UrlDecode( string $encoded ): string {
		$decoded = base64_decode( strtr( $encoded, [ '-' => '+', '_' => '/' ] ), true );

		return is_string( $decoded ) ? $decoded : '';
	}
}
