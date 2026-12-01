<?php
/**
 * Block parser for LearnDash certificates: the stored content is read in the
 * current language before its blocks are parsed.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Qtrad_LearnDash_Block_Parser extends WP_Block_Parser {
	/**
	 * Parses a document in the current language.
	 *
	 * @param string $document Stored content.
	 * @return array[] Parsed blocks.
	 */
	public function parse( $document ) {
		return parent::parse( qtrad_ld_text( $document ) );
	}
}
