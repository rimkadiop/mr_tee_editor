<?php
/**
 * Mr. Tee Editor - Runware OpenAPI Model Specification Inspector
 *
 * Automatically detects and normalizes model capabilities directly from Runware's
 * machine-readable OpenAPI 3.1 catalog (`index.json` + `<model>/schema.json`) with
 * zero-cost `modelSearch` fallback for community/Civitai or private uploaded models.
 *
 * Extracts:
 * - Supported qualities / resolutions / steps
 * - Discrete dimension whitelists (`allOf` -> `oneOf`) OR continuous dimension bounds (`x-constraints`)
 * - Native transparent background capability & exact API mechanism
 * - Supported output image formats (`JPG`, `PNG`, `WEBP`, `SVG`, `TIFF`, `GIF`)
 * - Reference image input schema (`inputs.referenceImages`, `inputs.seedImage`, `inputs.image`) & max refs
 * - Live USD pricing summary & deprecation status
 *
 * @package MrTeeEditor\AI
 */

namespace MrTeeEditor\AI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RunwareSchemaInspector {

	const INDEX_URL               = 'https://runware.ai/docs/models/index.json';
	const SCHEMA_URL_TEMPLATE     = 'https://runware.ai/docs/models/%s/schema.json';
	const INDEX_TRANSIENT_KEY     = 'mr_tee_rw_model_index_v1';
	const SCHEMA_TRANSIENT_PREFIX = 'mr_tee_rw_schema_v1_';
	const CACHE_TTL               = 43200; // 12 hours.

	/**
	 * Known AIR -> Runware docs slug aliases for live legacy models not listed in index.json.
	 *
	 * @var array<string, string>
	 */
	private static $legacy_slug_aliases = array(
		'openai:4@1' => 'openai-gpt-image-1-5',
	);

	/**
	 * Fetch and cache the compact Runware model catalog index (`index.json`).
	 *
	 * @param bool $force_refresh Bypass transient cache.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public static function get_catalog_index( $force_refresh = false ) {
		if ( ! $force_refresh && function_exists( 'get_transient' ) ) {
			$cached = get_transient( self::INDEX_TRANSIENT_KEY );
			if ( is_array( $cached ) && ! empty( $cached ) ) {
				return $cached;
			}
		}

		$resp = wp_remote_get(
			self::INDEX_URL,
			array(
				'timeout'     => 20,
				'redirection' => 3,
				'headers'     => array(
					'Accept' => 'application/json',
				),
			)
		);

		if ( is_wp_error( $resp ) ) {
			return new \WP_Error(
				'runware_index_http_error',
				sprintf( __( 'Impossible de joindre le catalogue Runware : %s', 'mr-tee-editor' ), $resp->get_error_message() )
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( $code < 200 || $code >= 300 ) {
			return new \WP_Error(
				'runware_index_status',
				sprintf( __( 'Catalogue Runware indisponible (HTTP %d).', 'mr-tee-editor' ), $code )
			);
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		$models  = ( is_array( $decoded ) && isset( $decoded['models'] ) && is_array( $decoded['models'] ) )
			? $decoded['models']
			: ( is_array( $decoded ) ? $decoded : array() );

		$compact = array();
		foreach ( $models as $m ) {
			if ( ! is_array( $m ) || empty( $m['air'] ) ) {
				continue;
			}
			$compact[] = array(
				'id'           => isset( $m['id'] ) ? (string) $m['id'] : '',
				'air'          => (string) $m['air'],
				'name'         => isset( $m['name'] ) ? (string) $m['name'] : (string) $m['air'],
				'status'       => isset( $m['status'] ) ? (string) $m['status'] : 'live',
				'capabilities' => ( isset( $m['capabilities'] ) && is_array( $m['capabilities'] ) ) ? array_values( $m['capabilities'] ) : array(),
				'schema'       => isset( $m['schema'] ) ? (string) $m['schema'] : '',
			);
		}

		if ( ! empty( $compact ) && function_exists( 'set_transient' ) ) {
			set_transient( self::INDEX_TRANSIENT_KEY, $compact, self::CACHE_TTL );
		}

		return $compact;
	}

	/**
	 * Inspect a Runware AIR ID and return auto-detected model metadata + structured `spec`.
	 *
	 * @param string $air_id        Runware AIR identifier (e.g. `bytedance:seedream@5.5`).
	 * @param bool   $force_refresh Bypass cached schema transient.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function inspect_air_id( $air_id, $force_refresh = false ) {
		$clean_air = trim( (string) $air_id );
		$clean_air = (string) preg_replace( '/[^a-zA-Z0-9:_@.\-\/]/', '', $clean_air );
		if ( '' === $clean_air || false === strpos( $clean_air, ':' ) ) {
			return new \WP_Error(
				'invalid_air_id',
				__( 'Identifiant Runware AIR invalide (format attendu : fournisseur:modele@version, ex : bytedance:seedream@5.5).', 'mr-tee-editor' )
			);
		}

		$air_lower   = strtolower( $clean_air );
		$cache_key   = self::SCHEMA_TRANSIENT_PREFIX . substr( md5( $air_lower ), 0, 20 );
		if ( ! $force_refresh && function_exists( 'get_transient' ) ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && ! empty( $cached['spec'] ) ) {
				return $cached;
			}
		}

		// 1. Lookup in official Runware OpenAPI catalog index.
		$find_in_index = static function ( $idx_list, $target_lower ) {
			if ( ! is_array( $idx_list ) ) {
				return null;
			}
			foreach ( $idx_list as $entry ) {
				if ( isset( $entry['air'] ) && strtolower( (string) $entry['air'] ) === $target_lower ) {
					return $entry;
				}
			}
			return null;
		};

		$index       = self::get_catalog_index( $force_refresh );
		$index_entry = $find_in_index( $index, $air_lower );

		// If not found in the 12h cached catalog (e.g. brand-new model released minutes ago), refresh index.json live once (60s throttle).
		if ( null === $index_entry && ! $force_refresh && ! isset( self::$legacy_slug_aliases[ $air_lower ] ) ) {
			$refresh_lock_key = 'mr_tee_rw_idx_refresh_lock';
			$can_refresh      = ! function_exists( 'get_transient' ) || false === get_transient( $refresh_lock_key );
			if ( $can_refresh ) {
				if ( function_exists( 'set_transient' ) ) {
					set_transient( $refresh_lock_key, 1, 60 );
				}
				$fresh_index = self::get_catalog_index( true );
				$index_entry = $find_in_index( $fresh_index, $air_lower );
			}
		}

		$schema_url = '';
		if ( is_array( $index_entry ) && ! empty( $index_entry['schema'] ) ) {
			$schema_url = (string) $index_entry['schema'];
		} elseif ( is_array( $index_entry ) && ! empty( $index_entry['id'] ) ) {
			$schema_url = sprintf( self::SCHEMA_URL_TEMPLATE, rawurlencode( (string) $index_entry['id'] ) );
		} elseif ( isset( self::$legacy_slug_aliases[ $air_lower ] ) ) {
			$schema_url = sprintf( self::SCHEMA_URL_TEMPLATE, self::$legacy_slug_aliases[ $air_lower ] );
		}

		if ( '' !== $schema_url ) {
			$doc = self::fetch_json_url( $schema_url );
			if ( ! is_wp_error( $doc ) && is_array( $doc ) ) {
				$parsed = self::parse_openapi_schema( $doc, $clean_air, $index_entry );
				if ( function_exists( 'set_transient' ) ) {
					set_transient( $cache_key, $parsed, self::CACHE_TTL );
				}
				return $parsed;
			}
		}

		// 2. Fallback: zero-cost Runware `modelSearch` API (finds community Civitai / private uploaded models).
		$search_hit = RunwareClient::search_model_by_air( $clean_air );
		if ( ! is_wp_error( $search_hit ) && is_array( $search_hit ) && ! empty( $search_hit['air'] ) ) {
			$parsed = self::build_from_model_search_hit( $search_hit );
			if ( function_exists( 'set_transient' ) ) {
				set_transient( $cache_key, $parsed, self::CACHE_TTL );
			}
			return $parsed;
		}

		return new \WP_Error(
			'model_not_found',
			sprintf(
				__( 'Modèle « %s » introuvable dans le catalogue Runware. Vérifiez l\'AIR ID ou renseignez les caractéristiques manuellement.', 'mr-tee-editor' ),
				$clean_air
			)
		);
	}

	/**
	 * Fetch and decode a remote JSON document safely.
	 *
	 * @param string $url Target HTTPS URL.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function fetch_json_url( $url ) {
		$resp = wp_remote_get(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 3,
				'headers'     => array(
					'Accept' => 'application/json',
				),
			)
		);
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( $code < 200 || $code >= 300 ) {
			return new \WP_Error( 'schema_http_error', 'HTTP ' . $code );
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $decoded ) ) {
			return new \WP_Error( 'schema_invalid_json', __( 'Schéma OpenAPI Runware invalide.', 'mr-tee-editor' ) );
		}
		return $decoded;
	}

	/**
	 * Resolve local JSON Pointer `$ref` nodes recursively with a cycle guard.
	 *
	 * @param array<string, mixed> $doc   Root OpenAPI document.
	 * @param mixed                $node  Current schema node.
	 * @param int                  $depth Recursion depth guard.
	 * @return mixed
	 */
	public static function resolve_refs( array $doc, $node, $depth = 0 ) {
		if ( $depth > 7 || ! is_array( $node ) ) {
			return $node;
		}
		if ( isset( $node['$ref'] ) && is_string( $node['$ref'] ) && 0 === strpos( $node['$ref'], '#/' ) ) {
			$parts = explode( '/', substr( $node['$ref'], 2 ) );
			$cur   = $doc;
			foreach ( $parts as $pt ) {
				$pt = str_replace( array( '~1', '~0' ), array( '/', '~' ), $pt );
				if ( is_array( $cur ) && array_key_exists( $pt, $cur ) ) {
					$cur = $cur[ $pt ];
				} else {
					$cur = null;
					break;
				}
			}
			if ( is_array( $cur ) ) {
				$merged = $cur;
				foreach ( $node as $k => $v ) {
					if ( '$ref' !== $k ) {
						$merged[ $k ] = $v;
					}
				}
				return self::resolve_refs( $doc, $merged, $depth + 1 );
			}
		}

		$out = array();
		foreach ( $node as $k => $v ) {
			$out[ $k ] = is_array( $v ) ? self::resolve_refs( $doc, $v, $depth + 1 ) : $v;
		}
		return $out;
	}

