<?php

declare( strict_types=1 );

namespace PV\MsSso;

use function absint;
use function add_action;
use function add_query_arg;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_unique;
use function array_values;
use function check_admin_referer;
use function current_user_can;
use function esc_attr;
use function esc_html;
use function esc_html__;
use function esc_html_e;
use function esc_textarea;
use function esc_url;
use function esc_url_raw;
use function get_blog_details;
use function get_current_network_id;
use function get_current_user_id;
use function get_site_url;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function map_deep;
use function network_admin_url;
use function plugins_url;
use function printf;
use function rest_url;
use function restore_current_blog;
use function sanitize_key;
use function sanitize_text_field;
use function sanitize_textarea_field;
use function sprintf;
use function switch_to_blog;
use function trim;
use function wp_enqueue_script;
use function wp_unslash;
use WP_Site;

/**
 * Network admin settings screen: Settings → SSO (settings.php submenu).
 * Server-rendered form: enable/disable, IdP site (root or designated),
 * scope, button label, key rotation, and the SAML application with its
 * group-to-role map.
 *
 * @phpstan-import-type SamlSettingsShape from SamlSettings
 * @phpstan-type Notice array{type: string, message: string, unsaved_saml_settings?: SamlSettingsShape}
 */
final class SettingsPage {

	public const MENU_SLUG      = 'pv-ms-sso';
	public const CAPABILITY     = 'manage_network_options';
	public const SCRIPT_HANDLE  = 'pv-ms-sso-settings';
	private const NONCE_ACTION  = 'pv_wpms_sso_settings';
	private const ASSET_VERSION = '2';

