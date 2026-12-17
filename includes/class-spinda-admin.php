<?php
/**
 * Admin screen. Markup is a shell; assets/js/spinda.js renders the steps.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

class Spinda_Admin {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	public function menu() {
		add_menu_page( 'Spinda', 'Spinda', Spinda_Jobs::CAP, 'spinda', array( $this, 'render' ), SPINDA_URL . 'assets/icon.png', 56 );
		add_submenu_page( 'spinda', 'Spinda Export', __( 'Export', 'spinda-exportimport-data' ), Spinda_Jobs::CAP, 'spinda', array( $this, 'render' ) );
		add_submenu_page( 'spinda', 'Spinda Import', __( 'Import', 'spinda-exportimport-data' ), Spinda_Jobs::CAP, 'spinda-import', array( $this, 'render' ) );
	}

	private function page() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return in_array( $page, array( 'spinda', 'spinda-import' ), true ) ? $page : '';
	}

	public function assets() {
		if ( ! $this->page() ) {
			return;
		}
		wp_enqueue_style( 'spinda', SPINDA_URL . 'assets/css/spinda.css', array(), SPINDA_VERSION );
		wp_enqueue_script( 'spinda', SPINDA_URL . 'assets/js/spinda.js', array( 'jquery' ), SPINDA_VERSION, true );

		$types = array();
		foreach ( Spinda_Jobs::types() as $id => $type ) {
			$types[ $id ] = array(
				'label'     => $type->label(),
				'available' => $type->available(),
				'subtypes'  => $type->available() ? $type->subtypes() : array(),
				'filters'   => $type->available() ? $type->filters() : array(),
			);
		}
		wp_localize_script(
			'spinda',
			'Spinda',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'spinda' ),
				'mode'  => 'spinda' === $this->page() ? 'export' : 'import',
				'types' => $types,
			)
		);
	}

	public function render() {
		if ( ! current_user_can( Spinda_Jobs::CAP ) ) {
			return;
		}
		$export = 'spinda' === $this->page();
		?>
		<div class="wrap spinda">
			<header class="spinda-head">
				<h1>Spinda <span><?php echo esc_html( SPINDA_VERSION ); ?></span></h1>
				<nav>
					<a class="<?php echo $export ? 'is-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=spinda' ) ); ?>">Export</a>
					<a class="<?php echo $export ? '' : 'is-active'; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=spinda-import' ) ); ?>">Import</a>
				</nav>
			</header>
			<hr class="wp-header-end">
			<div id="spinda-app"><noscript>JavaScript is required.</noscript></div>
			<?php if ( $export ) : ?>
				<div class="spinda-card">
					<h2>Recent exports</h2>
					<table class="widefat striped">
						<thead><tr><th>Date</th><th>Content</th><th>Items</th><th>File</th></tr></thead>
						<tbody>
						<?php
						$history = array_reverse( (array) get_option( 'spinda_history', array() ) );
						foreach ( $history as $entry ) :
							$exists = is_file( Spinda_Jobs::dir() . $entry['token'] . '.json' );
							?>
							<tr>
								<td><?php echo esc_html( $entry['date'] ); ?></td>
								<td><?php echo esc_html( $entry['label'] ); ?></td>
								<td><?php echo (int) $entry['items']; ?></td>
								<td><?php if ( $exists ) : ?><a href="<?php echo esc_url( Spinda_Jobs::download_url( $entry['token'] ) ); ?>">Download</a><?php else : ?>Expired<?php endif; ?></td>
							</tr>
						<?php endforeach; ?>
						<?php if ( ! $history ) : ?><tr><td colspan="4">No exports yet. Files are kept for 7 days.</td></tr><?php endif; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
