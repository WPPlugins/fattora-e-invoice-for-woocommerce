<?php
/**
 * JSON reader/writer that keeps number literals exactly as written.
 *
 * ETA requires the hashed document text to contain numbers exactly as they were
 * submitted ("0.0" must not become "0"). PHP's json_decode turns every number
 * into a float or int, so this class parses JSON itself and keeps the raw text
 * of each number.
 *
 * @package ETA_EW
 */

defined( 'ABSPATH' ) || exit;

/**
 * A number exactly as it appeared in the source JSON.
 */
class ETA_EW_Json_Number {

	/**
	 * Raw literal, for example "947.0".
	 *
	 * @var string
	 */
	public $raw;

	/**
	 * Constructor.
	 *
	 * @param string $raw Raw literal.
	 */
	public function __construct( $raw ) {
		$this->raw = (string) $raw;
	}
}

/**
 * Minimal JSON parser and writer.
 */
class ETA_EW_Json {

	/**
	 * Parse a JSON string.
	 *
	 * @param string $json JSON text.
	 * @return mixed
	 * @throws InvalidArgumentException When the JSON is not valid.
	 */
	public static function decode( $json ) {
		$pos = 0;
		$len = strlen( $json );
		$out = self::parse_value( $json, $pos, $len );
		self::skip_ws( $json, $pos, $len );
		if ( $pos !== $len ) {
			throw new InvalidArgumentException( 'Unexpected trailing characters in JSON.' );
		}
		return $out;
	}

	/**
	 * Encode a value, writing ETA_EW_Json_Number objects as raw literals.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function encode( $value ) {
		if ( $value instanceof ETA_EW_Json_Number ) {
			return $value->raw;
		}
		if ( is_null( $value ) ) {
			return 'null';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return self::format_number( $value );
		}
		if ( is_string( $value ) ) {
			return json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		if ( is_array( $value ) ) {
			$is_list = ( array_keys( $value ) === range( 0, count( $value ) - 1 ) );
			$parts   = array();
			if ( $is_list ) {
				foreach ( $value as $item ) {
					$parts[] = self::encode( $item );
				}
				return '[' . implode( ',', $parts ) . ']';
			}
			foreach ( $value as $key => $item ) {
				$parts[] = json_encode( (string) $key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ':' . self::encode( $item );
			}
			return '{' . implode( ',', $parts ) . '}';
		}
		return 'null';
	}

	/**
	 * Format a PHP number the way the ETA examples do (no exponent, up to 5 dp).
	 *
	 * @param int|float $value Number.
	 * @return string
	 */
	public static function format_number( $value ) {
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		$formatted = rtrim( rtrim( sprintf( '%.5F', $value ), '0' ), '.' );
		if ( '' === $formatted || '-0' === $formatted ) {
			$formatted = '0';
		}
		return $formatted;
	}

	/**
	 * Parse one value.
	 *
	 * @param string $json JSON text.
	 * @param int    $pos  Cursor.
	 * @param int    $len  Length.
	 * @return mixed
	 * @throws InvalidArgumentException On invalid JSON.
	 */
	private static function parse_value( $json, &$pos, $len ) {
		self::skip_ws( $json, $pos, $len );
		if ( $pos >= $len ) {
			throw new InvalidArgumentException( 'Unexpected end of JSON.' );
		}
		$char = $json[ $pos ];
		if ( '{' === $char ) {
			return self::parse_object( $json, $pos, $len );
		}
		if ( '[' === $char ) {
			return self::parse_array( $json, $pos, $len );
		}
		if ( '"' === $char ) {
			return self::parse_string( $json, $pos, $len );
		}
		if ( 't' === substr( $json, $pos, 4 ) ) {
			$pos += 4;
			return true;
		}
		if ( 'f' === substr( $json, $pos, 5 ) ) {
			$pos += 5;
			return false;
		}
		if ( 'n' === substr( $json, $pos, 4 ) ) {
			$pos += 4;
			return null;
		}
		$start = $pos;
		while ( $pos < $len && strpos( '+-0123456789.eE', $json[ $pos ] ) !== false ) {
			$pos++;
		}
		$raw = substr( $json, $start, $pos - $start );
		if ( '' === $raw || ! is_numeric( $raw ) ) {
			throw new InvalidArgumentException( 'Invalid JSON value.' );
		}
		return new ETA_EW_Json_Number( $raw );
	}

