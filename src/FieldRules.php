<?php
/**
 * Regole di selezione dei custom field.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Un campo si sceglie per nome esatto o per prefisso. */
final class FieldRules {

	/**
	 * Il campo è tra quelli scelti?
	 *
	 * @param string   $key      Nome del campo.
	 * @param string[] $fields   Nomi esatti.
	 * @param string[] $prefixes Prefissi.
	 */
	public static function matches( string $key, array $fields, array $prefixes ): bool {
		if ( in_array( $key, $fields, true ) ) {
			return true;
		}
		foreach ( $prefixes as $prefix ) {
			if ( str_starts_with( $key, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Prefissi suggeriti dai campi ripetibili di ACF: "orari_0_giorno" dà "orari_".
	 *
	 * @param string[] $keys Nomi dei campi trovati.
	 * @return string[]
	 */
	public static function suggest_prefixes( array $keys ): array {
		$prefixes = array();
		foreach ( $keys as $key ) {
			if ( preg_match( '/^(.+?_)\d+_/', $key, $match ) ) {
				$prefixes[ $match[1] ] = true;
			}
		}
		$prefixes = array_map( 'strval', array_keys( $prefixes ) );
		sort( $prefixes );
		return $prefixes;
	}

	/**
	 * Campo interno che non descrive il contenuto?
	 *
	 * @param string $key   Nome del campo.
	 * @param string $value Valore grezzo.
	 */
	public static function is_internal( string $key, string $value ): bool {
		return (bool) preg_match( '/^_(concierge_chat|edit_|wp_|elementor|wpb_|oembed|encloseme|pingme)/', $key )
			// ACF salva accanto a ogni campo il riferimento alla sua definizione.
			|| ( str_starts_with( $key, '_' ) && preg_match( '/^field_\w+$/', $value ) );
	}
}
