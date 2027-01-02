<?php
/**
 * Readable content without qTrad: the page under Tools, the notices and the dialog of
 * the Plugins screen. What they start is in readable-admin.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Whether the page is there: when a site can be made readable, or something of it is left. */
function qtrad_readable_page_shown() {
	return qtrad_readable_available() || false !== get_option( 'qtrad_readable_run' );
}

function qtrad_readable_page_url( $args = array() ) {
	return add_query_arg( array( 'page' => 'qtrad-readable' ) + $args, admin_url( 'tools.php' ) );
}

function qtrad_readable_menu() {
	if ( ! qtrad_readable_page_shown() ) {
		return;
	}
	$hook = add_management_page( __( 'qTrad: readable content', 'qtrad' ), __( 'qTrad', 'qtrad' ), 'manage_options', 'qtrad-readable', 'qtrad_readable_page' );
	add_action( 'load-' . $hook, 'qtrad_readable_page_load' );
}

function qtrad_readable_enqueue( $hook ) {
	if ( 'tools_page_qtrad-readable' === $hook ) {
		wp_enqueue_style( 'qtrad-readable', plugins_url( 'assets/css/readable.css', QTRAD_FILE ), array(), QTRAD_VERSION );
		wp_enqueue_script( 'qtrad-readable', plugins_url( 'assets/js/readable.js', QTRAD_FILE ), array( 'wp-util', 'wp-a11y' ), QTRAD_VERSION, true );
		wp_localize_script(
			'qtrad-readable',
			'qtradReadable',
			array(
				'nonce'   => wp_create_nonce( 'qtrad_readable' ),
				'stopped' => __( 'The run has stopped. Nothing was lost; use the button to go on.', 'qtrad' ),
				'busy'    => __( 'Another request is working on this. Waiting…', 'qtrad' ),
			)
		);
	}
	$state = qtrad_readable_run_state();
	if ( 'plugins.php' === $hook && ! is_network_admin() && qtrad_readable_available() && current_user_can( 'manage_options' ) && 'ready' !== $state['phase'] ) {
		$title = __( 'Before you deactivate qTrad', 'qtrad' );
		$text  = __( 'Without qTrad, visitors see the language markers and all languages of a text together. qTrad can first make the content readable: each post shows the default language, with the other languages in accordions underneath. No text is lost either way, and activating qTrad again brings everything back.', 'qtrad' );
		$go    = __( 'Make translations readable first', 'qtrad' );
		$plain = __( 'Just deactivate', 'qtrad' );
		if ( in_array( $state['phase'], array( 'save', 'write', 'verify', 'undo' ), true ) ) {
			$title = __( 'qTrad is working on the content right now', 'qtrad' );
			$text  = __( 'The content is being made readable, or put back, at this moment. If you deactivate qTrad now, part of the site is converted and the rest shows language markers and all languages together. No text is lost, and activating qTrad again brings everything back. It is better to let it finish first.', 'qtrad' );
			$go    = __( 'See the progress', 'qtrad' );
			$plain = __( 'Deactivate anyway', 'qtrad' );
		} elseif ( in_array( $state['phase'], array( 'restore', 'rebuild' ), true ) ) {
			$title = __( 'The translations are still on their way back', 'qtrad' );
			$text  = __( 'qTrad is bringing the translations back into the content that was made readable. If you deactivate it now, the posts that are already restored show language markers and all languages together, and the others show their readable version. No text is lost, and activating qTrad again goes on with it. It is better to let it finish first.', 'qtrad' );
			$go    = __( 'See the progress', 'qtrad' );
			$plain = __( 'Deactivate anyway', 'qtrad' );
		} elseif ( $state['open'] || 'review' === $state['phase'] ) {
			$text = __( 'Without qTrad, visitors see the language markers and all languages of a text together. The content can be made readable first, but only after the edits that still wait for a decision are answered. No text is lost either way, and activating qTrad again brings everything back.', 'qtrad' );
			$go   = __( 'Review the open edits', 'qtrad' );
		}
		wp_enqueue_style( 'qtrad-readable', plugins_url( 'assets/css/readable.css', QTRAD_FILE ), array(), QTRAD_VERSION );
		wp_enqueue_script( 'qtrad-readable-dialog', plugins_url( 'assets/js/readable-dialog.js', QTRAD_FILE ), array(), QTRAD_VERSION, true );
		wp_localize_script(
			'qtrad-readable-dialog',
			'qtradReadableDialog',
			array(
				'plugin'   => plugin_basename( QTRAD_FILE ),
				'page'     => qtrad_readable_page_url(),
				'title'    => $title,
				'text'     => $text,
				'readable' => $go,
				'plain'    => $plain,
				'cancel'   => __( 'Cancel', 'qtrad' ),
			)
		);
	}
}

/** Shown on every admin screen while translations are on their way back or wait for a decision. Not dismissible. */
function qtrad_readable_notice() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$screen = get_current_screen();
	if ( $screen && 'tools_page_qtrad-readable' === $screen->id ) {
		return;
	}
	$state = qtrad_readable_run_state();
	if ( in_array( $state['phase'], array( 'save', 'write', 'verify', 'undo' ), true ) ) {
		// Also without JavaScript, and for a second administrator who has not started it.
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'qTrad is making the content readable, or putting it back. Do not deactivate qTrad before that has finished, or part of the site stays converted and the rest shows language markers.', 'qtrad' ) . ' <a href="' . esc_url( qtrad_readable_page_url() ) . '">' . esc_html__( 'See the progress', 'qtrad' ) . '</a></p></div>';
	} elseif ( in_array( $state['phase'], array( 'restore', 'rebuild' ), true ) ) {
		echo '<div class="notice notice-info"><p>' . esc_html__( 'qTrad is bringing the translations back into the content that was made readable. Until a post is restored, it shows its readable version.', 'qtrad' ) . ' <a href="' . esc_url( qtrad_readable_page_url() ) . '">' . esc_html__( 'See the progress', 'qtrad' ) . '</a></p></div>';
	} elseif ( $state['open'] ) {
		/* translators: %d: number of entries */
		echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( _n( 'qTrad: %d edit made while the plugin was off needs your decision before it is merged into the translations.', 'qTrad: %d edits made while the plugin was off need your decision before they are merged into the translations.', $state['open'], 'qtrad' ), $state['open'] ) ) . ' <a href="' . esc_url( qtrad_readable_page_url() . '#qtrad-review' ) . '">' . esc_html__( 'Review them', 'qtrad' ) . '</a></p></div>';
	}
}