	/**
	 * Parse an object.
	 *
	 * @param string $json JSON text.
	 * @param int    $pos  Cursor.
	 * @param int    $len  Length.
	 * @return array
	 * @throws InvalidArgumentException On invalid JSON.
	 */
	private static function parse_object( $json, &$pos, $len ) {
		$out = array();
		$pos++;
		self::skip_ws( $json, $pos, $len );
		if ( $pos < $len && '}' === $json[ $pos ] ) {
			$pos++;
			return $out;
		}
		while ( $pos < $len ) {
			self::skip_ws( $json, $pos, $len );
			$key = self::parse_string( $json, $pos, $len );
			self::skip_ws( $json, $pos, $len );
			if ( $pos >= $len || ':' !== $json[ $pos ] ) {
				throw new InvalidArgumentException( 'Expected colon in JSON object.' );
			}
			$pos++;
			$out[ $key ] = self::parse_value( $json, $pos, $len );
			self::skip_ws( $json, $pos, $len );
			if ( $pos < $len && ',' === $json[ $pos ] ) {
				$pos++;
				continue;
			}
			if ( $pos < $len && '}' === $json[ $pos ] ) {
				$pos++;
				return $out;
			}
			throw new InvalidArgumentException( 'Unterminated JSON object.' );
		}
		throw new InvalidArgumentException( 'Unterminated JSON object.' );
	}

	/**
	 * Parse an array.
	 *
	 * @param string $json JSON text.
	 * @param int    $pos  Cursor.
	 * @param int    $len  Length.
	 * @return array
	 * @throws InvalidArgumentException On invalid JSON.
	 */
	private static function parse_array( $json, &$pos, $len ) {
		$out = array();
		$pos++;
		self::skip_ws( $json, $pos, $len );
		if ( $pos < $len && ']' === $json[ $pos ] ) {
			$pos++;
			return $out;
		}
		while ( $pos < $len ) {
			$out[] = self::parse_value( $json, $pos, $len );
			self::skip_ws( $json, $pos, $len );
			if ( $pos < $len && ',' === $json[ $pos ] ) {
				$pos++;
				continue;
			}
			if ( $pos < $len && ']' === $json[ $pos ] ) {
				$pos++;
				return $out;
			}
			throw new InvalidArgumentException( 'Unterminated JSON array.' );
		}
		throw new InvalidArgumentException( 'Unterminated JSON array.' );
	}

	/**
	 * Parse a JSON string.
	 *
	 * @param string $json JSON text.
	 * @param int    $pos  Cursor.
	 * @param int    $len  Length.
	 * @return string
	 * @throws InvalidArgumentException On invalid JSON.
	 */
	private static function parse_string( $json, &$pos, $len ) {
		if ( $pos >= $len || '"' !== $json[ $pos ] ) {
			throw new InvalidArgumentException( 'Expected JSON string.' );
		}
		$pos++;
		$start = $pos;
		$out   = '';
		while ( $pos < $len ) {
			$char = $json[ $pos ];
			if ( '\\' === $char ) {
				$out  .= substr( $json, $start, $pos - $start );
				$next  = isset( $json[ $pos + 1 ] ) ? $json[ $pos + 1 ] : '';
				switch ( $next ) {
					case '"':
						$out .= '"';
						break;
					case '\\':
						$out .= '\\';
						break;
					case '/':
						$out .= '/';
						break;
					case 'b':
						$out .= "\x08";
						break;
					case 'f':
						$out .= "\x0C";
						break;
					case 'n':
						$out .= "\n";
						break;
					case 'r':
						$out .= "\r";
						break;
					case 't':
						$out .= "\t";
						break;
					case 'u':
						$code = hexdec( substr( $json, $pos + 2, 4 ) );
						$skip = 4;
						if ( $code >= 0xD800 && $code <= 0xDBFF && '\\u' === substr( $json, $pos + 6, 2 ) ) {
							$low = hexdec( substr( $json, $pos + 8, 4 ) );
							if ( $low >= 0xDC00 && $low <= 0xDFFF ) {
								$code = 0x10000 + ( ( $code - 0xD800 ) << 10 ) + ( $low - 0xDC00 );
								$skip = 10;
							}
						}
						$out .= self::codepoint_to_utf8( $code );
						$pos += $skip;
						break;
					default:
						$out .= $next;
				}
				$pos  += 2;
				$start = $pos;
				continue;
			}
			if ( '"' === $char ) {
				$out .= substr( $json, $start, $pos - $start );
				$pos++;
				return $out;
			}
			$pos++;
		}
		throw new InvalidArgumentException( 'Unterminated JSON string.' );
	}

	/**
	 * Skip whitespace.
	 *
	 * @param string $json JSON text.
	 * @param int    $pos  Cursor.
	 * @param int    $len  Length.
	 * @return void
	 */
	private static function skip_ws( $json, &$pos, $len ) {
		while ( $pos < $len && false !== strpos( " \t\n\r", $json[ $pos ] ) ) {
			$pos++;
		}
	}

	/**
	 * Encode a Unicode code point as UTF-8 without depending on mb_chr().
	 *
	 * @param int $code Code point.
	 * @return string
	 */
	private static function codepoint_to_utf8( $code ) {
		$code = (int) $code;
		if ( $code < 0x80 ) {
			return chr( $code );
		}
		if ( $code < 0x800 ) {
			return chr( 0xC0 | ( $code >> 6 ) ) . chr( 0x80 | ( $code & 0x3F ) );
		}
		if ( $code < 0x10000 ) {
			return chr( 0xE0 | ( $code >> 12 ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
		}
		return chr( 0xF0 | ( $code >> 18 ) ) . chr( 0x80 | ( ( $code >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
	}
}
