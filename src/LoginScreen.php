<?php

declare( strict_types=1 );

namespace PV\MsSso;

use function add_filter;
use function add_query_arg;
use function apply_filters;
use function esc_attr;
use function esc_html;
use function esc_html_e;
use function esc_url;
use function esc_url_raw;
use function explode;
use function get_current_blog_id;
use function get_current_network_id;
use function get_network;
use function get_site_url;
use function implode;
use function is_numeric;
use function is_string;
use function ltrim;
use function plugins_url;
use function rawurldecode;
use function rawurlencode;
use function rest_url;
use function restore_current_blog;
use function sanitize_key;
use function sanitize_text_field;
use function sprintf;
use function str_ends_with;
use function strpos;
use function substr;
use function switch_to_blog;
use function wp_enqueue_script;
use function wp_enqueue_style;
use function wp_login_url;
use function wp_unslash;

/**
 * The client half users see: the "Sign in with {network}" button on
 * wp-login.php, the inline session probe that personalizes it ("Continue as
 * {name}" with avatar), and error notices for refused flows.
 */
final class LoginScreen {

	public const ERROR_PARAM         = 'pv_wpms_sso_error';
	public const STYLE_HANDLE        = 'pv-ms-sso-login';
	public const PROBE_SCRIPT_HANDLE = 'pv-ms-sso-login-probe';
	private const ASSET_VERSION      = '1';

	/**
	 * Hooked to login_form_login so site_url is filtered only while rendering
	 * wp-login.php's default login form, never on front-end or admin requests.
	 */
	public static function registerLoginPostUrlFilter(): void {
		if ( ! Settings::isEnabled() ) {
			return;
		}

		add_filter( 'site_url', [ self::class, 'filterLoginPostUrl' ], 20, 4 );
	}

	/**
	 * Keep SSO check state and validated redirect_to on wp-login.php's login_post
	 * form action so a failed POST preserves them without disturbing other
	 * plugins' query strings. Filter: site_url.
	 *
	 * Arguments stay untyped because other plugins filter site_url.
	 *
	 * @param mixed $url
	 * @param mixed $path
	 * @param mixed $scheme
	 * @param mixed $blogId
	 * @return mixed
	 */
	public static function filterLoginPostUrl( $url, $path = '', $scheme = null, $blogId = null ) {
		if ( ! is_string( $url ) || 'login_post' !== $scheme || ! is_string( $path ) || 'wp-login.php' !== ltrim( $path, '/' ) ) {
			return $url;
		}

		if ( null !== $blogId && 0 !== $blogId && '' !== $blogId && ( ! is_numeric( $blogId ) || get_current_blog_id() !== (int) $blogId ) ) {
			return $url;
		}

		$currentQuery = [
			SessionCheck::RESULT_PARAM => self::queryTextParam( SessionCheck::RESULT_PARAM ),
			'redirect_to'              => self::queryUrlParam( 'redirect_to' ),
		];

		$parameters = self::preservedLoginPostParameters(
			$currentQuery,
			get_site_url( get_current_blog_id() ),
			ClientFlow::extraAllowedHosts()
		);

		return self::appendMissingQueryParameters( $url, $parameters );
	}

	/**
	 * Pure: select the SSO/login query parameters safe to carry onto a
	 * login_post action URL. Never carries loggedout, reauth, or error flags.
	 *
	 * @param array<string, mixed> $query unslashed incoming GET parameters
	 * @param array<int, string>   $extraAllowedHosts
	 * @return array<string, string>
	 */
	public static function preservedLoginPostParameters( array $query, string $siteUrl, array $extraAllowedHosts = [] ): array {
		$preserved = [];

		$checkedResult = isset( $query[ SessionCheck::RESULT_PARAM ] ) && is_string( $query[ SessionCheck::RESULT_PARAM ] )
			? $query[ SessionCheck::RESULT_PARAM ]
			: '';
		if ( SessionCheck::isValidResult( $checkedResult ) ) {
			$preserved[ SessionCheck::RESULT_PARAM ] = $checkedResult;
		}

		$redirectTo = isset( $query['redirect_to'] ) && is_string( $query['redirect_to'] )
			? $query['redirect_to']
			: '';
		if ( '' !== $redirectTo && RedirectGuard::destinationAllowed( $redirectTo, $siteUrl, $extraAllowedHosts ) ) {
			$preserved['redirect_to'] = $redirectTo;
		}

		return $preserved;
	}

