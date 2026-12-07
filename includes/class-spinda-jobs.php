<?php
/**
 * AJAX endpoints and batched export / import jobs.
 *
 * The browser drives the batches, so nothing depends on WP-Cron.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

class Spinda_Jobs {

	const CAP = 'manage_options';

	public function __construct() {
		foreach ( array( 'describe', 'export_start', 'export_step', 'upload', 'import_start', 'import_step' ) as $action ) {
			add_action( 'wp_ajax_spinda_' . $action, array( $this, 'handle' ) );
		}
		add_action( 'admin_post_spinda_download', array( $this, 'download' ) );
	}

	public static function types() {
		return array(
			'post'    => new Spinda_Type_Post(),
			'product' => new Spinda_Type_Product(),
			'user'    => new Spinda_Type_User(),
			'term'    => new Spinda_Type_Term(),
		);
	}

	private static function type( $id ) {
		$types = self::types();
		if ( ! isset( $types[ $id ] ) || ! $types[ $id ]->available() ) {
			throw new Exception( 'This content type is not available.' );
		}
		$type = $types[ $id ];
		// User files can create accounts, so require the matching capability as well.
		if ( 'user' === $id && ! ( current_user_can( 'create_users' ) && current_user_can( 'promote_users' ) ) ) {
			throw new Exception( 'You are not allowed to manage users.' );
		}
		return $type;
	}

	public function handle() {
		check_ajax_referer( 'spinda', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		$method = substr( sanitize_key( wp_unslash( $_POST['action'] ) ), 7 );
		$input  = isset( $_POST['data'] ) ? json_decode( wp_unslash( $_POST['data'] ), true ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		try {
			wp_raise_memory_limit( 'admin' );
			wp_send_json_success( $this->$method( is_array( $input ) ? $input : array() ) );
		} catch ( Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	/** Private working directory with an unguessable name. */
	public static function dir() {
		$suffix = get_option( 'spinda_dir_key' );
		if ( ! $suffix ) {
			$suffix = strtolower( wp_generate_password( 20, false ) );
			update_option( 'spinda_dir_key', $suffix, false );
		}
		$upload = wp_upload_dir();
		$dir    = trailingslashit( $upload['basedir'] ) . 'spinda-' . $suffix . '/';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '.htaccess', "Require all denied\nDeny from all\n" );
			file_put_contents( $dir . 'index.php', "<?php\n" );
		}
		return $dir;
	}

	private static function file( $token ) {
		if ( ! preg_match( '/^[a-z0-9\-_]+$/i', (string) $token ) ) {
			throw new Exception( 'Invalid file reference.' );
		}
		return self::dir() . $token . '.csv';
	}

	private static function save( $job ) {
		update_option( 'spinda_job_' . $job['id'], $job, false );
	}

	private static function load( $id ) {
		$job = get_option( 'spinda_job_' . preg_replace( '/[^a-z0-9]/i', '', (string) $id ) );
		if ( ! $job ) {
			throw new Exception( 'Job not found. Start again.' );
		}
		return $job;
	}

	private static function cleanup() {
		foreach ( (array) glob( self::dir() . '*.csv' ) as $file ) {
			if ( filemtime( $file ) < time() - 7 * DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}

	public function describe( array $in ) {
		$type    = self::type( $in['type'] );
		$subtype = sanitize_key( $in['subtype'] );
		if ( ! isset( $type->subtypes()[ $subtype ] ) ) {
			throw new Exception( 'Unknown source.' );
		}
		return array(
			'core'       => $type->core_columns(),
			'taxonomies' => (object) $type->taxonomies( $subtype ),
			'meta'       => $type->meta_keys( $subtype ),
			'total'      => 'product' === $type->id() ? (int) array_sum( (array) wp_count_posts( 'product' ) ) : count( $type->query_ids( $subtype, array() ) ),
		);
	}

	/* ---------- Export ---------- */

	public function export_start( array $in ) {
		self::cleanup();
		$type    = self::type( $in['type'] );
		$subtype = sanitize_key( $in['subtype'] );
		if ( ! isset( $type->subtypes()[ $subtype ] ) ) {
			throw new Exception( 'Unknown source.' );
		}
		$core = array_values( array_intersect( array_keys( $type->core_columns() ), (array) $in['core'] ) );
		foreach ( (array) ( isset( $in['taxonomies'] ) ? $in['taxonomies'] : array() ) as $taxonomy ) {
			if ( isset( $type->taxonomies( $subtype )[ $taxonomy ] ) ) {
				$core[] = 'tax:' . $taxonomy;
			}
		}
		$meta = array();
		foreach ( (array) ( isset( $in['meta'] ) ? $in['meta'] : array() ) as $item ) {
			if ( ! Spinda_Meta::is_blocked( $type->kind, $item['key'] ) ) {
				$meta[ $item['key'] ] = 'media' === $item['treat'] ? 'media' : '';
			}
		}
		$ids = $type->query_ids( $subtype, isset( $in['filters'] ) ? (array) $in['filters'] : array() );
		if ( ! $ids ) {
			throw new Exception( 'Nothing matches these filters.' );
		}

		$fixed = array(
			'post'    => array( 'ID', 'post_type' ),
			'product' => array( 'ID', 'post_type', 'product_type', 'product_parent', 'variation_attributes' ),
			'user'    => array( 'ID' ),
			'term'    => array( 'ID', 'taxonomy' ),
		);
		$columns = array_values( array_unique( array_merge( $fixed[ $type->id() ], $core ) ) );
		foreach ( array_keys( $meta ) as $key ) {
			$columns[] = 'meta:' . $key;
		}
		$columns[] = '_source_site';
		$columns[] = '_source_uploads';

		$id    = strtolower( wp_generate_password( 16, false ) );
		$token = sanitize_key( $type->id() . '-' . $subtype ) . '-' . gmdate( 'Ymd-His' ) . '-' . $id;
		$h     = fopen( self::file( $token ), 'wb' );
		if ( ! $h ) {
			throw new Exception( 'The uploads folder is not writable.' );
		}
		fwrite( $h, Spinda_CSV::BOM );
		Spinda_CSV::write_line( $h, $columns );
		fclose( $h );

		self::save(
			array(
				'id'      => $id,
				'mode'    => 'export',
				'type'    => $type->id(),
				'subtype' => $subtype,
				'token'   => $token,
				'columns' => $columns,
				'core'    => $core,
				'meta'    => $meta,
				'ids'     => $ids,
				'done'    => 0,
			)
		);
		return array( 'job' => $id, 'total' => count( $ids ) );
	}

	public function export_step( array $in ) {
		$job     = self::load( $in['job'] );
		$type    = self::type( $job['type'] );
		$uploads = wp_upload_dir();
		$h       = fopen( self::file( $job['token'] ), 'ab' );
		foreach ( array_slice( $job['ids'], $job['done'], 25 ) as $id ) {
			$data = $type->export_item( $id, $job['core'] );
			$all  = $job['meta'] ? Spinda_Meta::all( $type->kind, $id ) : array();
			foreach ( $job['meta'] as $key => $treat ) {
				$data[ 'meta:' . $key ] = Spinda_Meta::export_cell( $all, (string) $key, $treat );
			}
			$data['_source_site']    = home_url();
			$data['_source_uploads'] = trailingslashit( $uploads['baseurl'] );
			$line                    = array();
			foreach ( $job['columns'] as $column ) {
				$line[] = isset( $data[ $column ] ) ? $data[ $column ] : '';
			}
			Spinda_CSV::write_line( $h, $line );
			++$job['done'];
		}
		fclose( $h );

		$finished = $job['done'] >= count( $job['ids'] );
		$out      = array(
			'done'     => $job['done'],
			'total'    => count( $job['ids'] ),
			'finished' => $finished,
		);
		if ( $finished ) {
			delete_option( 'spinda_job_' . $job['id'] );
			$history   = (array) get_option( 'spinda_history', array() );
			$history[] = array(
				'date'  => current_time( 'mysql' ),
				'label' => $job['type'] . ' / ' . $job['subtype'],
				'items' => $job['done'],
				'token' => $job['token'],
			);
			update_option( 'spinda_history', array_slice( $history, -20 ), false );
			$out['download'] = self::download_url( $job['token'] );
		} else {
			self::save( $job );
		}
		return $out;
	}

	public static function download_url( $token ) {
		return add_query_arg(
			array(
				'action'   => 'spinda_download',
				'file'     => $token,
				'_wpnonce' => wp_create_nonce( 'spinda_download' ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	public function download() {
		check_admin_referer( 'spinda_download' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Permission denied.' );
		}
		$token = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
		$path  = self::file( $token );
		if ( ! is_file( $path ) ) {
			wp_die( 'This export has expired. Please export again.' );
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="spinda-' . substr( $token, 0, -17 ) . '.csv"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path );
		exit;
	}

	/* ---------- Import ---------- */

	public function upload( array $in ) {
		self::cleanup();
		$type = self::type( $in['type'] );
		// phpcs:disable WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		if ( empty( $_FILES['file'] ) || UPLOAD_ERR_OK !== $_FILES['file']['error'] || ! is_uploaded_file( $_FILES['file']['tmp_name'] ) ) {
			throw new Exception( 'Upload failed. Check the file size limit of your server.' );
		}
		if ( 'csv' !== strtolower( pathinfo( $_FILES['file']['name'], PATHINFO_EXTENSION ) ) ) {
			throw new Exception( 'Please choose a .csv file.' );
		}
		$token = 'import-' . strtolower( wp_generate_password( 20, false ) );
		if ( ! move_uploaded_file( $_FILES['file']['tmp_name'], self::file( $token ) ) ) {
			throw new Exception( 'Could not store the file.' );
		}
		// phpcs:enable
		return self::analyse( $type, $token );
	}

	private static function analyse( Spinda_Type $type, $token ) {
		list( $columns, $offset, $delimiter ) = Spinda_CSV::header( self::file( $token ) );
		$need = array(
			'post'    => 'post_title',
			'product' => 'product_type',
			'user'    => 'user_email',
			'term'    => 'name',
		);
		$alt  = array(
			'post'    => 'ID',
			'product' => 'sku',
			'user'    => 'user_login',
			'term'    => 'slug',
		);
		if ( ! in_array( $need[ $type->id() ], $columns, true ) && ! in_array( $alt[ $type->id() ], $columns, true ) ) {
			throw new Exception( 'This file does not look like an export of this content type.' );
		}
		$total = 0;
		$pos   = $offset;
		$first = array();
		do {
			$chunk = Spinda_CSV::read( self::file( $token ), $columns, $pos, 500, $delimiter );
			$first = $first ? $first : ( $chunk['rows'] ? $chunk['rows'][0][1] : array() );
			$total += count( $chunk['rows'] );
			$pos    = $chunk['offset'];
		} while ( ! $chunk['eof'] );

		$list = array();
		foreach ( $columns as $column ) {
			if ( '_' === substr( $column, 0, 1 ) || in_array( $column, array( 'ID', 'post_type', 'taxonomy', 'product_parent', 'variation_attributes' ), true ) ) {
				continue;
			}
			$list[] = array(
				'name'   => $column,
				'sample' => isset( $first[ $column ] ) ? mb_substr( $first[ $column ], 0, 90 ) : '',
			);
		}
		$source = '';
		foreach ( array( 'post_type', 'taxonomy' ) as $column ) {
			if ( ! empty( $first[ $column ] ) ) {
				$source = $first[ $column ];
				break;
			}
		}
		$taxonomies = array();
		foreach ( get_taxonomies( array(), 'objects' ) as $slug => $tax ) {
			$taxonomies[ $slug ] = $tax->labels->name . ' (' . $slug . ')';
		}
		return array(
			'file'       => $token,
			'total'      => $total,
			'columns'    => $list,
			'source'     => $source,
			'targets'    => $type->subtypes(),
			'taxonomies' => $taxonomies,
		);
	}

	public function import_start( array $in ) {
		$type = self::type( $in['type'] );
		$path = self::file( $in['file'] );
		if ( 0 !== strpos( $in['file'], 'import-' ) || ! is_file( $path ) ) {
			throw new Exception( 'Upload the file again.' );
		}
		list( $columns, $offset, $delimiter ) = Spinda_CSV::header( $path );

		$target = isset( $in['target'] ) ? sanitize_key( $in['target'] ) : '';
		if ( in_array( $type->id(), array( 'post', 'term' ), true ) && ! isset( $type->subtypes()[ $target ] ) ) {
			throw new Exception( 'Choose a valid target.' );
		}
		$role = isset( $in['role'] ) ? sanitize_key( $in['role'] ) : '';

		$keep = array( 'ID', 'product_parent', 'variation_attributes', 'product_type' );
		$map  = array();
		foreach ( (array) $in['columns'] as $column ) {
			$keep[] = $column['name'];
			if ( isset( $column['map'] ) ) {
				$map[ $column['name'] ] = sanitize_text_field( $column['map'] );
			}
		}

		$total = isset( $in['total'] ) ? (int) $in['total'] : 0;
		$id    = strtolower( wp_generate_password( 16, false ) );
		self::save(
			array(
				'id'        => $id,
				'mode'      => 'import',
				'type'      => $type->id(),
				'file'      => $in['file'],
				'columns'   => $columns,
				'delimiter' => $delimiter,
				'offset'    => $offset,
				'keep'      => array_values( array_intersect( $columns, $keep ) ),
				'total'     => $total,
				'phase'     => 'rows',
				'pending'   => array(),
				'stats'     => array( 'processed' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'media' => 0 ),
				'ctx'       => array(
					'target'           => $target,
					'role'             => 'all' === $role ? '' : $role,
					'match'            => in_array( $in['match'], array( 'auto', 'slug', 'title', 'none' ), true ) ? $in['match'] : 'auto',
					'existing'         => 'skip' === $in['existing'] ? 'skip' : 'update',
					'status'           => in_array( isset( $in['status'] ) ? $in['status'] : '', array( 'publish', 'draft', 'pending', 'private' ), true ) ? $in['status'] : '',
					'download_media'   => ! empty( $in['download_media'] ),
					'localize_content' => ! empty( $in['localize_content'] ),
					'clear_empty'      => ! empty( $in['clear_empty'] ),
					'allow_admin'      => ! empty( $in['allow_admin'] ),
					'notify'           => ! empty( $in['notify'] ),
					'unfiltered'       => current_user_can( 'unfiltered_html' ),
					'map'              => $map,
					'kind'             => $type->kind,
				),
			)
		);
		return array( 'job' => $id, 'total' => $total );
	}

	/** Process rows until about 15 seconds have passed. */
	public function import_step( array $in ) {
		$job   = self::load( $in['job'] );
		$type  = self::type( $job['type'] );
		$path  = self::file( $job['file'] );
		$log   = array();
		$start = microtime( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore
		}

		do {
			if ( 'rows' === $job['phase'] ) {
				$chunk         = Spinda_CSV::read( $path, $job['columns'], $job['offset'], 1, $job['delimiter'] );
				$job['offset'] = $chunk['offset'];
				if ( ! $chunk['rows'] ) {
					$job['phase'] = 'links';
					continue;
				}
				list( $at, $full ) = $chunk['rows'][0];
				$ctx               = self::context( $job, $full );
				$row               = array_intersect_key( $full, array_flip( $job['keep'] ) );
				++$job['stats']['processed'];
				$number = $job['stats']['processed'] + 1;
				try {
					$result = $type->import_item( $row, $ctx );
					++$job['stats'][ $result['action'] ];
					if ( ! empty( $ctx['unresolved'] ) && 'skipped' !== $result['action'] ) {
						$job['pending'][] = array( $at, $result['id'], $ctx['target'] );
					}
				} catch ( Throwable $e ) {
					++$job['stats']['failed'];
					$log[] = "Row {$number}: " . $e->getMessage();
				}
			} else {
				if ( ! $job['pending'] ) {
					$job['phase'] = 'done';
					break;
				}
				list( $at, $object_id, $target ) = array_shift( $job['pending'] );
				$chunk = Spinda_CSV::read( $path, $job['columns'], $at, 1, $job['delimiter'] );
				$full  = $chunk['rows'][0][1];
				$ctx   = self::context( $job, $full );
				// Keep "empty clears" off so the second pass only adds what was missing.
				$ctx['clear_empty'] = false;
				$ctx['target']      = $target;
				try {
					$type->finalize_item( $object_id, array_intersect_key( $full, array_flip( $job['keep'] ) ), $ctx );
					if ( ! empty( $ctx['unresolved'] ) ) {
						$log[] = "Item #{$object_id}: a linked parent or related item does not exist on this site.";
					}
				} catch ( Throwable $e ) {
					$log[] = "Item #{$object_id}: " . $e->getMessage();
				}
			}
			$job['stats']['media'] += $ctx['media'];
			foreach ( $ctx['errors'] as $error ) {
				$log[] = $error;
			}
		} while ( microtime( true ) - $start < 15 );

		$finished = 'done' === $job['phase'];
		if ( $finished ) {
			delete_option( 'spinda_job_' . $job['id'] );
			wp_delete_file( $path );
		} else {
			self::save( $job );
		}
		return array(
			'stats'    => $job['stats'],
			'total'    => $job['total'],
			'log'      => $log,
			'finished' => $finished,
		);
	}

	private static function context( array $job, array $row ) {
		return $job['ctx'] + array(
			'source_site'    => isset( $row['_source_site'] ) ? $row['_source_site'] : '',
			'source_uploads' => isset( $row['_source_uploads'] ) ? $row['_source_uploads'] : '',
			'source_subtype' => isset( $row['post_type'] ) ? $row['post_type'] : '',
			'errors'         => array(),
			'media'          => 0,
			'unresolved'     => false,
		);
	}
}
