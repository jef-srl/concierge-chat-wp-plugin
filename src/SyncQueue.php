<?php
/**
 * Coda di sincronizzazione su WP-Cron.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat;

defined( 'ABSPATH' ) || exit;

/** Eventi una tantum: singolo post, tutti i contenuti, configurazione, valutazioni. */
final class SyncQueue {

	public const POST     = 'concierge_chat_sync_post';
	public const ALL      = 'concierge_chat_sync_all';
	public const CONFIG   = 'concierge_chat_push_config';
	public const EVALUATE = 'concierge_chat_evaluate';

	/** Esito dell'ultimo invio massivo per tipo, mostrato nel pannello. La chiave vuota vale per tutti i tipi. */
	public const PROGRESS = 'concierge_chat_sync_progress';

	private const BATCH        = 20;
	private const MAX_SECONDS  = 20;
	private const MAX_ATTEMPTS = 5;

	/**
	 * Costruttore.
	 *
	 * @param Syncer    $syncer    Sincronizzatore.
	 * @param ApiClient $client    Client delle API.
	 * @param Evaluator $evaluator Valutatore dei campioni.
	 */
	public function __construct( private Syncer $syncer, private ApiClient $client, private Evaluator $evaluator ) {}

	/** Registra i gestori degli eventi. */
	public function register(): void {
		add_action( self::POST, array( $this, 'run_post' ), 10, 2 );
		add_action( self::ALL, array( $this, 'run_all' ), 10, 3 );
		add_action( self::CONFIG, array( $this, 'run_config' ), 10, 1 );
		add_action( self::EVALUATE, array( $this, 'run_evaluate' ), 10, 1 );

		// Una licenza nuova parte da zero: servono di nuovo configurazione e valutazioni.
		foreach ( array( 'add_option_', 'update_option_' ) as $event ) {
			add_action( $event . Settings::KNOWLEDGE, array( Settings::class, 'prune_confirmed' ), 5, 0 );
			add_action( $event . Settings::LICENSE, array( Syncer::class, 'forget' ), 5, 0 );
			foreach ( array( Settings::PROMPTS, Settings::LICENSE, Settings::KNOWLEDGE, Settings::CONFIRMED ) as $option ) {
				add_action( $event . $option, array( self::class, 'push_config' ), 10, 0 );
			}
			foreach ( array( Settings::LICENSE, Settings::KNOWLEDGE ) as $option ) {
				add_action( $event . $option, array( self::class, 'push_evaluate' ), 10, 0 );
			}
		}
	}

	/**
	 * Mette in coda un post, da eseguire subito in background.
	 *
	 * @param int $post_id ID del post.
	 */
	public static function push_post( int $post_id ): void {
		self::now( self::POST, array( $post_id, 1 ) );
	}

	/**
	 * Mette in coda la valutazione di un tipo, o di tutti quelli scelti.
	 *
	 * @param string $type Tipo di contenuto, vuoto per tutti.
	 */
	public static function push_evaluate( string $type = '' ): void {
		if ( Settings::knowledge() ) {
			Evaluator::start( $type );
			self::now( self::EVALUATE, array( 1 ) );
		}
	}

	/** Mette in coda l'invio della configurazione. */
	public static function push_config(): void {
		self::now( self::CONFIG, array( 1 ) );
	}

	/**
	 * Avvia un invio massivo. Quello nuovo sostituisce il precedente dello stesso tipo;
	 * l'invio di tutti i tipi li sostituisce tutti.
	 *
	 * @param string $type  Tipo di contenuto, vuoto per tutti.
	 * @param bool   $force Reinvia anche i contenuti che non sono cambiati.
	 */
	public static function push_all( string $type = '', bool $force = false ): void {
		$run = uniqid();
		$new = array(
			'state'     => 'running',
			'run'       => $run,
			'force'     => $force,
			'sent'      => 0,
			'unchanged' => 0,
			'removed'   => 0,
			'errors'    => 0,
			'message'   => '',
		);
		update_option( self::PROGRESS, '' === $type ? array( '' => $new ) : array( $type => $new ) + self::progress(), false );
		self::now( self::ALL, array( 0, $type, $run ) );
	}

