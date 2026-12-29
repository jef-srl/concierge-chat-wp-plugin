<?php
/**
 * Prova il plugin su un WordPress vero, collegato al mock o al backend in locale.
 *
 * Uso: WP_LOAD=/percorso/wp-load.php php tests/integration.php
 * Crea ed elimina contenuti: usare solo un sito di sviluppo.
 *
 * @package ConciergeChat
 */

// phpcs:disable

use ConciergeChat\Account;
use ConciergeChat\Acf;
use ConciergeChat\Admin\SettingsPage;
use ConciergeChat\ApiClient;
use ConciergeChat\DocumentBuilder;
use ConciergeChat\Evaluator;
use ConciergeChat\FieldSampler;
use ConciergeChat\Html;
use ConciergeChat\Messages;
use ConciergeChat\Renderer;
use ConciergeChat\Settings;
use ConciergeChat\Shortcode;
use ConciergeChat\Syncer;
use ConciergeChat\SyncQueue;
use ConciergeChat\SyncStatus;
use ConciergeChat\Updates;

// Evita che gli eventi partano da soli: li esegue run_queue().
define( 'DISABLE_WP_CRON', true );
require getenv( 'WP_LOAD' ) ?: exit( "Imposta WP_LOAD.\n" );

if ( 'local' !== wp_get_environment_type() ) {
	exit( "Serve WP_ENVIRONMENT_TYPE = local.\n" );
}

$failures = 0;
function check( string $label, bool $ok ): void {
	global $failures;
	$failures += $ok ? 0 : 1;
	if ( function_exists( 'collect_coverage' ) ) {
		collect_coverage();
	}
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
}

/** Esegue gli eventi del plugin già scaduti, come farebbe WP-Cron. */
function run_queue(): int {
	$run = 0;
	add_filter( 'wp_doing_cron', '__return_true' );
	do {
		$found = false;
		foreach ( _get_cron_array() as $time => $hooks ) {
			foreach ( $hooks as $hook => $events ) {
				foreach ( $time <= time() && str_starts_with( $hook, 'concierge_chat_' ) ? $events : array() as $event ) {
					wp_unschedule_event( $time, $hook, $event['args'] );
					do_action_ref_array( $hook, $event['args'] );
					$found = true;
					++$run;
				}
			}
		}
	} while ( $found );
	remove_filter( 'wp_doing_cron', '__return_true' );
	settle();
	return $run;
}

/** Il backend indicizza in background: aspetta che finisca. Il mock risponde subito. */
function settle(): void {
	$deadline = time() + 60;
	while ( time() < $deadline && ( api( '/v1/stats' )[1]['by_status']['queued'] ?? 0 ) > 0 ) {
		usleep( 200000 );
	}
}

/** Legge un'API del mock con la licenza corrente. */
function api( string $path ): array {
	$response = wp_remote_get( ApiClient::base_url() . $path, array( 'headers' => array( 'Authorization' => 'Bearer ' . Settings::license_key(), 'X-Concierge-Site' => get_option( 'home' ) ) ) );
	return array( wp_remote_retrieve_response_code( $response ), json_decode( wp_remote_retrieve_body( $response ), true ) );
}

/** Testo di un documento arrivato al servizio, senza tag. */
function sent_text( int $post_id ): string {
	return trim( wp_strip_all_tags( api( "/v1/documents/$post_id" )[1]['content']['html'] ?? '' ) );
}

wp_remote_post( ApiClient::base_url() . '/_mock/reset' );
SyncQueue::clear();
foreach ( array( Settings::KNOWLEDGE, Settings::LICENSE, Settings::PROMPTS, Settings::APPEARANCE, Settings::CONFIRMED, Evaluator::OPTION, Account::OPTION, SyncQueue::PROGRESS ) as $option ) {
	delete_option( $option );
}
register_post_type( 'corso', array( 'public' => true, 'label' => 'Corsi', 'supports' => array( 'title', 'editor', 'revisions' ) ) );
register_taxonomy( 'livello', 'corso', array( 'label' => 'Livelli', 'hierarchical' => true ) );
add_shortcode( 'prova_render', static fn(): string => is_singular( 'corso' ) ? '<strong>Reso per ' . get_the_ID() . '</strong>' : 'NO' );

update_option( Settings::LICENSE, 'CONCIERGE-DEMO-ACTIVE' );
check( 'la licenza si verifica al salvataggio', 'active' === ( new Account( new ApiClient() ) )->stored()['data']['status'] );

$old = wp_insert_post( array( 'post_type' => 'corso', 'post_status' => 'publish', 'post_title' => 'Vecchio', 'post_content' => 'Già presente' ) );
check( 'un tipo non scelto non entra in coda', 0 === count( array_filter( _get_cron_array(), static fn( $hooks ) => isset( $hooks[ SyncQueue::POST ] ) ) ) );

$input = array(
	'corso' => array(
		'form'           => '1',
		'enabled'        => '1',
		'prompt'         => 'Corsi in aula',
		'statuses'       => array( 'publish', 'trash' ),
		'taxonomies'     => array( 'livello', 'inesistente' ),
		'fields'         => array( 'durata' ),
		'prefixes_extra' => "orari_\n\n",
	),
	'post'  => array( 'form' => '1', 'statuses' => array( 'publish' ) ),
);
$clean = Settings::sanitize_knowledge( $input );
check( 'le impostazioni si sanificano', array( 'prompt' => 'Corsi in aula', 'statuses' => array( 'publish' ), 'taxonomies' => array( 'livello' ), 'fields' => array( 'durata' ), 'prefixes' => array( 'orari_' ) ) === $clean['corso'] );
check( 'le pagine sono sempre incluse, gli altri tipi no', array( 'corso', 'page' ) === array_keys( $clean ) );
check( 'sanificare due volte non cambia nulla', Settings::sanitize_knowledge( $clean ) === $clean );
update_option( Settings::KNOWLEDGE, $clean );
update_option( Settings::PROMPTS, array( 'site' => 'Una scuola di "decorazione"', 'answers' => 'Breve' ) );
run_queue();
$result = Evaluator::results()['corso'];
check( 'il campione riceve giudizio e stima', 'fair' === $result['data']['rating'] && 1 === $result['estimate']['documents'] && $result['estimate']['tokens'] > 0 );
check( 'prima della conferma non parte nulla', 0 === api( '/v1/documents' )[1]['total'] && ! Settings::is_eligible( get_post( $old ) ) && array() === api( '/v1/config' )[1]['content_types'] );
Settings::confirm();
run_queue();
check( 'dopo la conferma arrivano i prompt per tipo', 'Corsi in aula' === array_column( api( '/v1/config' )[1]['content_types'], 'prompt', 'name' )['corso'] );
check( 'i prompt arrivano al servizio', 'Una scuola di "decorazione"' === api( '/v1/config' )[1]['prompts']['site'] );