	public static function register(): void {
		if ( Settings::SOURCE_FILTER === Settings::filterSourceForNetwork( get_current_network_id() ) ) {
			return;
		}

		$pageHook = add_submenu_page(
			'settings.php',
			__( 'Network Single Sign-On', 'pv-ms-sso' ),
			__( 'SSO', 'pv-ms-sso' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			[ self::class, 'render' ]
		);

		if ( false !== $pageHook ) {
			add_action( 'load-' . $pageHook, [ self::class, 'registerAssetsHook' ] );
		}
	}

	public static function registerAssetsHook(): void {
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueueAssets' ] );
	}

	public static function enqueueAssets(): void {
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'assets/js/settings-page.js', PLUGIN_FILE ),
			[],
			self::ASSET_VERSION,
			true
		);
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage network single sign-on settings.', 'pv-ms-sso' ) );
		}

		$networkId = get_current_network_id();

		$notice        = null;
		$requestMethod = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
			? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) )
			: '';
		if ( 'post' === $requestMethod ) {
			$notice = self::handlePost( $networkId );
		}

		$resolvedSettings = Settings::resolveForNetwork( $networkId );
		if ( $resolvedSettings['filtered'] ) {
			self::renderCodeManagedHtml( $resolvedSettings['source'], $notice );

			return;
		}

		$settings            = $resolvedSettings['settings'];
		$idpBlogId           = Settings::resolveIdpBlogIdFromConfigured( $networkId, $settings['idp_blog_id'] );
		$idpNetworkId        = self::networkIdForBlog( $idpBlogId, $networkId );
		$canManageIdpNetwork = $idpNetworkId === $networkId || TrustPolicy::isSuperAdminOfNetwork( get_current_user_id(), $idpNetworkId );
		$idpSiteUrl          = get_site_url( $idpBlogId );
		$resolvedKey         = KeyStore::resolveForBlog( $idpBlogId );
		$fingerprint         = KeyStore::fingerprint( $resolvedKey['key'] );

		self::renderHtml( $networkId, $settings, $idpSiteUrl, $fingerprint, $resolvedKey['source'], $canManageIdpNetwork, $notice );
		self::renderSamlSection( $idpBlogId, $canManageIdpNetwork, $notice );
	}

	/**
	 * @param 'filter'|'invalid_filter'|'database' $settingsSource
	 * @param Notice|null $notice
	 */
	private static function renderCodeManagedHtml( string $settingsSource, ?array $notice ): void {
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Network Single Sign-On', 'pv-ms-sso' ); ?></h1>

			<?php if ( null !== $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>

			<?php if ( Settings::SOURCE_INVALID_FILTER === $settingsSource ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'Network single sign-on is disabled because the pv_ms_sso/settings filter returned an invalid value.', 'pv-ms-sso' ); ?></p></div>
			<?php else : ?>
				<p><?php esc_html_e( 'Network single sign-on settings are configured in code.', 'pv-ms-sso' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * @param array{enabled: bool, idp_blog_id: int, scope: string, button_label: string, auto_sign_in: bool} $settings
	 * @param 'filter'|'invalid_filter'|'constant'|'database' $keySource
	 * @param Notice|null $notice
	 */
	private static function renderHtml(
		int $networkId,
		array $settings,
		string $idpSiteUrl,
		string $keyFingerprint,
		string $keySource,
		bool $canManageIdpNetwork,
		?array $notice
	): void {
		$formUrl = add_query_arg( 'page', self::MENU_SLUG, network_admin_url( 'settings.php' ) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Network Single Sign-On', 'pv-ms-sso' ); ?></h1>

			<?php if ( null !== $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>

			<p>
				<?php
				printf(
					/* translators: %s: site URL of the identity site. */
					esc_html__( 'Login screens of this network\'s sites ask the identity site %s whether the visitor already has a session there. Visitors who do, and who may enter the site, are signed in; everyone else sees the normal login form.', 'pv-ms-sso' ),
					'<code>' . esc_html( $idpSiteUrl ) . '</code>'
				);
				?>
			</p>

			<form method="post" action="<?php echo esc_url( $formUrl ); ?>">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<input type="hidden" name="action" value="save_settings" />

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable single sign-on', 'pv-ms-sso' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="enabled" value="1" <?php checked( $settings['enabled'] ); ?> />
								<?php esc_html_e( 'Offer single sign-on on this network\'s site login screens', 'pv-ms-sso' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Identity site', 'pv-ms-sso' ); ?></th>
						<td>
							<label>
								<input type="radio" name="idp_source" value="root" <?php checked( 0, $settings['idp_blog_id'] ); ?> />
								<?php esc_html_e( 'Root site of this network', 'pv-ms-sso' ); ?>
							</label><br />
							<label>
								<input type="radio" name="idp_source" value="designated" <?php checked( 0 !== $settings['idp_blog_id'] ); ?> />
								<?php
								printf(
									/* translators: %s: input field for a site ID. */
									esc_html__( 'Designated site ID %s (any site of this install — another network\'s site enables cross-network SSO)', 'pv-ms-sso' ),
									'<input type="number" name="idp_blog_id" min="1" step="1" value="' . esc_attr( (string) ( 0 === $settings['idp_blog_id'] ? '' : $settings['idp_blog_id'] ) ) . '" />'
								);
								?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pv-ms-sso-scope"><?php esc_html_e( 'Who can use single sign-on', 'pv-ms-sso' ); ?></label></th>
						<td>
							<select name="scope" id="pv-ms-sso-scope">
								<?php foreach ( ScopePolicy::scopeChoices() as $scopeValue => $scopeLabel ) : ?>
									<option value="<?php echo esc_attr( $scopeValue ); ?>" <?php selected( $scopeValue, $settings['scope'] ); ?>><?php echo esc_html( $scopeLabel ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Automatic sign-in', 'pv-ms-sso' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="auto_sign_in" value="1" <?php checked( $settings['auto_sign_in'] ); ?> />
								<?php esc_html_e( 'Sign visitors in as soon as a login screen finds their identity-site session', 'pv-ms-sso' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'When off, the login screen shows a "Continue as" button instead. Right after signing out, the button is always shown.', 'pv-ms-sso' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pv-ms-sso-button-label"><?php esc_html_e( 'Button label', 'pv-ms-sso' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" name="button_label" id="pv-ms-sso-button-label"
								value="<?php echo esc_attr( $settings['button_label'] ); ?>"
								placeholder="<?php esc_attr_e( 'Sign in with {network name}', 'pv-ms-sso' ); ?>" />
							<p class="description"><?php esc_html_e( 'Leave empty to use "Sign in with {network name}".', 'pv-ms-sso' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Save settings', 'pv-ms-sso' ) ); ?>
			</form>

			<hr />

			<h2><?php esc_html_e( 'Signing key', 'pv-ms-sso' ); ?></h2>
			<?php if ( KeyStore::SOURCE_INVALID_FILTER === $keySource ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'The signing key filter returned an invalid value. Single sign-on tickets cannot be verified until pv_ms_sso/signing_key returns 64 lowercase hexadecimal characters.', 'pv-ms-sso' ); ?></p></div>
			<?php else : ?>
				<p>
					<?php
					printf(
						/* translators: %s: key fingerprint. */
						esc_html__( 'Current key fingerprint: %s', 'pv-ms-sso' ),
						'<code>' . esc_html( $keyFingerprint ) . '</code>'
					);
					?>
				</p>
				<?php if ( KeyStore::SOURCE_FILTER === $keySource ) : ?>
					<p><?php esc_html_e( 'The signing key is configured via a filter. Rotate it there.', 'pv-ms-sso' ); ?></p>
				<?php elseif ( KeyStore::SOURCE_CONSTANT === $keySource ) : ?>
					<p><?php esc_html_e( 'The signing key is configured in wp-config. Rotate it there.', 'pv-ms-sso' ); ?></p>
				<?php elseif ( ! $canManageIdpNetwork ) : ?>
					<p><?php esc_html_e( 'The identity site belongs to another network; only super admins of that network may rotate its signing key.', 'pv-ms-sso' ); ?></p>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( $formUrl ); ?>"
						data-pv-ms-sso-confirm="<?php echo esc_attr( __( 'Rotate the signing key? Outstanding tickets (at most 60 seconds of them) become invalid.', 'pv-ms-sso' ) ); ?>">
						<?php wp_nonce_field( self::NONCE_ACTION ); ?>
						<input type="hidden" name="action" value="rotate_key" />
						<?php submit_button( __( 'Rotate key', 'pv-ms-sso' ), 'secondary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/** @return Notice */
	private static function handlePost( int $networkId ): array {
		check_admin_referer( self::NONCE_ACTION );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage network single sign-on settings.', 'pv-ms-sso' ) );
		}

		if ( Settings::isFilteredForNetwork( $networkId ) ) {
			return [
				'type'    => 'error',
				'message' => __( 'Network single sign-on settings are configured in code and cannot be saved here.', 'pv-ms-sso' ),
			];
		}

		$postedAction = isset( $_POST['action'] ) && is_string( $_POST['action'] )
			? sanitize_key( wp_unslash( $_POST['action'] ) )
			: '';

		if ( 'save_saml_settings' === $postedAction ) {
			// Only compared with the sanitized values and shown again, never saved.
			$typedRoleAttribute = isset( $_POST['saml_role_attribute'] ) && is_string( $_POST['saml_role_attribute'] )
				? trim( wp_unslash( $_POST['saml_role_attribute'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with its sanitized value and shown again escaped; never saved.
				: '';
			$typedRoleMap       = isset( $_POST['saml_role_map'] ) && is_array( $_POST['saml_role_map'] )
				? self::postedRoleMap( map_deep( wp_unslash( $_POST['saml_role_map'] ), 'trim' ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with its sanitized value and shown again escaped; never saved.
				: [];

			return self::handleSamlPost(
				$networkId,
				[ 'role_attribute' => $typedRoleAttribute, 'role_map' => $typedRoleMap ],
				[
					'enabled'        => isset( $_POST['saml_enabled'] ),
					'idp_entity_id'  => isset( $_POST['saml_idp_entity_id'] ) && is_string( $_POST['saml_idp_entity_id'] )
						? esc_url_raw( wp_unslash( $_POST['saml_idp_entity_id'] ) )
						: '',
					'idp_sso_url'    => isset( $_POST['saml_idp_sso_url'] ) && is_string( $_POST['saml_idp_sso_url'] )
						? esc_url_raw( wp_unslash( $_POST['saml_idp_sso_url'] ) )
						: '',
					'idp_x509cert'   => isset( $_POST['saml_idp_x509cert'] ) && is_string( $_POST['saml_idp_x509cert'] )
						? sanitize_textarea_field( wp_unslash( $_POST['saml_idp_x509cert'] ) )
						: '',
					'button_label'   => isset( $_POST['saml_button_label'] ) && is_string( $_POST['saml_button_label'] )
						? sanitize_text_field( wp_unslash( $_POST['saml_button_label'] ) )
						: '',
					'auto_provision' => isset( $_POST['saml_auto_provision'] ),
					'role_attribute' => isset( $_POST['saml_role_attribute'] ) && is_string( $_POST['saml_role_attribute'] )
						? sanitize_text_field( wp_unslash( $_POST['saml_role_attribute'] ) )
						: '',
					'role_map'       => isset( $_POST['saml_role_map'] ) && is_array( $_POST['saml_role_map'] )
						? self::postedRoleMap( map_deep( wp_unslash( $_POST['saml_role_map'] ), 'sanitize_text_field' ) )
						: [],
				]
			);
		}

		if ( 'rotate_key' === $postedAction ) {
			$idpBlogId    = Settings::resolveIdpBlogId( $networkId );
			$idpNetworkId = self::networkIdForBlog( $idpBlogId, $networkId );
			if ( $idpNetworkId !== $networkId && ! TrustPolicy::isSuperAdminOfNetwork( get_current_user_id(), $idpNetworkId ) ) {
				return [
					'type'    => 'error',
					'message' => __( 'The identity site belongs to another network; only super admins of that network may rotate its signing key.', 'pv-ms-sso' ),
				];
			}

			$keySource = KeyStore::configuredKeySource( $idpBlogId );
			if ( KeyStore::SOURCE_INVALID_FILTER === $keySource ) {
				return [
					'type'    => 'error',
					'message' => __( 'The signing key filter returned an invalid value. Fix the pv_ms_sso/signing_key filter instead of rotating here.', 'pv-ms-sso' ),
				];
			}
			if ( KeyStore::SOURCE_FILTER === $keySource ) {
				return [
					'type'    => 'error',
					'message' => __( 'The signing key is configured via a filter. Rotate it there.', 'pv-ms-sso' ),
				];
			}
			if ( KeyStore::SOURCE_CONSTANT === $keySource ) {
				return [
					'type'    => 'error',
					'message' => __( 'The signing key is configured in wp-config. Rotate it there.', 'pv-ms-sso' ),
				];
			}

			KeyStore::rotateForBlog( $idpBlogId );

			return [
				'type'    => 'success',
				'message' => __( 'Signing key rotated. Outstanding tickets (at most 60 seconds of them) are now invalid.', 'pv-ms-sso' ),
			];
		}

		if ( 'save_settings' !== $postedAction ) {
			return [
				'type'    => 'error',
				'message' => __( 'Unknown settings action. Settings were not saved.', 'pv-ms-sso' ),
			];
		}

		$idpSource = isset( $_POST['idp_source'] ) && is_string( $_POST['idp_source'] )
			? sanitize_key( wp_unslash( $_POST['idp_source'] ) )
			: 'root';
		$idpBlogId = 'designated' === $idpSource && isset( $_POST['idp_blog_id'] ) && is_string( $_POST['idp_blog_id'] )
			? absint( wp_unslash( $_POST['idp_blog_id'] ) )
			: 0;

		// A site that cannot be used resolves to the main site instead of itself.
		if ( 'designated' === $idpSource && ( 0 === $idpBlogId || Settings::resolveIdpBlogIdFromConfigured( $networkId, $idpBlogId ) !== $idpBlogId ) ) {
			return [
				'type'    => 'error',
				'message' => __( 'The designated identity site does not exist, or is archived, deleted, or marked as spam. Settings were not saved.', 'pv-ms-sso' ),
			];
		}

		$scope = isset( $_POST['scope'] ) && is_string( $_POST['scope'] )
			? sanitize_key( wp_unslash( $_POST['scope'] ) )
			: '';
		if ( ! array_key_exists( $scope, ScopePolicy::scopeChoices() ) ) {
			$scope = Settings::SCOPE_SUPER_ADMINS;
		}

		$buttonLabel = isset( $_POST['button_label'] ) && is_string( $_POST['button_label'] )
			? sanitize_text_field( wp_unslash( $_POST['button_label'] ) )
			: '';

		Settings::save(
			$networkId,
			[
				'enabled'      => isset( $_POST['enabled'] ),
				'idp_blog_id'  => $idpBlogId,
				'scope'        => $scope,
				'button_label' => $buttonLabel,
				'auto_sign_in' => isset( $_POST['auto_sign_in'] ),
			]
		);

		return [
			'type'    => 'success',
			'message' => __( 'Settings saved.', 'pv-ms-sso' ),
		];
	}

	/**
	 * External SSO (SAML) section. The SAML application describes the
	 * identity site, which belongs to the network that owns it — for
	 * cross-network setups this page edits that network's SAML settings,
	 * and saving requires super-admin membership on that target network.
	 *
	 * @param Notice|null $notice
	 */
	private static function renderSamlSection( int $idpBlogId, bool $canManageIdpNetwork, ?array $notice ): void {
		$currentNetworkId = get_current_network_id();
		$idpNetworkId     = self::networkIdForBlog( $idpBlogId, $currentNetworkId );
		$crossNetwork     = $idpNetworkId !== $currentNetworkId;

		$resolvedSaml = SamlSettings::resolveForNetwork( $idpNetworkId );
		$samlSettings = $notice['unsaved_saml_settings'] ?? $resolvedSaml['settings'];
		$samlFiltered = $resolvedSaml['filtered'];
		$samlInvalid  = SamlSettings::SOURCE_INVALID_FILTER === $resolvedSaml['source'];
		$samlRunnable = \PV\MsSso\saml_library_available();

		switch_to_blog( $idpBlogId );
		$metadataUrl = rest_url( AuthorizeEndpoint::REST_NAMESPACE . SamlMetadata::ROUTE );
		$acsUrl      = SamlProvider::acsUrl();
		$siteRoles   = RoleMapping::registeredRoles();
		restore_current_blog();

		$unregisteredRoles = RoleMapping::unregisteredRoles( $resolvedSaml['settings']['role_map'], $siteRoles );

		$formUrl = add_query_arg( 'page', self::MENU_SLUG, network_admin_url( 'settings.php' ) );
		?>
		<hr />

		<h2><?php esc_html_e( 'External single sign-on (SAML)', 'pv-ms-sso' ); ?></h2>

		<?php if ( ! $samlRunnable ) : ?>
			<div class="notice notice-warning"><p><?php esc_html_e( 'The bundled SAML library is missing (vendor/ not shipped with this copy of the plugin). External SSO is inactive until the plugin is installed from the built package.', 'pv-ms-sso' ); ?></p></div>
		<?php endif; ?>
		<?php if ( $crossNetwork ) : ?>
			<div class="notice notice-info"><p><?php esc_html_e( 'This network uses an identity site of another network; the SAML application below belongs to that network\'s identity site.', 'pv-ms-sso' ); ?></p></div>
			<?php if ( ! SamlFlow::identitySiteRunsSaml( $idpBlogId, $idpNetworkId ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'SAML sign-in is not available through this identity site: its own network uses another identity site, or has single sign-on turned off.', 'pv-ms-sso' ); ?></p></div>
			<?php endif; ?>
		<?php endif; ?>
		<?php if ( $samlInvalid ) : ?>
			<div class="notice notice-error inline"><p><?php esc_html_e( 'External single sign-on (SAML) is disabled because the pv_ms_sso/saml_settings filter returned an invalid value.', 'pv-ms-sso' ); ?></p></div>
		<?php endif; ?>
		<?php if ( [] !== $unregisteredRoles ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php
				printf(
					/* translators: %s: comma-separated list of role names. */
					esc_html__( 'Groups are mapped to roles the identity site does not register, so nobody gets them: %s', 'pv-ms-sso' ),
					'<code>' . esc_html( implode( ', ', $unregisteredRoles ) ) . '</code>'
				);
				?>
			</p></div>
		<?php endif; ?>

		<p><?php esc_html_e( 'Add a "Sign in with OneLogin" button to every login screen: users authenticate at your SAML identity provider (OneLogin, Okta, ...) on the identity site, then continue into any site of the network. Copy these two URLs into the provider\'s application:', 'pv-ms-sso' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'SAML metadata (entity ID)', 'pv-ms-sso' ); ?></th>
				<td><code><?php echo esc_html( $metadataUrl ); ?></code></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'ACS (response) URL', 'pv-ms-sso' ); ?></th>
				<td><code><?php echo esc_html( $acsUrl ); ?></code></td>
			</tr>
		</table>

		<?php if ( $samlFiltered ) : ?>
			<p><?php esc_html_e( 'External single sign-on (SAML) settings are configured in code.', 'pv-ms-sso' ); ?></p>
		<?php elseif ( ! $canManageIdpNetwork ) : ?>
			<p><?php esc_html_e( 'The identity site belongs to another network; only super admins of that network may edit its SAML application.', 'pv-ms-sso' ); ?></p>
		<?php else : ?>
			<form method="post" action="<?php echo esc_url( $formUrl ); ?>">
				<?php wp_nonce_field( self::NONCE_ACTION ); ?>
				<input type="hidden" name="action" value="save_saml_settings" />

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable SAML single sign-on', 'pv-ms-sso' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="saml_enabled" value="1" <?php checked( $samlSettings['enabled'] ); ?> />
								<?php esc_html_e( 'Show the external SSO button', 'pv-ms-sso' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pv-ms-sso-saml-entity"><?php esc_html_e( 'IdP entity ID (issuer)', 'pv-ms-sso' ); ?></label></th>
						<td><input type="url" class="regular-text" name="saml_idp_entity_id" id="pv-ms-sso-saml-entity" value="<?php echo esc_attr( $samlSettings['idp_entity_id'] ); ?>" placeholder="https://app.onelogin.com/saml/metadata/123456" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="pv-ms-sso-saml-sso"><?php esc_html_e( 'IdP single sign-on URL', 'pv-ms-sso' ); ?></label></th>
						<td><input type="url" class="regular-text" name="saml_idp_sso_url" id="pv-ms-sso-saml-sso" value="<?php echo esc_attr( $samlSettings['idp_sso_url'] ); ?>" placeholder="https://example.onelogin.com/trust/saml2/http-redirect/sso/123456" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="pv-ms-sso-saml-cert"><?php esc_html_e( 'IdP X.509 certificate', 'pv-ms-sso' ); ?></label></th>
						<td>
							<textarea class="large-text" rows="4" name="saml_idp_x509cert" id="pv-ms-sso-saml-cert" placeholder="<?php esc_attr_e( 'PEM or base64 body of the IdP signing certificate', 'pv-ms-sso' ); ?>"><?php echo esc_textarea( $samlSettings['idp_x509cert'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Responses must be signed with this certificate (message-signed, RSA-SHA256).', 'pv-ms-sso' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pv-ms-sso-saml-label"><?php esc_html_e( 'Button label', 'pv-ms-sso' ); ?></label></th>
						<td>
							<input type="text" class="regular-text" name="saml_button_label" id="pv-ms-sso-saml-label" value="<?php echo esc_attr( $samlSettings['button_label'] ); ?>" placeholder="<?php esc_attr_e( 'Sign in with OneLogin', 'pv-ms-sso' ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Auto-provision users', 'pv-ms-sso' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="saml_auto_provision" value="1" <?php checked( $samlSettings['auto_provision'] ); ?> />
								<?php esc_html_e( 'Create a network user on first sign-in when the email does not match an existing account', 'pv-ms-sso' ); ?>
							</label><br />
							<span class="description"><?php esc_html_e( 'New accounts are Subscribers on the identity site, unless their groups give them other roles below. Destination sites still apply the network SSO scope above.', 'pv-ms-sso' ); ?></span>
						</td>
					</tr>
				</table>

				<?php self::renderRoleMapFields( $samlSettings, $siteRoles ); ?>

				<?php submit_button( __( 'Save SAML settings', 'pv-ms-sso' ) ); ?>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * @param array{role_attribute: string, role_map: array<array-key, list<string>>} $typedRoleSettings before sanitizing
	 * @param SamlSettingsShape $postedSettings
	 * @return Notice
	 */
	private static function handleSamlPost( int $currentNetworkId, array $typedRoleSettings, array $postedSettings ): array {
		$idpBlogId    = Settings::resolveIdpBlogId( $currentNetworkId );
		$idpNetworkId = self::networkIdForBlog( $idpBlogId, $currentNetworkId );

		if ( $idpNetworkId !== $currentNetworkId && ! TrustPolicy::isSuperAdminOfNetwork( get_current_user_id(), $idpNetworkId ) ) {
			return [
				'type'    => 'error',
				'message' => __( 'The identity site belongs to another network; only super admins of that network may edit its SAML application.', 'pv-ms-sso' ),
			];
		}

		if ( SamlSettings::isFilteredForNetwork( $idpNetworkId ) ) {
			return [
				'type'    => 'error',
				'message' => __( 'External single sign-on (SAML) settings are configured in code and cannot be saved here.', 'pv-ms-sso' ),
			];
		}

		$roleSettingsError = self::alteredNameError( $typedRoleSettings );
		if ( '' === $roleSettingsError ) {
			$roleSettingsError = self::roleMapError( $postedSettings['role_map'], $idpBlogId );
		}
		if ( '' !== $roleSettingsError ) {
			return [
				'type'                  => 'error',
				'message'               => $roleSettingsError . ' ' . __( 'SAML settings were not saved.', 'pv-ms-sso' ),
				'unsaved_saml_settings' => array_merge( $postedSettings, $typedRoleSettings ),
			];
		}

		SamlSettings::save( $idpNetworkId, $postedSettings );

		return [
			'type'    => 'success',
			'message' => __( 'SAML settings saved.', 'pv-ms-sso' ),
		];
	}

	/**
	 * Rows of the group table as group name => role names. Rows left empty are
	 * gone; incomplete ones stay, so roleMapError() can refuse them instead of
	 * quietly turning their group into Subscribers.
	 *
	 * @param mixed $postedRows sanitized rows, each with "group" and "roles"
	 * @return array<array-key, list<string>>
	 */
	private static function postedRoleMap( mixed $postedRows ): array {
		$roleMap = [];
		foreach ( is_array( $postedRows ) ? $postedRows : [] as $postedRow ) {
			if ( ! is_array( $postedRow ) ) {
				continue;
			}

			$groupName = isset( $postedRow['group'] ) && is_string( $postedRow['group'] ) ? $postedRow['group'] : '';
			$roleNames = isset( $postedRow['roles'] ) && is_array( $postedRow['roles'] )
				? array_values( array_filter( $postedRow['roles'], 'is_string' ) )
				: [];

			if ( '' !== $groupName || [] !== $roleNames ) {
				$roleMap[ $groupName ] = array_values( array_unique( [ ...( $roleMap[ $groupName ] ?? [] ), ...$roleNames ] ) );
			}
		}

		return $roleMap;
	}

	/**
	 * Names must match the provider's exactly. Sanitizing turns "Staff <Admins>"
	 * into "Staff", which would give the roles to another group.
	 *
	 * @param array{role_attribute: string, role_map: array<array-key, list<string>>} $typedRoleSettings
	 * @return string which name cannot be saved, '' when all can
	 */
	private static function alteredNameError( array $typedRoleSettings ): string {
		foreach ( [ $typedRoleSettings['role_attribute'], ...array_keys( $typedRoleSettings['role_map'] ) ] as $typedName ) {
			if ( sanitize_text_field( (string) $typedName ) !== (string) $typedName ) {
				return sprintf(
					/* translators: 1: group or attribute name, 2: filter name. */
					__( 'WordPress would change the name "%1$s" when saving it, so it would no longer match. This happens with repeated spaces, "<", and codes such as %%20. Rename it at your provider, or set it in code with %2$s.', 'pv-ms-sso' ),
					(string) $typedName,
					SamlSettings::SETTINGS_FILTER
				);
			}
		}

		return '';
	}

	/**
	 * @param array<array-key, list<string>> $roleMap
	 * @return string why the map cannot be saved, '' when it can
	 */
	private static function roleMapError( array $roleMap, int $idpBlogId ): string {
		if ( isset( $roleMap[''] ) ) {
			return __( 'Enter the group name for every row that has a role, or clear the row to remove it.', 'pv-ms-sso' );
		}

		foreach ( $roleMap as $groupName => $roleNames ) {
			if ( [] === $roleNames ) {
				return sprintf(
					/* translators: %s: group name. */
					__( 'Choose at least one role for the group "%s", or clear its name to remove it.', 'pv-ms-sso' ),
					$groupName
				);
			}
		}

		switch_to_blog( $idpBlogId );
		$unregisteredRoles = RoleMapping::unregisteredRoles( $roleMap, RoleMapping::registeredRoles() );
		restore_current_blog();

		return [] === $unregisteredRoles
			? ''
			: sprintf(
				/* translators: %s: comma-separated list of role names. */
				__( 'These roles are not registered on the identity site: %s.', 'pv-ms-sso' ),
				implode( ', ', $unregisteredRoles )
			);
	}

	/**
	 * @param SamlSettingsShape $samlSettings
	 * @param array<string, string> $siteRoles role name => translated label
	 */
	private static function renderRoleMapFields( array $samlSettings, array $siteRoles ): void {
		$rowNumber = 0;
		?>
		<h3><?php esc_html_e( 'Roles from groups', 'pv-ms-sso' ); ?></h3>
		<p><?php esc_html_e( 'Give people WordPress roles on the identity site based on their groups at your provider. Someone in several of these groups gets all of their roles. Leave the list empty to manage roles in WordPress.', 'pv-ms-sso' ); ?></p>
		<p><strong><?php esc_html_e( 'Once a group is listed, every sign-in through your provider replaces the person\'s roles, including roles given by hand. Anyone without a listed group becomes a Subscriber. Super admins of the identity site\'s network are never changed.', 'pv-ms-sso' ); ?></strong></p>

		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="pv-ms-sso-saml-role-attribute"><?php esc_html_e( 'Group attribute', 'pv-ms-sso' ); ?></label></th>
				<td>
					<input type="text" class="regular-text" name="saml_role_attribute" id="pv-ms-sso-saml-role-attribute" value="<?php echo esc_attr( $samlSettings['role_attribute'] ); ?>" placeholder="<?php echo esc_attr( SamlSettings::DEFAULT_ROLE_ATTRIBUTE ); ?>" />
					<p class="description"><?php esc_html_e( 'The name of the SAML attribute in which your provider sends a person\'s groups, for example groups or memberOf.', 'pv-ms-sso' ); ?></p>
				</td>
			</tr>
		</table>

		<table class="widefat striped" id="pv-ms-sso-role-map">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Group at your provider', 'pv-ms-sso' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Roles on the identity site', 'pv-ms-sso' ); ?></th>
					<td></td>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $samlSettings['role_map'] as $groupName => $roleNames ) {
					self::renderRoleMapRow( (string) $rowNumber, (string) $groupName, $roleNames, $siteRoles );
					$rowNumber++;
				}
				self::renderRoleMapRow( (string) $rowNumber, '', [], $siteRoles );
				?>
			</tbody>
		</table>
		<template id="pv-ms-sso-role-map-row"><?php self::renderRoleMapRow( '__ROW__', '', [], $siteRoles ); ?></template>
		<p>
			<button type="button" class="button" id="pv-ms-sso-role-map-add" hidden><?php esc_html_e( 'Add group', 'pv-ms-sso' ); ?></button>
			<span class="description"><?php esc_html_e( 'Enter each group exactly as your provider sends it, including capitals. To remove a group, clear its name and roles.', 'pv-ms-sso' ); ?></span>
		</p>
		<?php
	}

	/**
	 * @param list<string> $roleNames
	 * @param array<string, string> $siteRoles role name => translated label
	 */
	private static function renderRoleMapRow( string $rowKey, string $groupName, array $roleNames, array $siteRoles ): void {
		$fieldName = 'saml_role_map[' . $rowKey . ']';
		?>
		<tr>
			<td><input type="text" class="regular-text" name="<?php echo esc_attr( $fieldName . '[group]' ); ?>" value="<?php echo esc_attr( $groupName ); ?>" aria-label="<?php esc_attr_e( 'Group at your provider', 'pv-ms-sso' ); ?>" /></td>
			<td>
				<fieldset>
					<legend class="screen-reader-text"><?php esc_html_e( 'Roles on the identity site', 'pv-ms-sso' ); ?></legend>
					<?php foreach ( $siteRoles as $roleName => $roleLabel ) : ?>
						<label style="display: inline-block; margin-right: 1em;">
							<input type="checkbox" name="<?php echo esc_attr( $fieldName . '[roles][]' ); ?>" value="<?php echo esc_attr( (string) $roleName ); ?>" <?php checked( in_array( (string) $roleName, $roleNames, true ) ); ?> />
							<?php echo esc_html( $roleLabel ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
			</td>
			<td><button type="button" class="button-link button-link-delete" data-pv-ms-sso-remove-row hidden><?php esc_html_e( 'Remove', 'pv-ms-sso' ); ?></button></td>
		</tr>
		<?php
	}

	private static function networkIdForBlog( int $blogId, int $fallbackNetworkId ): int {
		$site = get_blog_details( $blogId );

		return $site instanceof WP_Site ? (int) $site->site_id : $fallbackNetworkId;
	}
}