	/**
	 * Extract enum or `oneOf[*].const` string values from a resolved JSON Schema node.
	 *
	 * @param array<string, mixed>|null $prop Resolved property node.
	 * @return string[]
	 */
	private static function extract_string_options( $prop ) {
		if ( ! is_array( $prop ) ) {
			return array();
		}
		$vals = array();
		if ( ! empty( $prop['enum'] ) && is_array( $prop['enum'] ) ) {
			foreach ( $prop['enum'] as $v ) {
				if ( is_scalar( $v ) && '' !== trim( (string) $v ) ) {
					$vals[] = (string) $v;
				}
			}
		} elseif ( ! empty( $prop['oneOf'] ) && is_array( $prop['oneOf'] ) ) {
			foreach ( $prop['oneOf'] as $item ) {
				if ( is_array( $item ) && isset( $item['const'] ) && is_scalar( $item['const'] ) ) {
					$vals[] = (string) $item['const'];
				}
			}
		} elseif ( isset( $prop['const'] ) && is_scalar( $prop['const'] ) ) {
			$vals[] = (string) $prop['const'];
		}
		return array_values( array_unique( $vals ) );
	}

	/**
	 * Parse an official Runware OpenAPI 3.1 `schema.json` document into a normalized model record + `spec`.
	 *
	 * @param array<string, mixed>      $doc         Decoded OpenAPI JSON document.
	 * @param string                    $air_id      Requested AIR ID.
	 * @param array<string, mixed>|null $index_entry Optional index.json entry.
	 * @return array<string, mixed>
	 */
	public static function parse_openapi_schema( array $doc, $air_id, $index_entry = null ) {
		$info         = isset( $doc['info'] ) && is_array( $doc['info'] ) ? $doc['info'] : array();
		$resolved_air = ! empty( $info['x-air-id'] ) ? (string) $info['x-air-id'] : ( ! empty( $index_entry['air'] ) ? (string) $index_entry['air'] : $air_id );
		$name         = ! empty( $index_entry['name'] ) ? (string) $index_entry['name'] : ( ! empty( $info['title'] ) ? (string) $info['title'] : $resolved_air );
		$status       = ! empty( $index_entry['status'] ) ? (string) $index_entry['status'] : 'live';
		$capabilities = array();
		if ( ! empty( $info['x-capabilities'] ) && is_array( $info['x-capabilities'] ) ) {
			$capabilities = array_values( array_map( 'strval', $info['x-capabilities'] ) );
		} elseif ( ! empty( $index_entry['capabilities'] ) && is_array( $index_entry['capabilities'] ) ) {
			$capabilities = array_values( array_map( 'strval', $index_entry['capabilities'] ) );
		}

		// Locate RequestBody task item schema.
		$req_raw = $doc['components']['schemas']['RequestBody']['items'] ?? ( $doc['components']['schemas']['RequestBody'] ?? array() );
		if ( empty( $req_raw ) && ! empty( $doc['paths'] ) && is_array( $doc['paths'] ) ) {
			foreach ( $doc['paths'] as $methods ) {
				if ( ! is_array( $methods ) ) {
					continue;
				}
				foreach ( $methods as $op ) {
					$sc = $op['requestBody']['content']['application/json']['schema'] ?? null;
					if ( is_array( $sc ) ) {
						$sc_res  = self::resolve_refs( $doc, $sc );
						$req_raw = ( ( $sc_res['type'] ?? '' ) === 'array' && ! empty( $sc_res['items'] ) ) ? $sc_res['items'] : $sc_res;
						break 2;
					}
				}
			}
		}

		$req   = is_array( $req_raw ) ? self::resolve_refs( $doc, $req_raw ) : array();
		$props = ( isset( $req['properties'] ) && is_array( $req['properties'] ) ) ? $req['properties'] : array();
		$allof = ( isset( $req['allOf'] ) && is_array( $req['allOf'] ) ) ? $req['allOf'] : array();
		$xcon  = ( isset( $req['x-constraints'] ) && is_array( $req['x-constraints'] ) ) ? $req['x-constraints'] : array();

		// Task type.
		$task_type_opts = self::extract_string_options( $props['taskType'] ?? null );
		$task_type      = ! empty( $task_type_opts[0] ) ? $task_type_opts[0] : ( ! empty( $props['taskType']['default'] ) ? (string) $props['taskType']['default'] : 'imageInference' );

		// Output formats & outputQuality.
		$output_formats = self::extract_string_options( $props['outputFormat'] ?? null );
		if ( empty( $output_formats ) ) {
			$output_formats = ( 'vectorize' === $task_type ) ? array( 'SVG' ) : array( 'JPG', 'PNG', 'WEBP' );
		}
		$output_format_default = ! empty( $props['outputFormat']['default'] ) ? strtoupper( (string) $props['outputFormat']['default'] ) : $output_formats[0];
		$has_output_quality    = isset( $props['outputQuality'] ) && is_array( $props['outputQuality'] );

		// Inputs & reference image handling.
		$inputs_props = isset( $props['inputs']['properties'] ) && is_array( $props['inputs']['properties'] ) ? $props['inputs']['properties'] : array();
		$input_key    = 'none';
		$max_refs     = 0;
		$ref_format   = 'inputs';
		if ( isset( $inputs_props['referenceImages'] ) ) {
			$input_key = 'inputs.referenceImages';
			$max_refs  = isset( $inputs_props['referenceImages']['maxItems'] ) ? max( 1, (int) $inputs_props['referenceImages']['maxItems'] ) : 4;
		} elseif ( isset( $inputs_props['seedImage'] ) ) {
			$input_key = 'inputs.seedImage';
			$max_refs  = 1;
		} elseif ( isset( $inputs_props['image'] ) ) {
			$input_key = 'inputs.image';
			$max_refs  = 1;
		} elseif ( isset( $props['referenceImages'] ) ) {
			$input_key  = 'referenceImages';
			$ref_format = 'legacy';
			$max_refs   = isset( $props['referenceImages']['maxItems'] ) ? max( 1, (int) $props['referenceImages']['maxItems'] ) : 1;
		} elseif ( isset( $props['seedImage'] ) ) {
			$input_key  = 'seedImage';
			$ref_format = 'legacy';
			$max_refs   = 1;
		}

		// Settings & providerSettings.
		$settings_props = isset( $props['settings']['properties'] ) && is_array( $props['settings']['properties'] ) ? $props['settings']['properties'] : array();
		$prov_props     = isset( $props['providerSettings']['properties'] ) && is_array( $props['providerSettings']['properties'] ) ? $props['providerSettings']['properties'] : array();

		// Steps, acceleration, negativePrompt.
		$steps_supported           = isset( $props['steps'] ) && is_array( $props['steps'] );
		$steps_min                 = $steps_supported && isset( $props['steps']['minimum'] ) ? max( 1, (int) $props['steps']['minimum'] ) : 1;
		$steps_max                 = $steps_supported && isset( $props['steps']['maximum'] ) ? max( $steps_min, (int) $props['steps']['maximum'] ) : 50;
		$steps_default             = $steps_supported && isset( $props['steps']['default'] ) ? (int) $props['steps']['default'] : 0;
		$acceleration_supported    = isset( $props['acceleration'] ) && is_array( $props['acceleration'] );
		$negative_prompt_supported = isset( $props['negativePrompt'] ) && is_array( $props['negativePrompt'] );

		// Resolution enum (uppercase strings like 1K, 1.5K, 2K, 3K, 4K).
		$resolution_enum = self::extract_string_options( $props['resolution'] ?? null );
		$res_default     = ! empty( $props['resolution']['default'] ) ? (string) $props['resolution']['default'] : '';

		// Inspect `allOf` rules for discrete dimensions, resolution ref dependencies, and transparency constraints.
		$discrete_presets        = array();
		$resolution_requires_ref = false;
		$ref_only_resolutions    = array();
		$trans_requires_one_ref  = false;
		$trans_formats           = array();

		foreach ( $allof as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$rule_json = wp_json_encode( $rule );
			if ( ! is_string( $rule_json ) ) {
				$rule_json = '';
			}

			// 1. Discrete (width, height) whitelist: `if: anyOf width/height -> then: oneOf [...]`.
			if ( isset( $rule['then']['oneOf'] ) && is_array( $rule['then']['oneOf'] ) ) {
				foreach ( $rule['then']['oneOf'] as $opt ) {
					if ( ! is_array( $opt ) || empty( $opt['properties'] ) ) {
						continue;
					}
					$ow = isset( $opt['properties']['width']['const'] ) ? (int) $opt['properties']['width']['const'] : 0;
					$oh = isset( $opt['properties']['height']['const'] ) ? (int) $opt['properties']['height']['const'] : 0;
					if ( $ow >= 64 && $oh >= 64 ) {
						$title = isset( $opt['title'] ) ? trim( (string) $opt['title'] ) : '';
						$tier  = '';
						$ratio = '';
						if ( preg_match( '/^([0-9.]+K)\s*(?:\(([^)]+)\))?/i', $title, $tm ) ) {
							$tier  = strtoupper( $tm[1] );
							$ratio = isset( $tm[2] ) ? trim( $tm[2] ) : '';
						} elseif ( '' !== $title ) {
							$ratio = $title;
						}
						if ( '' === $ratio ) {
							$ratio = self::format_ratio_label( $ow, $oh );
						}
						$discrete_presets[] = array(
							'w'     => $ow,
							'h'     => $oh,
							'tier'  => $tier,
							'ratio' => $ratio,
							'label' => self::build_dimension_pill_label( $ow, $oh, $ratio, $tier ),
						);
					}
				}
			}

			// 2. Does `resolution` (or a specific resolution like `3K`) require `inputs.referenceImages`?
			if ( isset( $rule['if']['required'] ) && is_array( $rule['if']['required'] ) && in_array( 'resolution', $rule['if']['required'], true ) ) {
				$then_in_req = $rule['then']['properties']['inputs']['required'] ?? array();
				if ( is_array( $then_in_req ) && in_array( 'referenceImages', $then_in_req, true ) ) {
					$spec_const = $rule['if']['properties']['resolution']['const'] ?? '';
					if ( is_string( $spec_const ) && '' !== $spec_const ) {
						$ref_only_resolutions[] = $spec_const;
					} else {
						$resolution_requires_ref = true;
					}
				}
			}

			// 3. Default resolution inside `allOf` `then` branch (e.g. Seedream 5.5 sets default "2K" when not layerDecomposition).
			if ( '' === $res_default && ! empty( $rule['then']['properties']['resolution']['default'] ) ) {
				$res_default = (string) $rule['then']['properties']['resolution']['default'];
			}

			// 4. Transparency `allOf` constraint (formats & Seedream 5.0 `maxItems: 1` ref requirement).
			if ( false !== strpos( $rule_json, '"transparent"' ) && isset( $rule['then']['properties'] ) && is_array( $rule['then']['properties'] ) ) {
				$then_of = $rule['then']['properties']['outputFormat']['enum'] ?? array();
				if ( is_array( $then_of ) && ! empty( $then_of ) ) {
					$trans_formats = array_values( array_map( 'strtoupper', array_map( 'strval', $then_of ) ) );
				}
				$then_ref_max = $rule['then']['properties']['inputs']['properties']['referenceImages']['maxItems'] ?? null;
				$then_in_req  = $rule['then']['properties']['inputs']['required'] ?? array();
				if ( 1 === (int) $then_ref_max && is_array( $then_in_req ) && in_array( 'referenceImages', $then_in_req, true ) ) {
					$trans_requires_one_ref = true;
				}
			}
		}

		// Quality options detection: settings.quality -> providerSettings.<v>.quality -> resolution -> steps.
		$quality_field   = '';
		$quality_options = array();
		$quality_default = '';

		$settings_quality_vals = self::extract_string_options( $settings_props['quality'] ?? null );
		if ( ! empty( $settings_quality_vals ) ) {
			$quality_field   = 'settings.quality';
			$quality_default = ! empty( $settings_props['quality']['default'] ) ? (string) $settings_props['quality']['default'] : $settings_quality_vals[0];
			foreach ( $settings_quality_vals as $qv ) {
				$quality_options[] = array(
					'value' => $qv,
					'label' => self::format_quality_label( $qv ),
				);
			}
		} else {
			// Check providerSettings.<vendor>.quality (e.g. openai:4@1 GPT Image 1.5).
			foreach ( $prov_props as $vendor => $vnode ) {
				$vq_vals = self::extract_string_options( $vnode['properties']['quality'] ?? null );
				if ( ! empty( $vq_vals ) ) {
					$quality_field   = 'providerSettings.' . $vendor . '.quality';
					$quality_default = ! empty( $vnode['properties']['quality']['default'] ) ? (string) $vnode['properties']['quality']['default'] : $vq_vals[0];
					foreach ( $vq_vals as $qv ) {
						$quality_options[] = array(
							'value' => $qv,
							'label' => self::format_quality_label( $qv ),
						);
					}
					break;
				}
			}
		}

		if ( '' === $quality_field && ! empty( $resolution_enum ) ) {
			$quality_field   = 'resolution';
			$quality_default = ( '' !== $res_default && in_array( $res_default, $resolution_enum, true ) ) ? $res_default : $resolution_enum[0];
			foreach ( $resolution_enum as $rv ) {
				$quality_options[] = array(
					'value' => $rv,
					'label' => $rv,
				);
			}
		} elseif ( '' === $quality_field && $steps_supported ) {
			$quality_field   = 'steps';
			$step_candidates = self::build_step_presets( $steps_min, $steps_max, $steps_default, $resolved_air );
			$quality_default = ! empty( $step_candidates['default'] ) ? (string) $step_candidates['default'] : '';
			$quality_options = $step_candidates['options'];
		}

		// Native Transparent Background detection.
		$supports_transparency = false;
		$transparency_mode     = 'none';
		$transparency_values   = array();

		$bg_vals      = self::extract_string_options( $settings_props['background'] ?? null );
		$bg_mode_vals = self::extract_string_options( $settings_props['backgroundMode'] ?? null );
		$prov_bg_path = '';
		$prov_bg_vals = array();
		if ( ! in_array( 'transparent', $bg_vals, true ) && ! in_array( 'transparent', $bg_mode_vals, true ) ) {
			foreach ( $prov_props as $vendor => $vnode ) {
				$vbg = self::extract_string_options( $vnode['properties']['background'] ?? null );
				if ( in_array( 'transparent', $vbg, true ) ) {
					$prov_bg_path = 'providerSettings.' . $vendor . '.background';
					$prov_bg_vals = $vbg;
					break;
				}
			}
		}

		if ( in_array( 'transparent', $bg_vals, true ) ) {
			$supports_transparency = true;
			$transparency_mode     = $trans_requires_one_ref ? 'settings_background_ref_only' : 'settings_background';
			$transparency_values   = $bg_vals;
		} elseif ( in_array( 'transparent', $bg_mode_vals, true ) ) {
			$supports_transparency = true;
			$transparency_mode     = 'settings_background_mode';
			$transparency_values   = $bg_mode_vals;
		} elseif ( '' !== $prov_bg_path ) {
			$supports_transparency = true;
			$transparency_mode     = 'provider_background';
			$transparency_values   = $prov_bg_vals;
		} elseif ( array( 'SVG' ) === $output_formats || 'vectorize' === $task_type ) {
			$supports_transparency = true;
			$transparency_mode     = 'vector_svg';
			$trans_formats         = array( 'SVG' );
		} elseif ( 'imageInference' === $task_type && in_array( 'transparency', $capabilities, true ) && ( in_array( 'PNG', $output_formats, true ) || in_array( 'WEBP', $output_formats, true ) ) && 'openai:gpt-image@2' !== strtolower( $resolved_air ) ) {
			// Prompt-driven native RGBA (e.g. alibaba:qwen-image@2.1-pro).
			$supports_transparency = true;
			$transparency_mode     = 'prompt_rgba';
		}

		if ( $supports_transparency && empty( $trans_formats ) ) {
			$trans_formats = array_values(
				array_filter(
					$output_formats,
					static function ( $f ) {
						return in_array( strtoupper( $f ), array( 'PNG', 'WEBP', 'SVG', 'TIFF' ), true );
					}
				)
			);
			if ( empty( $trans_formats ) ) {
				$trans_formats = array( 'PNG', 'WEBP' );
			}
		}

		// Continuous bounds (`width`, `height`, `multipleOf`, `x-constraints` area & ratio).
		$width_min   = isset( $props['width']['minimum'] ) ? (int) $props['width']['minimum'] : 0;
		$width_max   = isset( $props['width']['maximum'] ) ? (int) $props['width']['maximum'] : 0;
		$height_min  = isset( $props['height']['minimum'] ) ? (int) $props['height']['minimum'] : 0;
		$height_max  = isset( $props['height']['maximum'] ) ? (int) $props['height']['maximum'] : 0;
		$multiple_of = isset( $props['width']['multipleOf'] ) ? max( 1, (int) $props['width']['multipleOf'] ) : ( isset( $props['height']['multipleOf'] ) ? max( 1, (int) $props['height']['multipleOf'] ) : 16 );
		$area_min    = 0;
		$area_max    = 0;
		$ratio_min   = 0.0;
		$ratio_max   = 0.0;

		foreach ( $xcon as $c ) {
			if ( ! is_array( $c ) || empty( $c['operation'] ) || empty( $c['parameters'] ) || ! is_array( $c['parameters'] ) ) {
				continue;
			}
			// Ignore conditional constraints like `when: settings.quality == very_low` for base bounds.
			if ( ! empty( $c['when'] ) ) {
				continue;
			}
			$params = $c['parameters'];
			$is_wh  = in_array( 'width', $params, true ) && in_array( 'height', $params, true );
			if ( ! $is_wh ) {
				continue;
			}
			if ( 'area' === $c['operation'] ) {
				if ( isset( $c['minimum'] ) ) {
					$area_min = (int) $c['minimum'];
				}
				if ( isset( $c['maximum'] ) ) {
					$area_max = (int) $c['maximum'];
				}
			} elseif ( 'ratio' === $c['operation'] ) {
				if ( isset( $c['minimum'] ) ) {
					$ratio_min = (float) $c['minimum'];
				}
				if ( isset( $c['maximum'] ) ) {
					$ratio_max = (float) $c['maximum'];
				}
			}
		}

		// Determine dimensions_mode & finalize dimension_presets.
		$dimensions_mode   = ! empty( $discrete_presets ) ? 'discrete' : 'continuous';
		$dimension_presets = array();

		if ( 'discrete' === $dimensions_mode ) {
			// Deduplicate (w, h, tier) while preserving order.
			$seen = array();
			foreach ( $discrete_presets as $dp ) {
				$dk = $dp['w'] . 'x' . $dp['h'] . '|' . $dp['tier'];
				if ( isset( $seen[ $dk ] ) ) {
					continue;
				}
				$seen[ $dk ]         = true;
				$dimension_presets[] = $dp;
				if ( 0 === $width_min || $dp['w'] < $width_min ) {
					$width_min = $dp['w'];
				}
				if ( $dp['w'] > $width_max ) {
					$width_max = $dp['w'];
				}
				if ( 0 === $height_min || $dp['h'] < $height_min ) {
					$height_min = $dp['h'];
				}
				if ( $dp['h'] > $height_max ) {
					$height_max = $dp['h'];
				}
			}
		} else {
			if ( $width_min <= 0 ) {
				$width_min = 256;
			}
			if ( $width_max <= 0 ) {
				$width_max = 2048;
			}
			if ( $height_min <= 0 ) {
				$height_min = $width_min;
			}
			if ( $height_max <= 0 ) {
				$height_max = $width_max;
			}
			$dimension_presets = self::generate_continuous_presets(
				$width_min,
				$width_max,
				$height_min,
				$height_max,
				$multiple_of,
				$area_min,
				$area_max,
				$ratio_min,
				$ratio_max,
				$resolution_enum
			);
		}

		// Pricing summary.
		$pricing_info = self::extract_pricing_summary( $info['x-pricing'] ?? null );

		// Build compact comma-separated default dimensions string (for backward-compat display / fallback).
		$dims_pairs = array();
		$pref_tier  = ( 'resolution' === $quality_field && '' !== $quality_default ) ? strtoupper( $quality_default ) : '';
		foreach ( $dimension_presets as $p ) {
			if ( '' !== $pref_tier && ! empty( $p['tier'] ) && strtoupper( (string) $p['tier'] ) !== $pref_tier ) {
				continue;
			}
			$tok = $p['w'] . 'x' . $p['h'];
			if ( ! in_array( $tok, $dims_pairs, true ) ) {
				$dims_pairs[] = $tok;
			}
			if ( count( $dims_pairs ) >= 10 ) {
				break;
			}
		}
		if ( empty( $dims_pairs ) ) {
			foreach ( $dimension_presets as $p ) {
				$tok = $p['w'] . 'x' . $p['h'];
				if ( ! in_array( $tok, $dims_pairs, true ) ) {
					$dims_pairs[] = $tok;
				}
				if ( count( $dims_pairs ) >= 10 ) {
					break;
				}
			}
		}

		$spec = array(
			'source'                    => 'runware_schema',
			'detected_at'               => time(),
			'status'                    => $status,
			'task_type'                 => $task_type,
			'capabilities'              => $capabilities,
			'output_formats'            => $output_formats,
			'output_format_default'     => $output_format_default,
			'has_output_quality'        => $has_output_quality,
			'quality_field'             => $quality_field,
			'quality_options'           => $quality_options,
			'quality_default'           => $quality_default,
			'resolution_enum'           => $resolution_enum,
			'resolution_requires_refs'  => $resolution_requires_ref,
			'ref_only_resolutions'      => array_values( array_unique( $ref_only_resolutions ) ),
			'steps_supported'           => $steps_supported,
			'steps_min'                 => $steps_min,
			'steps_max'                 => $steps_max,
			'steps_default'             => $steps_default,
			'acceleration_supported'    => $acceleration_supported,
			'negative_prompt_supported' => $negative_prompt_supported,
			'dimensions_mode'           => $dimensions_mode,
			'dimension_presets'         => $dimension_presets,
			'width_min'                 => $width_min,
			'width_max'                 => $width_max,
			'height_min'                => $height_min,
			'height_max'                => $height_max,
			'multiple_of'               => $multiple_of,
			'area_min'                  => $area_min,
			'area_max'                  => $area_max,
			'ratio_min'                 => $ratio_min,
			'ratio_max'                 => $ratio_max,
			'supports_transparency'     => $supports_transparency,
			'transparency_mode'         => $transparency_mode,
			'transparency_path'         => $prov_bg_path,
			'transparency_values'       => $transparency_values,
			'transparency_formats'      => $trans_formats,
			'input_key'                 => $input_key,
			'max_refs'                  => $max_refs,
			'min_price_usd'             => $pricing_info['min_price_usd'],
			'pricing_label'             => $pricing_info['label'],
			'pricing_tiers'             => $pricing_info['tiers'],
		);

		return array(
			'found'           => true,
			'source'          => 'runware_schema',
			'air_id'          => $resolved_air,
			'name'            => $name,
			'status'          => $status,
			'quality'         => $quality_default,
			'ref_format'      => $ref_format,
			'dimensions'      => implode( ', ', $dims_pairs ),
			'negative_prompt' => '',
			'spec'            => $spec,
		);
	}

