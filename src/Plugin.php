<?php
/**
 * Avvio del plugin.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Collega i componenti agli hook di WordPress. */
final class Plugin {

	/** Registra tutti gli hook. */
	public static function boot(): void {
		add_action(
			'init',
			static function (): void {
				// Le traduzioni sono nello zip: WordPress cerca da solo solo quelle scaricate dallo store.
				load_plugin_textdomain( 'concierge-chat', false, dirname( plugin_basename( CONCIERGE_CHAT_FILE ) ) . '/languages' );
			}
		);

		$client  = new ApiClient();
		$account = new Account( $client );
		$builder = new DocumentBuilder( new Renderer() );
		$syncer  = new Syncer( $client, $builder );

		( new SyncQueue( $syncer, $client, new Evaluator( $client, $builder ) ) )->register();
		( new PostWatcher() )->register();
		( new Shortcode( $account ) )->register();
		$account->register();
		Updates::register();

		if ( is_admin() ) {
			( new Admin\SettingsPage( $account, new FieldSampler() ) )->register();
		}
	}
}