// Non $id: setup_postdata() sovrascrive la globale con quel nome.
$course = wp_insert_post(
	array(
		'post_type'    => 'corso',
		'post_status'  => 'draft',
		'post_title'   => 'Stucco & Calce',
		'post_content' => "<!-- wp:paragraph --><p>Prima riga</p><!-- /wp:paragraph -->[prova_render][concierge_chat]",
	)
);
$meta = array( 'durata' => '8 ore', '_durata' => 'field_abc123', 'orari_0_giorno' => 'lunedì', '_orari_0_giorno' => 'field_def456', 'orari_1_giorno' => 'martedì', 'segreto' => 'non inviare' );
foreach ( $meta as $key => $value ) {
	update_post_meta( $course, $key, $value );
}
// I termini restano tra un'esecuzione e l'altra.
$term = static fn( string $name, int $parent = 0 ): int => (int) ( term_exists( $name, 'livello', $parent ) ?: wp_insert_term( $name, 'livello', array( 'parent' => $parent ) ) )['term_id'];
$base = $term( 'Base', $term( 'Principianti' ) );
wp_set_object_terms( $course, $base, 'livello' );
check( 'una bozza non parte', 0 === run_queue() && 404 === api( "/v1/documents/$course" )[0] );
$sample = array_keys( ( new FieldSampler() )->sample( 'corso' ) );
check( 'il campione trova i campi compilati, senza riferimenti ACF', array( 'durata', 'orari_0_giorno', 'orari_1_giorno', 'segreto' ) === $sample );

wp_update_post( array( 'ID' => $course, 'post_status' => 'publish' ) );
check( 'la pubblicazione crea un solo evento', 1 === run_queue() );
[ , $doc ] = api( "/v1/documents/$course" );
check( 'titolo e testo sono puliti', 'Stucco & Calce' === $doc['title'] && 1 === preg_match( '~<p[^>]*>Prima riga</p>~', $doc['content']['html'] ) && array( 'html' ) === array_keys( $doc['content'] ) );
check( 'lo shortcode è renderizzato nel contesto del post', str_contains( $doc['content']['html'], "Reso per $course" ) );
check( 'la chat non entra nel contenuto', ! str_contains( $doc['content']['html'], 'concierge' ) );
check( 'arrivano solo i campi scelti', array( 'durata' => '8 ore', 'orari_0_giorno' => 'lunedì', 'orari_1_giorno' => 'martedì' ) === $doc['fields'] );
check( 'il documento ha la lingua e l\'ID di correlazione', (string) $course === $doc['translation_group'] && '' !== $doc['language'] );
check( 'arrivano le tassonomie, con il percorso dei termini', 1 === count( $doc['taxonomies'][0]['terms'] ) && array( 'Principianti', 'Base' ) === $doc['taxonomies'][0]['terms'][0]['path'] );
$defined = api( '/v1/taxonomies' )[1]['taxonomies'];
check( 'arrivano le definizioni delle tassonomie', array( 'livello' ) === array_column( $defined, 'name' ) && 'Livelli' === $defined[0]['label'] && $defined[0]['hierarchical'] && array( 'corso' ) === $defined[0]['content_types'] );

$used = api( '/v1/license' )[1]['usage']['analyses']['used'];
wp_update_post( array( 'ID' => $course ) );
run_queue();
check( 'un salvataggio senza modifiche non consuma il piano', api( '/v1/license' )[1]['usage']['analyses']['used'] === $used );
wp_update_post( array( 'ID' => $course, 'post_content' => 'Testo nuovo' ) );
wp_update_post( array( 'ID' => $course, 'post_content' => 'Testo nuovissimo' ) );
check( 'due modifiche ravvicinate danno un invio solo', 1 === run_queue() && 'Testo nuovissimo' === sent_text( $course ) );

$builder = new DocumentBuilder( new Renderer() );
$client  = new ApiClient();
$before  = ApiClient::version();
$late    = $builder->build( get_post( $course ), $before );
check( 'la versione è quella presa prima di leggere il post', $before === $late['version'] && $before < ( $builder->build( get_post( $course ) )['version'] ?? 0 ) );
wp_update_post( array( 'ID' => $course, 'post_content' => 'Testo definitivo' ) );
run_queue();
$answer = $client->put_document( $late );
settle();
check( 'un invio partito prima e arrivato dopo non sovrascrive', 'superseded' === $answer['status'] && 'Testo definitivo' === sent_text( $course ) );
check( 'nemmeno un\'eliminazione in ritardo toglie il contenuto nuovo', 'superseded' === $client->delete_document( $course, $before )['status'] && 200 === api( "/v1/documents/$course" )[0] );
$used = api( '/v1/license' )[1]['usage']['analyses']['used'];
wp_update_post( array( 'ID' => $course ) );
run_queue();
check( 'la versione da sola non provoca un nuovo invio', $used === api( '/v1/license' )[1]['usage']['analyses']['used'] );

