<?php
/**
 * Hester Core Import CLI Command class file.
 *
 * @package Hester Core
 * @author  Peregrine Themes <peregrinethemes@gmail.com>
 * @since   1.0.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Allows import via CLI.
 *
 * @version 1.0.0
 * @package Hester Core
 */
class Hester_Core_CLI_Import {

	/**
	 * Registers the import command.
	 *
	 * @since 1.0.0
	 */
	public static function register_commands() {

		// Import demo command.
		WP_CLI::add_command(
			'hester import demo',
			array( 'Hester_Core_CLI_Import', 'import' ),
			array(
				'shortdesc' => __( 'Imports demo content', 'hester-core' ),
				'synopsis'  => array(
					array(
						'type'        => 'positional',
						'name'        => 'demo-slug',
						'description' => 'Slug of the demo to import, e.g. shopwell/lite.',
						'optional'    => false,
						'repeating'   => false,
					),
					array(
						'type'        => 'flag',
						'name'        => 'skip-plugin-install',
						'description' => 'Do not install or activate the plugins the demo needs.',
						'optional'    => true,
					),
				),
			)
		);

		// Import demo command.
		WP_CLI::add_command(
			'hester import page',
			array( 'Hester_Core_CLI_Import', 'import_page' ),
			array(
				'shortdesc' => __( 'Imports a demo page', 'hester-core' ),
				'synopsis'  => array(
					array(
						'type'        => 'associative',
						'name'        => 'xml-file',
						'description' => 'Sanitized title of the page to import.',
						'optional'    => false,
						'repeating'   => false,
					),
				),
			)
		);
	}

	/**
	 * Runs Import command.
	 *
	 * @since 1.0.0
	 */
	public static function import( $args, $assoc_args ) {

		// Demo slugs are theme/demo: keep the slash.
		$demo_slug = strtolower( preg_replace( '#[^A-Za-z0-9/_-]#', '', $args[0] ) );

		// Load Demo Library class.
		if ( ! function_exists( 'hester_demo_library' ) ) {

			$class = HESTER_CORE_PLUGIN_DIR . 'core/admin/demo-library/class-hester-demo-library.php';

			if ( file_exists( $class ) ) {
				require_once $class;
			} else {
				WP_CLI::error( 'missing file' );
				return;
			}
		}

		$demos = (array) hester_demo_library()->get_templates();
		$demo  = null;

		// The list is not keyed by slug: find the demo.
		foreach ( $demos as $item ) {
			if ( isset( $item['slug'] ) && $item['slug'] === $demo_slug ) {
				$demo = $item;
				break;
			}
		}

		// Check if demo exists.
		if ( ! $demo ) {

			WP_CLI::error_multi_line(
				array(
					/* translators: %s Demo Slug */
					sprintf( __( '%s demo slug is not valid.', 'hester-core' ), $demo_slug ),
				)
			);

			WP_CLI\Utils\format_items( 'table', $demos, array( 'name', 'slug', 'url' ) );
			return;
		}

		// Install & Activate required plugins.
		if ( empty( $assoc_args['skip-plugin-install'] ) && ! empty( $demo['plugins'] ) && is_array( $demo['plugins'] ) ) {
			foreach ( $demo['plugins'] as $plugin ) {
				// Not every plugin is on WordPress.org: one already installed
				// only needs activating, so carry on if the install fails.
				$slug = sanitize_key( $plugin['slug'] );
				WP_CLI::runcommand( 'plugin install ' . $slug, array( 'exit_error' => false ) );
				WP_CLI::runcommand( 'plugin activate ' . $slug, array( 'exit_error' => false ) );
			}

			// Plugins activated by those commands are not loaded in this
			// process, so their post types (WooCommerce products...) would
			// be missing: import in a new process that loads them.
			// runcommand(), unlike launch_self(), keeps the environment, which
			// can hold the database settings; pass the user and site on.
			WP_CLI::runcommand(
				sprintf(
					'hester import demo %s --skip-plugin-install --user=%d --url=%s',
					$demo_slug,
					get_current_user_id(),
					get_site_url()
				)
			);
			return;
		}

		// Hester allows and cleans SVG uploads only in wp-admin: do the same
		// here, or the demo's SVG images and logos can't be imported.
		if ( function_exists( 'hester_core_admin' ) ) {
			require_once HESTER_CORE_PLUGIN_DIR . 'lib/svg-sanitize/src/svg-sanitize.php';
			add_filter( 'upload_mimes', array( hester_core_admin(), 'allow_svg_uploads' ) );
			add_filter( 'wp_handle_upload_prefilter', array( hester_core_admin(), 'sanitize_svg_upload' ) );
		}

		// Configure import paths.
		$response = hester_demo_importer()->configure_paths( $demo_slug );

		if ( is_wp_error( $response ) ) {
			WP_CLI::error( $response->get_error_message() );
			return;
		}

		foreach ( self::get_import_steps( $demo ) as $step ) {

			if ( 'wpforms' === $step && ! in_array( 'wpforms-lite', wp_list_pluck( is_array( $demo['plugins'] ) ? $demo['plugins'] : array(), 'slug' ), true ) ) {
				continue;
			}

			/* translators: %s import step */
			WP_CLI::log( sprintf( __( 'Importing %s...', 'hester-core' ), $step ) );

			$args = array();

			if ( 'content' === $step ) {
				$args = array(
					// should we import attachments?
					true,
				);
			}

			// Call import step function. Media runs in batches: repeat it.
			do {
				$response = call_user_func_array( array( hester_demo_importer(), 'import_' . $step ), $args );

				if ( is_array( $response ) && isset( $response['total'] ) ) {
					/* translators: 1: imported count, 2: total count */
					WP_CLI::log( sprintf( __( 'Media: %1$d of %2$d', 'hester-core' ), $response['imported'], $response['total'] ) );
				}
			} while ( is_array( $response ) && ! empty( $response['remaining'] ) );

			if ( is_wp_error( $response ) ) {
				WP_CLI::warning( $response->get_error_message() );
			}
		}

		WP_CLI::log( sprintf( __( 'Demo import complete.', 'hester-core' ), $step ) );
	}