	/**
	 * Pure: append missing query parameters to $url without altering,
	 * re-parsing, or overwriting existing query parameters or fragments.
	 *
	 * @param array<string, string> $parameters
	 */
	public static function appendMissingQueryParameters( string $url, array $parameters ): string {
		if ( [] === $parameters ) {
			return $url;
		}

		$fragment    = '';
		$fragmentPos = strpos( $url, '#' );
		if ( false !== $fragmentPos ) {
			$fragment = substr( $url, $fragmentPos );
			$url      = substr( $url, 0, $fragmentPos );
		}

		$existingQuery = '';
		$queryPos      = strpos( $url, '?' );
		if ( false !== $queryPos ) {
			$baseUrl       = substr( $url, 0, $queryPos );
			$existingQuery = substr( $url, $queryPos + 1 );
		} else {
			$baseUrl = $url;
		}

		$existingKeys = [];
		if ( '' !== $existingQuery ) {
			foreach ( explode( '&', $existingQuery ) as $segment ) {
				if ( '' === $segment ) {
					continue;
				}
				$equalsPos = strpos( $segment, '=' );
				$rawKey    = false === $equalsPos ? $segment : substr( $segment, 0, $equalsPos );
				$existingKeys[ rawurldecode( $rawKey ) ] = true;
			}
		}

		$additions = [];
		foreach ( $parameters as $name => $value ) {
			if ( isset( $existingKeys[ $name ] ) ) {
				continue;
			}
			$additions[] = rawurlencode( $name ) . '=' . rawurlencode( $value );
		}

		if ( [] === $additions ) {
			return $url . $fragment;
		}

		$appendedQuery = implode( '&', $additions );
		if ( '' === $existingQuery ) {
			return $baseUrl . '?' . $appendedQuery . $fragment;
		}

		$separator = str_ends_with( $existingQuery, '&' ) ? '' : '&';

		return $baseUrl . '?' . $existingQuery . $separator . $appendedQuery . $fragment;
	}

	public static function enqueueAssets(): void {
		$visibility = self::visibilityState();
		if ( ! $visibility['network_sso_available'] && ! $visibility['saml_available'] ) {
			return;
		}

		wp_enqueue_style(
			self::STYLE_HANDLE,
			plugins_url( 'assets/css/login.css', PLUGIN_FILE ),
			[],
			self::ASSET_VERSION
		);

		if ( $visibility['network_sso_available'] && null === $visibility['session_hint'] ) {
			wp_enqueue_script(
				self::PROBE_SCRIPT_HANDLE,
				plugins_url( 'assets/js/login-probe.js', PLUGIN_FILE ),
				[],
				self::ASSET_VERSION,
				true
			);
		}
	}

