<?php
/**
 * Readable content without qTrad: the runs in steps, what the Tools page, the Plugins
 * screen, WP-Cron and WP-CLI start, and what is refused meanwhile. The page itself is in
 * readable-page.php.
 *
 * Nothing that converts can be started unless the filter qtrad_readable_available says so.
 * Bringing the languages back, answering and deleting the copies work whenever copies exist.
 *
 * The state of a run is the option qtrad_readable_run (phase, cursor, heading, open
 * questions), its figures the option qtrad_readable_report. Phases: save, write, verify
 * (converting), ready (converted, qTrad still on), undo, restore, rebuild (coming back)
 * and review (questions are open).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function qtrad_register_readable_admin_hooks() {
	add_action( 'qtrad_readable_restore_cron', 'qtrad_readable_cron' );
	add_action( 'init', 'qtrad_readable_refusal_hooks', 99 );
	if ( ! is_admin() ) {
		return;
	}
	add_action( 'admin_menu', 'qtrad_readable_menu' );
	add_action( 'admin_notices', 'qtrad_readable_notice' );
	add_action( 'network_admin_notices', 'qtrad_readable_network_notice' );
	add_action( 'admin_enqueue_scripts', 'qtrad_readable_enqueue' );
	add_action( 'wp_ajax_qtrad_readable', 'qtrad_readable_ajax' );
}

/** Whether a site can be made readable. Closed until the way back has passed all its tests. */
function qtrad_readable_available() {
	return (bool) apply_filters( 'qtrad_readable_available', false );
}

/** The kinds of objects a run goes through, one after the other. */
function qtrad_readable_object_kinds() {
	$kinds = array_values( array_filter( (array) apply_filters( 'qtrad_readable_object_kinds', array( 'post' ) ), 'is_string' ) );
	return $kinds ? $kinds : array( 'post' );
}

/** @return array phase, cursor, label, open. */
function qtrad_readable_run_state() {
	$state = get_option( 'qtrad_readable_run' );
	$state = is_array( $state ) ? $state : array();
	return array(
		'phase'  => isset( $state['phase'] ) && is_string( $state['phase'] ) ? $state['phase'] : '',
		'cursor' => isset( $state['cursor'] ) && is_array( $state['cursor'] ) ? $state['cursor'] : null,
		'label'  => isset( $state['label'] ) && is_string( $state['label'] ) ? $state['label'] : '',
		'open'   => isset( $state['open'] ) ? max( 0, (int) $state['open'] ) : 0,
	);
}

function qtrad_readable_set_state( $changes ) {
	$state = $changes + qtrad_readable_run_state();
	if ( '' === $state['phase'] && ! $state['open'] ) {
		delete_option( 'qtrad_readable_run' );
	} else {
		update_option( 'qtrad_readable_run', $state, true );
	}
	return $state;
}

function qtrad_readable_report() {
	$report = get_option( 'qtrad_readable_report' );
	return is_array( $report ) ? $report : array();
}

function qtrad_readable_set_report( $report ) {
	update_option( 'qtrad_readable_report', $report, false );
}

/** Whether a conversion is under way or done while qTrad is still on. */
function qtrad_readable_is_converting( $phase = null ) {
	$phase = null === $phase ? qtrad_readable_run_state()['phase'] : $phase;
	return in_array( $phase, array( 'save', 'write', 'verify', 'ready', 'undo' ), true );
}

/** Whether the languages are on their way back. The indexes wait for that. */
function qtrad_readable_is_restoring() {
	return in_array( qtrad_readable_run_state()['phase'], array( 'restore', 'rebuild' ), true );
}

function qtrad_originals_table_exists() {
	global $wpdb;
	$table = $wpdb->prefix . 'qtrad_originals';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks for the plugin's own table.
	return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
}

/** Whether there are copies, or posts with accordions but without copies. */
function qtrad_readable_has_work() {
	if ( ! qtrad_originals_table_exists() ) {
		return false;
	}
	$ids = qtrad_originals_posts( false, 0, 1 );
	if ( $ids || qtrad_readable_values_any( false ) ) {
		return true;
	}
	return (bool) qtrad_readable_unrecorded( 0, 1 );
}

/**
 * One batch of a run.
 *
 * @param string     $action preview, save, write, verify, undo, restore or rebuild.
 * @param array|null $cursor As returned before: kind and after. Null to start.
 * @return array|false cursor: where to go on, null at the end; report: next, changed (objects),
 *                     skipped: list of array( ID, field, reason ), review: IDs with open questions,
 *                     left: IDs that still have markers (verify), and for a preview posts, fields,
 *                     accordions and disabled. False when the database is not working.
 */
function qtrad_readable_step( $action, $cursor = null ) {
	$kinds = qtrad_readable_object_kinds();
	if ( ! is_array( $cursor ) || ! isset( $cursor['kind'], $cursor['after'] ) || ! in_array( $cursor['kind'], $kinds, true ) ) {
		$cursor = array( 'kind' => $kinds[0], 'after' => 0 );
	}
	$after = max( 0, (int) $cursor['after'] );
	$label = qtrad_readable_run_state()['label'];
	/**
	 * A batch of another kind of object than posts.
	 *
	 * @param array|false|null $report Null: not handled.
	 */
	$report = apply_filters( 'qtrad_readable_step_' . $cursor['kind'], null, $action, $after, $label );
	if ( null === $report && 'post' === $cursor['kind'] ) {
		$report = qtrad_readable_step_posts( $action, $after, $label );
	}
	if ( ! is_array( $report ) ) {
		return false;
	}
	$report += array( 'next' => 0, 'changed' => 0, 'skipped' => array(), 'review' => array(), 'left' => array() );
	$next    = null;
	if ( $report['next'] ) {
		$next = array( 'kind' => $cursor['kind'], 'after' => (int) $report['next'] );
	} else {
		$at = array_search( $cursor['kind'], $kinds, true );
		if ( isset( $kinds[ $at + 1 ] ) ) {
			$next = array( 'kind' => $kinds[ $at + 1 ], 'after' => 0 );
		}
	}
	return array( 'cursor' => $next, 'report' => $report );
}

