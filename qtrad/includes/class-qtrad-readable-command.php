<?php
/** WP-CLI: what a site would look like without qTrad, and the runs of Tools > qTrad for large sites. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Readable content without qTrad.
 */
class Qtrad_Readable_Command {
	/**
	 * Count what would change, or show the readable version of one post.
	 *
	 * ## OPTIONS
	 *
	 * [--post=<id>]
	 * : Print the readable title, excerpt and content of this post.
	 *
	 * [--format=<format>]
	 * : Format of the list of fields that would stay as they are.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp qtrad readable preview
	 *     wp qtrad readable preview --post=42
	 */
	public function preview( $args, $assoc_args ) {
		if ( isset( $assoc_args['post'] ) ) {
			$this->post( (int) $assoc_args['post'] );
			return;
		}
		$total = array( 'posts' => 0, 'fields' => 0, 'accordions' => array(), 'disabled' => array(), 'skipped' => array() );
		$cursor = null;
		$items  = array();
		do {
			// Posts first, then terms, custom fields, options and menu items.
			$step = qtrad_readable_step( 'preview', $cursor );
			if ( false === $step ) {
				WP_CLI::error( 'The database could not be read.' );
			}
			$kind             = $cursor ? $cursor['kind'] : qtrad_readable_object_kinds()[0];
			$report           = $step['report'];
			$cursor           = $step['cursor'];
			$total['posts']  += isset( $report['posts'] ) ? $report['posts'] : 0;
			$total['fields'] += isset( $report['fields'] ) ? $report['fields'] : 0;
			foreach ( array( 'accordions', 'disabled' ) as $list ) {
				foreach ( isset( $report[ $list ] ) ? $report[ $list ] : array() as $lang => $count ) {
					$total[ $list ][ $lang ] = $count + ( isset( $total[ $list ][ $lang ] ) ? $total[ $list ][ $lang ] : 0 );
				}
			}
			foreach ( $report['skipped'] as $skipped ) {
				$items[] = array( 'post' => 'post' === $kind ? $skipped[0] : $kind . ' ' . $skipped[0], 'field' => $skipped[1], 'reason' => $skipped[2] );
			}
		} while ( $cursor );

		$format    = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		$unchanged = qtrad_readable_unchanged();
		$unchanged = false === $unchanged ? array() : $unchanged;
		if ( 'json' === $format ) {
			$total['skipped']   = $items;
			$total['unchanged'] = $unchanged;
			WP_CLI::line( (string) wp_json_encode( $total ) );
			return;
		}
		if ( 'table' === $format ) {
			WP_CLI::line( sprintf( '%d posts would change. In all, %d texts: titles, excerpts and contents of posts, names of terms, custom fields, options and menu items.', $total['posts'], $total['fields'] ) );
			foreach ( $total['accordions'] as $lang => $count ) {
				WP_CLI::line( sprintf( '%s: %d posts with an accordion.', qtrad_language_name( $lang ), $count ) );
			}
			foreach ( $total['disabled'] as $lang => $count ) {
				WP_CLI::line( sprintf( '%s is not enabled: text in %d posts would not be shown.', $lang, $count ) );
			}
			WP_CLI::line( sprintf( '%d fields would stay as they are.', count( $items ) ) );
			foreach ( $unchanged as $entry ) {
				WP_CLI::line( qtrad_readable_unchanged_words( $entry ) );
			}
		}
		if ( $items || 'csv' === $format ) {
			WP_CLI\Utils\format_items( $format, $items, array( 'post', 'field', 'reason' ) );
		}
	}

