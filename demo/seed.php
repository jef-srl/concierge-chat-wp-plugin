<?php
/**
 * Contenuti finti e impostazioni della demo. Uso: wp eval-file, a ogni avvio.
 *
 * @package ConciergeChat
 */

use ConciergeChat\Settings;
use ConciergeChat\SyncQueue;

defined( 'ABSPATH' ) || exit;

if ( get_option( 'concierge_demo_ready' ) ) {
	// Il mock riparte vuoto a ogni avvio: gli si rimandano configurazione e contenuti confermati.
	SyncQueue::push_config();
	if ( Settings::confirmed() ) {
		SyncQueue::push_all( '', true );
	}
	return;
}

$add = static function ( string $type, string $title, string $content, array $more = array() ): int {
	return wp_insert_post(
		$more + array(
			'post_type'    => $type,
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_content' => $content,
		),
		true
	);
};

$courses = array(
	array(
		'Stucco veneziano',
		'<p>Un corso pratico per imparare lo stucco veneziano su parete, dalla preparazione del fondo alla lucidatura a ferro. Si lavora su pannelli individuali che ogni partecipante porta a casa.</p><p>Il primo giorno è dedicato al fondo e alla prima mano. Il secondo giorno si stende la finitura e si prova la lucidatura con la cera.</p>',
		'Stucco',
		array( 'durata' => '2 giorni, 16 ore', 'prezzo' => 320, 'livello' => 'Base', 'inizio' => '20270213', 'docente' => 'Marta Ricci', 'materiali' => 'Spatole, stucco, cera e due pannelli', 'sede' => array( 'citta' => 'Ancona', 'indirizzo' => 'Via dei Mastri 12' ) ),
	),
	array(
		'Marmorino e finiture a calce',
		'<p>Come preparare e applicare il marmorino, con granulometrie diverse e pigmenti naturali. Il corso spiega quando la calce è adatta e come proteggerla negli ambienti umidi.</p><p>Per partecipare serve avere già usato la spatola: chi comincia da zero può seguire prima il corso di stucco veneziano.</p>',
		'Calce',
		array( 'durata' => '3 giorni, 24 ore', 'prezzo' => 480, 'livello' => 'Avanzato', 'inizio' => '20270312', 'docente' => 'Paolo Serra', 'materiali' => 'Calce, pigmenti, inerti e tre pannelli', 'sede' => array( 'citta' => 'Ancona', 'indirizzo' => 'Via dei Mastri 12' ) ),
	),
	array(
		'Pavimenti in resina',
		'<p>Dalla verifica del massetto alla mano finale: primer, rasatura, colore e protezione. Una giornata è dedicata agli errori più comuni, come bolle, distacchi e differenze di tono.</p>',
		'Resina',
		array( 'durata' => '2 giorni, 16 ore', 'prezzo' => 390, 'livello' => 'Avanzato', 'inizio' => '20270409', 'docente' => 'Paolo Serra', 'materiali' => 'Resine, primer e protezioni individuali', 'sede' => array( 'citta' => 'Pesaro', 'indirizzo' => 'Via del Porto 5' ) ),
	),
	// Volutamente povero: nel pannello la valutazione suggerisce di aggiungere testo.
	array( 'Open day', '<p>Visita ai laboratori.</p>', 'Stucco', array() ),
);
foreach ( $courses as list( $name, $content, $term, $fields ) ) {
	$course = $add( 'corso', $name, $content );
	wp_set_object_terms( $course, $term, 'tecnica' );
	foreach ( $fields as $field => $value ) {
		update_field( "field_demo_$field", $value, $course );
	}
}
// Una bozza: resta fuori dalla knowledge finché non viene pubblicata.
$add( 'corso', 'Decorazione murale', '<p>Programma in preparazione.</p>', array( 'post_status' => 'draft' ) );

$add( 'post', 'Come scegliere tra stucco e marmorino', '<p>Lo stucco veneziano è liscio e lucido, adatto a zone giorno e ingressi. Il marmorino è più materico e lascia traspirare la parete, quindi va bene anche in ambienti poco aerati. In entrambi i casi il fondo deve essere asciutto e regolare.</p>' );
$add( 'post', 'Quanto tempo serve per asciugare la calce', '<p>Una mano di calce asciuga in superficie in circa 24 ore, ma la carbonatazione completa richiede alcune settimane. Durante questo periodo è meglio evitare vapore e lavaggi.</p>' );
$add( 'page', 'Contatti', '<p>La segreteria risponde dal lunedì al venerdì, dalle 9 alle 17.</p><p>Email: segreteria@example.test. Sede principale: Via dei Mastri 12, Ancona.</p>' );