function qtrad_readable_step_posts( $action, $after, $label ) {
	if ( in_array( $action, array( 'save', 'write', 'undo', 'restore', 'rebuild' ), true ) && ! qtrad_originals_create_table() ) {
		return false;
	}
	switch ( $action ) {
		case 'preview':
			$report = qtrad_readable_preview( $after );
			return $report ? array( 'changed' => $report['posts'] ) + $report : false;
		case 'save':
			$report = qtrad_readable_save( $after, 50, $label );
			return $report ? array( 'changed' => $report['saved'] ) + $report : false;
		case 'write':
			$report = qtrad_readable_write( $after, 50, $label );
			break;
		case 'undo':
			$report = qtrad_readable_undo( $after );
			break;
		case 'restore':
			$report = qtrad_readable_restore( $after );
			break;
		case 'rebuild':
			$report = qtrad_readable_rebuild_posts( $after );
			break;
		case 'verify':
			$rows = qtrad_readable_candidates( $after, 50 );
			if ( false === $rows ) {
				return false;
			}
			$ids = array_map( 'intval', array_column( $rows, 'ID' ) );
			return array( 'next' => 50 === count( $ids ) ? end( $ids ) : 0, 'left' => $ids );
		default:
			return false;
	}
	return $report ? array( 'changed' => $report['written'] ) + $report : false;
}

/**
 * Go on with a run for some seconds.
 *
 * @param string $what    preview, convert, undo or restore.
 * @param int    $seconds Time to work.
 * @return array phase; finished: nothing is left to do for this; error: '', 'busy' (another request is at it),
 *               'database' or 'phase' (not possible now).
 */
function qtrad_readable_advance( $what, $seconds = 8 ) {
	$lock = qtrad_readable_lock( $seconds + 60 );
	if ( '' === $lock ) {
		return array( 'phase' => qtrad_readable_run_state()['phase'], 'finished' => false, 'error' => 'busy' );
	}
	// Where the run is now, not where it was when this request began: it may have waited for the lock.
	qtrad_readable_refresh();
	$until = microtime( true ) + $seconds;
	// Never past half of the time this request may take: a batch stops there too, and the next one belongs to a new request.
	$allowed = (int) ini_get( 'max_execution_time' );
	if ( $allowed > 0 && isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
		$until = min( $until, max( microtime( true ), (float) $_SERVER['REQUEST_TIME_FLOAT'] + $allowed / 2 ) );
	}
	do {
		$result = qtrad_readable_advance_once( $what, $lock );
	} while ( '' === $result['error'] && ! $result['finished'] && microtime( true ) < $until && qtrad_readable_holds( $lock ) );
	qtrad_readable_unlock( $lock );
	return $result;
}

/** Forget what this request knows of the run, so that the next look reads the database. */
function qtrad_readable_refresh() {
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	wp_cache_delete( 'qtrad_readable_run', 'options' );
	wp_cache_delete( 'qtrad_readable_report', 'options' );
}