/** The network's Plugins screen has no dialog: each site is made readable by itself. */
function qtrad_readable_network_notice() {
	$screen = get_current_screen();
	if ( ! $screen || 'plugins-network' !== $screen->id || ! qtrad_readable_available() || ! current_user_can( 'manage_network_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-info"><p>' . esc_html__( 'Before deactivating qTrad for the whole network, its content can be made readable site by site, under Tools > qTrad on each site or with WP-CLI:', 'qtrad' ) . ' <code>wp qtrad readable run --url=&lt;site&gt;</code></p></div>';
}

/** Forms of the page: do it, then show the page again. */
function qtrad_readable_page_load() {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked in qtrad_readable_request().
	if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! isset( $_POST['op'] ) ) {
		return;
	}
	$result = qtrad_readable_request( wp_unslash( $_POST ) );
	$args   = array();
	if ( isset( $_POST['after'] ) ) {
		$args['after'] = absint( wp_unslash( $_POST['after'] ) );
	}
	// phpcs:enable
	if ( is_wp_error( $result ) ) {
		$note = array( 'error', $result->get_error_message() );
	} else {
		$code = isset( $result['error'] ) && '' !== $result['error'] ? $result['error'] : $result['message'];
		$good = array( 'answer_done', 'answer_review', 'same', 'not_same', 'rebuild_done', 'rebuild_review', 'deleted', 'deleted_all' );
		$note = '' === $code ? null : array( in_array( $code, $good, true ) ? 'success' : ( 'confirm' === $code ? 'info' : 'warning' ), qtrad_readable_say( $code ) );
		if ( isset( $result['preview'] ) ) {
			$args['confirm'] = $result['preview'];
		}
	}
	if ( $note ) {
		set_transient( 'qtrad_readable_note_' . get_current_user_id(), $note, 60 );
	}
	wp_safe_redirect( qtrad_readable_page_shown() ? qtrad_readable_page_url( $args ) : admin_url( 'tools.php' ) );
	exit;
}

/** A form with one button. */
function qtrad_readable_button( $op, $text, $fields = array(), $class = 'button', $run = '' ) {
	echo '<form method="post" class="qtrad-readable-form" action="' . esc_url( qtrad_readable_page_url() ) . '" data-qtrad-run="' . esc_attr( $run ) . '">';
	wp_nonce_field( 'qtrad_readable', '_wpnonce', false );
	echo '<input type="hidden" name="op" value="' . esc_attr( $op ) . '" />';
	foreach ( $fields as $name => $value ) {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
	}
	echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $text ) . '</button></form>';
}

function qtrad_readable_field_name( $field ) {
	$names = array( 'post_title' => __( 'Title', 'qtrad' ), 'post_excerpt' => __( 'Excerpt or short description', 'qtrad' ), 'post_content' => __( 'Content', 'qtrad' ) );
	return isset( $names[ $field ] ) ? $names[ $field ] : $field;
}

/** A post in a list: its title as a link to the editor. */
function qtrad_readable_post_link( $id ) {
	$post  = get_post( $id );
	$title = $post ? trim( wp_strip_all_tags( qtrad_use_language( $post->post_title, qtrad_admin_language(), false, true ) ) ) : '';
	/* translators: %d: post ID */
	$title = '' === $title ? sprintf( __( 'Post %d', 'qtrad' ), $id ) : $title;
	$link  = $post ? get_edit_post_link( $id ) : '';
	return $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
}

/** A text as somebody reads it, with its HTML at hand. */
function qtrad_readable_show_text( $text, $lang = '' ) {
	if ( '' === trim( $text ) ) {
		echo '<p class="qtrad-readable-text qtrad-readable-text--empty">' . esc_html__( '(nothing)', 'qtrad' ) . '</p>';
		return;
	}
	$lines = qtrad_readable_lines_apart( '', $text )[1];
	$plain = implode( "\n", $lines );
	if ( $lang ) {
		echo '<div class="qtrad-readable-text" lang="' . esc_attr( qtrad_readable_lang_attribute( $lang ) ) . '" dir="' . esc_attr( qtrad_language_direction( $lang ) ) . '" tabindex="0">';
	} else {
		echo '<div class="qtrad-readable-text" tabindex="0">';
	}
	// The HTML itself not with esc_html(): that leaves "&lt;" as it is, and the page would show "<" where the text has "&lt;".
	echo ( '' === $plain ? esc_textarea( $text ) : esc_html( $plain ) ) . '</div>';
	if ( '' !== $plain && trim( $text ) !== $plain ) {
		echo '<details class="qtrad-readable-html"><summary>' . esc_html__( 'Show the HTML', 'qtrad' ) . '</summary><pre tabindex="0">' . esc_textarea( $text ) . '</pre></details>';
	}
}

/**
 * What a question is about, in words.
 *
 * @return string[] Heading and explanation.
 */
