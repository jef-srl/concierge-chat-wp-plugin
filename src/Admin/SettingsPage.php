<?php
/**
 * Pannello del plugin.
 *
 * @package AidaptChat
 */

namespace Aidapt\Chat\Admin;

use Aidapt\Chat\Account;
use Aidapt\Chat\ApiClient;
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

	/** Pulsanti "Sincronizza tutto" e "Aggiorna". */
	public function action(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permessi insufficienti.', 'aidapt-chat' ), 403 );
		}
		$do = sanitize_key( $_POST['do'] ?? '' );
		if ( 'sync' === $do ) {
			SyncQueue::push_all();
		} elseif ( 'refresh' === $do ) {
			$this->account->refresh();
		}
		wp_safe_redirect( self::url( 'sync' === $do ? 'knowledge' : 'account' ) );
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
		if ( '' === ApiClient::base_url() ) {
			echo '<div class="notice notice-warning inline"><p>' . wp_kses( __( 'Manca l\'indirizzo delle API: definisci <code>AIDAPT_CHAT_API_URL</code> in <code>wp-config.php</code>.', 'aidapt-chat' ), array( 'code' => array() ) ) . '</p></div>';
		}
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
		echo '</form><hr>';

		echo '<h2>' . esc_html__( 'Sincronizzazione', 'aidapt-chat' ) . '</h2>';
		echo '<p>' . esc_html__( 'I post si inviano da soli quando vengono pubblicati o modificati. Dopo la prima configurazione, o se cambi le scelte qui sopra, sincronizza tutto.', 'aidapt-chat' ) . '</p>';
		$progress = get_option( SyncQueue::PROGRESS );
		if ( is_array( $progress ) ) {
			$labels = array(
				'running' => __( 'In corso', 'aidapt-chat' ),
				'done'    => __( 'Completata', 'aidapt-chat' ),
				'stopped' => __( 'Interrotta', 'aidapt-chat' ),
			);
			/* translators: 1: stato, 2: contenuti elaborati, 3: errori, 4: ultimo errore. */
			echo '<p><strong>' . esc_html( trim( sprintf( __( '%1$s: %2$d contenuti elaborati, %3$d errori. %4$s', 'aidapt-chat' ), $labels[ $progress['state'] ] ?? '', $progress['done'], $progress['errors'], $progress['message'] ) ) ) . '</strong></p>';
		}
		self::action_button( 'sync', __( 'Sincronizza tutto', 'aidapt-chat' ) );
	}

	/**
	 * Impostazioni di un tipo di contenuto.
	 *
	 * @param \WP_Post_Type             $type   Tipo.
	 * @param array<string, mixed>|null $config Configurazione, null se non abilitato.
	 */
	private function type_row( \WP_Post_Type $type, ?array $config ): void {
		$name     = Settings::KNOWLEDGE . '[' . $type->name . ']';
		$enabled  = null !== $config;
		$config   = wp_parse_args( (array) $config, array( 'statuses' => array( 'publish' ), 'taxonomies' => array(), 'fields' => array(), 'prefixes' => array() ) );
		$samples  = $this->sampler->sample( $type->name );
		$prefixes = FieldRules::suggest_prefixes( array_keys( $samples ) );

		echo '<div class="card" style="max-width:none"><h2 class="title" style="margin-top:0">';
		printf( '<input type="hidden" name="%s[form]" value="1">', esc_attr( $name ) );
		printf( '<label><input type="checkbox" name="%s[enabled]" value="1" %s> %s</label> <code>%s</code></h2>', esc_attr( $name ), checked( $enabled, true, false ), esc_html( $type->labels->name ), esc_html( $type->name ) );
		printf( '<details%s><summary>%s</summary>', $enabled ? ' open' : '', esc_html__( 'Stati, tassonomie e custom field', 'aidapt-chat' ) );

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
				__( 'Licenza', 'aidapt-chat' )          => $statuses[ $status ] ?? $status,
				__( 'Piano', 'aidapt-chat' )            => (string) ( $data['plan']['name'] ?? '' ),
				__( 'Scadenza', 'aidapt-chat' )         => $expires ? wp_date( get_option( 'date_format' ), $expires ) : '',
				__( 'Contenuti indicizzati', 'aidapt-chat' ) => self::usage( $data['usage']['indexed_documents'] ?? array() ),
				__( 'Sessioni di chat', 'aidapt-chat' ) => self::usage( $data['usage']['chat_sessions'] ?? array() ),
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
	 * Pulsante che chiama admin-post.php.
	 *
	 * @param string $action Azione.
	 * @param string $label  Etichetta.
	 */
	private static function action_button( string $action, string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::ACTION );
		printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="do" value="%s">', esc_attr( self::ACTION ), esc_attr( $action ) );
		submit_button( $label, 'secondary', 'submit', false );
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
