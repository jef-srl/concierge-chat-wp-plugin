<?php
/**
 * Disinstallazione: toglie opzioni, dati sui post ed eventi in coda.
 *
 * @package AidaptChat
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'knowledge', 'license', 'prompts', 'confirmed', 'evaluations', 'account', 'sync_progress' ) as $aidapt_chat_name ) {
	delete_option( 'aidapt_chat_' . $aidapt_chat_name );
}
foreach ( array( 'hash', 'synced_at', 'error' ) as $aidapt_chat_name ) {
	delete_post_meta_by_key( '_aidapt_chat_' . $aidapt_chat_name );
}
foreach ( array( 'sync_post', 'sync_all', 'push_config', 'evaluate' ) as $aidapt_chat_name ) {
	wp_unschedule_hook( 'aidapt_chat_' . $aidapt_chat_name );
}