function qtrad_readable_question_words( $question ) {
	$names = array();
	foreach ( array_filter( explode( ' ', (string) $question['language'] ) ) as $lang ) {
		$names[] = qtrad_language_name( $lang );
	}
	$name = $names ? implode( ', ', $names ) : __( 'a language', 'qtrad' );
	switch ( $question['reason'] ) {
		case 'encoding':
			return array( __( 'The saved text cannot be read as text', 'qtrad' ), __( 'It was kept as it is. The translations from before are not in it.', 'qtrad' ) );
		case 'markers':
			return array( __( 'The text already contains language markers', 'qtrad' ), __( 'An old revision or an import may have brought them back. Keep the text as it is now (right), or put back the original from before it was made readable (left).', 'qtrad' ) );
		case 'missed':
			/* translators: %s: language name */
			return array( __( 'An edit was not taken over', 'qtrad' ), sprintf( __( 'It could not be given to %s safely, so that text is as it was. Left is the text before, right is the edit. If you need the edit, make it in the post by hand.', 'qtrad' ), $name ) );
		case 'dragged':
			return array( __( 'Text was moved between languages, or between text and short description', 'qtrad' ), __( 'Nobody can tell for certain which language such text belongs to now, so nothing of this edit was applied to the fields below. Their translations are as they were before. On the right is the version that was saved without qTrad. Copy what you need from it into the post by hand, language by language, and close this entry when you are done. Closing it removes the saved version from this page.', 'qtrad' ) );
		case 'slow':
			return array( __( 'This post is too long to merge by itself', 'qtrad' ), __( 'Merging the edit took longer than the server allows and stopped the run, so nothing of this edit was applied to the fields below. Their translations are as they were before. On the right is the version that was saved without qTrad. Copy what you need from it into the post by hand, language by language, and close this entry when you are done. Closing it removes the saved version from this page.', 'qtrad' ) );
		case 'unsafe':
			return array( __( 'An edit could not be applied safely', 'qtrad' ), __( 'It would have taken a line away from a language whose accordion still shows it. The translations were put back as they were; the edited text is on the right. If you need something from it, copy it into the post by hand.', 'qtrad' ) );
		case 'markup':
			return array( __( 'The text could not be read after the edit', 'qtrad' ), __( 'An accordion, a block or an HTML element is no longer complete, so the languages could not be told apart. The translations were put back as they were; the edited text is on the right. If you need something from it, copy it into the post by hand.', 'qtrad' ) );
		case 'around':
			return array( __( 'Something was wrapped around the accordions', 'qtrad' ), __( 'These elements stood around the part qTrad had written and were not taken over.', 'qtrad' ) );
		case 'removed':
			/* translators: %s: language name or names */
			return array( sprintf( __( 'The accordion of %s was deleted', 'qtrad' ), $name ), __( 'Until you decide, the text of this language is back as it was. Remove it for good only if the deletion was meant.', 'qtrad' ) );
		case 'label':
			return array( __( 'A heading written by qTrad was changed', 'qtrad' ), __( 'The heading above the accordions and the names of the languages are not part of any translation, so this change is not kept.', 'qtrad' ) );
		case 'loose':
			return array( __( 'Text was added below or between the accordions', 'qtrad' ), __( 'Its language is not known. Choose the language it belongs to. Until then it is not in the post.', 'qtrad' ) );
		case 'title':
			/* translators: %s: language name */
			return array( sprintf( __( 'The title in %s', 'qtrad' ), $name ), __( 'The saved original of the title is damaged. The heading of the accordion is all that is left of it.', 'qtrad' ) );
		case 'both':
			/* translators: %s: language name */
			return array( __( 'Edited in two places', 'qtrad' ), sprintf( __( 'The same text of %s was changed on top (left) and in its accordion (right). Choose the language to take the version from the accordion, or discard it to keep the one from the top.', 'qtrad' ), $name ) );
		case 'part':
			return array( __( 'Short description or text?', 'qtrad' ), __( 'It is no longer certain where the short description ends and the text begins. Choose where this passage belongs.', 'qtrad' ) );
		case 'order':
			/* translators: %s: language name */
			return array( __( 'The order was changed next to shared content', 'qtrad' ), sprintf( __( 'The accordion of %s (right) no longer has the order of before (left), and between its paragraphs stands content that all languages share. Apply the new order to this language, or discard it.', 'qtrad' ), $name ) );
		case 'new':
			/* translators: %s: language name */
			return array( __( 'New text in an accordion', 'qtrad' ), sprintf( __( '%s had no text of its own here. If you accept it, it is added at the end of that language.', 'qtrad' ), $name ) );
		case 'left':
			/* translators: %s: language name */
			return array( __( 'Text that could not be placed', 'qtrad' ), sprintf( __( 'After the edit, this text of %s has no certain place and was not taken over.', 'qtrad' ), $name ) );
		case 'main':
			return array( __( 'Which language is the main text?', 'qtrad' ), __( 'It is no longer known which language stands above the accordions. Choose it.', 'qtrad' ) );
		case 'unknown':
			return array( __( 'An accordion without a language', 'qtrad' ), __( 'Choose the language this accordion belongs to.', 'qtrad' ) );
		case 'twice':
			/* translators: %s: language name */
			return array( sprintf( __( '%s has two accordions', 'qtrad' ), $name ), __( 'Choose the language this one belongs to, or discard it.', 'qtrad' ) );
		case 'less':
			/* translators: %s: language name */
			return array( __( 'An accordion holds less than the main text', 'qtrad' ), sprintf( __( 'Shared pictures, forms or paragraphs only stand on top, and nobody can tell them from text that was not translated. Please check the post in %s.', 'qtrad' ), $name ) );
		case 'beside':
			/* translators: %s: language name */
			return array( __( 'An edit beside text that was moved', 'qtrad' ), sprintf( __( 'Left are the lines before, right as they were saved. Apply them to %s, or discard the edit.', 'qtrad' ), $name ) );
		case 'changed':
			return array( __( 'Saved again after the translations came back', 'qtrad' ), ! empty( $question['bare'] ) || ! empty( $question['lost'] ) ? __( 'The text on the right was saved without its languages, perhaps from an editor that had stayed open. Put the translations back (left), or keep the text as it is now, which gives up the other languages of this field.', 'qtrad' ) : __( 'The text on the right was saved right after the translations were written. Look at it before the saved original is removed.', 'qtrad' ) );
		case 'shared':
			return array( __( 'A part shared by all languages was changed', 'qtrad' ), __( 'Left is the part before, right after the edit. Apply the change to one language only, or to all of them.', 'qtrad' ) );
		case 'repeated':
			return array( __( 'A part that every language has was changed in one', 'qtrad' ), __( 'Left is the part before, right after the edit. Apply the change to one language only, or to all of them.', 'qtrad' ) );
		case 'moved':
			return array( __( 'Shared content was moved', 'qtrad' ), __( 'Left is the part before, right after the edit. Apply the change to one language only, or to all of them.', 'qtrad' ) );
	}
	return array( __( 'An edit needs a decision', 'qtrad' ), __( 'Left is the text before, right the text that was saved.', 'qtrad' ) );
}

/** The words on the button of an answer. */
function qtrad_readable_answer_words( $question, $answer ) {
	$only = 1 === count( $question['answers'] );
	switch ( $answer ) {
		case 'discard':
			if ( 'changed' === $question['reason'] ) {
				return in_array( 'restored', $question['answers'], true ) ? __( 'Keep the text as it is now', 'qtrad' ) : __( 'It is fine, close', 'qtrad' );
			}
			if ( 'removed' === $question['reason'] ) {
				return __( 'Close without removing', 'qtrad' );
			}
			if ( 'dragged' === $question['reason'] || 'slow' === $question['reason'] ) {
				return __( 'I have what I need, close this entry', 'qtrad' );
			}
			return $only ? __( 'Understood, close', 'qtrad' ) : __( 'Discard the edit', 'qtrad' );
		case 'all':
			return __( 'All languages…', 'qtrad' );
		case 'keep':
			return __( 'Keep this language', 'qtrad' );
		case 'remove':
			return __( 'Remove this language from the post', 'qtrad' );
		case 'current':
			return __( 'Keep the text as it is now', 'qtrad' );
		case 'original':
			return __( 'Put the original back', 'qtrad' );
		case 'restored':
			return __( 'Put the translations back', 'qtrad' );
		case 'post_excerpt':
			return __( 'Short description', 'qtrad' );
		case 'post_content':
			return __( 'Text', 'qtrad' );
	}
	/* translators: %s: language name */
	return in_array( 'all', $question['answers'], true ) ? sprintf( __( 'Only %s', 'qtrad' ), qtrad_language_name( $answer ) ) : qtrad_language_name( $answer );
}

/** Where a line stood or stands, in words. */
function qtrad_readable_place_name( $place ) {
	switch ( $place ) {
		case 'text':
			return __( 'the main text', 'qtrad' );
		case 'short':
			return __( 'the short description', 'qtrad' );
		case 'among':
			return __( 'the space below or between the accordions', 'qtrad' );
		case 'other':
			return __( 'an accordion without a language', 'qtrad' );
	}
	if ( ' title' === substr( $place, -6 ) ) {
		/* translators: %s: language name */
		return sprintf( __( 'the title in the accordion of %s', 'qtrad' ), qtrad_language_name( substr( $place, 0, -6 ) ) );
	}
	/* translators: %s: language name */
	return sprintf( __( 'the accordion of %s', 'qtrad' ), qtrad_language_name( $place ) );
}

