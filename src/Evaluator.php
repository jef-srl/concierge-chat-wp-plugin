<?php
/**
 * Valutazione di un campione prima della conferma.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Invia fino a tre esempi per tipo e conserva giudizio e stima del peso. */
final class Evaluator {

	public const OPTION = 'concierge_chat_evaluations';

	/**
	 * Costruttore.
	 *
	 * @param ApiClient       $client  Client delle API.
	 * @param DocumentBuilder $builder Costruttore del documento.
	 */
	public function __construct( private ApiClient $client, private DocumentBuilder $builder ) {}

	/**
	 * Ultimi risultati per tipo. Lo stato è pending, done, empty o error.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function results(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/** Segna come in corso tutti i tipi scelti. */
	public static function start(): void {
		update_option( self::OPTION, array_fill_keys( array_keys( Settings::knowledge() ), array( 'state' => 'pending' ) ), false );
	}

	/**
	 * Valuta i tipi in attesa.
	 *
	 * @return true|\WP_Error Errore temporaneo, da riprovare.
	 */
	public function run() {
		$retry = true;
		foreach ( Settings::knowledge() as $type => $config ) {
			$results = self::results();
			if ( 'pending' !== ( $results[ $type ]['state'] ?? 'pending' ) ) {
				continue;
			}
			$result = $this->evaluate( $type, $config );
			if ( is_wp_error( $result ) ) {
				if ( ApiClient::is_retryable( $result ) ) {
					$retry = $result;
					continue;
				}
				$result = array( 'state' => 'error', 'message' => $result->get_error_message() );
			}
			$results[ $type ] = $result;
			update_option( self::OPTION, $results, false );
		}
		return $retry;
	}

	/**
	 * Valuta un tipo.
	 *
	 * @param string               $type   Tipo di contenuto.
	 * @param array<string, mixed> $config Configurazione del tipo.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function evaluate( string $type, array $config ) {
		[ $posts, $total ] = $this->sample( $type, $config['statuses'] );
		if ( ! $posts ) {
			return array( 'state' => 'empty' );
		}
		$documents = array();
		foreach ( $posts as $post ) {
			$document = $this->builder->build( $post );
			if ( is_wp_error( $document ) ) {
				return $document;
			}
			$documents[] = $document;
		}
		$data = $this->client->evaluate(
			array(
				'type'      => $type,
				'prompt'    => $config['prompt'],
				'documents' => $documents,
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return array(
			'state'    => 'done',
			'data'     => $data,
			'estimate' => array(
				'documents' => $total,
				'tokens'    => $this->project( 'tokens', $data['samples'], $posts, $total, $type, $config['statuses'] ),
				'bytes'     => $this->project( 'bytes', $data['samples'], $posts, $total, $type, $config['statuses'] ),
			),
		);
	}

	/**
	 * Proietta sul tipo intero il peso degli esempi. La sola media sbaglierebbe molto quando
	 * pochi contenuti sono lunghissimi: la si corregge con la lunghezza media di tutti i post.
	 *
	 * @param string            $key      Misura: tokens o bytes.
	 * @param array<int, mixed> $samples  Esempi misurati, dal più corto al più lungo.
	 * @param \WP_Post[]        $posts    Post degli esempi, nello stesso ordine.
	 * @param int               $total    Totale dei contenuti.
	 * @param string            $type     Tipo di contenuto.
	 * @param string[]          $statuses Stati scelti.
	 */
	private function project( string $key, array $samples, array $posts, int $total, string $type, array $statuses ): int {
		global $wpdb;
		$sizes   = array_map( 'intval', array_column( $samples, $key ) );
		$lengths = array_map( static fn( \WP_Post $post ): int => strlen( $post->post_content ), $posts );
		$places  = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		// phpcs:disable WordPress.DB -- $places contiene solo segnaposto; WP_Query non calcola medie.
		$average = (float) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT AVG(LENGTH(post_content)) FROM {$wpdb->posts} WHERE post_type = %s AND post_password = '' AND post_status IN ($places)",
				array_merge( array( $type ), $statuses )
			)
		);
		// phpcs:enable
		$range = end( $lengths ) - reset( $lengths );
		$slope = $range > 0 ? max( 0, ( end( $sizes ) - reset( $sizes ) ) / $range ) : 0;
		$count = count( $sizes );
		$mean  = array_sum( $sizes ) / $count + $slope * ( $average - array_sum( $lengths ) / $count );
		return (int) round( max( 0, $mean ) * $total );
	}

	/**
	 * Sceglie un post corto, uno medio e il più lungo, che è il più utile per capire
	 * se i contenuti sono troppo grandi e quanto pesa ogni carattere in più.
	 *
	 * @param string   $type     Tipo di contenuto.
	 * @param string[] $statuses Stati scelti.
	 * @return array{0: \WP_Post[], 1: int} Post e totale dei contenuti.
	 */
	private function sample( string $type, array $statuses ): array {
		$by_length = static fn(): string => "LENGTH({$GLOBALS['wpdb']->posts}.post_content), {$GLOBALS['wpdb']->posts}.ID";
		$query     = static fn( int $offset ): \WP_Query => new \WP_Query(
			array(
				'post_type'           => $type,
				'post_status'         => $statuses,
				'has_password'        => false,
				'posts_per_page'      => 1,
				'offset'              => $offset,
				'ignore_sticky_posts' => true,
				'suppress_filters'    => false,
				// Letto da Polylang; WPML in background usa già la lingua principale.
				'lang'                => Language::main(),
			)
		);

		add_filter( 'posts_orderby', $by_length );
		$total   = $query( 0 )->found_posts;
		$posts   = array();
		$offsets = $total > 0 ? array_unique( array( intdiv( $total, 6 ), intdiv( $total, 2 ), $total - 1 ) ) : array();
		foreach ( $offsets as $offset ) {
			$posts = array_merge( $posts, $query( $offset )->posts );
		}
		remove_filter( 'posts_orderby', $by_length );

		return array( array_values( array_filter( $posts, array( Settings::class, 'is_in_scope' ) ) ), $total );
	}
}
