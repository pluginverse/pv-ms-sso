<?php

declare( strict_types=1 );

namespace PV\MsSso\Tests\Behavior;

use Behat\Behat\Context\Context;
use Behat\Hook\BeforeScenario;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\When;
use Behat\Step\Then;
use PHPUnit\Framework\Assert;
use PV\MsSso\AuthorizeEndpoint;
use PV\MsSso\ClientFlow;
use PV\MsSso\LocalSessionBridge;
use PV\MsSso\Tests\Support\JourneyFixture;
use WP_Error;
use WP_REST_Request;

final class JourneyContext implements Context {

	private JourneyFixture $fixture;
	private int $hubUserId = 0;
	private string $callbackUrl = '';
	private string $samlPrivateKey;
	private string $samlCertificate;
	/** @var array{user_id:int,redirect_to:string}|WP_Error */
	private array|WP_Error $bridgeResult;

	#[BeforeScenario]
	public function prepare(): void {
		$this->fixture = new JourneyFixture();
		$this->fixture->setUp();
	}

	#[AfterScenario]
	public function cleanup(): void {
		$this->fixture->tearDown();
	}

	#[Given('both networks trust the same identity site')]
	public function sharedHub(): void {
		Assert::assertNotSame( get_site( $this->fixture->sites['Northcoast'] )->site_id, get_site( $this->fixture->sites['Ridgeview'] )->site_id );
	}

	#[Given(':person has roles on :first and :second')]
	public function memberships( string $person, string $first, string $second ): void {
		$this->oneMembership( $person, $first );
		$this->oneMembership( $person, $second );
	}

	#[Given(':person has a role only on :site')]
	public function oneMembership( string $person, string $site ): void {
		add_user_to_blog( $this->fixture->sites[ $site ], $this->fixture->users[ $person ], 'editor' );
	}

	#[Given(":person is a super admin of :site's network only")]
	public function superAdminOfOneNetwork( string $person, string $site ): void {
		$adminNetworkId  = (int) get_site( $this->fixture->sites[ $site ] )->site_id;
		$superAdminLogin = get_userdata( $this->fixture->users[ $person ] )->user_login;
		foreach ( get_networks( [ 'fields' => 'ids' ] ) as $networkId ) {
			update_network_option( (int) $networkId, 'site_admins', (int) $networkId === $adminNetworkId ? [ $superAdminLogin ] : [] );
		}
	}

	#[Given(':person has been marked as spam')]
	public function markedAsSpam( string $person ): void {
		wp_update_user( [ 'ID' => $this->fixture->users[ $person ], 'spam' => '1' ] );
	}

	#[Given(':person has a hub session')]
	#[Given(':person already has a hub session')]
	public function hubSession( string $person ): void {
		$this->hubUserId = $this->fixture->users[ $person ];
	}

	#[Given(':person completed local sign-in on Northcoast')]
	#[When(':person completes local sign-in on Northcoast')]
	public function localLogin( string $person ): void {
		$this->bridge( $person, true );
	}

	#[When(':person signs in locally on Northcoast')]
	public function localLoginWithoutHandOff( string $person ): void {
		$userId = $this->fixture->users[ $person ];
		$this->fixture->enter( 'Northcoast', $userId );
		$this->callbackUrl = (string) apply_filters( 'login_redirect', admin_url(), '', get_userdata( $userId ) );
	}

	#[Then(':person stays on :site')]
	public function staysOnSite( string $person, string $site ): void {
		Assert::assertSame( get_site_url( $this->fixture->sites[ $site ] ) . '/wp-admin/', $this->callbackUrl );
	}

	#[Given(':person has not completed the second factor on Northcoast')]
	public function unfinishedLogin( string $person ): void {
		$this->fixture->enter( 'Northcoast', 0 );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	}

	#[When(':person tries to establish the hub session')]
	public function tryUnfinishedLogin( string $person ): void {
		$this->bridge( $person, false );
	}

