<?php
/**
 * Exact native CSS identity, validation, revisions and reset (#225).
 *
 * @package WP_AI_Bridge
 */

use WP_AI_Bridge\Support\Settings;
use WP_AI_Bridge\Support\Admission_Lock;

require_once __DIR__ . '/issue134-review-helper.php';

$before = get_option( Settings::OPTION_NAME, array() );
$grants = $before;
$grants[ Settings::GROUP_SITE_READ ]   = 1;
$grants[ Settings::GROUP_SITE_CONFIG ] = 1;
$theme   = 'wpai225-' . wp_generate_uuid4();
$child   = $theme . '-child';
$root    = get_theme_root();
$css     = '.wpai225 { color: #abc; }';
$source  = '$color: #abc;';
$ids     = array();
$original_theme = get_stylesheet();

// Two independent PHP workers warm the same native state and actually wait on
// the shared design lock. Only the winner may persist its requested CSS.
function wpai225_css_race( $theme, $hash, $actor, $colors ) {
	global $wpdb;
	$dir = sys_get_temp_dir() . '/wpai225-css-' . wp_generate_uuid4();
	wpai134_review_require( mkdir( $dir, 0700 ), 'Race fixture directory failed.' );
	$worker = <<<'PHP'
require $argv[1];
wp_set_current_user( (int) $argv[2] );
$seen = wp_get_ability( 'wp-ai-bridge/additional-css-read' )->execute( array( 'stylesheet' => $argv[3] ) );
if ( is_wp_error( $seen ) || $argv[4] !== $seen['state_hash'] ) { exit( 2 ); }
file_put_contents( $argv[5], (string) $GLOBALS['wpdb']->get_var( 'SELECT CONNECTION_ID()' ) );
$css = '.race { color: ' . $argv[6] . '; }';
$result = wp_get_ability( 'wp-ai-bridge/additional-css-update' )->execute( array( 'stylesheet' => $argv[3], 'action' => 'replace', 'css' => $css, 'expected_state_hash' => $argv[4] ) );
echo wp_json_encode( is_wp_error( $result ) ? array( 'error' => $result->get_error_code() ) : array( 'post_id' => $result['post_id'], 'css' => $css, 'confirmed' => $result['stored_matches_requested'] ) );
PHP;
	$children = array();
	$lock = Admission_Lock::acquire( 'design' );
	try {
		wpai134_review_require( $lock && $lock->is_owned(), 'Parent design lock failed.' );
		foreach ( $colors as $color ) {
			$ready = $dir . '/' . $color;
			$process = proc_open( array( PHP_BINARY, '-r', $worker, ABSPATH . 'wp-load.php', (string) $actor, $theme, $hash, $ready, $color ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
			wpai134_review_require( is_resource( $process ), 'Could not start independent CSS worker.' );
			fclose( $pipes[0] );
			$children[] = array( $process, $pipes[1], $pipes[2], $ready );
		}
		$deadline = microtime( true ) + 7;
		$waiters = 0;
		do {
			$connections = array();
			foreach ( $children as $child ) { if ( is_file( $child[3] ) ) { $connections[] = (int) file_get_contents( $child[3] ); } }
			if ( 2 === count( $connections ) && min( $connections ) > 0 ) {
				$waiters = 0;
				foreach ( $wpdb->get_results( 'SHOW FULL PROCESSLIST' ) as $row ) {
					if ( in_array( (int) $row->Id, $connections, true ) && false !== stripos( (string) $row->Info, 'GET_LOCK(' ) ) { ++$waiters; }
				}
			}
			if ( 2 === $waiters ) { break; }
			usleep( 20000 );
		} while ( microtime( true ) < $deadline );
		wpai134_review_require( 2 === $waiters, 'Both independent CSS writers were not observed waiting on design admission.' );
		$lock->release();
		$lock = null;
		$results = array();
		foreach ( $children as &$child ) {
			$out = stream_get_contents( $child[1] );
			$err = stream_get_contents( $child[2] );
			fclose( $child[1] ); fclose( $child[2] );
			$exit = proc_close( $child[0] ); $child[0] = null;
			wpai134_review_require( 0 === $exit && is_array( json_decode( $out, true ) ), 'CSS worker failed: ' . $err );
			$results[] = json_decode( $out, true );
		}
		unset( $child );
		$wins = array_values( array_filter( $results, static function ( $r ) { return ! empty( $r['confirmed'] ); } ) );
		$losses = array_values( array_filter( $results, static function ( $r ) { return 'additional_css_stale' === ( $r['error'] ?? '' ); } ) );
		wpai134_review_require( 1 === count( $wins ) && 1 === count( $losses ), 'Competing CSS results: ' . wp_json_encode( $results ) );
		wp_cache_flush_runtime();
		$posts = get_posts( array( 'post_type' => 'custom_css', 'post_status' => get_post_stati(), 'name' => sanitize_title( $theme ), 'numberposts' => -1, 'cache_results' => false ) );
		wpai134_review_require( 1 === count( $posts ) && (int) $posts[0]->ID === $wins[0]['post_id'] && $wins[0]['css'] === $posts[0]->post_content, 'Competing CSS writers persisted duplicate or losing content.' );
		return $wins[0]['post_id'];
	} finally {
		if ( $lock ) { $lock->release(); }
		foreach ( $children as $child ) {
			if ( is_resource( $child[0] ) ) { proc_terminate( $child[0] ); fclose( $child[1] ); fclose( $child[2] ); proc_close( $child[0] ); }
			if ( is_file( $child[3] ) ) { unlink( $child[3] ); }
		}
		rmdir( $dir );
	}
}
try {
	update_option( Settings::OPTION_NAME, $grants, false );
	wpai134_review_require( mkdir( $root . '/' . $theme ) && mkdir( $root . '/' . $child ), 'Disposable theme directories unavailable.' );
	file_put_contents( $root . '/' . $theme . '/style.css', "/*\nTheme Name: Issue225 Classic\nVersion: 1.0\n*/\n" );
	file_put_contents( $root . '/' . $theme . '/index.php', '<?php // fixture' );
	file_put_contents( $root . '/' . $child . '/style.css', "/*\nTheme Name: Issue225 Child\nTemplate: $theme\nVersion: 1.0\n*/\n" );
	wp_clean_themes_cache( false );

	$read   = wp_get_ability( 'wp-ai-bridge/additional-css-read' );
	$update = wp_get_ability( 'wp-ai-bridge/additional-css-update' );
	$active = $read->execute( array() );
	wpai134_review_require( ! is_wp_error( $active ) && get_stylesheet() === $active['stylesheet'] && wp_is_block_theme() === $active['block_theme'], 'Active theme discovery did not match Core.' );

	$parent_before = $read->execute( array( 'stylesheet' => $theme ) );
	$child_before  = $read->execute( array( 'stylesheet' => $child ) );
	wpai134_review_require( ! is_wp_error( $parent_before ) && ! is_wp_error( $child_before ) && $theme === $child_before['parent_stylesheet'] && ! $parent_before['block_theme'], 'Native classic/child identity not found.' );
	$parent_result = $update->execute( array( 'stylesheet' => $theme, 'action' => 'replace', 'css' => $css, 'expected_state_hash' => $parent_before['state_hash'] ) );
	wpai134_review_require( ! is_wp_error( $parent_result ) && $parent_result['stored_matches_requested'] && wp_get_custom_css( $theme ) === $css, 'Native parent CSS persistence failed.' );
	$ids[] = $parent_result['post_id'];
	$child_result = $update->execute( array( 'stylesheet' => $child, 'action' => 'replace', 'css' => '.child { color: red; }', 'preprocessed' => $source, 'expected_state_hash' => $child_before['state_hash'] ) );
	wpai134_review_require( ! is_wp_error( $child_result ) && $child_result['preprocessed_matches_requested'] && $child_result['post_id'] !== $parent_result['post_id'], 'Native child CSS/preprocessed source failed.' );
	$ids[] = $child_result['post_id'];
	$read_source = $read->execute( array( 'stylesheet' => $child, 'field' => 'preprocessed' ) );
	wpai134_review_require( ! is_wp_error( $read_source ) && $source === $read_source['content'], 'Preprocessed source readback failed.' );

	$stale = $update->execute( array( 'stylesheet' => $child, 'action' => 'reset', 'expected_state_hash' => $child_before['state_hash'] ) );
	wpai134_review_require( is_wp_error( $stale ) && 'additional_css_stale' === $stale->get_error_code(), 'Stale CSS reset was accepted.' );
	$invalid = $update->execute( array( 'stylesheet' => $child, 'action' => 'replace', 'css' => '</style><script>1</script>', 'expected_state_hash' => $child_result['state_hash'] ) );
	wpai134_review_require( is_wp_error( $invalid ) && 'illegal_markup' === $invalid->get_error_code(), 'Core-equivalent markup validation failed.' );
	$omitted = $update->execute( array( 'stylesheet' => $child, 'action' => 'replace', 'css' => $css, 'expected_state_hash' => $child_result['state_hash'] ) );
	wpai134_review_require( is_wp_error( $omitted ) && 'additional_css_preprocessed_required' === $omitted->get_error_code(), 'Existing preprocessed source could be erased implicitly.' );
	$reset = $update->execute( array( 'stylesheet' => $child, 'action' => 'reset', 'expected_state_hash' => $child_result['state_hash'] ) );
	wpai134_review_require( ! is_wp_error( $reset ) && $reset['post_id'] === $child_result['post_id'] && '' === wp_get_custom_css( $child ) && $css === wp_get_custom_css( $theme ), 'Reset did not preserve native identity or affected parent CSS.' );
	wpai134_review_require( count( wp_get_post_revisions( $child_result['post_id'] ) ) > 0, 'Native CSS revision hooks did not retain a revision.' );

	// A legitimate native preprocessing filter can change the stored effect.
	// Return its exact readback, but do not record an exact match as successful.
	$filter = static function ( $data ) {
		$data['css'] .= ' /* native filter */';
		$data['preprocessed'] = 'native preprocessed source';
		return $data;
	};
	add_filter( 'update_custom_css_data', $filter );
	try {
		$filtered = $update->execute( array( 'stylesheet' => $child, 'action' => 'replace', 'css' => $css, 'expected_state_hash' => $reset['state_hash'] ) );
		wpai134_review_require( ! is_wp_error( $filtered ) && 'native_readback_differs' === $filtered['outcome'] && false === $filtered['stored_matches_requested'] && false === $filtered['preprocessed_matches_requested'], 'Native CSS filter effect was falsely confirmed.' );
		$actual = $read->execute( array( 'stylesheet' => $child ) );
		wpai134_review_require( ! is_wp_error( $actual ) && $filtered['state_hash'] === $actual['state_hash'] && $css . ' /* native filter */' === $actual['content'], 'Native filtered CSS readback was lost.' );
		$log = ( new \WP_AI_Bridge\Support\Mutation_Log() )->recent( 1 )[0];
		wpai134_review_require( 'wp-ai-bridge/additional-css-update' === $log['ability'] && false === $log['success'] && 'site_design_readback_differs' === $log['error_code'], 'Native CSS filter mismatch was logged as success.' );
	} finally {
		remove_filter( 'update_custom_css_data', $filter );
	}

	// Switch the active parent only in this disposable fixture. Delete its
	// fixture record first to exercise Core's cached absent-record sentinel,
	// then race a second pair of writers on the resulting existing record.
	switch_theme( $theme );
	wp_delete_post( $parent_result['post_id'], true );
	remove_theme_mod( 'custom_css_post_id' );
	wp_cache_flush_runtime();
	$absent = $read->execute( array( 'stylesheet' => $theme ) );
	wpai134_review_require( ! is_wp_error( $absent ) && 0 === $absent['post_id'], 'Initial race fixture is not absent.' );
	$ids[] = wpai225_css_race( $theme, $absent['state_hash'], get_current_user_id(), array( 'red', 'blue' ) );
	$current = $read->execute( array( 'stylesheet' => $theme ) );
	wpai134_review_require( ! is_wp_error( $current ), 'Existing race state read failed.' );
	$ids[] = wpai225_css_race( $theme, $current['state_hash'], get_current_user_id(), array( 'green', 'purple' ) );
	$latest = $read->execute( array( 'stylesheet' => $theme ) );
	$unchanged = wp_get_custom_css( $theme );
	$grants[ Settings::GROUP_SITE_CONFIG ] = 0;
	update_option( Settings::OPTION_NAME, $grants, false );
	wpai134_review_require( is_wp_error( $update->execute( array( 'stylesheet' => $theme, 'action' => 'reset', 'expected_state_hash' => $latest['state_hash'] ) ) ) && $unchanged === wp_get_custom_css( $theme ), 'Revoked CSS write grant was ignored.' );
	echo "PASS: active theme detection, classic/child exact native CSS, preprocessed source, markup validation, stale state, revisions, reset isolation, truthful native filter readback and activity, real concurrent initial/existing CSS writes, current permission.\n";
} finally {
	if ( get_stylesheet() === $theme ) { switch_theme( $original_theme ); }
	foreach ( $ids as $id ) { wp_delete_post( $id, true ); }
	foreach ( array( $root . '/' . $child . '/style.css', $root . '/' . $theme . '/style.css', $root . '/' . $theme . '/index.php' ) as $file ) {
		if ( is_file( $file ) ) { unlink( $file ); }
	}
	foreach ( array( $child, $theme ) as $slug ) {
		if ( is_dir( $root . '/' . $slug ) ) { rmdir( $root . '/' . $slug ); }
	}
	wp_clean_themes_cache( false );
	update_option( Settings::OPTION_NAME, $before, false );
}
