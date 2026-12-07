<?php
/**
 * Media: attachment ID to URL on export, URL to attachment ID on import.
 *
 * @package Spinda
 */

defined( 'ABSPATH' ) || exit;

class Spinda_Media {

	/** Describe an attachment, or null when the ID is not an attachment. */
	public static function describe( $id ) {
		$id = (int) $id;
		if ( $id <= 0 || 'attachment' !== get_post_type( $id ) ) {
			return null;
		}
		$url = wp_get_attachment_url( $id );
		if ( ! $url ) {
			return null;
		}
		$post = get_post( $id );
		return array(
			'__spinda' => 'media',
			'url'      => $url,
			'alt'      => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'title'    => $post ? $post->post_title : '',
		);
	}

	/**
	 * Find or download the attachment for a URL.
	 *
	 * @return int Attachment ID, 0 on failure (the reason is added to $ctx['errors']).
	 */
	public static function import( $url, $parent, array &$ctx, array $info = array() ) {
		$url = esc_url_raw( trim( (string) $url ) );
		if ( '' === $url || empty( $ctx['download_media'] ) ) {
			return 0;
		}

		// Same site: reuse the existing library item.
		$local = attachment_url_to_postid( $url );
		if ( $local ) {
			return (int) $local;
		}

		$found = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'meta_key'       => '_spinda_source_url',
				'meta_value'     => $url,
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		if ( $found ) {
			return (int) $found[0];
		}

		if ( ! wp_http_validate_url( $url ) ) {
			$ctx['errors'][] = sprintf( 'Media URL rejected: %s', $url );
			return 0;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = download_url( $url, 60 );
		if ( is_wp_error( $tmp ) ) {
			$ctx['errors'][] = sprintf( 'Download failed: %s (%s)', $url, $tmp->get_error_message() );
			return 0;
		}

		$name = sanitize_file_name( rawurldecode( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) );
		$id   = media_handle_sideload(
			array(
				'name'     => $name ? $name : 'file',
				'tmp_name' => $tmp,
			),
			$parent,
			null,
			empty( $info['title'] ) ? array() : array( 'post_title' => wp_slash( $info['title'] ) )
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			$ctx['errors'][] = sprintf( 'Could not add to library: %s (%s)', $url, $id->get_error_message() );
			return 0;
		}

		update_post_meta( $id, '_spinda_source_url', wp_slash( $url ) );
		if ( ! empty( $info['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $info['alt'] ) );
		}
		++$ctx['media'];
		return (int) $id;
	}

	/** Copy files referenced in HTML from the source site and point the HTML at the copies. */
	public static function localize_html( $html, $parent, array &$ctx ) {
		$source = isset( $ctx['source_uploads'] ) ? $ctx['source_uploads'] : '';
		if ( '' === $source || empty( $ctx['localize_content'] ) || false === strpos( $html, $source ) ) {
			return $html;
		}
		$pattern = '#' . preg_quote( $source, '#' ) . '[^\s"\'<>()\\\\,]+\.[a-z0-9]{2,5}#i';
		preg_match_all( $pattern, $html, $matches );
		$map = array();
		foreach ( array_unique( $matches[0] ) as $url ) {
			$id = self::import( $url, $parent, $ctx );
			if ( $id ) {
				$map[ $url ] = wp_get_attachment_url( $id );
			}
		}
		return $map ? strtr( $html, $map ) : $html;
	}
}
