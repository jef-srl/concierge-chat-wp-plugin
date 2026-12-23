<?php
/**
 * Plugin Name:       Aidapt Chat
 * Description:       Aggiunge al sito un chatbot che risponde ai visitatori usando i contenuti di WordPress scelti come knowledge.
 * Version:           0.1.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            JEF
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       aidapt-chat
 *
 * @package AidaptChat
 */

defined( 'ABSPATH' ) || exit;

define( 'AIDAPT_CHAT_VERSION', '0.1.0' );
define( 'AIDAPT_CHAT_FILE', __FILE__ );

// Autoload senza Composer: lo zip per lo store non ha dipendenze.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Aidapt\\Chat\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}
		$path = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

register_deactivation_hook( __FILE__, array( Aidapt\Chat\SyncQueue::class, 'clear' ) );

add_action( 'plugins_loaded', array( Aidapt\Chat\Plugin::class, 'boot' ) );