if ( class_exists( '\Elementor\Plugin' ) ) {
	$widget = static fn( string $name, array $settings ): array => array( 'id' => substr( md5( $name ), 0, 7 ), 'elType' => 'widget', 'widgetType' => $name, 'settings' => $settings, 'elements' => array() );
	$built  = array();
	foreach ( array( 'Prima', 'Seconda' ) as $name ) {
		$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $name, 'post_content' => 'Copia non aggiornata' ) );
		$data = array(
			array(
				'id'       => 'abc1234',
				'elType'   => 'container',
				'settings' => array(),
				'elements' => array( $widget( 'text-editor', array( 'editor' => "<p>$name in Elementor</p>" ) ), $widget( 'shortcode', array( 'shortcode' => '[concierge_chat]' ) ) ),
			),
		);
		update_post_meta( $page, '_elementor_edit_mode', 'builder' );
		update_post_meta( $page, '_elementor_data', wp_slash( wp_json_encode( $data ) ) );
		$built[ $page ] = "$name in Elementor";
	}
	run_queue();
	$sent = array();
	foreach ( array_keys( $built ) as $page ) {
		$content       = api( "/v1/documents/$page" )[1]['content'];
		$sent[ $page ] = str_contains( $content['html'], 'concierge' ) ? 'contiene la chat' : trim( wp_strip_all_tags( $content['html'] ) );
	}
	check( 'le pagine Elementor arrivano con il loro contenuto, senza la chat', $built === $sent );
	foreach ( array_keys( $built ) as $page ) {
		wp_delete_post( $page, true );
	}
	run_queue();
} else {
	echo "--   Elementor non attivo: prova saltata\n";
}

SyncQueue::push_all();
run_queue();
check( 'la sincronizzazione completa invia i contenuti già presenti', 200 === api( "/v1/documents/$old" )[0] && 'done' === SyncQueue::progress()['']['state'] );

$indexed = static fn(): int => api( '/v1/license' )[1]['usage']['analyses']['used'];
$used    = $indexed();
SyncQueue::push_all( 'corso' );
run_queue();
check( 'l\'invio differenziale salta i contenuti invariati', $used === $indexed() && array( 0, 2 ) === array( SyncQueue::progress()['corso']['sent'], SyncQueue::progress()['corso']['unchanged'] ) );
check( 'il pannello conta inviati e modificati', array( 'total' => 2, 'sent' => 2, 'changed' => 0, 'errors' => 0 ) === SyncStatus::of( 'corso' ) );
$new = wp_insert_post( array( 'post_type' => 'corso', 'post_status' => 'publish', 'post_title' => 'Nuovo' ) );
wp_update_post( array( 'ID' => $old, 'post_content' => 'Cambiato' ) );
SyncQueue::clear();
update_post_meta( $old, Syncer::META_DATE, time() - 60 );
check( 'i contenuti nuovi e modificati risultano da inviare', array( 'total' => 3, 'sent' => 2, 'changed' => 1, 'errors' => 0 ) === SyncStatus::of( 'corso' ) );
SyncQueue::push_all( 'corso' );
run_queue();
check( 'l\'invio differenziale manda solo quelli', $used + 2 === $indexed() && 2 === SyncQueue::progress()['corso']['sent'] && 'Cambiato' === sent_text( $old ) );
SyncQueue::push_all( 'corso', true );
run_queue();
check( 'il reinvio manda tutti i contenuti del tipo, e solo di quello', 3 === SyncQueue::progress()['corso']['sent'] && ! isset( SyncQueue::progress()['page'] ) );
SyncQueue::push_all( 'corso' );
$stale = SyncQueue::progress()['corso']['run'];
SyncQueue::push_all( 'corso' );
do_action( SyncQueue::ALL, 0, 'corso', $stale );
check( 'un invio sostituito si ferma', 'running' === SyncQueue::progress()['corso']['state'] );
wp_delete_post( $new, true );
run_queue();
Evaluator::start( 'corso' );
check( 'ripetere il test di un tipo non tocca gli altri', array( 'pending', 'pending' ) !== array_column( Evaluator::results(), 'state' ) && 'pending' === Evaluator::results()['corso']['state'] );
SyncQueue::push_evaluate( 'corso' );
run_queue();
check( 'il test ripetuto si completa', 'done' === Evaluator::results()['corso']['state'] );

$many = array();
foreach ( range( 1, 45 ) as $n ) {
	$many[] = wp_insert_post( array( 'post_type' => 'corso', 'post_status' => 'publish', 'post_title' => "Corso $n" ) );
}
SyncQueue::clear();
SyncQueue::push_all();
wp_unschedule_hook( SyncQueue::ALL );
do_action( SyncQueue::ALL, 0, '', SyncQueue::progress()['']['run'] );
$count = static fn(): int => count( array_filter( api( '/v1/documents' )[1]['documents'], static fn( array $item ): bool => 'corso' === $item['type'] ) );
check( 'un solo evento elabora più blocchi', 47 === $count() && 'done' === SyncQueue::progress()['']['state'] );
wp_update_post( array( 'ID' => $many[0], 'post_content' => str_repeat( 'parola ', 5000 ) ) );
SyncQueue::push_evaluate();
run_queue();
$sizes = array_column( Evaluator::results()['corso']['data']['samples'], 'tokens' );
check( 'il campione ha tre esempi e la stima conta tutti i contenuti', 3 === count( $sizes ) && 47 === Evaluator::results()['corso']['estimate']['documents'] );
$guess = Evaluator::results()['corso']['estimate']['tokens'];
$real  = array_column( api( '/v1/stats' )[1]['by_type'], 'tokens', 'type' )['corso'];
check( "la stima regge anche con un contenuto molto lungo ($guess contro $real token)", abs( $guess - $real ) < $real * 0.15 );
foreach ( $many as $one ) {
	wp_delete_post( $one, true );
}
run_queue();
check( 'le eliminazioni in blocco arrivano tutte', 2 === $count() );
check( 'il pannello riceve quantità e peso della knowledge', 2 <= ( new Account( new ApiClient() ) )->refresh()['data']['knowledge']['documents'] );
require_once ABSPATH . 'wp-admin/includes/admin.php';
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
$_GET['tab'] = 'account';
ob_start();
( new SettingsPage( new Account( new ApiClient() ), new FieldSampler() ) )->page();
$panel = ob_get_clean();
unset( $_GET['tab'] );
wp_set_current_user( 0 );
$usage = api( '/v1/license' )[1]['usage'];
$shown = array( $usage['documents']['used'], $usage['documents']['limit'], $usage['analyses']['used'], $usage['analyses']['limit'], $usage['analyses']['bonus'] );
$rows  = vsprintf( '%s of %s|%s of %s|%s analyses available', array_map( 'number_format_i18n', $shown ) );
check( 'il pannello distingue documenti, analisi e bonus', array() === array_filter( explode( '|', $rows ), static fn( string $row ): bool => ! str_contains( $panel, "<td>$row</td>" ) ) );