/** Whether the lock is still this request's. A batch that took too long can have lost it. */
function qtrad_readable_holds( $lock ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As in qtrad_readable_lock().
	return $lock === (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'qtrad_readable_lock'" );
}

/**
 * Do something that changes where the run is, while no batch is under way.
 *
 * @param callable $callback What to do.
 * @param int      $wait     Seconds to wait for a batch to end.
 * @return mixed What the callback returns, or 'busy'.
 */
function qtrad_readable_locked( $callback, $wait = 12 ) {
	$until = microtime( true ) + $wait;
	do {
		$lock = qtrad_readable_lock( 30 );
		if ( '' !== $lock ) {
			break;
		}
		usleep( 250000 );
	} while ( microtime( true ) < $until );
	if ( '' === $lock ) {
		return 'busy';
	}
	qtrad_readable_refresh();
	$result = call_user_func( $callback );
	qtrad_readable_unlock( $lock );
	return $result;
}

/** Start the way back unless it is under way. '' when it is, 'phase' when another step is. */
function qtrad_readable_begin_restore_now() {
	$phase = qtrad_readable_run_state()['phase'];
	if ( in_array( $phase, array( 'save', 'write', 'verify', 'undo' ), true ) ) {
		return 'phase';
	}
	if ( ! in_array( $phase, array( 'restore', 'rebuild' ), true ) ) {
		qtrad_readable_begin_restore();
	}
	return '';
}

/**
 * Take the lock of the run: one row, written in one statement, so that two requests at the same moment cannot both have it.
 *
 * @param int $seconds After that long another request may take it over.
 * @return string The lock, empty when another request holds it.
 */
function qtrad_readable_lock( $seconds ) {
	global $wpdb;
	$value = bin2hex( random_bytes( 8 ) ) . ':' . ( time() + $seconds );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Past the cache of the options, which two requests do not share.
	if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('qtrad_readable_lock', %s, 'no')", $value ) ) ) {
		return $value;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above.
	$old = (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'qtrad_readable_lock'" );
	if ( '' !== $old && (int) substr( (string) strrchr( $old, ':' ), 1 ) < time() ) {
		// Left by a request that was stopped.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above.
		if ( $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'qtrad_readable_lock' AND option_value = %s", $value, $old ) ) ) {
			return $value;
		}
	}
	return '';
}

/** Give the lock back, if it is still this request's. */
function qtrad_readable_unlock( $lock ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As in qtrad_readable_lock().
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = 'qtrad_readable_lock' AND option_value = %s", $lock ) );
}

function qtrad_readable_advance_once( $what, $lock = '' ) {
	$state  = qtrad_readable_run_state();
	$report = qtrad_readable_report();
	$phases = array( 'convert' => array( 'save', 'write', 'verify' ), 'undo' => array( 'undo' ), 'restore' => array( 'restore', 'rebuild' ) );
	if ( 'preview' === $what ) {
		$preview = isset( $report['preview'] ) && empty( $report['preview']['done'] ) ? $report['preview'] : array( 'cursor' => null, 'done' => false, 'posts' => 0, 'fields' => 0, 'accordions' => array(), 'disabled' => array(), 'skipped' => array(), 'skipped_count' => 0, 'example' => 0 );
		$step    = qtrad_readable_step( 'preview', $preview['cursor'] );
		if ( ! $step ) {
			return array( 'phase' => $state['phase'], 'finished' => false, 'error' => 'database' );
		}
		if ( '' !== $lock && ! qtrad_readable_holds( $lock ) ) {
			return array( 'phase' => qtrad_readable_run_state()['phase'], 'finished' => false, 'error' => 'busy' );
		}
		$preview['posts']  += isset( $step['report']['posts'] ) ? $step['report']['posts'] : $step['report']['changed'];
		$preview['fields'] += isset( $step['report']['fields'] ) ? $step['report']['fields'] : 0;
		foreach ( array( 'accordions', 'disabled' ) as $list ) {
			foreach ( isset( $step['report'][ $list ] ) ? $step['report'][ $list ] : array() as $lang => $count ) {
				$preview[ $list ][ $lang ] = $count + ( isset( $preview[ $list ][ $lang ] ) ? $preview[ $list ][ $lang ] : 0 );
			}
		}
		if ( ! $preview['example'] && ! empty( $step['report']['accordions'] ) && ( ! $preview['cursor'] || 'post' === $preview['cursor']['kind'] ) ) {
			$preview['example'] = qtrad_readable_example( $preview['cursor'] ? (int) $preview['cursor']['after'] : 0 );
		}
		$preview['skipped_count'] += count( $step['report']['skipped'] );
		$kind                      = $preview['cursor'] ? $preview['cursor']['kind'] : qtrad_readable_object_kinds()[0];
		foreach ( $step['report']['skipped'] as $skipped ) {
			if ( count( $preview['skipped'] ) < 200 ) {
				$preview['skipped'][] = array( (int) $skipped[0], (string) $skipped[1], (string) $skipped[2], $kind );
			}
		}
		$preview['cursor']         = $step['cursor'];
		$preview['done']           = null === $step['cursor'];
		if ( $preview['done'] ) {
			// Counted once, at the end: the page does not go through the tables of other plugins on every load.
			$unchanged            = qtrad_readable_unchanged();
			$preview['unchanged'] = false === $unchanged ? array() : $unchanged;
		}
		$report['preview']         = $preview;
		qtrad_readable_set_report( $report );
		return array( 'phase' => $state['phase'], 'finished' => $preview['done'], 'error' => '' );
	}
	if ( ! isset( $phases[ $what ] ) || ! in_array( $state['phase'], $phases[ $what ], true ) ) {
		return array( 'phase' => $state['phase'], 'finished' => true, 'error' => 'phase' );
	}
 	$step = qtrad_readable_step( $state['phase'], $state['cursor'] );
	if ( ! $step ) {
		return array( 'phase' => $state['phase'], 'finished' => false, 'error' => 'database' );
	}
	if ( '' !== $lock && ! qtrad_readable_holds( $lock ) ) {
		// This batch took longer than its lock, and another request has gone on since. What it did to the posts stays; where the run is now is not its to say.
		qtrad_readable_refresh();
		return array( 'phase' => qtrad_readable_run_state()['phase'], 'finished' => false, 'error' => 'busy' );
	}
	$figures                     = isset( $report[ $what ] ) ? $report[ $what ] : array();
	$figures[ $state['phase'] ]  = $step['report']['changed'] + ( isset( $figures[ $state['phase'] ] ) ? $figures[ $state['phase'] ] : 0 );
	$figures['skipped_count']    = count( $step['report']['skipped'] ) + ( isset( $figures['skipped_count'] ) ? $figures['skipped_count'] : 0 );
	$figures['skipped']          = isset( $figures['skipped'] ) ? $figures['skipped'] : array();
	foreach ( $step['report']['skipped'] as $skipped ) {
		if ( count( $figures['skipped'] ) < 300 ) {
			$figures['skipped'][] = array( (int) $skipped[0], (string) $skipped[1], (string) $skipped[2], isset( $state['cursor']['kind'] ) ? $state['cursor']['kind'] : qtrad_readable_object_kinds()[0] );
		}
	}
	if ( 'verify' === $state['phase'] ) {
		$figures['left_count'] = count( $step['report']['left'] ) + ( isset( $figures['left_count'] ) ? $figures['left_count'] : 0 );
		$kind                  = isset( $state['cursor']['kind'] ) ? $state['cursor']['kind'] : qtrad_readable_object_kinds()[0];
		$figures['left']       = array_slice( array_merge( isset( $figures['left'] ) ? $figures['left'] : array(), array_map( function ( $id ) use ( $kind ) { return 'post' === $kind ? (int) $id : array( (int) $id, $kind ); }, $step['report']['left'] ) ), 0, 100 );
	}
	$report[ $what ] = $figures;
	qtrad_readable_set_report( $report );
	if ( null !== $step['cursor'] ) {
		qtrad_readable_set_state( array( 'cursor' => $step['cursor'] ) );
		return array( 'phase' => $state['phase'], 'finished' => false, 'error' => '' );
	}
	$order = $phases[ $what ];
	$at    = array_search( $state['phase'], $order, true );
	if ( isset( $order[ $at + 1 ] ) ) {
		qtrad_readable_set_state( array( 'phase' => $order[ $at + 1 ], 'cursor' => null ) );
		return array( 'phase' => $order[ $at + 1 ], 'finished' => false, 'error' => '' );
	}
	if ( 'convert' === $what ) {
		$phase = qtrad_readable_set_state( array( 'phase' => 'ready', 'cursor' => null ) )['phase'];
	} elseif ( 'undo' === $what && qtrad_readable_has_work() ) {
		// Edited since: these come back with their edits.
		$phase = qtrad_readable_begin_restore();
	} else {
		$phase = qtrad_readable_finish();
	}
	return array( 'phase' => $phase, 'finished' => true, 'error' => '' );
}

/** The first post from here on that would get an accordion. */
function qtrad_readable_example( $after ) {
	$rows = qtrad_readable_candidates( $after, 50 );
	foreach ( $rows ? $rows : array() as $row ) {
		if ( qtrad_readable_fits_converted( $row ) && ! qtrad_readable_too_long( $row ) && qtrad_readable_post( $row )['accordions'] ) {
			return (int) $row['ID'];
		}
	}
	return 0;
}

/**
 * Start making the site readable.
 *
 * @return string '' when started, 'gate', 'phase' or 'database'.
 */
function qtrad_readable_begin( $label = '' ) {
	if ( ! qtrad_readable_available() ) {
		return 'gate';
	}
	$state = qtrad_readable_run_state();
	if ( '' !== $state['phase'] || $state['open'] ) {
		return 'phase';
	}
	if ( ! qtrad_originals_create_table() ) {
		return 'database';
	}
	if ( qtrad_originals_posts( array( 'writing', 'written', 'restoring', 'review', 'answering' ), 0, 1 ) || qtrad_readable_values_any( array( 'writing', 'written', 'restoring', 'review', 'answering' ) ) ) {
		// Copies of an earlier run wait to be brought back.
		return 'phase';
	}
	$report = qtrad_readable_report();
	unset( $report['convert'], $report['undo'], $report['restore'] );
	qtrad_readable_set_report( $report );
	qtrad_readable_set_state( array( 'phase' => 'save', 'cursor' => null, 'label' => trim( wp_strip_all_tags( (string) $label ) ) ) );
	return '';
}

/** @return string '' when started, 'gate' or 'phase'. */
function qtrad_readable_begin_undo() {
	if ( ! qtrad_readable_available() ) {
		return 'gate';
	}
	if ( ! in_array( qtrad_readable_run_state()['phase'], array( 'save', 'write', 'verify', 'ready' ), true ) ) {
		return 'phase';
	}
	$report = qtrad_readable_report();
	unset( $report['undo'], $report['restore'] );
	qtrad_readable_set_report( $report );
	qtrad_readable_set_state( array( 'phase' => 'undo', 'cursor' => null ) );
	return '';
}

/** Start bringing the languages back, or look at everything again. */
function qtrad_readable_begin_restore() {
	$report = qtrad_readable_report();
	// Another look after the way back has ended counts on: what came back before is still back.
	$before = 'review' === qtrad_readable_run_state()['phase'] && isset( $report['restore'] ) ? array_intersect_key( $report['restore'], array( 'restore' => 0, 'rebuild' => 0 ) ) : array();
	unset( $report['restore'], $report['preview'] );
	if ( $before ) {
		$report['restore'] = $before;
	}
	qtrad_readable_set_report( $report );
	qtrad_readable_set_state( array( 'phase' => 'restore', 'cursor' => null ) );
	if ( ! wp_next_scheduled( 'qtrad_readable_restore_cron' ) ) {
		wp_schedule_single_event( time(), 'qtrad_readable_restore_cron' );
	}
	return 'restore';
}

/** After the last batch on the way back: count what is open, and let the indexes start. */
function qtrad_readable_finish() {
	$count = qtrad_originals_table_exists() ? qtrad_originals_count() : array( 'waiting' => 0, 'questions' => 0, 'damaged' => 0, 'other' => 0 );
	$open  = $count ? $count['questions'] : 0;
	$state = qtrad_readable_set_state( array( 'phase' => $count && ( $count['questions'] || $count['waiting'] || $count['damaged'] ) ? 'review' : '', 'cursor' => null, 'open' => $open ) );
	wp_clear_scheduled_hook( 'qtrad_readable_restore_cron' );
	// Posts and slugs are what they were again: the indexes are built from them now.
	qtrad_language_index_reset( false );
	do_action( 'qtrad_refresh_slugs' );
	return $state['phase'];
}

/** Count the open questions again, after an answer or a deletion. */
function qtrad_readable_recount() {
	$state = qtrad_readable_run_state();
	if ( in_array( $state['phase'], array( '', 'review' ), true ) ) {
		$count = qtrad_originals_table_exists() ? qtrad_originals_count() : array( 'waiting' => 0, 'questions' => 0, 'damaged' => 0, 'other' => 0 );
		if ( $count ) {
			qtrad_readable_set_state( array( 'phase' => $count['questions'] || $count['waiting'] || $count['damaged'] ? 'review' : '', 'open' => $count['questions'] ) );
		}
		return $count;
	}
	return null;
}

/** On activation: content made readable comes back, on the Tools page or by WP-Cron. */
function qtrad_readable_on_activation( $network_wide = false ) {
	$sites = $network_wide && is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( get_current_blog_id() );
	foreach ( $sites as $site ) {
		if ( is_multisite() ) {
			switch_to_blog( $site );
		}
		if ( qtrad_readable_has_work() ) {
			qtrad_readable_begin_restore();
		} elseif ( '' !== qtrad_readable_run_state()['phase'] ) {
			// A run that was started, with nothing written.
			delete_option( 'qtrad_readable_run' );
		}
		if ( is_multisite() ) {
			restore_current_blog();
		}
	}
}

function qtrad_readable_cron() {
	if ( ! qtrad_readable_is_restoring() ) {
		return;
	}
	// The next one first: WordPress has taken this event off its list, and a request that dies in a post would be the last one.
	if ( ! wp_next_scheduled( 'qtrad_readable_restore_cron' ) ) {
		wp_schedule_single_event( time() + 300, 'qtrad_readable_restore_cron' );
	}
	$result = qtrad_readable_advance( 'restore', 20 );
	if ( $result['finished'] ) {
		wp_clear_scheduled_hook( 'qtrad_readable_restore_cron' );
	} elseif ( '' === $result['error'] ) {
		wp_clear_scheduled_hook( 'qtrad_readable_restore_cron' );
		wp_schedule_single_event( time() + 5, 'qtrad_readable_restore_cron' );
	}
}

/* Saving a post that is converted, while qTrad is still on. */

/** Whether a post has its readable version, or is getting it at this moment. */
function qtrad_readable_refuses( $id ) {
	global $wpdb;
	if ( ! $id || ! qtrad_readable_is_converting() ) {
		return false;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table, at the moment of a save.
	return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}qtrad_originals WHERE object_type = 'post' AND object_id = %d AND state IN ('writing', 'written') LIMIT 1", $id ) );
}

function qtrad_readable_refusal() {
	return __( 'This post has been made readable for a site without qTrad, and cannot be edited until qTrad is deactivated or the conversion is undone under Tools > qTrad.', 'qtrad' );
}

function qtrad_readable_refusal_hooks() {
	if ( ! qtrad_readable_is_converting() ) {
		return;
	}
	foreach ( qtrad_readable_post_types() as $type ) {
		add_filter( 'rest_pre_insert_' . $type, 'qtrad_readable_refuse_rest', 1, 2 );
	}
	add_action( 'load-post.php', 'qtrad_readable_refuse_form', 0 );
	add_action( 'wp_ajax_inline-save', 'qtrad_readable_refuse_quick', 0 );
}

function qtrad_readable_refuse_rest( $prepared, $request ) {
	$id = is_object( $prepared ) && ! empty( $prepared->ID ) ? (int) $prepared->ID : ( isset( $request['id'] ) ? (int) $request['id'] : 0 );
	if ( ! is_wp_error( $prepared ) && qtrad_readable_refuses( $id ) ) {
		return new WP_Error( 'qtrad_readable_converted', qtrad_readable_refusal(), array( 'status' => 409 ) );
	}
	return $prepared;
}

function qtrad_readable_refuse_form() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Only refuses; WordPress checks the nonce of a save that goes on.
	if ( isset( $_POST['action'], $_POST['post_ID'] ) && 'editpost' === $_POST['action'] && qtrad_readable_refuses( absint( wp_unslash( $_POST['post_ID'] ) ) ) ) {
		wp_die( esc_html( qtrad_readable_refusal() ), esc_html__( 'qTrad', 'qtrad' ), array( 'response' => 409, 'back_link' => true ) );
	}
	// phpcs:enable
}

function qtrad_readable_refuse_quick() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only refuses; WordPress checks the nonce of a save that goes on.
	if ( isset( $_POST['post_ID'] ) && qtrad_readable_refuses( absint( wp_unslash( $_POST['post_ID'] ) ) ) ) {
		wp_die( esc_html( qtrad_readable_refusal() ) );
	}
}

