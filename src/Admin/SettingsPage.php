<?php
/**
 * Pannello del plugin.
 *
 * @package ConciergeChat
 */

namespace ConciergeChat\Admin;

use ConciergeChat\Account;
use ConciergeChat\Acf;
use ConciergeChat\Evaluator;
use ConciergeChat\FieldRules;
use ConciergeChat\FieldSampler;
use ConciergeChat\Settings;
use ConciergeChat\Shortcode;
use ConciergeChat\SyncQueue;
use ConciergeChat\SyncStatus;

defined( 'ABSPATH' ) || exit;

/** Quattro schede: knowledge, risposte, licenza, abbonamento. */
final class SettingsPage {

	private const SLUG   = 'concierge-chat';
	private const ACTION = 'concierge_chat_action';

	/**
	 * Costruttore.
	 *
	 * @param Account      $account Stato dell'abbonamento.
	 * @param FieldSampler $sampler Campionatore dei campi.
	 */
	public function __construct( private Account $account, private FieldSampler $sampler ) {}

	/** Registra menu, impostazioni e azioni. */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'settings' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'action' ) );
		add_filter(
			'plugin_action_links_' . plugin_basename( CONCIERGE_CHAT_FILE ),
			static fn( array $links ): array => array_merge( array( '<a href="' . esc_url( self::url( 'knowledge' ) ) . '">' . esc_html__( 'Impostazioni', 'concierge-chat' ) . '</a>' ), $links )
		);
	}

	/** Voce di menu. */
	public function menu(): void {
		add_menu_page( 'Concierge Chat', 'Concierge Chat', 'manage_options', self::SLUG, array( $this, 'page' ), 'dashicons-format-chat', 80 );
	}

	/** Un gruppo per scheda, così salvarne una non tocca le altre. */
	public function settings(): void {
		register_setting( 'concierge_chat_knowledge', Settings::KNOWLEDGE, array( 'type' => 'array', 'sanitize_callback' => array( Settings::class, 'sanitize_knowledge' ) ) );
		register_setting( 'concierge_chat_license', Settings::LICENSE, array( 'type' => 'string', 'sanitize_callback' => array( Settings::class, 'sanitize_license' ) ) );
		register_setting( 'concierge_chat_prompts', Settings::PROMPTS, array( 'type' => 'array', 'sanitize_callback' => array( Settings::class, 'sanitize_prompts' ) ) );
	}

	/** Pulsanti del pannello. */
	public function action(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permessi insufficienti.', 'concierge-chat' ), 403 );
		}
		// "azione" oppure "azione:tipo".
		[ $do, $type ] = explode( ':', sanitize_text_field( wp_unslash( $_POST['do'] ?? '' ) ) . ':' );
		if ( 'refresh' === $do ) {
			$this->account->refresh();
			wp_safe_redirect( self::url( 'account' ) );
			exit;
		}
		if ( '' === $type || isset( Settings::knowledge()[ $type ] ) ) {
			if ( 'evaluate' === $do ) {
				SyncQueue::push_evaluate( $type );
			} elseif ( 'send' === $do || 'resend' === $do ) {
				Settings::confirm( $type );
				SyncQueue::push_all( $type, 'resend' === $do );
			}
		}
		wp_safe_redirect( self::url( 'knowledge' ) . '#concierge-' . ( '' === $type ? 'summary' : $type ) );
		exit;
	}

	/** Pagina con le schede. */
	public function page(): void {
		$tabs = array(
			'knowledge' => __( 'Knowledge', 'concierge-chat' ),
			'prompts'   => __( 'Risposte', 'concierge-chat' ),
			'license'   => __( 'Licenza e shortcode', 'concierge-chat' ),
			'account'   => __( 'Abbonamento', 'concierge-chat' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo navigazione.
		$current = sanitize_key( $_GET['tab'] ?? '' );
		$current = isset( $tabs[ $current ] ) ? $current : 'knowledge';

		echo '<div class="wrap"><h1>Concierge Chat</h1>';
		settings_errors();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $tab => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( $tab ) ), $tab === $current ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		$this->{$current}();
		echo '</div>';
	}

	/** Scheda Knowledge. */
	private function knowledge(): void {
		$saved   = Settings::knowledge();
		$results = Evaluator::results();
		$counts  = array();
		foreach ( array_keys( $saved ) as $name ) {
			$counts[ $name ] = SyncStatus::of( $name );
		}

		echo '<p>' . esc_html__( 'Scegli i contenuti che il chatbot può usare per rispondere. I pulsanti di test e invio usano le impostazioni salvate.', 'concierge-chat' ) . '</p>';
		echo '<form method="post" action="options.php">';
		settings_fields( 'concierge_chat_knowledge' );
		foreach ( Settings::available_types() as $type ) {
			$name = $type->name;
			echo '<div class="card" style="max-width:none" id="concierge-' . esc_attr( $name ) . '">';
			$this->type_row( $type, $saved[ $name ] ?? null );
			if ( isset( $saved[ $name ] ) ) {
				self::type_status( $name, $results[ $name ] ?? array( 'state' => 'pending' ), $counts[ $name ] );
			}
			echo '</div>';
		}
		submit_button();
		echo '</form>';

		if ( $saved ) {
			// I pulsanti nelle schede stanno nel form delle impostazioni ma inviano questo.
			echo '<form method="post" id="' . esc_attr( self::ACTION ) . '" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( self::ACTION );
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"></form>';
			self::summary( array_keys( $saved ), $results, $counts );
		}
	}

	/**
	 * Test, stima, stato di invio e pulsanti di un tipo.
	 *
	 * @param string               $name   Tipo di contenuto.
	 * @param array<string, mixed> $result Ultima valutazione.
	 * @param array<string, int>   $count  Conteggi di SyncStatus.
	 */
	private static function type_status( string $name, array $result, array $count ): void {
		$confirmed = in_array( $name, Settings::confirmed(), true );

		echo '<hr><h3>' . esc_html__( 'Test e stima', 'concierge-chat' ) . '</h3>';
		if ( 'done' === $result['state'] ) {
			/* translators: 1: giudizio, 2: contenuti, token e peso. */
			echo '<p><strong>' . esc_html( sprintf( __( 'Qualità: %1$s. Stima: %2$s.', 'concierge-chat' ), self::rating( $result ), self::weight( $result['estimate'] ) ) ) . '</strong></p><ul class="ul-disc">';
			foreach ( $result['data']['samples'] as $sample ) {
				/* translators: 1: titolo, 2: token. */
				echo '<li>' . esc_html( sprintf( __( '%1$s: %2$s token', 'concierge-chat' ), $sample['title'], number_format_i18n( (int) $sample['tokens'] ) ) );
				foreach ( $sample['issues'] as $issue ) {
					echo '<br><span class="description">' . esc_html( $issue['message'] ) . '</span>';
				}
				echo '</li>';
			}
			echo '</ul>';
		} else {
			echo '<p>' . esc_html( self::rating( $result ) ) . '</p>';
		}

		echo '<h3>' . esc_html__( 'Invio', 'concierge-chat' ) . '</h3><p>';
		/* translators: 1: inviati, 2: totale, 3: mai inviati, 4: modificati dopo l'invio, 5: con errori. */
		echo esc_html( sprintf( __( 'Inviati %1$d di %2$d. Mai inviati: %3$d. Modificati dopo l\'invio: %4$d. Con errori: %5$d.', 'concierge-chat' ), $count['sent'], $count['total'], $count['total'] - $count['sent'], $count['changed'], $count['errors'] ) );
		echo '</p>';
		self::progress_line( $name );

		echo '<p>';
		self::bulk_button( "evaluate:$name", __( 'Ripeti il test', 'concierge-chat' ) );
		self::bulk_button( "send:$name", $confirmed ? __( 'Invia nuovi e modificati', 'concierge-chat' ) : __( 'Conferma e invia', 'concierge-chat' ), $confirmed ? '' : 'button-primary' );
		if ( $count['sent'] > 0 ) {
			self::bulk_button( "resend:$name", __( 'Reinvia tutti', 'concierge-chat' ) );
		}
		echo '</p>';
	}

	/**
	 * Riepilogo di tutti i tipi, con i pulsanti che li riguardano tutti.
	 *
	 * @param string[]                            $types   Tipi abilitati.
	 * @param array<string, array<string, mixed>> $results Valutazioni.
	 * @param array<string, array<string, int>>   $counts  Conteggi di SyncStatus.
	 */
	private static function summary( array $types, array $results, array $counts ): void {
		$pending  = array_diff( $types, Settings::confirmed() );
		$total    = array_fill( 0, 5, 0 );
		$headings = array(
			__( 'Tipo', 'concierge-chat' ),
			__( 'Qualità', 'concierge-chat' ),
			__( 'Contenuti', 'concierge-chat' ),
			__( 'Inviati', 'concierge-chat' ),
			__( 'Da inviare', 'concierge-chat' ),
			__( 'Token stimati', 'concierge-chat' ),
			__( 'Peso stimato', 'concierge-chat' ),
		);

		echo '<hr><h2 id="concierge-summary">' . esc_html__( 'Riepilogo', 'concierge-chat' ) . '</h2>';
		echo '<p>' . esc_html__( 'I contenuti di un tipo si inviano solo dopo la conferma. Da quel momento pubblicazioni e modifiche partono da sole. Il peso è una stima basata su un massimo di tre esempi per tipo.', 'concierge-chat' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $headings as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $types as $name ) {
			$result = $results[ $name ] ?? array( 'state' => 'pending' );
			$count  = $counts[ $name ];
			$row    = array(
				$count['total'],
				$count['sent'],
				$count['total'] - $count['sent'] + $count['changed'],
				(int) ( $result['estimate']['tokens'] ?? 0 ),
				(int) ( $result['estimate']['bytes'] ?? 0 ),
			);
			$total  = array_map( static fn( int $a, int $b ): int => $a + $b, $total, $row );
			echo '<tr><th scope="row">' . esc_html( self::type_label( $name ) ) . '</th><td>' . esc_html( self::rating( $result ) ) . '</td>';
			self::number_cells( $row );
			echo '</tr>';
		}
		echo '</tbody><tfoot><tr><th scope="row" colspan="2">' . esc_html__( 'Totale', 'concierge-chat' ) . '</th>';
		self::number_cells( $total );
		echo '</tr></tfoot></table>';

		if ( $pending ) {
			/* translators: %s: elenco di tipi di contenuto. */
			echo '<p><strong>' . esc_html( sprintf( __( 'Da confermare: %s', 'concierge-chat' ), implode( ', ', array_map( array( self::class, 'type_label' ), $pending ) ) ) ) . '</strong></p>';
		}
		self::progress_line( '' );
		echo '<p>';
		self::bulk_button( 'evaluate', __( 'Ripeti tutti i test', 'concierge-chat' ) );
		self::bulk_button( 'send', $pending ? __( 'Conferma e invia tutto', 'concierge-chat' ) : __( 'Invia nuovi e modificati', 'concierge-chat' ), 'button-primary' );
		if ( array_sum( array_column( $counts, 'sent' ) ) > 0 ) {
			self::bulk_button( 'resend', __( 'Reinvia tutto', 'concierge-chat' ) );
		}
		echo '</p>';
	}

	/**
	 * Giudizio leggibile, o motivo per cui manca.
	 *
	 * @param array<string, mixed> $result Valutazione.
	 */
	private static function rating( array $result ): string {
		$labels = array(
			'good'    => __( 'Buona', 'concierge-chat' ),
			'fair'    => __( 'Da migliorare', 'concierge-chat' ),
			'poor'    => __( 'Insufficiente', 'concierge-chat' ),
			'pending' => __( 'Test in corso: ricarica la pagina tra qualche secondo.', 'concierge-chat' ),
			'empty'   => __( 'Nessun contenuto da inviare.', 'concierge-chat' ),
		);
		$key    = 'done' === $result['state'] ? $result['data']['rating'] : $result['state'];
		return $labels[ $key ] ?? (string) ( $result['message'] ?? $key );
	}

	/**
	 * Esito dell'ultimo invio massivo.
	 *
	 * @param string $type Tipo di contenuto, vuoto per tutti.
	 */
	private static function progress_line( string $type ): void {
		$progress = SyncQueue::progress()[ $type ] ?? null;
		if ( null === $progress ) {
			return;
		}
		$labels = array(
			'running' => __( 'In corso, ricarica la pagina per aggiornare', 'concierge-chat' ),
			'done'    => __( 'Completato', 'concierge-chat' ),
			'stopped' => __( 'Interrotto', 'concierge-chat' ),
		);
		/* translators: 1: stato, 2: inviati, 3: invariati, 4: tolti, 5: errori, 6: ultimo errore. */
		$text = __( 'Ultimo invio massivo. %1$s: %2$d inviati, %3$d invariati, %4$d tolti, %5$d errori. %6$s', 'concierge-chat' );
		echo '<p>' . esc_html( trim( sprintf( $text, $labels[ $progress['state'] ] ?? '', $progress['sent'], $progress['unchanged'], $progress['removed'], $progress['errors'], $progress['message'] ) ) ) . '</p>';
	}

	/**
	 * Pulsante collegato al form delle azioni.
	 *
	 * @param string $action Azione, con il tipo dopo i due punti.
	 * @param string $label  Etichetta.
	 * @param string $style  Classe aggiuntiva.
	 */
	private static function bulk_button( string $action, string $label, string $style = '' ): void {
		$warning = str_starts_with( $action, 'resend' ) ? __( 'Reinviare anche i contenuti che non sono cambiati? Su siti grandi può richiedere tempo.', 'concierge-chat' ) : '';
		printf(
			'<button type="submit" form="%s" name="do" value="%s" class="button %s"%s>%s</button> ',
			esc_attr( self::ACTION ),
			esc_attr( $action ),
			esc_attr( $style ),
			'' === $warning ? '' : ' onclick="return confirm(\'' . esc_js( $warning ) . '\')"',
			esc_html( $label )
		);
	}

	/**
	 * Nome leggibile di un tipo.
	 *
	 * @param string $name Tipo di contenuto.
	 */
	private static function type_label( string $name ): string {
		$type = get_post_type_object( $name );
		return $type ? $type->labels->name : $name;
	}

	/**
	 * Impostazioni di un tipo di contenuto.
	 *
	 * @param \WP_Post_Type             $type   Tipo.
	 * @param array<string, mixed>|null $config Configurazione, null se non abilitato.
	 */
	private function type_row( \WP_Post_Type $type, ?array $config ): void {
		$name     = Settings::KNOWLEDGE . '[' . $type->name . ']';
		$always   = Settings::ALWAYS_ON === $type->name;
		$enabled  = $always || null !== $config;
		$config   = wp_parse_args( (array) $config, array( 'prompt' => '', 'statuses' => array( 'publish' ), 'taxonomies' => array(), 'fields' => array(), 'prefixes' => array() ) );
		$fields   = $this->fields( $type->name );
		$prefixes = FieldRules::suggest_prefixes( array_keys( $fields ) );

		echo '<h2 class="title" style="margin-top:0">';
		printf( '<input type="hidden" name="%s[form]" value="1">', esc_attr( $name ) );
		printf( '<label><input type="checkbox" name="%s[enabled]" value="1" %s %s> %s</label> <code>%s</code></h2>', esc_attr( $name ), checked( $enabled, true, false ), disabled( $always, true, false ), esc_html( $type->labels->name ), esc_html( $type->name ) );
		printf( '<details%s><summary>%s</summary>', $enabled ? ' open' : '', esc_html__( 'Prompt, stati, tassonomie e custom field', 'concierge-chat' ) );

		if ( $always ) {
			echo '<p class="description">' . esc_html__( 'Le pagine fanno sempre parte della knowledge.', 'concierge-chat' ) . '</p>';
		}
		printf(
			'<p><label><strong>%s</strong><br><textarea name="%s[prompt]" rows="3" class="large-text">%s</textarea></label></p>',
			esc_html__( 'Prompt: cosa rappresenta questo tipo di contenuto', 'concierge-chat' ),
			esc_attr( $name ),
			esc_textarea( $config['prompt'] )
		);
		self::checkboxes( __( 'Stati', 'concierge-chat' ), $name . '[statuses][]', Settings::available_statuses(), $config['statuses'] );
		echo '<p class="description">' . esc_html__( 'Attenzione: il chatbot può rivelare ai visitatori anche i contenuti non pubblicati che includi.', 'concierge-chat' ) . '</p>';

		$taxonomies = wp_list_pluck( get_object_taxonomies( $type->name, 'objects' ), 'label' );
		self::checkboxes( __( 'Tassonomie', 'concierge-chat' ), $name . '[taxonomies][]', $taxonomies, $config['taxonomies'] );

		$hidden = array_filter( $fields, static fn( $key ): bool => str_starts_with( (string) $key, '_' ), ARRAY_FILTER_USE_KEY );
		self::checkboxes( __( 'Custom field per nome esatto', 'concierge-chat' ), $name . '[fields][]', array_diff_key( $fields, $hidden ), $config['fields'] );
		echo '<p class="description">' . esc_html__( 'Attenzione: il chatbot può rivelare ai visitatori il valore di ogni campo che scegli, per nome o per prefisso. Non includere note interne o dati riservati.', 'concierge-chat' ) . '</p>';
		/* translators: %d: numero di contenuti letti. */
		echo '<p class="description">' . esc_html( sprintf( __( 'L\'elenco contiene i campi definiti con ACF e quelli compilati nei %d contenuti più recenti. Se ne manca uno, scrivilo qui sotto.', 'concierge-chat' ), FieldSampler::SAMPLE_SIZE ) ) . '</p>';
		if ( $hidden ) {
			$chosen = array_intersect( $config['fields'], array_map( 'strval', array_keys( $hidden ) ) );
			/* translators: %d: numero di campi. */
			printf( '<details%s><summary>%s</summary>', $chosen ? ' open' : '', esc_html( sprintf( __( 'Campi nascosti (%d)', 'concierge-chat' ), count( $hidden ) ) ) );
			self::checkboxes( __( 'Il nome inizia con "_": di solito sono dati tecnici o riservati', 'concierge-chat' ), $name . '[fields][]', $hidden, $config['fields'] );
			echo '</details>';
		}
		self::textarea( $name . '[fields_extra]', __( 'Altri nomi, uno per riga', 'concierge-chat' ), array_diff( $config['fields'], array_map( 'strval', array_keys( $fields ) ) ) );

		self::checkboxes( __( 'Custom field per prefisso', 'concierge-chat' ), $name . '[prefixes][]', array_combine( $prefixes, $prefixes ), $config['prefixes'] );
		self::textarea( $name . '[prefixes_extra]', __( 'Altri prefissi, uno per riga', 'concierge-chat' ), array_diff( $config['prefixes'], $prefixes ) );
		echo '</details>';
	}

	/**
	 * Campi da proporre: quelli compilati di recente e quelli definiti con ACF.
	 *
	 * @param string $post_type Tipo di contenuto.
	 * @return array<string, string> Descrizione per nome del campo.
	 */
	private function fields( string $post_type ): array {
		$labels  = Acf::labels( $post_type );
		$samples = $this->sampler->sample( $post_type );
		$fields  = array();
		foreach ( array_keys( $samples + $labels ) as $key ) {
			$fields[ $key ] = $key
				. ( empty( $labels[ $key ] ) ? '' : ': ' . $labels[ $key ] )
				. ( isset( $samples[ $key ] ) ? ' (' . wp_html_excerpt( $samples[ $key ], 40, '…' ) . ')' : '' );
		}
		ksort( $fields );
		return $fields;
	}

	/** Scheda Risposte. */
	private function prompts(): void {
		$prompts = Settings::prompts();
		echo '<form method="post" action="options.php">';
		settings_fields( 'concierge_chat_prompts' );
		echo '<table class="form-table" role="presentation">';
		self::prompt_row( 'site', __( 'Di cosa parla il sito', 'concierge-chat' ), __( 'Spiega chi siete, cosa offrite e a chi si rivolge il sito.', 'concierge-chat' ), $prompts['site'] );
		self::prompt_row( 'answers', __( 'Come deve rispondere', 'concierge-chat' ), __( 'Indica tono, lunghezza e cosa fare quando la risposta non è nei contenuti.', 'concierge-chat' ), $prompts['answers'] );
		echo '</table>';
		submit_button();
		echo '</form>';
	}

	/** Scheda Licenza e shortcode. */
	private function license(): void {
		$key = Settings::license_key();
		if ( defined( 'CONCIERGE_CHAT_LICENSE_KEY' ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Il codice di licenza è definito in wp-config.php e prevale su quello salvato qui.', 'concierge-chat' ) . '</p></div>';
		}
		echo '<form method="post" action="options.php">';
		settings_fields( 'concierge_chat_license' );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="concierge-license">' . esc_html__( 'Codice di licenza', 'concierge-chat' ) . '</label></th><td>';
		printf( '<input type="password" id="concierge-license" class="regular-text" name="%s[key]" autocomplete="off" placeholder="%s">', esc_attr( Settings::LICENSE ), esc_attr( '' === $key ? '' : '••••••••' . substr( $key, -4 ) ) );
		if ( '' !== $key ) {
			echo '<p class="description">' . esc_html__( 'Lascia vuoto per conservare il codice salvato.', 'concierge-chat' ) . '</p>';
			printf( '<p><label><input type="checkbox" name="%s[remove]" value="1"> %s</label></p>', esc_attr( Settings::LICENSE ), esc_html__( 'Rimuovi il codice salvato', 'concierge-chat' ) );
		}
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Shortcode', 'concierge-chat' ) . '</th><td><code>[' . esc_html( Shortcode::TAG ) . ']</code>';
		echo '<p class="description">' . esc_html__( 'Inseriscilo nelle pagine, o nel tema con do_shortcode(), dove vuoi far comparire la chat.', 'concierge-chat' ) . '</p></td></tr></table>';
		submit_button();
		echo '</form>';
	}

	/** Scheda Abbonamento. */
	private function account(): void {
		$state = $this->account->fresh();
		$data  = $state['data'];
		if ( '' !== $state['error'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $state['error'] ) . '</p></div>';
		}
		if ( $data ) {
			$statuses = array(
				'active'    => __( 'Attiva', 'concierge-chat' ),
				'expired'   => __( 'Scaduta', 'concierge-chat' ),
				'suspended' => __( 'Sospesa', 'concierge-chat' ),
			);
			$status   = (string) ( $data['status'] ?? '' );
			$expires  = strtotime( (string) ( $data['expires_at'] ?? '' ) );
			$analyses = $data['usage']['analyses'] ?? array();
			$bonus    = (int) ( $analyses['bonus'] ?? 0 );
			$rows     = array(
				__( 'Licenza', 'concierge-chat' )          => $statuses[ $status ] ?? $status,
				__( 'Piano', 'concierge-chat' )            => (string) ( $data['plan']['name'] ?? '' ),
				__( 'Scadenza', 'concierge-chat' )         => $expires ? wp_date( get_option( 'date_format' ), $expires ) : '',
				__( 'Peso della knowledge', 'concierge-chat' ) => self::weight( $data['knowledge'] ?? array() ),
				__( 'Contenuti nella knowledge', 'concierge-chat' ) => self::usage( $data['usage']['documents'] ?? array() ),
				__( 'Analisi nel mese', 'concierge-chat' ) => self::usage( $analyses ),
				__( 'Bonus iniziale', 'concierge-chat' )   => $bonus ? sprintf(
					/* translators: %s: numero di analisi. */
					_n( '%s analisi disponibile', '%s analisi disponibili', $bonus, 'concierge-chat' ),
					number_format_i18n( $bonus )
				) : '',
				__( 'Interrogazioni nel mese', 'concierge-chat' ) => self::usage( $data['usage']['chat_queries'] ?? array() ),
			);
			echo '<table class="form-table" role="presentation">';
			foreach ( $rows as $label => $value ) {
				printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $label ), esc_html( '' === $value ? '—' : $value ) );
			}
			echo '</table>';
		}
		self::action_button( 'refresh', __( 'Aggiorna', 'concierge-chat' ) );
	}

	/**
	 * Riga di un prompt.
	 *
	 * @param string $key   Chiave.
	 * @param string $label Etichetta.
	 * @param string $help  Aiuto.
	 * @param string $value Valore.
	 */
	private static function prompt_row( string $key, string $label, string $help, string $value ): void {
		printf(
			'<tr><th scope="row"><label for="concierge-%1$s">%2$s</label></th><td><textarea id="concierge-%1$s" name="%3$s[%1$s]" rows="8" class="large-text">%4$s</textarea><p class="description">%5$s</p></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( Settings::PROMPTS ),
			esc_textarea( $value ),
			esc_html( $help )
		);
	}

	/**
	 * Gruppo di caselle.
	 *
	 * @param string                $legend  Titolo.
	 * @param string                $name    Nome del campo.
	 * @param array<string, string> $options Etichette per valore.
	 * @param string[]              $checked Valori scelti.
	 */
	private static function checkboxes( string $legend, string $name, array $options, array $checked ): void {
		echo '<fieldset style="margin:16px 0 8px"><legend><strong>' . esc_html( $legend ) . '</strong></legend>';
		foreach ( $options as $value => $label ) {
			printf( '<label style="display:inline-block;margin:4px 16px 4px 0"><input type="checkbox" name="%s" value="%s" %s> %s</label>', esc_attr( $name ), esc_attr( $value ), checked( in_array( (string) $value, $checked, true ), true, false ), esc_html( $label ) );
		}
		if ( ! $options ) {
			echo '<span class="description">' . esc_html__( 'Nessuno trovato.', 'concierge-chat' ) . '</span>';
		}
		echo '</fieldset>';
	}

	/**
	 * Elenco scritto a mano, un valore per riga.
	 *
	 * @param string   $name  Nome del campo.
	 * @param string   $label Etichetta.
	 * @param string[] $lines Righe.
	 */
	private static function textarea( string $name, string $label, array $lines ): void {
		printf( '<label>%s<br><textarea name="%s" rows="2" class="regular-text code">%s</textarea></label>', esc_html( $label ), esc_attr( $name ), esc_textarea( implode( "\n", $lines ) ) );
	}

	/**
	 * Celle numeriche del riepilogo. L'ultima è un peso in byte.
	 *
	 * @param int[] $values Quantità.
	 */
	private static function number_cells( array $values ): void {
		$bytes = array_pop( $values );
		foreach ( $values as $value ) {
			echo '<td>' . esc_html( number_format_i18n( $value ) ) . '</td>';
		}
		echo '<td>' . esc_html( (string) size_format( $bytes, 1 ) ) . '</td>';
	}

	/**
	 * Peso leggibile di ciò che è nella knowledge.
	 *
	 * @param array<string, mixed> $size Quantità.
	 */
	private static function weight( array $size ): string {
		if ( ! isset( $size['documents'], $size['tokens'], $size['bytes'] ) ) {
			return '';
		}
		/* translators: 1: contenuti, 2: token, 3: peso. */
		return sprintf( __( '%1$s contenuti, %2$s token, %3$s', 'concierge-chat' ), number_format_i18n( (int) $size['documents'] ), number_format_i18n( (int) $size['tokens'] ), size_format( (int) $size['bytes'], 1 ) );
	}

	/**
	 * Pulsante che chiama admin-post.php.
	 *
	 * @param string $action Azione.
	 * @param string $label  Etichetta.
	 * @param string $style  Stile del pulsante.
	 */
	private static function action_button( string $action, string $label, string $style = 'secondary' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::ACTION );
		printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="do" value="%s">', esc_attr( self::ACTION ), esc_attr( $action ) );
		submit_button( $label, $style, 'submit', false );
		echo '</form>';
	}

	/**
	 * Consumo leggibile, per esempio "12 di 500".
	 *
	 * @param array<string, mixed> $usage Consumo.
	 */
	private static function usage( array $usage ): string {
		if ( ! isset( $usage['used'] ) ) {
			return '';
		}
		$used = number_format_i18n( (int) $usage['used'] );
		/* translators: 1: quantità usata, 2: limite del piano. */
		return isset( $usage['limit'] ) ? sprintf( __( '%1$s di %2$s', 'concierge-chat' ), $used, number_format_i18n( (int) $usage['limit'] ) ) : $used;
	}

	/**
	 * Indirizzo di una scheda.
	 *
	 * @param string $tab Scheda.
	 */
	private static function url( string $tab ): string {
		return admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $tab );
	}
}
