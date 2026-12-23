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
register_taxonomy( 'livello', 'corso', array( 'label' => 'Livelli' ) );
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
wp_set_object_terms( $course, 'Base', 'livello' );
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
check( 'arrivano le tassonomie', 'Base' === $doc['taxonomies'][0]['terms'][0]['name'] );

$used = api( '/v1/license' )[1]['usage']['indexed_documents']['used'];
wp_update_post( array( 'ID' => $course ) );
run_queue();
check( 'un salvataggio senza modifiche non consuma il piano', api( '/v1/license' )[1]['usage']['indexed_documents']['used'] === $used );
wp_update_post( array( 'ID' => $course, 'post_content' => 'Testo nuovo' ) );
wp_update_post( array( 'ID' => $course, 'post_content' => 'Testo nuovissimo' ) );
check( 'due modifiche ravvicinate danno un invio solo', 1 === run_queue() && 'Testo nuovissimo' === api( "/v1/documents/$course" )[1]['content']['text'] );

SyncQueue::push_all();
run_queue();
check( 'la sincronizzazione completa invia i contenuti già presenti', 200 === api( "/v1/documents/$old" )[0] && 'done' === get_option( SyncQueue::PROGRESS )['state'] );

$many = array();
foreach ( range( 1, 45 ) as $n ) {
	$many[] = wp_insert_post( array( 'post_type' => 'corso', 'post_status' => 'publish', 'post_title' => "Corso $n" ) );
}
SyncQueue::clear();
SyncQueue::push_all();
wp_unschedule_hook( SyncQueue::ALL );
do_action( SyncQueue::ALL, 0 );
$count = static fn(): int => count( array_filter( api( '/v1/documents' )[1]['documents'], static fn( array $item ): bool => 'corso' === $item['type'] ) );
check( 'un solo evento elabora più blocchi', 47 === $count() && 'done' === get_option( SyncQueue::PROGRESS )['state'] );
wp_update_post( array( 'ID' => $many[0], 'post_content' => str_repeat( 'parola ', 5000 ) ) );
SyncQueue::push_evaluate();
run_queue();
$sizes = array_column( Evaluator::results()['corso']['data']['samples'], 'tokens' );
check( 'il campione ha tre esempi e la stima conta tutti i contenuti', 3 === count( $sizes ) && 47 === Evaluator::results()['corso']['estimate']['documents'] );
$guess = Evaluator::results()['corso']['estimate']['tokens'];
$real  = array_column( api( '/v1/license' )[1]['knowledge']['by_type'], 'tokens', 'type' )['corso'];
check( "la stima regge anche con un contenuto molto lungo ($guess contro $real token)", abs( $guess - $real ) < $real * 0.15 );
foreach ( $many as $one ) {
	wp_delete_post( $one, true );
}
run_queue();
check( 'le eliminazioni in blocco arrivano tutte', 2 === $count() );

wp_update_post( array( 'ID' => $old, 'post_password' => 'x' ) );
run_queue();
check( 'un post protetto da password esce dalla knowledge', 404 === api( "/v1/documents/$old" )[0] );
wp_update_post( array( 'ID' => $old, 'post_password' => '' ) );
run_queue();
wp_delete_post( $old, true );
run_queue();
check( 'un post eliminato esce dalla knowledge', 404 === api( "/v1/documents/$old" )[0] );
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
update_option( Settings::LICENSE, 'CONCIERGE-DEMO-EXPIRED' );
check( 'con la licenza scaduta la chat non compare', '' === do_shortcode( '[concierge_chat]' ) );
wp_delete_post( $course, true );
SyncQueue::clear();

echo $failures ? "\n$failures prove fallite\n" : "\nTutte le prove superate\n";
exit( $failures ? 1 : 0 );