/* Requests of the Tools page. */

/**
 * Do what a form or a script of the Tools page asks for.
 *
 * @param array $input Unslashed fields: op, _wpnonce and what the operation needs.
 * @return array|WP_Error message: code of what to say; more fields by operation.
 */
function qtrad_readable_request( $input ) {
	$op = isset( $input['op'] ) && is_string( $input['op'] ) ? $input['op'] : '';
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'qtrad_forbidden', __( 'You are not allowed to do this.', 'qtrad' ), array( 'status' => 403 ) );
	}
	$nonce = isset( $input['_wpnonce'] ) && is_string( $input['_wpnonce'] ) ? $input['_wpnonce'] : '';
	if ( ! wp_verify_nonce( $nonce, 'delete_all' === $op ? 'qtrad_readable_delete_all' : 'qtrad_readable' ) ) {
		return new WP_Error( 'qtrad_nonce', __( 'The page has expired. Reload it and try again.', 'qtrad' ), array( 'status' => 403 ) );
	}
	$gated = array( 'preview', 'start', 'convert', 'undo', 'undo_go' );
	if ( ! in_array( $op, array_merge( $gated, array( 'restore', 'answer', 'same', 'not_same', 'rebuild', 'delete', 'delete_all' ) ), true ) ) {
		return new WP_Error( 'qtrad_invalid', __( 'Unknown request.', 'qtrad' ), array( 'status' => 400 ) );
	}
	if ( in_array( $op, $gated, true ) && ! qtrad_readable_available() ) {
		return new WP_Error( 'qtrad_gate', __( 'This is not available.', 'qtrad' ), array( 'status' => 403 ) );
	}
	if ( ! in_array( $op, $gated, true ) && ! qtrad_originals_table_exists() ) {
		return new WP_Error( 'qtrad_nothing', __( 'There are no saved originals on this site.', 'qtrad' ), array( 'status' => 404 ) );
	}
	$id = isset( $input['post'] ) ? absint( $input['post'] ) : 0;
	switch ( $op ) {
		case 'preview':
			if ( ! empty( $input['again'] ) ) {
				$report = qtrad_readable_report();
				unset( $report['preview'] );
				qtrad_readable_set_report( $report );
			}
			return qtrad_readable_advance( 'preview' ) + array( 'message' => '' );
		case 'start':
			$label = isset( $input['label'] ) && is_string( $input['label'] ) ? sanitize_text_field( $input['label'] ) : '';
			$error = qtrad_readable_locked( function () use ( $label ) { return qtrad_readable_begin( $label ); } );
			return '' === $error ? qtrad_readable_advance( 'convert' ) + array( 'message' => '' ) : new WP_Error( 'qtrad_' . $error, qtrad_readable_say( $error ), array( 'status' => 409 ) );
		case 'convert':
			return qtrad_readable_advance( 'convert' ) + array( 'message' => '' );
		case 'undo':
			$error = qtrad_readable_locked( 'qtrad_readable_begin_undo' );
			return '' === $error ? qtrad_readable_advance( 'undo' ) + array( 'message' => '' ) : new WP_Error( 'qtrad_' . $error, qtrad_readable_say( $error ), array( 'status' => 409 ) );
		case 'undo_go':
			return qtrad_readable_advance( 'undo' ) + array( 'message' => '' );
		case 'restore':
			$error = qtrad_readable_locked( 'qtrad_readable_begin_restore_now' );
			if ( '' !== $error ) {
				return new WP_Error( 'qtrad_' . $error, qtrad_readable_say( $error ), array( 'status' => 409 ) );
			}
			return qtrad_readable_advance( 'restore' ) + array( 'message' => '' );
		case 'answer':
		case 'same':
		case 'not_same':
		case 'rebuild':
			if ( qtrad_readable_is_converting() ) {
				// The site is converted or on its way: a single post is not brought back beside that.
				return new WP_Error( 'qtrad_phase', qtrad_readable_say( 'phase' ), array( 'status' => 409 ) );
			}
			if ( 'answer' !== $op ) {
				break;
			}
			$key    = isset( $input['key'] ) && is_string( $input['key'] ) ? sanitize_key( $input['key'] ) : '';
			$answer = isset( $input['answer'] ) && is_string( $input['answer'] ) ? sanitize_key( $input['answer'] ) : '';
			if ( 'all' === $answer && empty( $input['confirm'] ) ) {
				// Shown for each language first.
				return array( 'message' => 'confirm', 'preview' => $id . ':' . $key );
			}
			$kind = isset( $input['kind'] ) && is_string( $input['kind'] ) ? sanitize_key( $input['kind'] ) : 'post';
			for ( $try = 0; $try < 4; $try++ ) {
				$state = 'post' === $kind ? qtrad_readable_answer( $id, $key, $answer ) : qtrad_readable_value_answer( $kind, $id, $key, $answer );
				if ( 'busy' !== $state ) {
					break;
				}
				// Another request is at this post.
				usleep( 400000 );
			}
			qtrad_readable_recount();
			return array( 'message' => false === $state ? 'database' : ( 'post' === $kind ? 'answer_' . $state : 'value_' . $state ), 'post' => $id );
	}
	switch ( $op ) {
		case 'same':
			$done = qtrad_readable_same_post( $id );
			if ( $done ) {
				qtrad_readable_restore_post( $id );
				qtrad_readable_recount();
			}
			return array( 'message' => $done ? 'same' : ( null === $done ? 'database' : 'failed' ), 'post' => $id );
		case 'not_same':
			$done = qtrad_readable_not_same_post( $id );
			qtrad_readable_recount();
			return array( 'message' => $done ? 'not_same' : ( null === $done ? 'database' : 'failed' ), 'post' => $id );
		case 'rebuild':
			$state = qtrad_readable_rebuild_post( $id, true );
			qtrad_readable_recount();
			return array( 'message' => false === $state ? 'database' : 'rebuild_' . $state, 'post' => $id );
		case 'delete':
			if ( in_array( qtrad_readable_run_state()['phase'], array( 'save', 'write', 'verify', 'undo', 'restore', 'rebuild' ), true ) ) {
				// During a run the copies it has saved and not written yet look like ones nobody needs.
				return new WP_Error( 'qtrad_phase', qtrad_readable_say( 'phase' ), array( 'status' => 409 ) );
			}
			// Only what nobody needs any more.
			$count = qtrad_originals_delete( false );
			qtrad_readable_recount();
			return array( 'message' => false === $count ? 'database' : 'deleted', 'count' => $count );
		case 'delete_all':
			if ( empty( $input['confirm'] ) ) {
				return new WP_Error( 'qtrad_confirm', __( 'Tick the box to confirm that these translations can be lost.', 'qtrad' ), array( 'status' => 400 ) );
			}
			// Not while the site is converted either: the copies are all there is of the translations then.
			if ( in_array( qtrad_readable_run_state()['phase'], array( 'save', 'write', 'verify', 'ready', 'undo', 'restore', 'rebuild' ), true ) ) {
				return new WP_Error( 'qtrad_phase', qtrad_readable_say( 'phase' ), array( 'status' => 409 ) );
			}
			$count = qtrad_originals_delete( true );
			if ( false !== $count ) {
				delete_option( 'qtrad_readable_run' );
				delete_option( 'qtrad_readable_report' );
			}
			return array( 'message' => false === $count ? 'database' : 'deleted_all', 'count' => $count );
	}
	return new WP_Error( 'qtrad_invalid', __( 'Unknown request.', 'qtrad' ), array( 'status' => 400 ) );
}

