<?php
/**
 * Point a demo's links and images at the site it was imported into.
 *
 * Demo content refers to the demo site (for example
 * https://demo.peregrine-themes.com/shopwell/): images in Elementor data,
 * logos in the Customizer, links in menus and widgets. Left alone, every
 * visitor of the imported site loads those images from the demo server and
 * links send them to the demo. After an import, this rewrites those URLs:
 *
 * - Uploads of any demo on the host, including multisite `sites/{id}/`
 *   paths, point to this site's uploads folder. A file the import did not download
 *   is fetched once into the same place; if that fails the URL is kept.
 * - Other URLs of the demo's own network point to the same path on this
 *   site; links to other demos are kept.
 * - Email addresses at the demo host use this site's domain.
 *
 * It covers post content and excerpts, post and term meta (plain, JSON
 * escaped and serialized values), the theme's Customizer settings and
 * widgets. Only values that contain the demo host are read.
 *
 * @package Hester Core
 * @since   1.2.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rewrites demo URLs after a demo import.
 */
class Hester_Demo_URL_Rewriter {

	/**
	 * Demo host, e.g. demo.peregrine-themes.com.
	 *
	 * @var string
	 */
	private $host;

	/**
	 * Path of the demo network root, e.g. /shopwell. Empty for a host root.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Path segments under the root that are other sites of the demo network
	 * (e.g. lite, pro-v1), so their links map to this site's root too.
	 *
	 * @var string[]
	 */
	private $subsites = array();

	/**
	 * Local uploads folder and URL.
	 *
	 * @var array
	 */
	private $uploads;

	/**
	 * Upload files already checked or fetched: relative path => bool.
	 *
	 * @var array
	 */
	private $files = array();

	/**
	 * Time after which no more files are fetched (microtime), 0 for none.
	 *
	 * @var float
	 */
	private $deadline = 0;

	/**
	 * Whether a file was left to fetch because time ran out.
	 *
	 * @var bool
	 */
	private $incomplete = false;

	/**
	 * Set up from the demo's URL.
	 *
	 * @param string $demo_url Demo site URL, e.g. https://demo.peregrine-themes.com/shopwell/.
	 * @param float  $seconds  Time to spend fetching files, 0 for no limit. URLs of
	 *                         files left to fetch are kept; run again to finish.
	 */
	public function __construct( $demo_url, $seconds = 0 ) {
		$this->deadline = $seconds ? microtime( true ) + $seconds : 0;

		$this->host    = strtolower( (string) wp_parse_url( $demo_url, PHP_URL_HOST ) );
		$this->uploads = wp_upload_dir();

		// A demo network lives under its first path segment: /shopwell/lite/
		// and /shopwell/ are sites of the same network.
		$path       = trim( (string) wp_parse_url( $demo_url, PHP_URL_PATH ), '/' );
		$segments   = '' === $path ? array() : explode( '/', $path );
		$this->root = $segments ? '/' . $segments[0] : '';

		if ( isset( $segments[1] ) ) {
			$this->subsites[] = $segments[1];
		}
	}

	/**
	 * Add other sites of the demo network, from other demo URLs of the theme
	 * (e.g. https://demo.peregrine-themes.com/shopwell/lite/).
	 *
	 * @param string[] $urls Demo URLs.
	 */
	public function add_network_sites( $urls ) {
		foreach ( (array) $urls as $url ) {
			$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
			$seg  = '' === $path ? array() : explode( '/', $path );

			if ( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === $this->host && isset( $seg[1] ) && '/' . $seg[0] === $this->root ) {
				$this->subsites[] = strtolower( $seg[1] );
			}
		}
		$this->subsites = array_unique( $this->subsites );
	}

	/**
	 * Whether the last run left files to fetch because time ran out.
	 *
	 * @return bool
	 */
	public function is_complete() {
		return ! $this->incomplete;
	}