/* Modello che risponde. L'elenco è scritto qui: così la prova vale anche sul backend, che ne ha altri. */
$answers_tab = static function ( array $models ): string {
	$state                   = ( new Account( new ApiClient() ) )->stored();
	$state['data']['models'] = $models;
	update_option( Account::OPTION, $state );
	wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	$_GET['tab'] = 'prompts';
	ob_start();
	( new SettingsPage( new Account( new ApiClient() ), new FieldSampler() ) )->page();
	unset( $_GET['tab'] );
	wp_set_current_user( 0 );
	return (string) ob_get_clean();
};
$picked = static fn( string $panel ): ?string => preg_match( '/\[model\]" value="([^"]*)" +checked/', $panel, $found ) ? $found[1] : null;
$offer  = array( array( 'id' => 'uno', 'name' => 'Modello uno', 'eu_only' => true ), array( 'id' => 'due', 'name' => 'Modello due', 'eu_only' => false ) );
check( 'il servizio elenca i modelli', array( 'id', 'name', 'eu_only' ) === array_keys( api( '/v1/license' )[1]['models'][0] ) );
$panel = $answers_tab( $offer );
check( 'il pannello parte dal modello predefinito', '' === $picked( $panel ) && str_contains( $panel, 'Default: Modello uno<' ) );
check( 'il pannello avvisa se i dati possono uscire dall\'Unione europea', str_contains( $panel, 'Modello due (data may be processed outside the European Union)' ) );
$prompts = Settings::prompts();
check( 'senza scelta il servizio non riceve un modello', ! isset( api( '/v1/config' )[1]['model'] ) );
update_option( Settings::PROMPTS, Settings::sanitize_prompts( array( 'model' => 'due' ) + $prompts ) );
run_queue();
$sent = api( '/v1/config' )[1];
check( 'il modello scelto arriva al servizio, separato dai prompt', 'due' === $sent['model'] && array( 'site' => $prompts['site'], 'answers' => $prompts['answers'] ) === $sent['prompts'] );
check( 'il pannello mostra il modello scelto', 'due' === $picked( $answers_tab( $offer ) ) );
check( 'un modello non più disponibile torna al predefinito', '' === $picked( $answers_tab( array( $offer[0], array( 'id' => 'tre' ) + $offer[1] ) ) ) );
$panel = $answers_tab( array( $offer[0] ) );
check( 'senza alternative il pannello non chiede nulla e conserva la scelta', null === $picked( $panel ) && str_contains( $panel, 'type="hidden" name="concierge_chat_prompts[model]" value="due"' ) );
update_option( Settings::PROMPTS, $prompts );
( new Account( new ApiClient() ) )->refresh();
run_queue();

wp_update_post( array( 'ID' => $old, 'post_password' => 'x' ) );
run_queue();
check( 'un post protetto da password esce dalla knowledge', 404 === api( "/v1/documents/$old" )[0] );
wp_update_post( array( 'ID' => $old, 'post_password' => '' ) );
run_queue();
wp_delete_post( $old, true );
run_queue();
check( 'un post eliminato esce dalla knowledge', 404 === api( "/v1/documents/$old" )[0] );
wp_update_post( array( 'ID' => $course, 'post_status' => 'draft' ) );
run_queue();
check( 'un post depubblicato esce dalla knowledge', 404 === api( "/v1/documents/$course" )[0] && ! Syncer::is_synced( $course ) );
wp_update_post( array( 'ID' => $course, 'post_status' => 'publish' ) );
run_queue();
check( 'un post ripubblicato torna nella knowledge', 200 === api( "/v1/documents/$course" )[0] );
wp_trash_post( $course );
run_queue();
check( 'un post nel cestino esce dalla knowledge', 404 === api( "/v1/documents/$course" )[0] && ! Syncer::is_synced( $course ) );
wp_untrash_post( $course );
wp_publish_post( $course );
run_queue();
update_option( Settings::KNOWLEDGE, array() );
SyncQueue::push_all();
run_queue();
check( 'togliere un tipo e sincronizzare svuota la knowledge', 0 === api( '/v1/documents' )[1]['total'] );
update_option( Settings::KNOWLEDGE, $clean );
check( 'un tipo tolto e rimesso va confermato di nuovo', array() === Settings::confirmed() );
Settings::confirm();
wp_update_post( array( 'ID' => $course ) );
run_queue();