	/**
	 * Ultimi invii massivi.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function progress(): array {
		return array_filter( (array) get_option( self::PROGRESS, array() ), 'is_array' );
	}

	/** Toglie tutti gli eventi in coda. */
	public static function clear(): void {
		foreach ( array( self::POST, self::ALL, self::CONFIG, self::EVALUATE ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * Gestisce un singolo post.
	 *
	 * @param int $post_id ID del post.
	 * @param int $attempt Tentativo.
	 */
	public function run_post( int $post_id, int $attempt = 1 ): void {
		$result = $this->syncer->sync( $post_id );
		if ( is_wp_error( $result ) ) {
			self::retry( self::POST, array( $post_id, $attempt + 1 ), $attempt, $result );
		}
	}

	/**
	 * Invia i contenuti di un tipo o di tutti, a blocchi.
	 *
	 * Un evento non può avviarne subito un altro da dentro WP-Cron: conviene elaborare
	 * più blocchi possibile e lasciare il resto al prossimo avvio di WP-Cron.
	 *
	 * @param int    $after Ultimo ID già elaborato.
	 * @param string $type  Tipo di contenuto, vuoto per tutti.
	 * @param string $run   Identificativo dell'invio.
	 */
	public function run_all( int $after = 0, string $type = '', string $run = '' ): void {
		$progress = self::progress()[ $type ] ?? null;
		if ( null === $progress || $progress['run'] !== $run ) {
			return; // Sostituito da un invio più recente.
		}
		$deadline = time() + self::MAX_SECONDS;

		do {
			$ids = $this->next_ids( $after, $type );
			foreach ( $ids as $id ) {
				$after  = $id;
				$result = $this->syncer->sync( $id, $progress['force'] );
				if ( ! is_wp_error( $result ) ) {
					if ( isset( $progress[ $result ] ) ) {
						++$progress[ $result ];
					}
					continue;
				}
				++$progress['errors'];
				$progress['message'] = $result->get_error_message();
				// Licenza non valida o limite raggiunto: anche i prossimi post fallirebbero.
				if ( self::is_blocking( $result ) ) {
					$progress['state'] = 'stopped';
					self::save_progress( $type, $progress );
					return;
				}
				self::retry( self::POST, array( $id, 2 ), 1, $result );
				if ( time() >= $deadline ) {
					break;
				}
			}
			$more              = count( $ids ) === self::BATCH || end( $ids ) > $after;
			$progress['state'] = $more ? 'running' : 'done';
			$current           = self::save_progress( $type, $progress );
		} while ( $current && $more && time() < $deadline );

		if ( $current && $more ) {
			self::now( self::ALL, array( $after, $type, $run ) );
		}
	}

	/**
	 * Salva l'avanzamento, se nel frattempo non è partito un invio più recente.
	 *
	 * @param string               $type     Tipo di contenuto, vuoto per tutti.
	 * @param array<string, mixed> $progress Avanzamento.
	 * @return bool L'invio è ancora quello corrente?
	 */
	private static function save_progress( string $type, array $progress ): bool {
		// Il pannello può averlo cambiato in un'altra richiesta.
		wp_cache_delete( self::PROGRESS, 'options' );
		$all = self::progress();
		if ( ( $all[ $type ]['run'] ?? '' ) !== $progress['run'] ) {
			return false;
		}
		update_option( self::PROGRESS, array( $type => $progress ) + $all, false );
		return true;
	}

	/**
	 * L'errore riguarda la licenza o il piano, non il singolo post?
	 *
	 * @param \WP_Error $error Errore.
	 */
	private static function is_blocking( \WP_Error $error ): bool {
		return 'concierge_chat_not_configured' === $error->get_error_code()
			|| in_array( (int) ( $error->get_error_data()['status'] ?? 0 ), array( 401, 402, 403 ), true );
	}

	/**
	 * Valuta i tipi scelti.
	 *
	 * @param int $attempt Tentativo.
	 */
	public function run_evaluate( int $attempt = 1 ): void {
		$result = $this->evaluator->run();
		if ( is_wp_error( $result ) ) {
			self::retry( self::EVALUATE, array( $attempt + 1 ), $attempt, $result );
		}
	}

	/**
	 * Invia la configurazione e le definizioni delle tassonomie.
	 *
	 * @param int $attempt Tentativo.
	 */
	public function run_config( int $attempt = 1 ): void {
		$result = $this->client->put_config( Settings::remote_config() );
		if ( ! is_wp_error( $result ) ) {
			$result = $this->client->put_taxonomies( Settings::remote_taxonomies() );
		}
		if ( is_wp_error( $result ) ) {
			self::retry( self::CONFIG, array( $attempt + 1 ), $attempt, $result );
		}
	}

	/**
	 * Prossimi post: quelli dei tipi scelti e quelli già inviati che potrebbero non farne più parte.
	 *
	 * @param int    $after Ultimo ID già elaborato.
	 * @param string $type  Tipo di contenuto, vuoto per tutti.
	 * @return int[]
	 */
	private function next_ids( int $after, string $type ): array {
		global $wpdb;
		$types  = '' === $type ? array_keys( Settings::knowledge() ) : array( $type );
		$places = $types ? implode( ',', array_fill( 0, count( $types ), '%s' ) ) : "''";
		// Con un tipo solo, i post già inviati degli altri tipi non c'entrano.
		$others = '' === $type ? 'm.meta_id IS NOT NULL OR' : '';
		// phpcs:disable WordPress.DB -- $places contiene solo segnaposto e $others è fisso; la ricerca per ID crescente non è esprimibile con WP_Query.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.ID > %d AND ( $others ( p.post_type IN ($places) AND ( m.meta_id IS NOT NULL OR p.post_status NOT IN ('auto-draft', 'trash', 'inherit') ) ) )
				ORDER BY p.ID LIMIT %d",
				array_merge( array( Syncer::META_HASH, $after ), $types, array( self::BATCH ) )
			)
		);
		// phpcs:enable
		return array_map( 'intval', $ids );
	}

	/**
	 * Riprova più tardi, se l'errore è temporaneo: 1, 5, 25 e 125 minuti.
	 *
	 * @param string          $hook    Evento.
	 * @param array<int, int> $args    Argomenti del prossimo tentativo.
	 * @param int             $attempt Tentativo appena fallito.
	 * @param \WP_Error       $error   Errore.
	 */
	private static function retry( string $hook, array $args, int $attempt, \WP_Error $error ): void {
		if ( $attempt < self::MAX_ATTEMPTS && ApiClient::is_retryable( $error ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS * 5 ** ( $attempt - 1 ), $hook, $args );
		}
	}

	/**
	 * Crea un evento immediato e avvia WP-Cron a fine richiesta.
	 *
	 * @param string          $hook Evento.
	 * @param array<int, int> $args Argomenti.
	 */
	private static function now( string $hook, array $args ): void {
		// WordPress scarta da solo un evento uguale già in coda: salvataggi ravvicinati danno un invio solo.
		wp_schedule_single_event( time(), $hook, $args );
		if ( ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && ! has_action( 'shutdown', 'spawn_cron' ) ) {
			add_action( 'shutdown', 'spawn_cron', 10, 0 );
		}
	}
}
