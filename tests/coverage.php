<?php
/**
 * Esegue i test di integrazione e misura le righe provate, con phpdbg:
 * phpdbg -qrr tests/coverage.php
 *
 * @package ConciergeChat
 */

// phpcs:disable

$ran = array();

/** phpdbg annota ogni istruzione: si raccoglie a ogni prova, altrimenti la memoria non basta. */
function collect_coverage(): void {
	global $ran;
	foreach ( phpdbg_end_oplog() ?: array() as $file => $lines ) {
		if ( str_starts_with( $file, dirname( __DIR__ ) . '/src/' ) ) {
			$ran[ $file ] = ( $ran[ $file ] ?? array() ) + $lines;
		}
	}
	phpdbg_start_oplog();
}

/** Percentuale di righe provate. La chiama integration.php prima di uscire. */
function report_coverage(): void {
	global $ran;
	collect_coverage();
	$src   = dirname( __DIR__ ) . '/src/';
	$files = array_merge( glob( $src . '*.php' ), glob( $src . '*/*.php' ) );
	// I file mai caricati contano come non provati.
	foreach ( $files as $file ) {
		class_exists( 'ConciergeChat\\' . strtr( substr( $file, strlen( $src ), -4 ), '/', '\\' ) );
	}
	$lines = phpdbg_get_executable( array( 'files' => $files ) );
	$total = 0;
	$done  = 0;
	foreach ( $files as $file ) {
		$all     = array_keys( $lines[ $file ] ?? array() );
		$covered = count( array_intersect( $all, array_keys( $ran[ $file ] ?? array() ) ) );
		$total  += count( $all );
		$done   += $covered;
		printf( "%6.2f%%  %s\n", $all ? 100 * $covered / count( $all ) : 100, substr( $file, strlen( $src ) ) );
	}
	printf( "Coverage: %.2f\n", 100 * $done / $total );
}

phpdbg_start_oplog();
require __DIR__ . '/integration.php';
