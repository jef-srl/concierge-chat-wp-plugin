<?php
/**
 * Avvio del plugin.
 *
 * @package AidaptChat
 */

namespace Aidapt\Chat;

defined( 'ABSPATH' ) || exit;

/** Collega i componenti agli hook di WordPress. */
final class Plugin {

	/** Registra tutti gli hook. */
	public static function boot(): void {
		$client  = new ApiClient();
		$account = new Account( $client );
		$syncer  = new Syncer( $client, new DocumentBuilder( new Renderer() ) );

		( new SyncQueue( $syncer, $client ) )->register();
		( new PostWatcher() )->register();
		( new Shortcode( $account ) )->register();
		$account->register();

		if ( is_admin() ) {
			( new Admin\SettingsPage( $account, new FieldSampler() ) )->register();
		}
	}
}