	private function bridge( string $person, bool $completed ): void {
		$userId    = $this->fixture->users[ $person ];
		$returnTo  = get_site_url( $this->fixture->sites['Northcoast'] ) . '/wp-admin/';
		$initToken = LocalSessionBridge::issueInitToken( $this->fixture->sites['Northcoast'], $this->fixture->sites['Hub'], $userId, $returnTo );

		$this->fixture->enter( 'Northcoast', $completed ? $userId : 0 );
		if ( $completed ) {
			$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $userId, time() + 3600, 'logged_in' );
			$redirect                    = apply_filters( 'login_redirect', $returnTo, '', get_userdata( $userId ) );
			Assert::assertStringContainsString( 'bridge_start', $redirect, 'A completed local login must start the hub hand-off.' );
			parse_str( (string) parse_url( (string) $redirect, PHP_URL_QUERY ), $arguments );
			Assert::assertArrayHasKey( 'init', $arguments );
			$initToken = (string) $arguments['init'];
		}
		$this->fixture->enter( 'Hub', $this->hubUserId );
		$transaction = LocalSessionBridge::beginFromInitToken( $initToken );
		Assert::assertIsArray( $transaction );
		$this->fixture->enter( 'Northcoast', $completed ? $userId : 0 );
		$proved = LocalSessionBridge::prove( $this->fixture->sites['Hub'], $transaction['challenge'] );
		if ( is_wp_error( $proved ) ) {
			$this->bridgeResult = $proved;
			return;
		}
		$this->fixture->enter( 'Hub', $this->hubUserId );
		$this->bridgeResult = LocalSessionBridge::complete( $proved['state'], $transaction['cookie_value'], $proved['proof'] );
		if ( is_array( $this->bridgeResult ) ) {
			$this->hubUserId = $this->bridgeResult['user_id'];
		}
	}

	#[When(':person requests single sign-on to :site')]
	#[Given(':person has started single sign-on to :site')]
	public function requestSso( string $person, string $site, bool $silent = false ): void {
		$this->fixture->enter( 'Hub', $this->hubUserId );
		$request = new WP_REST_Request( 'GET', '/pv-wpms-sso/v1/authorize' );
		$request->set_param( 'client_blog_id', $this->fixture->sites[ $site ] );
		$request->set_param( 'state', 'bdd-state' );
		if ( $silent ) {
			$request->set_param( 'prompt', 'none' );
		}
		$this->callbackUrl = AuthorizeEndpoint::handleRequest( $request )->get_headers()['Location'];
	}

	#[When('the :site login page checks the identity session')]
	public function sessionCheck( string $site ): void {
		$this->requestSso( '', $site, true );
	}

	#[Then(':site offers no single sign-on')]
	public function noSingleSignOn( string $site ): void {
		Assert::assertStringStartsWith( get_site_url( $this->fixture->sites[ $site ] ) . '/wp-login.php?', $this->callbackUrl );
		Assert::assertStringContainsString( 'error=no_session', $this->callbackUrl );
		Assert::assertStringNotContainsString( 'ticket=', $this->callbackUrl );
	}


    #[Given('OneLogin is configured without automatic provisioning')]
    public function configureOneLogin(): void {
        $this->fixture->enter( 'Hub' );
        [ $this->samlPrivateKey, $this->samlCertificate, $certificateBody ] = \PV\MsSso\Tests\Support\SignedSamlResponse::generateKeyPair();
        \PV\MsSso\SamlSettings::save( get_current_network_id(), [ 'enabled' => true, 'idp_entity_id' => 'https://idp.example.test/metadata', 'idp_sso_url' => 'https://idp.example.test/sso', 'idp_x509cert' => $certificateBody, 'auto_provision' => false ] );
    }

    #[When(':person requests OneLogin sign-in to :site')]
    public function oneLogin( string $person, string $site ): void {
        $this->signInThroughOneLogin( $person, $this->fixture->sites[ $site ], [] );
    }

    /** @param array<int, array{string, array<int, string>}> $attributes */
    private function signInThroughOneLogin( string $person, ?int $clientBlogId, array $attributes ): void {
        $this->fixture->enter( 'Hub' );
        $started = \PV\MsSso\SamlProvider::startRequest( $clientBlogId, 'bdd-state' );
        parse_str( (string) parse_url( $started['redirect_url'], PHP_URL_QUERY ), $arguments );
        $xml = gzinflate( base64_decode( $arguments['SAMLRequest'] ) );
        Assert::assertSame( 1, preg_match( '/ID="([^"]+)"/', $xml, $matches ) );
        $signedResponse = \PV\MsSso\Tests\Support\SignedSamlResponse::build( $matches[1], strtolower( $person ) . '@example.test', $this->samlPrivateKey, $this->samlCertificate, null, $attributes );
        $result = \PV\MsSso\SamlProvider::processSamlResponse( $signedResponse, $started['cookie_value'] );
        $this->callbackUrl = $result['redirect_url'];
    }

    #[Given('the OneLogin group :group gives the roles :roles')]
    public function mapOneLoginGroup( string $group, string $roles ): void {
        $this->fixture->enter( 'Hub' );
        \PV\MsSso\SamlSettings::save( get_current_network_id(), [ 'role_map' => [ $group => explode( ', ', $roles ) ] ] );
    }

    #[Given(':person has the role :role on the identity site')]
    public function giveIdentitySiteRole( string $person, string $role ): void {
        $this->fixture->enter( 'Hub' );
        ( new \WP_User( $this->fixture->users[ $person ] ) )->set_role( $role );
    }

    #[When(':person signs in through OneLogin as a member of :group')]
    public function oneLoginAsGroupMember( string $person, string $group ): void {
        $this->signInThroughOneLogin( $person, null, [ [ 'groups', [ $group ] ] ] );
    }

    #[Then(':person has exactly the roles :roles on the identity site')]
    public function hasIdentitySiteRoles( string $person, string $roles ): void {
        $this->fixture->enter( 'Hub' );
        Assert::assertSame( explode( ', ', $roles ), array_values( ( new \WP_User( $this->fixture->users[ $person ] ) )->roles ) );
    }

    #[Then('the unknown account is refused')]
    public function unknownAccount(): void {
        Assert::assertStringContainsString( 'saml_unknown_user', $this->callbackUrl );
        Assert::assertFalse( get_user_by( 'email', 'unknown@example.test' ) );
    }

	#[Then(':person receives access to :site')]
	public function permitted( string $person, string $site ): void {
		parse_str( (string) parse_url( $this->callbackUrl, PHP_URL_QUERY ), $arguments );
		Assert::assertArrayHasKey( 'ticket', $arguments, $this->callbackUrl );
		$this->fixture->enter( $site );
		$ticket = ClientFlow::verifyAndConsumeTicket( $arguments['ticket'], 'bdd-state' );
		Assert::assertNotInstanceOf( WP_Error::class, $ticket );
		Assert::assertSame( $this->fixture->users[ $person ], $ticket->userId );
	}

	#[Then(':site refuses access')]
	public function denied( string $site ): void {
		Assert::assertStringContainsString( 'error=access_denied', $this->callbackUrl );
		Assert::assertStringStartsWith( get_site_url( $this->fixture->sites[ $site ] ), $this->callbackUrl );
	}

	#[When(':person loses their :site role before returning')]
	public function revoke( string $person, string $site ): void {
		remove_user_from_blog( $this->fixture->users[ $person ], $this->fixture->sites[ $site ] );
	}

	#[Then(':site refuses the issued sign-in')]
	public function revoked( string $site ): void {
		parse_str( (string) parse_url( $this->callbackUrl, PHP_URL_QUERY ), $arguments );
		Assert::assertArrayHasKey( 'ticket', $arguments );
		$this->fixture->enter( $site );
		$ticket = ClientFlow::verifyAndConsumeTicket( $arguments['ticket'], 'bdd-state' );
		Assert::assertInstanceOf( WP_Error::class, $ticket );
		Assert::assertSame( ClientFlow::ERROR_NOT_ALLOWED, $ticket->get_error_code() );
	}

	#[Then('the hub session is refused')]
	public function refusedHub(): void {
		Assert::assertInstanceOf( WP_Error::class, $this->bridgeResult );
	}

	#[Then(':person keeps the hub session')]
	public function sameIdentity( string $person ): void {
		Assert::assertSame( $this->fixture->users[ $person ], $this->hubUserId );
	}
}
