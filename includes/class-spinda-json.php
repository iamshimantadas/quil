<?php
/**
 * Export file format: one JSON document with one item per line.
 *
 * {"spinda":"export", ...header..., "items":[
 * {item},
 * {item}
 * ]}
 *
 * It is valid JSON for any tool, and the importer can still read it a few items
 * at a time without loading the whole file into memory.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

class Spinda_JSON {

	const TAIL = ',"items":[';

	const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

	public static function encode( $value ) {
		$json = json_encode( $value, self::FLAGS ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		return false === $json ? 'null' : $json;
	}

	public static function begin( $path, array $header ) {
		$line = self::encode( array( 'spinda' => 'export' ) + $header );
		return false !== file_put_contents( $path, substr( $line, 0, -1 ) . self::TAIL . "\n" );
	}

	public static function append( $handle, array $item, $first ) {
		fwrite( $handle, ( $first ? '' : ",\n" ) . self::encode( $item ) );
	}

	public static function end( $path ) {
		file_put_contents( $path, "\n]}\n", FILE_APPEND );
	}

	/** @return array{0:?array,1:int} Header (null if the file is not in line layout) and offset of the first item. */
	public static function header( $path ) {
		$h = fopen( $path, 'rb' );
		if ( ! $h ) {
			return array( null, 0 );
		}
		$line   = rtrim( (string) fgets( $h ) );
		$offset = ftell( $h );
		fclose( $h );
		if ( substr( $line, -strlen( self::TAIL ) ) !== self::TAIL ) {
			return array( null, 0 );
		}
		$header = json_decode( substr( $line, 0, -strlen( self::TAIL ) ) . '}', true );
		if ( ! is_array( $header ) || 'export' !== ( isset( $header['spinda'] ) ? $header['spinda'] : '' ) ) {
			return array( null, 0 );
		}
		return array( $header, $offset );
	}

	/** Read up to $limit items starting at a byte offset. Each result is [offset, item]. */
	public static function read( $path, $offset, $limit ) {
		$h = fopen( $path, 'rb' );
		fseek( $h, $offset );
		$rows = array();
		$eof  = false;
		while ( count( $rows ) < $limit ) {
			$at   = ftell( $h );
			$line = fgets( $h );
			if ( false === $line ) {
				$eof = true;
				break;
			}
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( ']}' === $line ) {
				$eof = true;
				break;
			}
			$item = json_decode( trim( $line, ', ' ), true );
			if ( is_array( $item ) ) {
				$rows[] = array( $at, $item );
			}
		}
		$offset = ftell( $h );
		fclose( $h );
		return array(
			'rows'   => $rows,
			'offset' => $offset,
			'eof'    => $eof,
		);
	}

	/**
	 * Accept an uploaded file: keep it if it already has the line layout,
	 * otherwise (hand-edited or pretty-printed JSON) rewrite it into that layout.
	 *
	 * @return array Header.
	 */
	public static function accept( $tmp, $dest ) {
		list( $header ) = self::header( $tmp );
		if ( $header ) {
			$tail = file_get_contents( $tmp, false, null, max( 0, filesize( $tmp ) - 16 ) );
			if ( false === strpos( (string) $tail, ']}' ) ) {
				throw new Exception( 'The file looks cut off. Export it again or upload it again.' );
			}
			if ( ! move_uploaded_file( $tmp, $dest ) && ! rename( $tmp, $dest ) ) {
				throw new Exception( 'Could not store the file.' );
			}
			return $header;
		}

		$data = json_decode( (string) file_get_contents( $tmp ), true );
		if ( ! is_array( $data ) || ! isset( $data['items'] ) ) {
			throw new Exception( 'This is not a valid JSON export file.' );
		}
		if ( 'export' !== ( isset( $data['spinda'] ) ? $data['spinda'] : '' ) ) {
			throw new Exception( 'This file comes from an older Spinda version. Export it again from the source site with this version.' );
		}
		$items  = (array) $data['items'];
		$header = $data;
		unset( $header['items'], $header['spinda'] );
		self::begin( $dest, $header );
		$h = fopen( $dest, 'ab' );
		foreach ( array_values( $items ) as $i => $item ) {
			self::append( $h, (array) $item, 0 === $i );
		}
		fclose( $h );
		self::end( $dest );
		wp_delete_file( $tmp );
		list( $header ) = self::header( $dest );
		return $header;
	}
}