	/**
	 * Rewrite demo URLs everywhere a demo import writes them.
	 *
	 * @return int Number of rows changed.
	 */
	public function run() {
		global $wpdb;

		if ( '' === $this->host || ! empty( $this->uploads['error'] ) ) {
			return 0;
		}

		$like = '%' . $wpdb->esc_like( $this->host ) . '%';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$posts    = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content, post_excerpt FROM {$wpdb->posts} WHERE post_content LIKE %s OR post_excerpt LIKE %s", $like, $like ) );
		$postmeta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_value LIKE %s", $like ) );
		$termmeta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, term_id, meta_value FROM {$wpdb->termmeta} WHERE meta_value LIKE %s", $like ) );
		$options  = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_value LIKE %s AND ( option_name = %s OR option_name LIKE %s )", $like, 'theme_mods_' . get_option( 'stylesheet' ), $wpdb->esc_like( 'widget_' ) . '%' ) );
		// phpcs:enable

		// Learn the network's other sites from every value first, so a link
		// such as /shopwell/lite/shop/ maps to /shop/ wherever it appears.
		foreach ( $posts as $row ) {
			$this->find_subsites( $row->post_content . $row->post_excerpt );
		}
		foreach ( array_merge( $postmeta, $termmeta ) as $row ) {
			$this->find_subsites( $row->meta_value );
		}
		foreach ( $options as $name ) {
			$this->find_subsites( maybe_serialize( get_option( $name ) ) );
		}

		$changed = 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		foreach ( $posts as $row ) {
			$content = $this->rewrite( $row->post_content );
			$excerpt = $this->rewrite( $row->post_excerpt );

			if ( $content !== $row->post_content || $excerpt !== $row->post_excerpt ) {
				$wpdb->update(
					$wpdb->posts,
					array(
						'post_content' => $content,
						'post_excerpt' => $excerpt,
					),
					array( 'ID' => $row->ID )
				);
				clean_post_cache( $row->ID );
				++$changed;
			}
		}

		foreach ( array(
			'post' => $postmeta,
			'term' => $termmeta,
		) as $type => $rows ) {
			$table = 'post' === $type ? $wpdb->postmeta : $wpdb->termmeta;
			$id    = 'post' === $type ? 'post_id' : 'term_id';

			foreach ( $rows as $row ) {
				$value = $this->rewrite_stored( $row->meta_value );

				if ( $value !== $row->meta_value ) {
					$wpdb->update( $table, array( 'meta_value' => $value ), array( 'meta_id' => $row->meta_id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					wp_cache_delete( $row->$id, $type . '_meta' );
					++$changed;
				}
			}
		}
		// phpcs:enable

		foreach ( $options as $name ) {
			$value = get_option( $name );
			$new   = $this->rewrite_value( $value );

			if ( $new !== $value ) {
				update_option( $name, $new );
				++$changed;
			}
		}

		// Elementor keeps rendered CSS and element HTML with the old URLs.
		if ( $changed && class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}

		return $changed;
	}

	/**
	 * Rewrite a value as stored in the database: serialized data is
	 * rewritten inside and serialized again, so string lengths stay right.
	 *
	 * @param string $stored Raw meta or option value.
	 * @return string
	 */
	private function rewrite_stored( $stored ) {
		if ( is_serialized( $stored ) ) {
			$value = @unserialize( trim( $stored ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

			if ( false === $value && 'b:0;' !== trim( $stored ) ) {
				return $stored;
			}

			return serialize( $this->rewrite_value( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		}

		return $this->rewrite( $stored );
	}

	/**
	 * Rewrite every string in a value, arrays included.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private function rewrite_value( $value ) {
		if ( is_string( $value ) ) {
			return $this->rewrite( $value );
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = $this->rewrite_value( $item );
			}
		}

		return $value;
	}

	/**
	 * Pattern for a demo URL, with plain or JSON-escaped (\/) slashes.
	 *
	 * @return string
	 */
	private function pattern() {
		return '#(?:https?:)?(?:\\\\?/){2}' . preg_quote( $this->host, '#' ) . '((?:\\\\?/[A-Za-z0-9._~%!$&+=:@-]*)*)#i';
	}

	/**
	 * Note the network's other sites named in a value: a path such as
	 * /shopwell/lite/wp-content/ means `lite` is one of them.
	 *
	 * @param string $text Text.
	 */
	private function find_subsites( $text ) {
		if ( ! is_string( $text ) || false === stripos( $text, $this->host ) ) {
			return;
		}

		$root = preg_quote( $this->root, '#' );

		if ( preg_match_all( '#' . preg_quote( $this->host, '#' ) . $root . '/([a-z0-9-]+)/wp-(?:content|includes)/#i', str_replace( '\/', '/', $text ), $m ) ) {
			$this->subsites = array_unique( array_merge( $this->subsites, array_map( 'strtolower', $m[1] ) ) );
		}
	}

	/**
	 * Rewrite the demo URLs in a string.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public function rewrite( $text ) {
		if ( ! is_string( $text ) || '' === $this->host || false === stripos( $text, $this->host ) ) {
			return $text;
		}

		// Mail sent as wordpress@demo-host, e.g. a contact form's sender,
		// would claim to come from the demo's domain: use this site's.
		$text = preg_replace( '#(?<=[A-Za-z0-9._%+-])@' . preg_quote( $this->host, '#' ) . '\b#i', '@' . $this->mail_domain(), $text );

		return preg_replace_callback(
			$this->pattern(),
			function ( $m ) {
				$escaped = false !== strpos( $m[0], '\/' );
				$path    = str_replace( '\/', '/', $m[1] );
				$new     = $this->map_path( $path );

				if ( null === $new ) {
					return $m[0];
				}

				return $escaped ? str_replace( '/', '\/', $new ) : $new;
			},
			$text
		);
	}

	/**
	 * This site's domain for email addresses, as WordPress uses for its own
	 * wordpress@ sender.
	 *
	 * @return string
	 */
	private function mail_domain() {
		$domain = strtolower( (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) );

		return 0 === strpos( $domain, 'www.' ) ? substr( $domain, 4 ) : $domain;
	}

	/**
	 * This site's URL for a path on the demo host.
	 *
	 * @param string $path Path on the demo host, e.g. /shopwell/lite/shop/.
	 * @return string|null Null to leave the URL as it is.
	 */
	private function map_path( $path ) {

		// Uploads of any demo on the host, including a multisite network's
		// sites/{id}/ folders: demo content sometimes embeds another demo's
		// images, and those would still load from the demo server.
		if ( preg_match( '#^(?:/[A-Za-z0-9._-]+)*?/wp-content/uploads/(?:sites/\d+/)?(.+)$#i', $path, $m ) ) {
			$relative = $m[1];

			if ( ! $this->ensure_upload( $relative, $path ) ) {
				return null;
			}

			return trailingslashit( $this->uploads['baseurl'] ) . $relative;
		}

		// Links: only the demo network's own pages, not another theme's demo.
		if ( '' !== $this->root ) {
			if ( 0 !== stripos( $path . '/', $this->root . '/' ) ) {
				return null;
			}
			$path = (string) substr( $path, strlen( $this->root ) );
		}

		// Drop a network site prefix: /lite/shop/ is /shop/ here.
		if ( preg_match( '#^/([a-z0-9-]+)(/.*)?$#i', $path, $m ) && in_array( strtolower( $m[1] ), $this->subsites, true ) ) {
			$path = isset( $m[2] ) ? $m[2] : '/';
		}

		// A post link in date-based permalinks, e.g. /2024/02/21/post-name/:
		// link to the imported post, whatever permalinks this site uses.
		if ( preg_match( '#^/\d{4}/\d{2}/(?:\d{2}/)?([^/]+)/?$#', $path, $m ) ) {
			$post = get_page_by_path( $m[1], OBJECT, 'post' );

			if ( $post ) {
				return get_permalink( $post );
			}
		}

		return home_url( '' === $path ? '/' : $path );
	}

	/**
	 * Make sure an upload exists locally, fetching it from the demo once if
	 * the import did not download it.
	 *
	 * @param string $relative Path inside the uploads folder, e.g. 2024/11/logo.svg.
	 * @param string $path     Path of the file on the demo host.
	 * @return bool Whether the file is available locally.
	 */
	private function ensure_upload( $relative, $path ) {
		if ( isset( $this->files[ $relative ] ) ) {
			return $this->files[ $relative ];
		}

		$this->files[ $relative ] = false;

		// No path tricks, and only file types WordPress allows to upload.
		if ( false !== strpos( $relative, '..' ) ) {
			return false;
		}

		$file = trailingslashit( $this->uploads['basedir'] ) . $relative;

		if ( file_exists( $file ) ) {
			$this->files[ $relative ] = true;
			return true;
		}

		// File types WordPress allows to upload, and web fonts, which the
		// Font Library keeps in uploads/fonts/ but uploads don't allow.
		$type = wp_check_filetype( $file );
		$ext  = strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );
		if ( empty( $type['ext'] ) && ! in_array( $ext, array( 'woff', 'woff2', 'ttf', 'otf' ), true ) ) {
			return false;
		}

		// Out of time: keep this URL for the next run.
		if ( $this->deadline && microtime( true ) > $this->deadline ) {
			$this->incomplete = true;
			unset( $this->files[ $relative ] );
			return false;
		}

		$response = wp_safe_remote_get( 'https://' . $this->host . $path, array( 'timeout' => 30 ) );
		$body     = wp_remote_retrieve_body( $response );

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) || '' === $body ) {
			return false;
		}

		if ( 'svg' === $ext ) {
			if ( ! class_exists( '\HesterCoreVendor\enshrined\svgSanitize\Sanitizer' ) ) {
				return false;
			}
			$sanitizer = new \HesterCoreVendor\enshrined\svgSanitize\Sanitizer();
			$body      = $sanitizer->sanitize( $body );
			if ( empty( $body ) ) {
				return false;
			}
		}

		if ( ! wp_mkdir_p( dirname( $file ) ) || false === file_put_contents( $file, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return false;
		}

		$this->files[ $relative ] = true;

		return true;
	}
}