	/**
	 * Build a normalized model inspection payload from a `modelSearch` API hit (Civitai / private models).
	 *
	 * @param array<string, mixed> $hit Single modelSearch result object.
	 * @return array<string, mixed>
	 */
	private static function build_from_model_search_hit( array $hit ) {
		$air_id   = (string) ( $hit['air'] ?? '' );
		$name     = ! empty( $hit['name'] ) ? (string) $hit['name'] : $air_id;
		$arch     = strtolower( (string) ( $hit['architecture'] ?? '' ) );
		$def_w    = ! empty( $hit['defaultWidth'] ) ? max( 512, (int) $hit['defaultWidth'] ) : 1024;
		$def_h    = ! empty( $hit['defaultHeight'] ) ? max( 512, (int) $hit['defaultHeight'] ) : 1024;
		$def_step = ! empty( $hit['defaultSteps'] ) ? max( 1, min( 60, (int) $hit['defaultSteps'] ) ) : 20;

		$is_sdxl_or_flux = ( false !== strpos( $arch, 'flux' ) || false !== strpos( $arch, 'sdxl' ) || false !== strpos( $arch, 'pony' ) );
		$w_min           = 512;
		$w_max           = $is_sdxl_or_flux ? 2048 : 1536;
		$presets         = self::generate_continuous_presets( $w_min, $w_max, $w_min, $w_max, 64, 0, 0, 0.25, 4.0, array() );
		$step_presets    = self::build_step_presets( 1, 50, $def_step, $air_id );

		$dims_list = array();
		foreach ( $presets as $p ) {
			$dims_list[] = $p['w'] . 'x' . $p['h'];
		}

		$spec = array(
			'source'                    => 'runware_model_search',
			'detected_at'               => time(),
			'status'                    => 'live',
			'task_type'                 => 'imageInference',
			'capabilities'              => is_array( $hit['capabilities'] ?? null ) ? array_values( $hit['capabilities'] ) : array( 'text-to-image', 'image-to-image' ),
			'output_formats'            => array( 'JPG', 'PNG', 'WEBP' ),
			'output_format_default'     => 'JPG',
			'has_output_quality'        => true,
			'quality_field'             => 'steps',
			'quality_options'           => $step_presets['options'],
			'quality_default'           => (string) $def_step,
			'resolution_enum'           => array(),
			'resolution_requires_refs'  => false,
			'ref_only_resolutions'      => array(),
			'steps_supported'           => true,
			'steps_min'                 => 1,
			'steps_max'                 => 50,
			'steps_default'             => $def_step,
			'acceleration_supported'    => false,
			'negative_prompt_supported' => true,
			'dimensions_mode'           => 'continuous',
			'dimension_presets'         => $presets,
			'width_min'                 => $w_min,
			'width_max'                 => $w_max,
			'height_min'                => $w_min,
			'height_max'                => $w_max,
			'multiple_of'               => 64,
			'area_min'                  => 0,
			'area_max'                  => 0,
			'ratio_min'                 => 0.25,
			'ratio_max'                 => 4.0,
			'supports_transparency'     => false,
			'transparency_mode'         => 'none',
			'transparency_values'       => array(),
			'transparency_formats'      => array(),
			'input_key'                 => 'inputs.seedImage',
			'max_refs'                  => 1,
			'min_price_usd'             => 0.0,
			'pricing_label'             => '',
			'pricing_tiers'             => array(),
		);

		return array(
			'found'           => true,
			'source'          => 'runware_model_search',
			'air_id'          => $air_id,
			'name'            => $name,
			'status'          => 'live',
			'quality'         => (string) $def_step,
			'ref_format'      => 'legacy',
			'dimensions'      => implode( ', ', array_slice( array_unique( $dims_list ), 0, 8 ) ),
			'negative_prompt' => ! empty( $hit['negativeTriggerWords'] ) ? (string) $hit['negativeTriggerWords'] : '',
			'spec'            => $spec,
		);
	}

