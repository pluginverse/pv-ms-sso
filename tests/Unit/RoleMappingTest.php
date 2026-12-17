<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PV\MsSso\RoleMapping;

final class RoleMappingTest extends TestCase {

	private const ROLE_MAP = [
		'Technical Support' => [ 'editor', 'dns_manager' ],
		'SEO'               => [ 'editor', 'seo_manager' ],
		'Editors'           => [ 'editor' ],
		'1042'              => [ 'author' ],
	];

	/**
	 * @dataProvider groupProvider
	 * @param array<int, string> $groupNames
	 * @param array<int, string> $expectedRoles
	 */
	public function testCombinesTheRolesOfEveryMappedGroup( array $groupNames, array $expectedRoles ): void {
		self::assertSame( $expectedRoles, RoleMapping::rolesForGroups( $groupNames, self::ROLE_MAP ) );
	}

	/** @return array<string, array{array<int, string>, array<int, string>}> */
	public static function groupProvider(): array {
		return [
			'one group, one role'                => [ [ 'Editors' ], [ 'editor' ] ],
			'one group, several roles'           => [ [ 'Technical Support' ], [ 'editor', 'dns_manager' ] ],
			'several groups, shared role once'   => [ [ 'SEO', 'Technical Support' ], [ 'editor', 'dns_manager', 'seo_manager' ] ],
			'unmapped groups are ignored'        => [ [ 'All Staff', 'Editors' ], [ 'editor' ] ],
			'group value that is a number'       => [ [ '1042' ], [ 'author' ] ],
			'different capitals do not match'    => [ [ 'editors', 'TECHNICAL SUPPORT' ], [] ],
			'part of a group name does not match' => [ [ 'Editors;SEO' ], [] ],
			'no groups'                          => [ [], [] ],
		];
	}
}
