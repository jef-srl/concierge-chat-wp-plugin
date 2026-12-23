<?php
/**
 * Plugin Name:       Concierge Chat
 * Description:       Aggiunge al sito un chatbot che risponde ai visitatori usando i contenuti di WordPress scelti come knowledge.
 * Version:           0.1.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            JEF
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       concierge-chat
 *
 * @package ConciergeChat
 */

defined( 'ABSPATH' ) || exit;

define( 'CONCIERGE_CHAT_VERSION', '0.1.0' );
define( 'CONCIERGE_CHAT_FILE', __FILE__ );

// Autoload senza Composer: lo zip per lo store non ha dipendenze.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'ConciergeChat\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}
		$path = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

register_deactivation_hook( __FILE__, array( ConciergeChat\SyncQueue::class, 'clear' ) );

add_action( 'plugins_loaded', array( ConciergeChat\Plugin::class, 'boot' ) );
