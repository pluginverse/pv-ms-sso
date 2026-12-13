<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PV\MsSso\Settings;

final class SettingsTest extends TestCase {

	public function testDefaultsWhenNothingStored(): void {
		self::assertSame(
			[
				'enabled'       => true,
				'idp_blog_id'   => 0,
				'scope'         => Settings::SCOPE_SUPER_ADMINS,
				'button_label'  => '',
				'auto_sign_in'  => true,
			],
			Settings::mergeWithDefaults( [] )
		);
	}

	public function testValidValuesAreKept(): void {
		self::assertSame(
			[
				'enabled'       => false,
				'idp_blog_id'   => 7,
				'scope'         => Settings::SCOPE_SITE_MEMBERS,
				'button_label'  => 'Sign in with Acme',
				'auto_sign_in'  => false,
			],
			Settings::mergeWithDefaults( [
				'auto_sign_in'  => 0,
				'enabled'       => false,
				'idp_blog_id'   => 7,
				'scope'         => Settings::SCOPE_SITE_MEMBERS,
				'button_label'  => ' Sign in with Acme ',
			] )
		);
	}

	public function testUnknownScopeFallsBackToSuperAdmins(): void {
		self::assertSame(
			Settings::SCOPE_SUPER_ADMINS,
			Settings::mergeWithDefaults( [ 'scope' => 'administrators-of-everything' ] )['scope']
		);
	}

	public function testNonNumericScopeFallsBackToSuperAdmins(): void {
		self::assertSame(
			Settings::SCOPE_SUPER_ADMINS,
			Settings::mergeWithDefaults( [ 'scope' => 42 ] )['scope']
		);
	}

	public function testNegativeIdpBlogIdBecomesZero(): void {
		self::assertSame(
			0,
			Settings::mergeWithDefaults( [ 'idp_blog_id' => -3 ] )['idp_blog_id']
		);
	}

	public function testEnabledIsCoercedToBool(): void {
		self::assertFalse( Settings::mergeWithDefaults( [ 'enabled' => 0 ] )['enabled'] );
		self::assertTrue( Settings::mergeWithDefaults( [ 'enabled' => 'yes' ] )['enabled'] );
	}

	/**
	 * @dataProvider booleanStringProvider
	 * @param mixed $input
	 */
	public function testBooleanStringsFromEnvAreParsedSafely( $input, bool $expectedEnabled, bool $expectedAutoSignIn ): void {
		$merged = Settings::mergeWithDefaults( [
			'enabled'      => $input,
			'auto_sign_in' => $input,
		] );

		self::assertSame( $expectedEnabled, $merged['enabled'] );
		self::assertSame( $expectedAutoSignIn, $merged['auto_sign_in'] );
	}

	/** @return array<string, array{mixed, bool, bool}> */
	public static function booleanStringProvider(): array {
		return [
			'string false'   => [ 'false', false, false ],
			'string FALSE'   => [ 'FALSE', false, false ],
			'string off'     => [ 'off', false, false ],
			'string no'      => [ 'no', false, false ],
			'string 0'       => [ '0', false, false ],
			'empty string'   => [ '', false, false ],
			'string true'    => [ 'true', true, true ],
			'string on'      => [ 'on', true, true ],
			'string 1'       => [ '1', true, true ],
			'unrecognized'   => [ 'maybe', true, true ],
		];
	}
}