$widget  = static function ( string $type, array $settings ): array {
	return array(
		'id'         => substr( md5( $type . wp_json_encode( $settings ) ), 0, 7 ),
		'elType'     => 'widget',
		'widgetType' => $type,
		'settings'   => $settings,
		'elements'   => array(),
	);
};
$builder = static function ( string $title, array $widgets ) use ( $add ): int {
	$page = $add( 'page', $title, '' );
	$data = array(
		array(
			'id'       => substr( md5( $title ), 0, 7 ),
			'elType'   => 'container',
			'settings' => array(),
			'elements' => $widgets,
		),
	);
	update_post_meta( $page, '_elementor_edit_mode', 'builder' );
	update_post_meta( $page, '_elementor_template_type', 'wp-page' );
	update_post_meta( $page, '_elementor_version', ELEMENTOR_VERSION );
	update_post_meta( $page, '_elementor_data', wp_slash( wp_json_encode( $data ) ) );
	return $page;
};
$questions = array(
	'Serve esperienza?'                 => 'Per i corsi base no. Per quelli avanzati serve avere già usato la spatola.',
	'Posso disdire l\'iscrizione?'      => 'Sì, con rimborso completo fino a 14 giorni prima dell\'inizio del corso.',
	'Rilasciate un attestato?'          => 'Sì, l\'attestato di partecipazione è incluso nel prezzo di ogni corso.',
	'I materiali sono compresi?'        => 'Sì, materiali e attrezzi sono compresi. Consigliamo solo scarpe e abiti da lavoro.',
);
$tabs      = array();
foreach ( $questions as $question => $answer ) {
	$tabs[] = array(
		'_id'         => substr( md5( $question ), 0, 7 ),
		'tab_title'   => $question,
		'tab_content' => "<p>$answer</p>",
	);
}
$home = $builder(
	'Bottega del Colore',
	array(
		$widget( 'heading', array( 'title' => 'Impara a decorare con le mani' ) ),
		$widget( 'text-editor', array( 'editor' => '<p>Siamo una scuola di decorazione con laboratori ad Ancona e Pesaro. Insegniamo stucco, calce e resina in piccoli gruppi di massimo otto persone.</p><p><a href="/corsi/">Guarda i corsi</a></p>' ) ),
		$widget( 'heading', array( 'title' => 'Hai una domanda?' ) ),
		$widget( 'shortcode', array( 'shortcode' => '[concierge_chat]' ) ),
	)
);
$builder( 'Domande frequenti', array( $widget( 'toggle', array( 'tabs' => $tabs ) ) ) );
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $home );

// Tutto pronto tranne la conferma: è il passaggio da provare nel pannello.
update_option( Settings::LICENSE, getenv( 'DEMO_LICENSE' ) ?: 'CONCIERGE-DEMO-ACTIVE' );
update_option(
	Settings::PROMPTS,
	array(
		'site'    => 'Il sito di una scuola di decorazione che organizza corsi in aula.',
		'answers' => 'Rispondi in modo breve e cordiale. Se non trovi la risposta, indica i contatti della segreteria.',
	)
);
$enabled = array(
	'form'    => '1',
	'enabled' => '1',
);
update_option(
	Settings::KNOWLEDGE,
	Settings::sanitize_knowledge(
		array(
			'corso' => $enabled + array(
				'prompt'     => 'Corsi in aula, con durata, prezzo, livello, data e sede.',
				'taxonomies' => array( 'tecnica' ),
				'fields'     => array( 'durata', 'prezzo', 'livello', 'inizio', 'docente', 'materiali' ),
				'prefixes'   => array( 'sede_' ),
			),
			'post'  => $enabled + array( 'prompt' => 'Articoli con consigli su tecniche e materiali.' ),
			'page'  => $enabled + array( 'prompt' => 'Informazioni sulla scuola, contatti e domande frequenti.' ),
		)
	)
);
flush_rewrite_rules();
update_option( 'concierge_demo_ready', 1 );