	/**
	 * Build curated continuous dimension presets strictly respecting a model's Runware constraints
	 * (including business card / carte de visite, square, portrait, landscape, poster, and story ratios).
	 *
	 * @param int      $w_min           Minimum width.
	 * @param int      $w_max           Maximum width.
	 * @param int      $h_min           Minimum height.
	 * @param int      $h_max           Maximum height.
	 * @param int      $mult            Required pixel step multiple (e.g. 16 or 64).
	 * @param int      $area_min        Minimum total pixels (`0` = unbounded).
	 * @param int      $area_max        Maximum total pixels (`0` = unbounded).
	 * @param float    $ratio_min       Minimum W/H ratio (`0` = unbounded).
	 * @param float    $ratio_max       Maximum W/H ratio (`0` = unbounded).
	 * @param string[] $resolution_enum Optional resolution tiers (e.g. `['1K','1.5K','2K','3K']`).
	 * @return array<int, array<string, mixed>>
	 */
	public static function generate_continuous_presets( $w_min, $w_max, $h_min, $h_max, $mult, $area_min, $area_max, $ratio_min, $ratio_max, array $resolution_enum = array() ) {
		$step = max( 1, (int) $mult );

		// Curated aspect ratios ideal for print-on-demand (t-shirts, business cards, posters, mugs, stories).
		$ratio_defs = array(
			array( 'ratio' => '1:1', 'val' => 1.0, 'tag' => 'Carré' ),
			array( 'ratio' => '3:2', 'val' => 1.545, 'tag' => 'Carte de visite' ),
			array( 'ratio' => '4:3', 'val' => 1.333, 'tag' => 'Paysage' ),
			array( 'ratio' => '16:9', 'val' => 1.778, 'tag' => 'Bannière' ),
			array( 'ratio' => '4:5', 'val' => 0.8, 'tag' => 'Portrait' ),
			array( 'ratio' => '3:4', 'val' => 0.75, 'tag' => 'Affiche' ),
			array( 'ratio' => '2:3', 'val' => 0.667, 'tag' => 'Vertical' ),
			array( 'ratio' => '9:16', 'val' => 0.5625, 'tag' => 'Story' ),
		);

		// Target pixel areas per resolution tier (or single ~1 MP base when non-tiered).
		$tier_targets = array();
		if ( ! empty( $resolution_enum ) ) {
			$tier_area_map = array(
				'0.5K'  => 512 * 512,
				'0.75K' => 768 * 768,
				'1K'    => 1024 * 1024,
				'1.5K'  => 1536 * 1536,
				'2K'    => 2048 * 2048,
				'3K'    => 2688 * 2688,
				'4K'    => 3840 * 3840,
			);
			foreach ( $resolution_enum as $t ) {
				$tu = strtoupper( (string) $t );
				if ( isset( $tier_area_map[ $tu ] ) ) {
					$tier_targets[] = array(
						'tier' => $tu,
						'area' => $tier_area_map[ $tu ],
					);
				}
			}
		}
		if ( empty( $tier_targets ) ) {
			$base_area = 1024 * 1024;
			if ( $area_min > $base_area ) {
				$base_area = (int) round( $area_min * 1.15 );
			}
			if ( $area_max > 0 && $base_area > $area_max ) {
				$base_area = (int) round( $area_max * 0.92 );
			}
			$tier_targets[] = array(
				'tier' => '',
				'area' => $base_area,
			);
		}

		$presets = array();
		$seen    = array();

		foreach ( $tier_targets as $tt ) {
			$target_area = (float) $tt['area'];
			if ( $area_min > 0 && $target_area < $area_min ) {
				$target_area = (float) $area_min * 1.05;
			}
			if ( $area_max > 0 && $target_area > $area_max ) {
				$target_area = (float) $area_max * 0.96;
			}

			foreach ( $ratio_defs as $rd ) {
				$r = (float) $rd['val'];
				if ( $ratio_min > 0 && $r < $ratio_min ) {
					continue;
				}
				if ( $ratio_max > 0 && $r > $ratio_max ) {
					continue;
				}

				$raw_w = sqrt( $target_area * $r );
				$raw_h = $raw_w / $r;

				$snapped = self::clamp_dimensions_to_constraints(
					(int) round( $raw_w ),
					(int) round( $raw_h ),
					array(
						'width_min'   => $w_min,
						'width_max'   => $w_max,
						'height_min'  => $h_min,
						'height_max'  => $h_max,
						'multiple_of' => $step,
						'area_min'    => $area_min,
						'area_max'    => $area_max,
						'ratio_min'   => $ratio_min,
						'ratio_max'   => $ratio_max,
					)
				);
				$w       = $snapped[0];
				$h       = $snapped[1];

				$k = $w . 'x' . $h . '|' . $tt['tier'];
				if ( isset( $seen[ $k ] ) ) {
					continue;
				}
				$seen[ $k ] = true;

				$presets[] = array(
					'w'     => $w,
					'h'     => $h,
					'tier'  => $tt['tier'],
					'ratio' => $rd['ratio'],
					'label' => $rd['tag'] . ' ' . $rd['ratio'],
				);
			}
		}

		return $presets;
	}

