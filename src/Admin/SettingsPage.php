<?php
/**
 * Pannello del plugin.
 *
 * @package AidaptChat
 */

namespace Aidapt\Chat\Admin;

use Aidapt\Chat\Account;
use Aidapt\Chat\Evaluator;
use Aidapt\Chat\FieldRules;
use Aidapt\Chat\FieldSampler;
use Aidapt\Chat\Settings;
use Aidapt\Chat\Shortcode;
use Aidapt\Chat\SyncQueue;

defined( 'ABSPATH' ) || exit;

/** Quattro schede: knowledge, risposte, licenza, abbonamento. */
final class SettingsPage {

	private const SLUG   = 'aidapt-chat';
	private const ACTION = 'aidapt_chat_action';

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
			'plugin_action_links_' . plugin_basename( AIDAPT_CHAT_FILE ),
			static fn( array $links ): array => array_merge( array( '<a href="' . esc_url( self::url( 'knowledge' ) ) . '">' . esc_html__( 'Impostazioni', 'aidapt-chat' ) . '</a>' ), $links )
		);
	}

	/** Voce di menu. */
	public function menu(): void {
		add_menu_page( 'Aidapt Chat', 'Aidapt Chat', 'manage_options', self::SLUG, array( $this, 'page' ), 'dashicons-format-chat', 80 );
	}

	/** Un gruppo per scheda, così salvarne una non tocca le altre. */
	public function settings(): void {
		register_setting( 'aidapt_chat_knowledge', Settings::KNOWLEDGE, array( 'type' => 'array', 'sanitize_callback' => array( Settings::class, 'sanitize_knowledge' ) ) );
		register_setting( 'aidapt_chat_license', Settings::LICENSE, array( 'type' => 'string', 'sanitize_callback' => array( Settings::class, 'sanitize_license' ) ) );
		register_setting( 'aidapt_chat_prompts', Settings::PROMPTS, array( 'type' => 'array', 'sanitize_callback' => array( Settings::class, 'sanitize_prompts' ) ) );
	}

	/** Pulsanti del pannello. */
	public function action(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permessi insufficienti.', 'aidapt-chat' ), 403 );
		}
		$do = sanitize_key( $_POST['do'] ?? '' );
		if ( 'sync' === $do ) {
			Settings::confirm();
			SyncQueue::push_all();
		} elseif ( 'evaluate' === $do ) {
			SyncQueue::push_evaluate();
		} elseif ( 'refresh' === $do ) {
			$this->account->refresh();
		}
		wp_safe_redirect( self::url( 'refresh' === $do ? 'account' : 'knowledge' ) );
		exit;
	}

	/** Pagina con le schede. */
	public function page(): void {
		$tabs = array(
			'knowledge' => __( 'Knowledge', 'aidapt-chat' ),
			'prompts'   => __( 'Risposte', 'aidapt-chat' ),
			'license'   => __( 'Licenza e shortcode', 'aidapt-chat' ),
			'account'   => __( 'Abbonamento', 'aidapt-chat' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo navigazione.
		$current = sanitize_key( $_GET['tab'] ?? '' );
		$current = isset( $tabs[ $current ] ) ? $current : 'knowledge';

		echo '<div class="wrap"><h1>Aidapt Chat</h1>';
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
		$saved = Settings::knowledge();
		echo '<p>' . esc_html__( 'Scegli i contenuti che il chatbot può usare per rispondere.', 'aidapt-chat' ) . '</p>';
		echo '<form method="post" action="options.php">';
		settings_fields( 'aidapt_chat_knowledge' );
		foreach ( Settings::available_types() as $type ) {
			$this->type_row( $type, $saved[ $type->name ] ?? null );
		}
		submit_button();
		echo '</form>';
		if ( $saved ) {
			$this->evaluation( $saved );
			$this->sync( $saved );
		}
	}

	/**
	 * Qualità del campione e stima del peso, per tipo e in totale.
	 *
	 * @param array<string, array<string, mixed>> $saved Tipi abilitati.
	 */
	private function evaluation( array $saved ): void {
		$ratings  = array(
			'good' => __( 'Buona', 'aidapt-chat' ),
			'fair' => __( 'Da migliorare', 'aidapt-chat' ),
			'poor' => __( 'Insufficiente', 'aidapt-chat' ),
		);
		$messages = array(
			'pending' => __( 'Valutazione in corso: ricarica la pagina tra qualche secondo.', 'aidapt-chat' ),
			'empty'   => __( 'Nessun contenuto da inviare.', 'aidapt-chat' ),
		);
		$headings = array(
			__( 'Tipo', 'aidapt-chat' ),
			__( 'Qualità', 'aidapt-chat' ),
			__( 'Esempi', 'aidapt-chat' ),
			__( 'Contenuti', 'aidapt-chat' ),
			__( 'Token stimati', 'aidapt-chat' ),
			__( 'Peso stimato', 'aidapt-chat' ),
		);
		$results  = Evaluator::results();
		$total    = array( 'documents' => 0, 'tokens' => 0, 'bytes' => 0 );

		echo '<hr><h2>' . esc_html__( 'Valutazione e stima', 'aidapt-chat' ) . '</h2>';
		echo '<p>' . esc_html__( 'Per ogni tipo Aidapt valuta fino a tre esempi, corti e lunghi. Il peso totale è una stima basata su quegli esempi.', 'aidapt-chat' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $headings as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_keys( $saved ) as $name ) {
			$result = $results[ $name ] ?? array( 'state' => 'pending' );
			echo '<tr><th scope="row">' . esc_html( self::type_label( $name ) ) . '</th>';
			if ( 'done' !== $result['state'] ) {
				echo '<td colspan="5">' . esc_html( $messages[ $result['state'] ] ?? $result['message'] ) . '</td></tr>';
				continue;
			}
			$estimate = $result['estimate'];
			foreach ( $total as $key => $value ) {
				$total[ $key ] = $value + (int) $estimate[ $key ];
			}
			echo '<td><strong>' . esc_html( $ratings[ $result['data']['rating'] ] ?? $result['data']['rating'] ) . '</strong></td><td>';
			foreach ( $result['data']['samples'] as $sample ) {
				/* translators: 1: titolo, 2: token. */
				echo '<p style="margin:0 0 4px">' . esc_html( sprintf( __( '%1$s: %2$s token', 'aidapt-chat' ), $sample['title'], number_format_i18n( (int) $sample['tokens'] ) ) );
				foreach ( $sample['issues'] as $issue ) {
					echo '<br><span class="description">' . esc_html( $issue['message'] ) . '</span>';
				}
				echo '</p>';
			}
			echo '</td>';
			self::size_cells( $estimate );
			echo '</tr>';
		}
		echo '</tbody><tfoot><tr><th scope="row" colspan="3">' . esc_html__( 'Totale', 'aidapt-chat' ) . '</th>';
		self::size_cells( $total );
		echo '</tr></tfoot></table><br>';
		self::action_button( 'evaluate', __( 'Valuta di nuovo', 'aidapt-chat' ) );
	}

	/**
	 * Conferma e sincronizzazione.
	 *
	 * @param array<string, array<string, mixed>> $saved Tipi abilitati.
	 */
	private function sync( array $saved ): void {
		$pending = array_diff( array_keys( $saved ), Settings::confirmed() );
		echo '<h2>' . esc_html__( 'Sincronizzazione', 'aidapt-chat' ) . '</h2>';
		echo '<p>' . esc_html__( 'I contenuti di un tipo si inviano solo dopo la conferma. Da quel momento pubblicazioni e modifiche partono da sole.', 'aidapt-chat' ) . '</p>';
		if ( $pending ) {
			/* translators: %s: elenco di tipi di contenuto. */
			echo '<p><strong>' . esc_html( sprintf( __( 'Da confermare: %s', 'aidapt-chat' ), implode( ', ', array_map( array( self::class, 'type_label' ), $pending ) ) ) ) . '</strong></p>';
		}
		$progress = get_option( SyncQueue::PROGRESS );
		if ( is_array( $progress ) ) {
			$labels = array(
				'running' => __( 'In corso', 'aidapt-chat' ),
				'done'    => __( 'Completata', 'aidapt-chat' ),
				'stopped' => __( 'Interrotta', 'aidapt-chat' ),
			);
			/* translators: 1: stato, 2: contenuti elaborati, 3: errori, 4: ultimo errore. */
			echo '<p>' . esc_html( trim( sprintf( __( '%1$s: %2$d contenuti elaborati, %3$d errori. %4$s', 'aidapt-chat' ), $labels[ $progress['state'] ] ?? '', $progress['done'], $progress['errors'], $progress['message'] ) ) ) . '</p>';
		}
		self::action_button( 'sync', $pending ? __( 'Conferma e sincronizza', 'aidapt-chat' ) : __( 'Sincronizza tutto', 'aidapt-chat' ), 'primary' );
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
		$samples  = $this->sampler->sample( $type->name );
		$prefixes = FieldRules::suggest_prefixes( array_keys( $samples ) );

		echo '<div class="card" style="max-width:none"><h2 class="title" style="margin-top:0">';
		printf( '<input type="hidden" name="%s[form]" value="1">', esc_attr( $name ) );
		printf( '<label><input type="checkbox" name="%s[enabled]" value="1" %s %s> %s</label> <code>%s</code></h2>', esc_attr( $name ), checked( $enabled, true, false ), disabled( $always, true, false ), esc_html( $type->labels->name ), esc_html( $type->name ) );
		printf( '<details%s><summary>%s</summary>', $enabled ? ' open' : '', esc_html__( 'Prompt, stati, tassonomie e custom field', 'aidapt-chat' ) );

		if ( $always ) {
			echo '<p class="description">' . esc_html__( 'Le pagine fanno sempre parte della knowledge.', 'aidapt-chat' ) . '</p>';
		}
		printf(
			'<p><label><strong>%s</strong><br><textarea name="%s[prompt]" rows="3" class="large-text">%s</textarea></label></p>',
			esc_html__( 'Prompt: cosa rappresenta questo tipo di contenuto', 'aidapt-chat' ),
			esc_attr( $name ),
			esc_textarea( $config['prompt'] )
		);
		self::checkboxes( __( 'Stati', 'aidapt-chat' ), $name . '[statuses][]', Settings::available_statuses(), $config['statuses'] );
		echo '<p class="description">' . esc_html__( 'Attenzione: il chatbot può rivelare ai visitatori anche i contenuti non pubblicati che includi.', 'aidapt-chat' ) . '</p>';

		$taxonomies = wp_list_pluck( get_object_taxonomies( $type->name, 'objects' ), 'label' );
		self::checkboxes( __( 'Tassonomie', 'aidapt-chat' ), $name . '[taxonomies][]', $taxonomies, $config['taxonomies'] );

		$fields = array();
		foreach ( $samples as $key => $example ) {
			$fields[ $key ] = $key . ' (' . wp_html_excerpt( $example, 40, '…' ) . ')';
		}
		self::checkboxes( __( 'Custom field per nome esatto', 'aidapt-chat' ), $name . '[fields][]', $fields, $config['fields'] );
		self::textarea( $name . '[fields_extra]', __( 'Altri nomi, uno per riga', 'aidapt-chat' ), array_diff( $config['fields'], array_map( 'strval', array_keys( $fields ) ) ) );

		self::checkboxes( __( 'Custom field per prefisso', 'aidapt-chat' ), $name . '[prefixes][]', array_combine( $prefixes, $prefixes ), $config['prefixes'] );
		self::textarea( $name . '[prefixes_extra]', __( 'Altri prefissi, uno per riga', 'aidapt-chat' ), array_diff( $config['prefixes'], $prefixes ) );
		echo '</details></div>';
	}

	/** Scheda Risposte. */
	private function prompts(): void {
		$prompts = Settings::prompts();
		echo '<form method="post" action="options.php">';
		settings_fields( 'aidapt_chat_prompts' );
		echo '<table class="form-table" role="presentation">';
		self::prompt_row( 'site', __( 'Di cosa parla il sito', 'aidapt-chat' ), __( 'Spiega chi siete, cosa offrite e a chi si rivolge il sito.', 'aidapt-chat' ), $prompts['site'] );
		self::prompt_row( 'answers', __( 'Come deve rispondere', 'aidapt-chat' ), __( 'Indica tono, lunghezza e cosa fare quando la risposta non è nei contenuti.', 'aidapt-chat' ), $prompts['answers'] );
		echo '</table>';
		submit_button();
		echo '</form>';
	}

	/** Scheda Licenza e shortcode. */
	private function license(): void {
		$key = Settings::license_key();
		if ( defined( 'AIDAPT_CHAT_LICENSE_KEY' ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Il codice di licenza è definito in wp-config.php e prevale su quello salvato qui.', 'aidapt-chat' ) . '</p></div>';
		}
		echo '<form method="post" action="options.php">';
		settings_fields( 'aidapt_chat_license' );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="aidapt-license">' . esc_html__( 'Codice di licenza', 'aidapt-chat' ) . '</label></th><td>';
		printf( '<input type="password" id="aidapt-license" class="regular-text" name="%s[key]" autocomplete="off" placeholder="%s">', esc_attr( Settings::LICENSE ), esc_attr( '' === $key ? '' : '••••••••' . substr( $key, -4 ) ) );
		if ( '' !== $key ) {
			echo '<p class="description">' . esc_html__( 'Lascia vuoto per conservare il codice salvato.', 'aidapt-chat' ) . '</p>';
			printf( '<p><label><input type="checkbox" name="%s[remove]" value="1"> %s</label></p>', esc_attr( Settings::LICENSE ), esc_html__( 'Rimuovi il codice salvato', 'aidapt-chat' ) );
		}
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Shortcode', 'aidapt-chat' ) . '</th><td><code>[' . esc_html( Shortcode::TAG ) . ']</code>';
		echo '<p class="description">' . esc_html__( 'Inseriscilo nelle pagine, o nel tema con do_shortcode(), dove vuoi far comparire la chat.', 'aidapt-chat' ) . '</p></td></tr></table>';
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
				'active'    => __( 'Attiva', 'aidapt-chat' ),
				'expired'   => __( 'Scaduta', 'aidapt-chat' ),
				'suspended' => __( 'Sospesa', 'aidapt-chat' ),
			);
			$status   = (string) ( $data['status'] ?? '' );
			$expires  = strtotime( (string) ( $data['expires_at'] ?? '' ) );
			$rows     = array(
				__( 'Licenza', 'aidapt-chat' )         => $statuses[ $status ] ?? $status,
				__( 'Piano', 'aidapt-chat' )           => (string) ( $data['plan']['name'] ?? '' ),
				__( 'Scadenza', 'aidapt-chat' )        => $expires ? wp_date( get_option( 'date_format' ), $expires ) : '',
				__( 'Nella knowledge', 'aidapt-chat' ) => self::weight( $data['knowledge'] ?? array() ),
				__( 'Contenuti indicizzati nel mese', 'aidapt-chat' ) => self::usage( $data['usage']['indexed_documents'] ?? array() ),
				__( 'Interrogazioni nel mese', 'aidapt-chat' ) => self::usage( $data['usage']['chat_queries'] ?? array() ),
			);
			echo '<table class="form-table" role="presentation">';
			foreach ( $rows as $label => $value ) {
				printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $label ), esc_html( '' === $value ? '—' : $value ) );
			}
			echo '</table>';
		}
		self::action_button( 'refresh', __( 'Aggiorna', 'aidapt-chat' ) );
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
			'<tr><th scope="row"><label for="aidapt-%1$s">%2$s</label></th><td><textarea id="aidapt-%1$s" name="%3$s[%1$s]" rows="8" class="large-text">%4$s</textarea><p class="description">%5$s</p></td></tr>',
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
			echo '<span class="description">' . esc_html__( 'Nessuno trovato.', 'aidapt-chat' ) . '</span>';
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
	 * Celle con contenuti, token e peso.
	 *
	 * @param array<string, int> $size Quantità.
	 */
	private static function size_cells( array $size ): void {
		printf(
			'<td>%s</td><td>%s</td><td>%s</td>',
			esc_html( number_format_i18n( $size['documents'] ) ),
			esc_html( number_format_i18n( $size['tokens'] ) ),
			esc_html( (string) size_format( $size['bytes'], 1 ) )
		);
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
		return sprintf( __( '%1$s contenuti, %2$s token, %3$s', 'aidapt-chat' ), number_format_i18n( (int) $size['documents'] ), number_format_i18n( (int) $size['tokens'] ), size_format( (int) $size['bytes'], 1 ) );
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
		return isset( $usage['limit'] ) ? sprintf( __( '%1$s di %2$s', 'aidapt-chat' ), $used, number_format_i18n( (int) $usage['limit'] ) ) : $used;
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