/** What an entry about moved text shows: the lines in question, and both versions of each field that was kept as it was. */
function qtrad_readable_show_dragged( $id, $question ) {
	$lines = isset( $question['lines'] ) && is_array( $question['lines'] ) ? $question['lines'] : array();
	if ( $lines ) {
		echo '<h5>' . esc_html__( 'What seems to have been moved', 'qtrad' ) . '</h5><ul class="qtrad-readable-moved">';
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) || 3 !== count( $line ) ) {
				continue;
			}
			if ( $line[1] === $line[2] ) {
				/* translators: 1: a line of text, 2: where it is, for example "the accordion of Deutsch" */
				$words = sprintf( __( '"%1$s", across the border between short description and text in %2$s', 'qtrad' ), $line[0], qtrad_readable_place_name( (string) $line[1] ) );
			} else {
				/* translators: 1: a line of text, 2: where it was, 3: where it is now, for example "the main text" */
				$words = sprintf( __( '"%1$s", from %2$s to %3$s', 'qtrad' ), $line[0], qtrad_readable_place_name( (string) $line[1] ), qtrad_readable_place_name( (string) $line[2] ) );
			}
			echo '<li>' . esc_html( $words ) . '</li>';
		}
		echo '</ul>';
	}
	try {
		$rows = array_filter( qtrad_originals_rows( 'post', $id ), 'qtrad_original_is_intact' );
	} catch ( Qtrad_Readable_Stop $stop ) {
		$rows = array();
	}
	foreach ( isset( $question['fields'] ) ? (array) $question['fields'] : array() as $field ) {
		if ( ! isset( $rows[ $field ] ) || $rows[ $field ]['written'] === $rows[ $field ]['edited'] ) {
			continue;
		}
		echo '<h5>' . esc_html( qtrad_readable_field_name( $field ) ) . '</h5>';
		// First what is different, so that nobody has to look for one word in a long text.
		list( $lost, $come ) = qtrad_readable_lines_apart( $rows[ $field ]['written'], $rows[ $field ]['edited'] );
		if ( $lost || $come ) {
			echo '<div class="qtrad-readable-sides"><div><h6>' . esc_html__( 'Lines that were there before the edit', 'qtrad' ) . '</h6>';
			qtrad_readable_show_text( implode( "\n", $lost ) );
			echo '</div><div><h6>' . esc_html__( 'Lines of the edit, none of which was applied', 'qtrad' ) . '</h6>';
			qtrad_readable_show_text( implode( "\n", $come ) );
			echo '</div></div>';
		}
		echo '<div class="qtrad-readable-sides"><div><h6>' . esc_html__( 'As qTrad had written it', 'qtrad' ) . '</h6>';
		qtrad_readable_show_text( $rows[ $field ]['written'] );
		echo '</div><div><h6>' . esc_html__( 'Saved without qTrad', 'qtrad' ) . '</h6>';
		qtrad_readable_show_text( $rows[ $field ]['edited'] );
		echo '</div></div>';
	}
	global $wpdb;
	$post = get_post( $id );
	$held = false;
	if ( $post && wp_revisions_enabled( $post ) && isset( $rows['post_content'] ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Looks for the revision with exactly this text.
		$held = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND post_content = %s LIMIT 1", $id, $rows['post_content']['edited'] ) );
	}
	if ( $held && -1 === wp_revisions_to_keep( $post ) ) {
		echo '<p>' . esc_html__( 'A revision of the post holds the version saved without qTrad, and stays after this entry is closed. Open it to copy from it; do not restore it, because it has no translations.', 'qtrad' ) . '</p>';
	} elseif ( $held ) {
		echo '<p><strong>' . esc_html__( 'A revision of the post holds the version saved without qTrad for now, but this site keeps only a few revisions, so a later save can remove it. Copy what you need before you close this entry, and do not restore that revision, because it has no translations.', 'qtrad' ) . '</strong></p>';
	} else {
		echo '<p><strong>' . esc_html__( 'No revision of the post holds the version saved without qTrad, so this page is the only place that has it. Copy what you need before you close this entry.', 'qtrad' ) . '</strong></p>';
	}
}

/** The whole line around a few words that a question shows. */
function qtrad_readable_context( $stored, $question ) {
	$piece = trim( wp_strip_all_tags( '' !== trim( $question['new'] ) ? $question['new'] : $question['old'] ) );
	if ( '' === $piece || strlen( $piece ) > 60 || false !== strpos( $piece, "\n" ) || ! $stored || ! isset( $stored[ $question['field'] ] ) ) {
		return '';
	}
	foreach ( qtrad_readable_lines_apart( '', $stored[ $question['field'] ] )[1] as $line ) {
		if ( $line !== $piece && false !== strpos( $line, $piece ) ) {
			return $line;
		}
	}
	return '';
}

