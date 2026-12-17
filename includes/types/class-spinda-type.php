<?php
/**
 * Base class for one kind of content.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

abstract class Spinda_Type {

	/** Meta API object type: post, user or term. */
	public $kind = 'post';

	abstract public function id();

	abstract public function label();

	public function available() {
		return true;
	}

	/** Sources offered on export and targets offered on import: slug => label. */
	abstract public function subtypes();

	/** Built-in columns: name => label. */
	abstract public function core_columns();

	/** Taxonomies that can be exported with items of a subtype: slug => label. */
	public function taxonomies( $subtype ) {
		return array();
	}

	/** Extra export filters: list of [name, label, type, options]. */
	public function filters() {
		return array();
	}

	/** Meta keys present on this subtype: key => [count, sample, ref]. */
	abstract protected function find_meta( $subtype );

	public function meta_keys( $subtype ) {
		$skip = $this->reserved_meta();
		return Spinda_Meta::describe_keys( $this->kind, array_diff_key( $this->find_meta( $subtype ), array_flip( $skip ) ) );
	}

	/** Meta already covered by a core column. */
	public function reserved_meta() {
		return array();
	}

	/** Items offered in the "specific items" picker: list of [value, label]. */
	public function search( $subtype, $q ) {
		return array();
	}

	/** IDs to export, in the order they should be imported. */
	abstract public function query_ids( $subtype, array $filters );

	/** Core and taxonomy column values of one item: column => value. */
	abstract public function export_item( $id, array $columns );

	/**
	 * Create or update one item from an export row.
	 *
	 * @param array $row Column => cell, already limited to the chosen columns.
	 * @return array{id:int,action:string} action is created, updated or skipped.
	 */
	abstract public function import_item( array $row, array &$ctx );

	/** Called at the start of every import request, before any item is processed. */
	public function before_batch( array $ctx ) {}

	/** Optional report about an uploaded file, shown before the import starts. */
	public function inspect( $path, $offset, array $header ) {
		return null;
	}

	/** Second pass, for parents and references that did not exist on first pass. */
	public function finalize_item( $id, array $row, array &$ctx ) {}

	/** Query the meta table for the keys used by a set of objects. */
	protected function scan_meta( $table, $id_column, $join, $where, array $args ) {
		global $wpdb;
		$sql  = "SELECT m.meta_key AS k, COUNT(DISTINCT m.{$id_column}) AS c, MAX(m.meta_value) AS s FROM {$table} m {$join} WHERE {$where} GROUP BY m.meta_key ORDER BY m.meta_key LIMIT 2000";
		$rows = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row->k ] = array(
				'count'  => $row->c,
				'sample' => $row->s,
				'ref'    => 0 === strpos( (string) $row->s, 'field_' ) ? $row->s : '',
			);
		}
		return $out;
	}

	/** Stable identifier of a source object, stored on the imported copy. */
	public static function source_mark( array $ctx, $source_id ) {
		return md5( (string) $ctx['source_site'] ) . ':' . (int) $source_id;
	}

	public static function find_by_mark( $kind, $mark ) {
		global $wpdb;
		$table = array(
			'post' => $wpdb->postmeta,
			'user' => $wpdb->usermeta,
			'term' => $wpdb->termmeta,
		)[ $kind ];
		$column = $kind . '_id';
		return array_map(
			'intval',
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT {$column} FROM {$table} WHERE meta_key = %s AND meta_value = %s", '_spinda_source', $mark ) ) // phpcs:ignore WordPress.DB.PreparedSQL
		);
	}

	/** Resolve a post descriptor to a local ID: imported copy first, then same slug. */
	public static function find_post( array $ref, array $ctx ) {
		if ( ! empty( $ref['id'] ) ) {
			foreach ( self::find_by_mark( 'post', self::source_mark( $ctx, $ref['id'] ) ) as $id ) {
				if ( get_post( $id ) ) {
					return $id;
				}
			}
		}
		if ( empty( $ref['slug'] ) ) {
			return 0;
		}
		$type = $ref['type'];
		if ( ! empty( $ctx['target'] ) && isset( $ctx['source_subtype'] ) && $type === $ctx['source_subtype'] ) {
			$type = $ctx['target']; // Related items of the same kind follow the type mapping.
		}
		$found = get_posts(
			array(
				'name'           => $ref['slug'],
				'post_type'      => $type,
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		return $found ? (int) $found[0] : 0;
	}

	/** Import every "meta:" column of a row. */
	protected function import_meta( $id, array $row, array &$ctx ) {
		foreach ( $row as $column => $cell ) {
			if ( 0 !== strpos( $column, 'meta:' ) ) {
				continue;
			}
			$source            = substr( $column, 5 );
			$ctx['source_key'] = $source;
			$target            = isset( $ctx['map'][ $column ] ) && '' !== $ctx['map'][ $column ] ? $ctx['map'][ $column ] : $source;
			Spinda_Meta::import_cell( $this->kind, $id, $target, $cell, $ctx );
		}
	}

	protected static function yes( $value ) {
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'true' ), true );
	}
}
