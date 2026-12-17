<?php
/**
 * Keeps order-derived output from being executed as shortcodes.
 *
 * @package WC_Custom_Thank_You
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'WCCTY_Shortcode_Guard', false ) ) {
	return;
}

/**
 * Neutralizes shortcode syntax in rendered confirmation markup.
 *
 * Customers control most of what the confirmation prints (names, addresses, phone,
 * order note), and checkout sanitization and esc_html() both leave square brackets
 * alone. Blocks and Elementor widgets render at `the_content` priority 9, so core's
 * do_shortcode() pass at priority 11 would otherwise run any shortcode a guest typed
 * into a checkout field.
 */
final class WCCTY_Shortcode_Guard {

	/**
	 * Opening script or style tag. Quotes only delimit a value directly after "=".
	 *
	 * @var string
	 */
	const RAW_TEXT_TAG = '~<(script|style)(?=[\s/>])(?:[^>=]++|=\s*+(?:"[^"]*+"|\'[^\']*+\')?+)*+>~i';

	/**
	 * JavaScript words that stop being valid when written with an escape.
	 *
	 * @var string[]
	 */
	const JS_RESERVED_WORDS = array( 'async', 'await', 'class', 'delete', 'false', 'function', 'import', 'new', 'null', 'super', 'this', 'true', 'typeof', 'void', 'yield' );

	/**
	 * Neutralize shortcode syntax in rendered HTML. Browsers display the result unchanged.
	 *
	 * Brackets become *hexadecimal* entities on purpose. The decimal form is not safe:
	 * do_shortcode() ends by turning `&#91;` back into `[`, so the next pass (Elementor
	 * nests them) would execute it, and kses rewrites `&#091;` to `&#91;`. Decimal
	 * entities already in the markup, which a customer can type, are converted too.
	 *
	 * Browsers do not decode entities inside script and style elements, so those are
	 * handled separately. Apply this to finished markup, after any kses call.
	 *
	 * @param string $html Rendered HTML.
	 * @return string
	 */
	public static function neutralize( $html ) {
		$html   = (string) $html;
		$output = '';
		$offset = 0;

		while ( preg_match( self::RAW_TEXT_TAG, $html, $tag, PREG_OFFSET_CAPTURE, $offset ) ) {
			$body_start = $tag[0][1] + strlen( $tag[0][0] );

			// An unclosed element is encoded as markup, along with everything after it.
			if ( ! preg_match( '~</' . $tag[1][0] . '[\s/>]~i', $html, $end, PREG_OFFSET_CAPTURE, $body_start ) ) {
				break;
			}

			$body_end = $end[0][1];
			$output  .= self::encode_brackets( substr( $html, $offset, $body_start - $offset ) );
			$output  .= self::neutralize_raw_text( substr( $html, $body_start, $body_end - $body_start ), $tag[0][0] );
			$offset   = $body_end;
		}

		return $output . self::encode_brackets( substr( $html, $offset ) );
	}

	/**
	 * Replace literal and decimal-entity square brackets with hexadecimal entities.
	 *
	 * @param string $html HTML fragment.
	 * @return string
	 */
	private static function encode_brackets( $html ) {
		$html = str_replace( array( '[', ']' ), array( '&#x5B;', '&#x5D;' ), $html );

		return (string) preg_replace( array( '/&#0*+91;/', '/&#0*+93;/' ), array( '&#x5B;', '&#x5D;' ), $html );
	}

	/**
	 * Neutralize registered shortcodes inside a script or style element.
	 *
	 * The first letter of the shortcode name is written as an escape sequence, which
	 * WordPress does not recognize as a shortcode but JavaScript, JSON and CSS read as
	 * the same letter, so the code and its data keep their exact meaning.
	 *
	 * @param string $text     Contents of the element.
	 * @param string $open_tag Opening tag of the element.
	 * @return string
	 */
	private static function neutralize_raw_text( $text, $open_tag ) {
		global $shortcode_tags;

		if ( empty( $shortcode_tags ) || ! is_array( $shortcode_tags ) ) {
			return $text;
		}

		$names = array();
		foreach ( array_keys( $shortcode_tags ) as $name ) {
			$names[] = preg_quote( (string) $name, '~' );
		}

		$is_css = 0 === stripos( $open_tag, '<style' );
		$is_js  = ! $is_css && self::is_javascript( $open_tag );

		// Decimal entities count as brackets because do_shortcode() decodes them, even here.
		$guarded = preg_replace_callback(
			'~(\[|&#0*+91;)(/?)(' . implode( '|', $names ) . ')(?![\w-])~',
			static function ( $matches ) use ( $is_css, $is_js ) {
				list( , $bracket, $slash, $name ) = $matches;

				if ( $is_css && preg_match( '/^\w/', $name ) ) {
					// The trailing space ends the escape and is not part of the value.
					$name = sprintf( '\\%06x ', ord( $name[0] ) ) . substr( $name, 1 );
				} elseif ( $is_js && preg_match( '/^[a-z_]/i', $name ) && ! in_array( $name, self::JS_RESERVED_WORDS, true ) ) {
					$name = sprintf( '\\u%04x', ord( $name[0] ) ) . substr( $name, 1 );
				} else {
					// No equivalent escape exists. Whitespace also stops the shortcode.
					$bracket .= ' ';
				}

				return $bracket . $slash . $name;
			},
			$text
		);

		// On a PCRE failure, fail closed.
		return null === $guarded ? self::encode_brackets( $text ) : $guarded;
	}

	/**
	 * Whether a script tag holds JavaScript or JSON, rather than, say, an HTML template.
	 *
	 * @param string $open_tag Opening script tag.
	 * @return bool
	 */
	private static function is_javascript( $open_tag ) {
		if ( ! preg_match( '~\stype\s*=\s*["\']?([^"\'\s>]*)~i', $open_tag, $type ) || '' === $type[1] ) {
			return true;
		}

		return 1 === preg_match( '~javascript|ecmascript|json|^(?:module|importmap|speculationrules)$~i', $type[1] );
	}
}
