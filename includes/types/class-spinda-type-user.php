<?php
/**
 * Users and user meta.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

class Spinda_Type_User extends Spinda_Type {

	public $kind = 'user';

	const PROFILE = array( 'first_name', 'last_name', 'nickname', 'description' );

	public function id() {
		return 'user';
	}

	public function label() {
		return __( 'Users', 'spinda-exportimport-data' );
	}

	public function subtypes() {
		$out = array( 'all' => 'All roles' );
		foreach ( wp_roles()->roles as $slug => $role ) {
			$out[ $slug ] = translate_user_role( $role['name'] );
		}
		return $out;
	}

	public function core_columns() {
		return array(
			'user_login'      => 'Username',
			'user_email'      => 'Email',
			'display_name'    => 'Display name',
			'user_nicename'   => 'Nicename',
			'first_name'      => 'First name',
			'last_name'       => 'Last name',
			'nickname'        => 'Nickname',
			'description'     => 'Biography',
			'user_url'        => 'Website',
			'user_registered' => 'Registered date',
			'roles'           => 'Roles',
			'password_hash'   => 'Password hash (sensitive)',
		);
	}

	public function reserved_meta() {
		return array_merge( self::PROFILE, array( 'rich_editing', 'syntax_highlighting', 'comment_shortcuts', 'admin_color', 'use_ssl', 'show_admin_bar_front', 'locale', 'dismissed_wp_pointers' ) );
	}

	protected function find_meta( $subtype ) {
		global $wpdb;
		return $this->scan_meta( $wpdb->usermeta, 'user_id', '', '1=1', array() );
	}

	public function search( $subtype, $q ) {
		$args = array(
			'number'  => 30,
			'orderby' => 'display_name',
		);
		if ( '' !== $q ) {
			$args['search']         = '*' . $q . '*';
			$args['search_columns'] = array( 'user_login', 'user_email', 'display_name', 'user_nicename' );
		}
		if ( 'all' !== $subtype ) {
			$args['role'] = $subtype;
		}
		$out = array();
		foreach ( get_users( $args ) as $user ) {
			$out[] = array( (int) $user->ID, $user->display_name . ' (' . $user->user_login . ') — ' . $user->user_email );
		}
		return $out;
	}

	public function query_ids( $subtype, array $filters ) {
		$args = array( 'fields' => 'ID', 'orderby' => 'ID' );
		if ( ! empty( $filters['ids'] ) ) {
			$args['include'] = array_map( 'intval', (array) $filters['ids'] );
		}
		if ( 'all' !== $subtype ) {
			$args['role'] = $subtype;
		}
		return array_map( 'intval', get_users( $args ) );
	}

	public function export_item( $id, array $columns ) {
		$user = get_userdata( $id );
		$out  = array( 'ID' => $id );
		foreach ( $columns as $column ) {
			if ( 'roles' === $column ) {
				$out[ $column ] = implode( '|', $user->roles );
			} elseif ( 'password_hash' === $column ) {
				$out[ $column ] = $user->user_pass;
			} elseif ( in_array( $column, self::PROFILE, true ) ) {
				$out[ $column ] = (string) get_user_meta( $id, $column, true );
			} else {
				$out[ $column ] = (string) $user->$column;
			}
		}
		return $out;
	}

	public function import_item( array $row, array &$ctx ) {
		global $wpdb;
		$email = isset( $row['user_email'] ) ? sanitize_email( $row['user_email'] ) : '';
		$login = isset( $row['user_login'] ) ? sanitize_user( $row['user_login'] ) : '';

		$user = $email ? get_user_by( 'email', $email ) : false;
		$user = $user || ! $login ? $user : get_user_by( 'login', $login );
		if ( $user && 'skip' === $ctx['existing'] ) {
			return array( 'id' => $user->ID, 'action' => 'skipped' );
		}
		// Never let a file rewrite the account running the import, or a super admin.
		if ( $user && ( get_current_user_id() === (int) $user->ID || ( is_multisite() && is_super_admin( $user->ID ) ) ) ) {
			return array( 'id' => $user->ID, 'action' => 'skipped' );
		}

		$data = array();
		foreach ( array( 'display_name', 'user_nicename', 'user_url', 'user_registered', 'first_name', 'last_name', 'nickname', 'description' ) as $field ) {
			if ( isset( $row[ $field ] ) && ( '' !== $row[ $field ] || ! empty( $ctx['clear_empty'] ) ) ) {
				$data[ $field ] = $row[ $field ];
			}
		}
		if ( $email ) {
			$data['user_email'] = $email;
		}

		if ( $user ) {
			$data['ID'] = $user->ID;
			$id         = wp_update_user( wp_slash( $data ) );
		} else {
			if ( ! $login ) {
				$login = $email;
			}
			if ( ! $login ) {
				throw new Exception( 'Row has neither username nor email.' );
			}
			$data['user_login'] = $login;
			$data['user_pass']  = wp_generate_password( 24 );
			$data['role']       = get_option( 'default_role' );
			$id                 = wp_insert_user( wp_slash( $data ) );
		}
		if ( is_wp_error( $id ) ) {
			throw new Exception( $id->get_error_message() );
		}

		$this->set_roles( $id, $row, $ctx, (bool) $user );

		// A hash is only accepted for accounts this import creates.
		if ( ! $user && ! empty( $row['password_hash'] ) && preg_match( '/^(\$P\$|\$H\$|\$wp\$|\$2[aby]\$|\$argon2)/', $row['password_hash'] ) ) {
			$wpdb->update( $wpdb->users, array( 'user_pass' => $row['password_hash'] ), array( 'ID' => $id ) );
			clean_user_cache( $id );
		}
		if ( ! empty( $row['ID'] ) ) {
			update_user_meta( $id, '_spinda_source', self::source_mark( $ctx, $row['ID'] ) );
		}
		$this->import_meta( $id, $row, $ctx );
		if ( ! $user && ! empty( $ctx['notify'] ) ) {
			wp_new_user_notification( $id, null, 'user' );
		}
		return array( 'id' => $id, 'action' => $user ? 'updated' : 'created' );
	}

	private function set_roles( $id, array $row, array &$ctx, $existed ) {
		if ( ! empty( $ctx['role'] ) ) {
			$roles = array( $ctx['role'] );
		} elseif ( ! empty( $row['roles'] ) ) {
			$roles = array_filter( array_map( 'trim', explode( '|', $row['roles'] ) ) );
		} else {
			return;
		}
		$user     = get_userdata( $id );
		$editable = array_keys( wp_roles()->roles );
		$allowed  = array();
		foreach ( $roles as $role ) {
			if ( ! in_array( $role, $editable, true ) ) {
				$ctx['errors'][] = "Role not found on this site: {$role}";
				continue;
			}
			$caps = wp_roles()->get_role( $role )->capabilities;
			if ( ! empty( $caps['manage_options'] ) && empty( $ctx['allow_admin'] ) ) {
				$ctx['errors'][] = "{$user->user_login}: administrator-level role '{$role}' not assigned (option is off).";
				continue;
			}
			$allowed[] = $role;
		}
		if ( ! $allowed ) {
			return;
		}
		// Do not demote an existing administrator.
		if ( $existed && user_can( $user, 'manage_options' ) ) {
			return;
		}
		$user->set_role( array_shift( $allowed ) );
		foreach ( $allowed as $role ) {
			$user->add_role( $role );
		}
	}

	public function finalize_item( $id, array $row, array &$ctx ) {
		$this->import_meta( $id, $row, $ctx );
	}
}