function qtrad_readable_question_card( $id, $stored, $question, $confirm, $after ) {
	list( $title, $hint ) = qtrad_readable_question_words( $question );
	$heading              = 'qtrad-q-' . $id . '-' . $question['key'];
	echo '<section class="qtrad-readable-question" aria-labelledby="' . esc_attr( 'qtrad-p-' . $id . ' ' . $heading ) . '">';
	echo '<h4 id="' . esc_attr( $heading ) . '">' . esc_html( $title ) . ' <span class="qtrad-readable-where">' . esc_html( qtrad_readable_field_name( $question['field'] ) ) . '</span></h4>';
	echo '<p>' . esc_html( $hint ) . '</p>';
	$lang = 1 === count( array_filter( explode( ' ', (string) $question['language'] ) ) ) ? $question['language'] : '';
	if ( '' !== trim( $question['old'] ) || '' !== trim( $question['new'] ) ) {
		echo '<div class="qtrad-readable-sides"><div><h5>' . esc_html__( 'Before', 'qtrad' ) . '</h5>';
		qtrad_readable_show_text( $question['old'], $lang );
		echo '</div><div><h5>' . esc_html__( 'Saved without qTrad', 'qtrad' ) . '</h5>';
		qtrad_readable_show_text( $question['new'], $lang );
		echo '</div></div>';
	}
	if ( 'dragged' === $question['reason'] || 'slow' === $question['reason'] ) {
		qtrad_readable_show_dragged( $id, $question );
	}
	$line = qtrad_readable_context( $stored, $question );
	if ( '' !== $line ) {
		echo '<p class="qtrad-readable-line"><strong>' . esc_html__( 'The whole line in the post now:', 'qtrad' ) . '</strong> ' . esc_html( $line ) . '</p>';
	}
	if ( $confirm ) {
		$preview = qtrad_readable_answer_preview( $id, $question['key'], 'all' );
		echo '<div class="qtrad-readable-preview" role="group" aria-label="' . esc_attr__( 'Result for each language', 'qtrad' ) . '"><h5>' . esc_html__( 'With "All languages", this changes:', 'qtrad' ) . '</h5>';
		if ( null === $preview ) {
			echo '<p>' . esc_html__( 'The result cannot be shown in advance for this post.', 'qtrad' ) . '</p>';
		} elseif ( ! $preview ) {
			echo '<p>' . esc_html__( 'No language would change.', 'qtrad' ) . '</p>';
		}
		foreach ( $preview ? $preview : array() as $field => $langs ) {
			foreach ( $langs as $code => $texts ) {
				list( $gone, $come ) = qtrad_readable_lines_apart( $texts[0], $texts[1] );
				echo '<h6>' . esc_html( qtrad_language_name( $code ) . ', ' . qtrad_readable_field_name( $field ) ) . '</h6><div class="qtrad-readable-sides"><div><h5>' . esc_html__( 'Lines that go', 'qtrad' ) . '</h5>';
				qtrad_readable_show_text( implode( "\n", $gone ), $code );
				echo '</div><div><h5>' . esc_html__( 'Lines that come', 'qtrad' ) . '</h5>';
				qtrad_readable_show_text( implode( "\n", $come ), $code );
				echo '</div></div>';
			}
		}
		echo '<div class="qtrad-readable-answers">';
		qtrad_readable_button( 'answer', __( 'Apply to all languages', 'qtrad' ), array( 'post' => $id, 'key' => $question['key'], 'answer' => 'all', 'confirm' => 1, 'after' => $after ), 'button button-primary' );
		echo '<a class="button" href="' . esc_url( qtrad_readable_page_url( array( 'after' => $after ) ) . '#qtrad-review' ) . '">' . esc_html__( 'Back to the other answers', 'qtrad' ) . '</a></div></div>';
	} else {
		echo '<div class="qtrad-readable-answers">';
		foreach ( $question['answers'] as $answer ) {
			qtrad_readable_button( 'answer', qtrad_readable_answer_words( $question, (string) $answer ), array( 'post' => $id, 'key' => $question['key'], 'answer' => $answer, 'after' => $after ), 'remove' === $answer ? 'button qtrad-readable-remove' : 'button' );
		}
		echo '</div>';
	}
	echo '</section>';
}

function qtrad_readable_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$state  = qtrad_readable_run_state();
	$report = qtrad_readable_report();
	$phase  = $state['phase'];
	$open   = qtrad_readable_available();
	$note   = get_transient( 'qtrad_readable_note_' . get_current_user_id() );
	delete_transient( 'qtrad_readable_note_' . get_current_user_id() );
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only chooses what is shown.
	$after   = isset( $_GET['after'] ) ? absint( wp_unslash( $_GET['after'] ) ) : 0;
	$confirm = isset( $_GET['confirm'] ) ? sanitize_text_field( wp_unslash( $_GET['confirm'] ) ) : '';
	$second  = ! empty( $_GET['delete'] );
	// phpcs:enable

	echo '<div class="wrap qtrad-readable"><h1>' . esc_html__( 'qTrad: readable content without the plugin', 'qtrad' ) . '</h1>';
	if ( is_array( $note ) ) {
		echo '<div class="notice notice-' . esc_attr( $note[0] ) . '" role="status"><p>' . esc_html( $note[1] ) . '</p></div>';
	}
	echo '<p id="qtrad-readable-status" class="qtrad-readable-status" role="status" aria-live="polite"></p>';

	if ( in_array( $phase, array( 'restore', 'rebuild' ), true ) ) {
		echo '<h2>' . esc_html__( 'The translations are coming back', 'qtrad' ) . '</h2>';
		echo '<p>' . esc_html__( 'Content that was made readable gets its languages back, together with the edits made meanwhile. Until a post is restored, it shows its readable version. You can leave this page; the work goes on in the background.', 'qtrad' ) . '</p>';
		echo '<p class="qtrad-readable-progress">' . esc_html( qtrad_readable_progress_text( $phase ) ) . '</p>';
		qtrad_readable_button( 'restore', __( 'Go on', 'qtrad' ), array(), 'button button-primary', 'auto' );
	}

	if ( $open && in_array( $phase, array( 'save', 'write', 'verify' ), true ) ) {
		echo '<h2>' . esc_html__( 'Making the content readable', 'qtrad' ) . '</h2>';
		echo '<p class="qtrad-readable-progress">' . esc_html( qtrad_readable_progress_text( $phase ) ) . '</p>';
		echo '<p>' . esc_html__( 'While this runs, posts that are already converted cannot be edited.', 'qtrad' ) . '</p>';
		echo '<div class="qtrad-readable-answers">';
		qtrad_readable_button( 'convert', __( 'Go on', 'qtrad' ), array(), 'button button-primary', 'auto' );
		qtrad_readable_button( 'undo', __( 'Stop and undo', 'qtrad' ), array(), 'button', 'click' );
		echo '</div>';
	}

	if ( $open && 'undo' === $phase ) {
		echo '<h2>' . esc_html__( 'Putting the originals back', 'qtrad' ) . '</h2>';
		echo '<p class="qtrad-readable-progress">' . esc_html( qtrad_readable_progress_text( $phase ) ) . '</p>';
		qtrad_readable_button( 'undo_go', __( 'Go on', 'qtrad' ), array(), 'button button-primary', 'auto' );
	}

	if ( 'ready' === $phase ) {
		qtrad_readable_page_ready( $report, $open );
	}

	if ( in_array( $phase, array( '', 'review' ), true ) && ( $state['open'] || 'review' === $phase || ( qtrad_originals_table_exists() && ( qtrad_originals_posts( false, 0, 1 ) || qtrad_readable_values_any( false ) ) ) ) ) {
		qtrad_readable_page_review( $report, $after, $confirm );
		qtrad_readable_page_delete( $second );
	} elseif ( $open && '' === $phase ) {
		qtrad_readable_page_start( $report );
	}

	if ( has_action( 'qtrad_readable_advanced' ) ) {
		echo '<details class="qtrad-readable-advanced"><summary>' . esc_html__( 'Advanced', 'qtrad' ) . '</summary>';
		/** Further tools, below the main ones. */
		do_action( 'qtrad_readable_advanced' );
		echo '</details>';
	}
	echo '</div>';
}

