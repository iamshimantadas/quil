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
		foreach ( array( 'describe', 'search', 'export_start', 'export_step', 'upload', 'import_start', 'import_step' ) as $action ) {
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
			'meta'    => new Spinda_Type_Meta(),
			'order'   => new Spinda_Type_Order(),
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
		return self::dir() . $token . '.json';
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
		foreach ( (array) glob( self::dir() . '*.json' ) as $file ) {
			if ( filemtime( $file ) < time() - 7 * DAY_IN_SECONDS ) {
				wp_delete_file( $file );
			}
		}
	}

	/** Type and subtype from a request, both validated. */
	private static function source( array $in ) {
		$type    = self::type( $in['type'] );
		$subtype = sanitize_key( $in['subtype'] );
		if ( ! isset( $type->subtypes()[ $subtype ] ) ) {
			throw new Exception( 'Unknown source.' );
		}
		return array( $type, $subtype );
	}

	public function search( array $in ) {
		list( $type, $subtype ) = self::source( $in );
		$items = array();
		foreach ( $type->search( $subtype, sanitize_text_field( isset( $in['q'] ) ? $in['q'] : '' ) ) as $item ) {
			$items[] = array( 'value' => $item[0], 'label' => $item[1] );
		}
		return $items;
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
		list( $type, $subtype ) = self::source( $in );

		$core = array_values( array_intersect( array_keys( $type->core_columns() ), (array) ( isset( $in['core'] ) ? $in['core'] : array() ) ) );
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
		if ( 'meta' === $type->id() && ! $meta ) {
			throw new Exception( 'Choose at least one meta field.' );
		}

		$filters = isset( $in['filters'] ) ? (array) $in['filters'] : array();
		if ( isset( $filters['scope'] ) && 'specific' === $filters['scope'] ) {
			$filters['ids'] = array_filter( array_map( 'absint', (array) ( isset( $filters['ids'] ) ? $filters['ids'] : array() ) ) );
			if ( ! $filters['ids'] ) {
				throw new Exception( 'Select at least one item, or switch to "All".' );
			}
		} else {
			unset( $filters['ids'] );
		}
		$ids = $type->query_ids( $subtype, $filters );
		if ( ! $ids ) {
			throw new Exception( 'Nothing matches these filters.' );
		}

		$fixed = array(
			'post'    => array( 'ID', 'post_type' ),
			'product' => array( 'ID', 'post_type', 'product_type', 'product_parent', 'variation_attributes' ),
			'user'    => array( 'ID' ),
			'term'    => array( 'ID', 'taxonomy' ),
			'meta'    => array( 'ID', 'post_type', 'post_name', 'post_title' ),
			'order'   => array( 'ID', 'order_number', 'customer' ),
		);
		$columns = array_values( array_unique( array_merge( $fixed[ $type->id() ], $core ) ) );
		foreach ( array_keys( $meta ) as $key ) {
			$columns[] = 'meta:' . $key;
		}

		$id      = strtolower( wp_generate_password( 16, false ) );
		$token   = sanitize_key( $type->id() . '-' . $subtype ) . '-' . gmdate( 'Ymd-His' ) . '-' . $id;
		$uploads = wp_upload_dir();
		$ok      = Spinda_JSON::begin(
			self::file( $token ),
			array(
				'version'  => SPINDA_VERSION,
				'type'     => $type->id(),
				'subtype'  => $subtype,
				'site'     => home_url(),
				'uploads'  => trailingslashit( $uploads['baseurl'] ),
				'exported' => gmdate( 'c' ),
				'total'    => count( $ids ),
				'columns'  => $columns,
			)
		);
		if ( ! $ok ) {
			throw new Exception( 'The uploads folder is not writable.' );
		}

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
				'ids'         => $ids,
				'done'        => 0,
				'tax_details' => ! isset( $in['tax_details'] ) || ! empty( $in['tax_details'] ),
			)
		);
		return array( 'job' => $id, 'total' => count( $ids ) );
	}

	public function export_step( array $in ) {
		$job  = self::load( $in['job'] );
		$type = self::type( $job['type'] );
		$path = self::file( $job['token'] );
		if ( property_exists( $type, 'tax_details' ) ) {
			$type->tax_details = ! empty( $job['tax_details'] );
		}
		$h = fopen( $path, 'ab' );
		$began = microtime( true );
		foreach ( array_slice( $job['ids'], $job['done'], 25 ) as $id ) {
			if ( microtime( true ) - $began > 12 ) {
				break; // Heavy items (orders): finish this request, the browser asks for the next batch.
			}
			$data = $type->export_item( $id, $job['core'] );
			$all  = $job['meta'] ? Spinda_Meta::all( $type->kind, $id ) : array();
			foreach ( $job['meta'] as $key => $treat ) {
				$data[ 'meta:' . $key ] = Spinda_Meta::export_cell( $all, (string) $key, $treat );
			}
			$item = array();
			foreach ( $job['columns'] as $column ) {
				$item[ $column ] = isset( $data[ $column ] ) ? $data[ $column ] : '';
			}
			Spinda_JSON::append( $h, $item, 0 === $job['done'] );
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
			Spinda_JSON::end( $path );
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
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="spinda-' . substr( $token, 0, -17 ) . '.json"' );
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
		if ( 'json' !== strtolower( pathinfo( $_FILES['file']['name'], PATHINFO_EXTENSION ) ) ) {
			throw new Exception( 'Please choose a .json file.' );
		}
		$token  = 'import-' . strtolower( wp_generate_password( 20, false ) );
		$header = Spinda_JSON::accept( $_FILES['file']['tmp_name'], self::file( $token ) );
		// phpcs:enable
		return self::analyse( $type, $token, $header );
	}

	private static function analyse( Spinda_Type $type, $token, array $header ) {
		$have = isset( $header['type'] ) ? $header['type'] : '';
		if ( $have !== $type->id() ) {
			wp_delete_file( self::file( $token ) );
			$names = array();
			foreach ( self::types() as $id => $t ) {
				$names[ $id ] = $t->label();
			}
			throw new Exception( sprintf( 'This file was exported with "%s". Pick that content type to import it.', isset( $names[ $have ] ) ? $names[ $have ] : $have ) );
		}
		list( , $offset ) = Spinda_JSON::header( self::file( $token ) );
		$first            = Spinda_JSON::read( self::file( $token ), $offset, 1 );
		$first            = $first['rows'] ? $first['rows'][0][1] : array();

		$labels = $type->core_columns();
		$list   = array();
		foreach ( (array) $header['columns'] as $column ) {
			$is_meta = 0 === strpos( $column, 'meta:' );
			if ( in_array( $column, array( 'ID', 'post_type', 'taxonomy', 'product_parent', 'variation_attributes', 'order_number', 'customer' ), true ) || ( 'meta' === $type->id() && ! $is_meta ) ) {
				continue;
			}
			$sample = isset( $first[ $column ] ) ? ( is_scalar( $first[ $column ] ) ? (string) $first[ $column ] : Spinda_JSON::encode( $first[ $column ] ) ) : '';
			$list[] = array(
				'name'   => $column,
				'label'  => isset( $labels[ $column ] ) ? $labels[ $column ] : '',
				'sample' => function_exists( 'mb_substr' ) ? mb_substr( $sample, 0, 90 ) : substr( $sample, 0, 90 ),
			);
		}
		$taxonomies = array();
		foreach ( get_taxonomies( array(), 'objects' ) as $slug => $tax ) {
			$taxonomies[ $slug ] = $tax->labels->name . ' (' . $slug . ')';
		}
		return array(
			'file'       => $token,
			'total'      => (int) $header['total'],
			'columns'    => $list,
			'source'     => isset( $header['subtype'] ) ? $header['subtype'] : '',
			'site'       => isset( $header['site'] ) ? $header['site'] : '',
			'targets'    => $type->subtypes(),
			'taxonomies' => $taxonomies,
			'check'      => $type->inspect( self::file( $token ), $offset, $header ),
		);
	}

	public function import_start( array $in ) {
		$type = self::type( $in['type'] );
		$path = self::file( $in['file'] );
		if ( 0 !== strpos( $in['file'], 'import-' ) || ! is_file( $path ) ) {
			throw new Exception( 'Upload the file again.' );
		}
		list( $header, $offset ) = Spinda_JSON::header( $path );
		if ( ! $header || $header['type'] !== $type->id() ) {
			throw new Exception( 'Upload the file again.' );
		}

		$target = isset( $in['target'] ) ? sanitize_key( $in['target'] ) : '';
		if ( in_array( $type->id(), array( 'post', 'term', 'meta' ), true ) && ! isset( $type->subtypes()[ $target ] ) ) {
			throw new Exception( 'Choose a valid target.' );
		}
		$role = isset( $in['role'] ) ? sanitize_key( $in['role'] ) : '';

		$missing_users = isset( $in['missing_users'] ) && in_array( $in['missing_users'], array( 'create', 'skip' ), true ) ? $in['missing_users'] : 'guest';
		if ( 'order' === $type->id() && 'create' === $missing_users && ! ( current_user_can( 'create_users' ) && current_user_can( 'promote_users' ) ) ) {
			throw new Exception( 'You are not allowed to create user accounts.' );
		}

		$keep = array( 'ID', 'product_parent', 'variation_attributes', 'product_type', 'order_number', 'customer' );
		if ( 'meta' === $type->id() ) {
			$keep = array_merge( $keep, array( 'post_name', 'post_title' ) );
		}
		$map     = array();
		$meta_on = 0;
		foreach ( (array) $in['columns'] as $column ) {
			$keep[] = $column['name'];
			if ( 0 === strpos( $column['name'], 'meta:' ) ) {
				++$meta_on;
			}
			if ( isset( $column['map'] ) ) {
				$map[ $column['name'] ] = sanitize_text_field( $column['map'] );
			}
		}
		if ( 'meta' === $type->id() && ! $meta_on ) {
			throw new Exception( 'Choose at least one meta field to import.' );
		}

		$id = strtolower( wp_generate_password( 16, false ) );
		self::save(
			array(
				'id'      => $id,
				'mode'    => 'import',
				'type'    => $type->id(),
				'file'    => $in['file'],
				'header'  => array(
					'site'    => isset( $header['site'] ) ? $header['site'] : '',
					'uploads' => isset( $header['uploads'] ) ? $header['uploads'] : '',
					'subtype' => isset( $header['subtype'] ) ? $header['subtype'] : '',
				),
				'offset'  => $offset,
				'keep'    => array_values( array_unique( $keep ) ),
				'total'   => (int) $header['total'],
				'phase'   => 'rows',
				'pending' => array(),
				'stats'   => array( 'processed' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'media' => 0, 'users' => 0 ),
				'ctx'     => array(
					'target'           => $target,
					'role'             => 'all' === $role ? '' : $role,
					'match'            => in_array( $in['match'], array( 'auto', 'slug', 'title', 'id', 'none' ), true ) ? $in['match'] : 'auto',
					'existing'         => 'skip' === $in['existing'] ? 'skip' : 'update',
					'missing'          => 'create' === ( isset( $in['missing'] ) ? $in['missing'] : '' ) ? 'create' : 'skip',
					'status'           => in_array( isset( $in['status'] ) ? $in['status'] : '', array( 'publish', 'draft', 'pending', 'private' ), true ) ? $in['status'] : '',
					'download_media'   => ! empty( $in['download_media'] ),
					'localize_content' => ! empty( $in['localize_content'] ),
					'clear_empty'      => ! empty( $in['clear_empty'] ),
					'allow_admin'      => ! empty( $in['allow_admin'] ),
					'notify'           => ! empty( $in['notify'] ),
					'unfiltered'       => self::may_keep_html( ! empty( $in['keep_html'] ) ),
					'update_terms'     => ! empty( $in['update_terms'] ),
					'missing_users'    => $missing_users,
					'send_emails'      => ! empty( $in['send_emails'] ),
					'adjust_stock'     => ! empty( $in['adjust_stock'] ),
					'map'              => $map,
					'kind'             => $type->kind,
				),
			)
		);
		return array( 'job' => $id, 'total' => (int) $header['total'] );
	}

	/** Whether this user may write HTML without filtering, when they asked to keep it. */
	private static function may_keep_html( $wanted ) {
		if ( current_user_can( 'unfiltered_html' ) ) {
			return true;
		}
		return $wanted && ( ! is_multisite() || is_super_admin() );
	}

	/** Process items until about 15 seconds have passed. */
	public function import_step( array $in ) {
		$job   = self::load( $in['job'] );
		$type  = self::type( $job['type'] );
		$path  = self::file( $job['file'] );
		$log   = array();
		$type->before_batch( self::context( $job ) );
		if ( ! empty( $job['ctx']['unfiltered'] ) && function_exists( 'kses_remove_filters' ) ) {
			// Descriptions, content and meta keep their HTML exactly as exported.
			kses_remove_filters();
		}
		$start = microtime( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore
		}

		do {
			if ( 'rows' === $job['phase'] ) {
				$chunk         = Spinda_JSON::read( $path, $job['offset'], 1 );
				$job['offset'] = $chunk['offset'];
				if ( ! $chunk['rows'] ) {
					$job['phase'] = 'links';
					continue;
				}
				list( $at, $full ) = $chunk['rows'][0];
				$ctx               = self::context( $job );
				$row               = array_intersect_key( $full, array_flip( $job['keep'] ) );
				++$job['stats']['processed'];
				$number = $job['stats']['processed'];
				try {
					$result = $type->import_item( $row, $ctx );
					++$job['stats'][ $result['action'] ];
					if ( ! empty( $ctx['unresolved'] ) && 'skipped' !== $result['action'] ) {
						$job['pending'][] = array( $at, $result['id'], $ctx['target'] );
					}
				} catch ( Throwable $e ) {
					++$job['stats']['failed'];
					$log[] = "Item {$number}: " . $e->getMessage();
				}
			} else {
				if ( ! $job['pending'] ) {
					$job['phase'] = 'done';
					break;
				}
				list( $at, $object_id, $target ) = array_shift( $job['pending'] );
				$chunk = Spinda_JSON::read( $path, $at, 1 );
				$full  = $chunk['rows'] ? $chunk['rows'][0][1] : array();
				$ctx   = self::context( $job );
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
			$job['stats']['users'] += $ctx['users_created'];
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

	private static function context( array $job ) {
		return $job['ctx'] + array(
			'source_site'    => $job['header']['site'],
			'source_uploads' => $job['header']['uploads'],
			'source_subtype' => $job['header']['subtype'],
			'errors'         => array(),
			'media'          => 0,
			'users_created'  => 0,
			'unresolved'     => false,
		);
	}
}