/* Siti in più lingue. Con Polylang attivo si usa quello; altrimenti si simulano gli hook documentati di WPML, che è a pagamento. */
$added = array();
$first = apply_filters( 'wpml_current_language', null );
if ( function_exists( 'pll_set_post_language' ) ) {
	echo "     con Polylang\n";
	$back   = $first; // Polylang torna alla lingua di inizio richiesta, WPML a quella di prima.
	$assign = static function ( int $main, int $translated ): void {
		pll_set_post_language( $main, 'en' );
		pll_set_post_language( $translated, 'it' );
		pll_save_post_translations( array( 'en' => $main, 'it' => $translated ) );
	};
} else {
	echo "     con gli hook di WPML simulati\n";
	$back   = 'it';
	$spoken = array();
	$scopes = array();
	$assign = static function ( int $main, int $translated ) use ( &$spoken ): void {
		$spoken = array( $main => 'en', $translated => 'it' );
	};
	$added  = array(
		'wpml_default_language'        => static fn(): string => 'en',
		'wpml_current_language'        => static function () use ( &$scopes ): string {
			return end( $scopes ) ?: 'en';
		},
		'wpml_switch_language'         => static function ( $code ) use ( &$scopes ): void {
			null === $code ? array_pop( $scopes ) : array_push( $scopes, $code );
		},
		'wpml_is_translated_post_type' => static fn( $value, string $type ): bool => 'page' === $type,
		'wpml_post_language_details'   => static function ( $value, int $post ) use ( &$spoken ): ?array {
			return isset( $spoken[ $post ] ) ? array( 'language_code' => $spoken[ $post ] ) : null;
		},
		'wpml_object_id'               => static function ( $post, $type, $original, $code ) use ( &$spoken ) {
			return isset( $spoken[ $post ] ) ? array_search( $code, $spoken, true ) : $post;
		},
		// Come WPML, le query vedono solo la lingua corrente.
		'posts_where'                  => static function ( string $where ) use ( &$spoken ): string {
			$hidden = array_keys( array_diff( $spoken, array( apply_filters( 'wpml_current_language', null ) ) ) );
			return $hidden ? "$where AND {$GLOBALS['wpdb']->posts}.ID NOT IN (" . implode( ',', $hidden ) . ')' : $where;
		},
	);
	foreach ( $added as $hook => $callback ) {
		add_filter( $hook, $callback, 10, 4 );
	}
}
add_shortcode( 'prova_lingua', static fn(): string => 'Lingua ' . apply_filters( 'wpml_current_language', null ) );
$count_before = SyncStatus::of( 'page' )['total'];
$main         = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Paint', 'post_content' => '[prova_lingua]', 'meta_input' => array( 'resa' => '10 L' ) ) );
$translated   = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Pittura', 'post_content' => '[prova_lingua]', 'meta_input' => array( 'resa' => '10 mq' ) ) );
$assign( $main, $translated );
$calls = array();
$spy   = static function ( $response, string $context, string $class, array $request, string $url ) use ( &$calls ): void {
	$calls[] = array( $request['method'], basename( $url ), $request['headers']['X-Concierge-Site'] ?? '' );
};
add_action( 'http_api_debug', $spy, 10, 5 );
// Il pannello aperto in italiano, su un sito con un dominio per lingua.
do_action( 'wpml_switch_language', 'it' );
$other = static fn(): string => 'https://it.example.test/';
add_filter( 'home_url', $other );
run_queue();
$sent_page = api( "/v1/documents/$main" )[1];
check( 'parte solo la lingua principale', 200 === api( "/v1/documents/$main" )[0] && ! in_array( (string) $translated, array_column( $calls, 1 ), true ) );
check( 'il documento dichiara lingua e gruppo', array( 'en', (string) $main ) === array( $sent_page['language'], $sent_page['translation_group'] ) );
check( 'il contenuto si legge nella lingua principale', 'Lingua en' === sent_text( $main ) );
check( 'il sito della licenza non cambia con la lingua', array( get_option( 'home' ) ) === array_values( array_unique( array_filter( array_column( $calls, 2 ) ) ) ) );
check( 'dopo ogni lavoro torna la lingua di prima', $back === apply_filters( 'wpml_current_language', null ) );
check( 'i conteggi del pannello valgono per la lingua principale', $count_before + 1 === SyncStatus::of( 'page' )['total'] );
check( 'gli esempi dei campi sono nella lingua principale', '10 L' === ( ( new FieldSampler() )->sample( 'page' )['resa'] ?? '' ) );
check( 'un tipo che non si traduce resta incluso', Settings::is_eligible( get_post( $course ) ) && 1 === SyncStatus::of( 'corso' )['total'] );
$calls = array();
SyncQueue::push_all( 'page', true );
run_queue();
check( 'il reinvio non chiama il servizio per le traduzioni', in_array( (string) $main, array_column( $calls, 1 ), true ) && ! in_array( (string) $translated, array_column( $calls, 1 ), true ) );
$assign( $translated, $main );
SyncQueue::push_all( 'page' );
run_queue();
check( 'un contenuto che cambia lingua esce dalla knowledge', 404 === api( "/v1/documents/$main" )[0] && 200 === api( "/v1/documents/$translated" )[0] );
remove_action( 'http_api_debug', $spy );
remove_filter( 'home_url', $other );
do_action( 'wpml_switch_language', null );
wp_delete_post( $main, true );
wp_delete_post( $translated, true );
run_queue();
foreach ( $added as $hook => $callback ) {
	remove_filter( $hook, $callback );
}

$html = do_shortcode( '[concierge_chat]' );
check( 'lo shortcode carica il widget senza esporre la licenza', wp_script_is( 'concierge-chat-widget' ) && str_contains( $html, '<concierge-chat public-key="pk_demo_active"' ) && ! str_contains( $html, 'CONCIERGE-DEMO' ) );

/* Aspetto e pulsante flottante. Ogni prova è una pagina nuova. */
$footer = static function ( string $content = '', bool $head = false ): string {
	$chat = new Shortcode( new Account( new ApiClient() ) );
	remove_all_actions( 'wp_footer' );
	$chat->register();
	if ( $head ) {
		$seo = static fn() => do_shortcode( '[concierge_chat]' );
		remove_all_actions( 'wp_head' );
		add_action( 'wp_head', $seo );
		do_action( 'wp_head' );
	}
	ob_start();
	echo do_shortcode( $content );
	do_action( 'wp_footer' );
	return ob_get_clean();
};
wp_dequeue_script( 'concierge-chat-widget' );
check( 'senza scelte nel pannello la chat non compare e non si carica', '' === $footer() && ! wp_script_is( 'concierge-chat-widget' ) );
$look = array( 'display' => 'floating', 'position' => 'left', 'heading' => 'Chiedi "a noi" <b>x</b>', 'welcome' => "Ciao!\nCerchi un corso?", 'color' => '#A1B2C3' );
update_option( Settings::APPEARANCE, Settings::sanitize_appearance( $look ) );
check( 'l\'aspetto si sanifica, e due volte non cambia nulla', array( 'heading' => 'Chiedi "a noi" x', 'color' => '#a1b2c3' ) + $look == Settings::appearance() && Settings::appearance() === Settings::sanitize_appearance( Settings::appearance() ) );
$colors = array_map( static fn( $color ): string => Settings::sanitize_appearance( array( 'color' => $color ) )['color'], array( 'red', '#fff', "#a1b2c3\n", '#a1b2c3;background:url(x)', array( '#a1b2c3' ) ) );
check( 'passa solo un colore nella forma #rrggbb', array( '' ) === array_values( array_unique( $colors ) ) );
$button = $footer();
check( 'il pulsante flottante ha posizione, testi e colore scelti', 1 === substr_count( $button, '<concierge-chat ' ) && str_contains( $button, 'mode="floating" position="left"' ) && str_contains( $button, 'heading="Chiedi &quot;a noi&quot; x" welcome="Ciao!' ) && str_contains( $button, 'style="--concierge-chat-accent:#a1b2c3"' ) );
$inline = $footer( '[concierge_chat]' );
check( 'con lo shortcode nella pagina il pulsante non si aggiunge', 1 === substr_count( $inline, '<concierge-chat ' ) && ! str_contains( $inline, 'floating' ) && str_contains( $inline, 'heading=' ) );
check( 'uno shortcode letto nell\'intestazione non conta', str_contains( $footer( '', true ), 'mode="floating"' ) );
$_GET['tab'] = 'appearance';
require_once ABSPATH . 'wp-admin/includes/admin.php';
wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
ob_start();
( new SettingsPage( new Account( new ApiClient() ), new FieldSampler() ) )->page();
$panel = ob_get_clean();
unset( $_GET['tab'] );
wp_set_current_user( 0 );
check( 'la scheda Aspetto mostra le scelte salvate', 1 === preg_match( '/value="floating"\s+checked/', $panel ) && 1 === preg_match( '/value="left"\s+checked/', $panel ) && str_contains( $panel, 'value="#a1b2c3"' ) && str_contains( $panel, 'Cerchi un corso?</textarea>' ) );

