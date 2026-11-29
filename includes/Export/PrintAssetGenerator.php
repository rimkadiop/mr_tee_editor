<?php
/**
 * Mr. Tee Editor - High-Resolution Print Asset Generator
 *
 * Persists 300 DPI transparent raster PNGs and standalone vector SVG files
 * to disk in `wp-content/uploads/mr_tee_editor/` with robust sanitization.
 *
 * @package MrTeeEditor\Export
 */

namespace MrTeeEditor\Export;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PrintAssetGenerator {

	/**
	 * Track root upload directories already hardened in this request.
	 *
	 * @var array<string, bool>
	 */
	private static $hardened_roots = array();

	/**
	 * Maximum decoded raster size accepted by save_base64_png() (5 MB).
	 */
	const MAX_BASE64_PNG_BYTES = 5242880;

	/**
	 * Ensure the root `mr_tee_editor` upload directory contains security `index.php`
	 * and `.htaccess` files (forcing nosniff and sandboxing SVG responses).
	 *
	 * @param string $root_dir Absolute path to `uploads/mr_tee_editor`.
	 */
	private static function harden_root_upload_dir( $root_dir ) {
		if ( isset( self::$hardened_roots[ $root_dir ] ) ) {
			return;
		}
		if ( ! file_exists( $root_dir ) ) {
			wp_mkdir_p( $root_dir );
		}
		if ( ! is_dir( $root_dir ) ) {
			return;
		}

		$index_file = trailingslashit( $root_dir ) . 'index.php';
		if ( ! file_exists( $index_file ) ) {
			@file_put_contents( $index_file, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$htaccess_file = trailingslashit( $root_dir ) . '.htaccess';
		if ( ! file_exists( $htaccess_file ) ) {
			$rules = "# Mr. Tee Editor - Upload Directory Security\n"
				. "<IfModule mod_headers.c>\n"
				. "    Header always set X-Content-Type-Options \"nosniff\"\n"
				. "    <FilesMatch \"\\.svgz?$\">\n"
				. "        Header always set Content-Security-Policy \"sandbox\"\n"
				. "        Header always set X-Content-Type-Options \"nosniff\"\n"
				. "    </FilesMatch>\n"
				. "</IfModule>\n";
			@file_put_contents( $htaccess_file, $rules ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		}

		self::$hardened_roots[ $root_dir ] = true;
	}

	/**
	 * Get or create the base upload directory for Mr. Tee Editor assets.
	 *
	 * Rejects any path traversal (`..`) segments and ensures the root upload
	 * directory is hardened with `index.php` and `.htaccess`.
	 *
	 * @param string $sub_dir Subdirectory path (e.g. 'orders/19310').
	 * @return array{dir: string, url: string}
	 */
	public static function get_upload_dir( $sub_dir = '' ) {
		$wp_upload = wp_upload_dir();
		$root_dir  = trailingslashit( $wp_upload['basedir'] ) . 'mr_tee_editor';
		$root_url  = trailingslashit( $wp_upload['baseurl'] ) . 'mr_tee_editor';

		self::harden_root_upload_dir( $root_dir );

		$base_dir = $root_dir;
		$base_url = $root_url;

		if ( ! empty( $sub_dir ) && is_string( $sub_dir ) ) {
			$normalized    = str_replace( '\\', '/', $sub_dir );
			$raw_segments  = explode( '/', trim( $normalized, '/' ) );
			$safe_segments = array();
			$has_traversal = false;

			foreach ( $raw_segments as $segment ) {
				if ( '' === $segment || '.' === $segment ) {
					continue;
				}
				if ( '..' === $segment || false !== strpos( $segment, '..' ) ) {
					$has_traversal = true;
					break;
				}
				$clean = preg_replace( '/[^a-zA-Z0-9_-]/', '', $segment );
				if ( '' !== $clean ) {
					$safe_segments[] = $clean;
				}
			}

			if ( ! $has_traversal && ! empty( $safe_segments ) ) {
				$rel_path  = implode( '/', $safe_segments );
				$base_dir .= '/' . $rel_path;
				$base_url .= '/' . $rel_path;
			}
		}

		if ( ! file_exists( $base_dir ) ) {
			wp_mkdir_p( $base_dir );
		}

		return array(
			'dir' => $base_dir,
			'url' => $base_url,
		);
	}

	/**
	 * Store a base64 encoded raster image file to disk with strict size & MIME validation.
	 *
	 * @param string $b64_data Base64 image data string (with or without data:image/png;base64, prefix).
	 * @param string $sub_dir  Subdirectory (e.g. 'orders/19310').
	 * @param string $filename Target filename (e.g. 'print_300dpi.png').
	 * @return array{file: string, url: string}|false
	 */
	public static function save_base64_png( $b64_data, $sub_dir, $filename ) {
		if ( empty( $b64_data ) || ! is_string( $b64_data ) ) {
			return false;
		}
		if ( is_string( $sub_dir ) && false !== strpos( str_replace( '\\', '/', $sub_dir ), '..' ) ) {
			return false;
		}

		if ( false !== strpos( $b64_data, 'base64,' ) ) {
			$parts    = explode( 'base64,', $b64_data, 2 );
			$b64_data = $parts[1];
		}

		$clean_b64 = preg_replace( '/\s+/', '', $b64_data );
		if ( ! is_string( $clean_b64 ) || '' === $clean_b64 ) {
			return false;
		}

		// Pre-check encoded byte budget before decoding to prevent OOM on oversized payloads.
		$max_encoded_len = (int) ceil( self::MAX_BASE64_PNG_BYTES * 4 / 3 ) + 4;
		if ( strlen( $clean_b64 ) > $max_encoded_len ) {
			return false;
		}

		$binary = base64_decode( $clean_b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $binary || '' === $binary || strlen( $binary ) > self::MAX_BASE64_PNG_BYTES ) {
			return false;
		}

		$img_info = @getimagesizefromstring( $binary ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $img_info || empty( $img_info['mime'] ) || 0 !== strpos( (string) $img_info['mime'], 'image/' ) ) {
			return false;
		}

		$safe_name = sanitize_file_name( basename( (string) $filename ) );
		if ( '' === $safe_name ) {
			return false;
		}

		$paths = self::get_upload_dir( $sub_dir );
		$file  = trailingslashit( $paths['dir'] ) . $safe_name;
		$url   = trailingslashit( $paths['url'] ) . $safe_name;

		$saved = file_put_contents( $file, $binary ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === $saved ) {
			return false;
		}

		return array(
			'file' => $file,
			'url'  => $url,
		);
	}

	/**
	 * Daily cron hook for cleaning abandoned designs, customer uploads, and stale chunk files.
	 */
	const CLEANUP_CRON_HOOK = 'mr_tee_uploads_cleanup_cron';

	/**
	 * Register daily cron hook for orphan upload cleanup.
	 */
	public static function register_hooks() {
		add_action( self::CLEANUP_CRON_HOOK, array( __CLASS__, 'cleanup_orphan_uploads' ) );
		if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::CLEANUP_CRON_HOOK ) ) {
			wp_schedule_event( time() + ( 2 * HOUR_IN_SECONDS ), 'daily', self::CLEANUP_CRON_HOOK );
		}
	}

	/**
	 * Unschedule orphan upload cleanup cron hook (called on plugin deactivation).
	 */
	public static function unschedule_cron() {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::CLEANUP_CRON_HOOK );
		}
	}

	/**
	 * Daily cron cleanup for:
	 * 1. Interrupted chunk upload artifacts (`.part_*`, `.assembled_*`) older than 6 hours.
	 * 2. Abandoned `designs/mrtee_*` directories not referenced by any saved WooCommerce order or active session.
	 * 3. Abandoned `customer_uploads/YYYY-MM/*` files not referenced by any order, product config, or active session.
	 *
	 * Never touches `fonts/` or `font-cache/`.
	 */
	public static function cleanup_orphan_uploads() {
		$wp_upload = wp_upload_dir();
		if ( empty( $wp_upload['basedir'] ) ) {
			return;
		}
		$root_dir = trailingslashit( $wp_upload['basedir'] ) . 'mr_tee_editor';
		if ( ! is_dir( $root_dir ) ) {
			return;
		}

		$ai_settings = class_exists( '\MrTeeEditor\Registry\AiRegistry' ) ? \MrTeeEditor\Registry\AiRegistry::get_settings() : array();
		$default_day = ! empty( $ai_settings['cleanup_days'] ) ? max( 1, (int) $ai_settings['cleanup_days'] ) : 14;
		$days        = max( 1, (int) apply_filters( 'mr_tee_orphan_upload_retention_days', $default_day ) );
		$cutoff      = time() - ( $days * DAY_IN_SECONDS );
		$chunk_cut   = time() - ( 6 * HOUR_IN_SECONDS );

		$designs_dir  = trailingslashit( $root_dir ) . 'designs';
		$customer_dir = trailingslashit( $root_dir ) . 'customer_uploads';

		// 1. Clean interrupted chunk files (.part_* / .assembled_*) older than 6 hours.
		self::cleanup_stale_chunk_files( $designs_dir, $chunk_cut, 200 );
		self::cleanup_stale_chunk_files( $customer_dir, $chunk_cut, 200 );

		// 2. Clean abandoned designs/mrtee_* directories older than retention window.
		if ( is_dir( $designs_dir ) ) {
			$protected_keys = self::collect_protected_design_keys();
			self::cleanup_abandoned_design_dirs( $designs_dir, $cutoff, $protected_keys, 100 );
		}

		// 3. Clean abandoned customer_uploads/YYYY-MM/* files older than retention window.
		if ( is_dir( $customer_dir ) ) {
			$protected_files = self::collect_protected_customer_uploads();
			self::cleanup_abandoned_customer_uploads( $customer_dir, $cutoff, $protected_files, 150 );
		}
	}

	/**
	 * Unlink stale `.part_*` and `.assembled_*` temporary chunk files older than `$cutoff`.
	 *
	 * @param string $base_dir Directory to scan.
	 * @param int    $cutoff   Unix timestamp cutoff.
	 * @param int    $max_del  Max files to unlink per pass.
	 */
	private static function cleanup_stale_chunk_files( $base_dir, $cutoff, $max_del = 200 ) {
		if ( ! is_dir( $base_dir ) ) {
			return;
		}
		try {
			$iter = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $base_dir, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::LEAVES_ONLY
			);
		} catch ( \Exception $e ) {
			return;
		}

		$deleted = 0;
		$scanned = 0;
		foreach ( $iter as $entry ) {
			if ( $deleted >= $max_del || $scanned >= 3000 ) {
				break;
			}
			$scanned++;
			if ( ! $entry->isFile() ) {
				continue;
			}
			$name = $entry->getFilename();
			if ( 0 !== strpos( $name, '.part_' ) && 0 !== strpos( $name, '.assembled_' ) ) {
				continue;
			}
			if ( $entry->getMTime() < $cutoff && @unlink( $entry->getPathname() ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
				$deleted++;
			}
		}
	}

	/**
	 * Batch-collect all `mrtee_*` design keys referenced by saved WooCommerce orders or active cart sessions.
	 *
	 * @return array<string, bool>
	 */
	private static function collect_protected_design_keys() {
		global $wpdb;

		$protected = array();
		$extract   = static function ( $rows ) use ( &$protected ) {
			if ( ! is_array( $rows ) ) {
				return;
			}
			foreach ( $rows as $val ) {
				if ( ! is_string( $val ) || '' === $val ) {
					continue;
				}
				if ( preg_match_all( '/\bmrtee_[a-zA-Z0-9_-]{8,64}\b/', $val, $matches ) ) {
					foreach ( $matches[0] as $key ) {
						$protected[ $key ] = true;
					}
				}
			}
		};

		$order_meta_table = $wpdb->prefix . 'woocommerce_order_itemmeta';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $order_meta_table ) ) === $order_meta_table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				"SELECT meta_value FROM {$order_meta_table} WHERE meta_key = '_mr_tee_editor_data'" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			);
			$extract( $rows );
		}

		$sessions_table = $wpdb->prefix . 'woocommerce_sessions';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sessions_table ) ) === $sessions_table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT session_value FROM {$sessions_table} WHERE session_expiry > %d AND session_value LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					time(),
					'%' . $wpdb->esc_like( 'mrtee_' ) . '%'
				)
			);
			$extract( $rows );
		}

		return $protected;
	}

	/**
	 * Remove abandoned `designs/mrtee_*` directories whose newest modification is older than `$cutoff`.
	 *
	 * @param string              $designs_dir    Absolute path to `uploads/mr_tee_editor/designs`.
	 * @param int                 $cutoff         Unix timestamp cutoff.
	 * @param array<string, bool> $protected_keys Protected design keys map.
	 * @param int                 $max_dirs       Max directories to remove per run.
	 */
	private static function cleanup_abandoned_design_dirs( $designs_dir, $cutoff, array $protected_keys, $max_dirs = 100 ) {
		$root_real = realpath( $designs_dir );
		if ( false === $root_real ) {
			return;
		}

		$entries = @scandir( $designs_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $entries ) ) {
			return;
		}

		$removed = 0;
		$scanned = 0;
		foreach ( $entries as $entry ) {
			if ( $removed >= $max_dirs || $scanned >= 1500 ) {
				break;
			}
			if ( '.' === $entry || '..' === $entry || ! preg_match( '/^mrtee_[a-zA-Z0-9_-]{8,64}$/', $entry ) ) {
				continue;
			}
			$scanned++;
			if ( isset( $protected_keys[ $entry ] ) ) {
				continue;
			}

			$dir_path = trailingslashit( $designs_dir ) . $entry;
			if ( ! is_dir( $dir_path ) ) {
				continue;
			}
			$dir_real = realpath( $dir_path );
			if ( false === $dir_real || 0 !== strpos( $dir_real, $root_real . DIRECTORY_SEPARATOR ) ) {
				continue;
			}

			// Verify newest file mtime inside the directory is also older than cutoff.
			$latest_mtime = (int) @filemtime( $dir_real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$files        = array();
			try {
				$it = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $dir_real, \FilesystemIterator::SKIP_DOTS ),
					\RecursiveIteratorIterator::CHILD_FIRST
				);
				foreach ( $it as $child ) {
					$latest_mtime = max( $latest_mtime, (int) $child->getMTime() );
					$files[]      = $child;
				}
			} catch ( \Exception $e ) {
				continue;
			}

			if ( $latest_mtime >= $cutoff ) {
				continue;
			}

			foreach ( $files as $child ) {
				if ( $child->isDir() ) {
					@rmdir( $child->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
				} else {
					@unlink( $child->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
			if ( @rmdir( $dir_real ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
				$removed++;
			}
		}
	}

	/**
	 * Batch-collect all customer upload filenames referenced in orders, product configs, or active sessions.
	 *
	 * @return array<string, bool>
	 */
	private static function collect_protected_customer_uploads() {
		global $wpdb;

		$protected = array();
		$extract   = static function ( $rows ) use ( &$protected ) {
			if ( ! is_array( $rows ) ) {
				return;
			}
			foreach ( $rows as $val ) {
				if ( ! is_string( $val ) || '' === $val ) {
					continue;
				}
				if ( preg_match_all( '#customer_uploads/[0-9]{4}-[0-9]{2}/([^"\'\s<>\\\\)]+)#i', $val, $matches ) ) {
					foreach ( $matches[1] as $fn ) {
						$clean_fn = strtolower( basename( (string) rawurldecode( $fn ) ) );
						if ( '' !== $clean_fn ) {
							$protected[ $clean_fn ] = true;
						}
					}
				}
			}
		};

		$like             = '%' . $wpdb->esc_like( 'customer_uploads/' ) . '%';
		$order_meta_table = $wpdb->prefix . 'woocommerce_order_itemmeta';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $order_meta_table ) ) === $order_meta_table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT meta_value FROM {$order_meta_table} WHERE meta_key = '_mr_tee_editor_data' AND meta_value LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$like
				)
			);
			$extract( $rows );
		}

		if ( ! empty( $wpdb->postmeta ) ) {
			$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_mr_tee_config' AND meta_value LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$like
				)
			);
			$extract( $rows );
		}

		$sessions_table = $wpdb->prefix . 'woocommerce_sessions';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sessions_table ) ) === $sessions_table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT session_value FROM {$sessions_table} WHERE session_expiry > %d AND session_value LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					time(),
					$like
				)
			);
			$extract( $rows );
		}

		return $protected;
	}

	/**
	 * Remove unreferenced `customer_uploads/YYYY-MM/*` files older than `$cutoff` and prune empty subdirs.
	 *
	 * @param string              $customer_dir    Absolute path to `uploads/mr_tee_editor/customer_uploads`.
	 * @param int                 $cutoff          Unix timestamp cutoff.
	 * @param array<string, bool> $protected_files Protected lowercase basenames map.
	 * @param int                 $max_del         Max files to delete per run.
	 */
	private static function cleanup_abandoned_customer_uploads( $customer_dir, $cutoff, array $protected_files, $max_del = 150 ) {
		$root_real = realpath( $customer_dir );
		if ( false === $root_real ) {
			return;
		}

		try {
			$iter = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $customer_dir, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
		} catch ( \Exception $e ) {
			return;
		}

		$deleted = 0;
		$scanned = 0;
		foreach ( $iter as $entry ) {
			if ( $deleted >= $max_del || $scanned >= 2000 ) {
				break;
			}
			$scanned++;

			if ( $entry->isDir() ) {
				$dp = $entry->getPathname();
				if ( realpath( $dp ) !== $root_real ) {
					@rmdir( $dp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged
				}
				continue;
			}

			if ( ! $entry->isFile() || $entry->getMTime() >= $cutoff ) {
				continue;
			}

			$basename = $entry->getFilename();
			if ( 'index.php' === $basename || '.htaccess' === $basename ) {
				continue;
			}
			if ( isset( $protected_files[ strtolower( $basename ) ] ) ) {
				continue;
			}

			if ( @unlink( $entry->getPathname() ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
				$deleted++;
			}
		}
	}
}
