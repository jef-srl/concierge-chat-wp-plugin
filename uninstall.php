<?php
/**
 * Disinstallazione: toglie opzioni, dati sui post ed eventi in coda.
 *
 * @package ConciergeChat
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'knowledge', 'license', 'prompts', 'appearance', 'confirmed', 'evaluations', 'account', 'sync_progress' ) as $concierge_chat_name ) {
	delete_option( 'concierge_chat_' . $concierge_chat_name );
}
delete_site_option( 'concierge_chat_auto_update' );
foreach ( array( 'hash', 'synced_at', 'error' ) as $concierge_chat_name ) {
	delete_post_meta_by_key( '_concierge_chat_' . $concierge_chat_name );
}
foreach ( array( 'sync_post', 'sync_all', 'push_config', 'evaluate' ) as $concierge_chat_name ) {
	wp_unschedule_hook( 'concierge_chat_' . $concierge_chat_name );
}