/* Prova della chat nel pannello, con la licenza attiva e senza. */
$test_tab = static function (): string {
	$_GET['tab'] = 'test';
	ob_start();
	( new SettingsPage( new Account( new ApiClient() ), new FieldSampler() ) )->page();
	unset( $_GET['tab'] );
	return ob_get_clean();
};
$panel = $test_tab();
check( 'la scheda Prova mostra la chat nella pagina, con l\'aspetto scelto e il tasto per azzerarla', wp_script_is( 'concierge-chat-widget' ) && 1 === substr_count( $panel, '<concierge-chat ' ) && ! str_contains( $panel, 'mode="floating"' ) && str_contains( $panel, 'heading="Chiedi' ) && str_contains( $panel, 'Reset the conversation' ) );
$state = get_option( Account::OPTION );
update_option( Account::OPTION, array( 'data' => array( 'status' => 'expired' ) + $state['data'] ) + $state );
$panel = $test_tab();
check( 'senza licenza attiva la scheda Prova non mostra la chat', ! str_contains( $panel, '<concierge-chat ' ) && ! str_contains( $panel, 'Reset the conversation' ) );
update_option( Account::OPTION, $state );
delete_option( Settings::APPEARANCE );

$release = array( 'name' => 'Concierge Chat', 'slug' => 'concierge-chat', 'version' => '99.0.0', 'homepage' => 'https://example.test/v99.0.0', 'download_url' => 'https://example.test/concierge-chat.zip', 'requires' => '6.2', 'requires_php' => '8.0', 'tested' => '7.2', 'sections' => array( 'changelog' => 'Novità' ) );
$github  = static function ( $response, array $args, string $url ) use ( &$release ) {
	// WordPress.org non serve: si prova solo il controllo su GitHub.
	$found = Updates::INFO_URL === $url ? $release : array( 'plugins' => array(), 'no_update' => array(), 'translations' => array() );
	return array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'body' => wp_json_encode( $found ), 'response' => array( 'code' => null === $found ? 404 : 200, 'message' => '' ) );
};
$offered = static function (): array {
	delete_site_transient( 'update_plugins' );
	wp_update_plugins();
	$updates = get_site_transient( 'update_plugins' );
	$file    = plugin_basename( CONCIERGE_CHAT_FILE );
	return array( $updates->response[ $file ] ?? null, $updates->no_update[ $file ] ?? null );
};
require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
add_filter( 'pre_http_request', $github, 10, 3 );
$update  = $offered()[0];
$details = plugins_api( 'plugin_information', array( 'slug' => 'concierge-chat' ) );
check( 'una versione nuova compare tra gli aggiornamenti', '99.0.0' === $update->new_version && $release['download_url'] === $update->package );
check( 'i dettagli della versione arrivano dal rilascio', '99.0.0' === $details->version && 'Novità' === $details->sections['changelog'] && $release['download_url'] === $details->download_link );
check( 'gli altri plugin su GitHub non ricevono questo aggiornamento', false === apply_filters( 'update_plugins_github.com', false, array(), 'altro/altro.php', array() ) );
$release['version'] = CONCIERGE_CHAT_VERSION;
check( 'la versione installata non si propone di nuovo', null === $offered()[0] && null !== $offered()[1] );
$release = null;
check( 'senza rilasci pubblici non si propone nulla', array( null, null ) === $offered() );
remove_filter( 'pre_http_request', $github );
delete_site_transient( 'update_plugins' );

$plugin_file = plugin_basename( CONCIERGE_CHAT_FILE );
delete_site_option( Updates::OPTION );
update_site_option( 'auto_update_plugins', array( 'altro/altro.php' ) );
Updates::enable_auto_update();
check( 'gli aggiornamenti automatici si attivano da soli, senza toccare gli altri plugin', array( 'altro/altro.php', $plugin_file ) === get_site_option( 'auto_update_plugins' ) );
update_site_option( 'auto_update_plugins', array( 'altro/altro.php' ) );
Updates::enable_auto_update();
check( 'chi li spegne non se li ritrova accesi', array( 'altro/altro.php' ) === get_site_option( 'auto_update_plugins' ) );
delete_site_option( 'auto_update_plugins' );

$timeout = 0;
$signed  = array();
$down    = static function ( $response, array $args ) use ( &$timeout, &$signed ): WP_Error {
	$timeout = $args['timeout'];
	if ( ! empty( $args['body'] ) ) {
		$signed[] = hash( 'sha256', $args['body'] ) === ( $args['headers']['x-amz-content-sha256'] ?? '' ) && 'CONCIERGE-DEMO-ACTIVE' === ( $args['headers']['X-Concierge-License'] ?? '' );
	}
	return new WP_Error( 'http_request_failed', 'giù' );
};
add_filter( 'pre_http_request', $down, 10, 2 );
wp_update_post( array( 'ID' => $course, 'post_content' => 'Con API ferma' ) );
run_queue();
SyncQueue::push_evaluate();
run_queue();
$pending = Evaluator::results()['corso']['state'];
( new Account( new ApiClient() ) )->refresh();
remove_filter( 'pre_http_request', $down );
check( 'le richieste portano la licenza e l\'impronta del corpo che servono a CloudFront', array() !== $signed && ! in_array( false, $signed, true ) );
check( 'il plugin aspetta più dei 25 secondi concessi al servizio', $timeout > 25 );
check( 'un errore di rete programma un nuovo tentativo', false !== wp_next_scheduled( SyncQueue::POST, array( $course, 2 ) ) );
check( 'anche la valutazione riprova', 'pending' === $pending && false !== wp_next_scheduled( SyncQueue::EVALUATE, array( 2 ) ) );
check( 'il pannello salva il codice dell\'errore e lo traduce', 'http_request_failed' === ( new Account( new ApiClient() ) )->stored()['error'] && str_contains( Messages::error( 'http_request_failed' ), 'cannot be reached' ) );
check( 'un errore di rete non spegne la chat', null !== ( new Account( new ApiClient() ) )->widget() );

