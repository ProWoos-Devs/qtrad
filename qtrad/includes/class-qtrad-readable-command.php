<?php
/** WP-CLI: what a site would look like without qTrad. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows how posts would read without qTrad. Changes nothing.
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
		$next  = 0;
		do {
			$report = qtrad_readable_preview( $next );
			if ( false === $report ) {
				WP_CLI::error( 'The database could not be read.' );
			}
			$next             = $report['next'];
			$total['posts']  += $report['posts'];
			$total['fields'] += $report['fields'];
			foreach ( array( 'accordions', 'disabled' ) as $list ) {
				foreach ( $report[ $list ] as $lang => $count ) {
					$total[ $list ][ $lang ] = $count + ( isset( $total[ $list ][ $lang ] ) ? $total[ $list ][ $lang ] : 0 );
				}
			}
			$total['skipped'] = array_merge( $total['skipped'], $report['skipped'] );
		} while ( $next );

		$items = array();
		foreach ( $total['skipped'] as $skipped ) {
			$items[] = array_combine( array( 'post', 'field', 'reason' ), $skipped );
		}
		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		if ( 'json' === $format ) {
			$total['skipped'] = $items;
			WP_CLI::line( (string) wp_json_encode( $total ) );
			return;
		}
		if ( 'table' === $format ) {
			WP_CLI::line( sprintf( '%d posts would change (%d titles, excerpts and contents).', $total['posts'], $total['fields'] ) );
			foreach ( $total['accordions'] as $lang => $count ) {
				WP_CLI::line( sprintf( '%s: %d posts with an accordion.', qtrad_language_name( $lang ), $count ) );
			}
			foreach ( $total['disabled'] as $lang => $count ) {
				WP_CLI::line( sprintf( '%s is not enabled: text in %d posts would not be shown.', $lang, $count ) );
			}
			WP_CLI::line( sprintf( '%d fields would stay as they are.', count( $items ) ) );
		}
		if ( $items || 'csv' === $format ) {
			WP_CLI\Utils\format_items( $format, $items, array( 'post', 'field', 'reason' ) );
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
