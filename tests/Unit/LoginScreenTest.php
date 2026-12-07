<?php

declare( strict_types=1 );

namespace PV\WpmsSso\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PV\WpmsSso\LoginScreen;
use PV\WpmsSso\SessionCheck;

final class LoginScreenTest extends TestCase {

	/** @dataProvider sessionCheckResults */
	public function testSessionCheckResultValidation( string $value, bool $expected ): void {
		self::assertSame( $expected, SessionCheck::isValidResult( $value ) );
	}

	/** @return array<string, array{string, bool}> */
	public static function sessionCheckResults(): array {
		return [
			'none'                 => [ 'none', true ],
			'valid hint token'     => [ str_repeat( '0a', 16 ), true ],
			'empty'                => [ '', false ],
			'short hex'            => [ 'abcdef', false ],
			'uppercase hex'        => [ str_repeat( '0A', 16 ), false ],
			'trailing newline'     => [ "none\n", false ],
			'script payload'       => [ '<script>alert(1)</script>', false ],
			'arbitrary token text' => [ 'yes', false ],
		];
	}

	public function testPreservedLoginPostParametersKeepValidatedSsoAndRedirectParams(): void {
		$hintToken   = str_repeat( 'ab', 16 );
		$destination = 'https://pearly.example.test/wp-admin/edit.php?post_type=page&paged=2';

		self::assertSame(
			[
				'pv_wpms_sso_checked' => $hintToken,
				'redirect_to'         => $destination,
			],
			LoginScreen::preservedLoginPostParameters(
				[
					'pv_wpms_sso_checked' => $hintToken,
					'redirect_to'         => $destination,
					'loggedout'           => 'true',
					'reauth'              => '1',
					'pv_wpms_sso_error'   => 'access_denied',
					'pv_wpms_sso'         => 'callback',
					'utm_source'          => 'email',
				],
				'https://pearly.example.test'
			)
		);
	}

	public function testPreservedLoginPostParametersAllowRelativeAndExtraAllowedRedirectHosts(): void {
		self::assertSame(
			[ 'redirect_to' => '/wp-admin/profile.php?updated=1' ],
			LoginScreen::preservedLoginPostParameters(
				[ 'redirect_to' => '/wp-admin/profile.php?updated=1' ],
				'https://pearly.example.test'
			)
		);

		self::assertSame(
			[ 'redirect_to' => 'https://app.example.test/dashboard' ],
			LoginScreen::preservedLoginPostParameters(
				[ 'redirect_to' => 'https://app.example.test/dashboard' ],
				'https://pearly.example.test',
				[ 'app.example.test' ]
			)
		);
	}

	/**
	 * @dataProvider rejectedRedirectTargets
	 */
	public function testPreservedLoginPostParametersRejectUnsafeTargetsAndMalformedValues( mixed $checked, mixed $redirectTo ): void {
		self::assertSame(
			[],
			LoginScreen::preservedLoginPostParameters(
				[
					'pv_wpms_sso_checked' => $checked,
					'redirect_to'         => $redirectTo,
				],
				'https://pearly.example.test'
			)
		);
	}

	/** @return array<string, array{mixed, mixed}> */
	public static function rejectedRedirectTargets(): array {
		return [
			'foreign host'           => [ '', 'https://evil.example.test/phish' ],
			'same host scheme-less'  => [ '', '//pearly.example.test/wp-admin/' ],
			'foreign protocol-rel'   => [ '', '//evil.example.test/phish' ],
			'javascript scheme'      => [ '', 'javascript:alert(1)' ],
			'query only'             => [ '', '?foo=bar' ],
			'non-string array input' => [ [ 'none' ], [ 'https://pearly.example.test/wp-admin/' ] ],
			'malformed checked flag' => [ 'invalid_value', '' ],
		];
	}

	/**
	 * @dataProvider queryAppendCases
	 * @param array<string, string> $parameters
	 */
	public function testAppendMissingQueryParametersPreservesExistingQueryStringsVerbatim(
		string $url,
		array $parameters,
		string $expected
	): void {
		self::assertSame( $expected, LoginScreen::appendMissingQueryParameters( $url, $parameters ) );
	}

	/** @return array<string, array{string, array<string, string>, string}> */
	public static function queryAppendCases(): array {
		$params = [
			'pv_wpms_sso_checked' => 'none',
			'redirect_to'         => 'https://pearly.example.test/wp-admin/edit.php?post_type=page&paged=2',
		];
		$encoded = 'pv_wpms_sso_checked=none&redirect_to=https%3A%2F%2Fpearly.example.test%2Fwp-admin%2Fedit.php%3Fpost_type%3Dpage%26paged%3D2';

		return [
			'plain url' => [
				'https://pearly.example.test/wp-login.php',
				$params,
				'https://pearly.example.test/wp-login.php?' . $encoded,
			],
			'trailing question mark from empty plugin key' => [
				'https://pearly.example.test/wp-login.php?',
				$params,
				'https://pearly.example.test/wp-login.php?' . $encoded,
			],
			'valueless plugin key preserved verbatim' => [
				'https://pearly.example.test/wp-login.php?pbhs_secret_key',
				$params,
				'https://pearly.example.test/wp-login.php?pbhs_secret_key&' . $encoded,
			],
			'dotted and array keys preserved without parse_str mangling' => [
				'https://pearly.example.test/wp-login.php?my.key=a%2Bb&arr[]=1&arr[]=2',
				$params,
				'https://pearly.example.test/wp-login.php?my.key=a%2Bb&arr[]=1&arr[]=2&' . $encoded,
			],
			'fragment kept at the end' => [
				'https://pearly.example.test/wp-login.php?pbhs_key=1#loginform',
				$params,
				'https://pearly.example.test/wp-login.php?pbhs_key=1&' . $encoded . '#loginform',
			],
			'does not overwrite redirect_to already set by another plugin' => [
				'https://pearly.example.test/wp-login.php?pbhs_key=1&redirect_to=https%3A%2F%2Fpearly.example.test%2Fcustom%2F',
				$params,
				'https://pearly.example.test/wp-login.php?pbhs_key=1&redirect_to=https%3A%2F%2Fpearly.example.test%2Fcustom%2F&pv_wpms_sso_checked=none',
			],
			'trailing ampersand does not double up' => [
				'https://pearly.example.test/wp-login.php?foo=1&',
				[ 'pv_wpms_sso_checked' => 'none' ],
				'https://pearly.example.test/wp-login.php?foo=1&pv_wpms_sso_checked=none',
			],
			'empty parameters leave url untouched including trailing question mark' => [
				'https://pearly.example.test/wp-login.php?',
				[],
				'https://pearly.example.test/wp-login.php?',
			],
			'all parameters already present leaves url untouched' => [
				'https://pearly.example.test/wp-login.php?pv_wpms_sso_checked=none&redirect_to=%2Fcustom#frag',
				$params,
				'https://pearly.example.test/wp-login.php?pv_wpms_sso_checked=none&redirect_to=%2Fcustom#frag',
			],
		];
	}
}
