<?php
/**
 * Pulizia dell'HTML e conversione in testo semplice.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Funzioni senza stato sull'HTML da inviare. */
final class Html {

	/** Segnaposto tra due celle: un carattere di controllo non si confonde con il testo. */
	private const CELL = "\x1F";

	/**
	 * Toglie ciò che pesa e non informa: script, stili e file incorporati negli attributi.
	 *
	 * @param string $html HTML.
	 */
	public static function clean( string $html ): string {
		if ( ! str_contains( $html, '<' ) ) {
			return $html;
		}
		$html = preg_replace( '~<(script|style|noscript)(?=[\s/>])[^>]*>.*?</\1\s*>~is', '', $html ) ?? $html;
		if ( false === stripos( $html, 'data:' ) ) {
			return $html;
		}
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			// Tutti gli attributi: i plugin di lazy loading ne usano di propri, come data-lazy-src.
			foreach ( (array) $tags->get_attribute_names_with_prefix( '' ) as $name ) {
				if ( preg_match( '~(?:^|[\s,("\'])data:[a-z]+/[a-z0-9.+-]+[;,]~i', (string) $tags->get_attribute( $name ) ) ) {
					$tags->remove_attribute( $name );
				}
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * Toglie gli shortcode di plugin non più attivi e conserva il testo che racchiudono.
	 *
	 * Le parentesi quadre possono essere testo legittimo, quindi serve un nome con il trattino
	 * basso, come [altro_shortcode], o almeno un attributo, come [galleria id="5"].
	 *
	 * @param string $html HTML renderizzato.
	 */
	public static function without_orphan_shortcodes( string $html ): string {
		if ( ! str_contains( $html, '[' ) ) {
			return $html;
		}
		$removed = array();
		$remove  = static function ( array $tag ) use ( &$removed ): string {
			$name = $tag['name'];
			if ( shortcode_exists( $name ) || ! ( str_contains( $name, '_' ) || isset( $tag['attributes'] ) || ( '' !== $tag['close'] && isset( $removed[ $name ] ) ) ) ) {
				return $tag[0];
			}
			$removed[ $name ] = true;
			return '';
		};
		$code    = 0;
		$parts   = wp_html_split( $html );
		foreach ( $parts as $i => $part ) {
			if ( preg_match( '~^<(/?)(?:pre|code|textarea)\b~i', $part, $tag ) ) {
				$code = max( 0, $code + ( '' === $tag[1] ? 1 : -1 ) );
			} elseif ( 0 === $code && str_contains( $part, '[' ) && ! str_starts_with( $part, '<' ) ) {
				// Le doppie parentesi quadre sono il modo di WordPress per scrivere uno shortcode come testo.
				$parts[ $i ] = preg_replace_callback( '~(?<!\[)\[(?<close>/?)(?<name>[a-z][a-z0-9_-]*)(?<attributes>\s+[a-z][\w-]*=[^\[\]]*)?\s*/?\](?!\])~i', $remove, $part, -1, $count, PREG_UNMATCHED_AS_NULL ) ?? $part;
			}
		}
		return implode( '', $parts );
	}

	/**
	 * Testo senza tag ed entità.
	 *
	 * @param string $value Valore.
	 */
	public static function plain( string $value ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Testo semplice che conserva gli a capo tra i blocchi e la separazione tra le celle.
	 *
	 * @param string $html HTML renderizzato.
	 */
	public static function text( string $html ): string {
		$blocks = 'p|div|h[1-6]|li|tr|section|article|blockquote|figcaption|summary|dt|dd|caption|pre|table|ul|ol|dl';
		$html   = preg_replace(
			array(
				// Con la cella si chiudono anche i suoi paragrafi, che altrimenti manderebbero a capo.
				'~(?:\s|</(?:p|div)>|<br\s*/?>)*+</t[dh]>\s*(?=<t[dh]\b)~i',
				// Un elenco o una tabella possono iniziare subito dopo del testo, per esempio in una voce di elenco.
				"~<br\s*/?>|</(?:$blocks)>|<(?:ul|ol|dl|table|pre)\b[^>]*>~i",
			),
			array( self::CELL, "$0\n" ),
			$html
		);
		$text   = self::plain( (string) $html );
		$text   = preg_replace( array( '/[ \t\x{00A0}]+/u', '/\s*\n\s*/u', '/ ?' . self::CELL . ' ?/' ), array( ' ', "\n", ' | ' ), $text );
		return trim( (string) preg_replace( '/^ | $/m', '', (string) $text ) );
	}
}