	/**
	 * Make the content of this site readable without qTrad: save the originals, write the readable versions, check.
	 *
	 * ## OPTIONS
	 *
	 * [--label=<text>]
	 * : Heading above the accordions. Default: "Other languages".
	 *
	 * ## EXAMPLES
	 *
	 *     wp qtrad readable run
	 *     wp qtrad readable run --url=example.com/shop --label="Other languages"
	 */
	public function run( $args, $assoc_args ) {
		if ( ! qtrad_readable_available() ) {
			WP_CLI::error( 'This is not available.' );
		}
		if ( ! in_array( qtrad_readable_run_state()['phase'], array( 'save', 'write', 'verify' ), true ) ) {
			$label = isset( $assoc_args['label'] ) ? (string) $assoc_args['label'] : '';
			$error = qtrad_readable_locked( function () use ( $label ) { return qtrad_readable_begin( $label ); }, 60 );
			if ( '' !== $error ) {
				WP_CLI::error( qtrad_readable_say( $error ) );
			}
		}
		$this->loop( 'convert' );
		$figures = qtrad_readable_report();
		$figures = isset( $figures['convert'] ) ? $figures['convert'] : array();
		WP_CLI::line( sprintf( '%d posts, terms, custom fields and options have their readable version.', isset( $figures['write'] ) ? $figures['write'] : 0 ) );
		WP_CLI::line( sprintf( '%d texts still contain language markers.', isset( $figures['left_count'] ) ? $figures['left_count'] : 0 ) );
		$this->skipped( $figures );
		WP_CLI::success( 'The content is readable. Deactivate qTrad, or undo with: wp qtrad readable undo' );
	}

	/**
	 * Put the originals back, as long as qTrad has not been deactivated. Posts edited since come back with their edits.
	 *
	 * ## EXAMPLES
	 *
	 *     wp qtrad readable undo
	 */
	public function undo() {
		if ( ! qtrad_readable_available() ) {
			WP_CLI::error( 'This is not available.' );
		}
		if ( 'undo' !== qtrad_readable_run_state()['phase'] ) {
			$error = qtrad_readable_locked( 'qtrad_readable_begin_undo', 60 );
			if ( '' !== $error ) {
				WP_CLI::error( qtrad_readable_say( $error ) );
			}
		}
		$this->loop( 'undo' );
		if ( qtrad_readable_is_restoring() ) {
			$this->loop( 'restore' );
		}
		$this->status();
	}

	/**
	 * Bring the translations back into content that was made readable, with the edits made since.
	 *
	 * ## EXAMPLES
	 *
	 *     wp qtrad readable restore
	 */
	public function restore() {
		if ( ! qtrad_originals_table_exists() ) {
			WP_CLI::success( 'There are no saved originals on this site.' );
			return;
		}
		$error = qtrad_readable_locked( 'qtrad_readable_begin_restore_now', 60 );
		if ( '' !== $error ) {
			WP_CLI::error( qtrad_readable_say( $error ) );
		}
		$this->loop( 'restore' );
		$figures = qtrad_readable_report();
		$this->skipped( isset( $figures['restore'] ) ? $figures['restore'] : array() );
		$this->status();
	}

	/**
	 * Where this site is: what is converted, what waits to be restored or decided.
	 *
	 * ## EXAMPLES
	 *
	 *     wp qtrad readable status
	 */
	public function status() {
		$state = qtrad_readable_run_state();
		WP_CLI::line( 'Phase: ' . ( '' === $state['phase'] ? 'none' : $state['phase'] ) );
		if ( ! qtrad_originals_table_exists() ) {
			WP_CLI::line( 'There are no saved originals on this site.' );
			return;
		}
		$count = qtrad_originals_count();
		if ( ! $count ) {
			WP_CLI::error( 'The database could not be read.' );
		}
		WP_CLI::line( sprintf( 'Saved originals: %d fields not restored yet, %d entries waiting for a decision (Tools > qTrad), %d damaged, %d no longer needed.', $count['waiting'], $count['questions'], $count['damaged'], $count['other'] ) );
	}