	/**
	 * Clamp and snap any `(width, height)` pixel pair cleanly to a model's Runware constraints.
	 *
	 * @param int                  $w    Desired width.
	 * @param int                  $h    Desired height.
	 * @param array<string, mixed> $spec Model spec bounds.
	 * @return array{0: int, 1: int}
	 */
	public static function clamp_dimensions_to_constraints( $w, $h, array $spec ) {
		$step      = ! empty( $spec['multiple_of'] ) ? max( 1, (int) $spec['multiple_of'] ) : 16;
		$w_min     = ! empty( $spec['width_min'] ) ? max( 64, (int) $spec['width_min'] ) : 256;
		$w_max     = ! empty( $spec['width_max'] ) ? max( $w_min, (int) $spec['width_max'] ) : 4096;
		$h_min     = ! empty( $spec['height_min'] ) ? max( 64, (int) $spec['height_min'] ) : 256;
		$h_max     = ! empty( $spec['height_max'] ) ? max( $h_min, (int) $spec['height_max'] ) : 4096;
		$area_min  = ! empty( $spec['area_min'] ) ? (int) $spec['area_min'] : 0;
		$area_max  = ! empty( $spec['area_max'] ) ? (int) $spec['area_max'] : 0;
		$ratio_min = ! empty( $spec['ratio_min'] ) ? (float) $spec['ratio_min'] : 0.0;
		$ratio_max = ! empty( $spec['ratio_max'] ) ? (float) $spec['ratio_max'] : 0.0;

		$cw = max( (float) $w_min, min( (float) $w_max, (float) $w ) );
		$ch = max( (float) $h_min, min( (float) $h_max, (float) $h ) );

		// Enforce ratio bounds first.
		$cur_ratio = $cw / max( 1.0, $ch );
		if ( $ratio_min > 0 && $cur_ratio < $ratio_min ) {
			$cw = $ch * $ratio_min;
		} elseif ( $ratio_max > 0 && $cur_ratio > $ratio_max ) {
			$ch = $cw / $ratio_max;
		}

		// Enforce area bounds while preserving aspect ratio.
		$area = $cw * $ch;
		if ( $area_min > 0 && $area < $area_min ) {
			$scale = sqrt( ( $area_min * 1.01 ) / max( 1.0, $area ) );
			$cw   *= $scale;
			$ch   *= $scale;
		} elseif ( $area_max > 0 && $area > $area_max ) {
			$scale = sqrt( ( $area_max * 0.99 ) / max( 1.0, $area ) );
			$cw   *= $scale;
			$ch   *= $scale;
		}

		// Re-clamp to individual edge limits & snap to multiple_of.
		$cw = max( (float) $w_min, min( (float) $w_max, $cw ) );
		$ch = max( (float) $h_min, min( (float) $h_max, $ch ) );

		$sw = (int) ( round( $cw / $step ) * $step );
		$sh = (int) ( round( $ch / $step ) * $step );

		// Ensure snapped values do not fall outside min/max or area limits.
		if ( $sw < $w_min ) {
			$sw = (int) ( ceil( $w_min / $step ) * $step );
		}
		if ( $sw > $w_max ) {
			$sw = (int) ( floor( $w_max / $step ) * $step );
		}
		if ( $sh < $h_min ) {
			$sh = (int) ( ceil( $h_min / $step ) * $step );
		}
		if ( $sh > $h_max ) {
			$sh = (int) ( floor( $h_max / $step ) * $step );
		}

		if ( $area_max > 0 && ( $sw * $sh ) > $area_max ) {
			$scale = sqrt( $area_max / max( 1.0, (float) ( $sw * $sh ) ) );
			$sw    = max( $w_min, (int) ( floor( ( $sw * $scale ) / $step ) * $step ) );
			$sh    = max( $h_min, (int) ( floor( ( $sh * $scale ) / $step ) * $step ) );
		}
		if ( $area_min > 0 && ( $sw * $sh ) < $area_min ) {
			$scale = sqrt( $area_min / max( 1.0, (float) ( $sw * $sh ) ) );
			$sw    = min( $w_max, (int) ( ceil( ( $sw * $scale ) / $step ) * $step ) );
			$sh    = min( $h_max, (int) ( ceil( ( $sh * $scale ) / $step ) * $step ) );
		}

		return array( max( 64, $sw ), max( 64, $sh ) );
	}

