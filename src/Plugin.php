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
		$client  = new ApiClient();
		$account = new Account( $client );
		$builder = new DocumentBuilder( new Renderer() );
		$syncer  = new Syncer( $client, $builder );

		( new SyncQueue( $syncer, $client, new Evaluator( $client, $builder ) ) )->register();
		( new PostWatcher() )->register();
		( new Shortcode( $account ) )->register();
		$account->register();

		if ( is_admin() ) {
			( new Admin\SettingsPage( $account, new FieldSampler() ) )->register();
		}
	}
}
