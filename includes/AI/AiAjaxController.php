<?php
/**
 * Mr. Tee Editor - AI AJAX Controller
 *
 * Handles:
 * - Storefront AI generation (`mr_tee_ai_generate`) & async recovery polling (`mr_tee_ai_poll`):
 *   Reads hidden admin prompt, hidden reference image(s), selected AI model, and defined field
 *   box geometry strictly server-side from product config — NEVER exposed to the browser.
 * - Admin live test (`mr_tee_ai_admin_test`): allows testing a field's prompt & reference swap
 *   directly in the Product Configurator before saving/publishing.
 * - Admin AI Manager CRUD (`mr_tee_ai_save_settings`, `mr_tee_ai_save_model`,
 *   `mr_tee_ai_delete_model`, `mr_tee_ai_set_default_model`, `mr_tee_ai_test_connection`).
 *
 * @package MrTeeEditor\AI
 */

namespace MrTeeEditor\AI;

use MrTeeEditor\Domain\SceneGraphSchema;
use MrTeeEditor\Registry\AiRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AiAjaxController {

	/**
	 * Register all AI AJAX hooks.
	 */
	public static function register_hooks() {
		// Storefront generation & async task polling (available to guests & logged-in shoppers).
		add_action( 'wp_ajax_mr_tee_ai_generate', array( __CLASS__, 'handle_storefront_generate' ) );
		add_action( 'wp_ajax_nopriv_mr_tee_ai_generate', array( __CLASS__, 'handle_storefront_generate' ) );
		add_action( 'wp_ajax_mr_tee_ai_poll', array( __CLASS__, 'handle_poll_task' ) );
		add_action( 'wp_ajax_nopriv_mr_tee_ai_poll', array( __CLASS__, 'handle_poll_task' ) );

		// Admin-only Product Studio test & Global AI Manager CRUD.
		add_action( 'wp_ajax_mr_tee_ai_admin_test', array( __CLASS__, 'handle_admin_test_field' ) );
		add_action( 'wp_ajax_mr_tee_ai_save_settings', array( __CLASS__, 'handle_admin_save_settings' ) );
		add_action( 'wp_ajax_mr_tee_ai_save_model', array( __CLASS__, 'handle_admin_save_model' ) );
		add_action( 'wp_ajax_mr_tee_ai_inspect_model', array( __CLASS__, 'handle_admin_inspect_model' ) );
		add_action( 'wp_ajax_mr_tee_ai_sync_model', array( __CLASS__, 'handle_admin_sync_model' ) );
		add_action( 'wp_ajax_mr_tee_ai_delete_model', array( __CLASS__, 'handle_admin_delete_model' ) );
		add_action( 'wp_ajax_mr_tee_ai_set_default_model', array( __CLASS__, 'handle_admin_set_default_model' ) );
		add_action( 'wp_ajax_mr_tee_ai_test_connection', array( __CLASS__, 'handle_admin_test_connection' ) );
	}

	/**
	 * Verify Shop Manager capability & nonce for global AI Manager settings/model mutations.
	 */
	private static function verify_ai_manager_request() {
		if ( false === check_ajax_referer( 'mr_tee_admin_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Session administrateur expirée. Rechargez la page.', 'mr-tee-editor' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permissions insuffisantes (gestionnaire boutique requis).', 'mr-tee-editor' ) ), 403 );
		}
	}

	/**
	 * Verify product-editing capability & nonce for Product Studio live AI test endpoint.
	 *
	 * @param int $product_id Optional WooCommerce product post ID.
	 */
	private static function verify_product_test_request( $product_id = 0 ) {
		if ( false === check_ajax_referer( 'mr_tee_admin_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Session administrateur expirée. Rechargez la page.', 'mr-tee-editor' ) ), 403 );
		}
		$can_edit = current_user_can( 'manage_woocommerce' )
			|| ( $product_id > 0 ? current_user_can( 'edit_product', $product_id ) : current_user_can( 'edit_products' ) );
		if ( ! $can_edit ) {
			wp_send_json_error( array( 'message' => __( 'Permissions insuffisantes pour tester ce produit.', 'mr-tee-editor' ) ), 403 );
		}
	}

	/**
	 * Resolve client IP safely for rate-limiting (prefers validated Cloudflare header when present, else REMOTE_ADDR).
	 *
	 * @return string
	 */
	private static function get_client_ip() {
		$candidates = array();
		if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$candidates[] = trim( (string) wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$candidates[] = trim( (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		foreach ( $candidates as $ip ) {
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}
		return 'unknown';
	}

	/**
	 * Enforce sliding-window IP rate limits on public storefront AI endpoints to protect Runware credits and disk space.
	 * Shop managers (`manage_woocommerce`) bypass generation throttles for unrestricted QA testing.
	 *
	 * @param string $bucket 'generate' | 'poll'.
	 * @return true|\WP_Error
	 */
	private static function check_storefront_rate_limit( $bucket = 'generate' ) {
		if ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' ) ) {
			return true;
		}

		$ip_hash = md5( self::get_client_ip() . '|' . wp_salt( 'nonce' ) );
		$now     = time();

		if ( 'poll' === $bucket ) {
			$max_polls = (int) apply_filters( 'mr_tee_ai_poll_rate_limit', 120 );
			if ( $max_polls <= 0 ) {
				return true;
			}
			$key  = 'mr_tee_ai_rl_poll_' . substr( $ip_hash, 0, 16 );
			$hits = get_transient( $key );
			$hits = is_array( $hits ) ? array_values( array_filter( $hits, static function ( $ts ) use ( $now ) { return ( $now - (int) $ts ) < 600; } ) ) : array();
			if ( count( $hits ) >= $max_polls ) {
				return new \WP_Error( 'rate_limited', __( 'Trop de requêtes de vérification. Veuillez patienter un instant.', 'mr-tee-editor' ) );
			}
			$hits[] = $now;
			set_transient( $key, $hits, 10 * MINUTE_IN_SECONDS );
			return true;
		}

		$settings    = AiRegistry::get_settings();
		$hourly_max  = isset( $settings['rate_limit_per_hour'] ) ? (int) $settings['rate_limit_per_hour'] : 15;
		$hourly_max  = (int) apply_filters( 'mr_tee_ai_rate_limit_per_hour', $hourly_max );
		$burst_max   = (int) apply_filters( 'mr_tee_ai_rate_limit_burst', 4 );

		if ( $hourly_max <= 0 && $burst_max <= 0 ) {
			return true;
		}

		$key  = 'mr_tee_ai_rl_gen_' . substr( $ip_hash, 0, 16 );
		$hits = get_transient( $key );
		$hits = is_array( $hits ) ? array_values( array_filter( $hits, static function ( $ts ) use ( $now ) { return ( $now - (int) $ts ) < HOUR_IN_SECONDS; } ) ) : array();

		if ( $burst_max > 0 ) {
			$recent_hits = 0;
			foreach ( $hits as $ts ) {
				if ( ( $now - (int) $ts ) < 120 ) {
					$recent_hits++;
				}
			}
			if ( $recent_hits >= $burst_max ) {
				return new \WP_Error( 'rate_limited', __( 'Veuillez patienter une minute avant de lancer une nouvelle génération IA.', 'mr-tee-editor' ) );
			}
		}

		if ( $hourly_max > 0 && count( $hits ) >= $hourly_max ) {
			return new \WP_Error( 'rate_limited', __( 'Limite horaire de générations IA atteinte. Veuillez réessayer plus tard.', 'mr-tee-editor' ) );
		}

		$hits[] = $now;
		set_transient( $key, $hits, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Release any active PHP session file lock before upstream Runware HTTP calls so concurrent
	 * storefront/admin requests from the same visitor never serialize behind AI generation.
	 */
	private static function release_session_lock() {
		if ( function_exists( 'session_status' ) && PHP_SESSION_ACTIVE === session_status() ) {
			@session_write_close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Storefront AI Generation Handler.
	 * Accepts ONLY product_id, field_id/ref_id, task_uuid, and customer uploaded image.
	 * All prompts, reference images, and model IDs are loaded strictly server-side.
	 */
	public static function handle_storefront_generate() {
		$started_at = microtime( true );

		if ( false === check_ajax_referer( 'mr_tee_frontend_upload', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Vérification de sécurité expirée. Veuillez recharger la page.', 'mr-tee-editor' ) ), 403 );
		}

		$rl = self::check_storefront_rate_limit( 'generate' );
		if ( is_wp_error( $rl ) ) {
			wp_send_json_error( array( 'message' => $rl->get_error_message() ), 429 );
		}

		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$field_id   = isset( $_POST['field_id'] ) ? preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) wp_unslash( $_POST['field_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$ref_id     = isset( $_POST['ref_id'] ) ? preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) wp_unslash( $_POST['ref_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$task_uuid  = isset( $_POST['task_uuid'] ) ? preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) wp_unslash( $_POST['task_uuid'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( '' === $task_uuid || strlen( $task_uuid ) < 16 ) {
			$task_uuid = wp_generate_uuid4();
		}

		if ( $product_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Produit invalide.', 'mr-tee-editor' ) ), 400 );
		}

		$config = SceneGraphSchema::get_product_config( $product_id, array( 'compile_scene_graph' => false ) );
		if ( empty( $config['engine'] ) || 'mr_tee_editor' !== $config['engine'] ) {
			wp_send_json_error( array( 'message' => __( 'Personnalisation non active sur ce produit.', 'mr-tee-editor' ) ), 400 );
		}

		$target_line = self::find_ai_field_in_config( $config, $field_id, $ref_id );
		if ( null === $target_line ) {
			wp_send_json_error( array( 'message' => __( 'Champ IA introuvable pour ce produit.', 'mr-tee-editor' ) ), 404 );
		}

		// Extract optional/required customer uploaded image.
		$customer_data_uri = self::extract_uploaded_customer_photo();
		if ( is_wp_error( $customer_data_uri ) ) {
			wp_send_json_error( array( 'message' => $customer_data_uri->get_error_message() ), 400 );
		}

		// Build ordered server-side reference list with cache metadata (skips disk read on warm UUID cache hit).
		$collected      = self::collect_admin_reference_images_with_meta( $target_line );
		$ref_list       = $collected['refs'];
		$ref_meta       = $collected['meta'];
		$admin_ref_cnt  = count( $ref_list );
		$customer_index = 0;

		$raw_prompt = isset( $target_line['ai_prompt'] ) ? trim( (string) $target_line['ai_prompt'] ) : '';
		$model_id   = ! empty( $target_line['ai_model'] ) ? (string) $target_line['ai_model'] : '';
		$model      = AiRegistry::resolve_model( $model_id );
		if ( empty( $model ) ) {
			wp_send_json_error( array( 'message' => __( 'Service IA momentanément indisponible (aucun modèle configuré).', 'mr-tee-editor' ) ), 503 );
		}

		$is_t2i_only = RunwareClient::is_text_to_image_only( $model );

		if ( '' !== $customer_data_uri ) {
			$ref_list[]     = $customer_data_uri;
			$ref_meta[]     = array();
			$customer_index = $admin_ref_cnt + 1;
		} elseif ( 0 === $admin_ref_cnt && ! ( $is_t2i_only && '' !== $raw_prompt ) ) {
			wp_send_json_error( array( 'message' => __( 'Veuillez importer votre image avant de générer.', 'mr-tee-editor' ) ), 400 );
		}

		$prompt = self::resolve_prompt_tokens( $raw_prompt, $customer_index );

		$raw_size_mode  = isset( $target_line['ai_size_mode'] ) ? (string) $target_line['ai_size_mode'] : 'auto_box';
		$size_mode      = in_array( $raw_size_mode, array( 'auto_box', 'match_reference', 'custom_dim' ), true ) ? $raw_size_mode : 'auto_box';
		$quality_ov     = isset( $target_line['ai_quality'] ) ? trim( (string) $target_line['ai_quality'] ) : '';
		$dimension_ov   = isset( $target_line['ai_dimension'] ) ? trim( (string) $target_line['ai_dimension'] ) : '';
		$custom_w       = isset( $target_line['ai_custom_width'] ) ? absint( $target_line['ai_custom_width'] ) : 0;
		$custom_h       = isset( $target_line['ai_custom_height'] ) ? absint( $target_line['ai_custom_height'] ) : 0;
		$transparent_bg = ! empty( $target_line['ai_transparent_bg'] );
		$output_format  = isset( $target_line['ai_output_format'] ) ? strtoupper( trim( (string) $target_line['ai_output_format'] ) ) : '';
		$remove_bg      = ! empty( $target_line['ai_remove_bg'] );
		$upscale        = ! empty( $target_line['ai_upscale'] );
		$target_ratio   = self::compute_field_visual_ratio( $product_id, $config, $target_line );

		$trans_mode      = RunwareClient::resolve_transparency_mode( $model );
		$want_alpha      = ( $transparent_bg || $remove_bg );
		$is_svg_output   = ( 'vector_svg' === $trans_mode || 'SVG' === $output_format );
		$will_native_bg  = $is_svg_output
			|| ( $want_alpha && in_array( $trans_mode, array( 'settings_background', 'settings_background_mode', 'provider_background', 'prompt_rgba' ), true ) )
			|| ( $want_alpha && 'settings_background_ref_only' === $trans_mode && 1 === count( $ref_list ) );
		$needs_rmbg_pass = ( $want_alpha && ! $will_native_bg );
		$eff_upscale     = ( $upscale && ! $will_native_bg && ! $is_svg_output );

		set_transient(
			'mr_tee_ai_task_' . md5( $task_uuid ),
			array(
				'status'             => 'pending',
				'remove_bg'          => $needs_rmbg_pass,
				'native_transparent' => $will_native_bg,
				'upscale'            => $eff_upscale,
				'orig_uuid'          => $task_uuid,
				'created'            => time(),
			),
			15 * MINUTE_IN_SECONDS
		);

		$on_retry_uuid = static function ( $orig_uuid, $new_uuid ) use ( $needs_rmbg_pass, $will_native_bg, $eff_upscale ) {
			if ( '' !== $orig_uuid && '' !== $new_uuid && $orig_uuid !== $new_uuid ) {
				set_transient(
					'mr_tee_ai_task_' . md5( $orig_uuid ),
					array(
						'status'             => 'pending',
						'remove_bg'          => $needs_rmbg_pass,
						'native_transparent' => $will_native_bg,
						'upscale'            => $eff_upscale,
						'orig_uuid'          => $orig_uuid,
						'redirect_uuid'      => $new_uuid,
						'created'            => time(),
					),
					15 * MINUTE_IN_SECONDS
				);
				set_transient(
					'mr_tee_ai_task_' . md5( $new_uuid ),
					array(
						'status'             => 'pending',
						'remove_bg'          => $needs_rmbg_pass,
						'native_transparent' => $will_native_bg,
						'upscale'            => $eff_upscale,
						'orig_uuid'          => $orig_uuid,
						'created'            => time(),
					),
					15 * MINUTE_IN_SECONDS
				);
			}
		};

		self::release_session_lock();

		$result = RunwareClient::generate_image(
			array(
				'model'              => $model,
				'prompt'             => $prompt,
				'reference_images'   => $ref_list,
				'reference_meta'     => $ref_meta,
				'target_ratio'       => $target_ratio,
				'size_mode'          => $size_mode,
				'quality_override'   => $quality_ov,
				'dimension_override' => $dimension_ov,
				'custom_width'       => $custom_w,
				'custom_height'      => $custom_h,
				'transparent_bg'     => $transparent_bg,
				'output_format'      => $output_format,
				'task_uuid'          => $task_uuid,
				'needs_alpha'        => $remove_bg,
				'upscale_requested'  => $eff_upscale,
				'prefer_async'       => true,
				'on_retry_uuid'      => $on_retry_uuid,
			)
		);

		if ( is_wp_error( $result ) ) {
			if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				error_log( '[MrTee AI] storefront generate error (' . $result->get_error_code() . ', model=' . ( $model['air_id'] ?? '' ) . '): ' . $result->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			wp_send_json_error( array( 'message' => self::friendly_storefront_error( $result ) ), 502 );
		}

		$post_remove_bg = ( $want_alpha && empty( $result['native_transparent'] ) );
		$post_upscale   = ( $upscale && empty( $result['native_transparent'] ) && ! $is_svg_output );
		self::finalize_and_send_generation_response( $result, $post_remove_bg, $post_upscale, $task_uuid, $started_at );
	}

	/**
	 * Poll an in-progress Runware task (recovers seamlessly after slow responses / gateway timeouts).
	 * Strictly requires a valid server-issued task transient and returns cached completed responses
	 * immediately so gateway 504 recoveries never duplicate Runware calls or disk files.
	 */
	public static function handle_poll_task() {
		$started_at = microtime( true );

		$valid_front = ( false !== check_ajax_referer( 'mr_tee_frontend_upload', 'nonce', false ) );
		$valid_admin = ( ! $valid_front && false !== check_ajax_referer( 'mr_tee_admin_nonce', 'nonce', false ) && ( current_user_can( 'manage_woocommerce' ) || current_user_can( 'edit_products' ) ) );
		if ( ! $valid_front && ! $valid_admin ) {
			wp_send_json_error( array( 'message' => __( 'Vérification de sécurité expirée.', 'mr-tee-editor' ) ), 403 );
		}

		if ( $valid_front ) {
			$rl = self::check_storefront_rate_limit( 'poll' );
			if ( is_wp_error( $rl ) ) {
				wp_send_json_error( array( 'message' => $rl->get_error_message() ), 429 );
			}
		}

		$task_uuid = isset( $_POST['task_uuid'] ) ? preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) wp_unslash( $_POST['task_uuid'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' === $task_uuid ) {
			wp_send_json_error( array( 'message' => __( 'Identifiant de génération manquant.', 'mr-tee-editor' ) ), 400 );
		}

		$task_meta = get_transient( 'mr_tee_ai_task_' . md5( $task_uuid ) );
		if ( ! is_array( $task_meta ) ) {
			wp_send_json_error( array( 'message' => __( 'Session de génération expirée ou introuvable. Veuillez réessayer.', 'mr-tee-editor' ) ), 404 );
		}

		// Return cached finalized result immediately (e.g., if initial POST completed 2s after Nginx 504).
		if ( isset( $task_meta['status'] ) && 'completed' === $task_meta['status'] && ! empty( $task_meta['response'] ) && is_array( $task_meta['response'] ) ) {
			wp_send_json_success( $task_meta['response'] );
		}

		$orig_uuid = ! empty( $task_meta['orig_uuid'] ) ? preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) $task_meta['orig_uuid'] ) : $task_uuid;
		$poll_uuid = $task_uuid;
		if ( ! empty( $task_meta['redirect_uuid'] ) ) {
			$redirect_uuid = preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) $task_meta['redirect_uuid'] );
			if ( '' !== $redirect_uuid ) {
				$poll_uuid = $redirect_uuid;
				$next_meta = get_transient( 'mr_tee_ai_task_' . md5( $poll_uuid ) );
				if ( is_array( $next_meta ) ) {
					$task_meta = $next_meta;
					if ( isset( $task_meta['status'] ) && 'completed' === $task_meta['status'] && ! empty( $task_meta['response'] ) && is_array( $task_meta['response'] ) ) {
						wp_send_json_success( $task_meta['response'] );
					}
				}
			}
		}

		// If the original request is already running post-processing/sideloading, tell browser to poll again shortly.
		if ( isset( $task_meta['status'] ) && 'finalizing' === $task_meta['status'] && ( time() - (int) ( $task_meta['updated'] ?? 0 ) ) < 75 ) {
			wp_send_json_success(
				array(
					'status'    => 'processing',
					'task_uuid' => $poll_uuid,
				)
			);
		}

		$remove_bg  = ! empty( $task_meta['remove_bg'] );
		$upscale    = ! empty( $task_meta['upscale'] );
		$native_bg  = ! empty( $task_meta['native_transparent'] );

		self::release_session_lock();

		$result = RunwareClient::poll_task( $poll_uuid );
		if ( is_wp_error( $result ) ) {
			if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				error_log( '[MrTee AI] poll_task error (' . $result->get_error_code() . ', uuid=' . $poll_uuid . '): ' . $result->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			wp_send_json_error( array( 'message' => $valid_admin ? $result->get_error_message() : self::friendly_storefront_error( $result ) ), 502 );
		}

		if ( $native_bg ) {
			$result['native_transparent'] = true;
		}
		self::finalize_and_send_generation_response( $result, $remove_bg, $upscale, $orig_uuid, $started_at, $valid_admin );
	}

	/**
	 * Admin-only test generation directly inside Product Visual Placement Stage
	 * (works even BEFORE saving the product so admin can fine-tune prompt & references live).
	 */
	public static function handle_admin_test_field() {
		$started_at = microtime( true );
		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::verify_product_test_request( $product_id );

		$model_id       = isset( $_POST['ai_model'] ) ? sanitize_key( (string) wp_unslash( $_POST['ai_model'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_prompt     = isset( $_POST['ai_prompt'] ) ? trim( sanitize_textarea_field( (string) wp_unslash( $_POST['ai_prompt'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_size_mode  = isset( $_POST['ai_size_mode'] ) ? sanitize_key( (string) wp_unslash( $_POST['ai_size_mode'] ) ) : 'auto_box'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$size_mode      = in_array( $raw_size_mode, array( 'auto_box', 'match_reference', 'custom_dim' ), true ) ? $raw_size_mode : 'auto_box';
		$quality_ov     = isset( $_POST['ai_quality'] ) ? trim( sanitize_text_field( (string) wp_unslash( $_POST['ai_quality'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$dimension_ov   = isset( $_POST['ai_dimension'] ) ? trim( sanitize_text_field( (string) wp_unslash( $_POST['ai_dimension'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$custom_w       = isset( $_POST['ai_custom_width'] ) ? absint( $_POST['ai_custom_width'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$custom_h       = isset( $_POST['ai_custom_height'] ) ? absint( $_POST['ai_custom_height'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$transparent_bg = ! empty( $_POST['ai_transparent_bg'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$output_format  = isset( $_POST['ai_output_format'] ) ? strtoupper( trim( sanitize_text_field( (string) wp_unslash( $_POST['ai_output_format'] ) ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$remove_bg      = ! empty( $_POST['ai_remove_bg'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$upscale        = ! empty( $_POST['ai_upscale'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$use_def_ref    = ! empty( $_POST['ai_use_default_as_ref'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$def_img_url    = isset( $_POST['default_image'] ) ? esc_url_raw( trim( (string) wp_unslash( $_POST['default_image'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$def_img_id     = isset( $_POST['default_image_id'] ) ? absint( $_POST['default_image_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$box_w          = isset( $_POST['box_width'] ) ? max( 2.0, min( 100.0, floatval( $_POST['box_width'] ) ) ) : 40.0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$box_h          = isset( $_POST['box_height'] ) ? max( 2.0, min( 100.0, floatval( $_POST['box_height'] ) ) ) : 30.0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$stage_ratio    = isset( $_POST['stage_ratio'] ) && floatval( $_POST['stage_ratio'] ) > 0 ? max( 0.25, min( 4.0, floatval( $_POST['stage_ratio'] ) ) ) : 1.0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$task_uuid      = isset( $_POST['task_uuid'] ) ? preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) wp_unslash( $_POST['task_uuid'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' === $task_uuid || strlen( $task_uuid ) < 16 ) {
			$task_uuid = wp_generate_uuid4();
		}

		$raw_refs = array();
		if ( ! empty( $_POST['ai_reference_images'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$decoded = json_decode( (string) wp_unslash( $_POST['ai_reference_images'] ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( is_array( $decoded ) ) {
				$raw_refs = $decoded;
			}
		}

		$synthetic_line = array(
			'default_image'         => $def_img_url,
			'default_image_id'      => $def_img_id,
			'ai_use_default_as_ref' => $use_def_ref,
			'ai_reference_images'   => $raw_refs,
		);

		$customer_data_uri = self::extract_uploaded_customer_photo();
		if ( is_wp_error( $customer_data_uri ) ) {
			wp_send_json_error( array( 'message' => $customer_data_uri->get_error_message() ), 400 );
		}

		$collected      = self::collect_admin_reference_images_with_meta( $synthetic_line );
		$ref_list       = $collected['refs'];
		$ref_meta       = $collected['meta'];
		$customer_index = 0;
		if ( '' !== $customer_data_uri ) {
			$ref_list[]     = $customer_data_uri;
			$ref_meta[]     = array();
			$customer_index = count( $ref_list );
		}

		$prompt = self::resolve_prompt_tokens( $raw_prompt, $customer_index );
		if ( '' === $prompt && empty( $ref_list ) ) {
			wp_send_json_error( array( 'message' => __( 'Ajoutez un prompt prédéfini ou une image de référence avant de tester.', 'mr-tee-editor' ) ), 400 );
		}

		$model = AiRegistry::resolve_model( $model_id );
		if ( empty( $model ) ) {
			wp_send_json_error( array( 'message' => __( 'Aucun modèle IA sélectionné ou configuré.', 'mr-tee-editor' ) ), 400 );
		}

		$target_ratio    = ( $box_w * $stage_ratio ) / max( 1.0, $box_h );
		$trans_mode      = RunwareClient::resolve_transparency_mode( $model );
		$want_alpha      = ( $transparent_bg || $remove_bg );
		$is_svg_output   = ( 'vector_svg' === $trans_mode || 'SVG' === $output_format );
		$will_native_bg  = $is_svg_output
			|| ( $want_alpha && in_array( $trans_mode, array( 'settings_background', 'settings_background_mode', 'provider_background', 'prompt_rgba' ), true ) )
			|| ( $want_alpha && 'settings_background_ref_only' === $trans_mode && 1 === count( $ref_list ) );
		$needs_rmbg_pass = ( $want_alpha && ! $will_native_bg );
		$eff_upscale     = ( $upscale && ! $will_native_bg && ! $is_svg_output );

		set_transient(
			'mr_tee_ai_task_' . md5( $task_uuid ),
			array(
				'status'             => 'pending',
				'remove_bg'          => $needs_rmbg_pass,
				'native_transparent' => $will_native_bg,
				'upscale'            => $eff_upscale,
				'orig_uuid'          => $task_uuid,
				'created'            => time(),
			),
			15 * MINUTE_IN_SECONDS
		);

		$on_retry_uuid = static function ( $orig_uuid, $new_uuid ) use ( $needs_rmbg_pass, $will_native_bg, $eff_upscale ) {
			if ( '' !== $orig_uuid && '' !== $new_uuid && $orig_uuid !== $new_uuid ) {
				set_transient(
					'mr_tee_ai_task_' . md5( $orig_uuid ),
					array(
						'status'             => 'pending',
						'remove_bg'          => $needs_rmbg_pass,
						'native_transparent' => $will_native_bg,
						'upscale'            => $eff_upscale,
						'orig_uuid'          => $orig_uuid,
						'redirect_uuid'      => $new_uuid,
						'created'            => time(),
					),
					15 * MINUTE_IN_SECONDS
				);
				set_transient(
					'mr_tee_ai_task_' . md5( $new_uuid ),
					array(
						'status'             => 'pending',
						'remove_bg'          => $needs_rmbg_pass,
						'native_transparent' => $will_native_bg,
						'upscale'            => $eff_upscale,
						'orig_uuid'          => $orig_uuid,
						'created'            => time(),
					),
					15 * MINUTE_IN_SECONDS
				);
			}
		};

		self::release_session_lock();

		$result = RunwareClient::generate_image(
			array(
				'model'              => $model,
				'prompt'             => $prompt,
				'reference_images'   => $ref_list,
				'reference_meta'     => $ref_meta,
				'target_ratio'       => $target_ratio,
				'size_mode'          => $size_mode,
				'quality_override'   => $quality_ov,
				'dimension_override' => $dimension_ov,
				'custom_width'       => $custom_w,
				'custom_height'      => $custom_h,
				'transparent_bg'     => $transparent_bg,
				'output_format'      => $output_format,
				'task_uuid'          => $task_uuid,
				'needs_alpha'        => $remove_bg,
				'upscale_requested'  => $eff_upscale,
				'prefer_async'       => true,
				'on_retry_uuid'      => $on_retry_uuid,
			)
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 502 );
		}

		$post_remove_bg = ( $want_alpha && empty( $result['native_transparent'] ) );
		$post_upscale   = ( $upscale && empty( $result['native_transparent'] ) && ! $is_svg_output );
		self::finalize_and_send_generation_response( $result, $post_remove_bg, $post_upscale, $task_uuid, $started_at, true );
	}

	/**
	 * Admin AI Manager: save global Runware API key, default model, RMBG model, rate limit, and cleanup days.
	 */
	public static function handle_admin_save_settings() {
		self::verify_ai_manager_request();

		$update = array();
		if ( ! empty( $_POST['clear_api_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$update['api_key'] = '';
		} elseif ( isset( $_POST['api_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$raw_key = trim( (string) wp_unslash( $_POST['api_key'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( '' !== $raw_key ) {
				$update['api_key'] = $raw_key;
			}
		}
		if ( isset( $_POST['default_model_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$update['default_model_id'] = sanitize_key( (string) wp_unslash( $_POST['default_model_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		if ( isset( $_POST['rmbg_model'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$update['rmbg_model'] = trim( sanitize_text_field( (string) wp_unslash( $_POST['rmbg_model'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		if ( isset( $_POST['cleanup_days'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$update['cleanup_days'] = max( 1, min( 365, absint( $_POST['cleanup_days'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		if ( isset( $_POST['rate_limit_per_hour'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$update['rate_limit_per_hour'] = max( 0, min( 500, absint( $_POST['rate_limit_per_hour'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}

		AiRegistry::save_settings( $update );

		$msg = ! empty( $_POST['clear_api_key'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			? __( 'Clé API Runware supprimée.', 'mr-tee-editor' )
			: __( 'Paramètres IA enregistrés.', 'mr-tee-editor' );

		wp_send_json_success(
			array(
				'message' => $msg,
				'state'   => AiRegistry::get_admin_payload(),
			)
		);
	}

	/**
	 * Admin AI Manager: add or update an AI image generation model (auto-detecting Runware specs if missing).
	 */
	public static function handle_admin_save_model() {
		self::verify_ai_manager_request();

		$air_id     = isset( $_POST['air_id'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['air_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$editing_id = isset( $_POST['editing_id'] ) ? sanitize_key( (string) wp_unslash( $_POST['editing_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$spec_raw   = isset( $_POST['spec_json'] ) ? trim( (string) wp_unslash( $_POST['spec_json'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$spec_arr   = '' !== $spec_raw ? json_decode( $spec_raw, true ) : array();
		if ( ! is_array( $spec_arr ) ) {
			$spec_arr = array();
		}

		$name       = isset( $_POST['name'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$quality    = isset( $_POST['quality'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['quality'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$dimensions = isset( $_POST['dimensions'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['dimensions'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$ref_format = isset( $_POST['ref_format'] ) ? sanitize_key( (string) wp_unslash( $_POST['ref_format'] ) ) : 'auto'; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		// If the admin pasted an AIR ID and clicked Save directly without clicking Detect, auto-detect from Runware!
		if ( empty( $spec_arr ) && '' !== trim( $air_id ) ) {
			$inspected = RunwareSchemaInspector::inspect_air_id( $air_id, false );
			if ( ! is_wp_error( $inspected ) && ! empty( $inspected['spec'] ) ) {
				$spec_arr = $inspected['spec'];
				if ( '' === trim( $name ) && ! empty( $inspected['name'] ) ) {
					$name = (string) $inspected['name'];
				}
				if ( '' === trim( $quality ) && ! empty( $inspected['quality'] ) ) {
					$quality = (string) $inspected['quality'];
				}
				if ( '' === trim( $dimensions ) && ! empty( $inspected['dimensions'] ) ) {
					$dimensions = (string) $inspected['dimensions'];
				}
				if ( 'auto' === $ref_format && ! empty( $inspected['ref_format'] ) ) {
					$ref_format = (string) $inspected['ref_format'];
				}
			}
		}

		$model_data = array(
			'editing_id'      => $editing_id,
			'name'            => $name,
			'air_id'          => $air_id,
			'quality'         => $quality,
			'dimensions'      => $dimensions,
			'negative_prompt' => isset( $_POST['negative_prompt'] ) ? sanitize_textarea_field( (string) wp_unslash( $_POST['negative_prompt'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'ref_format'      => $ref_format,
			'spec'            => $spec_arr,
		);
		$set_default = ! empty( $_POST['set_default'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$saved = AiRegistry::upsert_model( $model_data, $set_default );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error( array( 'message' => $saved->get_error_message() ), 400 );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Modèle IA enregistré avec ses caractéristiques Runware.', 'mr-tee-editor' ),
				'model'   => $saved,
				'state'   => AiRegistry::get_admin_payload(),
			)
		);
	}

	/**
	 * Admin AI Manager: inspect a Runware AIR ID live from Runware OpenAPI `schema.json` (+ `modelSearch` fallback).
	 */
	public static function handle_admin_inspect_model() {
		self::verify_ai_manager_request();

		$air_id        = isset( $_POST['air_id'] ) ? trim( sanitize_text_field( (string) wp_unslash( $_POST['air_id'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$force_refresh = ! empty( $_POST['force_refresh'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		self::release_session_lock();

		$inspected = RunwareSchemaInspector::inspect_air_id( $air_id, $force_refresh );
		if ( is_wp_error( $inspected ) ) {
			wp_send_json_error( array( 'message' => $inspected->get_error_message() ), 404 );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Caractéristiques détectées depuis Runware.', 'mr-tee-editor' ),
				'model'   => $inspected,
			)
		);
	}

	/**
	 * Admin AI Manager / Product Studio: refresh & persist live Runware specs for one or all saved models.
	 */
	public static function handle_admin_sync_model() {
		if ( false === check_ajax_referer( 'mr_tee_admin_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Session administrateur expirée. Rechargez la page.', 'mr-tee-editor' ) ), 403 );
		}
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_products' ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permissions insuffisantes.', 'mr-tee-editor' ) ), 403 );
		}

		$sync_all = ! empty( $_POST['sync_all'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$model_id = isset( $_POST['model_id'] ) ? sanitize_key( (string) wp_unslash( $_POST['model_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		self::release_session_lock();

		if ( $sync_all ) {
			$models  = AiRegistry::get_models();
			$synced  = 0;
			$failed  = 0;
			foreach ( array_keys( $models ) as $m_id ) {
				$r = AiRegistry::sync_model_spec( $m_id, true );
				if ( is_wp_error( $r ) ) {
					$failed++;
				} else {
					$synced++;
				}
			}
			wp_send_json_success(
				array(
					'message' => sprintf(
						__( '%1$d modèle(s) synchronisé(s) depuis Runware%2$s.', 'mr-tee-editor' ),
						$synced,
						$failed > 0 ? sprintf( __( ' (%d non trouvé(s))', 'mr-tee-editor' ), $failed ) : ''
					),
					'synced'  => $synced,
					'failed'  => $failed,
					'state'   => AiRegistry::get_admin_payload(),
				)
			);
		}

		$res = AiRegistry::sync_model_spec( $model_id, true );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ), 404 );
		}

		wp_send_json_success(
			array(
				'message' => sprintf( __( 'Caractéristiques Runware synchronisées pour « %s ».', 'mr-tee-editor' ), $res['name'] ),
				'model'   => $res,
				'state'   => AiRegistry::get_admin_payload(),
			)
		);
	}

	/**
	 * Admin AI Manager: delete an AI model from the global list.
	 */
	public static function handle_admin_delete_model() {
		self::verify_ai_manager_request();

		$model_id = isset( $_POST['model_id'] ) ? sanitize_key( (string) wp_unslash( $_POST['model_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$res      = AiRegistry::delete_model( $model_id );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ), 400 );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Modèle IA supprimé.', 'mr-tee-editor' ),
				'state'   => AiRegistry::get_admin_payload(),
			)
		);
	}

	/**
	 * Admin AI Manager: quickly promote any model as global default.
	 */
	public static function handle_admin_set_default_model() {
		self::verify_ai_manager_request();

		$model_id = isset( $_POST['model_id'] ) ? sanitize_key( (string) wp_unslash( $_POST['model_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$models   = AiRegistry::get_models();
		if ( '' === $model_id || ! isset( $models[ $model_id ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Modèle IA introuvable.', 'mr-tee-editor' ) ), 404 );
		}

		AiRegistry::save_settings( array( 'default_model_id' => $model_id ) );

		wp_send_json_success(
			array(
				'message' => __( 'Modèle par défaut mis à jour.', 'mr-tee-editor' ),
				'state'   => AiRegistry::get_admin_payload(),
			)
		);
	}

	/**
	 * Admin AI Manager: verify Runware API key via zero-cost test call.
	 */
	public static function handle_admin_test_connection() {
		self::verify_ai_manager_request();

		$candidate_key = isset( $_POST['api_key'] ) ? trim( (string) wp_unslash( $_POST['api_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$res           = RunwareClient::test_connection( $candidate_key );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ), 400 );
		}

		wp_send_json_success( $res );
	}

	/**
	 * Poll a Runware post-processing task (upscale / removeBackground) briefly if it returns async processing.
	 *
	 * @param array<string, mixed>|\WP_Error $res          Initial Runware response.
	 * @param int                            $max_attempts Max polling iterations (2s each).
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function await_postprocess_result( $res, $max_attempts = 4 ) {
		if ( ! is_wp_error( $res ) && isset( $res['status'] ) && 'processing' === $res['status'] && ! empty( $res['task_uuid'] ) ) {
			for ( $try = 0; $try < $max_attempts; $try++ ) {
				sleep( 2 );
				$poll = RunwareClient::poll_task( (string) $res['task_uuid'] );
				if ( is_wp_error( $poll ) ) {
					return $poll;
				}
				$res = $poll;
				if ( ! empty( $res['image_url'] ) ) {
					break;
				}
			}
		}
		return $res;
	}

	/**
	 * Complete post-processing (optional 2x HD upscale BEFORE optional background removal +
	 * local sideload + WebP preview), cache finalized response for 5 min (for 504 poll recovery),
	 * and send clean JSON response.
	 *
	 * @param array<string, mixed> $result             RunwareClient response array.
	 * @param bool                 $remove_bg          Whether to run Runware post-process background removal.
	 * @param bool                 $upscale            Whether to run Runware SwinIR 2x HD upscale.
	 * @param string               $orig_uuid          Original client-supplied task UUID.
	 * @param float                $started_at         Optional microtime(true) request start timestamp.
	 * @param bool                 $include_admin_meta Whether to include admin-only cost telemetry in JSON response.
	 */
	private static function finalize_and_send_generation_response( array $result, $remove_bg = false, $upscale = false, $orig_uuid = '', $started_at = 0.0, $include_admin_meta = false ) {
		$final_uuid         = ! empty( $result['task_uuid'] ) ? (string) $result['task_uuid'] : $orig_uuid;
		$native_transparent = ! empty( $result['native_transparent'] );
		$total_cost         = ( isset( $result['cost'] ) && is_numeric( $result['cost'] ) ) ? (float) $result['cost'] : null;

		if ( isset( $result['status'] ) && 'processing' === $result['status'] ) {
			if ( '' !== $final_uuid ) {
				set_transient(
					'mr_tee_ai_task_' . md5( $final_uuid ),
					array(
						'status'             => 'pending',
						'remove_bg'          => $remove_bg,
						'native_transparent' => $native_transparent,
						'upscale'            => $upscale,
						'orig_uuid'          => '' !== $orig_uuid ? $orig_uuid : $final_uuid,
						'created'            => time(),
					),
					15 * MINUTE_IN_SECONDS
				);
			}
			wp_send_json_success(
				array(
					'status'    => 'processing',
					'task_uuid' => $final_uuid,
				)
			);
		}

		$image_url = ! empty( $result['image_url'] ) ? (string) $result['image_url'] : '';
		if ( '' === $image_url ) {
			wp_send_json_error( array( 'message' => __( 'Aucune image n\'a été retournée. Veuillez réessayer.', 'mr-tee-editor' ) ), 502 );
		}

		// Mark task(s) as `finalizing` so concurrent poll requests after a gateway 504 wait for the cached result.
		$uuids_to_mark = array_unique( array_filter( array( $orig_uuid, $final_uuid ) ) );
		foreach ( $uuids_to_mark as $u ) {
			$existing                   = get_transient( 'mr_tee_ai_task_' . md5( $u ) );
			$meta                       = is_array( $existing ) ? $existing : array();
			$meta['status']             = 'finalizing';
			$meta['remove_bg']          = $remove_bg;
			$meta['native_transparent'] = $native_transparent;
			$meta['upscale']            = $upscale;
			$meta['orig_uuid']          = '' !== $orig_uuid ? $orig_uuid : $final_uuid;
			$meta['updated']            = time();
			set_transient( 'mr_tee_ai_task_' . md5( $u ), $meta, 15 * MINUTE_IN_SECONDS );
		}

		// Step 1: Optional 2x HD Upscale FIRST (on opaque RGB artwork before alpha cutout; never on SVG vector or native-transparent PNGs so alpha is preserved intact).
		$is_svg_res = ( ( ! empty( $result['output_format'] ) && 'SVG' === strtoupper( (string) $result['output_format'] ) )
			|| 0 === stripos( $image_url, 'data:image/svg+xml' )
			|| (bool) preg_match( '/\.svg(\?|$)/i', $image_url ) );
		$upscaled   = false;
		if ( $upscale && ! $is_svg_res && ! $native_transparent ) {
			$up_res = self::await_postprocess_result( RunwareClient::upscale_image( $image_url, 2, $remove_bg ), 4 );
			if ( ! is_wp_error( $up_res ) && ! empty( $up_res['image_url'] ) ) {
				$image_url = (string) $up_res['image_url'];
				$upscaled  = true;
				if ( isset( $up_res['cost'] ) && is_numeric( $up_res['cost'] ) ) {
					$total_cost = ( null === $total_cost ? 0.0 : $total_cost ) + (float) $up_res['cost'];
				}
			} elseif ( is_wp_error( $up_res ) && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				error_log( '[MrTee AI] upscale_image fallback to original image: ' . $up_res->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}

		// Step 2: Optional post-process transparent background removal (skipped when model generated native alpha or SVG!).
		$bg_removed = ( $native_transparent || $is_svg_res );
		if ( $remove_bg && ! $native_transparent && ! $is_svg_res ) {
			$bg_res = self::await_postprocess_result( RunwareClient::remove_background( $image_url ), 3 );
			if ( ! is_wp_error( $bg_res ) && ! empty( $bg_res['image_url'] ) ) {
				$image_url  = (string) $bg_res['image_url'];
				$bg_removed = true;
				if ( isset( $bg_res['cost'] ) && is_numeric( $bg_res['cost'] ) ) {
					$total_cost = ( null === $total_cost ? 0.0 : $total_cost ) + (float) $bg_res['cost'];
				}
			} elseif ( is_wp_error( $bg_res ) && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				error_log( '[MrTee AI] removeBackground fallback to original image: ' . $bg_res->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}

		$stored = AiMediaStore::sideload_generated_image( $image_url );
		if ( is_wp_error( $stored ) ) {
			foreach ( $uuids_to_mark as $u ) {
				delete_transient( 'mr_tee_ai_task_' . md5( $u ) );
			}
			wp_send_json_error( array( 'message' => $stored->get_error_message() ), 500 );
		}

		$stored_ext       = strtoupper( (string) pathinfo( (string) $stored['filename'], PATHINFO_EXTENSION ) );
		if ( 'JPEG' === $stored_ext ) {
			$stored_ext = 'JPG';
		}
		$final_format     = '' !== $stored_ext ? $stored_ext : ( ! empty( $result['output_format'] ) ? (string) $result['output_format'] : '' );
		$elapsed_ms       = $started_at > 0 ? max( 0, (int) round( ( microtime( true ) - $started_at ) * 1000 ) ) : 0;
		$response_payload = array(
			'status'             => 'completed',
			'url'                => $stored['url'],
			'preview_url'        => $stored['preview_url'],
			'filename'           => $stored['filename'],
			'width'              => $stored['width'],
			'height'             => $stored['height'],
			'upscaled'           => $upscaled,
			'bg_removed'         => $bg_removed,
			'native_transparent' => $native_transparent,
			'output_format'      => $final_format,
			'task_uuid'          => $final_uuid,
			'elapsed_ms'         => $elapsed_ms,
		);
		if ( $include_admin_meta && null !== $total_cost ) {
			$response_payload['cost'] = round( $total_cost, 6 );
		}

		// Cache finalized response for 5 minutes under both original & retried UUIDs for instant 504 poll recovery.
		foreach ( $uuids_to_mark as $u ) {
			set_transient(
				'mr_tee_ai_task_' . md5( $u ),
				array(
					'status'   => 'completed',
					'response' => $response_payload,
					'created'  => time(),
				),
				5 * MINUTE_IN_SECONDS
			);
		}

		wp_send_json_success( $response_payload );
	}

	/**
	 * Locate the matching `ai_image` field entry inside a product configuration.
	 *
	 * @param array<string, mixed> $config   Product config.
	 * @param string               $field_id Field ID.
	 * @param string               $ref_id   Reference ID.
	 * @return array<string, mixed>|null
	 */
	private static function find_ai_field_in_config( array $config, $field_id, $ref_id ) {
		if ( empty( $config['text_lines'] ) || ! is_array( $config['text_lines'] ) ) {
			return null;
		}
		foreach ( $config['text_lines'] as $line ) {
			if ( ! is_array( $line ) || empty( $line['field_type'] ) || 'ai_image' !== $line['field_type'] ) {
				continue;
			}
			if ( '' !== $field_id && isset( $line['id'] ) && (string) $line['id'] === $field_id ) {
				return $line;
			}
			if ( '' !== $ref_id && isset( $line['ref_id'] ) && (string) $line['ref_id'] === $ref_id ) {
				return $line;
			}
		}
		return null;
	}

	/**
	 * Read and validate customer uploaded photo from `$_FILES['customer_image']`.
	 *
	 * @return string|\WP_Error Compact data URI (empty string if no file sent).
	 */
	private static function extract_uploaded_customer_photo() {
		if ( empty( $_FILES['customer_image'] ) || ( isset( $_FILES['customer_image']['error'] ) && UPLOAD_ERR_NO_FILE === (int) $_FILES['customer_image']['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return '';
		}

		$file = $_FILES['customer_image']; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! empty( $file['error'] ) ) {
			return new \WP_Error( 'upload_error', __( 'Erreur lors de l\'envoi de votre photo.', 'mr-tee-editor' ) );
		}

		$max_bytes = 15 * 1024 * 1024;
		if ( ! empty( $file['size'] ) && (int) $file['size'] > $max_bytes ) {
			return new \WP_Error( 'file_too_large', __( 'Photo trop volumineuse (max 15 Mo).', 'mr-tee-editor' ) );
		}

		$raw = @file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $raw || '' === $raw ) {
			return new \WP_Error( 'unreadable_file', __( 'Impossible de lire votre photo.', 'mr-tee-editor' ) );
		}

		$data_uri = AiMediaStore::bytes_to_compact_data_uri( $raw, 1280 );
		if ( '' === $data_uri ) {
			return new \WP_Error( 'invalid_image', __( 'Le fichier sélectionné n\'est pas une image valide (PNG, JPG ou WebP).', 'mr-tee-editor' ) );
		}

		return $data_uri;
	}

	/**
	 * Collect ordered admin reference images with lazy cache metadata so warm Runware UUID cache hits
	 * skip local disk reads and base64 re-encoding completely.
	 *
	 * @param array<string, mixed> $line Field config.
	 * @return array{refs: string[], meta: array<int, array<string, mixed>>}
	 */
	private static function collect_admin_reference_images_with_meta( array $line ) {
		$refs = array();
		$meta = array();
		$seen = array();

		$push_candidate = static function ( $att_id, $url ) use ( &$refs, &$meta, &$seen ) {
			$prep = AiMediaStore::prepare_reference_image_with_meta( $att_id, $url, true );
			if ( '' === $prep['source'] && '' === $prep['local_path'] ) {
				return;
			}
			$dedup_key = '' !== $prep['local_path']
				? 'path:' . md5( $prep['local_path'] )
				: ( '' !== $url ? 'url:' . md5( $url ) : 'id:' . (int) $att_id );
			if ( isset( $seen[ $dedup_key ] ) ) {
				return;
			}
			$seen[ $dedup_key ] = true;
			$refs[]             = $prep['source'];
			$meta[]             = $prep;
		};

		if ( ! empty( $line['ai_use_default_as_ref'] ) && ( ! empty( $line['default_image'] ) || ! empty( $line['default_image_id'] ) ) ) {
			$def_url = ! empty( $line['default_image'] ) ? trim( (string) $line['default_image'] ) : '';
			$def_id  = ! empty( $line['default_image_id'] ) ? absint( $line['default_image_id'] ) : 0;
			$push_candidate( $def_id, $def_url );
		}

		if ( ! empty( $line['ai_reference_images'] ) && is_array( $line['ai_reference_images'] ) ) {
			foreach ( $line['ai_reference_images'] as $ref_item ) {
				if ( count( $refs ) >= 6 ) {
					break;
				}
				$r_id  = 0;
				$r_url = '';
				if ( is_array( $ref_item ) ) {
					$r_id  = ! empty( $ref_item['id'] ) ? absint( $ref_item['id'] ) : 0;
					$r_url = ! empty( $ref_item['url'] ) ? trim( (string) $ref_item['url'] ) : '';
				} elseif ( is_string( $ref_item ) ) {
					$r_url = trim( $ref_item );
				}
				if ( '' === $r_url && $r_id <= 0 ) {
					continue;
				}
				$push_candidate( $r_id, $r_url );
			}
		}

		return array(
			'refs' => $refs,
			'meta' => $meta,
		);
	}

	/**
	 * Collect ordered admin reference images as compact data URIs / URLs for Runware.
	 *
	 * @param array<string, mixed> $line Field config.
	 * @return string[]
	 */
	private static function collect_admin_reference_images( array $line ) {
		$collected = self::collect_admin_reference_images_with_meta( $line );
		$out       = array();
		foreach ( $collected['refs'] as $i => $src ) {
			if ( '' !== $src ) {
				$out[] = $src;
			} elseif ( ! empty( $collected['meta'][ $i ]['local_path'] ) && is_readable( (string) $collected['meta'][ $i ]['local_path'] ) ) {
				$raw = @file_get_contents( (string) $collected['meta'][ $i ]['local_path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
				if ( is_string( $raw ) && '' !== $raw ) {
					$uri = AiMediaStore::bytes_to_compact_data_uri( $raw, 1280 );
					if ( '' !== $uri ) {
						$out[] = $uri;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Replace optional admin convenience tokens in predefined prompt (e.g. `{{customer_image}}`).
	 *
	 * @param string $prompt         Raw admin prompt.
	 * @param int    $customer_index 1-based position of customer photo inside referenceImages array (0 if none).
	 * @return string
	 */
	private static function resolve_prompt_tokens( $prompt, $customer_index = 0 ) {
		$out = trim( (string) $prompt );
		if ( $customer_index > 0 ) {
			$out = str_ireplace(
				array( '{{customer_image}}', '{{client_image}}', '{{uploaded_image}}' ),
				'image ' . $customer_index,
				$out
			);
		}
		return $out;
	}

	/**
	 * Compute the exact visual aspect ratio (width / height) of the admin-defined field box
	 * on its printable side's reference garment mockup (honoring `lock_aspect_ratio`, `flat_object`,
	 * per-side physical dimensions, and per-view reference placements) so Runware generates artwork
	 * matching the defined print area natively.
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string, mixed> $config     Product config.
	 * @param array<string, mixed> $line       Target AI field config.
	 * @return float
	 */
	private static function compute_field_visual_ratio( $product_id, array $config, array $line ) {
		$side_id  = ! empty( $line['side_id'] ) ? sanitize_key( (string) $line['side_id'] ) : 'front';
		$views    = ! empty( $config['preview_views'] ) && is_array( $config['preview_views'] ) ? $config['preview_views'] : array();
		$ref_view = SceneGraphSchema::get_side_reference_view( $views, $side_id );

		$box_w = isset( $line['box_width'] ) ? max( 1.0, floatval( $line['box_width'] ) ) : 40.0;
		$box_h = isset( $line['box_height'] ) ? max( 1.0, floatval( $line['box_height'] ) ) : 30.0;
		if ( is_array( $ref_view ) && ! empty( $ref_view['id'] ) && ! empty( $line['placements'][ $ref_view['id'] ] ) && is_array( $line['placements'][ $ref_view['id'] ] ) ) {
			$rp = $line['placements'][ $ref_view['id'] ];
			if ( isset( $rp['box_width'] ) && floatval( $rp['box_width'] ) > 0 ) {
				$box_w = max( 1.0, floatval( $rp['box_width'] ) );
			}
			if ( isset( $rp['box_height'] ) && floatval( $rp['box_height'] ) > 0 ) {
				$box_h = max( 1.0, floatval( $rp['box_height'] ) );
			}
		}

		$side_def = null;
		if ( ! empty( $config['print_sides'] ) && is_array( $config['print_sides'] ) ) {
			foreach ( $config['print_sides'] as $ps ) {
				if ( is_array( $ps ) && ! empty( $ps['id'] ) && (string) $ps['id'] === $side_id ) {
					$side_def = $ps;
					break;
				}
			}
		}

		$is_locked = ( null !== $side_def && array_key_exists( 'lock_aspect_ratio', $side_def ) )
			? ( ! empty( $side_def['lock_aspect_ratio'] ) || ( isset( $side_def['product_type'] ) && 'flat_object' === $side_def['product_type'] ) )
			: ( ! empty( $config['lock_aspect_ratio'] ) || ( isset( $config['product_type'] ) && 'flat_object' === $config['product_type'] ) );
		$side_rw   = ( null !== $side_def && ! empty( $side_def['print_real_width'] ) )
			? floatval( $side_def['print_real_width'] )
			: ( ! empty( $config['print_real_width'] ) ? floatval( $config['print_real_width'] ) : 0.0 );
		$side_rh   = ( null !== $side_def && ! empty( $side_def['print_real_height'] ) )
			? floatval( $side_def['print_real_height'] )
			: ( ! empty( $config['print_real_height'] ) ? floatval( $config['print_real_height'] ) : 0.0 );

		$stage_ratio = 0.0;
		if ( $is_locked && $side_rw > 0 && $side_rh > 0 ) {
			$stage_ratio = $side_rw / $side_rh;
		}

		if ( $stage_ratio <= 0 && is_array( $ref_view ) ) {
			$view_att_id = ! empty( $ref_view['image_id'] ) ? absint( $ref_view['image_id'] ) : 0;
			if ( $view_att_id <= 0 && ! empty( $ref_view['image_url'] ) && function_exists( 'attachment_url_to_postid' ) ) {
				$view_att_id = absint( attachment_url_to_postid( (string) $ref_view['image_url'] ) );
			}
			if ( $view_att_id > 0 && function_exists( 'wp_get_attachment_image_src' ) ) {
				$src = wp_get_attachment_image_src( $view_att_id, 'full' );
				if ( is_array( $src ) && ! empty( $src[1] ) && ! empty( $src[2] ) && (int) $src[2] > 0 ) {
					$stage_ratio = (float) $src[1] / (float) $src[2];
				}
			}
		}

		if ( $stage_ratio <= 0 && $product_id > 0 && function_exists( 'get_post_thumbnail_id' ) && function_exists( 'wp_get_attachment_image_src' ) ) {
			$thumb_id = get_post_thumbnail_id( $product_id );
			if ( $thumb_id ) {
				$src = wp_get_attachment_image_src( $thumb_id, 'full' );
				if ( is_array( $src ) && ! empty( $src[1] ) && ! empty( $src[2] ) && (int) $src[2] > 0 ) {
					$stage_ratio = (float) $src[1] / (float) $src[2];
				}
			}
		}

		if ( $stage_ratio <= 0 ) {
			if ( $side_rw > 0 && $side_rh > 0 ) {
				$stage_ratio = $side_rw / $side_rh;
			} else {
				$stage_ratio = ! empty( $config['print_aspect_ratio'] ) && floatval( $config['print_aspect_ratio'] ) > 0
					? floatval( $config['print_aspect_ratio'] )
					: 1.0;
			}
		}

		return max( 0.25, min( 4.0, ( $box_w * $stage_ratio ) / $box_h ) );
	}

	/**
	 * Convert technical Runware errors into clear, safe customer-facing messages without leaking internal details.
	 *
	 * @param \WP_Error $error Error object.
	 * @return string
	 */
	private static function friendly_storefront_error( \WP_Error $error ) {
		$code = $error->get_error_code();
		$msg  = strtolower( (string) $error->get_error_message() );

		if ( 'missing_api_key' === $code || 'missing_model' === $code ) {
			return __( 'Le générateur IA est momentanément indisponible. Veuillez réessayer plus tard.', 'mr-tee-editor' );
		}
		if ( false !== strpos( $msg, 'nsfw' ) || false !== strpos( $msg, 'safety' ) || false !== strpos( $msg, 'blocked' ) || false !== strpos( $msg, 'policy' ) ) {
			return __( 'Cette image ne peut pas être traitée par notre filtre de sécurité. Veuillez choisir une autre photo.', 'mr-tee-editor' );
		}
		if ( false !== strpos( $msg, 'timeout' ) || false !== strpos( $msg, 'timed out' ) ) {
			return __( 'La génération prend un peu plus de temps que prévu. Veuillez réessayer.', 'mr-tee-editor' );
		}
		return __( 'Impossible de générer l\'image pour le moment. Veuillez réessayer avec une photo nette.', 'mr-tee-editor' );
	}
}
