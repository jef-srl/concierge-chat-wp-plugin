<?php
/**
 * Prova il plugin su un WordPress vero, collegato ad concierge-chat-api-mock.
 *
 * Uso: WP_LOAD=/percorso/wp-load.php php tests/integration.php
 * Crea ed elimina contenuti: usare solo un sito di sviluppo.
 *
 * @package ConciergeChat
 */

// phpcs:disable

use ConciergeChat\Account;
use ConciergeChat\ApiClient;
use ConciergeChat\Evaluator;
use ConciergeChat\FieldSampler;
use ConciergeChat\Settings;
use ConciergeChat\Syncer;
use ConciergeChat\SyncQueue;
use ConciergeChat\SyncStatus;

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
	return $run;
}

/** Legge un'API del mock con la licenza corrente. */
function api( string $path ): array {
	$response = wp_remote_get( ApiClient::base_url() . $path, array( 'headers' => array( 'Authorization' => 'Bearer ' . Settings::license_key(), 'X-Concierge-Site' => home_url( '/' ) ) ) );
	return array( wp_remote_retrieve_response_code( $response ), json_decode( wp_remote_retrieve_body( $response ), true ) );
}

wp_remote_post( ApiClient::base_url() . '/_mock/reset' );
SyncQueue::clear();
foreach ( array( Settings::KNOWLEDGE, Settings::LICENSE, Settings::PROMPTS, Settings::CONFIRMED, Evaluator::OPTION, Account::OPTION, SyncQueue::PROGRESS ) as $option ) {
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
check( 'titolo e testo sono puliti', 'Stucco & Calce' === $doc['title'] && str_contains( $doc['content']['text'], 'Prima riga' ) );
check( 'lo shortcode è renderizzato nel contesto del post', str_contains( $doc['content']['html'], "Reso per $course" ) );
check( 'la chat non entra nel contenuto', ! str_contains( $doc['content']['html'], 'concierge' ) );
check( 'arrivano solo i campi scelti', array( 'durata' => '8 ore', 'orari_0_giorno' => 'lunedì', 'orari_1_giorno' => 'martedì' ) === $doc['fields'] );
check( 'il documento ha la lingua e l\'ID di correlazione', (string) $course === $doc['translation_group'] && '' !== $doc['language'] );
check( 'arrivano le tassonomie, con il percorso dei termini', 1 === count( $doc['taxonomies'][0]['terms'] ) && array( 'Principianti', 'Base' ) === $doc['taxonomies'][0]['terms'][0]['path'] );
$defined = api( '/v1/taxonomies' )[1]['taxonomies'];
check( 'arrivano le definizioni delle tassonomie', array( 'livello' ) === array_column( $defined, 'name' ) && 'Livelli' === $defined[0]['label'] && $defined[0]['hierarchical'] && array( 'corso' ) === $defined[0]['content_types'] );

$used = api( '/v1/license' )[1]['usage']['indexed_documents']['used'];
wp_update_post( array( 'ID' => $course ) );
run_queue();
check( 'un salvataggio senza modifiche non consuma il piano', api( '/v1/license' )[1]['usage']['indexed_documents']['used'] === $used );
wp_update_post( array( 'ID' => $course, 'post_content' => 'Testo nuovo' ) );
wp_update_post( array( 'ID' => $course, 'post_content' => 'Testo nuovissimo' ) );
check( 'due modifiche ravvicinate danno un invio solo', 1 === run_queue() && 'Testo nuovissimo' === api( "/v1/documents/$course" )[1]['content']['text'] );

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
		$sent[ $page ] = str_contains( $content['html'], 'concierge' ) ? 'contiene la chat' : $content['text'];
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

$indexed = static fn(): int => api( '/v1/license' )[1]['usage']['indexed_documents']['used'];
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
check( 'l\'invio differenziale manda solo quelli', $used + 2 === $indexed() && 2 === SyncQueue::progress()['corso']['sent'] && 'Cambiato' === api( "/v1/documents/$old" )[1]['content']['text'] );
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

$html   = do_shortcode( '[concierge_chat]' );
$before = implode( '', wp_scripts()->get_data( 'concierge-chat-widget', 'before' ) ?: array() );
check( 'lo shortcode carica il widget senza esporre la licenza', str_contains( $html, 'data-concierge-chat' ) && str_contains( $before, 'pk_demo_active' ) && ! str_contains( $before, 'CONCIERGE-DEMO' ) );

$down = static fn() => new WP_Error( 'http_request_failed', 'giù' );
add_filter( 'pre_http_request', $down );
wp_update_post( array( 'ID' => $course, 'post_content' => 'Con API ferma' ) );
run_queue();
SyncQueue::push_evaluate();
run_queue();
$pending = Evaluator::results()['corso']['state'];
( new Account( new ApiClient() ) )->refresh();
remove_filter( 'pre_http_request', $down );
check( 'un errore di rete programma un nuovo tentativo', false !== wp_next_scheduled( SyncQueue::POST, array( $course, 2 ) ) );
check( 'anche la valutazione riprova', 'pending' === $pending && false !== wp_next_scheduled( SyncQueue::EVALUATE, array( 2 ) ) );
check( 'un errore di rete non spegne la chat', null !== ( new Account( new ApiClient() ) )->widget() );

SyncQueue::clear();
check( 'prima del cambio di licenza il post risulta inviato', Syncer::is_synced( $course ) );
update_option( Settings::LICENSE, 'CONCIERGE-DEMO-EXPIRED' );
check( 'con un\'altra licenza si riparte da zero', ! Syncer::is_synced( $course ) );
check( 'con la licenza scaduta la chat non compare', '' === do_shortcode( '[concierge_chat]' ) );
wp_delete_post( $course, true );
SyncQueue::clear();

echo $failures ? "\n$failures prove fallite\n" : "\nTutte le prove superate\n";
exit( $failures ? 1 : 0 );