	/**
	 * Delete saved originals. Without --all only those nobody needs any more.
	 *
	 * ## OPTIONS
	 *
	 * [--all]
	 * : Also those of fields that are not restored yet, that wait for a decision or that are damaged. They may be the only copy of translations.
	 *
	 * [--yes]
	 * : Do not ask before deleting with --all.
	 *
	 * ## EXAMPLES
	 *
	 *     wp qtrad readable delete-originals
	 *     wp qtrad readable delete-originals --all
	 *
	 * @subcommand delete-originals
	 */
	public function delete_originals( $args, $assoc_args ) {
		if ( ! qtrad_originals_table_exists() ) {
			WP_CLI::success( 'There are no saved originals on this site.' );
			return;
		}
		if ( in_array( qtrad_readable_run_state()['phase'], array( 'save', 'write', 'verify', 'undo', 'restore', 'rebuild' ), true ) ) {
			// During a run the copies it has saved and not written yet look like ones nobody needs.
			WP_CLI::error( qtrad_readable_say( 'phase' ) );
		}
		$count = qtrad_originals_delete( false );
		if ( ! $count ) {
			WP_CLI::error( 'The database could not be read.' );
		}
		WP_CLI::line( sprintf( '%d saved originals that were no longer needed are deleted.', $count['other'] ) );
		$needed = $count['waiting'] + $count['questions'] + $count['damaged'];
		if ( empty( $assoc_args['all'] ) ) {
			if ( $needed ) {
				WP_CLI::line( sprintf( 'Kept: %d fields not restored yet, %d entries waiting for a decision, %d damaged. Use --all to delete them too.', $count['waiting'], $count['questions'], $count['damaged'] ) );
			}
			qtrad_readable_recount();
			return;
		}
		if ( in_array( qtrad_readable_run_state()['phase'], array( 'save', 'write', 'verify', 'ready', 'undo', 'restore', 'rebuild' ), true ) ) {
			WP_CLI::error( qtrad_readable_say( 'phase' ) );
		}
		if ( $needed ) {
			WP_CLI::confirm( sprintf( 'This deletes what may be the only copy of translations: %d fields not restored yet, %d entries waiting for a decision, %d damaged. Go on?', $count['waiting'], $count['questions'], $count['damaged'] ), $assoc_args );
		}
		if ( false === qtrad_originals_delete( true ) ) {
			WP_CLI::error( 'The database could not be read.' );
		}
		delete_option( 'qtrad_readable_run' );
		delete_option( 'qtrad_readable_report' );
		WP_CLI::success( 'All saved originals are deleted.' );
	}

	private function loop( $what ) {
		$waits = 0;
		do {
			$result = qtrad_readable_advance( $what, 20 );
			if ( 'busy' === $result['error'] && $waits++ < 30 ) {
				sleep( 2 );
				continue;
			}
			if ( '' !== $result['error'] ) {
				WP_CLI::error( qtrad_readable_say( $result['error'] ) . ' Run the command again to go on.' );
			}
			WP_CLI::log( qtrad_readable_progress_text( $result['phase'] ) );
		} while ( ! $result['finished'] );
	}

	private function skipped( $figures ) {
		$items = array();
		foreach ( isset( $figures['skipped'] ) ? $figures['skipped'] : array() as $one ) {
			$items[] = array( 'kind' => isset( $one[3] ) ? $one[3] : 'post', 'id' => $one[0], 'field' => $one[1], 'reason' => qtrad_readable_reason( $one[2] ) );
		}
		if ( $items ) {
			WP_CLI::line( sprintf( '%d fields stay as they are.', isset( $figures['skipped_count'] ) ? $figures['skipped_count'] : count( $items ) ) );
			WP_CLI\Utils\format_items( 'table', $items, array( 'kind', 'id', 'field', 'reason' ) );
		}
	}

	private function post( $id ) {
		$post = qtrad_readable_stored_post( $id );
		if ( ! $post || ! in_array( $post['post_type'], qtrad_readable_post_types(), true ) ) {
			WP_CLI::error( 'There is no such post, or its type is not converted.' );
		}
		$result = qtrad_readable_post( $post );
		foreach ( $result['fields'] as $field => $new ) {
			WP_CLI::line( "== $field ==\n" . $new['value'] . "\n" );
		}
		foreach ( $result['skipped'] as $field => $reason ) {
			WP_CLI::warning( "$field would stay as it is: $reason" );
		}
		if ( ! $result['fields'] && ! $result['skipped'] ) {
			WP_CLI::line( 'Nothing would change.' );
		}
	}
}