	/**
	 * Build selectable step presets for diffusion models that expose `steps`.
	 *
	 * @param int    $min    Minimum steps.
	 * @param int    $max    Maximum steps.
	 * @param int    $def    Schema default steps (0 if unspecified).
	 * @param string $air_id Model AIR ID.
	 * @return array{default: int, options: array<int, array{value: string, label: string}>}
	 */
	private static function build_step_presets( $min, $max, $def, $air_id ) {
		$air_lower = strtolower( (string) $air_id );
		$is_turbo  = (
			false !== strpos( $air_lower, 'schnell' ) ||
			false !== strpos( $air_lower, 'klein' ) ||
			false !== strpos( $air_lower, 'turbo' ) ||
			false !== strpos( $air_lower, 'runware:400@' ) ||
			'runware:100@1' === $air_lower
		);

		$raw_choices = $is_turbo ? array( 4, 6, 8, 12 ) : array( 12, 20, 28, 40 );
		if ( $def > 0 && ! in_array( $def, $raw_choices, true ) ) {
			$raw_choices[] = $def;
		}
		sort( $raw_choices );

		$valid = array();
		foreach ( $raw_choices as $st ) {
			if ( $st >= $min && $st <= $max ) {
				$valid[] = $st;
			}
		}
		if ( empty( $valid ) ) {
			$valid[] = max( $min, min( $max, $def > 0 ? $def : ( $is_turbo ? 4 : 20 ) ) );
		}

		$picked_default = ( $def >= $min && $def <= $max ) ? $def : ( $is_turbo ? $valid[0] : ( in_array( 20, $valid, true ) ? 20 : $valid[0] ) );
		$options        = array();
		foreach ( $valid as $st ) {
			$options[] = array(
				'value' => (string) $st,
				'label' => sprintf( __( '%d steps', 'mr-tee-editor' ), $st ),
			);
		}

		return array(
			'default' => $picked_default,
			'options' => $options,
		);
	}

