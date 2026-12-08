<?php
/**
 * Mr. Tee Editor - Runware AI API Client
 *
 * Unified HTTP client for https://api.runware.ai/v1 supporting:
 * - Multi-reference image editing & generation (`inputs.referenceImages` for Google Nano Banana,
 *   ByteDance Seedream, OpenAI GPT Image, BFL FLUX 2/3, MiniMax, etc., plus legacy Runware diffusion fallback)
 * - Automatic aspect-ratio dimension snapping matched to the admin-defined print area
 * - Async task recovery polling (`taskType: "getResponse"`)
 * - Optional AI Background Removal (`taskType: "removeBackground"`, `runware:110@1`)
 * - Zero-cost API key connection testing (`taskType: "modelSearch"`)
 *
 * @package MrTeeEditor\AI
 */

namespace MrTeeEditor\AI;

use MrTeeEditor\Registry\AiRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RunwareClient {

	const API_URL = 'https://api.runware.ai/v1';

	/**
	 * Test Runware API key validity using a zero-cost utility task (`modelSearch`).
	 *
	 * @param string $api_key Optional explicit key to test; defaults to saved key.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function test_connection( $api_key = '' ) {
		$key = trim( (string) $api_key );
		if ( '' === $key ) {
			$key = AiRegistry::get_api_key();
		}
		if ( '' === $key ) {
			return new \WP_Error( 'missing_api_key', __( 'Aucune clé API Runware renseignée.', 'mr-tee-editor' ) );
		}

		$payload = array(
			array(
				'taskType' => 'modelSearch',
				'taskUUID' => wp_generate_uuid4(),
				'search'   => 'flux',
				'limit'    => 1,
			),
		);

		$res = self::post_tasks( $payload, $key, 20 );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		return array(
			'ok'      => true,
			'message' => __( 'Connexion à l\'API Runware réussie ! Clé API valide.', 'mr-tee-editor' ),
		);
	}

	/**
	 * Query Runware's zero-cost `modelSearch` API for an exact AIR ID (fallback for community/Civitai/private models).
	 *
	 * @param string $air_id  AIR identifier.
	 * @param string $api_key Optional explicit key; defaults to saved key.
	 * @return array<string, mixed>|\WP_Error Matching model metadata or error.
	 */
	public static function search_model_by_air( $air_id, $api_key = '' ) {
		$key = trim( (string) $api_key );
		if ( '' === $key ) {
			$key = AiRegistry::get_api_key();
		}
		if ( '' === $key ) {
			return new \WP_Error( 'missing_api_key', __( 'Aucune clé API Runware renseignée.', 'mr-tee-editor' ) );
		}

		$clean_air = trim( (string) $air_id );
		$payload   = array(
			array(
				'taskType' => 'modelSearch',
				'taskUUID' => wp_generate_uuid4(),
				'search'   => $clean_air,
				'limit'    => 10,
			),
		);

		$res = self::post_tasks( $payload, $key, 20 );
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$items     = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();
		$air_lower = strtolower( $clean_air );
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['results'] ) || ! is_array( $item['results'] ) ) {
				continue;
			}
			foreach ( $item['results'] as $hit ) {
				if ( is_array( $hit ) && ! empty( $hit['air'] ) && strtolower( (string) $hit['air'] ) === $air_lower ) {
					return $hit;
				}
			}
		}

		return new \WP_Error( 'model_search_not_found', __( 'Modèle introuvable via modelSearch.', 'mr-tee-editor' ) );
	}

	/**
	 * Determine effective native transparency mode for a model (uses detected `spec` with safe fallback).
	 *
	 * @param array<string, mixed> $model Model entry.
	 * @return string 'settings_background' | 'settings_background_mode' | 'settings_background_ref_only' | 'prompt_rgba' | 'vector_svg' | 'none'
	 */
	public static function resolve_transparency_mode( array $model ) {
		$spec = ( ! empty( $model['spec'] ) && is_array( $model['spec'] ) ) ? $model['spec'] : array();
		if ( ! empty( $spec['transparency_mode'] ) && is_string( $spec['transparency_mode'] ) ) {
			return (string) $spec['transparency_mode'];
		}
		$air_lower = strtolower( (string) ( $model['air_id'] ?? '' ) );
		if ( 'bytedance:seedream@5.5' === $air_lower || 'ideogram:4.6@0' === $air_lower || 'openai:4@1' === $air_lower || 0 === strpos( $air_lower, 'openai:gpt-image@2.5' ) || 0 === strpos( $air_lower, 'openai:gpt-image@2.6' ) ) {
			return 'settings_background';
		}
		if ( 'bytedance:seedream@5.0-flash' === $air_lower || 'bytedance:seedream@5.0-pro' === $air_lower ) {
			return 'settings_background_ref_only';
		}
		if ( 0 === strpos( $air_lower, 'sourceful:riverflow-2.5@' ) ) {
			return 'settings_background_mode';
		}
		if ( 'alibaba:qwen-image@2.1-pro' === $air_lower ) {
			return 'prompt_rgba';
		}
		if ( false !== strpos( $air_lower, '@vector' ) || 'ideogram:vector@1.0' === $air_lower || 'recraft:1@1' === $air_lower || 'picsart:1@1' === $air_lower ) {
			return 'vector_svg';
		}
		return 'none';
	}

	/**
	 * Determine whether a model's detected Runware spec confirms it is strictly Text-to-Image-only (accepts zero reference images).
	 *
	 * @param array<string, mixed> $model Model entry.
	 * @return bool
	 */
	public static function is_text_to_image_only( array $model ) {
		$spec = ( ! empty( $model['spec'] ) && is_array( $model['spec'] ) ) ? $model['spec'] : array();
		if ( empty( $spec ) ) {
			return false;
		}
		$in_key = isset( $spec['input_key'] ) ? strtolower( trim( (string) $spec['input_key'] ) ) : '';
		return ( '' === $in_key || 'none' === $in_key )
			&& array_key_exists( 'max_refs', $spec )
			&& 0 === (int) $spec['max_refs'];
	}

	/**
	 * Execute an AI image generation / multi-reference swap task on Runware.
	 *
	 * @param array<string, mixed> $params {
	 *   @type array<string, mixed> $model              Resolved model entry from AiRegistry.
	 *   @type string               $prompt             Resolved positive prompt (server-side only).
	 *   @type string[]             $reference_images   Ordered reference images (URLs or data URIs).
	 *   @type float                $target_ratio       Target visual width/height ratio of defined print field.
	 *   @type string               $size_mode          'auto_box' | 'match_reference' | 'custom_dim'.
	 *   @type string               $quality_override   Optional per-field quality / resolution / steps override.
	 *   @type string               $dimension_override Optional per-field explicit "WxH" or "custom".
	 *   @type int                  $custom_width       Optional custom width when `custom_dim` selected.
	 *   @type int                  $custom_height      Optional custom height when `custom_dim` selected.
	 *   @type bool                 $transparent_bg     Whether native transparent background was requested.
	 *   @type string               $output_format      Optional explicit output format ('JPG'|'PNG'|'WEBP'|'SVG').
	 *   @type string               $task_uuid          Optional UUID for async polling correlation.
	 * }
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function generate_image( array $params ) {
		$api_key = AiRegistry::get_api_key();
		if ( '' === $api_key ) {
			return new \WP_Error(
				'missing_api_key',
				__( 'Clé API Runware non configurée. Veuillez l\'ajouter dans le Gestionnaire IA.', 'mr-tee-editor' )
			);
		}

		$model = ! empty( $params['model'] ) && is_array( $params['model'] )
			? $params['model']
			: AiRegistry::resolve_model();

		if ( empty( $model ) || empty( $model['air_id'] ) ) {
			return new \WP_Error(
				'missing_model',
				__( 'Aucun modèle IA n\'est configuré. Ajoutez un modèle dans le Gestionnaire IA.', 'mr-tee-editor' )
			);
		}

		$prompt   = isset( $params['prompt'] ) ? trim( (string) $params['prompt'] ) : '';
		$t2i_only = self::is_text_to_image_only( $model );
		$raw_refs = ( ! $t2i_only && ! empty( $params['reference_images'] ) && is_array( $params['reference_images'] ) )
			? array_values( $params['reference_images'] )
			: array();
		$ref_meta = ( ! $t2i_only && ! empty( $params['reference_meta'] ) && is_array( $params['reference_meta'] ) )
			? array_values( $params['reference_meta'] )
			: array();

		$refs              = array();
		$inline_refs       = array();
		$used_cached_uuids = array();
		$pending_uploads   = array();
		$first_ref_ratio   = 0.0;
		$key_hash          = substr( md5( $api_key ), 0, 10 );

		foreach ( $raw_refs as $idx => $raw_val ) {
			$src  = trim( (string) $raw_val );
			$meta = ( isset( $ref_meta[ $idx ] ) && is_array( $ref_meta[ $idx ] ) ) ? $ref_meta[ $idx ] : array();
			$ckey = ! empty( $meta['cache_key'] ) ? (string) $meta['cache_key'] : '';
			$tkey = '' !== $ckey ? ( 'mr_tee_ai_rw_ref_' . substr( md5( $ckey . '|' . $key_hash ), 0, 20 ) ) : '';

			$cached = ( '' !== $tkey && function_exists( 'get_transient' ) ) ? get_transient( $tkey ) : false;
			if ( is_array( $cached ) && ! empty( $cached['uuid'] ) && is_string( $cached['uuid'] ) ) {
				$refs[]              = $cached['uuid'];
				$inline_refs[]       = $src;
				$used_cached_uuids[] = array(
					'idx'        => count( $refs ) - 1,
					'tkey'       => $tkey,
					'local_path' => ! empty( $meta['local_path'] ) ? (string) $meta['local_path'] : '',
					'fallback'   => $src,
				);
				if ( 1 === count( $refs ) && ! empty( $cached['ratio'] ) ) {
					$first_ref_ratio = (float) $cached['ratio'];
				}
				continue;
			}

			// Cold miss: materialize inline bytes lazily if caller skipped encoding.
			if ( '' === $src && ! empty( $meta['local_path'] ) && is_readable( (string) $meta['local_path'] ) ) {
				$raw_b = @file_get_contents( (string) $meta['local_path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
				if ( is_string( $raw_b ) && '' !== $raw_b ) {
					$src = AiMediaStore::bytes_to_compact_data_uri( $raw_b, 1280 );
					if ( '' !== $src && empty( $meta['ratio'] ) ) {
						$meta['ratio'] = self::extract_reference_aspect_ratio( $src );
					}
				}
			}

			if ( '' === $src ) {
				continue;
			}

			$refs[]        = $src;
			$inline_refs[] = $src;
			if ( 1 === count( $refs ) && ! empty( $meta['ratio'] ) ) {
				$first_ref_ratio = (float) $meta['ratio'];
			}

			// Batch a zero-cost parallel `imageUpload` in the same HTTP call so every subsequent shopper
			// reuses a 36-byte Runware UUID with zero disk read and zero reference upload overhead.
			if ( '' !== $tkey && 0 === stripos( $src, 'data:image/' ) && count( $pending_uploads ) < 3 ) {
				$up_uuid                     = wp_generate_uuid4();
				$pending_uploads[ $up_uuid ] = array(
					'tkey'  => $tkey,
					'image' => $src,
					'ratio' => ! empty( $meta['ratio'] ) ? (float) $meta['ratio'] : self::extract_reference_aspect_ratio( $src ),
				);
			}
		}

		if ( '' === $prompt && empty( $refs ) ) {
			return new \WP_Error(
				'empty_prompt',
				__( 'Le champ IA n\'a ni prompt prédéfini ni image de référence configurée.', 'mr-tee-editor' )
			);
		}

		$air_id             = (string) $model['air_id'];
		$provider           = self::detect_provider( $air_id );
		$ref_format         = self::resolve_ref_format( $model, $provider, $air_id );
		$target_ratio       = isset( $params['target_ratio'] ) && floatval( $params['target_ratio'] ) > 0
			? max( 0.25, min( 4.0, floatval( $params['target_ratio'] ) ) )
			: 1.0;
		$raw_size_mode      = isset( $params['size_mode'] ) ? (string) $params['size_mode'] : 'auto_box';
		$size_mode          = in_array( $raw_size_mode, array( 'auto_box', 'match_reference', 'custom_dim' ), true ) ? $raw_size_mode : 'auto_box';
		$task_uuid          = ! empty( $params['task_uuid'] ) ? sanitize_text_field( (string) $params['task_uuid'] ) : wp_generate_uuid4();
		$needs_alpha        = ! empty( $params['needs_alpha'] );
		$transparent_bg     = ! empty( $params['transparent_bg'] );
		$quality_override   = isset( $params['quality_override'] ) ? trim( (string) $params['quality_override'] ) : '';
		$dimension_override = isset( $params['dimension_override'] ) ? trim( (string) $params['dimension_override'] ) : '';
		$custom_width       = isset( $params['custom_width'] ) ? absint( $params['custom_width'] ) : 0;
		$custom_height      = isset( $params['custom_height'] ) ? absint( $params['custom_height'] ) : 0;
		$output_format      = isset( $params['output_format'] ) ? strtoupper( trim( (string) $params['output_format'] ) ) : '';
		$upscale_requested  = ! empty( $params['upscale_requested'] );

		// Determine if this model can satisfy transparent background natively in a single API call.
		$trans_mode       = self::resolve_transparency_mode( $model );
		$want_transparent = ( $transparent_bg || $needs_alpha );
		$is_svg_output    = ( 'vector_svg' === $trans_mode || 'SVG' === $output_format );
		$can_native_trans = false;
		if ( $is_svg_output ) {
			$can_native_trans = true;
		} elseif ( $want_transparent ) {
			if ( in_array( $trans_mode, array( 'settings_background', 'settings_background_mode', 'provider_background', 'prompt_rgba' ), true ) ) {
				$can_native_trans = true;
			} elseif ( 'settings_background_ref_only' === $trans_mode && 1 === count( $refs ) ) {
				$can_native_trans = true;
			}
		}

		// When native transparency/SVG handles output directly, skip SwinIR RGB upscale & RMBG so inline base64/dataURI fast path stays active!
		// When transparency was requested but native alpha cannot run (e.g. Seedream 5.0 with 2+ refs), keep URL mode for fallback RMBG.
		$effective_upscale = ( $upscale_requested && ! $can_native_trans && ! $is_svg_output );
		$has_postprocess   = isset( $params['has_postprocess'] )
			? (bool) $params['has_postprocess']
			: ( $effective_upscale || ( $want_transparent && ! $can_native_trans ) );
		if ( $can_native_trans || $is_svg_output ) {
			$has_postprocess = false;
		}

		$orig_task_uuid = $task_uuid;
		$effective_qual = '' !== $quality_override ? $quality_override : ( isset( $model['quality'] ) ? trim( (string) $model['quality'] ) : '' );
		$quality_parts  = '' !== $effective_qual ? array_map( 'trim', explode( ';', $effective_qual ) ) : array( '' );
		$main_quality   = strtolower( $quality_parts[0] );

		$notify_retry_uuid = static function ( $new_uuid ) use ( $params, $orig_task_uuid ) {
			if ( ! empty( $params['on_retry_uuid'] ) && is_callable( $params['on_retry_uuid'] ) ) {
				call_user_func( $params['on_retry_uuid'], $orig_task_uuid, $new_uuid );
			}
		};

		$effective_ratio = $target_ratio;
		if ( 'match_reference' === $size_mode && ! empty( $refs ) ) {
			$ref_ratio = $first_ref_ratio > 0 ? $first_ref_ratio : self::extract_reference_aspect_ratio( $refs[0] );
			if ( $ref_ratio > 0 ) {
				$effective_ratio = $ref_ratio;
			}
		}

		$build_ctx = array(
			'model'              => $model,
			'air_id'             => $air_id,
			'provider'           => $provider,
			'ref_format'         => $ref_format,
			'prompt'             => $prompt,
			'refs'               => $refs,
			'target_ratio'       => $effective_ratio,
			'size_mode'          => $size_mode,
			'task_uuid'          => $task_uuid,
			'needs_alpha'        => $can_native_trans,
			'native_transparent' => $can_native_trans,
			'transparency_mode'  => $trans_mode,
			'quality_override'   => $quality_override,
			'dimension_override' => $dimension_override,
			'custom_width'       => $custom_width,
			'custom_height'      => $custom_height,
			'output_format'      => $output_format,
			'has_postprocess'    => $has_postprocess,
			'prefer_async'       => ! empty( $params['prefer_async'] ),
		);

		$task = self::build_inference_task( $build_ctx );

		$batch_tasks = array( $task );
		foreach ( $pending_uploads as $up_uuid => $up_info ) {
			$batch_tasks[] = array(
				'taskType' => 'imageUpload',
				'taskUUID' => $up_uuid,
				'image'    => $up_info['image'],
			);
		}

		$response = self::post_tasks( $batch_tasks, $api_key, 95, $task_uuid );

		// Persist any newly uploaded admin reference UUIDs returned alongside the inference response.
		if ( ! is_wp_error( $response ) && ! empty( $pending_uploads ) && ! empty( $response['data'] ) && is_array( $response['data'] ) && function_exists( 'set_transient' ) ) {
			foreach ( $response['data'] as $item ) {
				if ( is_array( $item ) && ! empty( $item['taskUUID'] ) && isset( $pending_uploads[ $item['taskUUID'] ] ) && ! empty( $item['imageUUID'] ) ) {
					$uinfo = $pending_uploads[ $item['taskUUID'] ];
					set_transient(
						$uinfo['tkey'],
						array(
							'uuid'  => (string) $item['imageUUID'],
							'ratio' => (float) $uinfo['ratio'],
						),
						12 * HOUR_IN_SECONDS
					);
				}
			}
		}

		// Smart single retry if a cached UUID expired, a custom model expects an alternate referenceImages placement,
		// or a provider rejects an optional parameter (e.g. acceleration / outputQuality / base64Data / outputFormat / steps).
		if ( is_wp_error( $response ) ) {
			$err_msg = strtolower( $response->get_error_message() );
			$retried = false;

			// Auto-heal stale/expired cached Runware imageUUIDs by invalidating transient and retrying with inline data URI.
			if ( ! empty( $used_cached_uuids ) && ( false !== strpos( $err_msg, 'uuid' ) || false !== strpos( $err_msg, 'not found' ) || false !== strpos( $err_msg, 'expired' ) || false !== strpos( $err_msg, 'invalid image' ) || false !== strpos( $err_msg, 'reference' ) ) ) {
				$healed_refs = $refs;
				foreach ( $used_cached_uuids as $cu ) {
					if ( function_exists( 'delete_transient' ) ) {
						delete_transient( $cu['tkey'] );
					}
					$fallback = $cu['fallback'];
					if ( '' === $fallback && '' !== $cu['local_path'] && is_readable( $cu['local_path'] ) ) {
						$rb = @file_get_contents( $cu['local_path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
						if ( is_string( $rb ) && '' !== $rb ) {
							$fallback = AiMediaStore::bytes_to_compact_data_uri( $rb, 1280 );
						}
					}
					if ( '' !== $fallback ) {
						$healed_refs[ $cu['idx'] ] = $fallback;
					}
				}
				$alt_uuid               = wp_generate_uuid4();
				$alt_ctx                = $build_ctx;
				$alt_ctx['refs']        = $healed_refs;
				$alt_ctx['task_uuid']   = $alt_uuid;
				$alt_task               = self::build_inference_task( $alt_ctx );
				$task_uuid              = $alt_uuid;
				$notify_retry_uuid( $task_uuid );
				$response               = self::post_tasks( array( $alt_task ), $api_key, 95, $task_uuid );
				$retried                = true;
			} elseif ( ! empty( $refs ) && count( $refs ) > 1 && ( false !== strpos( $err_msg, 'between 1 and 1' ) || false !== strpos( $err_msg, 'invalid number of elements' ) || false !== strpos( $err_msg, 'at most 1' ) ) ) {
				unset( $task['inputs'], $task['referenceImages'] );
				$task['seedImage']       = $refs[0];
				$task['strength']        = 0.78;
				$task['referenceImages'] = array( $refs[ count( $refs ) - 1 ] );
				$task['taskUUID']        = wp_generate_uuid4();
				$task_uuid               = $task['taskUUID'];
				$notify_retry_uuid( $task_uuid );
				$response                = self::post_tasks( array( $task ), $api_key, 95, $task_uuid );
				$retried                 = true;
			} elseif ( ! empty( $refs ) && ( false !== strpos( $err_msg, 'referenceimages' ) || false !== strpos( $err_msg, 'inputs' ) || false !== strpos( $err_msg, 'seedimage' ) ) ) {
				$alt_uuid             = wp_generate_uuid4();
				$air_lower            = strtolower( (string) $air_id );
				$is_base_flux_img2img = ( 'legacy' === $ref_format && false !== strpos( $air_lower, 'runware:100@' ) && ! empty( $task['referenceImages'] ) );
				if ( $is_base_flux_img2img ) {
					$alt_task              = $task;
					unset( $alt_task['referenceImages'], $alt_task['inputs'] );
					$alt_task['seedImage'] = $refs[ count( $refs ) - 1 ];
					$alt_task['strength']  = 0.75;
					$alt_task['taskUUID']  = $alt_uuid;
				} else {
					$alt_ctx               = $build_ctx;
					$alt_ctx['ref_format'] = ( 'inputs' === $ref_format ) ? 'legacy' : 'inputs';
					$alt_ctx['task_uuid']  = $alt_uuid;
					$alt_task              = self::build_inference_task( $alt_ctx );
				}
				$task_uuid = $alt_uuid;
				$notify_retry_uuid( $task_uuid );
				$response  = self::post_tasks( array( $alt_task ), $api_key, 95, $task_uuid );
				$retried   = true;
			} elseif ( false !== strpos( $err_msg, 'negativeprompt' ) || false !== strpos( $err_msg, 'steps' ) || false !== strpos( $err_msg, 'resolution' ) || false !== strpos( $err_msg, 'providersettings' ) || false !== strpos( $err_msg, 'settings' ) || false !== strpos( $err_msg, 'acceleration' ) || false !== strpos( $err_msg, 'outputquality' ) || false !== strpos( $err_msg, 'outputtype' ) || false !== strpos( $err_msg, 'outputformat' ) || false !== strpos( $err_msg, 'base64' ) || false !== strpos( $err_msg, 'background' ) ) {
				// If a non-background setting failed while native transparency was requested, preserve background flag if possible.
				$had_native_bg = $can_native_trans && ( false === strpos( $err_msg, 'background' ) );
				if ( ! $had_native_bg ) {
					$can_native_trans = false;
				}
				unset( $task['negativePrompt'], $task['steps'], $task['providerSettings'], $task['settings'], $task['enhancePrompt'], $task['acceleration'], $task['outputQuality'] );
				if ( $had_native_bg && 'settings_background' === $trans_mode ) {
					$task['settings'] = array( 'background' => 'transparent' );
				} elseif ( $had_native_bg && 'settings_background_mode' === $trans_mode ) {
					$task['settings'] = array( 'backgroundMode' => 'transparent' );
				}
				if ( isset( $task['outputType'] ) && 'URL' !== $task['outputType'] ) {
					$task['outputType'] = 'URL';
				}
				if ( false !== strpos( $err_msg, 'outputformat' ) || $had_native_bg ) {
					$task['outputFormat'] = 'PNG';
				}
				if ( isset( $task['resolution'] ) ) {
					unset( $task['resolution'] );
					list( $fw, $fh ) = self::resolve_dimensions( $model, $provider, $air_id, $effective_ratio, $main_quality );
					$task['width']   = $fw;
					$task['height']  = $fh;
				}
				$task['taskUUID'] = wp_generate_uuid4();
				$task_uuid        = $task['taskUUID'];
				$notify_retry_uuid( $task_uuid );
				$response         = self::post_tasks( array( $task ), $api_key, 95, $task_uuid );
				$retried          = true;
			} elseif ( in_array( $response->get_error_code(), array( 'runware_http_error', 'runware_invalid_json', 'runware_http_status' ), true ) || false !== strpos( $err_msg, 'overloaded' ) || false !== strpos( $err_msg, 'temporarily' ) || false !== strpos( $err_msg, 'internal server' ) || false !== strpos( $err_msg, 'bad gateway' ) ) {
				// Single automatic retry after brief backoff on transient Runware/network 5xx blips.
				sleep( 1 );
				$task['taskUUID'] = wp_generate_uuid4();
				$task_uuid        = $task['taskUUID'];
				$notify_retry_uuid( $task_uuid );
				$response         = self::post_tasks( array( $task ), $api_key, 95, $task_uuid );
				$retried          = true;
			}

			if ( $retried && is_wp_error( $response ) ) {
				return $response;
			}
			if ( is_wp_error( $response ) ) {
				return $response;
			}
		}

		$extracted = self::extract_image_result( $response, $task_uuid );
		if ( ! is_wp_error( $extracted ) && is_array( $extracted ) ) {
			$extracted['native_transparent'] = $can_native_trans;
			$extracted['output_format']      = isset( $task['outputFormat'] ) ? (string) $task['outputFormat'] : '';
		}
		return $extracted;
	}

	/**
	 * Poll Runware for an asynchronous / in-progress task result (`getResponse`).
	 *
	 * @param string $task_uuid Task UUID.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function poll_task( $task_uuid ) {
		$api_key = AiRegistry::get_api_key();
		if ( '' === $api_key ) {
			return new \WP_Error( 'missing_api_key', __( 'Clé API Runware non configurée.', 'mr-tee-editor' ) );
		}

		$uuid = preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) $task_uuid );
		if ( '' === $uuid ) {
			return new \WP_Error( 'invalid_task_uuid', __( 'Identifiant de tâche invalide.', 'mr-tee-editor' ) );
		}

		$payload = array(
			array(
				'taskType' => 'getResponse',
				'taskUUID' => $uuid,
			),
		);

		$response = self::post_tasks( $payload, $api_key, 25 );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return self::extract_image_result( $response, $uuid );
	}

	/**
	 * Remove background from an image using Runware `removeBackground` (configured model, default BiRefNet Matting `runware:112@9`).
	 *
	 * @param string $image_input Public URL or data URI.
	 * @param string $rmbg_model  Optional explicit RMBG AIR ID override.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function remove_background( $image_input, $rmbg_model = '' ) {
		$api_key = AiRegistry::get_api_key();
		if ( '' === $api_key ) {
			return new \WP_Error( 'missing_api_key', __( 'Clé API Runware non configurée.', 'mr-tee-editor' ) );
		}

		$model_air = trim( (string) $rmbg_model );
		if ( '' === $model_air ) {
			$model_air = AiRegistry::get_rmbg_model();
		}

		$task_uuid = wp_generate_uuid4();
		$task      = array(
			'taskType'     => 'removeBackground',
			'taskUUID'     => $task_uuid,
			'model'        => $model_air,
			'outputType'   => 'URL',
			'outputFormat' => 'PNG',
			'includeCost'  => true,
		);

		// Legacy `runware:110@1` uses top-level `inputImage`, while modern 2026 models (`runware:112@*`, `bria:2@1`, `ideogram:remove-background@0`) use `inputs.image`.
		if ( 'runware:110@1' === strtolower( $model_air ) ) {
			$task['inputImage'] = (string) $image_input;
		} else {
			$task['inputs'] = array(
				'image' => (string) $image_input,
			);
		}

		$response = self::post_tasks( array( $task ), $api_key, 60 );
		if ( is_wp_error( $response ) ) {
			// Safe automatic fallback to legacy `inputImage` if a specific RMBG model rejects `inputs.image`.
			if ( isset( $task['inputs'] ) ) {
				unset( $task['inputs'] );
				$task['inputImage'] = (string) $image_input;
				$task['taskUUID']   = wp_generate_uuid4();
				$task_uuid          = $task['taskUUID'];
				$response           = self::post_tasks( array( $task ), $api_key, 60 );
			}
			if ( is_wp_error( $response ) ) {
				return $response;
			}
		}

		return self::extract_image_result( $response, $task_uuid );
	}

	/**
	 * Upscale an image using Runware SwinIR (`taskType: "upscale"`, `runware:503@1`) for crisp 300 DPI printing.
	 *
	 * @param string $image_input Public URL or data URI.
	 * @param int    $factor      Upscale multiplier (2 or 4, defaults to 2).
	 * @param bool   $needs_alpha Whether output will feed into alpha removal or requires lossless PNG.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function upscale_image( $image_input, $factor = 2, $needs_alpha = true ) {
		$api_key = AiRegistry::get_api_key();
		if ( '' === $api_key ) {
			return new \WP_Error( 'missing_api_key', __( 'Clé API Runware non configurée.', 'mr-tee-editor' ) );
		}

		$upscale_factor = ( 4 === (int) $factor ) ? 4 : 2;
		$task_uuid      = wp_generate_uuid4();
		$task           = array(
			'taskType'      => 'upscale',
			'taskUUID'      => $task_uuid,
			'model'         => 'runware:503@1',
			'upscaleFactor' => $upscale_factor,
			'inputs'        => array(
				'image' => (string) $image_input,
			),
			'outputType'    => 'URL',
			'outputFormat'  => $needs_alpha ? 'PNG' : 'JPG',
			'includeCost'   => true,
		);
		if ( ! $needs_alpha ) {
			$task['outputQuality'] = 96;
		}

		$response = self::post_tasks( array( $task ), $api_key, 65 );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return self::extract_image_result( $response, $task_uuid );
	}

	/**
	 * Extract natural width/height aspect ratio from a base64 data URI reference image
	 * so `match_reference` works cleanly across all providers (including Qwen, OpenAI & FLUX).
	 *
	 * @param string $ref_input Reference image data URI or URL.
	 * @return float Aspect ratio (width / height), or 0.0 if unreadable.
	 */
	public static function extract_reference_aspect_ratio( $ref_input ) {
		$ref = trim( (string) $ref_input );
		if ( '' === $ref || 0 !== stripos( $ref, 'data:image/' ) ) {
			return 0.0;
		}
		$comma = strpos( $ref, ',' );
		if ( false === $comma ) {
			return 0.0;
		}
		$raw = base64_decode( substr( $ref, $comma + 1 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || '' === $raw ) {
			return 0.0;
		}
		$info = @getimagesizefromstring( $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $info || empty( $info[0] ) || empty( $info[1] ) || (int) $info[1] <= 0 ) {
			return 0.0;
		}
		return max( 0.25, min( 4.0, (float) $info[0] / (float) $info[1] ) );
	}

	/**
	 * Build the spec-driven, provider-aware Runware `imageInference` (or `vectorize`) task object.
	 *
	 * @param array<string, mixed> $ctx Build context.
	 * @return array<string, mixed>
	 */
	private static function build_inference_task( array $ctx ) {
		$model              = $ctx['model'];
		$spec               = ( ! empty( $model['spec'] ) && is_array( $model['spec'] ) ) ? $model['spec'] : array();
		$air_id             = $ctx['air_id'];
		$air_lower          = strtolower( (string) $air_id );
		$provider           = $ctx['provider'];
		$ref_format         = $ctx['ref_format'];
		$prompt             = $ctx['prompt'];
		$refs               = $ctx['refs'];
		$target_ratio       = $ctx['target_ratio'];
		$size_mode          = $ctx['size_mode'];
		$task_uuid          = $ctx['task_uuid'];
		$needs_alpha        = ! empty( $ctx['needs_alpha'] );
		$native_transparent = ! empty( $ctx['native_transparent'] );
		$trans_mode         = isset( $ctx['transparency_mode'] ) ? (string) $ctx['transparency_mode'] : 'none';
		$quality_override   = isset( $ctx['quality_override'] ) ? trim( (string) $ctx['quality_override'] ) : '';
		$dimension_override = isset( $ctx['dimension_override'] ) ? trim( (string) $ctx['dimension_override'] ) : '';
		$custom_width       = isset( $ctx['custom_width'] ) ? absint( $ctx['custom_width'] ) : 0;
		$custom_height      = isset( $ctx['custom_height'] ) ? absint( $ctx['custom_height'] ) : 0;
		$requested_format   = isset( $ctx['output_format'] ) ? strtoupper( trim( (string) $ctx['output_format'] ) ) : '';
		$has_postprocess    = ! empty( $ctx['has_postprocess'] );

		$quality_raw   = '' !== $quality_override ? $quality_override : ( isset( $model['quality'] ) ? trim( (string) $model['quality'] ) : '' );
		$quality_parts = '' !== $quality_raw ? array_map( 'trim', explode( ';', $quality_raw ) ) : array( '' );
		$main_quality  = strtolower( $quality_parts[0] );
		$upper_quality = strtoupper( $quality_parts[0] );

		// Determine task type & supported output formats from detected Runware OpenAPI spec.
		$task_type        = ! empty( $spec['task_type'] ) ? (string) $spec['task_type'] : 'imageInference';
		$supported_fmts   = ( ! empty( $spec['output_formats'] ) && is_array( $spec['output_formats'] ) ) ? $spec['output_formats'] : array( 'JPG', 'PNG', 'WEBP' );
		$has_out_quality  = ! isset( $spec['has_output_quality'] ) || ! empty( $spec['has_output_quality'] );
		$is_svg_only      = ( array( 'SVG' ) === $supported_fmts || 'vectorize' === $task_type || 'vector_svg' === $trans_mode );

		// Pick spec-compliant output format (enforcing PNG/WEBP when transparent alpha is needed).
		if ( $is_svg_only ) {
			$out_format = 'SVG';
		} elseif ( '' !== $requested_format && in_array( $requested_format, $supported_fmts, true ) ) {
			$out_format = $requested_format;
		} else {
			$out_format = ( $needs_alpha || $native_transparent ) ? 'PNG' : 'JPG';
		}

		if ( ( $needs_alpha || $native_transparent ) && 'JPG' === $out_format ) {
			$out_format = in_array( 'PNG', $supported_fmts, true ) ? 'PNG' : ( in_array( 'WEBP', $supported_fmts, true ) ? 'WEBP' : $supported_fmts[0] );
		}
		if ( ! in_array( $out_format, $supported_fmts, true ) && ! empty( $supported_fmts[0] ) ) {
			$out_format = $supported_fmts[0];
		}

		// Prompt-driven native RGBA (e.g. alibaba:qwen-image@2.1-pro) requires Runware's documented alpha instruction.
		$final_prompt = '' !== $prompt ? $prompt : 'High quality realistic photograph';
		if ( $native_transparent && 'prompt_rgba' === $trans_mode && false === stripos( $final_prompt, 'alpha channel' ) ) {
			$final_prompt = rtrim( $final_prompt, ". \t\n\r" ) . '. This is an RGBA image with transparency. The image has alpha channel and the background is transparent.';
		}

		// Fast inline return when no post-processing (upscale / removeBackground) is chained:
		// eliminates secondary ~1.0-1.2s im.runware.ai download roundtrip even for native transparent PNG/WEBP/SVG!
		$inline_fast = ( ! $has_postprocess );
		$output_type = $inline_fast ? ( 'SVG' === $out_format ? 'dataURI' : 'base64Data' ) : 'URL';

		$is_image_vectorizer = ( 'vectorize' === $task_type && 'inputs.image' === (string) ( $spec['input_key'] ?? '' ) );
		$prefer_async        = ! empty( $ctx['prefer_async'] );
		$is_slow_model       = (
			'runware:108@22' === $air_lower
			|| 'runware:400@1' === $air_lower
			|| 'runware:400@3' === $air_lower
			|| 'runware:106@1' === $air_lower
			|| 0 === strpos( $air_lower, 'openai:' )
		);

		$task = array(
			'taskType'     => $task_type,
			'taskUUID'     => $task_uuid,
			'model'        => $air_id,
			'outputType'   => $output_type,
			'outputFormat' => $out_format,
			'includeCost'  => true,
		);
		if ( $prefer_async && $is_slow_model ) {
			$task['deliveryMethod'] = 'async';
		}
		if ( ! $is_image_vectorizer ) {
			$task['positivePrompt'] = $final_prompt;
		}
		if ( 'vectorize' !== $task_type ) {
			$task['numberResults'] = 1;
		}
		if ( $has_out_quality && in_array( $out_format, array( 'JPG', 'WEBP' ), true ) ) {
			$task['outputQuality'] = ( 'WEBP' === $out_format ) ? 95 : 96;
		}

		// Slice references safely if model spec caps max_refs (keeping admin ref #1 and customer photo last).
		// On confirmed Text-to-Image-ONLY models (spec present, input_key none/empty, max_refs === 0), strip refs BEFORE sizing checks so Runware never returns HTTP 400.
		$effective_refs = $refs;
		if ( self::is_text_to_image_only( $model ) ) {
			$effective_refs = array();
		} else {
			$max_refs = ! empty( $spec['max_refs'] ) ? (int) $spec['max_refs'] : 0;
			if ( $max_refs > 0 && count( $effective_refs ) > $max_refs ) {
				if ( 1 === $max_refs ) {
					$effective_refs = array( $effective_refs[ count( $effective_refs ) - 1 ] );
				} else {
					$head           = array_slice( $effective_refs, 0, $max_refs - 1 );
					$head[]         = $effective_refs[ count( $effective_refs ) - 1 ];
					$effective_refs = $head;
				}
			}
		}

		// Determine output sizing: NEVER send `resolution` AND `width`/`height` together.
		// Pure image-to-SVG vectorizers (recraft:1@1, picsart:1@1) preserve input dimensions and reject width/height.
		$res_enum          = ( ! empty( $spec['resolution_enum'] ) && is_array( $spec['resolution_enum'] ) ) ? $spec['resolution_enum'] : array();
		$res_requires_refs = ! empty( $spec['resolution_requires_refs'] );
		$ref_only_res      = ( ! empty( $spec['ref_only_resolutions'] ) && is_array( $spec['ref_only_resolutions'] ) ) ? $spec['ref_only_resolutions'] : array();

		$is_valid_res_tier = false;
		if ( ! empty( $res_enum ) ) {
			$is_valid_res_tier = in_array( $upper_quality, $res_enum, true );
		} else {
			$is_valid_res_tier = in_array( $provider, array( 'google', 'bytedance', 'bfl', 'minimax', 'klingai', 'sourceful', 'krea', 'meta', 'xai' ), true )
				&& in_array( $upper_quality, array( '0.5K', '0.75K', '1K', '1.5K', '2K', '3K', '4K', '8K' ), true );
		}
		if ( $is_valid_res_tier ) {
			if ( ( $res_requires_refs || in_array( $upper_quality, $ref_only_res, true ) ) && empty( $effective_refs ) ) {
				$is_valid_res_tier = false;
			}
		}

		if ( ! $is_image_vectorizer ) {
			if ( 'custom_dim' === $size_mode ) {
				list( $cw, $ch ) = self::resolve_explicit_dimensions( $model, $dimension_override, $custom_width, $custom_height, $target_ratio, $upper_quality );
				$task['width']   = $cw;
				$task['height']  = $ch;
			} elseif ( 'match_reference' === $size_mode && ! empty( $effective_refs ) && $is_valid_res_tier ) {
				$task['resolution'] = $upper_quality;
			} else {
				list( $w, $h )  = self::resolve_dimensions( $model, $provider, $air_id, $target_ratio, $main_quality );
				$task['width']  = $w;
				$task['height'] = $h;
			}
		}

		// Attach reference images per model's detected Runware `input_key` (or heuristic fallback).
		// Note: T2I-only SVG models (e.g. recraft:v4@vector) already stripped `$effective_refs` via `is_text_to_image_only()`,
		// while ref-capable SVG/vectorize models (recraft:1@1, picsart:1@1, ideogram:vector@1.0, gpt-image@2.6-flare) receive their exact inputs.
		if ( ! empty( $effective_refs ) ) {
			$input_key = ! empty( $spec['input_key'] ) ? (string) $spec['input_key'] : '';
			if ( 'inputs.referenceImages' === $input_key ) {
				$task['inputs'] = array( 'referenceImages' => $effective_refs );
			} elseif ( 'inputs.seedImage' === $input_key ) {
				$task['inputs']   = array( 'seedImage' => $effective_refs[ count( $effective_refs ) - 1 ] );
				$task['strength'] = 0.75;
			} elseif ( 'inputs.image' === $input_key ) {
				$task['inputs'] = array( 'image' => $effective_refs[ count( $effective_refs ) - 1 ] );
			} elseif ( 'referenceImages' === $input_key ) {
				$task['referenceImages'] = $effective_refs;
			} elseif ( 'seedImage' === $input_key ) {
				$task['seedImage'] = $effective_refs[ count( $effective_refs ) - 1 ];
				$task['strength']  = 0.75;
			} elseif ( 'inputs' === $ref_format ) {
				$task['inputs'] = array( 'referenceImages' => $effective_refs );
			} else {
				$is_flux_legacy = (
					false !== strpos( $air_lower, 'runware:10' ) ||
					false !== strpos( $air_lower, 'runware:40' ) ||
					false !== strpos( $air_lower, 'flux' )
				);
				if ( $is_flux_legacy ) {
					if ( count( $effective_refs ) > 1 ) {
						$task['seedImage']       = $effective_refs[0];
						$task['strength']        = 0.78;
						$task['referenceImages'] = array( $effective_refs[ count( $effective_refs ) - 1 ] );
					} else {
						$task['referenceImages'] = array( $effective_refs[0] );
					}
				} else {
					$task['seedImage'] = $effective_refs[ count( $effective_refs ) - 1 ];
					$task['strength']  = 0.75;
				}
			}
		}

		// Hardware acceleration on supported FLUX Klein models (matches Runware's fastest/cheapest benchmark path).
		$accel_ok = ! empty( $spec['acceleration_supported'] ) || 0 === strpos( $air_lower, 'runware:400@' ) || false !== strpos( $air_lower, 'flux@3-image-klein' );
		if ( $accel_ok && 'imageInference' === $task_type ) {
			$task['acceleration'] = 'high';
		}

		// Native Transparent Background parameter injection (exact Runware OpenAPI field).
		if ( $native_transparent ) {
			if ( 'settings_background' === $trans_mode || 'settings_background_ref_only' === $trans_mode ) {
				if ( ! isset( $task['settings'] ) || ! is_array( $task['settings'] ) ) {
					$task['settings'] = array();
				}
				$task['settings']['background'] = 'transparent';
			} elseif ( 'settings_background_mode' === $trans_mode ) {
				if ( ! isset( $task['settings'] ) || ! is_array( $task['settings'] ) ) {
					$task['settings'] = array();
				}
				$task['settings']['backgroundMode'] = 'transparent';
			} elseif ( 'provider_background' === $trans_mode && ! empty( $spec['transparency_path'] ) ) {
				$t_segs = explode( '.', (string) $spec['transparency_path'] );
				if ( count( $t_segs ) === 3 && 'providerSettings' === $t_segs[0] ) {
					$task['providerSettings'][ $t_segs[1] ][ $t_segs[2] ] = 'transparent';
				}
			}
		}

		// Spec-driven quality / steps / negativePrompt routing.
		$q_field = ! empty( $spec['quality_field'] ) ? (string) $spec['quality_field'] : '';
		if ( '' !== $main_quality ) {
			if ( 'settings.quality' === $q_field ) {
				if ( ! isset( $task['settings'] ) || ! is_array( $task['settings'] ) ) {
					$task['settings'] = array();
				}
				$task['settings']['quality'] = $main_quality;
			} elseif ( 0 === strpos( $q_field, 'providerSettings.' ) ) {
				$q_segs = explode( '.', $q_field );
				if ( count( $q_segs ) === 3 ) {
					$task['providerSettings'][ $q_segs[1] ][ $q_segs[2] ] = $main_quality;
				}
			} elseif ( 'steps' === $q_field && is_numeric( $main_quality ) && (int) $main_quality > 0 ) {
				$s_min         = ! empty( $spec['steps_min'] ) ? max( 1, (int) $spec['steps_min'] ) : 1;
				$s_max         = ! empty( $spec['steps_max'] ) ? max( $s_min, (int) $spec['steps_max'] ) : 60;
				$task['steps'] = max( $s_min, min( $s_max, (int) $main_quality ) );
			} elseif ( '' === $q_field ) {
				// Legacy fallback when model was saved without detected `spec`.
				if ( 'openai' === $provider && in_array( $main_quality, array( 'low', 'medium', 'high', 'xhigh', 'max', 'auto', 'standard', 'hd' ), true ) ) {
					if ( false !== strpos( $air_lower, 'gpt-image@' ) ) {
						$task['settings']['quality'] = $main_quality;
					} else {
						$task['providerSettings']['openai']['quality'] = $main_quality;
					}
				} elseif ( 'ideogram' === $provider && in_array( $main_quality, array( 'very_low', 'low', 'medium', 'high' ), true ) ) {
					$task['settings']['quality'] = $main_quality;
				} elseif ( ( 'runware' === $provider || 'civitai' === $provider || false !== strpos( $air_lower, 'flux@3-image-klein' ) ) && is_numeric( $main_quality ) && (int) $main_quality > 0 ) {
					$task['steps'] = max( 1, min( 60, (int) $main_quality ) );
				}
			}
		}

		// Negative prompt only on models that support it.
		$supports_neg = isset( $spec['negative_prompt_supported'] )
			? ! empty( $spec['negative_prompt_supported'] )
			: ( 'runware' === $provider || 'civitai' === $provider || 'legacy' === $ref_format );
		if ( $supports_neg && ! empty( $model['negative_prompt'] ) ) {
			$task['negativePrompt'] = (string) $model['negative_prompt'];
		}

		return $task;
	}

	/**
	 * Resolve explicit per-product pixel dimensions (`ai_dimension` preset or custom `W x H`)
	 * cleanly snapped/clamped to the model's detected Runware spec.
	 *
	 * @param array<string, mixed> $model              Model record.
	 * @param string               $dimension_override Explicit "WxH" or "custom".
	 * @param int                  $custom_w           Custom width.
	 * @param int                  $custom_h           Custom height.
	 * @param float                $fallback_ratio     Fallback box aspect ratio.
	 * @param string               $tier_upper         Optional active resolution tier (e.g. "2K").
	 * @return array{0: int, 1: int}
	 */
	public static function resolve_explicit_dimensions( array $model, $dimension_override, $custom_w, $custom_h, $fallback_ratio = 1.0, $tier_upper = '' ) {
		$spec = ( ! empty( $model['spec'] ) && is_array( $model['spec'] ) ) ? $model['spec'] : array();
		$w    = 0;
		$h    = 0;

		if ( 'custom' !== strtolower( $dimension_override ) && preg_match( '/^(\d{2,5})\s*[xX×*:\-]\s*(\d{2,5})$/', $dimension_override, $m ) ) {
			$w = (int) $m[1];
			$h = (int) $m[2];
		} elseif ( $custom_w >= 64 && $custom_h >= 64 ) {
			$w = (int) $custom_w;
			$h = (int) $custom_h;
		}

		if ( $w < 64 || $h < 64 ) {
			$air_id   = (string) ( $model['air_id'] ?? '' );
			$provider = self::detect_provider( $air_id );
			return self::resolve_dimensions( $model, $provider, $air_id, $fallback_ratio, strtolower( $tier_upper ) );
		}

		// For discrete-only models (e.g. Google Nano Banana 2.1, FLUX 3, Riverflow 2.5), snap to exact or nearest allowed discrete pair.
		if ( ! empty( $spec['dimensions_mode'] ) && 'discrete' === $spec['dimensions_mode'] && ! empty( $spec['dimension_presets'] ) && is_array( $spec['dimension_presets'] ) ) {
			$best      = null;
			$best_dist = null;
			foreach ( $spec['dimension_presets'] as $dp ) {
				if ( empty( $dp['w'] ) || empty( $dp['h'] ) ) {
					continue;
				}
				if ( (int) $dp['w'] === $w && (int) $dp['h'] === $h ) {
					return array( (int) $dp['w'], (int) $dp['h'] );
				}
				$dist = abs( (int) $dp['w'] - $w ) + abs( (int) $dp['h'] - $h );
				if ( null === $best_dist || $dist < $best_dist ) {
					$best_dist = $dist;
					$best      = array( (int) $dp['w'], (int) $dp['h'] );
				}
			}
			if ( is_array( $best ) ) {
				return $best;
			}
		}

		if ( ! empty( $spec ) ) {
			return RunwareSchemaInspector::clamp_dimensions_to_constraints( $w, $h, $spec );
		}

		// Generic multiple-of-16 clamp if model has no spec yet.
		$cw = max( 256, min( 4096, (int) ( round( $w / 16 ) * 16 ) ) );
		$ch = max( 256, min( 4096, (int) ( round( $h / 16 ) * 16 ) ) );
		return array( $cw, $ch );
	}

	/**
	 * Detect provider prefix from an AIR identifier (e.g. "google:nano-banana@2.1" -> "google").
	 *
	 * @param string $air_id AIR identifier.
	 * @return string
	 */
	private static function detect_provider( $air_id ) {
		$parts = explode( ':', strtolower( trim( (string) $air_id ) ) );
		return ! empty( $parts[0] ) ? $parts[0] : 'runware';
	}

	/**
	 * Resolve whether a model expects `inputs.referenceImages` (modern Runware schema)
	 * or top-level `referenceImages` / `seedImage` (legacy diffusion schema).
	 *
	 * @param array<string, mixed> $model    Model record.
	 * @param string               $provider Provider prefix.
	 * @param string               $air_id   AIR identifier.
	 * @return string 'inputs' | 'legacy'
	 */
	private static function resolve_ref_format( array $model, $provider, $air_id ) {
		$spec = ( ! empty( $model['spec'] ) && is_array( $model['spec'] ) ) ? $model['spec'] : array();
		if ( ! empty( $spec['input_key'] ) && 0 === strpos( (string) $spec['input_key'], 'inputs.' ) ) {
			return 'inputs';
		}
		$explicit = isset( $model['ref_format'] ) ? (string) $model['ref_format'] : 'auto';
		if ( 'inputs' === $explicit || 'legacy' === $explicit ) {
			return $explicit;
		}
		if ( in_array( $provider, array( 'google', 'bytedance', 'openai', 'bfl', 'minimax', 'ideogram', 'klingai', 'qwen', 'alibaba', 'prunaai', 'meta', 'xai', 'vidu', 'recraft', 'sourceful', 'krea', 'bria', 'pixverse', 'reve', 'rundiffusion' ), true ) ) {
			return 'inputs';
		}
		$air_lower = strtolower( (string) $air_id );
		if ( 0 === strpos( $air_lower, 'runware:40' ) || 0 === strpos( $air_lower, 'runware:106@' ) || 0 === strpos( $air_lower, 'runware:108@' ) ) {
			return 'inputs';
		}
		return 'legacy';
	}

	/**
	 * Resolve the closest valid `[width, height]` pair matching the admin-defined field's visual aspect ratio.
	 *
	 * @param array<string, mixed> $model        Model record.
	 * @param string               $provider     Provider prefix.
	 * @param string               $air_id       AIR identifier.
	 * @param float                $target_ratio Desired width/height ratio.
	 * @param string               $quality      Optional quality tier ('1k', '1.5k', '2k', '3k', '4k').
	 * @return array{0: int, 1: int}
	 */
	public static function resolve_dimensions( array $model, $provider, $air_id, $target_ratio, $quality = '' ) {
		$candidates = array();
		$norm_qual  = strtolower( trim( (string) $quality ) );
		$upper_qual = strtoupper( trim( (string) $quality ) );
		$spec       = ( ! empty( $model['spec'] ) && is_array( $model['spec'] ) ) ? $model['spec'] : array();

		// 1. Prefer detected Runware OpenAPI `dimension_presets` (filtered by active resolution tier when present).
		if ( ! empty( $spec['dimension_presets'] ) && is_array( $spec['dimension_presets'] ) ) {
			$tier_matches = array();
			$all_pairs    = array();
			foreach ( $spec['dimension_presets'] as $dp ) {
				if ( empty( $dp['w'] ) || empty( $dp['h'] ) ) {
					continue;
				}
				$pair        = array( (int) $dp['w'], (int) $dp['h'] );
				$all_pairs[] = $pair;
				if ( '' !== $upper_qual && ! empty( $dp['tier'] ) && strtoupper( (string) $dp['tier'] ) === $upper_qual ) {
					$tier_matches[] = $pair;
				}
			}
			$candidates = ! empty( $tier_matches ) ? $tier_matches : $all_pairs;
		}

		// 2. Otherwise prefer admin-configured model dimensions table when provided.
		if ( empty( $candidates ) && ! empty( $model['dimensions'] ) ) {
			$parsed = AiRegistry::parse_dimensions_list( (string) $model['dimensions'] );
			if ( ! empty( $parsed ) ) {
				$use_provider_tier = false;
				if ( in_array( $provider, array( 'google', 'bytedance' ), true ) && in_array( $norm_qual, array( '2k', '4k' ), true ) ) {
					$max_edge = 0;
					foreach ( $parsed as $pair ) {
						$max_edge = max( $max_edge, (int) $pair[0], (int) $pair[1] );
					}
					if ( ( '2k' === $norm_qual && $max_edge < 1792 ) || ( '4k' === $norm_qual && $max_edge < 3584 ) ) {
						$use_provider_tier = true;
					}
				}
				if ( ! $use_provider_tier ) {
					$candidates = $parsed;
				}
			}
		}

		// 3. Otherwise use verified provider resolution tables.
		if ( empty( $candidates ) ) {
			$candidates = self::get_provider_default_dimensions( $provider, $air_id, $norm_qual );
		}

		// 4. Pick candidate whose aspect ratio is closest to the defined print field ratio.
		if ( ! empty( $candidates ) ) {
			$best      = $candidates[0];
			$best_diff = null;
			foreach ( $candidates as $pair ) {
				if ( $pair[1] <= 0 ) {
					continue;
				}
				$cand_ratio = $pair[0] / $pair[1];
				// Log-ratio distance treats 3:4 vs 4:3 symmetrically.
				$diff = abs( log( $cand_ratio / max( 0.05, $target_ratio ) ) );
				if ( null === $best_diff || $diff < $best_diff ) {
					$best_diff = $diff;
					$best      = $pair;
				}
			}
			if ( ! empty( $spec ) && ( empty( $spec['dimensions_mode'] ) || 'continuous' === $spec['dimensions_mode'] ) ) {
				return RunwareSchemaInspector::clamp_dimensions_to_constraints( $best[0], $best[1], $spec );
			}
			return $best;
		}

		// 5. Generic Runware multiple-of-64 computation around ~1 megapixel (clamped to spec if present).
		$base_area = 1024 * 1024;
		$raw_w     = sqrt( $base_area * $target_ratio );
		$raw_h     = $raw_w / max( 0.1, $target_ratio );
		if ( ! empty( $spec ) ) {
			return RunwareSchemaInspector::clamp_dimensions_to_constraints( (int) round( $raw_w ), (int) round( $raw_h ), $spec );
		}
		$w = max( 512, min( 2048, (int) round( $raw_w / 64 ) * 64 ) );
		$h = max( 512, min( 2048, (int) round( $raw_h / 64 ) * 64 ) );
		return array( $w, $h );
	}

	/**
	 * Built-in supported dimension presets per provider family.
	 *
	 * @param string $provider Provider prefix.
	 * @param string $air_id   AIR identifier.
	 * @param string $quality  Quality/resolution tier.
	 * @return array<int, array{0: int, 1: int}>
	 */
	private static function get_provider_default_dimensions( $provider, $air_id, $quality = '' ) {
		if ( 'openai' === $provider ) {
			if ( 'openai:2@3' === $air_id ) {
				return array( array( 1024, 1024 ), array( 1792, 1024 ), array( 1024, 1792 ) );
			}
			return array( array( 1024, 1024 ), array( 1536, 1024 ), array( 1024, 1536 ) );
		}

		if ( 'google' === $provider ) {
			if ( '4k' === $quality ) {
				return array(
					array( 4096, 4096 ),
					array( 3712, 4608 ),
					array( 4608, 3712 ),
					array( 3584, 4800 ),
					array( 4800, 3584 ),
					array( 3392, 5096 ),
					array( 5096, 3392 ),
					array( 3072, 5504 ),
					array( 5504, 3072 ),
				);
			}
			if ( '2k' === $quality ) {
				return array(
					array( 2048, 2048 ),
					array( 1856, 2304 ),
					array( 2304, 1856 ),
					array( 1792, 2400 ),
					array( 2400, 1792 ),
					array( 1696, 2528 ),
					array( 2528, 1696 ),
					array( 1536, 2752 ),
					array( 2752, 1536 ),
				);
			}
			return array(
				array( 1024, 1024 ),
				array( 928, 1152 ),
				array( 1152, 928 ),
				array( 896, 1200 ),
				array( 1200, 896 ),
				array( 848, 1264 ),
				array( 1264, 848 ),
				array( 768, 1376 ),
				array( 1376, 768 ),
			);
		}

		if ( 'bytedance' === $provider ) {
			if ( '4k' === $quality ) {
				return array(
					array( 4096, 4096 ),
					array( 3456, 4608 ),
					array( 4608, 3456 ),
					array( 3328, 4992 ),
					array( 4992, 3328 ),
					array( 2880, 5120 ),
					array( 5120, 2880 ),
				);
			}
			return array(
				array( 2048, 2048 ),
				array( 1728, 2304 ),
				array( 2304, 1728 ),
				array( 1664, 2496 ),
				array( 2496, 1664 ),
				array( 1440, 2560 ),
				array( 2560, 1440 ),
			);
		}

		return array(
			array( 1024, 1024 ),
			array( 896, 1152 ),
			array( 1152, 896 ),
			array( 832, 1216 ),
			array( 1216, 832 ),
			array( 768, 1344 ),
			array( 1344, 768 ),
		);
	}

	/**
	 * Send a batch of tasks to the Runware HTTP API.
	 *
	 * @param array<int, array<string, mixed>> $tasks             Task array.
	 * @param string                           $api_key           Bearer API key.
	 * @param int                              $timeout           Timeout in seconds.
	 * @param string                           $primary_task_uuid Optional primary task UUID (prevents non-fatal batched imageUpload errors from failing a succeeded inference).
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function post_tasks( array $tasks, $api_key, $timeout = 90, $primary_task_uuid = '' ) {
		$body = wp_json_encode( $tasks );
		if ( false === $body ) {
			return new \WP_Error( 'json_encode_error', __( 'Impossible de sérialiser la requête IA.', 'mr-tee-editor' ) );
		}

		$response = wp_remote_post(
			self::API_URL,
			array(
				'body'        => $body,
				'headers'     => array(
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $api_key,
				),
				'timeout'     => max( 10, (int) $timeout ),
				'data_format' => 'body',
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'runware_http_error',
				sprintf( __( 'Erreur de connexion Runware : %s', 'mr-tee-editor' ), $response->get_error_message() )
			);
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = (string) wp_remote_retrieve_body( $response );
		$decoded  = json_decode( $raw_body, true );

		if ( ! is_array( $decoded ) ) {
			return new \WP_Error(
				'runware_invalid_json',
				sprintf( __( 'Réponse invalide de Runware (HTTP %d).', 'mr-tee-editor' ), $code )
			);
		}

		if ( ! empty( $decoded['errors'] ) && is_array( $decoded['errors'] ) ) {
			// If our primary task already succeeded inside `data`, tolerate secondary cache-warming `imageUpload` errors.
			$primary_succeeded = false;
			if ( '' !== $primary_task_uuid && ! empty( $decoded['data'] ) && is_array( $decoded['data'] ) ) {
				foreach ( $decoded['data'] as $ditem ) {
					if ( is_array( $ditem ) && ! empty( $ditem['taskUUID'] ) && (string) $ditem['taskUUID'] === $primary_task_uuid ) {
						$primary_succeeded = true;
						break;
					}
				}
			}

			if ( ! $primary_succeeded ) {
				$picked = $decoded['errors'][0];
				if ( '' !== $primary_task_uuid ) {
					foreach ( $decoded['errors'] as $err_item ) {
						if ( is_array( $err_item ) && ! empty( $err_item['taskUUID'] ) && (string) $err_item['taskUUID'] === $primary_task_uuid ) {
							$picked = $err_item;
							break;
						}
					}
				}
				$msg = is_array( $picked ) && ! empty( $picked['message'] )
					? (string) $picked['message']
					: __( 'Erreur retournée par Runware.', 'mr-tee-editor' );
				return new \WP_Error( 'runware_api_error', $msg );
			}
		}

		if ( isset( $decoded['error'] ) ) {
			$msg = is_array( $decoded['error'] ) && ! empty( $decoded['error']['message'] )
				? (string) $decoded['error']['message']
				: ( is_string( $decoded['error'] ) ? $decoded['error'] : __( 'Erreur retournée par Runware.', 'mr-tee-editor' ) );
			return new \WP_Error( 'runware_api_error', $msg );
		}

		if ( $code >= 400 ) {
			return new \WP_Error(
				'runware_http_status',
				sprintf( __( 'Erreur API Runware (HTTP %d).', 'mr-tee-editor' ), $code )
			);
		}

		return $decoded;
	}

	/**
	 * Extract image URL / base64 or async processing status from a Runware response body.
	 * Skips batched `imageUpload` cache-warming entries and sniffs actual JPEG/WebP/PNG MIME on `imageBase64Data`.
	 *
	 * @param array<string, mixed> $decoded   Decoded JSON body.
	 * @param string               $task_uuid Task UUID.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function extract_image_result( array $decoded, $task_uuid ) {
		$items = isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : array();

		$parse_item = static function ( array $item ) use ( $task_uuid ) {
			$cost = ( isset( $item['cost'] ) && is_numeric( $item['cost'] ) ) ? (float) $item['cost'] : null;
			if ( isset( $item['status'] ) && 'processing' === strtolower( (string) $item['status'] ) ) {
				return array(
					'status'    => 'processing',
					'task_uuid' => ! empty( $item['taskUUID'] ) ? (string) $item['taskUUID'] : $task_uuid,
				);
			}
			if ( ! empty( $item['imageURL'] ) ) {
				return array(
					'status'    => 'completed',
					'image_url' => (string) $item['imageURL'],
					'task_uuid' => ! empty( $item['taskUUID'] ) ? (string) $item['taskUUID'] : $task_uuid,
					'cost'      => $cost,
				);
			}
			if ( ! empty( $item['imageDataURI'] ) ) {
				return array(
					'status'    => 'completed',
					'image_url' => trim( (string) $item['imageDataURI'] ),
					'task_uuid' => ! empty( $item['taskUUID'] ) ? (string) $item['taskUUID'] : $task_uuid,
					'cost'      => $cost,
				);
			}
			if ( ! empty( $item['imageBase64Data'] ) ) {
				$b64 = trim( (string) $item['imageBase64Data'] );
				if ( 0 === stripos( $b64, 'data:image/' ) ) {
					$data_uri = $b64;
				} else {
					$mime = 'image/png';
					if ( 0 === strpos( $b64, '/9j/' ) ) {
						$mime = 'image/jpeg';
					} elseif ( 0 === strpos( $b64, 'UklGR' ) ) {
						$mime = 'image/webp';
					} elseif ( 0 === strpos( $b64, 'PHN2Z' ) || 0 === strpos( $b64, 'PD94b' ) ) {
						$mime = 'image/svg+xml';
					}
					$data_uri = 'data:' . $mime . ';base64,' . $b64;
				}
				return array(
					'status'    => 'completed',
					'image_url' => $data_uri,
					'task_uuid' => ! empty( $item['taskUUID'] ) ? (string) $item['taskUUID'] : $task_uuid,
					'cost'      => $cost,
				);
			}
			return null;
		};

		// First pass: prefer exact taskUUID match (ignores batched `imageUpload` entries).
		if ( '' !== (string) $task_uuid ) {
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				if ( isset( $item['taskType'] ) && 'imageupload' === strtolower( (string) $item['taskType'] ) ) {
					continue;
				}
				if ( ! empty( $item['taskUUID'] ) && (string) $item['taskUUID'] === (string) $task_uuid ) {
					$parsed = $parse_item( $item );
					if ( null !== $parsed ) {
						return $parsed;
					}
				}
			}
		}

		// Second pass: fallback to any non-imageUpload item.
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( isset( $item['taskType'] ) && 'imageupload' === strtolower( (string) $item['taskType'] ) ) {
				continue;
			}
			$parsed = $parse_item( $item );
			if ( null !== $parsed ) {
				return $parsed;
			}
		}

		return array(
			'status'    => 'processing',
			'task_uuid' => $task_uuid,
		);
	}
}