function qtrad_readable_skipped_list( $skipped, $count ) {
	if ( ! $count ) {
		return;
	}
	/* translators: %d: number of fields */
	echo '<details class="qtrad-readable-skipped"><summary>' . esc_html( sprintf( _n( '%d field stays as it is', '%d fields stay as they are', $count, 'qtrad' ), $count ) ) . '</summary>';
	echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Post', 'qtrad' ) . '</th><th scope="col">' . esc_html__( 'Field', 'qtrad' ) . '</th><th scope="col">' . esc_html__( 'Why', 'qtrad' ) . '</th></tr></thead><tbody>';
	foreach ( $skipped as $one ) {
		echo '<tr><td>' . ( isset( $one[3] ) && 'post' !== $one[3] ? esc_html( qtrad_readable_value_kind_name( $one[3] ) . ' ' . (int) $one[0] ) : wp_kses_post( qtrad_readable_post_link( (int) $one[0] ) ) ) . '</td><td>' . esc_html( '' === $one[1] ? ( isset( $one[3] ) && 'post' !== $one[3] ? '' : __( 'All', 'qtrad' ) ) : qtrad_readable_field_name( $one[1] ) ) . '</td><td>' . esc_html( qtrad_readable_reason( $one[2] ) ) . '</td></tr>';
	}
	echo '</tbody></table>';
	if ( $count > count( $skipped ) ) {
		/* translators: %d: number of fields */
		echo '<p>' . esc_html( sprintf( __( 'And %d more. WP-CLI lists all of them: wp qtrad readable preview', 'qtrad' ), $count - count( $skipped ) ) ) . '</p>';
	}
	echo '</details>';
}

/** Nothing is converted: the preview, and the start. */
function qtrad_readable_page_start( $report ) {
	echo '<p>' . esc_html__( 'qTrad keeps all languages of a text together, separated by markers. Without the plugin, visitors would see those markers and every language at once. Before you deactivate qTrad, this page can make the content readable: each post shows one language, with the other languages in accordions underneath. When qTrad is activated again, the original texts come back together with the edits made meanwhile.', 'qtrad' ) . '</p>';
	echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'This has to be done before qTrad is turned off.', 'qtrad' ) . '</strong> ' . esc_html__( 'If the plugin is deleted by FTP, switched off by an error, or deactivated without this step, the markers show. No text is lost then, and activating qTrad again repairs the display.', 'qtrad' ) . '</p></div>';

	echo '<h2>' . esc_html__( '1. Preview', 'qtrad' ) . '</h2>';
	$preview = isset( $report['preview'] ) ? $report['preview'] : null;
	if ( ! $preview ) {
		echo '<p>' . esc_html__( 'The preview counts what would change. It changes nothing.', 'qtrad' ) . '</p>';
		qtrad_readable_button( 'preview', __( 'Preview', 'qtrad' ), array( 'again' => 1 ), 'button button-primary', 'click' );
		return;
	}
	if ( empty( $preview['done'] ) ) {
		echo '<p class="qtrad-readable-progress">' . esc_html( qtrad_readable_progress_text( 'preview' ) ) . '</p>';
		qtrad_readable_button( 'preview', __( 'Go on with the preview', 'qtrad' ), array(), 'button button-primary', 'auto' );
		return;
	}
	/* translators: 1: number of posts, 2: number of fields */
	echo '<p>' . esc_html( sprintf( __( '%1$d posts would change. In all, %2$d texts: titles, excerpts and contents of posts, names of terms, custom fields, options and menu items.', 'qtrad' ), $preview['posts'], $preview['fields'] ) ) . '</p><ul class="ul-disc">';
	foreach ( $preview['accordions'] as $lang => $count ) {
		/* translators: 1: language name, 2: number of posts */
		echo '<li>' . esc_html( sprintf( __( '%1$s: an accordion in %2$d posts.', 'qtrad' ), qtrad_language_name( $lang ), $count ) ) . '</li>';
	}
	foreach ( $preview['disabled'] as $lang => $count ) {
		/* translators: 1: language code, 2: number of posts */
		echo '<li>' . esc_html( sprintf( __( '%1$s is not an enabled language: its text in %2$d posts would not be shown. It is kept and comes back with the rest.', 'qtrad' ), $lang, $count ) ) . '</li>';
	}
	echo '</ul>';
	qtrad_readable_skipped_list( $preview['skipped'], $preview['skipped_count'] );
	if ( ! empty( $preview['unchanged'] ) ) {
		echo '<h3>' . esc_html__( 'Not changed', 'qtrad' ) . '</h3><ul class="ul-disc">';
		foreach ( $preview['unchanged'] as $entry ) {
			echo '<li>' . esc_html( qtrad_readable_unchanged_words( $entry ) ) . '</li>';
		}
		echo '</ul>';
	}
	echo '<ul class="ul-disc"><li>' . esc_html__( 'Addresses with a language, such as /de/…, and translated slugs stop working without qTrad. The slugs stay stored.', 'qtrad' ) . '</li>';
	echo '<li>' . esc_html__( 'Lists, menus and search results show titles in one language only.', 'qtrad' ) . '</li>';
	echo '<li>' . esc_html__( 'Titles and excerpts of the other languages that have no accordion are kept in a table of their own and come back with qTrad.', 'qtrad' ) . '</li></ul>';
	$example = $preview['example'] ? qtrad_readable_stored_post( $preview['example'] ) : null;
	if ( $example ) {
		$result = qtrad_readable_post( $example );
		echo '<details class="qtrad-readable-example"><summary>' . esc_html__( 'An example: how one post would look', 'qtrad' ) . '</summary>';
		echo '<h3>' . esc_html( isset( $result['fields']['post_title'] ) ? $result['fields']['post_title']['value'] : $example['post_title'] ) . '</h3>';
		echo '<div class="qtrad-readable-sample">' . wp_kses_post( isset( $result['fields']['post_content'] ) ? $result['fields']['post_content']['value'] : $example['post_content'] ) . '</div></details>';
	}
	qtrad_readable_button( 'preview', __( 'Preview again', 'qtrad' ), array( 'again' => 1 ), 'button', 'click' );

	echo '<h2>' . esc_html__( '2. Make the content readable', 'qtrad' ) . '</h2>';
	if ( ! $preview['posts'] && ! $preview['fields'] ) {
		echo '<p>' . esc_html__( 'There is nothing to convert.', 'qtrad' ) . '</p>';
		return;
	}
	echo '<p>' . esc_html__( 'First all originals are saved and checked, then the readable versions are written. Modified dates stay as they are. You can undo it as long as qTrad is active.', 'qtrad' ) . '</p>';
	echo '<form method="post" class="qtrad-readable-form" action="' . esc_url( qtrad_readable_page_url() ) . '" data-qtrad-run="click">';
	wp_nonce_field( 'qtrad_readable', '_wpnonce', false );
	echo '<input type="hidden" name="op" value="start" />';
	echo '<p><label for="qtrad-readable-label">' . esc_html__( 'Heading above the accordions', 'qtrad' ) . '</label><br /><input type="text" class="regular-text" id="qtrad-readable-label" name="label" value="" placeholder="' . esc_attr__( 'Other languages', 'qtrad' ) . '" aria-describedby="qtrad-readable-label-hint" /><br /><span class="description" id="qtrad-readable-label-hint">' . esc_html__( 'Leave empty for "Other languages". Write it in the default language of the site.', 'qtrad' ) . '</span></p>';
	echo '<button type="submit" class="button button-primary">' . esc_html__( 'Make the content readable', 'qtrad' ) . '</button></form>';
}

