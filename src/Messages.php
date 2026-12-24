<?php
/**
 * Testi per i codici restituiti dalle API.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/**
 * Le API restituiscono codici: qui diventano testi, nella lingua di chi guarda il pannello.
 *
 * Per questo si salvano sempre i codici e mai i testi: WP-Cron può girare in un'altra lingua.
 */
final class Messages {

	/** Prefisso dei codici in WP_Error. */
	public const PREFIX = 'concierge_chat_';

	/**
	 * Codice da salvare, senza prefisso.
	 *
	 * @param \WP_Error $error Errore.
	 */
	public static function code( \WP_Error $error ): string {
		return preg_replace( '/^' . self::PREFIX . '/', '', (string) $error->get_error_code() );
	}

	/**
	 * Testo di un errore.
	 *
	 * @param string $code Codice, vuoto se non c'è errore.
	 */
	public static function error( string $code ): string {
		return match ( $code ) {
			'' => '',
			'not_configured', 'license_missing' => __( 'The license key is missing.', 'concierge-chat' ),
			'license_invalid' => __( 'The license key does not exist.', 'concierge-chat' ),
			'license_expired' => __( 'The license has expired.', 'concierge-chat' ),
			'license_suspended' => __( 'The license is suspended.', 'concierge-chat' ),
			'site_mismatch' => __( 'The license is already in use on another site.', 'concierge-chat' ),
			'site_missing' => __( 'The site address is not valid.', 'concierge-chat' ),
			'quota_exceeded' => __( 'You have reached the limit of your plan.', 'concierge-chat' ),
			'feature_not_enabled' => __( 'Your plan does not include this feature.', 'concierge-chat' ),
			'document_not_found' => __( 'This item is not in the knowledge.', 'concierge-chat' ),
			'invalid_body' => __( 'The item is too large.', 'concierge-chat' ),
			'invalid_document', 'invalid_evaluation' => __( 'The item contains data the service cannot accept.', 'concierge-chat' ),
			'invalid_config', 'invalid_taxonomies', 'invalid_widget_config' => __( 'The settings contain data the service cannot accept.', 'concierge-chat' ),
			'encoding' => __( 'The item cannot be converted to JSON.', 'concierge-chat' ),
			'render' => __( 'The item cannot be displayed, so it was not sent.', 'concierge-chat' ),
			'indexing_failed' => __( 'The service could not process the item. Try sending it again.', 'concierge-chat' ),
			'internal_error', 'http_429', 'http_500', 'http_502', 'http_503', 'http_504' => __( 'The service is temporarily unavailable. The plugin will try again.', 'concierge-chat' ),
			'http_request_failed' => __( 'The service cannot be reached. The plugin will try again.', 'concierge-chat' ),
			/* translators: %s: error code. */
			default => sprintf( __( 'Unexpected error (%s).', 'concierge-chat' ), $code ),
		};
	}

	/**
	 * Suggerimento su un esempio valutato.
	 *
	 * @param string $code Codice del problema.
	 */
	public static function issue( string $code ): string {
		return match ( $code ) {
			'empty' => __( 'It has no text and no custom fields: check what you are sending.', 'concierge-chat' ),
			'too_short' => __( 'It has little text: add custom fields or descriptions.', 'concierge-chat' ),
			'too_long' => __( 'It is very long: check that all of it is useful.', 'concierge-chat' ),
			default => self::error( $code ),
		};
	}
}
