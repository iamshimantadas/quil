<?php
/**
 * CSV reading and writing.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

class Spinda_CSV {

	const BOM = "\xEF\xBB\xBF";

	/** Prefix cells a spreadsheet would run as a formula. */
	public static function guard( $value ) {
		$value = (string) $value;
		if ( '' !== $value && ! is_numeric( $value ) && preg_match( '/^\'*[=+\-@\t\r]/', $value ) ) {
			return "'" . $value;
		}
		return $value;
	}

	public static function unguard( $value ) {
		return preg_match( '/^\'+[=+\-@\t\r]/', (string) $value ) ? substr( $value, 1 ) : (string) $value;
	}

	public static function write_line( $handle, array $cells ) {
		fputcsv( $handle, array_map( array( __CLASS__, 'guard' ), $cells ), ',', '"', '' );
	}

	/**
	 * Read the header row.
	 *
	 * @return array{0:string[],1:int,2:string} Columns, offset of first data row, delimiter.
	 */
	public static function header( $path ) {
		$h = fopen( $path, 'rb' );
		if ( ! $h ) {
			return array( array(), 0, ',' );
		}
		$start = ( self::BOM === fread( $h, 3 ) ) ? 3 : 0;
		fseek( $h, $start );
		$first = (string) fgets( $h );
		// Excel in some locales re-saves with semicolons.
		$delimiter = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',';
		fseek( $h, $start );
		$columns = fgetcsv( $h, 0, $delimiter, '"', '' );
		$offset  = ftell( $h );
		fclose( $h );
		return array( $columns ? array_map( 'trim', $columns ) : array(), $offset, $delimiter );
	}

	/**
	 * Read up to $limit rows starting at a byte offset.
	 *
	 * @return array{rows:array,offset:int,eof:bool} Each row is [offset, assoc array].
	 */
	public static function read( $path, array $columns, $offset, $limit, $delimiter = ',' ) {
		$h = fopen( $path, 'rb' );
		fseek( $h, $offset );
		$rows = array();
		$eof  = false;
		while ( count( $rows ) < $limit ) {
			$at    = ftell( $h );
			$cells = fgetcsv( $h, 0, $delimiter, '"', '' );
			if ( false === $cells ) {
				$eof = true;
				break;
			}
			if ( array( null ) === $cells ) {
				continue;
			}
			$row = array();
			foreach ( $columns as $i => $name ) {
				$row[ $name ] = self::unguard( isset( $cells[ $i ] ) ? $cells[ $i ] : '' );
			}
			$rows[] = array( $at, $row );
		}
		$offset = ftell( $h );
		fclose( $h );
		return array(
			'rows'   => $rows,
			'offset' => $offset,
			'eof'    => $eof,
		);
	}
}
