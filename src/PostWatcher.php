<?php
/**
 * Osserva pubblicazioni, modifiche ed eliminazioni.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Mette in coda solo i post che riguardano la knowledge. */
final class PostWatcher {

	/** Registra gli hook. */
	public function register(): void {
		// Scatta dopo il salvataggio di termini e campi, anche per le pubblicazioni programmate.
		add_action( 'wp_after_insert_post', array( $this, 'saved' ), 10, 2 );
		add_action( 'before_delete_post', array( $this, 'deleted' ), 10, 1 );
	}

	/**
	 * Post creato o modificato.
	 *
	 * @param int      $post_id ID del post.
	 * @param \WP_Post $post    Post.
	 */
	public function saved( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		// Se era nella knowledge e non deve più esserci, l'evento lo toglie.
		if ( Settings::is_eligible( $post ) || Syncer::is_synced( $post_id ) ) {
			SyncQueue::push_post( $post_id );
		}
	}

	/**
	 * Post eliminato definitivamente.
	 *
	 * @param int $post_id ID del post.
	 */
	public function deleted( int $post_id ): void {
		if ( Syncer::is_synced( $post_id ) ) {
			SyncQueue::push_post( $post_id );
		}
	}
}