	/**
	 * Extract human-friendly USD pricing summary from OpenAPI `info['x-pricing']`.
	 *
	 * @param mixed $xp Raw `x-pricing` object.
	 * @return array{min_price_usd: float, label: string, tiers: array<int, array{label: string, display: string}>}
	 */
	private static function extract_pricing_summary( $xp ) {
		$empty = array(
			'min_price_usd' => 0.0,
			'label'         => '',
			'tiers'         => array(),
		);
		if ( ! is_array( $xp ) ) {
			return $empty;
		}

		$basis    = isset( $xp['basis'] ) ? strtolower( (string) $xp['basis'] ) : '';
		$per_img  = array();
		$tiers    = array();

		if ( 'token' !== $basis && ! empty( $xp['rates'] ) && is_array( $xp['rates'] ) ) {
			foreach ( $xp['rates'] as $rt ) {
				if ( ! is_array( $rt ) || ! isset( $rt['amount'] ) || ! is_numeric( $rt['amount'] ) ) {
					continue;
				}
				$unit = isset( $rt['unit'] ) ? strtolower( (string) $rt['unit'] ) : '';
				if ( 'output' === $unit || '' === $unit ) {
					$amt       = (float) $rt['amount'];
					$per_img[] = $amt;
					$tiers[]   = array(
						'label'   => isset( $rt['label'] ) ? (string) $rt['label'] : '',
						'display' => isset( $rt['display'] ) ? (string) $rt['display'] : ( '$' . rtrim( rtrim( number_format( $amt, 5, '.', '' ), '0' ), '.' ) ),
					);
				}
			}
		}

		if ( empty( $per_img ) && ! empty( $xp['measured'] ) && is_array( $xp['measured'] ) ) {
			foreach ( $xp['measured'] as $ms ) {
				if ( is_array( $ms ) && isset( $ms['price'] ) && is_numeric( $ms['price'] ) ) {
					$amt       = (float) $ms['price'];
					$per_img[] = $amt;
					$tiers[]   = array(
						'label'   => isset( $ms['configuration'] ) ? (string) $ms['configuration'] : '',
						'display' => '$' . rtrim( rtrim( number_format( $amt, 5, '.', '' ), '0' ), '.' ),
					);
				}
			}
		}

		if ( empty( $per_img ) && ! empty( $xp['examples'] ) && is_array( $xp['examples'] ) ) {
			foreach ( $xp['examples'] as $ex ) {
				if ( is_array( $ex ) && isset( $ex['price'] ) && is_numeric( $ex['price'] ) ) {
					$per_img[] = (float) $ex['price'];
				}
			}
		}

		if ( empty( $per_img ) ) {
			return $empty;
		}

		$min_p = min( $per_img );
		$max_p = max( $per_img );
		$fmt   = static function ( $v ) {
			if ( $v < 0.01 ) {
				return '$' . rtrim( rtrim( number_format( $v, 5, '.', '' ), '0' ), '.' );
			}
			return '$' . rtrim( rtrim( number_format( $v, 4, '.', '' ), '0' ), '.' );
		};

		$prefix = ( 'token' === $basis ) ? '~' : '';
		$label  = ( abs( $max_p - $min_p ) < 0.00001 )
			? ( $prefix . $fmt( $min_p ) . ' / img' )
			: ( $prefix . $fmt( $min_p ) . '–' . $fmt( $max_p ) . ' / img' );

		return array(
			'min_price_usd' => round( $min_p, 6 ),
			'label'         => $label,
			'tiers'         => array_slice( $tiers, 0, 6 ),
		);
	}