SyncQueue::clear();
check( 'prima del cambio di licenza il post risulta inviato', Syncer::is_synced( $course ) );
update_option( Settings::LICENSE, 'CONCIERGE-DEMO-EXPIRED' );
check( 'con un\'altra licenza si riparte da zero', ! Syncer::is_synced( $course ) );
$user = get_current_user_id();
wp_set_current_user( 0 );
$visitor = do_shortcode( '[concierge_chat]' );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) )[0] );
$admin = do_shortcode( '[concierge_chat]' );
wp_set_current_user( $user );
check( 'con la licenza scaduta la chat sparisce e solo chi amministra legge il motivo', '' === $visitor && str_contains( $admin, '<p>' ) && ! str_contains( $admin, 'concierge-chat' ) );
wp_delete_post( $course, true );
SyncQueue::clear();

/* Codici e traduzioni. */
$invalid = ( new ApiClient() )->put_config( array() );
check( 'le API rispondono con un codice', is_wp_error( $invalid ) && 'license_expired' === Messages::code( $invalid ) );
$codes   = array( 'license_missing', 'license_invalid', 'license_expired', 'license_suspended', 'site_missing', 'site_mismatch', 'quota_exceeded', 'feature_not_enabled', 'document_not_found', 'invalid_body', 'invalid_document', 'invalid_evaluation', 'invalid_config', 'invalid_taxonomies', 'invalid_widget_config', 'indexing_failed', 'internal_error', 'not_configured', 'encoding', 'render', 'http_request_failed', 'http_503' );
$unknown = array_filter( $codes, static fn( string $code ): bool => str_contains( Messages::error( $code ), $code ) );
check( 'ogni codice ha un testo', ! $unknown && 'Unexpected error (nuovo_codice).' === Messages::error( 'nuovo_codice' ) && '' === Messages::error( '' ) );
$issues = array_map( array( Messages::class, 'issue' ), array( 'empty', 'too_short', 'too_long' ) );
check( 'ogni suggerimento ha un testo', 3 === count( array_unique( $issues ) ) && ! str_contains( implode( $issues ), 'Unexpected' ) );

$plugin = dirname( __DIR__ );
$mo     = new MO();
$mo->import_from_file( $plugin . '/languages/concierge-chat-it_IT.mo' );
$missing = array();
foreach ( array_merge( glob( $plugin . '/src/*.php' ), glob( $plugin . '/src/*/*.php' ) ) as $file ) {
	preg_match_all( "/\\b(?:__|_n|esc_html__|esc_attr__)\\( '((?:[^'\\\\\\\\]|\\\\\\\\.)*)'/", file_get_contents( $file ), $found );
	foreach ( array_map( 'stripslashes', $found[1] ) as $string ) {
		if ( ! isset( $mo->entries[ $string ] ) ) {
			$missing[] = $string;
		}
	}
}
check( 'la traduzione italiana è completa' . ( $missing ? ': manca "' . implode( '", "', $missing ) . '"' : '' ), ! $missing && count( $mo->entries ) > 80 );
load_textdomain( 'concierge-chat', $plugin . '/languages/concierge-chat-it_IT.mo' );
check( 'il pannello parla anche italiano', 'La licenza è scaduta.' === Messages::error( 'license_expired' ) );
unload_textdomain( 'concierge-chat' );

/* Contenuti difficili: qui basta il documento, senza invio. */
$dirty = '<p>Prima</p><script type="module">var a = "<p>no</p>";</script><STYLE>p{}</STYLE><noscript>no</noscript><img alt="Mappa: data:oggi" data-lazy-src="data:image/png;base64,AAAA" src=\'data:image/svg+xml,%3Csvg%3E\'><img src="https://example.test/a.png"><p>Dopo</p>';
check( 'script, stili e file incorporati spariscono, il resto no', '<p>Prima</p><img alt="Mappa: data:oggi"  ><img src="https://example.test/a.png"><p>Dopo</p>' === Html::clean( $dirty ) );
check( 'gli shortcode orfani spariscono, il testo che racchiudono no', '<p>Testo</p> e Prenota' === Html::without_orphan_shortcodes( '[vc_row][galleria id=&#8221;5&#8243;]<p>Testo</p>[/vc_row] e [bottone url="x"]Prenota[/bottone]' ) );
$legit = '<p title="[a_b]">[nota] [1] [e-mail] [sic] [caso di prova] [[altro_shortcode]] [gallery] <code>[altro_shortcode id="1"]</code></p>';
check( 'le parentesi quadre legittime restano', $legit === Html::without_orphan_shortcodes( $legit ) );

register_post_type( 'scheda', array( 'public' => true, 'label' => 'Schede' ) );
register_post_type( 'interno', array( 'public' => false, 'label' => 'Interni' ) );
$make = static fn( string $title, string $status = 'publish', array $more = array() ): int => wp_insert_post( $more + array( 'post_type' => 'scheda', 'post_status' => $status, 'post_title' => $title ) );
$card = $make( 'Fiera', 'publish', array( 'post_content' => '<p>Testo</p><script>no()</script>[altro_shortcode]' ) );
$made = array( $card, $make( 'Piazza & Tigli' ), $make( 'Segreta', 'draft' ), $make( 'Con password', 'publish', array( 'post_password' => 'x' ) ), $make( 'Solo nome', 'publish', array( 'post_type' => 'interno' ) ) );
list( , $square, $draft, $locked, $inner ) = $made;
$users = array();
foreach ( array( 'Maria Prova', 'maria@example.test', 'login-prova' ) as $i => $display ) {
	$login   = 2 === $i ? 'login-prova' : "prova-$i";
	$users[] = username_exists( $login ) ?: wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => "prova-$i@example.test", 'display_name' => $display ) );
}
update_post_meta( $card, 'avviso', '<b>Chiuso</b><script>no()</script>' );
update_post_meta( $card, 'dati', array( 'n' => 4, 'html' => '<i>x</i><style>i{}</style>' ) );
update_post_meta( $card, '_nascosto', 'x' );

