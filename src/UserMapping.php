<?php

declare( strict_types=1 );

namespace PV\MsSso;

use function array_filter;
use function array_map;
use function array_values;
use function get_user_by;
use function sanitize_user;
use function str_contains;
use function strcasecmp;
use function username_exists;
use function wp_generate_password;
use function wp_insert_user;

/**
 * Maps a validated SAML assertion to a WordPress user (decision 0007):
 * exact email match first; provisioning only when the network opted in,
 * and only ever as a Subscriber (decision 0020).
 */
final class UserMapping {

	private const EMAIL_ATTRIBUTE_NAMES = [
		'email',
		'mail',
		'user.email',
		'urn:oid:0.9.2342.19200300.100.1.3',
	];

	private const DISPLAY_NAME_ATTRIBUTE_NAMES = [ 'displayname' ];
	private const FIRST_NAME_ATTRIBUTE_NAMES   = [ 'firstname', 'givenname', 'urn:oid:2.5.4.42' ];
	private const LAST_NAME_ATTRIBUTE_NAMES    = [ 'lastname', 'surname', 'sn', 'urn:oid:2.5.4.4' ];

	/**
	 * @param array<string, array<int, string>> $attributes
	 */
	public static function emailAddressFromAssertion( ?string $nameId, array $attributes ): string {
		if ( null !== $nameId && str_contains( $nameId, '@' ) ) {
			return trim( $nameId );
		}

		foreach ( self::EMAIL_ATTRIBUTE_NAMES as $attributeName ) {
			$candidate = self::firstAttributeValue( $attributes, $attributeName );
			if ( '' !== $candidate && str_contains( $candidate, '@' ) ) {
				return $candidate;
			}
		}

		return '';
	}

	public static function findExistingUserIdByEmail( string $emailAddress ): int {
		$existingUser = get_user_by( 'email', $emailAddress );

		return false === $existingUser ? 0 : (int) $existingUser->ID;
	}

	/**
	 * Provision a network user from the assertion. The IdP's assertion counts
	 * as email verification; the local password is random and uncommunicated,
	 * so SSO remains the only way in.
	 *
	 * Every account is created as a Subscriber on the current (identity) site.
	 * Higher roles come from the group map (RoleMapping) or are granted by hand.
	 *
	 * @param array<string, array<int, string>> $attributes
	 * @return int user ID, 0 on failure
	 */
	public static function provisionUser( string $emailAddress, array $attributes ): int {
		[ $localPart ] = explode( '@', $emailAddress, 2 );
		$baseUsername  = sanitize_user( $localPart, true );

		if ( '' === $baseUsername ) {
			return 0;
		}

		$username = $baseUsername;
		$suffix   = 1;
		// Super admins are listed by login name, so an unused listed name is taken too.
		while ( username_exists( $username ) || TrustPolicy::isSuperAdminLogin( $username ) ) {
			$username = $baseUsername . '-' . $suffix;
			$suffix++;
		}

		$userId = wp_insert_user(
			[
				'user_login'   => $username,
				'user_email'   => $emailAddress,
				'user_pass'    => wp_generate_password( 64 ),
				'display_name' => self::displayNameFromAttributes( $attributes, $baseUsername ),
				'first_name'   => self::firstAttributeValue( $attributes, ...self::FIRST_NAME_ATTRIBUTE_NAMES ),
				'last_name'    => self::firstAttributeValue( $attributes, ...self::LAST_NAME_ATTRIBUTE_NAMES ),
				'role'         => 'subscriber',
			]
		);

		return is_int( $userId ) ? $userId : 0;
	}

	/**
	 * @param array<string, array<int, string>> $attributes
	 */
	private static function displayNameFromAttributes( array $attributes, string $fallback ): string {
		foreach ( self::DISPLAY_NAME_ATTRIBUTE_NAMES as $attributeName ) {
			$displayName = self::firstAttributeValue( $attributes, $attributeName );
			if ( '' !== $displayName ) {
				return $displayName;
			}
		}

		$firstName = self::firstAttributeValue( $attributes, ...self::FIRST_NAME_ATTRIBUTE_NAMES );
		$lastName  = self::firstAttributeValue( $attributes, ...self::LAST_NAME_ATTRIBUTE_NAMES );

		if ( '' !== $firstName && '' !== $lastName ) {
			return $firstName . ' ' . $lastName;
		}

		return $fallback;
	}

	/**
	 * All non-empty values of one attribute. Identity providers send names such
	 * as "displayName" or "Email", so names match in any capitalization. Values
	 * under the exact name come first.
	 *
	 * @param array<string, array<int, string>> $attributes
	 * @return list<string>
	 */
	public static function attributeValues( array $attributes, string $attributeName ): array {
		$values = $attributes[ $attributeName ] ?? [];
		foreach ( $attributes as $sentName => $sentValues ) {
			if ( $attributeName !== (string) $sentName && 0 === strcasecmp( $attributeName, (string) $sentName ) ) {
				$values = [ ...$values, ...$sentValues ];
			}
		}

		return array_values( array_filter( array_map( 'trim', $values ), static fn ( string $value ): bool => '' !== $value ) );
	}

	/**
	 * @param array<string, array<int, string>> $attributes
	 * @param string ...$attributeNames lowercase names, in order of preference
	 */
	private static function firstAttributeValue( array $attributes, string ...$attributeNames ): string {
		foreach ( $attributeNames as $attributeName ) {
			$values = self::attributeValues( $attributes, $attributeName );
			if ( [] !== $values ) {
				return $values[0];
			}
		}

		return '';
	}
}