/** Converted, qTrad still on. */
function qtrad_readable_page_ready( $report, $open ) {
	$figures = isset( $report['convert'] ) ? $report['convert'] : array();
	$left = isset( $figures['left_count'] ) ? (int) $figures['left_count'] : 0;
	echo '<h2>' . esc_html( $left ? __( 'The content is readable without qTrad, except for what is listed here', 'qtrad' ) : __( 'The content is readable without qTrad', 'qtrad' ) ) . '</h2>';
	/* translators: %d: number of posts, terms, custom fields and options */
	echo '<p>' . esc_html( sprintf( __( '%d posts, terms, custom fields and options have their readable version.', 'qtrad' ), isset( $figures['write'] ) ? $figures['write'] : 0 ) ) . '</p>';
	if ( $left ) {
		/* translators: %d: number of posts, terms, custom fields and options */
		echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( _n( '%d text still contains language markers. Either it is in the list of fields that stay as they are, with the reason, or it was saved with its languages after the run had passed it. To convert those, undo and run again.', '%d texts still contain language markers. Either they are in the list of fields that stay as they are, with the reasons, or they were saved with their languages after the run had passed them. To convert those, undo and run again.', $left, 'qtrad' ), $left ) ) . '</p></div><ul class="ul-disc">';
		foreach ( $figures['left'] as $one ) {
			echo '<li>' . ( is_array( $one ) ? esc_html( qtrad_readable_value_kind_name( (string) $one[1] ) . ' ' . (int) $one[0] ) : wp_kses_post( qtrad_readable_post_link( (int) $one ) ) ) . '</li>';
		}
		echo '</ul>';
		if ( $left > count( $figures['left'] ) ) {
			/* translators: %d: number of posts, terms, custom fields and options */
			echo '<p>' . esc_html( sprintf( __( 'And %d more.', 'qtrad' ), $left - count( $figures['left'] ) ) ) . '</p>';
		}
	} else {
		echo '<p>' . esc_html__( 'No language markers are left in what was converted.', 'qtrad' ) . '</p>';
	}
	qtrad_readable_skipped_list( isset( $figures['skipped'] ) ? $figures['skipped'] : array(), isset( $figures['skipped_count'] ) ? (int) $figures['skipped_count'] : 0 );
	echo '<p>' . esc_html__( 'qTrad is still active, so visitors see the site as before except for the converted posts, which cannot be edited now. Deactivate qTrad to finish, or undo the conversion.', 'qtrad' ) . '</p>';
	echo '<div class="qtrad-readable-answers">';
	$plugin = plugin_basename( QTRAD_FILE );
	if ( current_user_can( 'deactivate_plugin', $plugin ) ) {
		echo '<a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'plugins.php?action=deactivate&plugin=' . rawurlencode( $plugin ) ), 'deactivate-plugin_' . $plugin ) ) . '">' . esc_html__( 'Deactivate qTrad', 'qtrad' ) . '</a>';
	}
	if ( $open ) {
		qtrad_readable_button( 'undo', __( 'Undo', 'qtrad' ), array(), 'button', 'click' );
	} else {
		qtrad_readable_button( 'restore', __( 'Bring the translations back', 'qtrad' ), array(), 'button', 'click' );
	}
	echo '</div>';
}

