<?php
/**
 * Plugin Name: PV Multisite Single-Sign-On
 * Description: Pluginverse Multisite Single-Sign-On — one identity site, one login, signed single-use tickets into every site of a domain-mapped multisite or same-database multi-network install.
 * Version: 0.4.0
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Author: Pluginverse
 * Author URI: https://github.com/pluginverse
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: pv-ms-sso
 * Network: true
 *
 * Pluginverse Multisite Single-Sign-On
 * Copyright (C) 2026 Pluginverse
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace PV\MsSso;

use function add_action;
use function current_user_can;
use function esc_html__;
use function is_multisite;
use function printf;
use function register_activation_hook;
use function spl_autoload_register;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PLUGIN_FILE = __FILE__;

// composer.json declares the PHP floor, but installs without Composer do not enforce it.
if ( PHP_VERSION_ID < 80200 ) { // @phpstan-ignore smaller.alwaysFalse
	_doing_it_wrong( __FILE__, 'Pluginverse Multisite Single-Sign-On requires PHP 8.2 or higher.', '0.1.0' );

	return;
}

function single_site_notice(): void {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	printf(
		'<div class="notice notice-warning"><p>%s</p></div>',
		esc_html__( 'PV Multisite Single-Sign-On requires WordPress Multisite and is inactive on single-site installations.', 'pv-ms-sso' )
	);
}

if ( ! is_multisite() ) {
	add_action( 'admin_notices', '\PV\MsSso\single_site_notice' );

	return;
}

function class_autoloader( string $class ): void {
	if ( ! str_starts_with( $class, __NAMESPACE__ . '\\' ) ) {
		return;
	}

	static $classMap = [
		AuthorizeEndpoint::class => __DIR__ . '/src/AuthorizeEndpoint.php',
		ClientFlow::class => __DIR__ . '/src/ClientFlow.php',
		Commands::class => __DIR__ . '/src/Commands.php',
		InvalidTicketException::class => __DIR__ . '/src/InvalidTicketException.php',
		JtiTable::class => __DIR__ . '/src/JtiTable.php',
		KeyStore::class => __DIR__ . '/src/KeyStore.php',
		LocalSessionBridge::class => __DIR__ . '/src/LocalSessionBridge.php',
		LoginScreen::class => __DIR__ . '/src/LoginScreen.php',
		RedirectGuard::class => __DIR__ . '/src/RedirectGuard.php',
		RoleMapping::class => __DIR__ . '/src/RoleMapping.php',
		SamlFlow::class => __DIR__ . '/src/SamlFlow.php',
		SamlMetadata::class => __DIR__ . '/src/SamlMetadata.php',
		SamlProvider::class => __DIR__ . '/src/SamlProvider.php',
		SamlSettings::class => __DIR__ . '/src/SamlSettings.php',
		ScopePolicy::class => __DIR__ . '/src/ScopePolicy.php',
		SessionCheck::class => __DIR__ . '/src/SessionCheck.php',
		SessionEndpoint::class => __DIR__ . '/src/SessionEndpoint.php',
		Settings::class => __DIR__ . '/src/Settings.php',
		SettingsPage::class => __DIR__ . '/src/SettingsPage.php',
		StateStore::class => __DIR__ . '/src/StateStore.php',
		Ticket::class => __DIR__ . '/src/Ticket.php',
		TicketIssuer::class => __DIR__ . '/src/TicketIssuer.php',
		TicketSigner::class => __DIR__ . '/src/TicketSigner.php',
		TrustPolicy::class => __DIR__ . '/src/TrustPolicy.php',
		UserMapping::class => __DIR__ . '/src/UserMapping.php',
	];

	if ( isset( $classMap[ $class ] ) ) {
		require_once $classMap[ $class ];
	}
}

spl_autoload_register( '\PV\MsSso\class_autoloader' );

/*
 * Composer runtime autoloader (onelogin/php-saml for external SSO).
 * The production build ships vendor/; a source checkout without it keeps
 * working — SAML features no-op via saml_library_available().
 */
$pv_ms_sso_composer_autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $pv_ms_sso_composer_autoload ) ) {
	require_once $pv_ms_sso_composer_autoload;
}

function saml_library_available(): bool {
	return class_exists( '\OneLogin\Saml2\Settings' );
}

register_activation_hook( __FILE__, [ JtiTable::class, 'createTable' ] );

add_action( 'rest_api_init', [ AuthorizeEndpoint::class, 'registerRoutes' ] );
add_action( 'rest_api_init', [ SessionEndpoint::class, 'registerRoutes' ] );
add_action( 'rest_api_init', [ SamlMetadata::class, 'registerRoutes' ] );
add_action( 'login_init', [ LocalSessionBridge::class, 'handleRequest' ] );
add_filter( 'login_redirect', [ LocalSessionBridge::class, 'filterLoginRedirect' ], 100, 3 );
add_action( 'login_init', [ ClientFlow::class, 'handleRequest' ] );
add_action( 'login_init', [ SamlFlow::class, 'handleRequest' ] );
add_action( 'login_init', [ SessionCheck::class, 'handleRequest' ], 20 );
add_action( 'login_form_login', [ LoginScreen::class, 'registerLoginPostUrlFilter' ] );
add_action( 'login_enqueue_scripts', [ LoginScreen::class, 'enqueueAssets' ] );
add_action( 'login_footer', [ LoginScreen::class, 'render' ] );
add_filter( 'login_message', [ LoginScreen::class, 'filterLoginMessage' ] );
add_action( 'network_admin_menu', [ SettingsPage::class, 'register' ] );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'pv-ms-sso', '\PV\MsSso\Commands' );
}
