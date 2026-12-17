<?php

declare( strict_types=1 );

namespace PV\MsSso;

use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function array_reverse;
use function array_shift;
use function array_unique;
use function array_values;
use function get_userdata;
use function in_array;
use function translate_user_role;
use function wp_roles;

/**
 * Turns the groups in a verified SAML assertion into WordPress roles on the
 * identity site, following the map a super admin configured (decision 0021).
 *
 * @phpstan-import-type RoleMap from SamlSettings
 */
final class RoleMapping {

	private const ROLE_WITHOUT_MAPPED_GROUP = 'subscriber';

	/**
	 * Pure: the roles of every mapped group the person is in, combined in map order.
	 *
	 * @param array<int, string> $groupNames
	 * @param RoleMap $roleMap
	 * @return list<string>
	 */
	public static function rolesForGroups( array $groupNames, array $roleMap ): array {
		$roles = [];
		foreach ( $roleMap as $mappedGroupName => $mappedRoles ) {
			// PHP turns numeric group names into integer keys.
			if ( in_array( (string) $mappedGroupName, $groupNames, true ) ) {
				$roles = [ ...$roles, ...$mappedRoles ];
			}
		}

		return array_values( array_unique( $roles ) );
	}

	/**
	 * Make the person's roles on the current (identity) site match the map.
	 * Runs on every SAML sign-in, so access follows the identity provider.
	 *
	 * An empty map leaves role management to WordPress. Super admins of this
	 * network are never changed, so a wrong map cannot lock everyone out. Without a mapped group
	 * the person is a Subscriber: keeping earlier roles would let someone who
	 * left their last group stay an administrator.
	 *
	 * @param array<int, string> $groupNames
	 * @param RoleMap $roleMap
	 */
	public static function apply( int $userId, array $groupNames, array $roleMap ): void {
		if ( [] === $roleMap || TrustPolicy::isSuperAdminOfNetwork( $userId, Settings::networkIdOfThisSite() ) ) {
			return;
		}

		$user = get_userdata( $userId );
		if ( false === $user ) {
			return;
		}

		$registeredRoles = wp_roles();
		$roles           = array_values(
			array_filter(
				self::rolesForGroups( $groupNames, $roleMap ),
				static fn ( string $roleName ): bool => $registeredRoles->is_role( $roleName )
			)
		);
		if ( [] === $roles && $registeredRoles->is_role( self::ROLE_WITHOUT_MAPPED_GROUP ) ) {
			$roles = [ self::ROLE_WITHOUT_MAPPED_GROUP ];
		}

		if ( array_values( $user->roles ) === $roles ) {
			return;
		}

		// set_role() removes every other role, or all for ''; add_role() then adds the rest in order.
		$user->set_role( array_shift( $roles ) ?? '' );
		foreach ( $roles as $additionalRole ) {
			$user->add_role( $additionalRole );
		}
	}

	/**
	 * Roles registered on the current site, least privileged first like the
	 * role choice on core's user screens. Roles are per site, so callers that
	 * mean the identity site switch to it first.
	 *
	 * @return array<string, string> role name => translated label
	 */
	public static function registeredRoles(): array {
		$roles = [];
		foreach ( array_reverse( wp_roles()->get_names(), true ) as $roleName => $roleLabel ) {
			$roles[ (string) $roleName ] = translate_user_role( $roleLabel );
		}

		return $roles;
	}

	/**
	 * Pure: mapped roles the site does not register. Sign-ins skip them.
	 *
	 * @param RoleMap $roleMap
	 * @param array<string, string> $registeredRoles role name => label
	 * @return list<string>
	 */
	public static function unregisteredRoles( array $roleMap, array $registeredRoles ): array {
		$mappedRoles = array_unique( array_merge( [], ...array_values( $roleMap ) ) );

		return array_values( array_diff( $mappedRoles, array_map( 'strval', array_keys( $registeredRoles ) ) ) );
	}
}