/** The languages are back: what somebody has to decide, and what could not be restored. */
function qtrad_readable_page_review( $report, $after, $confirm ) {
	$figures = isset( $report['restore'] ) ? $report['restore'] : array();
	$done    = ( isset( $figures['restore'] ) ? $figures['restore'] : 0 ) + ( isset( $figures['rebuild'] ) ? $figures['rebuild'] : 0 );
	echo '<h2 id="qtrad-review">' . esc_html__( 'Edits that need your decision', 'qtrad' ) . '</h2>';
	if ( $figures ) {
		/* translators: %d: number of posts */
		echo '<p>' . esc_html( sprintf( __( 'The translations of %d posts, terms, custom fields and options are back.', 'qtrad' ), $done ) ) . '</p>';
	}
	echo '<p>' . esc_html__( 'Where an edit made without qTrad could belong to more than one language, nothing is guessed. The translations are as they were before, and the edit waits here. These entries never close by themselves.', 'qtrad' ) . '</p>';
	$ids   = qtrad_originals_posts( array( 'review', 'answering' ), $after, 10 );
	$shown = 0;
	foreach ( $ids ? $ids : array() as $id ) {
		$questions = qtrad_readable_questions( $id );
		$questions = array_values( array_filter( $questions ? $questions : array(), function ( $question ) { return '' === $question['answer']; } ) );
		if ( ! $questions ) {
			continue;
		}
		$stored = qtrad_readable_stored_post( $id );
		echo '<article class="qtrad-readable-post"><h3 id="' . esc_attr( 'qtrad-p-' . $id ) . '">' . wp_kses_post( qtrad_readable_post_link( $id ) ) . '</h3>';
		foreach ( $questions as $question ) {
			qtrad_readable_question_card( $id, $stored, $question, $confirm === $id . ':' . $question['key'], $after );
			++$shown;
		}
		echo '</article>';
	}
	$shown += $after ? 0 : qtrad_readable_page_values_review();
	if ( ! $shown && ! $after ) {
		echo '<p><strong>' . esc_html__( 'Nothing is open.', 'qtrad' ) . '</strong></p>';
	}
	if ( $ids && 10 === count( $ids ) ) {
		echo '<p><a class="button" href="' . esc_url( qtrad_readable_page_url( array( 'after' => end( $ids ) ) ) . '#qtrad-review' ) . '">' . esc_html__( 'Next posts', 'qtrad' ) . '</a></p>';
	} elseif ( $after ) {
		echo '<p><a class="button" href="' . esc_url( qtrad_readable_page_url() . '#qtrad-review' ) . '">' . esc_html__( 'Back to the first posts', 'qtrad' ) . '</a></p>';
	}

	$skipped = array_values( array_filter( isset( $figures['skipped'] ) ? $figures['skipped'] : array(), function ( $one ) { return 'unmarked' !== $one[2]; } ) );
	if ( $skipped ) {
		echo '<h2>' . esc_html__( 'Needs a look', 'qtrad' ) . '</h2><p>' . esc_html__( 'These posts could not be restored in the last run. Their saved originals are kept.', 'qtrad' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Post', 'qtrad' ) . '</th><th scope="col">' . esc_html__( 'Field', 'qtrad' ) . '</th><th scope="col">' . esc_html__( 'Why', 'qtrad' ) . '</th><th scope="col">' . esc_html__( 'What you can do', 'qtrad' ) . '</th></tr></thead><tbody>';
		foreach ( $skipped as $one ) {
			echo '<tr><td>' . ( isset( $one[3] ) && 'post' !== $one[3] ? esc_html( qtrad_readable_value_kind_name( $one[3] ) . ' ' . (int) $one[0] ) : wp_kses_post( qtrad_readable_post_link( (int) $one[0] ) ) ) . '</td><td>' . esc_html( '' === $one[1] ? ( isset( $one[3] ) && 'post' !== $one[3] ? '' : __( 'All', 'qtrad' ) ) : qtrad_readable_field_name( $one[1] ) ) . '</td><td>' . esc_html( qtrad_readable_reason( $one[2] ) ) . '</td><td>';
			if ( 'post' === $one[3] && 'other' === $one[2] ) {
				qtrad_readable_button( 'same', __( 'It is the same post: restore it', 'qtrad' ), array( 'post' => $one[0] ) );
				qtrad_readable_button( 'not_same', __( 'It is another post: remove the old originals', 'qtrad' ), array( 'post' => $one[0] ), 'button qtrad-readable-remove' );
			} elseif ( 'post' === $one[3] && 'damaged' === $one[2] ) {
				qtrad_readable_button( 'rebuild', __( 'Rebuild from the accordions (gives up the damaged original)', 'qtrad' ), array( 'post' => $one[0] ) );
			} else {
				echo esc_html__( 'Run the check again.', 'qtrad' );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}
	echo '<p>';
	qtrad_readable_button( 'restore', __( 'Check everything again', 'qtrad' ), array(), 'button', 'click' );
	echo '</p>';
}

/** Removing the copies, in two steps. */
function qtrad_readable_page_delete( $second ) {
	$count = qtrad_originals_count();
	echo '<h2 id="qtrad-delete">' . esc_html__( 'Saved originals', 'qtrad' ) . '</h2>';
	if ( ! $count ) {
		echo '<p>' . esc_html( qtrad_readable_say( 'database' ) ) . '</p>';
		return;
	}
	$needed = $count['waiting'] + $count['questions'] + $count['damaged'];
	echo '<ul class="ul-disc">';
	/* translators: %d: number of fields */
	echo '<li>' . esc_html( sprintf( _n( '%d field is not restored yet.', '%d fields are not restored yet.', $count['waiting'], 'qtrad' ), $count['waiting'] ) ) . '</li>';
	/* translators: %d: number of entries */
	echo '<li>' . esc_html( sprintf( _n( '%d entry waits for a decision.', '%d entries wait for a decision.', $count['questions'], 'qtrad' ), $count['questions'] ) ) . '</li>';
	/* translators: %d: number of fields */
	echo '<li>' . esc_html( sprintf( _n( '%d saved original is damaged.', '%d saved originals are damaged.', $count['damaged'], 'qtrad' ), $count['damaged'] ) ) . '</li>';
	/* translators: %d: number of fields */
	echo '<li>' . esc_html( sprintf( _n( '%d saved original is no longer needed.', '%d saved originals are no longer needed.', $count['other'], 'qtrad' ), $count['other'] ) ) . '</li>';
	echo '</ul>';
	if ( $count['other'] ) {
		qtrad_readable_button( 'delete', __( 'Delete the originals that are no longer needed', 'qtrad' ) );
	}
	if ( ! $needed ) {
		return;
	}
	if ( ! $second ) {
		echo '<p><a class="button" href="' . esc_url( qtrad_readable_page_url( array( 'delete' => 1 ) ) . '#qtrad-delete' ) . '">' . esc_html__( 'Delete all originals…', 'qtrad' ) . '</a></p>';
		return;
	}
	echo '<form method="post" class="qtrad-readable-form qtrad-readable-danger" action="' . esc_url( qtrad_readable_page_url() ) . '">';
	wp_nonce_field( 'qtrad_readable_delete_all', '_wpnonce', false );
	echo '<input type="hidden" name="op" value="delete_all" />';
	echo '<p><strong>' . esc_html__( 'The originals listed above may be the only copy of translations.', 'qtrad' ) . '</strong> ' . esc_html__( 'Deleting them cannot be undone. The posts stay as they are now.', 'qtrad' ) . '</p>';
	/* translators: %d: number of fields and entries */
	echo '<p><label><input type="checkbox" name="confirm" value="1" required /> ' . esc_html( sprintf( __( 'I understand that the translations of %d fields and entries can be lost.', 'qtrad' ), $needed ) ) . '</label></p>';
	echo '<button type="submit" class="button qtrad-readable-remove">' . esc_html__( 'Delete all originals for good', 'qtrad' ) . '</button> <a class="button" href="' . esc_url( qtrad_readable_page_url() ) . '">' . esc_html__( 'Cancel', 'qtrad' ) . '</a></form>';
}

/**
 * The open questions about single values: terms, custom fields, options and menu items.
 *
 * @return int How many are shown.
 */
function qtrad_readable_page_values_review() {
	$list = qtrad_readable_values_review( 20 );
	foreach ( $list ? $list : array() as $one ) {
		$question = $one['question'];
		$heading  = 'qtrad-v-' . $one['kind'] . '-' . $one['id'];
		echo '<article class="qtrad-readable-post"><section class="qtrad-readable-question" aria-labelledby="' . esc_attr( $heading ) . '">';
		echo '<h3 id="' . esc_attr( $heading ) . '">' . esc_html( qtrad_readable_value_kind_name( $one['kind'] ) . ( '' === $one['name'] ? ' ' . $one['id'] : ': ' . $one['name'] ) ) . '</h3>';
		if ( 'marked' === $question['reason'] ) {
			echo '<p>' . esc_html__( 'This value was saved with language markers while qTrad was off, by an import for example. It was left as it is. The original from before is kept here.', 'qtrad' ) . '</p>';
			$labels = array( __( 'Stored now', 'qtrad' ), __( 'Original', 'qtrad' ), __( 'Put the original back', 'qtrad' ), __( 'Keep what is stored now', 'qtrad' ) );
		} else {
			echo '<p>' . esc_html__( 'This value was edited without qTrad in a way that does not show which of its texts was changed. The original with all languages is back. The edited value is kept here.', 'qtrad' ) . '</p>';
			$labels = array( __( 'Stored now, with all languages', 'qtrad' ), __( 'Saved without qTrad', 'qtrad' ), __( 'Use the edited value, in one language only', 'qtrad' ), __( 'Keep the original', 'qtrad' ) );
		}
		echo '<div class="qtrad-readable-sides"><div><h4>' . esc_html( $labels[0] ) . '</h4><pre class="qtrad-readable-value">' . esc_html( $question['old'] ) . '</pre></div>';
		echo '<div><h4>' . esc_html( $labels[1] ) . '</h4><pre class="qtrad-readable-value">' . esc_html( $question['new'] ) . '</pre></div></div>';
		echo '<div class="qtrad-readable-answers">';
		$fields = array( 'kind' => $one['kind'], 'post' => $one['id'], 'key' => $question['key'] );
		qtrad_readable_button( 'answer', $labels[3], $fields + array( 'answer' => 'discard' ), 'button button-primary' );
		qtrad_readable_button( 'answer', $labels[2], $fields + array( 'answer' => 'replace' ), 'button' );
		echo '</div></section></article>';
	}
	return $list ? count( $list ) : 0;
}

