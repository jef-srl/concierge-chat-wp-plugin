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
use ConciergeChat\Messages;
use ConciergeChat\Settings;
use ConciergeChat\Shortcode;
use ConciergeChat\SyncQueue;
use ConciergeChat\SyncStatus;

defined( 'ABSPATH' ) || exit;

/** Sei schede: knowledge, risposte, aspetto, prova, licenza, abbonamento. */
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
			static fn( array $links ): array => array_merge( array( '<a href="' . esc_url( self::url( 'knowledge' ) ) . '">' . esc_html__( 'Settings', 'concierge-chat' ) . '</a>' ), $links )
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
		register_setting( 'concierge_chat_appearance', Settings::APPEARANCE, array( 'type' => 'array', 'sanitize_callback' => array( Settings::class, 'sanitize_appearance' ) ) );
	}

	/** Pulsanti del pannello. */
	public function action(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'concierge-chat' ), 403 );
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
			'knowledge'  => __( 'Knowledge', 'concierge-chat' ),
			'prompts'    => __( 'Answers', 'concierge-chat' ),
			'appearance' => __( 'Appearance', 'concierge-chat' ),
			'test'       => __( 'Try it', 'concierge-chat' ),
			'license'    => __( 'License and shortcode', 'concierge-chat' ),
			'account'    => __( 'Subscription', 'concierge-chat' ),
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

		echo '<p>' . esc_html__( 'Choose the content the chatbot can use to answer. The test and send buttons use the saved settings.', 'concierge-chat' ) . '</p>';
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

		echo '<hr><h3>' . esc_html__( 'Test and estimate', 'concierge-chat' ) . '</h3>';
		if ( 'done' === $result['state'] ) {
			/* translators: 1: rating, 2: items, tokens and size. */
			echo '<p><strong>' . esc_html( sprintf( __( 'Quality: %1$s. Estimate: %2$s.', 'concierge-chat' ), self::rating( $result ), self::weight( $result['estimate'] ) ) ) . '</strong></p><ul class="ul-disc">';
			foreach ( $result['data']['samples'] as $sample ) {
				/* translators: 1: title, 2: tokens. */
				echo '<li>' . esc_html( sprintf( __( '%1$s: %2$s tokens', 'concierge-chat' ), $sample['title'], number_format_i18n( (int) $sample['tokens'] ) ) );
				foreach ( $sample['issues'] as $issue ) {
					echo '<br><span class="description">' . esc_html( Messages::issue( $issue['code'] ) ) . '</span>';
				}
				echo '</li>';
			}
			echo '</ul>';
		} else {
			echo '<p>' . esc_html( self::rating( $result ) ) . '</p>';
		}

		echo '<h3>' . esc_html__( 'Sending', 'concierge-chat' ) . '</h3><p>';
		/* translators: 1: sent, 2: total, 3: never sent, 4: changed since sending, 5: with errors. */
		echo esc_html( sprintf( __( 'Sent %1$d of %2$d. Never sent: %3$d. Changed since sending: %4$d. With errors: %5$d.', 'concierge-chat' ), $count['sent'], $count['total'], $count['total'] - $count['sent'], $count['changed'], $count['errors'] ) );
		echo '</p>';
		self::progress_line( $name );

		echo '<p>';
		self::bulk_button( "evaluate:$name", __( 'Repeat the test', 'concierge-chat' ) );
		self::bulk_button( "send:$name", $confirmed ? __( 'Send new and changed', 'concierge-chat' ) : __( 'Confirm and send', 'concierge-chat' ), $confirmed ? '' : 'button-primary' );
		if ( $count['sent'] > 0 ) {
			self::bulk_button( "resend:$name", __( 'Resend all', 'concierge-chat' ) );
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
			__( 'Type', 'concierge-chat' ),
			__( 'Quality', 'concierge-chat' ),
			__( 'Items', 'concierge-chat' ),
			__( 'Sent', 'concierge-chat' ),
			__( 'To send', 'concierge-chat' ),
			__( 'Estimated tokens', 'concierge-chat' ),
			__( 'Estimated size', 'concierge-chat' ),
		);

		echo '<hr><h2 id="concierge-summary">' . esc_html__( 'Summary', 'concierge-chat' ) . '</h2>';
		echo '<p>' . esc_html__( 'Content of a type is sent only after you confirm it. From then on, new and updated content is sent automatically. The size is an estimate based on up to three examples per type.', 'concierge-chat' ) . '</p>';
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
		echo '</tbody><tfoot><tr><th scope="row" colspan="2">' . esc_html__( 'Total', 'concierge-chat' ) . '</th>';
		self::number_cells( $total );
		echo '</tr></tfoot></table>';

		if ( $pending ) {
			/* translators: %s: list of content types. */
			echo '<p><strong>' . esc_html( sprintf( __( 'To confirm: %s', 'concierge-chat' ), implode( ', ', array_map( array( self::class, 'type_label' ), $pending ) ) ) ) . '</strong></p>';
		}
		self::progress_line( '' );
		echo '<p>';
		self::bulk_button( 'evaluate', __( 'Repeat all tests', 'concierge-chat' ) );
		self::bulk_button( 'send', $pending ? __( 'Confirm and send everything', 'concierge-chat' ) : __( 'Send new and changed', 'concierge-chat' ), 'button-primary' );
		if ( array_sum( array_column( $counts, 'sent' ) ) > 0 ) {
			self::bulk_button( 'resend', __( 'Resend everything', 'concierge-chat' ) );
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
			'good'    => __( 'Good', 'concierge-chat' ),
			'fair'    => __( 'Needs improvement', 'concierge-chat' ),
			'poor'    => __( 'Poor', 'concierge-chat' ),
			'pending' => __( 'Test in progress: reload the page in a few seconds.', 'concierge-chat' ),
			'empty'   => __( 'No content to send.', 'concierge-chat' ),
		);
		$key    = 'done' === $result['state'] ? $result['data']['rating'] : $result['state'];
		return $labels[ $key ] ?? Messages::error( (string) ( $result['error'] ?? $key ) );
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
			'running' => __( 'In progress, reload the page to update', 'concierge-chat' ),
			'done'    => __( 'Completed', 'concierge-chat' ),
			'stopped' => __( 'Stopped', 'concierge-chat' ),
		);
		/* translators: 1: status, 2: sent, 3: unchanged, 4: removed, 5: errors, 6: last error. */
		$text = __( 'Last bulk send. %1$s: %2$d sent, %3$d unchanged, %4$d removed, %5$d errors. %6$s', 'concierge-chat' );
		echo '<p>' . esc_html( trim( sprintf( $text, $labels[ $progress['state'] ] ?? '', $progress['sent'], $progress['unchanged'], $progress['removed'], $progress['errors'], Messages::error( $progress['error'] ) ) ) ) . '</p>';
	}

	/**
	 * Pulsante collegato al form delle azioni.
	 *
	 * @param string $action Azione, con il tipo dopo i due punti.
	 * @param string $label  Etichetta.
	 * @param string $style  Classe aggiuntiva.
	 */
	private static function bulk_button( string $action, string $label, string $style = '' ): void {
		$warning = str_starts_with( $action, 'resend' ) ? __( 'Resend content that has not changed too? On large sites this can take a while.', 'concierge-chat' ) : '';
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
		printf( '<details%s><summary>%s</summary>', $enabled ? ' open' : '', esc_html__( 'Prompt, statuses, taxonomies and custom fields', 'concierge-chat' ) );

		if ( $always ) {
			echo '<p class="description">' . esc_html__( 'Pages are always part of the knowledge.', 'concierge-chat' ) . '</p>';
		}
		printf(
			'<p><label><strong>%s</strong><br><textarea name="%s[prompt]" rows="3" class="large-text">%s</textarea></label></p>',
			esc_html__( 'Prompt: what this content type represents', 'concierge-chat' ),
			esc_attr( $name ),
			esc_textarea( $config['prompt'] )
		);
		self::checkboxes( __( 'Statuses', 'concierge-chat' ), $name . '[statuses][]', Settings::available_statuses(), $config['statuses'] );
		echo '<p class="description">' . esc_html__( 'Warning: the chatbot can also reveal to visitors the unpublished content you include.', 'concierge-chat' ) . '</p>';

		$taxonomies = wp_list_pluck( get_object_taxonomies( $type->name, 'objects' ), 'label' );
		self::checkboxes( __( 'Taxonomies', 'concierge-chat' ), $name . '[taxonomies][]', $taxonomies, $config['taxonomies'] );

		$hidden = array_filter( $fields, static fn( $key ): bool => str_starts_with( (string) $key, '_' ), ARRAY_FILTER_USE_KEY );
		self::checkboxes( __( 'Custom fields by exact name', 'concierge-chat' ), $name . '[fields][]', array_diff_key( $fields, $hidden ), $config['fields'] );
		echo '<p class="description">' . esc_html__( 'Warning: the chatbot can reveal to visitors the value of every field you choose, by name or by prefix. Do not include internal notes or confidential data.', 'concierge-chat' ) . '</p>';
		/* translators: %d: number of items read. */
		echo '<p class="description">' . esc_html( sprintf( __( 'The list contains the fields defined with ACF and those filled in on the %d most recent items. If one is missing, type it below.', 'concierge-chat' ), FieldSampler::SAMPLE_SIZE ) ) . '</p>';
		if ( $hidden ) {
			$chosen = array_intersect( $config['fields'], array_map( 'strval', array_keys( $hidden ) ) );
			/* translators: %d: number of fields. */
			printf( '<details%s><summary>%s</summary>', $chosen ? ' open' : '', esc_html( sprintf( __( 'Hidden fields (%d)', 'concierge-chat' ), count( $hidden ) ) ) );
			self::checkboxes( __( 'The name starts with "_": usually technical or private data', 'concierge-chat' ), $name . '[fields][]', $hidden, $config['fields'] );
			echo '</details>';
		}
		self::textarea( $name . '[fields_extra]', __( 'Other names, one per line', 'concierge-chat' ), array_diff( $config['fields'], array_map( 'strval', array_keys( $fields ) ) ) );

		self::checkboxes( __( 'Custom fields by prefix', 'concierge-chat' ), $name . '[prefixes][]', array_combine( $prefixes, $prefixes ), $config['prefixes'] );
		self::textarea( $name . '[prefixes_extra]', __( 'Other prefixes, one per line', 'concierge-chat' ), array_diff( $config['prefixes'], $prefixes ) );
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
		self::prompt_row( 'site', __( 'What the site is about', 'concierge-chat' ), __( 'Explain who you are, what you offer and who the site is for.', 'concierge-chat' ), $prompts['site'] );
		self::prompt_row( 'answers', __( 'How it should answer', 'concierge-chat' ), __( 'Describe tone, length and what to do when the answer is not in the content.', 'concierge-chat' ), $prompts['answers'] );
		$this->model_row( $prompts['model'] );
		echo '</table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * Scelta del modello che risponde, se il servizio ne offre più di uno.
	 *
	 * @param string $chosen Modello salvato, vuoto per quello predefinito.
	 */
	private function model_row( string $chosen ): void {
		$name    = Settings::PROMPTS . '[model]';
		$options = array();
		foreach ( $this->account->models() as $index => $model ) {
			/* translators: %s: AI model name. */
			$label = $model['eu_only'] ? '%s' : __( '%s (data may be processed outside the European Union)', 'concierge-chat' );
			$label = sprintf( $label, $model['name'] );
			/* translators: %s: AI model name. */
			$options[ 0 === $index ? '' : $model['id'] ] = 0 === $index ? sprintf( __( 'Default: %s', 'concierge-chat' ), $label ) : $label;
		}
		if ( count( $options ) < 2 ) {
			// Senza scelta, per esempio con il servizio irraggiungibile, resta quella salvata.
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $name ), esc_attr( $chosen ) );
			return;
		}
		self::radio_row(
			__( 'AI model', 'concierge-chat' ),
			$name,
			$options,
			isset( $options[ $chosen ] ) ? $chosen : '',
			__( 'It writes the answers. You can change it at any time: the content does not need to be sent again.', 'concierge-chat' )
		);
	}

	/** Scheda Aspetto. */
	private function appearance(): void {
		$look = Settings::appearance();
		$name = Settings::APPEARANCE;
		// La tavolozza di WordPress permette anche di togliere il colore scelto.
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_add_inline_script( 'wp-color-picker', 'jQuery( function ( $ ) { $( "#concierge-color" ).wpColorPicker(); } );' );

		echo '<form method="post" action="options.php">';
		settings_fields( 'concierge_chat_appearance' );
		echo '<table class="form-table" role="presentation">';
		self::radio_row(
			__( 'Where to show the chat', 'concierge-chat' ),
			$name . '[display]',
			array(
				/* translators: %s: shortcode. */
				'shortcode' => sprintf( __( 'Only where you add the shortcode %s', 'concierge-chat' ), '[' . Shortcode::TAG . ']' ),
				'floating'  => __( 'Floating button on every page of the site', 'concierge-chat' ),
			),
			$look['display'],
			__( 'Pages with the shortcode show only that chat, without the floating button.', 'concierge-chat' )
		);
		self::radio_row( __( 'Button position', 'concierge-chat' ), $name . '[position]', array( 'right' => __( 'Bottom right', 'concierge-chat' ), 'left' => __( 'Bottom left', 'concierge-chat' ) ), $look['position'] );
		printf(
			'<tr><th scope="row"><label for="concierge-heading">%s</label></th><td><input type="text" id="concierge-heading" class="regular-text" name="%s[heading]" value="%s"><p class="description">%s</p></td></tr>',
			esc_html__( 'Title', 'concierge-chat' ),
			esc_attr( $name ),
			esc_attr( $look['heading'] ),
			esc_html__( 'Leave empty to use the default text, in the language of the page.', 'concierge-chat' )
		);
		printf(
			'<tr><th scope="row"><label for="concierge-welcome">%s</label></th><td><textarea id="concierge-welcome" class="large-text" rows="3" name="%s[welcome]">%s</textarea><p class="description">%s</p></td></tr>',
			esc_html__( 'Welcome message', 'concierge-chat' ),
			esc_attr( $name ),
			esc_textarea( $look['welcome'] ),
			esc_html__( 'Leave empty to use the default text, in the language of the page.', 'concierge-chat' )
		);
		printf(
			'<tr><th scope="row"><label for="concierge-color">%s</label></th><td><input type="text" id="concierge-color" name="%s[color]" value="%s" placeholder="#1d4ed8"><p class="description">%s</p></td></tr>',
			esc_html__( 'Main color', 'concierge-chat' ),
			esc_attr( $name ),
			esc_attr( $look['color'] ),
			esc_html__( 'Choose a dark color: the text on it is white.', 'concierge-chat' )
		);
		echo '</table>';
		submit_button();
		echo '</form>';
	}

	/** Scheda Prova: la stessa chat dei visitatori, dentro il pannello. */
	private function test(): void {
		$this->account->fresh();
		echo '<p>' . esc_html__( 'Ask a question as a visitor would. The chat uses the saved settings and the content already sent. Questions count towards the monthly limit of your plan.', 'concierge-chat' ) . '</p>';
		if ( null !== $this->account->widget() ) {
			// Preme il pulsante del widget, che scarta anche una risposta in arrivo. Senza messaggi non c'è e non serve.
			printf(
				'<p><button type="button" class="button" onclick="document.querySelector( \'concierge-chat\' )?.shadowRoot?.querySelector( \'header button\' )?.click()">%s</button></p>',
				esc_html__( 'Reset the conversation', 'concierge-chat' )
			);
		}
		echo '<div style="max-width:640px">' . do_shortcode( '[' . Shortcode::TAG . ']' ) . '</div>';
	}

	/** Scheda Licenza e shortcode. */
	private function license(): void {
		$key = Settings::license_key();
		if ( defined( 'CONCIERGE_CHAT_LICENSE_KEY' ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The license key is defined in wp-config.php and overrides the one saved here.', 'concierge-chat' ) . '</p></div>';
		}
		echo '<form method="post" action="options.php">';
		settings_fields( 'concierge_chat_license' );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="concierge-license">' . esc_html__( 'License key', 'concierge-chat' ) . '</label></th><td>';
		printf( '<input type="password" id="concierge-license" class="regular-text" name="%s[key]" autocomplete="off" placeholder="%s">', esc_attr( Settings::LICENSE ), esc_attr( '' === $key ? '' : '••••••••' . substr( $key, -4 ) ) );
		if ( '' !== $key ) {
			echo '<p class="description">' . esc_html__( 'Leave empty to keep the saved key.', 'concierge-chat' ) . '</p>';
			printf( '<p><label><input type="checkbox" name="%s[remove]" value="1"> %s</label></p>', esc_attr( Settings::LICENSE ), esc_html__( 'Remove the saved key', 'concierge-chat' ) );
		}
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Shortcode', 'concierge-chat' ) . '</th><td><code>[' . esc_html( Shortcode::TAG ) . ']</code>';
		echo '<p class="description">' . esc_html__( 'Add it to your pages, or to the theme with do_shortcode(), where you want the chat to appear.', 'concierge-chat' ) . '</p></td></tr></table>';
		submit_button();
		echo '</form>';
	}

	/** Scheda Abbonamento. */
	private function account(): void {
		$state = $this->account->fresh();
		$data  = $state['data'];
		if ( '' !== $state['error'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( Messages::error( $state['error'] ) ) . '</p></div>';
		}
		if ( $data ) {
			$statuses = array(
				'active'    => __( 'Active', 'concierge-chat' ),
				'expired'   => __( 'Expired', 'concierge-chat' ),
				'suspended' => __( 'Suspended', 'concierge-chat' ),
			);
			$status   = (string) ( $data['status'] ?? '' );
			$expires  = strtotime( (string) ( $data['expires_at'] ?? '' ) );
			$analyses = $data['usage']['analyses'] ?? array();
			$bonus    = (int) ( $analyses['bonus'] ?? 0 );
			$rows     = array(
				__( 'License', 'concierge-chat' )        => $statuses[ $status ] ?? $status,
				__( 'Plan', 'concierge-chat' )           => (string) ( $data['plan']['name'] ?? '' ),
				__( 'Expires', 'concierge-chat' )        => $expires ? wp_date( get_option( 'date_format' ), $expires ) : '',
				__( 'Knowledge size', 'concierge-chat' ) => self::weight( $data['knowledge'] ?? array() ),
				__( 'Items in the knowledge', 'concierge-chat' ) => self::usage( $data['usage']['documents'] ?? array() ),
				__( 'Analyses this month', 'concierge-chat' ) => self::usage( $analyses ),
				__( 'Initial bonus', 'concierge-chat' )  => $bonus ? sprintf(
					/* translators: %s: number of analyses. */
					_n( '%s analysis available', '%s analyses available', $bonus, 'concierge-chat' ),
					number_format_i18n( $bonus )
				) : '',
				__( 'Questions this month', 'concierge-chat' ) => self::usage( $data['usage']['chat_queries'] ?? array() ),
			);
			echo '<table class="form-table" role="presentation">';
			foreach ( $rows as $label => $value ) {
				printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $label ), esc_html( '' === $value ? '—' : $value ) );
			}
			echo '</table>';
		}
		self::action_button( 'refresh', __( 'Refresh', 'concierge-chat' ) );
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
	 * Riga con una scelta tra più opzioni.
	 *
	 * @param string                $legend  Titolo.
	 * @param string                $name    Nome del campo.
	 * @param array<string, string> $options Etichette per valore.
	 * @param string                $chosen  Valore scelto.
	 * @param string                $help    Aiuto.
	 */
	private static function radio_row( string $legend, string $name, array $options, string $chosen, string $help = '' ): void {
		printf( '<tr><th scope="row">%1$s</th><td><fieldset><legend class="screen-reader-text">%1$s</legend>', esc_html( $legend ) );
		foreach ( $options as $value => $label ) {
			printf( '<p><label><input type="radio" name="%s" value="%s" %s> %s</label></p>', esc_attr( $name ), esc_attr( $value ), checked( $value, $chosen, false ), esc_html( $label ) );
		}
		echo '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>';
		echo '</fieldset></td></tr>';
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
			echo '<span class="description">' . esc_html__( 'None found.', 'concierge-chat' ) . '</span>';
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
		/* translators: 1: items, 2: tokens, 3: size. */
		return sprintf( __( '%1$s items, %2$s tokens, %3$s', 'concierge-chat' ), number_format_i18n( (int) $size['documents'] ), number_format_i18n( (int) $size['tokens'] ), size_format( (int) $size['bytes'], 1 ) );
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
		/* translators: 1: amount used, 2: plan limit. */
		return isset( $usage['limit'] ) ? sprintf( __( '%1$s of %2$s', 'concierge-chat' ), $used, number_format_i18n( (int) $usage['limit'] ) ) : $used;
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