	/**
	 * Map raw quality enum string to a clear human label.
	 *
	 * @param string $val Raw enum value.
	 * @return string
	 */
	private static function format_quality_label( $val ) {
		$map = array(
			'auto'     => 'Auto',
			'very_low' => 'Très rapide (Very Low)',
			'low'      => 'Éco (Low)',
			'medium'   => 'Standard (Medium)',
			'high'     => 'Haute (High)',
			'xhigh'    => 'Très haute (X-High)',
			'max'      => 'Max',
			'standard' => 'Standard',
			'hd'       => 'HD',
		);
		$k   = strtolower( trim( (string) $val ) );
		return isset( $map[ $k ] ) ? $map[ $k ] : strtoupper( (string) $val );
	}

	/**
	 * Build a friendly aspect-ratio label for a pixel pair.
	 *
	 * @param int $w Width.
	 * @param int $h Height.
	 * @return string
	 */
	private static function format_ratio_label( $w, $h ) {
		if ( $h <= 0 ) {
			return '1:1';
		}
		$r     = $w / $h;
		$known = array(
			'1:1'  => 1.0,
			'3:2'  => 1.5,
			'2:3'  => 0.667,
			'4:3'  => 1.333,
			'3:4'  => 0.75,
			'4:5'  => 0.8,
			'5:4'  => 1.25,
			'16:9' => 1.778,
			'9:16' => 0.5625,
			'21:9' => 2.333,
			'2:1'  => 2.0,
			'1:2'  => 0.5,
		);
		$best  = '1:1';
		$bdiff = 99.0;
		foreach ( $known as $lbl => $val ) {
			$d = abs( $r - $val );
			if ( $d < $bdiff ) {
				$bdiff = $d;
				$best  = $lbl;
			}
		}
		return $bdiff < 0.14 ? $best : round( $r, 2 ) . ':1';
	}

	/**
	 * Build a concise pill label for a discrete dimension option (annotating business-card ratio 3:2).
	 *
	 * @param int    $w     Width.
	 * @param int    $h     Height.
	 * @param string $ratio Ratio string.
	 * @param string $tier  Optional tier label.
	 * @return string
	 */
	private static function build_dimension_pill_label( $w, $h, $ratio, $tier = '' ) {
		$clean_r = ltrim( trim( $ratio ), '~' );
		if ( '1:1' === $clean_r ) {
			return 'Carré 1:1';
		}
		if ( '3:2' === $clean_r ) {
			return 'Carte visite 3:2';
		}
		if ( '16:9' === $clean_r ) {
			return 'Paysage 16:9';
		}
		if ( '9:16' === $clean_r ) {
			return 'Story 9:16';
		}
		if ( '4:5' === $clean_r ) {
			return 'Portrait 4:5';
		}
		if ( '3:4' === $clean_r ) {
			return 'Affiche 3:4';
		}
		if ( '2:3' === $clean_r ) {
			return 'Vertical 2:3';
		}
		if ( '4:3' === $clean_r ) {
			return 'Paysage 4:3';
		}
		return '' !== $clean_r ? $clean_r : ( $w . '×' . $h );
	}
}