	/**
	 * Import steps array.
	 *
	 * @since 1.0.0
	 *
	 * @param array $demo Array of demo details.
	 */
	public static function get_import_steps( $demo = '' ) {

		$steps = array(
			'started',
			'customizer',
			'wpforms',
			'attachments',
			'content',
			'widgets',
			'options',
			'completed',
		);

		return $steps;
	}

	/**
	 * Import a demo page.
	 *
	 * @since 1.0.2
	 */
	public static function import_page( $args, $assoc_args ) {

		$xml_file = isset( $assoc_args['xml-file'] ) ? $assoc_args['xml-file'] : false;

		if ( ! $xml_file ) {
			WP_CLI::error( '--xml-file="<path>" required' );
			return;
		}

		$attachments = isset( $assoc_args['attachments'] ) ? boolval( $assoc_args['attachments'] ) : true;

		// Load Demo Library class.
		if ( ! function_exists( 'hester_demo_importer' ) ) {

			$class = HESTER_CORE_PLUGIN_DIR . 'core/admin/demo-library/class-hester-demo-importer.php';

			if ( file_exists( $class ) ) {
				require_once $class;
			} else {
				WP_CLI::error( 'missing file' );
				return;
			}
		}

		if ( ! is_file( $xml_file ) ) {

			// Get upload dir.
			$upload_dir = wp_upload_dir();

			// Check upload folder permission.
			if ( ! wp_is_writable( trailingslashit( $upload_dir['basedir'] ) ) ) {
				WP_CLI::error( __( 'Upload folder not writable.', 'hester-core' ) );
				return;
			}

			$to = trailingslashit( $upload_dir['basedir'] ) . 'hester/pages/' . basename( $xml_file );

			$xml_file = hester_demo_importer()->download( $xml_file, $to );

			if ( is_wp_error( $xml_file ) ) {
				WP_CLI::error( $xml_file->get_error_message() );
				return;
			}
		}

		$import = hester_demo_importer()->process_import_content( $xml_file, true );

		if ( is_wp_error( $import ) ) {
			WP_CLI::error( $import->get_error_message() );
			return;
		}

		WP_CLI::success( __( 'Page imported.', 'hester-core' ) );
	}
}