function qtrad_readable_ajax() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in qtrad_readable_request().
	$result = qtrad_readable_request( wp_unslash( $_POST ) );
	if ( is_wp_error( $result ) ) {
		$data = $result->get_error_data();
		wp_send_json_error( array( 'text' => $result->get_error_message() ), isset( $data['status'] ) ? $data['status'] : 400 );
	}
	$state = qtrad_readable_run_state();
	wp_send_json_success(
		array(
			'phase'    => $state['phase'],
			'finished' => ! empty( $result['finished'] ),
			'error'    => isset( $result['error'] ) ? $result['error'] : '',
			'text'     => qtrad_readable_progress_text( isset( $_POST['op'] ) && 'preview' === $_POST['op'] ? 'preview' : $state['phase'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- As above.
		)
	);
}

/** One line about where a run is. */
function qtrad_readable_progress_text( $phase ) {
	$report = qtrad_readable_report();
	$figure = function ( $what, $name ) use ( $report ) {
		return isset( $report[ $what ][ $name ] ) ? (int) $report[ $what ][ $name ] : 0;
	};
	switch ( $phase ) {
		case 'preview':
			/* translators: %d: number of posts */
			return sprintf( __( 'Looking at the content: %d posts would change so far.', 'qtrad' ), isset( $report['preview']['posts'] ) ? (int) $report['preview']['posts'] : 0 );
		case 'save':
			/* translators: %d: number of posts, terms, custom fields and options */
			return sprintf( __( 'Step 1 of 3, saving the originals: %d posts, terms, custom fields and options so far. Nothing on the site has changed yet.', 'qtrad' ), $figure( 'convert', 'save' ) );
		case 'write':
			/* translators: %d: number of posts, terms, custom fields and options */
			return sprintf( __( 'Step 2 of 3, writing the readable versions: %d posts, terms, custom fields and options so far.', 'qtrad' ), $figure( 'convert', 'write' ) );
		case 'verify':
			return __( 'Step 3 of 3, looking for language markers that are left.', 'qtrad' );
		case 'ready':
			return __( 'The content is readable without qTrad.', 'qtrad' );
		case 'undo':
			/* translators: %d: number of posts, terms, custom fields and options */
			return sprintf( __( 'Putting the originals back: %d posts, terms, custom fields and options so far.', 'qtrad' ), $figure( 'undo', 'undo' ) );
		case 'restore':
		case 'rebuild':
			/* translators: %d: number of posts, terms, custom fields and options */
			return sprintf( __( 'Bringing the translations back: %d posts, terms, custom fields and options so far.', 'qtrad' ), $figure( 'restore', 'restore' ) + $figure( 'restore', 'rebuild' ) );
	}
	return __( 'Done.', 'qtrad' );
}

/** What to say about a result or a reason. */
function qtrad_readable_say( $code ) {
	$words = array(
		'gate'            => __( 'This is not available.', 'qtrad' ),
		'phase'           => __( 'This is not possible at the moment, because another step is under way or translations are still waiting to be brought back.', 'qtrad' ),
		'database'        => __( 'The database did not answer. Nothing was lost; try again.', 'qtrad' ),
		'busy'            => __( 'Another request is working on this at the moment. Try again in a moment.', 'qtrad' ),
		'failed'          => __( 'That did not work. The post may have changed meanwhile; reload the page.', 'qtrad' ),
		'confirm'         => __( 'Check the result for each language below, then confirm.', 'qtrad' ),
		'answer_done'     => __( 'Answer saved. Nothing is open for this post any more.', 'qtrad' ),
		'value_done'      => __( 'Answer saved.', 'qtrad' ),
		'value_edited'    => __( 'The value has been changed since the question was asked. The question is still open.', 'qtrad' ),
		'value_invalid'   => __( 'This question is not open any more.', 'qtrad' ),
		'value_damaged'   => __( 'The saved original of this value is damaged. Nothing was changed.', 'qtrad' ),
		'value_deleted'   => __( 'This value does not exist any more. Its original is kept until you delete the originals.', 'qtrad' ),
		'value_busy'      => __( 'Somebody else is answering for this value at the moment. Your answer was not saved; try again.', 'qtrad' ),
		'answer_review'   => __( 'Answer saved. This post has more open entries.', 'qtrad' ),
		'answer_busy'     => __( 'Somebody else is answering for this post at the moment. Your answer was not saved; try again.', 'qtrad' ),
		'answer_edited'   => __( 'The text has been changed since the question was asked. The question is still open and shows the text as it is now.', 'qtrad' ),
		'answer_large'    => __( 'This post is too large to apply the answer with the memory available. The question stays open.', 'qtrad' ),
		'answer_other'    => __( 'This is another post than the one the originals were saved from. Decide that first, under "Needs a look".', 'qtrad' ),
		'answer_empties'  => __( 'This answer alone would leave a text empty. Answer the other question of this post first, or leave both open.', 'qtrad' ),
		'answer_invalid'  => __( 'This question is no longer open.', 'qtrad' ),
		'answer_damaged'  => __( 'The saved original of this field is damaged, so the answer cannot be applied.', 'qtrad' ),
		'answer_deleted'  => __( 'The post no longer exists.', 'qtrad' ),
		'same'            => __( 'Marked as the same post. Its translations were brought back.', 'qtrad' ),
		'not_same'        => __( 'The originals of the post that is gone were removed.', 'qtrad' ),
		'rebuild_done'    => __( 'The post was rebuilt from its accordions.', 'qtrad' ),
		'rebuild_review'  => __( 'The post was rebuilt from its accordions. Some entries need your decision.', 'qtrad' ),
		'rebuild_pending' => __( 'The post still has an intact original, so it was not rebuilt from its accordions.', 'qtrad' ),
		'rebuild_unmarked' => __( 'The post has no accordions to rebuild it from.', 'qtrad' ),
		'deleted'         => __( 'The originals that are no longer needed were deleted.', 'qtrad' ),
		'deleted_all'     => __( 'All saved originals were deleted.', 'qtrad' ),
		// Why something stays as it is.
		'large'           => __( 'too large to be converted safely', 'qtrad' ),
		'encoding'        => __( 'contains characters that cannot be read as text', 'qtrad' ),
		'structured'      => __( 'holds data, not text', 'qtrad' ),
		'raw'             => __( 'other plugins read it exactly as it is stored', 'qtrad' ),
		'languages'       => __( 'has no text in a language of this site', 'qtrad' ),
		'markup'          => __( 'an element or a block is not closed', 'qtrad' ),
		'markers'         => __( 'language markers would be left', 'qtrad' ),
		'pending'         => __( 'an older original waits to be brought back', 'qtrad' ),
		'damaged'         => __( 'the saved original is damaged', 'qtrad' ),
		'charset'         => __( 'the character set of the database cannot hold it', 'qtrad' ),
		'edited'          => __( 'it was edited at that moment, or since', 'qtrad' ),
		'deleted_post'    => __( 'the post no longer exists', 'qtrad' ),
		'other'           => __( 'another post has this ID now', 'qtrad' ),
		'unmarked'        => __( 'nothing to do', 'qtrad' ),
	);
	if ( isset( $words[ $code ] ) ) {
		return $words[ $code ];
	}
	if ( 0 === strpos( $code, 'answer_' ) || 0 === strpos( $code, 'rebuild_' ) ) {
		return qtrad_readable_say( substr( $code, strpos( $code, '_' ) + 1 ) );
	}
	return $code;
}

/** A reason in a list of skipped posts, where 'deleted' is about the post. */
function qtrad_readable_reason( $code ) {
	return qtrad_readable_say( 'deleted' === $code ? 'deleted_post' : $code );
}

/**
 * What an answer would change, for each language, before it is written.
 *
 * @return array[]|null By field and language: array( before, after ), only where they differ. Null when it cannot be told.
 */
function qtrad_readable_answer_preview( $id, $key, $answer ) {
	try {
		$rows = array_filter( qtrad_originals_rows( 'post', $id ), 'qtrad_original_is_intact' );
	} catch ( Qtrad_Readable_Stop $stop ) {
		return null;
	}
	$answers = array();
	$asked   = array();
	$found   = false;
	foreach ( $rows as $row ) {
		$questions = 'review' === $row['state'] ? json_decode( $row['questions'], true ) : null;
		foreach ( is_array( $questions ) ? $questions : array() as $question ) {
			if ( 'changed' === $question['reason'] ) {
				continue;
			}
			$answers[ $question['key'] ] = $question['answer'];
			$asked[]                     = $question;
			$found                       = $found || ( $question['key'] === $key && '' === $question['answer'] && in_array( $answer, $question['answers'], true ) );
		}
	}
	if ( ! $found || ! qtrad_readable_answer_fits( $rows ) ) {
		return null;
	}
	$maps   = qtrad_originals_read_maps( $rows );
	$edited = array_column( $rows, 'edited', 'field' );
	$before = qtrad_readable_merge( $maps, $edited, $answers, $asked )['fields'];
	$after  = qtrad_readable_merge( $maps, $edited, array( $key => $answer ) + $answers, $asked )['fields'];
	$result = array();
	foreach ( $after as $field => $text ) {
		$langs = array_keys( qtrad_readable_languages( $text ) + qtrad_readable_languages( $before[ $field ] ) );
		foreach ( $langs ? $langs : array( qtrad_default_language() ) as $lang ) {
			$lang = (string) $lang;
			$old  = qtrad_readable_text( qtrad_language_blocks( $before[ $field ] ), $lang )['text'];
			$new  = qtrad_readable_text( qtrad_language_blocks( $text ), $lang )['text'];
			if ( $old !== $new ) {
				$result[ $field ][ $lang ] = array( $old, $new );
			}
		}
	}
	return $result;
}

/** The lines two texts do not share, without their tags. */
function qtrad_readable_lines_apart( $old, $new ) {
	$lines = function ( $text ) {
		$text = preg_replace( '~<!--.*?-->~s', '', $text );
		$text = preg_replace( '~</(p|div|li|h[1-6]|tr|blockquote|figure|details|summary)>|<br\s*/?>~i', "\n", $text );
		return array_values( array_filter( array_map( 'trim', explode( "\n", wp_strip_all_tags( $text, false ) ) ), 'strlen' ) );
	};
	$was = $lines( $old );
	$is  = $lines( $new );
	return array( array_values( array_diff( $was, $is ) ), array_values( array_diff( $is, $was ) ) );
}