if ( function_exists( 'acf_add_local_field_group' ) ) {
	$field = static fn( string $name, string $type, array $more = array() ): array => $more + array( 'key' => "field_prova_$name", 'name' => $name, 'label' => "Etichetta $name", 'type' => $type );
	$group = static fn( string $name, array $location, array $fields ) => acf_add_local_field_group( array( 'key' => "group_prova_$name", 'title' => $name, 'location' => $location, 'fields' => $fields ) );
	$is    = static fn( string $type, string $operator = '==' ): array => array( 'param' => 'post_type', 'operator' => $operator, 'value' => $type );
	$group(
		'scheda',
		array( array( $is( 'scheda' ), array( 'param' => 'post_status', 'operator' => '==', 'value' => 'draft' ) ) ),
		array(
			$field( 'luogo', 'post_object' ),
			$field( 'vicini', 'relationship' ),
			$field( 'rotto', 'post_object' ),
			$field( 'bozza', 'post_object' ),
			$field( 'pagina', 'page_link', array( 'multiple' => 1 ) ),
			$field( 'argomento', 'taxonomy', array( 'taxonomy' => 'livello' ) ),
			$field( 'referenti', 'user', array( 'multiple' => 1 ) ),
			$field( 'posti', 'number' ),
			$field( 'scheda_tab', 'tab' ),
			$field( 'sede', 'group', array( 'sub_fields' => array( $field( 'citta', 'text' ), $field( 'vicino', 'post_object' ) ) ) ),
		)
	);
	$group( 'altro', array( array( $is( 'scheda', '!=' ) ) ), array( $field( 'estraneo', 'text' ) ) );
	$group( 'opzioni', array( array( array( 'param' => 'user_form', 'operator' => '==', 'value' => 'all' ) ) ), array( $field( 'profilo', 'text' ) ) );

	$values = array( 'luogo' => $square, 'vicini' => array( $square, $draft, $locked, $inner, 999999 ), 'rotto' => 999999, 'bozza' => $draft, 'pagina' => array( $square, home_url( '/archivio/' ) ), 'argomento' => $base, 'referenti' => $users, 'posti' => $square, 'sede' => array( 'field_prova_citta' => 'Roma', 'field_prova_vicino' => $square ) );
	foreach ( $values as $name => $value ) {
		update_field( "field_prova_$name", $value, $card );
	}
	$defined = array_keys( Acf::labels( 'scheda' ) );
	check( 'si propongono i campi ACF del tipo, anche mai compilati', array( 'luogo', 'vicini', 'rotto', 'bozza', 'pagina', 'argomento', 'referenti', 'posti', 'sede_citta', 'sede_vicino' ) === $defined && isset( Acf::labels( 'corso' )['estraneo'] ) && ! isset( Acf::labels( 'corso' )['profilo'] ) );

	update_option( Settings::KNOWLEDGE, array( 'scheda' => array( 'prompt' => '', 'statuses' => array( 'publish' ), 'taxonomies' => array(), 'fields' => array_merge( $defined, array( 'avviso', 'dati' ) ), 'prefixes' => array() ) ) );
	$doc    = ( new DocumentBuilder( new Renderer() ) )->build( get_post( $card ) );
	$fields = (array) $doc['fields'];
	$link   = array( 'name' => 'Piazza & Tigli', 'url' => get_permalink( $square ) );
	check( 'un campo collegato porta nome e indirizzo, anche dentro un gruppo', $link === $fields['luogo'] && $link === $fields['sede_vicino'] );
	check( 'bozze, password e contenuti inesistenti non trapelano', array( $link, array( 'name' => 'Solo nome' ) ) === $fields['vicini'] && ! isset( $fields['rotto'] ) && ! isset( $fields['bozza'] ) );
	check( 'anche pagine e termini collegati sono leggibili', array( $link, array( 'name' => home_url( '/archivio/' ), 'url' => home_url( '/archivio/' ) ) ) === $fields['pagina'] && 'Base' === $fields['argomento']['name'] );
	check( 'di un utente si invia solo il nome pubblico', array( array( 'name' => 'Maria Prova' ) ) === $fields['referenti'] );
	check( 'gli altri campi ACF restano come sono', (string) $square === $fields['posti'] );
	check( 'contenuto e campi arrivano senza codice', str_contains( $doc['content']['html'], '<p>Testo</p>' ) && ! preg_match( '/script|\[/', $doc['content']['html'] ) && '<b>Chiuso</b>' === $fields['avviso'] && array( 'n' => 4, 'html' => '<i>x</i>' ) === $fields['dati'] );

	require_once ABSPATH . 'wp-admin/includes/admin.php';
	wp_set_current_user( (int) get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] );
	add_filter( 'concierge_chat_available_types', static fn( array $types ): array => array_intersect_key( $types, array( 'scheda' => 1 ) ) );
	delete_post_meta( $card, 'posti' );
	ob_start();
	( new SettingsPage( new Account( new ApiClient() ), new FieldSampler() ) )->page();
	$panel = ob_get_clean();
	check( 'il pannello propone i campi mai compilati, con la loro etichetta', str_contains( $panel, 'posti: Etichetta posti</label>' ) );
	check( 'il pannello avvisa e separa i campi nascosti', str_contains( $panel, 'Do not include internal notes' ) && strpos( $panel, 'value="_nascosto"' ) > strpos( $panel, 'Hidden fields (1)' ) );
} else {
	echo "--   ACF non attivo: prova saltata\n";
}
foreach ( $made as $one ) {
	wp_delete_post( $one, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
array_map( 'wp_delete_user', $users );
delete_option( Settings::KNOWLEDGE );
SyncQueue::clear();

echo $failures ? "\n$failures prove fallite\n" : "\nTutte le prove superate\n";
if ( function_exists( 'report_coverage' ) ) {
	report_coverage();
}
exit( $failures ? 1 : 0 );
