<?php
/**
 * Literal shortcode delimiters in widget HTML.
 *
 * @package jeg-kit
 */

namespace Jeg\Elementor_Kit\Elements\Views;

/**
 * Transform trusted template HTML without reserializing tags or executable code.
 *
 * This is not a sanitizer or a general DOM parser. Templates must already escape
 * visitor data for its context. In particular, trusted script/style source is not
 * an HTML literal context: extensions must use JavaScript/CSS escaping there.
 * Uses PHP string operations available on the plugin's supported PHP/WP versions.
 */
class Shortcode_Output {
	/** @param string $value Contextually escaped literal output. @return string */
	public static function literal( $value ) {
		return str_replace( array( '[', ']', '&#91;', '&#93;' ), array( '&#x5B;', '&#x5D;', '&#x5B;', '&#x5D;' ), $value );
	}

	/**
	 * Protect HTML literals, retaining raw-text contents byte for byte.
	 *
	 * A quote-aware lexical walk retains original markup, including custom form
	 * attributes. SCRIPT uses HTML's escaped/double-escaped end-tag rules; TITLE
	 * and TEXTAREA are entity-decoding text rather than executable raw text.
	 *
	 * @param string $html Trusted rendered template HTML, not unescaped input.
	 * @return string
	 */
	public static function html( $html ) {
		$output = '';
		$length = strlen( $html );
		$at     = 0;
		while ( $at < $length ) {
			$open = strpos( $html, '<', $at );
			if ( false === $open ) {
				$output .= self::literal( substr( $html, $at ) );
				break;
			}
			$output .= self::literal( substr( $html, $at, $open - $at ) );
			if ( '<!--' === substr( $html, $open, 4 ) ) {
				if ( '<!-->' === substr( $html, $open, 5 ) ) {
					$end = $open + 5;
				} elseif ( '<!--->' === substr( $html, $open, 6 ) ) {
					$end = $open + 6;
				} else {
					$close = strpos( $html, '-->', $open + 4 );
					$bang  = strpos( $html, '--!>', $open + 4 );
					$end   = false === $close ? $length : $close + 3;
					if ( false !== $bang && $bang + 4 < $end ) {
						$end = $bang + 4;
					}
				}
				$output .= self::literal( substr( $html, $open, $end - $open ) );
				$at = $end;
				continue;
			}
			$name_at = $open + 1;
			$closing = isset( $html[ $name_at ] ) && '/' === $html[ $name_at ];
			if ( $closing ) {
				++$name_at;
			}
			$name_length = strcspn( $html, " \t\n\r\f/>", $name_at );
			if ( 0 === $name_length || 0 === strspn( $html, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', $name_at, 1 ) ) {
				$output .= '<';
				$at = $open + 1;
				continue;
			}
			$name = strtolower( substr( $html, $name_at, $name_length ) );
			$end  = self::tag_end( $html, $name_at + $name_length );
			$output .= self::tag( substr( $html, $open, $end - $open ) );
			$at = $end;
			if ( $closing || $at >= $length ) {
				continue;
			}
			if ( 'plaintext' === $name ) {
				$output .= substr( $html, $at );
				break;
			}
			$raw = in_array( $name, array( 'script', 'style', 'iframe', 'noembed', 'noframes', 'xmp' ), true );
			if ( ! $raw && ! in_array( $name, array( 'textarea', 'title' ), true ) ) {
				continue;
			}
			$close = self::text_end( $html, $at, $name );
			$text  = substr( $html, $at, $close - $at );
			$output .= $raw ? $text : self::literal( $text );
			$at = $close;
		}
		return $output;
	}


	/** @param string $tag Original tag markup. @return string Protected values. */
	private static function tag( $tag ) {
		$output = '';
		$at = 0;
		$length = strlen( $tag );
		while ( $at < $length ) {
			$equal = strpos( $tag, '=', $at );
			if ( false === $equal ) {
				$output .= substr( $tag, $at );
				break;
			}
			$start = $equal + 1;
			$start += strspn( $tag, " \t\n\r\f", $start );
			$output .= substr( $tag, $at, $start - $at );
			if ( $start >= $length ) {
				break;
			}
			$quote = $tag[ $start ];
			if ( '"' === $quote || "'" === $quote ) {
				$output .= $quote;
				++$start;
				$end = strpos( $tag, $quote, $start );
				if ( false === $end ) {
					$end = $length;
				}
				$output .= self::literal( substr( $tag, $start, $end - $start ) );
				$at = $end;
				if ( $at < $length ) {
					$output .= $quote;
					++$at;
				}
			} else {
				$end = $start + strcspn( $tag, " \t\n\r\f>", $start );
				$output .= self::literal( substr( $tag, $start, $end - $start ) );
				$at = $end;
			}
		}
		return $output;
	}

	/** @param string $html HTML. @param int $at Start. @return int End offset. */
	private static function tag_end( $html, $at ) {
		$length = strlen( $html );
		$quote  = null;
		for ( ; $at < $length; ++$at ) {
			$char = $html[ $at ];
			if ( null !== $quote ) {
				if ( $char === $quote ) {
					$quote = null;
				}
			} elseif ( '"' === $char || "'" === $char ) {
				$quote = $char;
			} elseif ( '>' === $char ) {
				return $at + 1;
			}
		}
		return $length;
	}

	/**
	 * Find an appropriate raw/RCDATA end tag without interpreting its contents.
	 * SCRIPT transitions follow the HTML states also used by WP's Tag Processor
	 * (skip_script_data): normal, escaped after <!--, and double-escaped.
	 *
	 * @param string $html HTML.
	 * @param int    $at Data start.
	 * @param string $name Element name.
	 * @return int Closing tag start, or input length if unclosed.
	 */
	private static function text_end( $html, $at, $name ) {
		$length = strlen( $html );
		$state  = 'normal';
		while ( $at < $length ) {
			if ( 'script' === $name && '-->' === substr( $html, $at, 3 ) ) {
				$state = 'normal';
				$at += 3;
				continue;
			}
			if ( 'script' === $name && 'normal' === $state && '<!--' === substr( $html, $at, 4 ) ) {
				$at += 4;
				$at += strspn( $html, '-', $at );
				$state = isset( $html[ $at ] ) && '>' === $html[ $at ] ? 'normal' : 'escaped';
				continue;
			}
			if ( '<' !== $html[ $at ] ) {
				++$at;
				continue;
			}
			$closing = isset( $html[ $at + 1 ] ) && '/' === $html[ $at + 1 ];
			$start   = $at + ( $closing ? 2 : 1 );
			$end     = $start + strlen( $name );
			$matches = $end < $length && 0 === substr_compare( $html, $name, $start, strlen( $name ), true ) && false !== strpos( " \t\n\r\f/>", $html[ $end ] );
			if ( ! $matches ) {
				++$at;
				continue;
			}
			if ( 'script' === $name && 'double' === $state && $closing ) {
				$state = 'escaped';
			} elseif ( $closing ) {
				return $at;
			} elseif ( 'script' === $name && 'escaped' === $state ) {
				$state = 'double';
			}
			$at = $end;
		}
		return $length;
	}
}
