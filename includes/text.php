<?php
/**
 * Plain-text helpers for outbound payloads.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decode HTML entities in a stored WordPress text value, once.
 *
 * WordPress stores product titles, term names and the site name with HTML
 * entities ("Rick &amp; Morty"). Vouchbase receives plain text instead
 * (0.9.7, D-S211-1): one html_entity_decode pass (ENT_QUOTES | ENT_HTML5,
 * UTF-8), then C0/C1 control characters removed so a decoded numeric
 * reference such as &#1; never reaches the server. Tab, newline and carriage
 * return are control characters too and are removed (single-line fields).
 * One pass only: a merchant-typed literal "&amp;amp;" decodes to "&amp;".
 *
 * Applied to line-item product_name, line-item brand and branding site_name
 * only. Decoded "<" is inert downstream (JSON transport; the server escapes
 * its own output).
 *
 * @param mixed $value Raw stored value.
 * @return string
 */
function vouchbase_decode_text( $value ) {
	$decoded = html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

	// C0 (U+0000–U+001F), DEL (U+007F) and C1 (U+0080–U+009F).
	$clean = preg_replace( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', '', $decoded );
	if ( is_string( $clean ) ) {
		return $clean;
	}

	// The /u pattern fails on invalid UTF-8: strip C0 and DEL bytewise (C1 is
	// left alone there — as bytes it would cut multi-byte sequences).
	return (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $decoded );
}