	public static function render(): void {
		$visibility          = self::visibilityState();
		$networkSsoAvailable = $visibility['network_sso_available'];
		$samlAvailable       = $visibility['saml_available'];
		$sessionHint         = $visibility['session_hint'];

		if ( ! $networkSsoAvailable && ! $samlAvailable ) {
			return;
		}

		$startUrl      = '';
		$signedInLabel = '';
		$buttonLabel   = '';

		if ( $networkSsoAvailable ) {
			$startUrl = add_query_arg(
				[
					ClientFlow::QUERY_PARAM => ClientFlow::ACTION_START,
					'redirect_to'           => self::currentRedirectTo(),
				],
				wp_login_url()
			);

			$signedInLabel = sprintf(
				/* translators: %s: user display name. */
				__( 'Continue as %s', 'pv-ms-sso' ),
				'%s'
			);

			if ( null === $sessionHint ) {
				$network     = get_network( get_current_network_id() );
				$networkName = null === $network ? '' : (string) $network->site_name;
				$customLabel = self::customLabel();

				/** Filter the SSO button label; default "Sign in with {network name}". */
				$buttonLabel = (string) apply_filters(
					'pv_ms_sso/button_label',
					'' !== $customLabel
						? $customLabel
						: sprintf(
							/* translators: %s: network name. */
							__( 'Sign in with %s', 'pv-ms-sso' ),
							$networkName
						),
					$networkName
				);
			}
		}

		/**
		 * Filter whether the SSO buttons and divider use the dark palette.
		 *
		 * @param bool $darkMode Whether to use the dark palette. Default false.
		 * @param int  $blogId   Current site ID.
		 */
		$darkMode = apply_filters( 'pv_ms_sso/dark_mode', false, get_current_blog_id() );
		?>
		<div id="pv-ms-sso" class="<?php echo esc_attr( true === $darkMode ? 'pv-ms-sso pv-ms-sso-dark' : 'pv-ms-sso' ); ?>">
			<div class="pv-ms-sso-separator" role="separator"><span><?php esc_html_e( 'or', 'pv-ms-sso' ); ?></span></div>
			<div class="pv-ms-sso-buttons">
				<?php if ( $networkSsoAvailable && null !== $sessionHint ) : ?>
					<a id="pv-ms-sso-button" class="button pv-ms-sso-button pv-ms-sso-authenticated" href="<?php echo esc_url( $startUrl ); ?>">
						<?php if ( '' !== $sessionHint['avatar_url'] ) : ?>
							<img class="pv-ms-sso-avatar" src="<?php echo esc_url( $sessionHint['avatar_url'] ); ?>" alt="" />
						<?php endif; ?>
						<span class="pv-ms-sso-label"><?php echo esc_html( sprintf( $signedInLabel, $sessionHint['display_name'] ) ); ?></span>
					</a>
				<?php elseif ( $networkSsoAvailable ) : ?>
					<a id="pv-ms-sso-button" class="button pv-ms-sso-button" href="<?php echo esc_url( $startUrl ); ?>"
						data-probe-url="<?php echo esc_url( self::sessionProbeUrl() ); ?>"
						data-signed-in-label="<?php echo esc_attr( $signedInLabel ); ?>">
						<span class="pv-ms-sso-label"><?php echo esc_html( $buttonLabel ); ?></span>
					</a>
				<?php endif; ?>
				<?php if ( $samlAvailable ) : ?>
					<a id="pv-ms-sso-saml-button" class="button pv-ms-sso-button pv-ms-sso-saml" href="<?php echo esc_url( SamlFlow::startUrl() ); ?>">
						<span class="pv-ms-sso-label"><?php echo esc_html( self::samlButtonLabel() ); ?></span>
					</a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * @return array{network_sso_available: bool, saml_available: bool, session_hint: array{display_name: string, avatar_url: string}|null}
	 */
	private static function visibilityState(): array {
		if ( ! self::isDefaultLoginForm() ) {
			return [
				'network_sso_available' => false,
				'saml_available'        => false,
				'session_hint'          => null,
			];
		}

		// With the session check on (decision 0012) the network button exists
		// only when the identity site just vouched for a session in scope.
		$sessionCheckEnabled = SessionCheck::enabledForThisSite();
		$sessionHint         = $sessionCheckEnabled ? SessionCheck::hint( self::queryTextParam( SessionCheck::RESULT_PARAM ) ) : null;
		$networkSsoAvailable = ClientFlow::ssoAvailableForThisSite() && ( ! $sessionCheckEnabled || null !== $sessionHint );
		$samlAvailable       = SamlFlow::samlButtonAvailableForThisSite();

		return [
			'network_sso_available' => $networkSsoAvailable,
			'saml_available'        => $samlAvailable,
			'session_hint'          => $sessionHint,
		];
	}

	private static function samlButtonLabel(): string {
		$idpBlogId    = ClientFlow::idpBlogIdForThisSite();
		$idpSite      = get_blog_details( $idpBlogId );
		$idpNetworkId = $idpSite instanceof \WP_Site ? (int) $idpSite->site_id : 0;

		$samlSettings = SamlSettings::forNetwork( $idpNetworkId );

		return '' !== $samlSettings['button_label']
			? $samlSettings['button_label']
			: __( 'Sign in with OneLogin', 'pv-ms-sso' );
	}

	/**
	 * Show a readable notice when an SSO flow was refused, instead of a bare
	 * login form with no explanation. Filter: login_message.
	 *
	 * @param string $message core-provided message HTML
	 * @return string
	 */
	public static function filterLoginMessage( $message ): string {
		$errorCode = sanitize_key( self::queryTextParam( self::ERROR_PARAM ) );

		if ( '' === $errorCode ) {
			return $message;
		}

		$errorMessage = self::errorMessageForCode( $errorCode );
		if ( null === $errorMessage ) {
			return $message;
		}

		return '<div class="notice notice-error notice-alt"><p>' . esc_html( $errorMessage ) . '</p></div>' . $message;
	}

	private static function isDefaultLoginForm(): bool {
		$action = sanitize_key( self::queryTextParam( 'action' ) );

		return in_array( $action, [ '', 'login', 'loggedout' ], true );
	}

	private static function customLabel(): string {
		$settings = Settings::forNetwork( get_current_network_id() );

		return $settings['button_label'];
	}

	private static function currentRedirectTo(): string {
		// Validated again at start; sanitized here for URL context.
		return self::queryUrlParam( 'redirect_to' );
	}

	private static function queryTextParam( string $paramName ): string {
		// Anonymous GET renders of wp-login.php cannot carry a WordPress nonce;
		// values are matched against fixed allowlists or validated hint token patterns.
		if ( ! isset( $_GET[ $paramName ] ) || ! is_string( $_GET[ $paramName ] ) ) {
			return '';
		}

		return sanitize_text_field( wp_unslash( $_GET[ $paramName ] ) );
	}

	private static function queryUrlParam( string $paramName ): string {
		// Anonymous GET renders of wp-login.php cannot carry a WordPress nonce;
		// redirect_to is validated through RedirectGuard and escaped on output.
		if ( ! isset( $_GET[ $paramName ] ) || ! is_string( $_GET[ $paramName ] ) ) {
			return '';
		}

		return esc_url_raw( wp_unslash( $_GET[ $paramName ] ) );
	}

	private static function sessionProbeUrl(): string {
		$clientBlogId = get_current_blog_id();
		$idpBlogId    = ClientFlow::idpBlogIdForThisSite();

		switch_to_blog( $idpBlogId );
		$probeUrl = add_query_arg(
			[ 'client_blog_id' => $clientBlogId ],
			rest_url( AuthorizeEndpoint::REST_NAMESPACE . SessionEndpoint::ROUTE )
		);
		restore_current_blog();

		return $probeUrl;
	}

	private static function errorMessageForCode( string $errorCode ): ?string {
		return match ( $errorCode ) {
			AuthorizeEndpoint::ERROR_UNTRUSTED_CLIENT => __(
				'This site is not configured to use network single sign-on. Contact the network administrator.',
				'pv-ms-sso'
			),
			AuthorizeEndpoint::ERROR_ACCESS_DENIED, ClientFlow::ERROR_NOT_ALLOWED => __(
				'Your account is not allowed to use network single sign-on for this site.',
				'pv-ms-sso'
			),
			ClientFlow::ERROR_INVALID_STATE => __(
				'The single sign-on attempt timed out or was already used. Try again.',
				'pv-ms-sso'
			),
			ClientFlow::ERROR_INVALID_TICKET => __(
				'The single sign-on response was invalid or expired. Try again.',
				'pv-ms-sso'
			),
			ClientFlow::ERROR_REPLAYED_TICKET => __(
				'The single sign-on response was already used. Start again.',
				'pv-ms-sso'
			),
			SamlProvider::ERROR_INVALID_RESPONSE => __(
				'The single sign-on response from the identity provider was invalid or expired. Try again.',
				'pv-ms-sso'
			),
			SamlProvider::ERROR_UNKNOWN_USER => __(
				'No account matches your identity-provider sign-in. Contact the network administrator.',
				'pv-ms-sso'
			),
			default => null,
		};
	}
}
