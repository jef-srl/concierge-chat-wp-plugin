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

	/** Esito dell'ultima sincronizzazione completa, mostrato nel pannello. */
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
		add_action( self::ALL, array( $this, 'run_all' ), 10, 1 );
		add_action( self::CONFIG, array( $this, 'run_config' ), 10, 1 );
		add_action( self::EVALUATE, array( $this, 'run_evaluate' ), 10, 1 );

		// Una licenza nuova parte da zero: servono di nuovo configurazione e valutazioni.
		foreach ( array( 'add_option_', 'update_option_' ) as $event ) {
			add_action( $event . Settings::KNOWLEDGE, array( Settings::class, 'prune_confirmed' ), 5, 0 );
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

	/** Mette in coda la valutazione dei tipi scelti. */
	public static function push_evaluate(): void {
		if ( Settings::knowledge() ) {
			Evaluator::start();
			self::now( self::EVALUATE, array( 1 ) );
		}
	}

	/** Mette in coda l'invio della configurazione. */
	public static function push_config(): void {
		self::now( self::CONFIG, array( 1 ) );
	}

	/** Avvia la sincronizzazione completa, sostituendo quella in corso. */
	public static function push_all(): void {
		wp_unschedule_hook( self::ALL );
		update_option( self::PROGRESS, array( 'state' => 'running', 'done' => 0, 'errors' => 0, 'message' => '' ), false );
		self::now( self::ALL, array( 0 ) );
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
	 * Sincronizza tutti i contenuti, a blocchi.
	 *
	 * Un evento non può avviarne subito un altro da dentro WP-Cron: conviene elaborare
	 * più blocchi possibile e lasciare il resto al prossimo avvio di WP-Cron.
	 *
	 * @param int $after Ultimo ID già elaborato.
	 */
	public function run_all( int $after = 0 ): void {
		$progress = wp_parse_args(
			(array) get_option( self::PROGRESS, array() ),
			array( 'state' => 'running', 'done' => 0, 'errors' => 0, 'message' => '' )
		);
		$deadline = time() + self::MAX_SECONDS;

		do {
			$ids = $this->next_ids( $after );
			foreach ( $ids as $id ) {
				$after  = $id;
				$result = $this->syncer->sync( $id, true );
				if ( ! is_wp_error( $result ) ) {
					++$progress['done'];
					continue;
				}
				++$progress['errors'];
				$progress['message'] = $result->get_error_message();
				// Licenza non valida o limite raggiunto: anche i prossimi post fallirebbero.
				if ( self::is_blocking( $result ) ) {
					$progress['state'] = 'stopped';
					update_option( self::PROGRESS, $progress, false );
					return;
				}
				self::retry( self::POST, array( $id, 2 ), 1, $result );
				if ( time() >= $deadline ) {
					break;
				}
			}
			$more              = count( $ids ) === self::BATCH || end( $ids ) > $after;
			$progress['state'] = $more ? 'running' : 'done';
			update_option( self::PROGRESS, $progress, false );
		} while ( $more && time() < $deadline );

		if ( $more ) {
			self::now( self::ALL, array( $after ) );
		}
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
	 * Invia la configurazione.
	 *
	 * @param int $attempt Tentativo.
	 */
	public function run_config( int $attempt = 1 ): void {
		$result = $this->client->put_config( Settings::remote_config() );
		if ( is_wp_error( $result ) ) {
			self::retry( self::CONFIG, array( $attempt + 1 ), $attempt, $result );
		}
	}

	/**
	 * Prossimi post: quelli dei tipi scelti e quelli già inviati che potrebbero non farne più parte.
	 *
	 * @param int $after Ultimo ID già elaborato.
	 * @return int[]
	 */
	private function next_ids( int $after ): array {
		global $wpdb;
		$types  = array_keys( Settings::knowledge() );
		$places = $types ? implode( ',', array_fill( 0, count( $types ), '%s' ) ) : "''";
		// phpcs:disable WordPress.DB -- $places contiene solo segnaposto; la ricerca per ID crescente non è esprimibile con WP_Query.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.ID > %d AND ( m.meta_id IS NOT NULL OR ( p.post_type IN ($places) AND p.post_status NOT IN ('auto-draft', 'trash', 'inherit') ) )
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
