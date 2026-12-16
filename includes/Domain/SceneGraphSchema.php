<?php
/**
 * Mr. Tee Editor - Declarative Scene-Graph & Reference Schema
 *
 * Implements the exact Monsieur TSHIRT PersoVisual architecture:
 * - `layers`: Hierarchical scene-graph tree (GROUP, TEXT, IMAGE, RECT) in 0..100 coordinates
 *   including the 2-row mushroom layout (`Ligne 1` [1..3] and `Ligne 2` [4..6]) and relative anchors.
 * - `references`: Typed binding registry (TEXT, COLOR_SET, GROUP_REFS, IMAGE, VISIBILITY).
 * - `perso_visual_cfg`: Dynamic count section mapping (`visibility_ref_id` + `group_ref_id`).
 * - `perso_placement`: Synchronized PersoPlacement transform and print-zone box coordinates.
 *
 * @package MrTeeEditor\Domain
 */

namespace MrTeeEditor\Domain;

use MrTeeEditor\Registry\FontRegistry;
use MrTeeEditor\Registry\ColorPaletteRegistry;
use MrTeeEditor\Registry\IconSetRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SceneGraphSchema {

	/**
	 * Per-request in-memory cache of product configurations keyed by `"{product_id}:{full|lite}"`.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static $product_config_cache = array();

	/**
	 * Clear the per-request product configuration cache for a given product ID (or all products).
	 *
	 * @param int $product_id Optional product ID to clear; 0 clears all cached entries.
	 */
	public static function clear_product_config_cache( $product_id = 0 ) {
		$pid = (int) $product_id;
		if ( $pid > 0 ) {
			unset(
				self::$product_config_cache[ $pid . ':full' ],
				self::$product_config_cache[ $pid . ':lite' ]
			);
		} else {
			self::$product_config_cache = array();
		}
	}

	/**
	 * Normalize a field type into one of the three supported types: 'text', 'image', or 'ai_image'.
	 *
	 * @param mixed $raw Raw field_type string.
	 * @return string
	 */
	public static function normalize_field_type( $raw ) {
		$t = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';
		if ( 'ai_image' === $t ) {
			return 'ai_image';
		}
		if ( 'image' === $t ) {
			return 'image';
		}
		return 'text';
	}

	/**
	 * Check whether a field type behaves as an image print zone ('image' or 'ai_image').
	 *
	 * @param mixed $raw Raw field_type string.
	 * @return bool
	 */
	public static function is_image_field_type( $raw ) {
		return in_array( self::normalize_field_type( $raw ), array( 'image', 'ai_image' ), true );
	}

	/**
	 * Strip server-only AI fields (hidden predefined prompt, hidden admin reference images,
	 * model ID, and generation flags) from a product config before exposing it to the storefront.
	 *
	 * @param array<string, mixed> $config Product config array.
	 * @return array<string, mixed>
	 */
	public static function strip_private_ai_fields( array $config ) {
		if ( empty( $config['text_lines'] ) || ! is_array( $config['text_lines'] ) ) {
			return $config;
		}
		$private_keys = array(
			'ai_prompt',
			'ai_reference_images',
			'ai_use_default_as_ref',
			'ai_model',
			'ai_size_mode',
			'ai_quality',
			'ai_dimension',
			'ai_custom_width',
			'ai_custom_height',
			'ai_transparent_bg',
			'ai_output_format',
			'ai_remove_bg',
			'ai_upscale',
		);
		foreach ( $config['text_lines'] as $i => $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			foreach ( $private_keys as $pk ) {
				unset( $config['text_lines'][ $i ][ $pk ] );
			}
		}
		return $config;
	}

	/**
	 * Convert ColorPaletteRegistry solid swatches into an associative `#hex => Label` map
	 * suitable for text line `color_swatches` pickers.
	 *
	 * @return array<string, string>
	 */
	public static function get_default_color_swatches_map() {
		$map = array();
		foreach ( ColorPaletteRegistry::get_solid_swatches() as $swatch ) {
			if ( is_array( $swatch ) && ! empty( $swatch['hex'] ) && 0 === strpos( (string) $swatch['hex'], '#' ) ) {
				$map[ (string) $swatch['hex'] ] = ! empty( $swatch['name'] ) ? (string) $swatch['name'] : (string) $swatch['hex'];
			}
		}
		return $map;
	}

	/**
	 * Normalize same-site image URLs to match the active request scheme (http vs https)
	 * to prevent cross-scheme 503 timeouts or mixed-content blocks in WP Admin and Storefront.
	 *
	 * @param string $url Raw URL.
	 * @return string
	 */
	public static function normalize_url_scheme( $url ) {
		if ( empty( $url ) || ! is_string( $url ) ) {
			return '';
		}
		$url = trim( $url );
		if ( 0 !== strpos( $url, 'http://' ) && 0 !== strpos( $url, 'https://' ) ) {
			return $url;
		}
		if ( ! function_exists( 'wp_parse_url' ) || ! function_exists( 'set_url_scheme' ) ) {
			return $url;
		}

		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$http_host = isset( $_SERVER['HTTP_HOST'] ) ? preg_replace( '/:\d+$/', '', sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) ) : '';
		$url_host  = wp_parse_url( $url, PHP_URL_HOST );

		if ( $url_host && ( $url_host === $site_host || ( $http_host && $url_host === $http_host ) ) ) {
			return set_url_scheme( $url, is_ssl() ? 'https' : 'http' );
		}

		if ( is_ssl() && 0 === strpos( $url, 'http://' ) ) {
			return set_url_scheme( $url, 'https' );
		}

		return $url;
	}

	/**
	 * Per-request cache mapping local attachment URLs to WordPress attachment IDs.
	 *
	 * @var array<string, int>
	 */
	private static $url_attachment_id_cache = array();

	/**
	 * Resolve a safe storefront preview URL (`default_image_preview`) and 150px card thumbnail
	 * (`default_image_thumb`) for an image field while keeping full-res `default_image` untouched
	 * for 300 DPI print export.
	 *
	 * WYSIWYG safeguard: an intermediate WordPress size (`medium_large` or `medium`) is selected
	 * for `preview` ONLY when its width >= 300 px AND its aspect ratio matches the original image
	 * within 2%, ensuring non-square artwork is never cropped.
	 *
	 * @param int    $attachment_id     Optional WP attachment ID (`default_image_id`).
	 * @param string $default_image_url Normalized full-res default image URL.
	 * @return array{preview: string, thumb: string}
	 */
	private static function resolve_image_field_variants( $attachment_id, $default_image_url ) {
		$url = is_string( $default_image_url ) ? trim( $default_image_url ) : '';
		if ( '' === $url ) {
			return array(
				'preview' => '',
				'thumb'   => '',
			);
		}

		$result = array(
			'preview' => $url,
			'thumb'   => $url,
		);

		// Skip inline data URIs and SVG vector files (no raster intermediate sizes needed).
		if ( 0 === stripos( $url, 'data:' ) ) {
			return $result;
		}
		$url_path = function_exists( 'wp_parse_url' ) ? (string) wp_parse_url( $url, PHP_URL_PATH ) : '';
		if ( '' !== $url_path && '.svg' === strtolower( substr( $url_path, -4 ) ) ) {
			return $result;
		}

		if ( ! function_exists( 'wp_get_attachment_image_src' ) ) {
			return $result;
		}

		$att_id   = absint( $attachment_id );
		$full_src = false;

		// Verify explicit attachment ID matches the saved URL's base filename (guards against stale IDs).
		if ( $att_id > 0 ) {
			$full_src = wp_get_attachment_image_src( $att_id, 'full' );
			if ( ! is_array( $full_src ) || empty( $full_src[0] ) ) {
				$att_id   = 0;
				$full_src = false;
			} else {
				$full_path = function_exists( 'wp_parse_url' ) ? (string) wp_parse_url( (string) $full_src[0], PHP_URL_PATH ) : '';
				$norm_base = static function ( $p ) {
					$base = strtolower( basename( (string) $p ) );
					return (string) preg_replace( '/(?:-scaled|-\d+x\d+)+(?=\.[a-z0-9]+$)/i', '', $base );
				};
				if ( '' !== $url_path && '' !== $full_path && $norm_base( $url_path ) !== $norm_base( $full_path ) ) {
					$att_id   = 0;
					$full_src = false;
				}
			}
		}

		// Safely resolve attachment ID from local WP uploads URL when default_image_id was not saved.
		if ( $att_id <= 0 && function_exists( 'attachment_url_to_postid' ) && '' !== $url_path ) {
			$up           = function_exists( 'wp_upload_dir' ) ? wp_upload_dir() : array();
			$uploads_base = ! empty( $up['baseurl'] ) ? (string) $up['baseurl'] : '';
			$uploads_path = '' !== $uploads_base && function_exists( 'wp_parse_url' )
				? rtrim( (string) wp_parse_url( $uploads_base, PHP_URL_PATH ), '/' )
				: '/wp-content/uploads';
			if ( '' !== $uploads_path && false !== strpos( $url_path, $uploads_path . '/' ) ) {
				if ( ! array_key_exists( $url, self::$url_attachment_id_cache ) ) {
					self::$url_attachment_id_cache[ $url ] = absint( attachment_url_to_postid( $url ) );
				}
				$att_id = self::$url_attachment_id_cache[ $url ];
				if ( $att_id > 0 ) {
					$full_src = wp_get_attachment_image_src( $att_id, 'full' );
					if ( ! is_array( $full_src ) || empty( $full_src[0] ) ) {
						$att_id   = 0;
						$full_src = false;
					}
				}
			}
		}

		if ( $att_id <= 0 || ! is_array( $full_src ) ) {
			return $result;
		}

		$orig_w = ! empty( $full_src[1] ) ? (int) $full_src[1] : 0;
		$orig_h = ! empty( $full_src[2] ) ? (int) $full_src[2] : 0;

		if ( $orig_w > 0 && $orig_h > 0 ) {
			$orig_ratio = $orig_w / $orig_h;
			foreach ( array( 'medium_large', 'medium' ) as $size_name ) {
				$cand = wp_get_attachment_image_src( $att_id, $size_name );
				if ( ! is_array( $cand ) || empty( $cand[0] ) || empty( $cand[1] ) || empty( $cand[2] ) ) {
					continue;
				}
				$cand_w = (int) $cand[1];
				$cand_h = (int) $cand[2];
				if ( ( empty( $cand[3] ) && $cand_w >= $orig_w ) || $cand_w < 300 || $cand_h <= 0 ) {
					continue;
				}
				$cand_ratio = $cand_w / $cand_h;
				if ( abs( $cand_ratio - $orig_ratio ) / $orig_ratio <= 0.02 ) {
					$result['preview'] = self::normalize_url_scheme( (string) $cand[0] );
					break;
				}
			}
		}

		// 150x150 WP thumbnail is always safe for the 44x44 object-fit:cover form card thumbnail.
		$thumb_src = wp_get_attachment_image_src( $att_id, 'thumbnail' );
		if ( is_array( $thumb_src ) && ! empty( $thumb_src[0] ) ) {
			$result['thumb'] = self::normalize_url_scheme( (string) $thumb_src[0] );
		}

		return $result;
	}

	/**
	 * Return the complete canonical structural defaults for the 2-row Avatar / Icon Repeater module.
	 * Ensures enabling the repeater on any preset never hits missing keys or zero font sizes.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_default_repeater_config() {
		return array(
			'enabled'       => false,
			'section_id'    => 5832,
			'label'         => __( 'Nombre d\'éléments', 'mr-tee-editor' ),
			'subtitle'      => __( '(Modifiable à tout moment)', 'mr-tee-editor' ),
			'item_label'    => __( 'Élément', 'mr-tee-editor' ),
			'min_items'     => 0,
			'max_items'     => 0,
			'default_count' => 0,
			'max_chars'     => 12,
			'items_per_row' => 3,
			'box_left'      => 28.0,
			'box_top'       => 45.0,
			'box_width'     => 44.0,
			'box_height'    => 28.0,
			'row1_y_pct'    => 50.2,
			'row1_text_y'   => 62.263,
			'row2_y_pct'    => 73.2,
			'row2_text_y'   => 85.476,
			'icon_width'    => 21.0,
			'icon_height'   => 19.0,
			'name_size'     => 3.5,
			'name_max_w'    => 17.0,
			'col_x_centers' => array( 30.0, 50.0, 70.0 ),
			'defaults'      => array(
				array( 'name' => 'Léo',   'icon' => 'mushroom_red' ),
				array( 'name' => 'Emma',  'icon' => 'mushroom_green' ),
				array( 'name' => 'Lucas', 'icon' => 'mushroom_blue' ),
				array( 'name' => 'Chloé', 'icon' => 'mushroom_yellow' ),
				array( 'name' => 'Hugo',  'icon' => 'mushroom_purple' ),
				array( 'name' => 'Lina',  'icon' => 'mushroom_pink' ),
			),
		);
	}

	/**
	 * Return canonical default 3D Preview configuration (powered by oframe/ogl).
	 *
	 * @return array<string, mixed>
	 */
	public static function get_default_preview_3d_config() {
		return array(
			'enabled'         => false,
			'shape_preset'    => 'mug_11oz',
			'model_url'       => '',
			'model_filename'  => '',
			'target_mesh'     => 'print_area',
			'side_mesh_map'   => array(),
			'uv_view_id'      => '',
			'uv_template_url' => '',
			'base_color'      => '#ffffff',
			'accent_color'    => '#ffffff',
			'material_finish' => 'ceramic_gloss',
			'uv_flip_y'       => false,
			'uv_offset_x'     => 0.0,
			'uv_offset_y'     => 0.0,
			'uv_scale_x'      => 1.0,
			'uv_scale_y'      => 1.0,
			'auto_rotate'     => true,
			'default_open_3d' => false,
			'button_label'    => __( 'Aperçu 3D', 'mr-tee-editor' ),
		);
	}

	/**
	 * Sanitize and normalize a product's `preview_3d` configuration array.
	 *
	 * @param mixed $raw_3d Raw preview_3d config array or empty value.
	 * @return array<string, mixed>
	 */
	public static function normalize_preview_3d_config( $raw_3d ) {
		$defaults = self::get_default_preview_3d_config();
		$in       = is_array( $raw_3d ) ? $raw_3d : array();

		$allowed_shapes = array( 'mug_11oz', 'tumbler', 'flat_3d', 'custom_glb' );
		$shape          = isset( $in['shape_preset'] ) ? sanitize_key( (string) $in['shape_preset'] ) : $defaults['shape_preset'];
		if ( ! in_array( $shape, $allowed_shapes, true ) ) {
			$shape = $defaults['shape_preset'];
		}

		$allowed_finishes = array( 'ceramic_gloss', 'matte_cotton', 'brushed_metal' );
		$finish           = isset( $in['material_finish'] ) ? sanitize_key( (string) $in['material_finish'] ) : $defaults['material_finish'];
		if ( ! in_array( $finish, $allowed_finishes, true ) ) {
			$finish = $defaults['material_finish'];
		}

		$sanitize_hex = static function ( $raw, $fallback ) {
			$val = is_string( $raw ) ? trim( $raw ) : '';
			if ( function_exists( 'sanitize_hex_color' ) ) {
				$clean = sanitize_hex_color( $val );
				return $clean ? $clean : $fallback;
			}
			return preg_match( '/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $val ) ? $val : $fallback;
		};

		$model_url = isset( $in['model_url'] ) ? self::normalize_url_scheme( esc_url_raw( trim( (string) $in['model_url'] ) ) ) : '';
		$uv_url    = isset( $in['uv_template_url'] ) ? self::normalize_url_scheme( esc_url_raw( trim( (string) $in['uv_template_url'] ) ) ) : '';

		$target_mesh = isset( $in['target_mesh'] ) ? trim( sanitize_text_field( (string) $in['target_mesh'] ) ) : $defaults['target_mesh'];
		if ( '' === $target_mesh ) {
			$target_mesh = 'print_area';
		}

		$side_mesh_map = array();
		$raw_side_map  = isset( $in['side_mesh_map'] ) ? $in['side_mesh_map'] : array();
		if ( is_string( $raw_side_map ) && '' !== trim( $raw_side_map ) ) {
			$decoded = json_decode( $raw_side_map, true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
				$raw_side_map = $decoded;
			}
		}
		if ( is_array( $raw_side_map ) ) {
			foreach ( $raw_side_map as $sid => $mname ) {
				$clean_sid   = sanitize_key( (string) $sid );
				$clean_mname = trim( sanitize_text_field( (string) $mname ) );
				if ( '' !== $clean_sid && '' !== $clean_mname ) {
					$side_mesh_map[ $clean_sid ] = $clean_mname;
				}
			}
		}

		$btn_label = isset( $in['button_label'] ) ? trim( sanitize_text_field( (string) $in['button_label'] ) ) : '';
		if ( '' === $btn_label ) {
			$btn_label = $defaults['button_label'];
		}

		return array(
			'enabled'         => ! empty( $in['enabled'] ),
			'shape_preset'    => $shape,
			'model_url'       => $model_url,
			'model_filename'  => isset( $in['model_filename'] ) ? sanitize_file_name( (string) $in['model_filename'] ) : '',
			'target_mesh'     => $target_mesh,
			'side_mesh_map'   => $side_mesh_map,
			'uv_view_id'      => isset( $in['uv_view_id'] ) ? preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $in['uv_view_id'] ) : '',
			'uv_template_url' => $uv_url,
			'base_color'      => $sanitize_hex( isset( $in['base_color'] ) ? $in['base_color'] : '', $defaults['base_color'] ),
			'accent_color'    => $sanitize_hex( isset( $in['accent_color'] ) ? $in['accent_color'] : '', $defaults['accent_color'] ),
			'material_finish' => $finish,
			'uv_flip_y'       => ! empty( $in['uv_flip_y'] ),
			'uv_offset_x'     => isset( $in['uv_offset_x'] ) ? round( max( -1.0, min( 1.0, floatval( $in['uv_offset_x'] ) ) ), 4 ) : 0.0,
			'uv_offset_y'     => isset( $in['uv_offset_y'] ) ? round( max( -1.0, min( 1.0, floatval( $in['uv_offset_y'] ) ) ), 4 ) : 0.0,
			'uv_scale_x'      => isset( $in['uv_scale_x'] ) ? round( max( 0.1, min( 4.0, floatval( $in['uv_scale_x'] ) ) ), 4 ) : 1.0,
			'uv_scale_y'      => isset( $in['uv_scale_y'] ) ? round( max( 0.1, min( 4.0, floatval( $in['uv_scale_y'] ) ) ), 4 ) : 1.0,
			'auto_rotate'     => array_key_exists( 'auto_rotate', $in ) ? ! empty( $in['auto_rotate'] ) : true,
			'default_open_3d' => ! empty( $in['default_open_3d'] ),
			'button_label'    => $btn_label,
		);
	}

	/**
	 * Return the default product configuration structure for a given preset.
	 *
	 * @param string $preset_id One of 'classic_custom_text', 'super_mushroom_24987', 'multicolor_embroidered_34225', 'leopard_pattern_mask_24000', 'vintage_date_names_34359'.
	 * @return array<string, mixed>
	 */
	public static function get_default_config( $preset_id = 'classic_custom_text' ) {
		$icons = IconSetRegistry::get_mushroom_icons();

		switch ( $preset_id ) {
			case 'classic_custom_text':
				return array(
					'engine'              => 'none',
					'template_preset'     => 'classic_custom_text',
					'nbd_handshake'       => true,
					'print_Effect3D'      => true,
					'dpi'                 => 300,
					'print_unit'          => 'cm',
					'print_real_width'    => 30.0,
					'print_real_height'   => 40.0,
					'print_aspect_ratio'  => 0.75,
					'product_type'        => 'garment',
					'lock_aspect_ratio'   => false,
					'print_width_px'      => 3543,
					'print_height_px'     => 4724,
					'box_left'            => 26.0,
					'box_top'             => 28.0,
					'box_width'           => 48.0,
					'box_height'          => 16.0,
					'perso_scale'         => 0.40,
					'perso_translate_x'   => 0.0,
					'perso_translate_y'   => 0.0,
					'perso_rotate_degree' => 0.0,
					'allowed_fonts'       => array( 'super_mario', 'bungee', 'luckiest_guy', 'bebas', 'cocogoose', 'pacifico', 'marker' ),
					'garment_colors'      => ColorPaletteRegistry::get_default_garment_colors(),
					'text_lines'          => array(
						array(
							'id'               => 'line_1',
							'ref_id'           => 'id-ref-text-line-1',
							'color_ref_id'     => 'id-ref-color-line-1',
							'field_type'       => 'text',
							'side_id'          => 'front',
							'label'            => __( 'Votre texte', 'mr-tee-editor' ),
							'default_text'     => __( 'Votre texte', 'mr-tee-editor' ),
							'box_left'         => 26.0,
							'box_top'          => 30.0,
							'box_width'        => 48.0,
							'box_height'       => 12.0,
							'max_chars'        => 25,
							'font'             => 'bebas',
							'allowed_fonts'    => array( 'super_mario', 'bungee', 'luckiest_guy', 'bebas', 'cocogoose', 'pacifico', 'marker' ),
							'color_mode'       => 'solid',
							'color_hex'        => '#111827',
							'stroke_hex'       => 'transparent',
							'y_pct'            => 36.0,
							'font_size'        => 16.0,
							'max_width'        => 84.0,
							'casing'           => 'ORIGINAL',
							'allow_font_pick'  => true,
							'allow_color_pick' => true,
							'warning_unedited' => false,
						),
					),
					'repeater'            => array(
						'enabled'       => false,
						'label'         => __( 'Nombre d\'éléments', 'mr-tee-editor' ),
						'default_count' => 0,
						'max_items'     => 0,
					),
					'icons'               => $icons,
				);

			case 'mug_3d_wrap':
				return array(
					'engine'              => 'mr_tee_editor',
					'template_preset'     => 'mug_3d_wrap',
					'nbd_handshake'       => true,
					'print_Effect3D'      => true,
					'dpi'                 => 300,
					'print_unit'          => 'cm',
					'print_real_width'    => 20.0,
					'print_real_height'   => 9.5,
					'print_aspect_ratio'  => 2.1053,
					'product_type'        => 'flat_object',
					'lock_aspect_ratio'   => true,
					'print_width_px'      => 2362,
					'print_height_px'     => 1122,
					'box_left'            => 10.0,
					'box_top'             => 15.0,
					'box_width'           => 80.0,
					'box_height'          => 70.0,
					'perso_scale'         => 0.40,
					'perso_translate_x'   => 0.0,
					'perso_translate_y'   => 0.0,
					'perso_rotate_degree' => 0.0,
					'allowed_fonts'       => array( 'super_mario', 'bungee', 'luckiest_guy', 'bebas', 'cocogoose', 'pacifico', 'marker' ),
					'garment_colors'      => ColorPaletteRegistry::get_default_garment_colors(),
					'preview_3d'          => array(
						'enabled'         => true,
						'shape_preset'    => 'mug_11oz',
						'target_mesh'     => 'print_area',
						'base_color'      => '#ffffff',
						'accent_color'    => '#ffffff',
						'material_finish' => 'ceramic_gloss',
						'auto_rotate'     => true,
						'button_label'    => __( 'Aperçu 3D', 'mr-tee-editor' ),
					),
					'text_lines'          => array(
						array(
							'id'               => 'line_1',
							'ref_id'           => 'id-ref-text-line-1',
							'color_ref_id'     => 'id-ref-color-line-1',
							'field_type'       => 'text',
							'side_id'          => 'front',
							'label'            => __( 'Votre prénom ou texte', 'mr-tee-editor' ),
							'default_text'     => __( 'Mon Mug', 'mr-tee-editor' ),
							'box_left'         => 22.0,
							'box_top'          => 32.0,
							'box_width'        => 56.0,
							'box_height'       => 36.0,
							'max_chars'        => 25,
							'font'             => 'super_mario',
							'allowed_fonts'    => array( 'super_mario', 'bungee', 'luckiest_guy', 'bebas', 'cocogoose', 'pacifico', 'marker' ),
							'color_mode'       => 'multi',
							'color_hex'        => '#111827',
							'stroke_hex'       => 'transparent',
							'y_pct'            => 50.0,
							'font_size'        => 24.0,
							'max_width'        => 56.0,
							'casing'           => 'ORIGINAL',
							'allow_font_pick'  => true,
							'allow_color_pick' => true,
							'warning_unedited' => false,
						),
					),
					'repeater'            => array(
						'enabled'       => false,
						'label'         => __( 'Nombre d\'éléments', 'mr-tee-editor' ),
						'default_count' => 0,
						'max_items'     => 0,
					),
					'icons'               => $icons,
				);

			case 'multicolor_embroidered_34225':
				return array(
					'engine'              => 'mr_tee_editor',
					'template_preset'     => 'multicolor_embroidered_34225',
					'nbd_handshake'       => true,
					'print_Effect3D'      => true,
					'dpi'                 => 300,
					'print_unit'          => 'cm',
					'print_real_width'    => 20.0,
					'print_real_height'   => 20.0,
					'print_aspect_ratio'  => 1.0,
					'product_type'        => 'garment',
					'lock_aspect_ratio'   => false,
					'print_width_px'      => 2400,
					'print_height_px'     => 2400,
					'box_left'            => 31.0,
					'box_top'             => 32.0,
					'box_width'           => 38.0,
					'box_height'          => 36.0,
					'perso_scale'         => 0.42,
					'perso_translate_x'   => 0.0,
					'perso_translate_y'   => 0.0,
					'perso_rotate_degree' => 0.0,
					'garment_colors'      => ColorPaletteRegistry::get_default_garment_colors(),
					'text_lines'          => array(
						array(
							'id'               => 'line_1',
							'ref_id'           => 'id-ref-bebas-brode-1',
							'color_ref_id'     => 'id-ref-color-bebas-1',
							'label'            => 'Texte brodé (jusqu\'à 4 lignes)',
							'default_text'     => "PAPA\nDE\nJULES\n& LÉO",
							'box_left'         => 31.0,
							'box_top'          => 32.0,
							'box_width'        => 38.0,
							'box_height'       => 36.0,
							'multiline'        => true,
							'max_lines'        => 4,
							'line_height'      => 0.88,
							'max_chars'        => 40,
							'font'             => 'bebas',
							'allowed_fonts'    => array( 'bebas', 'cocogoose', 'bungee', 'marker' ),
							'color_mode'       => 'multi',
							'color_set_id'     => 'embroidery_multicolor',
							'color_hex'        => '#ffffff',
							'stroke_hex'       => 'transparent',
							'y_pct'            => 50.0,
							'font_size'        => 19.0,
							'max_width'        => 88.0,
							'casing'           => 'UPPER',
							'allow_font_pick'  => true,
							'allow_color_pick' => false,
							'warning_unedited' => false,
						),
					),
					'repeater'            => array(
						'enabled'       => false,
						'label'         => 'Nombre d\'éléments',
						'default_count' => 0,
						'max_items'     => 0,
					),
					'icons'               => $icons,
				);

			case 'leopard_pattern_mask_24000':
				return array(
					'engine'              => 'mr_tee_editor',
					'template_preset'     => 'leopard_pattern_mask_24000',
					'nbd_handshake'       => true,
					'print_Effect3D'      => true,
					'dpi'                 => 300,
					'print_unit'          => 'cm',
					'print_real_width'    => 30.0,
					'print_real_height'   => 38.0,
					'print_aspect_ratio'  => 0.7895,
					'product_type'        => 'garment',
					'lock_aspect_ratio'   => false,
					'print_width_px'      => 2400,
					'print_height_px'     => 3000,
					'box_left'            => 28.0,
					'box_top'             => 28.0,
					'box_width'           => 44.0,
					'box_height'          => 48.0,
					'perso_scale'         => 0.44,
					'perso_translate_x'   => 0.0,
					'perso_translate_y'   => 0.0,
					'perso_rotate_degree' => 0.0,
					'allowed_fonts'       => array( 'cocogoose', 'pacifico', 'bebas', 'bungee', 'abril', 'marker' ),
					'garment_colors'      => ColorPaletteRegistry::get_default_garment_colors(),
					'text_lines'          => array(
						array(
							'id'               => 'line_1',
							'ref_id'           => 'id-ref-mask-word-1',
							'color_ref_id'     => 'id-ref-color-mask-1',
							'label'            => 'Texte motif léopard (ex: MAMAN, MAMIE)',
							'default_text'     => 'MAMAN',
							'box_left'         => 28.0,
							'box_top'          => 28.0,
							'box_width'        => 44.0,
							'box_height'       => 18.0,
							'max_chars'        => 12,
							'font'             => 'cocogoose',
							'allowed_fonts'    => array( 'cocogoose', 'bebas', 'bungee' ),
							'color_mode'       => 'solid',
							'color_hex'        => '#ffffff',
							'stroke_hex'       => 'transparent',
							'is_masked'        => true,
							'texture_url'      => MR_TEE_EDITOR_URL . 'assets/images/leopard-pattern.png',
							'y_pct'            => 38.0,
							'font_size'        => 24.0,
							'max_width'        => 86.0,
							'casing'           => 'UPPER',
							'allow_font_pick'  => false,
							'allow_color_pick' => false,
							'warning_unedited' => false,
						),
						array(
							'id'               => 'line_2',
							'ref_id'           => 'id-ref-script-names-2',
							'color_ref_id'     => 'id-ref-color-script-2',
							'label'            => 'Prénoms des enfants',
							'default_text'     => 'Léo, Chloé, Arthur',
							'box_left'         => 28.0,
							'box_top'          => 48.0,
							'box_width'        => 44.0,
							'box_height'       => 10.0,
							'max_chars'        => 40,
							'font'             => 'pacifico',
							'allowed_fonts'    => array( 'pacifico', 'abril', 'marker' ),
							'color_mode'       => 'solid',
							'color_hex'        => '#934a32',
							'stroke_hex'       => 'transparent',
							'y_pct'            => 64.0,
							'font_size'        => 13.0,
							'max_width'        => 86.0,
							'casing'           => 'ORIGINAL',
							'allow_font_pick'  => true,
							'allow_color_pick' => true,
							'warning_unedited' => true,
						),
					),
					'repeater'            => array(
						'enabled'       => false,
						'label'         => 'Nombre d\'éléments',
						'default_count' => 0,
						'max_items'     => 0,
					),
					'icons'               => $icons,
				);

			case 'vintage_date_names_34359':
				return array(
					'engine'              => 'mr_tee_editor',
					'template_preset'     => 'vintage_date_names_34359',
					'nbd_handshake'       => true,
					'print_Effect3D'      => true,
					'dpi'                 => 300,
					'print_unit'          => 'cm',
					'print_real_width'    => 20.0,
					'print_real_height'   => 20.0,
					'print_aspect_ratio'  => 1.0,
					'product_type'        => 'garment',
					'lock_aspect_ratio'   => false,
					'print_width_px'      => 2400,
					'print_height_px'     => 2400,
					'box_left'            => 30.0,
					'box_top'             => 26.0,
					'box_width'           => 40.0,
					'box_height'          => 48.0,
					'perso_scale'         => 0.40,
					'perso_translate_x'   => 0.0,
					'perso_translate_y'   => 0.0,
					'perso_rotate_degree' => 0.0,
					'allowed_fonts'       => array( 'pacifico', 'cinzel', 'abril', 'bebas', 'marker' ),
					'garment_colors'      => ColorPaletteRegistry::get_default_garment_colors(),
					'vector_clipart'      => array(
						'name'         => 'Coeur',
						'path'         => 'M254.9,93.2c0,3.1,0,6.1,0,9.2c-0.3,0.9-0.1,1.9-0.2,2.8c-0.4,2.9-1.2,5.8-1.9,8.6c-1.2,4.6-2.8,9.1-4.4,13.6c-2.5,6.7-5.5,13.1-8.8,19.4c-3.1,6-6.7,11.7-10.4,17.3c-3,4.4-6.1,8.7-9.3,12.9c-3.3,4.2-6.7,8.3-10.3,12.3c-3.3,3.8-6.8,7.4-10.3,11c-3,3.2-6.2,6.2-9.4,9.2c-3.1,3-6.3,5.9-9.6,8.8c-4.2,3.8-8.5,7.4-12.9,11c-3.6,3-7.2,5.9-10.9,8.8c-3.1,2.4-6.2,4.9-9.4,7.2c-0.6,0.5-1.2,0.4-1.9,0c-2.9-1.7-5.7-3.6-8.6-5.4c-3.8-2.4-7.5-4.9-11.2-7.4c-2.5-1.7-5-3.5-7.5-5.3c-3.4-2.4-6.8-4.9-10.1-7.4c-5.9-4.6-11.7-9.3-17.3-14.2c-5-4.4-10-9-14.7-13.8c-5.4-5.4-10.5-11.1-15.3-17.1c-4.1-5.1-8.1-10.4-11.7-16c-5-7.7-9.3-15.7-12.8-24.2c-2.1-5.2-3.9-10.5-5.2-16c-0.8-3.2-1.3-6.5-1.8-9.7c-0.8-5-0.8-10-0.7-15c0.1-4.2,0.6-8.3,1.5-12.4c1.2-5.4,3-10.5,5.5-15.4c1.8-3.5,4-6.7,6.4-9.8c2.7-3.4,5.8-6.3,9.2-8.9c4.3-3.2,9.1-5.7,14.2-7.4c4.4-1.4,8.8-2.1,13.4-2.2c2.9,0,5.8,0,8.6,0.4c2.7,0.4,5.3,1.1,7.9,1.9c6.5,2,12.4,5.2,17.9,9.3c3.7,2.7,7.1,5.8,10.3,9.2c3.6,3.8,6.8,7.8,9.7,12.1c2.9,4.2,5.5,8.7,7.8,13.2c1,2,2,4.1,3,6.1c0.3,0.7,0.5,0.5,0.9,0.1c3-3.9,6.1-7.7,9.4-11.3c2.7-3.1,5.6-6.1,8.5-9c3.1-3.1,6.3-6.1,9.6-9c5.7-4.8,12-8.4,19.2-10.5c5.2-1.4,10.5-2,15.8-1.7c2.1,0.1,4.1,0.4,6.2,0.8c2.6,0.5,5.2,1.1,7.6,2c4.9,1.8,9.6,4.1,13.8,7.3c2.5,1.9,5,3.9,7.1,6.3c3.5,3.8,6.4,7.9,8.6,12.5c1.5,3.2,2.7,6.5,3.5,10c0.4,1.7,0.7,3.5,0.7,5.3C254.8,92.8,254.8,93,254.9,93.2z',
						'color_hex'    => '#000000',
						'color_ref_id' => 'id-ref-color-shared-1',
						'transform'    => 'translate(50, 52) scale(0.021) translate(-141.577, -141.669)',
					),
					'text_lines'          => array(
						array(
							'id'               => 'line_1',
							'ref_id'           => 'id-ref-vintage-title-1',
							'color_ref_id'     => 'id-ref-color-shared-1',
							'label'            => 'Titre (Calligraphie)',
							'default_text'     => 'Maman',
							'box_left'         => 30.0,
							'box_top'          => 26.0,
							'box_width'        => 40.0,
							'box_height'       => 12.0,
							'max_chars'        => 16,
							'font'             => 'pacifico',
							'allowed_fonts'    => array( 'pacifico', 'abril' ),
							'color_mode'       => 'solid',
							'color_hex'        => '#000000',
							'stroke_hex'       => 'transparent',
							'y_pct'            => 26.0,
							'font_size'        => 24.0,
							'max_width'        => 80.0,
							'casing'           => 'ORIGINAL',
							'allow_font_pick'  => false,
							'allow_color_pick' => true,
							'color_swatches'   => array(
								'#ffffff' => 'Blanc',
								'#000000' => 'Noir',
								'#08086d' => 'Bleu marine',
								'#045018' => 'Vert',
								'#762c14' => 'Marron',
								'#c20909' => 'Rouge',
								'#ff9656' => 'Orange',
								'#ffe5d3' => 'Rose pâle',
							),
							'warning_unedited' => false,
						),
						array(
							'id'               => 'line_2',
							'ref_id'           => 'id-ref-vintage-date-2',
							'color_ref_id'     => 'id-ref-color-shared-1',
							'label'            => 'Sous-titre (Date)',
							'default_text'     => 'depuis 2021',
							'box_left'         => 35.0,
							'box_top'          => 39.0,
							'box_width'        => 30.0,
							'box_height'       => 6.0,
							'max_chars'        => 20,
							'font'             => 'cinzel',
							'allowed_fonts'    => array( 'cinzel', 'bebas' ),
							'color_mode'       => 'solid',
							'color_hex'        => '#000000',
							'stroke_hex'       => 'transparent',
							'y_pct'            => 42.0,
							'font_size'        => 9.0,
							'max_width'        => 70.0,
							'casing'           => 'UPPER',
							'allow_font_pick'  => false,
							'allow_color_pick' => false,
							'warning_unedited' => false,
						),
						array(
							'id'               => 'line_3',
							'ref_id'           => 'id-ref-vintage-names-3',
							'color_ref_id'     => 'id-ref-color-shared-1',
							'label'            => 'Prénoms des enfants (1 par ligne)',
							'default_text'     => "Oscar\nAnna\nGaby",
							'box_left'         => 32.0,
							'box_top'          => 48.0,
							'box_width'        => 36.0,
							'box_height'       => 24.0,
							'max_chars'        => 50,
							'max_lines'        => 4,
							'multiline'        => true,
							'line_height'      => 0.88,
							'font'             => 'abril',
							'allowed_fonts'    => array( 'abril', 'pacifico', 'marker' ),
							'color_mode'       => 'solid',
							'color_hex'        => '#000000',
							'stroke_hex'       => 'transparent',
							'y_pct'            => 68.0,
							'font_size'        => 13.0,
							'max_width'        => 75.0,
							'casing'           => 'ORIGINAL',
							'allow_font_pick'  => true,
							'allow_color_pick' => false,
							'warning_unedited' => true,
						),
					),
					'repeater'            => array(
						'enabled'       => false,
						'label'         => 'Nombre d\'éléments',
						'default_count' => 0,
						'max_items'     => 0,
					),
					'icons'               => $icons,
				);

			case 'super_mushroom_24987':
				return array(
					'engine'              => 'none', // 'none' | 'nbdesigner' | 'mr_tee_editor'
					'template_preset'     => 'super_mushroom_24987',
					'nbd_handshake'       => true,
					'print_Effect3D'      => true,
					'dpi'                 => 300,
					'print_unit'          => 'cm',
					'print_real_width'    => 30.0,
					'print_real_height'   => 40.0,
					'print_aspect_ratio'  => 0.75,
					'product_type'        => 'garment',
					'lock_aspect_ratio'   => false,
					'print_width_px'      => 2400,
					'print_height_px'     => 3000,
					// Visual Editor Area placement (% of garment image container)
					'box_left'            => 26.0,
					'box_top'             => 23.0,
					'box_width'           => 48.0,
					'box_height'          => 54.0,
					// Monsieur TSHIRT PersoPlacement parameters
					'perso_scale'         => 0.34,
					'perso_translate_x'   => 1.54,
					'perso_translate_y'   => -0.49,
					'perso_rotate_degree' => 0.0,
					// Garment color swatches
					'garment_colors'      => ColorPaletteRegistry::get_default_garment_colors(),
					// Primary Text Lines ("Super" + "Prénom")
					'text_lines'          => array(
						array(
							'id'               => 'line_1',
							'ref_id'           => 'id-ref-super-line-1',
							'color_ref_id'     => 'id-ref-color-line-1',
							'label'            => 'Texte 1',
							'default_text'     => 'Super',
							'box_left'         => 30.0,
							'box_top'          => 25.0,
							'box_width'        => 40.0,
							'box_height'       => 8.5,
							'max_chars'        => 15,
							'font'             => 'super_mario',
							'allowed_fonts'    => array( 'super_mario', 'press_start', 'bungee', 'luckiest_guy', 'cocogoose', 'bebas' ),
							'color_mode'       => 'multi',
							'color_set_id'     => 'super_mario_palette',
							'color_hex'        => '#ffffff',
							'stroke_hex'       => '#000000',
							'y_pct'            => 13.5,
							'font_size'        => 15.5,
							'max_width'        => 84.0,
							'allow_font_pick'  => true,
							'allow_color_pick' => true,
							'warning_unedited' => false,
						),
						array(
							'id'               => 'line_2',
							'ref_id'           => 'id-ref-prenom-line-2',
							'color_ref_id'     => 'id-ref-color-line-2',
							'label'            => 'Texte 2 (Prénom)',
							'default_text'     => 'Papa',
							'box_left'         => 30.0,
							'box_top'          => 34.5,
							'box_width'        => 40.0,
							'box_height'       => 8.5,
							'max_chars'        => 15,
							'font'             => 'super_mario',
							'allowed_fonts'    => array( 'super_mario', 'press_start', 'bungee', 'luckiest_guy', 'cocogoose', 'bebas' ),
							'color_mode'       => 'multi',
							'color_set_id'     => 'super_mario_palette',
							'color_hex'        => '#ffffff',
							'stroke_hex'       => '#000000',
							'y_pct'            => 29.5,
							'font_size'        => 15.5,
							'max_width'        => 84.0,
							'allow_font_pick'  => true,
							'allow_color_pick' => true,
							'warning_unedited' => true,
						),
					),
					// Repeater Group ("Nombre de champignons" - 2-Row Layout Ligne 1 [1..3] + Ligne 2 [4..6])
					'repeater'            => array(
						'enabled'       => true,
						'section_id'    => 5832,
						'label'         => 'Nombre de champignons',
						'subtitle'      => '(Modifiable à tout moment)',
						'item_label'    => 'Champignon',
						'min_items'     => 0,
						'max_items'     => 6,
						'default_count' => 2,
						'max_chars'     => 12,
						'items_per_row' => 3,
						'box_left'      => 28.0,
						'box_top'       => 45.0,
						'box_width'     => 44.0,
						'box_height'    => 28.0,
						'row1_y_pct'    => 50.2,
						'row1_text_y'   => 62.263,
						'row2_y_pct'    => 73.2,
						'row2_text_y'   => 85.476,
						'icon_width'    => 21.0,
						'icon_height'   => 19.0,
						'name_size'     => 3.5,
						'name_max_w'    => 17.0,
						'col_x_centers' => array( 30.0, 50.0, 70.0 ),
						'defaults'      => array(
							array( 'name' => 'Léo',   'icon' => 'mushroom_red' ),
							array( 'name' => 'Emma',  'icon' => 'mushroom_green' ),
							array( 'name' => 'Lucas', 'icon' => 'mushroom_blue' ),
							array( 'name' => 'Chloé', 'icon' => 'mushroom_yellow' ),
							array( 'name' => 'Hugo',  'icon' => 'mushroom_purple' ),
							array( 'name' => 'Lina',  'icon' => 'mushroom_pink' ),
						),
					),
					'icons'               => $icons,
				);

			default:
				return self::get_default_config( 'classic_custom_text' );
		}
	}

	/**
	 * Retrieve normalized configuration for a given WooCommerce product ID,
	 * optionally including its compiled scene-graph (`perso_visual`).
	 *
	 * @param int                  $product_id WooCommerce Product ID.
	 * @param array<string, mixed> $options    Optional flags (`compile_scene_graph` => bool, default true).
	 * @return array<string, mixed>
	 */
	public static function get_product_config( $product_id, array $options = array() ) {
		$compile_scene_graph = ! array_key_exists( 'compile_scene_graph', $options ) || ! empty( $options['compile_scene_graph'] );
		$cache_key           = (int) $product_id;
		$bucket_key          = $cache_key . ':' . ( $compile_scene_graph ? 'full' : 'lite' );
		if ( $cache_key > 0 && isset( self::$product_config_cache[ $bucket_key ] ) ) {
			return self::$product_config_cache[ $bucket_key ];
		}

		$saved  = get_post_meta( $product_id, '_mr_tee_config', true );
		$engine = get_post_meta( $product_id, '_mr_tee_engine_mode', true );

		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		if ( empty( $engine ) ) {
			$engine = get_post_meta( $product_id, '_mr_tee_editor_mode', true );
		}
		if ( empty( $engine ) && ! empty( $saved['editor_mode'] ) ) {
			$engine = $saved['editor_mode'];
		}

		if ( ! empty( $saved['template_preset'] ) ) {
			$preset = $saved['template_preset'];
		} elseif ( ! empty( $saved['repeater'] ) && is_array( $saved['repeater'] ) && ! empty( $saved['repeater']['enabled'] ) ) {
			$preset = 'super_mushroom_24987';
		} else {
			$preset = 'classic_custom_text';
		}

		$defaults                = self::get_default_config( $preset );
		$config                  = wp_parse_args( $saved, $defaults );
		$config['engine']        = ! empty( $engine ) ? $engine : ( isset( $defaults['engine'] ) ? $defaults['engine'] : 'none' );
		$config['nbd_handshake'] = isset( $saved['nbd_handshake'] ) ? (bool) $saved['nbd_handshake'] : true;

		// Validate allowed_fonts against currently registered fonts (scrubs deleted custom fonts cleanly)
		$registered_fonts   = FontRegistry::get_fonts();
		$first_reg_font_id  = array_key_first( $registered_fonts ) ?: 'super_mario';
		$raw_allowed_fonts  = null;
		if ( isset( $saved['allowed_fonts'] ) && is_array( $saved['allowed_fonts'] ) ) {
			$raw_allowed_fonts = $saved['allowed_fonts'];
		} elseif ( isset( $config['allowed_fonts'] ) && is_array( $config['allowed_fonts'] ) ) {
			$raw_allowed_fonts = $config['allowed_fonts'];
		}
		if ( is_array( $raw_allowed_fonts ) ) {
			$clean_allowed = array();
			foreach ( $raw_allowed_fonts as $af_id ) {
				$san_id = sanitize_key( $af_id );
				if ( '' !== $san_id && isset( $registered_fonts[ $san_id ] ) && ! in_array( $san_id, $clean_allowed, true ) ) {
					$clean_allowed[] = $san_id;
				}
			}
			$config['allowed_fonts'] = ! empty( $clean_allowed ) ? $clean_allowed : null;
		} else {
			$config['allowed_fonts'] = null;
		}

		// Resolve base physical print dimensions first (used as fallback when synthesizing default print_sides)
		$print_unit   = ! empty( $config['print_unit'] ) ? sanitize_key( $config['print_unit'] ) : 'cm';
		if ( ! in_array( $print_unit, array( 'cm', 'mm', 'in' ), true ) ) {
			$print_unit = 'cm';
		}
		$real_w       = isset( $config['print_real_width'] ) ? floatval( $config['print_real_width'] ) : ( isset( $defaults['print_real_width'] ) ? floatval( $defaults['print_real_width'] ) : 30.0 );
		if ( $real_w <= 0 ) {
			$real_w = 30.0;
		}
		$real_h       = isset( $config['print_real_height'] ) ? floatval( $config['print_real_height'] ) : ( isset( $defaults['print_real_height'] ) ? floatval( $defaults['print_real_height'] ) : 40.0 );
		if ( $real_h <= 0 ) {
			$real_h = 40.0;
		}
		$dpi          = isset( $config['dpi'] ) ? max( 72, min( 1200, intval( $config['dpi'] ) ) ) : 300;
		$product_type = ! empty( $config['product_type'] ) ? sanitize_key( $config['product_type'] ) : 'garment';
		if ( ! in_array( $product_type, array( 'garment', 'flat_object' ), true ) ) {
			$product_type = 'garment';
		}
		$lock_ratio   = ( 'flat_object' === $product_type ) ? true : ( isset( $config['lock_aspect_ratio'] ) ? ! empty( $config['lock_aspect_ratio'] ) : false );

		// Normalize multi-side printable zones (`print_sides`) with 100% backward compatibility
		$fallback_side_dims = array(
			'print_real_width'  => $real_w,
			'print_real_height' => $real_h,
			'print_unit'        => $print_unit,
			'dpi'               => $dpi,
			'product_type'      => $product_type,
			'lock_aspect_ratio' => $lock_ratio,
		);
		$print_sides     = self::normalize_print_sides( isset( $config['print_sides'] ) ? $config['print_sides'] : array(), $fallback_side_dims );
		$valid_side_ids  = array_column( $print_sides, 'id' );
		$default_side_id = $print_sides[0]['id'];

		// Keep top-level physical dimensions synchronized with side 0
		$real_w       = $print_sides[0]['print_real_width'];
		$real_h       = $print_sides[0]['print_real_height'];
		$print_unit   = $print_sides[0]['print_unit'];
		$dpi          = $print_sides[0]['dpi'];
		$product_type = $print_sides[0]['product_type'];
		$lock_ratio   = $print_sides[0]['lock_aspect_ratio'];

		// Resolve product featured image URL once for default/fallback preview views
		$thumb_id     = $product_id ? (int) get_post_thumbnail_id( $product_id ) : 0;
		$featured_url = $thumb_id ? ( wp_get_attachment_image_url( $thumb_id, 'large' ) ?: wp_get_attachment_image_url( $thumb_id, 'full' ) ) : '';
		if ( ! is_string( $featured_url ) ) {
			$featured_url = '';
		}
		$featured_url = self::normalize_url_scheme( $featured_url );

		// Normalize multi-view preview slides (`preview_views`)
		$preview_views             = self::normalize_preview_views( isset( $config['preview_views'] ) ? $config['preview_views'] : array(), $print_sides, $thumb_id, $featured_url );
		$include_wc_gallery_slides = isset( $config['include_wc_gallery_slides'] ) ? (bool) $config['include_wc_gallery_slides'] : true;

		// Dynamic fields parsing supporting arbitrary number of custom text & image fields
		$raw_text_lines             = ( ! empty( $config['text_lines'] ) && is_array( $config['text_lines'] ) ) ? $config['text_lines'] : $defaults['text_lines'];
		$has_explicit_allowed_fonts = ! empty( $config['allowed_fonts'] ) && is_array( $config['allowed_fonts'] );
		$union_line_allowed_fonts   = array();
		$normalized_lines           = array();
		$used_line_ids              = array();
		$used_ref_ids               = array();
		$line_index                 = 0;

		foreach ( $raw_text_lines as $idx => $line_data ) {
			if ( ! is_array( $line_data ) ) {
				continue;
			}
			$line_num      = $line_index + 1;
			$field_type    = self::normalize_field_type( isset( $line_data['field_type'] ) ? $line_data['field_type'] : 'text' );
			$is_image_like = self::is_image_field_type( $field_type );
			$is_ai_image   = ( 'ai_image' === $field_type );

			if ( $is_image_like ) {
				$def_line = array(
					'id'                    => 'custom_line_' . $line_num,
					'ref_id'                => ( $is_ai_image ? 'id-ref-ai-image-line-' : 'id-ref-image-line-' ) . $line_num,
					'color_ref_id'          => 'id-ref-color-line-' . $line_num,
					'field_type'            => $field_type,
					'label'                 => $is_ai_image
						? sprintf( __( 'Image IA %d', 'mr-tee-editor' ), $line_num )
						: sprintf( __( 'Image %d', 'mr-tee-editor' ), $line_num ),
					'default_text'          => '',
					'default_image'         => '',
					'default_image_id'      => 0,
					'default_image_preview' => '',
					'default_image_thumb'   => '',
					'image_fit'             => 'contain',
					'allow_image_upload'    => true,
					'box_left'              => 30.0,
					'box_top'               => 25.0 + ( $line_index * 12.0 ),
					'box_width'             => 40.0,
					'box_height'            => 30.0,
					'warning_unedited'      => false,
				);
				if ( $is_ai_image ) {
					$def_line['ai_model']              = '';
					$def_line['ai_prompt']             = '';
					$def_line['ai_use_default_as_ref'] = false;
					$def_line['ai_reference_images']   = array();
					$def_line['ai_size_mode']          = 'auto_box';
					$def_line['ai_quality']            = '';
					$def_line['ai_dimension']          = '';
					$def_line['ai_custom_width']       = 0;
					$def_line['ai_custom_height']      = 0;
					$def_line['ai_transparent_bg']     = false;
					$def_line['ai_output_format']      = '';
					$def_line['ai_remove_bg']          = false;
					$def_line['ai_upscale']            = false;
					$def_line['ai_button_label']       = __( 'Générer', 'mr-tee-editor' );
				}
			} else {
				$def_line = isset( $defaults['text_lines'][ $line_index ] ) ? $defaults['text_lines'][ $line_index ] : array(
					'id'               => 'custom_line_' . $line_num,
					'ref_id'           => 'id-ref-text-line-' . $line_num,
					'color_ref_id'     => 'id-ref-color-line-' . $line_num,
					'field_type'       => 'text',
					'label'            => sprintf( __( 'Champ %d', 'mr-tee-editor' ), $line_num ),
					'default_text'     => sprintf( __( 'Texte %d', 'mr-tee-editor' ), $line_num ),
					'box_left'         => 25.0,
					'box_top'          => 20.0 + ( $line_index * 12.0 ),
					'box_width'        => 50.0,
					'box_height'       => 10.0,
					'max_chars'        => 30,
					'font'             => 'bebas',
					'allowed_fonts'    => array_keys( $registered_fonts ),
					'allow_font_pick'  => true,
					'allow_color_pick' => true,
					'color_mode'       => 'solid',
					'color_hex'        => '#111827',
				);
			}

			$merged               = wp_parse_args( $line_data, $def_line );
			$merged['field_type'] = $field_type;

			// Guarantee globally unique `id` and `ref_id` across all text, image, and ai_image fields
			// so SVG `<clipPath>` IDs and `StateStore.refMap` references can never collide.
			$cand_id = ! empty( $merged['id'] ) ? preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $merged['id'] ) : '';
			if ( '' === $cand_id ) {
				$cand_id = 'line_' . $line_num;
			}
			while ( isset( $used_line_ids[ $cand_id ] ) ) {
				$cand_id .= '_' . $line_num;
			}
			$used_line_ids[ $cand_id ] = true;
			$merged['id']              = $cand_id;

			$cand_ref = ! empty( $merged['ref_id'] ) ? preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $merged['ref_id'] ) : '';
			if ( '' === $cand_ref ) {
				$cand_ref = ( $is_ai_image ? 'id-ref-ai-image-line-' : ( $is_image_like ? 'id-ref-image-line-' : 'id-ref-text-line-' ) ) . $line_num;
			}
			while ( isset( $used_ref_ids[ $cand_ref ] ) ) {
				$cand_ref .= '_' . $line_num;
			}
			$used_ref_ids[ $cand_ref ] = true;
			$merged['ref_id']           = $cand_ref;

			if ( $is_image_like ) {
				unset( $merged['font'], $merged['allowed_fonts'], $merged['color_swatches'] );
				$merged['default_image']         = ! empty( $merged['default_image'] ) ? self::normalize_url_scheme( esc_url_raw( $merged['default_image'] ) ) : '';
				$merged['default_image_id']      = ! empty( $merged['default_image_id'] ) ? absint( $merged['default_image_id'] ) : 0;
				$merged['image_fit']             = ( isset( $merged['image_fit'] ) && 'cover' === $merged['image_fit'] ) ? 'cover' : 'contain';
				$merged['allow_image_upload']    = $is_ai_image ? true : ( isset( $merged['allow_image_upload'] ) ? (bool) $merged['allow_image_upload'] : true );
				$img_variants                    = self::resolve_image_field_variants( $merged['default_image_id'], $merged['default_image'] );
				$merged['default_image_preview'] = $img_variants['preview'];
				$merged['default_image_thumb']   = $img_variants['thumb'];

				if ( $is_ai_image ) {
					$merged['ai_model']              = ! empty( $merged['ai_model'] ) ? sanitize_key( (string) $merged['ai_model'] ) : '';
					$merged['ai_prompt']             = isset( $merged['ai_prompt'] ) ? (string) $merged['ai_prompt'] : '';
					$merged['ai_use_default_as_ref'] = isset( $merged['ai_use_default_as_ref'] ) ? (bool) $merged['ai_use_default_as_ref'] : false;
					$raw_sm                          = isset( $merged['ai_size_mode'] ) ? sanitize_key( (string) $merged['ai_size_mode'] ) : 'auto_box';
					$merged['ai_size_mode']          = in_array( $raw_sm, array( 'auto_box', 'match_reference', 'custom_dim' ), true ) ? $raw_sm : 'auto_box';
					$merged['ai_quality']            = isset( $merged['ai_quality'] ) ? trim( sanitize_text_field( (string) $merged['ai_quality'] ) ) : '';
					$raw_dim                         = isset( $merged['ai_dimension'] ) ? trim( sanitize_text_field( (string) $merged['ai_dimension'] ) ) : '';
					$merged['ai_dimension']          = ( 'custom' === strtolower( $raw_dim ) || preg_match( '/^\d{2,5}x\d{2,5}$/i', $raw_dim ) ) ? strtolower( $raw_dim ) : '';
					$cw                              = isset( $merged['ai_custom_width'] ) ? absint( $merged['ai_custom_width'] ) : 0;
					$ch                              = isset( $merged['ai_custom_height'] ) ? absint( $merged['ai_custom_height'] ) : 0;
					$merged['ai_custom_width']       = $cw > 0 ? max( 64, min( 16384, $cw ) ) : 0;
					$merged['ai_custom_height']      = $ch > 0 ? max( 64, min( 16384, $ch ) ) : 0;
					$merged['ai_transparent_bg']     = ! empty( $merged['ai_transparent_bg'] );
					$raw_of                          = isset( $merged['ai_output_format'] ) ? strtoupper( trim( sanitize_text_field( (string) $merged['ai_output_format'] ) ) ) : '';
					$merged['ai_output_format']      = in_array( $raw_of, array( 'JPG', 'PNG', 'WEBP', 'SVG' ), true ) ? $raw_of : '';
					$merged['ai_remove_bg']          = ! empty( $merged['ai_remove_bg'] );
					$merged['ai_upscale']            = ! empty( $merged['ai_upscale'] );
					$btn_lbl                         = isset( $merged['ai_button_label'] ) ? trim( sanitize_text_field( (string) $merged['ai_button_label'] ) ) : '';
					$merged['ai_button_label']       = '' !== $btn_lbl ? $btn_lbl : __( 'Générer', 'mr-tee-editor' );

					$clean_refs = array();
					if ( ! empty( $merged['ai_reference_images'] ) && is_array( $merged['ai_reference_images'] ) ) {
						foreach ( $merged['ai_reference_images'] as $r_item ) {
							if ( count( $clean_refs ) >= 6 ) {
								break;
							}
							$r_id  = 0;
							$r_url = '';
							if ( is_array( $r_item ) ) {
								$r_id  = ! empty( $r_item['id'] ) ? absint( $r_item['id'] ) : 0;
								$r_url = ! empty( $r_item['url'] ) ? self::normalize_url_scheme( esc_url_raw( $r_item['url'] ) ) : '';
							} elseif ( is_string( $r_item ) ) {
								$r_url = self::normalize_url_scheme( esc_url_raw( $r_item ) );
							}
							if ( '' !== $r_url || $r_id > 0 ) {
								$clean_refs[] = array(
									'id'  => $r_id,
									'url' => $r_url,
								);
							}
						}
					}
					$merged['ai_reference_images'] = $clean_refs;
				} else {
					unset(
						$merged['ai_model'],
						$merged['ai_prompt'],
						$merged['ai_use_default_as_ref'],
						$merged['ai_reference_images'],
						$merged['ai_size_mode'],
						$merged['ai_quality'],
						$merged['ai_dimension'],
						$merged['ai_custom_width'],
						$merged['ai_custom_height'],
						$merged['ai_transparent_bg'],
						$merged['ai_output_format'],
						$merged['ai_remove_bg'],
						$merged['ai_upscale'],
						$merged['ai_button_label']
					);
				}
			} else {
				unset(
					$merged['default_image'],
					$merged['default_image_id'],
					$merged['default_image_preview'],
					$merged['default_image_thumb'],
					$merged['image_fit'],
					$merged['allow_image_upload'],
					$merged['ai_model'],
					$merged['ai_prompt'],
					$merged['ai_use_default_as_ref'],
					$merged['ai_reference_images'],
					$merged['ai_size_mode'],
					$merged['ai_quality'],
					$merged['ai_dimension'],
					$merged['ai_custom_width'],
					$merged['ai_custom_height'],
					$merged['ai_transparent_bg'],
					$merged['ai_output_format'],
					$merged['ai_remove_bg'],
					$merged['ai_upscale'],
					$merged['ai_button_label']
				);
				$line_font = ! empty( $merged['font'] ) ? sanitize_key( $merged['font'] ) : '';
				if ( '' !== $line_font && ! isset( $registered_fonts[ $line_font ] ) ) {
					$line_font = '';
				}

				// Enforce product-level allowed_fonts if explicitly specified
				if ( $has_explicit_allowed_fonts ) {
					$merged['allowed_fonts'] = $config['allowed_fonts'];
					// First font in allowed_fonts is the primary / default font
					if ( '' === $line_font || ! in_array( $line_font, $config['allowed_fonts'], true ) ) {
						$line_font = $config['allowed_fonts'][0];
					}
					$merged['font'] = $line_font;
				} else {
					$line_allowed_clean = array();
					if ( ! empty( $merged['allowed_fonts'] ) && is_array( $merged['allowed_fonts'] ) ) {
						foreach ( $merged['allowed_fonts'] as $laf ) {
							$san_laf = sanitize_key( $laf );
							if ( '' !== $san_laf && isset( $registered_fonts[ $san_laf ] ) && ! in_array( $san_laf, $line_allowed_clean, true ) ) {
								$line_allowed_clean[] = $san_laf;
							}
						}
					}
					if ( '' === $line_font ) {
						$line_font = ! empty( $line_allowed_clean[0] ) ? $line_allowed_clean[0] : $first_reg_font_id;
					}
					if ( ! in_array( $line_font, $line_allowed_clean, true ) ) {
						array_unshift( $line_allowed_clean, $line_font );
					}
					if ( empty( $line_allowed_clean ) ) {
						$line_allowed_clean = array_keys( $registered_fonts );
					}
					$merged['font']          = $line_font;
					$merged['allowed_fonts'] = $line_allowed_clean;
					foreach ( $line_allowed_clean as $uf_id ) {
						if ( ! in_array( $uf_id, $union_line_allowed_fonts, true ) ) {
							$union_line_allowed_fonts[] = $uf_id;
						}
					}
				}
				if ( ! empty( $merged['allow_color_pick'] ) && ( empty( $merged['color_swatches'] ) || ! is_array( $merged['color_swatches'] ) ) ) {
					$merged['color_swatches'] = self::get_default_color_swatches_map();
				}
			}

			// Ensure per-line box coordinates exist
			if ( ! isset( $merged['box_width'] ) || ! isset( $merged['box_height'] ) || ! isset( $merged['box_left'] ) || ! isset( $merged['box_top'] ) ) {
				$box_w = isset( $merged['max_width'] ) ? floatval( $merged['max_width'] ) : 40.0;
				$box_h = isset( $merged['font_size'] ) ? floatval( $merged['font_size'] ) * 1.5 : 8.5;
				$box_l = 50.0 - ( $box_w / 2.0 );
				$box_t = isset( $merged['y_pct'] ) ? floatval( $merged['y_pct'] ) - ( $box_h / 2.0 ) : ( 25.0 + $line_index * 12.0 );
				$merged['box_left']   = isset( $merged['box_left'] ) ? floatval( $merged['box_left'] ) : $box_l;
				$merged['box_top']    = isset( $merged['box_top'] ) ? floatval( $merged['box_top'] ) : $box_t;
				$merged['box_width']  = isset( $merged['box_width'] ) ? floatval( $merged['box_width'] ) : $box_w;
				$merged['box_height'] = isset( $merged['box_height'] ) ? floatval( $merged['box_height'] ) : $box_h;
			} else {
				$merged['box_left']   = floatval( $merged['box_left'] );
				$merged['box_top']    = floatval( $merged['box_top'] );
				$merged['box_width']  = floatval( $merged['box_width'] );
				$merged['box_height'] = floatval( $merged['box_height'] );
			}
			$merged['box_rotate'] = isset( $merged['box_rotate'] ) ? floatval( $merged['box_rotate'] ) : 0.0;

			// Normalize side assignment & per-view placements
			$raw_side_id   = ! empty( $merged['side_id'] ) ? sanitize_key( $merged['side_id'] ) : $default_side_id;
			$field_side_id = in_array( $raw_side_id, $valid_side_ids, true ) ? $raw_side_id : $default_side_id;
			$merged['side_id'] = $field_side_id;

			$base_box = array(
				'box_left'   => $merged['box_left'],
				'box_top'    => $merged['box_top'],
				'box_width'  => $merged['box_width'],
				'box_height' => $merged['box_height'],
				'box_rotate' => $merged['box_rotate'],
			);

			$normalized_placements = self::normalize_field_placements(
				isset( $merged['placements'] ) ? $merged['placements'] : array(),
				$base_box,
				$preview_views,
				$field_side_id
			);
			$merged['placements']  = $normalized_placements;

			// Keep top-level box coordinates synchronized to the side's reference view (`full` preferred, else first view of that side)
			$ref_view = self::get_side_reference_view( $preview_views, $field_side_id );
			if ( $ref_view && isset( $normalized_placements[ $ref_view['id'] ] ) ) {
				$ref_p                = $normalized_placements[ $ref_view['id'] ];
				$merged['box_left']   = $ref_p['box_left'];
				$merged['box_top']    = $ref_p['box_top'];
				$merged['box_width']  = $ref_p['box_width'];
				$merged['box_height'] = $ref_p['box_height'];
				$merged['box_rotate'] = $ref_p['box_rotate'];
			}

			$normalized_lines[] = $merged;
			$line_index++;
		}

		if ( ! $has_explicit_allowed_fonts ) {
			$config['allowed_fonts'] = ! empty( $union_line_allowed_fonts ) ? $union_line_allowed_fonts : array( $first_reg_font_id );
		}
		$config['text_lines'] = $normalized_lines;

		// Clipart layer passthrough
		if ( isset( $defaults['vector_clipart'] ) && ! isset( $config['vector_clipart'] ) ) {
			$config['vector_clipart'] = $defaults['vector_clipart'];
		}

		$canonical_rep_defaults = wp_parse_args(
			( ! empty( $defaults['repeater'] ) && is_array( $defaults['repeater'] ) ) ? $defaults['repeater'] : array(),
			self::get_default_repeater_config()
		);
		if ( empty( $config['repeater'] ) || ! is_array( $config['repeater'] ) ) {
			$config['repeater'] = $canonical_rep_defaults;
		} else {
			$config['repeater'] = wp_parse_args( $config['repeater'], $canonical_rep_defaults );
			if ( empty( $config['repeater']['defaults'] ) || ! is_array( $config['repeater']['defaults'] ) ) {
				$config['repeater']['defaults'] = $canonical_rep_defaults['defaults'];
			}
		}

		if ( empty( $config['garment_colors'] ) || ! is_array( $config['garment_colors'] ) ) {
			$config['garment_colors'] = $defaults['garment_colors'];
		}

		// Store normalized multi-side, multi-view & physical dimension properties
		$computed_dims = self::compute_print_dimensions( $real_w, $real_h, $print_unit, $dpi );

		$config['print_unit']                = $print_unit;
		$config['print_real_width']          = $real_w;
		$config['print_real_height']         = $real_h;
		$config['dpi']                       = $dpi;
		$config['product_type']              = $product_type;
		$config['lock_aspect_ratio']         = $lock_ratio;
		$config['print_aspect_ratio']        = $computed_dims['aspect_ratio'];
		$config['print_ratio_str']           = $computed_dims['ratio_str'];
		$config['print_sides']               = $print_sides;
		$config['preview_views']             = $preview_views;
		$config['include_wc_gallery_slides'] = $include_wc_gallery_slides;
		$config['preview_3d']                = self::normalize_preview_3d_config(
			isset( $config['preview_3d'] ) ? $config['preview_3d'] : ( isset( $defaults['preview_3d'] ) ? $defaults['preview_3d'] : array() )
		);

		// Compute per-side export metrics keyed by side ID
		$side_export_metrics = array();
		foreach ( $print_sides as $side ) {
			$side_export_metrics[ $side['id'] ] = self::compute_side_export_metrics( $config, $side['id'] );
		}
		$config['side_export_metrics'] = $side_export_metrics;

		$cumulative_dims                  = isset( $side_export_metrics[ $default_side_id ] )
			? $side_export_metrics[ $default_side_id ]
			: self::compute_cumulative_design_area( $config );
		$config['cumulative_design_area'] = $cumulative_dims;

		// The actual print-ready file dimensions are governed by the cumulative design area
		$config['print_width_px']        = $cumulative_dims['width_px'];
		$config['print_height_px']       = $cumulative_dims['height_px'];
		$config['crop_print_width']      = $cumulative_dims['print_real_width'];
		$config['crop_print_height']     = $cumulative_dims['print_real_height'];
		$config['crop_aspect_ratio']     = $cumulative_dims['aspect_ratio'];
		$config['crop_ratio_str']        = $cumulative_dims['ratio_str'];
		$config['crop_simplified_ratio'] = $cumulative_dims['simplified_ratio'];

		if ( $compile_scene_graph ) {
			$config['icons']        = IconSetRegistry::get_mushroom_icons();
			$config['fonts']        = FontRegistry::get_fonts();
			$config['color_sets']   = ColorPaletteRegistry::get_color_sets();
			$config['solid_colors'] = ColorPaletteRegistry::get_solid_swatches();
			$config['perso_visual'] = self::compile_scene_graph( $config );
		} else {
			$config['perso_visual'] = array();
		}

		if ( $cache_key > 0 ) {
			self::$product_config_cache[ $bucket_key ] = $config;
		}

		return $config;
	}

	/**
	 * Normalize and validate printable sides (`print_sides`) array.
	 *
	 * @param mixed                $raw_sides     Raw sides array or JSON string.
	 * @param array<string, mixed> $fallback_dims Fallback physical dimensions for synthesized/missing fields.
	 * @return array<int, array<string, mixed>>
	 */
	public static function normalize_print_sides( $raw_sides, array $fallback_dims = array() ) {
		$fb_unit = ! empty( $fallback_dims['print_unit'] ) ? sanitize_key( $fallback_dims['print_unit'] ) : 'cm';
		if ( ! in_array( $fb_unit, array( 'cm', 'mm', 'in' ), true ) ) {
			$fb_unit = 'cm';
		}
		$fb_w = isset( $fallback_dims['print_real_width'] ) ? floatval( $fallback_dims['print_real_width'] ) : 30.0;
		if ( $fb_w <= 0 ) {
			$fb_w = 30.0;
		}
		$fb_h = isset( $fallback_dims['print_real_height'] ) ? floatval( $fallback_dims['print_real_height'] ) : 40.0;
		if ( $fb_h <= 0 ) {
			$fb_h = 40.0;
		}
		$fb_dpi  = isset( $fallback_dims['dpi'] ) ? max( 72, min( 1200, intval( $fallback_dims['dpi'] ) ) ) : 300;
		$fb_type = ! empty( $fallback_dims['product_type'] ) ? sanitize_key( $fallback_dims['product_type'] ) : 'garment';
		if ( ! in_array( $fb_type, array( 'garment', 'flat_object' ), true ) ) {
			$fb_type = 'garment';
		}
		$fb_lock = ( 'flat_object' === $fb_type ) ? true : ( isset( $fallback_dims['lock_aspect_ratio'] ) ? (bool) $fallback_dims['lock_aspect_ratio'] : false );

		if ( is_string( $raw_sides ) ) {
			$decoded   = json_decode( $raw_sides, true );
			$raw_sides = is_array( $decoded ) ? $decoded : array();
		}

		$sides    = array();
		$used_ids = array();

		if ( is_array( $raw_sides ) ) {
			$idx = 0;
			foreach ( $raw_sides as $raw_side ) {
				if ( ! is_array( $raw_side ) ) {
					continue;
				}
				$sid = ! empty( $raw_side['id'] ) ? sanitize_key( $raw_side['id'] ) : ( 0 === $idx ? 'front' : 'side_' . ( $idx + 1 ) );
				if ( '' === $sid ) {
					$sid = ( 0 === $idx ) ? 'front' : 'side_' . ( $idx + 1 );
				}
				$base_sid = $sid;
				$suffix   = 2;
				while ( isset( $used_ids[ $sid ] ) ) {
					$sid = $base_sid . '_' . $suffix;
					$suffix++;
				}
				$used_ids[ $sid ] = true;

				$default_label = ( 'front' === $sid )
					? 'Recto'
					: ( ( 'back' === $sid ) ? __( 'Verso (Dos)', 'mr-tee-editor' ) : ucfirst( str_replace( array( '_', '-' ), ' ', $sid ) ) );
				$label         = ( isset( $raw_side['label'] ) && '' !== trim( (string) $raw_side['label'] ) )
					? sanitize_text_field( $raw_side['label'] )
					: $default_label;

				$s_unit = ! empty( $raw_side['print_unit'] ) ? sanitize_key( $raw_side['print_unit'] ) : $fb_unit;
				if ( ! in_array( $s_unit, array( 'cm', 'mm', 'in' ), true ) ) {
					$s_unit = $fb_unit;
				}
				$s_w = isset( $raw_side['print_real_width'] ) ? floatval( $raw_side['print_real_width'] ) : $fb_w;
				if ( $s_w <= 0 ) {
					$s_w = $fb_w;
				}
				$s_h = isset( $raw_side['print_real_height'] ) ? floatval( $raw_side['print_real_height'] ) : $fb_h;
				if ( $s_h <= 0 ) {
					$s_h = $fb_h;
				}
				$s_dpi  = isset( $raw_side['dpi'] ) ? max( 72, min( 1200, intval( $raw_side['dpi'] ) ) ) : $fb_dpi;
				$s_type = ! empty( $raw_side['product_type'] ) ? sanitize_key( $raw_side['product_type'] ) : $fb_type;
				if ( ! in_array( $s_type, array( 'garment', 'flat_object' ), true ) ) {
					$s_type = $fb_type;
				}
				$s_lock = ( 'flat_object' === $s_type )
					? true
					: ( isset( $raw_side['lock_aspect_ratio'] ) ? (bool) $raw_side['lock_aspect_ratio'] : $fb_lock );

				$sides[] = array(
					'id'                => $sid,
					'label'             => $label,
					'print_real_width'  => $s_w,
					'print_real_height' => $s_h,
					'print_unit'        => $s_unit,
					'dpi'               => $s_dpi,
					'product_type'      => $s_type,
					'lock_aspect_ratio' => $s_lock,
				);
				$idx++;
			}
		}

		if ( empty( $sides ) ) {
			$sides[] = array(
				'id'                => 'front',
				'label'             => 'Recto',
				'print_real_width'  => $fb_w,
				'print_real_height' => $fb_h,
				'print_unit'        => $fb_unit,
				'dpi'               => $fb_dpi,
				'product_type'      => $fb_type,
				'lock_aspect_ratio' => $fb_lock,
			);
		}

		return $sides;
	}

	/**
	 * Normalize and validate preview views (`preview_views`) array.
	 *
	 * @param mixed                             $raw_views    Raw views array or JSON string.
	 * @param array<int, array<string, mixed>>  $print_sides  Normalized printable sides.
	 * @param int                               $thumb_id     Product featured image attachment ID.
	 * @param string                            $featured_url Product featured image URL.
	 * @return array<int, array<string, mixed>>
	 */
	public static function normalize_preview_views( $raw_views, array $print_sides, $thumb_id = 0, $featured_url = '' ) {
		if ( is_string( $raw_views ) ) {
			$decoded   = json_decode( $raw_views, true );
			$raw_views = is_array( $decoded ) ? $decoded : array();
		}

		$valid_side_ids  = ! empty( $print_sides ) ? array_column( $print_sides, 'id' ) : array( 'front' );
		$default_side_id = ! empty( $valid_side_ids[0] ) ? $valid_side_ids[0] : 'front';
		$side_labels_map = array();
		foreach ( $print_sides as $s ) {
			if ( is_array( $s ) && ! empty( $s['id'] ) ) {
				$side_labels_map[ $s['id'] ] = ! empty( $s['label'] ) ? (string) $s['label'] : ucfirst( (string) $s['id'] );
			}
		}

		$allowed_roles  = array( 'full', 'closeup', 'detail' );
		$allowed_blends = array( 'normal', 'multiply', 'soft_ink' );
		$thumb_id       = (int) $thumb_id;
		$featured_url   = is_string( $featured_url ) ? self::normalize_url_scheme( $featured_url ) : '';

		$views          = array();
		$used_ids       = array();
		$views_per_side = array();

		if ( is_array( $raw_views ) ) {
			$idx = 0;
			foreach ( $raw_views as $raw_view ) {
				if ( ! is_array( $raw_view ) ) {
					continue;
				}
				$vid = ! empty( $raw_view['id'] ) ? sanitize_key( $raw_view['id'] ) : 'view_' . ( $idx + 1 );
				if ( '' === $vid ) {
					$vid = 'view_' . ( $idx + 1 );
				}
				$base_vid = $vid;
				$suffix   = 2;
				while ( isset( $used_ids[ $vid ] ) ) {
					$vid = $base_vid . '_' . $suffix;
					$suffix++;
				}
				$used_ids[ $vid ] = true;

				$v_label = ( isset( $raw_view['label'] ) && '' !== trim( (string) $raw_view['label'] ) )
					? sanitize_text_field( $raw_view['label'] )
					: ( 0 === $idx ? __( 'Aperçu', 'mr-tee-editor' ) : sprintf( __( 'Aperçu %d', 'mr-tee-editor' ), $idx + 1 ) );

				$v_side = ! empty( $raw_view['side_id'] ) ? sanitize_key( $raw_view['side_id'] ) : $default_side_id;
				if ( ! in_array( $v_side, $valid_side_ids, true ) ) {
					$v_side = $default_side_id;
				}

				$v_role = ! empty( $raw_view['view_role'] ) ? sanitize_key( $raw_view['view_role'] ) : 'full';
				if ( ! in_array( $v_role, $allowed_roles, true ) ) {
					$v_role = 'full';
				}

				$v_blend = ! empty( $raw_view['blend_mode'] ) ? sanitize_key( $raw_view['blend_mode'] ) : 'normal';
				if ( ! in_array( $v_blend, $allowed_blends, true ) ) {
					$v_blend = 'normal';
				}

				$v_img_id  = isset( $raw_view['image_id'] ) ? absint( $raw_view['image_id'] ) : 0;
				$v_img_url = isset( $raw_view['image_url'] ) ? esc_url_raw( trim( (string) $raw_view['image_url'] ) ) : '';

				if ( $v_img_id > 0 && '' === $v_img_url && function_exists( 'wp_get_attachment_image_url' ) ) {
					$resolved  = wp_get_attachment_image_url( $v_img_id, 'large' ) ?: wp_get_attachment_image_url( $v_img_id, 'full' );
					$v_img_url = is_string( $resolved ) ? esc_url_raw( $resolved ) : '';
				}

				// Only fall back to the product featured image on the primary ('front') side's first view.
				// Never silently assign the front featured image to empty 'back' or custom side views.
				$is_primary_first_view = ( $v_side === $default_side_id && empty( $views_per_side[ $v_side ] ) );
				if ( 0 === $v_img_id && '' === $v_img_url && $is_primary_first_view ) {
					$v_img_id  = $thumb_id;
					$v_img_url = $featured_url;
				}
				$v_img_url = self::normalize_url_scheme( $v_img_url );

				$v_cart = ! empty( $raw_view['is_cart_preview'] );

				$views[]                   = array(
					'id'              => $vid,
					'label'           => $v_label,
					'side_id'         => $v_side,
					'view_role'       => $v_role,
					'image_id'        => $v_img_id,
					'image_url'       => $v_img_url,
					'blend_mode'      => $v_blend,
					'is_cart_preview' => $v_cart,
				);
				$views_per_side[ $v_side ] = ( isset( $views_per_side[ $v_side ] ) ? $views_per_side[ $v_side ] : 0 ) + 1;
				$idx++;
			}
		}

		// Guarantee every side in $print_sides has at least one view (never orphaned sides).
		foreach ( $valid_side_ids as $sid ) {
			if ( ! empty( $views_per_side[ $sid ] ) ) {
				continue;
			}
			$is_primary_side = ( $sid === $default_side_id );
			$base_vid        = $is_primary_side ? 'view_1' : 'view_' . $sid;
			$vid             = $base_vid;
			$suffix          = 2;
			while ( isset( $used_ids[ $vid ] ) ) {
				$vid = $base_vid . '_' . $suffix;
				$suffix++;
			}
			$used_ids[ $vid ]       = true;
			$views_per_side[ $sid ] = 1;

			$side_lbl = isset( $side_labels_map[ $sid ] ) ? $side_labels_map[ $sid ] : ucfirst( $sid );
			$views[]  = array(
				'id'              => $vid,
				'label'           => $is_primary_side ? __( 'Aperçu', 'mr-tee-editor' ) : $side_lbl,
				'side_id'         => $sid,
				'view_role'       => 'full',
				'image_id'        => $is_primary_side ? $thumb_id : 0,
				'image_url'       => $is_primary_side ? $featured_url : '',
				'blend_mode'      => 'normal',
				'is_cart_preview' => true,
			);
		}

		// Ensure at least one view per active side (or first view overall) has is_cart_preview => true if none marked
		$has_any_cart_preview = false;
		foreach ( $views as $v ) {
			if ( ! empty( $v['is_cart_preview'] ) ) {
				$has_any_cart_preview = true;
				break;
			}
		}
		if ( ! $has_any_cart_preview ) {
			$marked_any = false;
			foreach ( $valid_side_ids as $sid ) {
				$ref_idx = self::find_side_reference_view_index( $views, $sid );
				if ( null !== $ref_idx ) {
					$views[ $ref_idx ]['is_cart_preview'] = true;
					$marked_any                           = true;
				}
			}
			if ( ! $marked_any && isset( $views[0] ) ) {
				$views[0]['is_cart_preview'] = true;
			}
		}

		return $views;
	}

	/**
	 * Find the index of the reference view for a given printable side (`full` view preferred, else first view of that side).
	 *
	 * @param array<int, array<string, mixed>> $preview_views Normalized preview views.
	 * @param string                           $side_id       Printable side ID.
	 * @return int|null
	 */
	public static function find_side_reference_view_index( array $preview_views, $side_id ) {
		$first_for_side = null;
		foreach ( $preview_views as $idx => $view ) {
			if ( ! is_array( $view ) || empty( $view['side_id'] ) || $view['side_id'] !== $side_id ) {
				continue;
			}
			if ( isset( $view['view_role'] ) && 'full' === $view['view_role'] ) {
				return (int) $idx;
			}
			if ( null === $first_for_side ) {
				$first_for_side = (int) $idx;
			}
		}
		return $first_for_side;
	}

	/**
	 * Retrieve the reference view for a given printable side (`full` view preferred, else first view of that side).
	 *
	 * @param array<int, array<string, mixed>> $preview_views Normalized preview views.
	 * @param string                           $side_id       Printable side ID.
	 * @return array<string, mixed>|null
	 */
	public static function get_side_reference_view( array $preview_views, $side_id ) {
		$idx = self::find_side_reference_view_index( $preview_views, $side_id );
		return ( null !== $idx && isset( $preview_views[ $idx ] ) ) ? $preview_views[ $idx ] : null;
	}

	/**
	 * Normalize a field's per-view `placements` map for all preview views belonging to its `side_id`.
	 *
	 * @param mixed                            $raw_placements Raw placements map or JSON string.
	 * @param array<string, float>             $base_box       Default box coordinates `{box_left, box_top, box_width, box_height, box_rotate}`.
	 * @param array<int, array<string, mixed>> $preview_views  Normalized preview views.
	 * @param string                           $side_id        Field's printable side ID.
	 * @return array<string, array<string, float>>
	 */
	public static function normalize_field_placements( $raw_placements, array $base_box, array $preview_views, $side_id ) {
		if ( is_string( $raw_placements ) ) {
			$decoded        = json_decode( $raw_placements, true );
			$raw_placements = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $raw_placements ) ) {
			$raw_placements = array();
		}

		$clamp_box = function ( $l, $t, $w, $h, $r ) {
			$cw = max( 2.0, min( 100.0, floatval( $w ) ) );
			$ch = max( 2.0, min( 100.0, floatval( $h ) ) );
			$cl = max( 0.0, min( 100.0 - $cw, floatval( $l ) ) );
			$ct = max( 0.0, min( 100.0 - $ch, floatval( $t ) ) );
			$cr = max( -180.0, min( 180.0, floatval( $r ) ) );
			return array(
				'box_left'   => round( $cl, 2 ),
				'box_top'    => round( $ct, 2 ),
				'box_width'  => round( $cw, 2 ),
				'box_height' => round( $ch, 2 ),
				'box_rotate' => round( $cr, 2 ),
			);
		};

		$seed = $clamp_box(
			isset( $base_box['box_left'] ) ? floatval( $base_box['box_left'] ) : 30.0,
			isset( $base_box['box_top'] ) ? floatval( $base_box['box_top'] ) : 25.0,
			isset( $base_box['box_width'] ) ? floatval( $base_box['box_width'] ) : 40.0,
			isset( $base_box['box_height'] ) ? floatval( $base_box['box_height'] ) : 8.5,
			isset( $base_box['box_rotate'] ) ? floatval( $base_box['box_rotate'] ) : 0.0
		);

		$normalized = array();
		foreach ( $preview_views as $view ) {
			if ( ! is_array( $view ) || empty( $view['id'] ) || empty( $view['side_id'] ) || $view['side_id'] !== $side_id ) {
				continue;
			}
			$vid = (string) $view['id'];
			if ( isset( $raw_placements[ $vid ] ) && is_array( $raw_placements[ $vid ] ) ) {
				$p                  = $raw_placements[ $vid ];
				$normalized[ $vid ] = $clamp_box(
					isset( $p['box_left'] ) ? $p['box_left'] : $seed['box_left'],
					isset( $p['box_top'] ) ? $p['box_top'] : $seed['box_top'],
					isset( $p['box_width'] ) ? $p['box_width'] : $seed['box_width'],
					isset( $p['box_height'] ) ? $p['box_height'] : $seed['box_height'],
					isset( $p['box_rotate'] ) ? $p['box_rotate'] : $seed['box_rotate']
				);
			} else {
				$normalized[ $vid ] = $seed;
			}
		}

		return $normalized;
	}

	/**
	 * Compute print pixel dimensions and aspect ratio from real physical dimensions.
	 *
	 * @param float|int|string $width  Real width.
	 * @param float|int|string $height Real height.
	 * @param string           $unit   Unit ('cm', 'mm', 'in').
	 * @param int              $dpi    DPI resolution (e.g. 300).
	 * @return array{width_px: int, height_px: int, aspect_ratio: float, ratio_str: string}
	 */
	public static function compute_print_dimensions( $width, $height, $unit = 'cm', $dpi = 300 ) {
		$dpi   = max( 72, min( 1200, intval( $dpi ) ) );
		$w_val = floatval( $width );
		$h_val = floatval( $height );
		if ( $w_val <= 0 ) {
			$w_val = 30.0;
		}
		if ( $h_val <= 0 ) {
			$h_val = 40.0;
		}

		$unit = strtolower( trim( $unit ) );
		switch ( $unit ) {
			case 'mm':
				$w_in = $w_val / 25.4;
				$h_in = $h_val / 25.4;
				break;
			case 'in':
			case 'inch':
			case 'inches':
				$w_in = $w_val;
				$h_in = $h_val;
				break;
			case 'cm':
			default:
				$unit = 'cm';
				$w_in = $w_val / 2.54;
				$h_in = $h_val / 2.54;
				break;
		}

		$px_w  = (int) round( $w_in * $dpi );
		$px_h  = (int) round( $h_in * $dpi );
		$ratio = ( $h_val > 0 ) ? round( $w_val / $h_val, 4 ) : 1.0;

		return array(
			'width_px'         => $px_w,
			'height_px'        => $px_h,
			'aspect_ratio'     => $ratio,
			'ratio_str'        => sprintf( '%s:%s', round( $w_val, 1 ), round( $h_val, 1 ) ),
			'simplified_ratio' => self::calculate_simplified_ratio( $w_val, $h_val ),
		);
	}

	/**
	 * Calculate simplified integer aspect ratio (e.g., 17:11, 3:2, 40:19, 1:1, 3:4).
	 *
	 * @param float $w Width.
	 * @param float $h Height.
	 * @return string Simplified ratio string.
	 */
	public static function calculate_simplified_ratio( $w, $h ) {
		$w = floatval( $w );
		$h = floatval( $h );
		if ( $w <= 0 || $h <= 0 ) {
			return '1:1';
		}

		$ratio = $w / $h;

		// A4 ISO standard ratio (~1:1.414 or ~0.707:1)
		if ( abs( $ratio - ( 21.0 / 29.7 ) ) < 0.015 ) {
			return '1:1.414 (1:√2)';
		}
		if ( abs( $ratio - ( 29.7 / 21.0 ) ) < 0.015 ) {
			return '1.414:1 (√2:1)';
		}

		// Scale decimal to integer (handling tenths, e.g. 8.5 -> 85, 5.5 -> 55)
		$factor = 10;
		$int_w  = max( 1, (int) round( $w * $factor ) );
		$int_h  = max( 1, (int) round( $h * $factor ) );

		// Greatest common divisor (GCD)
		$a = max( 1, $int_w );
		$b = max( 1, $int_h );
		while ( $b !== 0 ) {
			$t = $b;
			$b = $a % $b;
			$a = $t;
		}
		$gcd = max( 1, $a );

		$num_w = $int_w / $gcd;
		$num_h = $int_h / $gcd;

		if ( $num_w > 100 || $num_h > 100 ) {
			return sprintf( '%s:1', round( $ratio, 2 ) );
		}

		return sprintf( '%d:%d', $num_w, $num_h );
	}

	/**
	 * Compute cumulative design area bounding box for print export.
	 *
	 * Encloses all active multi-rectangle fields into a single tight bounding box.
	 * Calculates real physical dimensions (e.g. 3 × 4 cm) relative to the product image reference size (e.g. 12 × 20 cm)
	 * and derives the 300 DPI pixel dimensions for the final print-ready output.
	 *
	 * When `product_type === 'flat_object'`, `repeater.enabled` is true, or `vector_clipart.path` is present,
	 * returns full platen dimensions so repeater icons/clipart are never cropped off.
	 *
	 * @param array $config Product configuration.
	 * @return array{
	 *     box_x_min: float, box_y_min: float, box_x_max: float, box_y_max: float,
	 *     span_w_pct: float, span_h_pct: float,
	 *     print_real_width: float, print_real_height: float,
	 *     width_px: int, height_px: int,
	 *     aspect_ratio: float, ratio_str: string, simplified_ratio: string
	 * }
	 */
	public static function compute_cumulative_design_area( $config ) {
		$prod_type    = isset( $config['product_type'] ) ? $config['product_type'] : 'garment';
		$real_w       = isset( $config['print_real_width'] ) ? floatval( $config['print_real_width'] ) : 30.0;
		$real_h       = isset( $config['print_real_height'] ) ? floatval( $config['print_real_height'] ) : 40.0;
		$unit         = ! empty( $config['print_unit'] ) ? $config['print_unit'] : 'cm';
		$dpi          = isset( $config['dpi'] ) ? max( 72, intval( $config['dpi'] ) ) : 300;
		$has_repeater = ! empty( $config['repeater'] ) && is_array( $config['repeater'] ) && ! empty( $config['repeater']['enabled'] );
		$has_clipart  = ! empty( $config['vector_clipart'] ) && is_array( $config['vector_clipart'] ) && ! empty( $config['vector_clipart']['path'] );

		if ( 'flat_object' === $prod_type || $has_repeater || $has_clipart ) {
			$dims = self::compute_print_dimensions( $real_w, $real_h, $unit, $dpi );
			return array_merge( $dims, array(
				'box_x_min'         => 0.0,
				'box_y_min'         => 0.0,
				'box_x_max'         => 100.0,
				'box_y_max'         => 100.0,
				'span_w_pct'        => 100.0,
				'span_h_pct'        => 100.0,
				'print_real_width'  => $real_w,
				'print_real_height' => $real_h,
			) );
		}

		$boxes = array();
		if ( ! empty( $config['text_lines'] ) && is_array( $config['text_lines'] ) ) {
			foreach ( $config['text_lines'] as $line ) {
				if ( isset( $line['box_left'] ) && isset( $line['box_width'] ) ) {
					$boxes[] = array(
						'l' => floatval( $line['box_left'] ),
						't' => isset( $line['box_top'] ) ? floatval( $line['box_top'] ) : 0.0,
						'w' => floatval( $line['box_width'] ),
						'h' => isset( $line['box_height'] ) ? floatval( $line['box_height'] ) : 10.0,
						'r' => isset( $line['box_rotate'] ) ? floatval( $line['box_rotate'] ) : 0.0,
					);
				}
			}
		}

		if ( empty( $boxes ) ) {
			$bl = isset( $config['box_left'] ) ? floatval( $config['box_left'] ) : 28.0;
			$bt = isset( $config['box_top'] ) ? floatval( $config['box_top'] ) : 28.0;
			$bw = isset( $config['box_width'] ) ? floatval( $config['box_width'] ) : 44.0;
			$bh = isset( $config['box_height'] ) ? floatval( $config['box_height'] ) : 48.0;
			$boxes[] = array( 'l' => $bl, 't' => $bt, 'w' => $bw, 'h' => $bh, 'r' => 0.0 );
		}

		$x_min = 100.0;
		$y_min = 100.0;
		$x_max = 0.0;
		$y_max = 0.0;

		$ref_ratio = ( $real_w > 0 && $real_h > 0 ) ? ( $real_w / $real_h ) : 1.0;

		foreach ( $boxes as $b ) {
			$rot = isset( $b['r'] ) ? floatval( $b['r'] ) : 0.0;
			if ( 0.0 !== $rot ) {
				$rad    = deg2rad( $rot );
				$cos    = abs( cos( $rad ) );
				$sin    = abs( sin( $rad ) );
				$half_w = ( $b['w'] * $cos + ( $b['h'] / $ref_ratio ) * $sin ) / 2.0;
				$half_h = ( ( $b['w'] * $ref_ratio ) * $sin + $b['h'] * $cos ) / 2.0;
				$cx     = $b['l'] + ( $b['w'] / 2.0 );
				$cy     = $b['t'] + ( $b['h'] / 2.0 );

				$x_min = min( $x_min, $cx - $half_w );
				$y_min = min( $y_min, $cy - $half_h );
				$x_max = max( $x_max, $cx + $half_w );
				$y_max = max( $y_max, $cy + $half_h );
			} else {
				$x_min = min( $x_min, $b['l'] );
				$y_min = min( $y_min, $b['t'] );
				$x_max = max( $x_max, $b['l'] + $b['w'] );
				$y_max = max( $y_max, $b['t'] + $b['h'] );
			}
		}

		// Clamp bounding box coordinates strictly to [0, 100].
		$x_min = max( 0.0, min( 100.0, $x_min ) );
		$y_min = max( 0.0, min( 100.0, $y_min ) );
		$x_max = max( 0.0, min( 100.0, $x_max ) );
		$y_max = max( 0.0, min( 100.0, $y_max ) );

		$span_w = max( 1.0, $x_max - $x_min );
		$span_h = max( 1.0, $y_max - $y_min );

		// Physical dimensions of the cumulative design area
		$print_w = round( ( $span_w / 100.0 ) * $real_w, 2 );
		$print_h = round( ( $span_h / 100.0 ) * $real_h, 2 );

		$dims = self::compute_print_dimensions( $print_w, $print_h, $unit, $dpi );

		return array_merge( $dims, array(
			'box_x_min'         => round( $x_min, 2 ),
			'box_y_min'         => round( $y_min, 2 ),
			'box_x_max'         => round( $x_max, 2 ),
			'box_y_max'         => round( $y_max, 2 ),
			'span_w_pct'        => round( $span_w, 2 ),
			'span_h_pct'        => round( $span_h, 2 ),
			'print_real_width'  => $print_w,
			'print_real_height' => $print_h,
		) );
	}

	/**
	 * Compute cumulative bounding box & physical/300-DPI export metrics for a specific printable side.
	 *
	 * Uses the side's own physical dimensions (`print_real_width`, `print_real_height`, `print_unit`, `dpi`, `product_type`)
	 * and its reference preview view's field placements (`full` view preferred, else first view of that side).
	 * Falls back cleanly to `compute_cumulative_design_area()` for legacy single-side configs.
	 *
	 * @param array<string, mixed> $config  Normalized product configuration.
	 * @param string               $side_id Printable side ID (default 'front').
	 * @return array<string, mixed>
	 */
	public static function compute_side_export_metrics( array $config, $side_id = 'front' ) {
		$print_sides = ( ! empty( $config['print_sides'] ) && is_array( $config['print_sides'] ) ) ? $config['print_sides'] : array();
		if ( empty( $print_sides ) ) {
			$fallback = self::compute_cumulative_design_area( $config );
			return array_merge(
				$fallback,
				array(
					'side_id'             => sanitize_key( $side_id ) ?: 'front',
					'side_label'          => 'Recto',
					'reference_view_id'   => '',
					'field_count'         => ( ! empty( $config['text_lines'] ) && is_array( $config['text_lines'] ) ) ? count( $config['text_lines'] ) : 0,
					'print_unit'          => ! empty( $config['print_unit'] ) ? $config['print_unit'] : 'cm',
					'dpi'                 => isset( $config['dpi'] ) ? max( 72, intval( $config['dpi'] ) ) : 300,
					'product_type'        => ! empty( $config['product_type'] ) ? $config['product_type'] : 'garment',
					'surface_real_width'  => isset( $config['print_real_width'] ) ? floatval( $config['print_real_width'] ) : 30.0,
					'surface_real_height' => isset( $config['print_real_height'] ) ? floatval( $config['print_real_height'] ) : 40.0,
				)
			);
		}

		$target_side_id  = sanitize_key( $side_id );
		$default_side    = $print_sides[0];
		$default_side_id = ! empty( $default_side['id'] ) ? sanitize_key( $default_side['id'] ) : 'front';
		$matched_side    = null;

		foreach ( $print_sides as $s ) {
			if ( is_array( $s ) && ! empty( $s['id'] ) && sanitize_key( $s['id'] ) === $target_side_id ) {
				$matched_side = $s;
				break;
			}
		}
		if ( null === $matched_side ) {
			$matched_side = $default_side;
		}

		$resolved_side_id = ! empty( $matched_side['id'] ) ? sanitize_key( $matched_side['id'] ) : $default_side_id;
		$preview_views    = ( ! empty( $config['preview_views'] ) && is_array( $config['preview_views'] ) ) ? $config['preview_views'] : array();
		$ref_view         = self::get_side_reference_view( $preview_views, $resolved_side_id );
		$ref_view_id      = ( $ref_view && ! empty( $ref_view['id'] ) ) ? (string) $ref_view['id'] : '';

		$side_lines = array();
		if ( ! empty( $config['text_lines'] ) && is_array( $config['text_lines'] ) ) {
			foreach ( $config['text_lines'] as $line ) {
				if ( ! is_array( $line ) ) {
					continue;
				}
				$line_side = ! empty( $line['side_id'] ) ? sanitize_key( $line['side_id'] ) : $default_side_id;
				if ( $line_side !== $resolved_side_id ) {
					continue;
				}

				$box = array(
					'box_left'   => isset( $line['box_left'] ) ? floatval( $line['box_left'] ) : 30.0,
					'box_top'    => isset( $line['box_top'] ) ? floatval( $line['box_top'] ) : 25.0,
					'box_width'  => isset( $line['box_width'] ) ? floatval( $line['box_width'] ) : 40.0,
					'box_height' => isset( $line['box_height'] ) ? floatval( $line['box_height'] ) : 10.0,
					'box_rotate' => isset( $line['box_rotate'] ) ? floatval( $line['box_rotate'] ) : 0.0,
				);

				if ( '' !== $ref_view_id && ! empty( $line['placements'][ $ref_view_id ] ) && is_array( $line['placements'][ $ref_view_id ] ) ) {
					$rp = $line['placements'][ $ref_view_id ];
					if ( isset( $rp['box_left'] ) ) {
						$box['box_left'] = floatval( $rp['box_left'] );
					}
					if ( isset( $rp['box_top'] ) ) {
						$box['box_top'] = floatval( $rp['box_top'] );
					}
					if ( isset( $rp['box_width'] ) ) {
						$box['box_width'] = floatval( $rp['box_width'] );
					}
					if ( isset( $rp['box_height'] ) ) {
						$box['box_height'] = floatval( $rp['box_height'] );
					}
					if ( isset( $rp['box_rotate'] ) ) {
						$box['box_rotate'] = floatval( $rp['box_rotate'] );
					}
				}

				$side_lines[] = $box;
			}
		}

		$side_prod_type = ! empty( $matched_side['product_type'] ) ? $matched_side['product_type'] : ( ! empty( $config['product_type'] ) ? $config['product_type'] : 'garment' );
		$side_real_w    = isset( $matched_side['print_real_width'] ) ? floatval( $matched_side['print_real_width'] ) : ( isset( $config['print_real_width'] ) ? floatval( $config['print_real_width'] ) : 30.0 );
		$side_real_h    = isset( $matched_side['print_real_height'] ) ? floatval( $matched_side['print_real_height'] ) : ( isset( $config['print_real_height'] ) ? floatval( $config['print_real_height'] ) : 40.0 );
		$side_unit      = ! empty( $matched_side['print_unit'] ) ? $matched_side['print_unit'] : ( ! empty( $config['print_unit'] ) ? $config['print_unit'] : 'cm' );
		$side_dpi       = isset( $matched_side['dpi'] ) ? max( 72, intval( $matched_side['dpi'] ) ) : ( isset( $config['dpi'] ) ? max( 72, intval( $config['dpi'] ) ) : 300 );

		$side_config = array(
			'product_type'      => $side_prod_type,
			'print_real_width'  => $side_real_w,
			'print_real_height' => $side_real_h,
			'print_unit'        => $side_unit,
			'dpi'               => $side_dpi,
			'box_left'          => isset( $config['box_left'] ) ? floatval( $config['box_left'] ) : 28.0,
			'box_top'           => isset( $config['box_top'] ) ? floatval( $config['box_top'] ) : 28.0,
			'box_width'         => isset( $config['box_width'] ) ? floatval( $config['box_width'] ) : 44.0,
			'box_height'        => isset( $config['box_height'] ) ? floatval( $config['box_height'] ) : 48.0,
			'text_lines'        => $side_lines,
		);

		if ( $resolved_side_id === $default_side_id ) {
			if ( ! empty( $config['repeater'] ) && is_array( $config['repeater'] ) ) {
				$side_config['repeater'] = $config['repeater'];
			}
			if ( ! empty( $config['vector_clipart'] ) && is_array( $config['vector_clipart'] ) ) {
				$side_config['vector_clipart'] = $config['vector_clipart'];
			}
		}

		$metrics = self::compute_cumulative_design_area( $side_config );

		return array_merge(
			$metrics,
			array(
				'side_id'             => $resolved_side_id,
				'side_label'          => ! empty( $matched_side['label'] ) ? (string) $matched_side['label'] : $resolved_side_id,
				'reference_view_id'   => $ref_view_id,
				'field_count'         => count( $side_lines ),
				'print_unit'          => $side_unit,
				'dpi'                 => $side_dpi,
				'product_type'        => $side_prod_type,
				'surface_real_width'  => $side_real_w,
				'surface_real_height' => $side_real_h,
			)
		);
	}

	/**
	 * Return catalog of pre-configured design presets.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_presets() {
		return array(
			'classic_custom_text' => array(
				'id'          => 'classic_custom_text',
				'name'        => 'Texte Personnalisé Classique (Simple & Universel)',
				'description' => '1 ligne de texte sur le recto avec sélection de police et de couleur (sans grille répéteur)',
			),
			'mug_3d_wrap' => array(
				'id'          => 'mug_3d_wrap',
				'name'        => '☕ Mug 330ml Personnalisé (Carte UV 20×9.5 cm + Aperçu 3D)',
				'description' => 'Surface wrap UV 20×9.5 cm verrouillée + aperçu 3D interactif rotatif activé automatiquement',
			),
			'super_mushroom_24987' => array(
				'id'          => 'super_mushroom_24987',
				'name'        => 'Super Mario & Champignons (T-Shirt 2 Rangées d\'Avatars)',
				'description' => 'Aperçu 2 rangées d\'avatars, polices fancy, auto-zoom et centrage dynamique',
			),
			'multicolor_embroidered_34225' => array(
				'id'          => 'multicolor_embroidered_34225',
				'name'        => 'Broderie Multicolore Casquette (Papa / Mum de prénoms)',
				'description' => 'Texte empilé brodé avec cycle de couleurs de fil pastel & pop (Bebas Neue brodé)',
			),
			'leopard_pattern_mask_24000' => array(
				'id'          => 'leopard_pattern_mask_24000',
				'name'        => 'Motif Léopard Découpé & Prénoms Cursifs (Sac XXL / Tote bag)',
				'description' => 'Masque SVG découpant un motif léopard dans le texte + prénoms cursifs dessous',
			),
			'vintage_date_names_34359' => array(
				'id'          => 'vintage_date_names_34359',
				'name'        => 'Vintage Maman Depuis Date & Liste d\'Enfants (Casquette & Mug)',
				'description' => 'Titre script calligraphie + année vintage + coeur vectoriel + prénoms et sélecteur de fil',
			),
		);
	}

	/**
	 * Compile a product configuration into the exact Monsieur TSHIRT `PersoVisual`
	 * scene-graph (`layers`, `references`, `perso_visual_cfg`, `area`).
	 *
	 * Matches Product #24987, #34225, #24000, #34835, #34359, #34455 with:
	 * - Multi-line and Single-line declarative text layers
	 * - SVG Texture Masking (`type: MASK`, Leopard pattern)
	 * - Vector Clipart (`type: PATH`, e.g. Heart divider)
	 * - `Ligne 1` & `Ligne 2` 2-row avatar layout when repeater is enabled
	 * - `GROUP_REFS`, `VISIBILITY`, `TEXT`, `COLOR_SET`, and `IMAGE` references
	 *
	 * @param array<string, mixed> $config Normalized product configuration.
	 * @return array<string, mixed>
	 */
	public static function compile_scene_graph( array $config ) {
		$fonts           = FontRegistry::get_fonts();
		$color_sets      = ColorPaletteRegistry::get_color_sets();
		$icons           = IconSetRegistry::get_mushroom_icons();
		$rep             = isset( $config['repeater'] ) ? $config['repeater'] : array( 'enabled' => false );
		$def_count       = isset( $rep['default_count'] ) ? intval( $rep['default_count'] ) : 2;
		$max_items       = isset( $rep['max_items'] ) ? intval( $rep['max_items'] ) : 6;
		$print_sides     = ( ! empty( $config['print_sides'] ) && is_array( $config['print_sides'] ) ) ? $config['print_sides'] : array();
		$default_side_id = ! empty( $print_sides[0]['id'] ) ? sanitize_key( $print_sides[0]['id'] ) : 'front';

		$layers     = array();
		$references = array();

		// 1. Build Primary Field Layers & References (Text & Image fields)
		$created_color_refs = array();
		foreach ( $config['text_lines'] as $idx => $line ) {
			$line_num      = $idx + 1;
			$field_type    = self::normalize_field_type( isset( $line['field_type'] ) ? $line['field_type'] : 'text' );
			$is_image_like = self::is_image_field_type( $field_type );
			$is_ai_image   = ( 'ai_image' === $field_type );
			$box_w         = isset( $line['box_width'] ) ? floatval( $line['box_width'] ) : ( isset( $line['max_width'] ) ? floatval( $line['max_width'] ) : 40.0 );
			$box_h         = isset( $line['box_height'] ) ? floatval( $line['box_height'] ) : ( isset( $line['font_size'] ) ? floatval( $line['font_size'] ) * 1.5 : 8.5 );
			$box_l         = isset( $line['box_left'] ) ? floatval( $line['box_left'] ) : ( 50.0 - ( $box_w / 2.0 ) );
			$box_t         = isset( $line['box_top'] ) ? floatval( $line['box_top'] ) : ( isset( $line['y_pct'] ) ? floatval( $line['y_pct'] ) - ( $box_h / 2.0 ) : 30.0 );
			$box_r         = isset( $line['box_rotate'] ) ? floatval( $line['box_rotate'] ) : 0.0;
			$side_id       = ! empty( $line['side_id'] ) ? sanitize_key( $line['side_id'] ) : $default_side_id;
			$placements    = ( ! empty( $line['placements'] ) && is_array( $line['placements'] ) ) ? $line['placements'] : array();

			if ( $is_image_like ) {
				$img_ref_id      = ! empty( $line['ref_id'] ) ? $line['ref_id'] : ( ( $is_ai_image ? 'id-ref-ai-image-line-' : 'id-ref-image-line-' ) . $line_num );
				$default_img_url = ! empty( $line['default_image'] ) ? $line['default_image'] : '';
				$preview_img_url = ! empty( $line['default_image_preview'] ) ? $line['default_image_preview'] : '';
				$has_preview_url = ( '' !== $preview_img_url && $preview_img_url !== $default_img_url );
				$image_fit       = ( isset( $line['image_fit'] ) && 'cover' === $line['image_fit'] ) ? 'cover' : 'contain';

				$image_ref = array(
					'id'               => $img_ref_id,
					'type'             => 'IMAGE',
					'name'             => $line['label'],
					'sideId'           => $side_id,
					'url'              => $default_img_url,
					'defaultUrl'       => $default_img_url,
					'imageFit'         => $image_fit,
					'editable'         => $is_ai_image ? true : ( ! isset( $line['allow_image_upload'] ) || ! empty( $line['allow_image_upload'] ) ),
					'isFieldImage'     => true,
					'isAiImage'        => $is_ai_image,
					'customProperties' => array(
						array( 'key' => 'edited',   'value' => false ),
						array( 'key' => 'warning',  'value' => ! empty( $line['warning_unedited'] ) ),
						array( 'key' => 'fileName', 'value' => '' ),
					),
				);
				if ( $has_preview_url ) {
					$image_ref['previewUrl'] = $preview_img_url;
				}
				$references[] = $image_ref;

				$image_layer = array(
					'type'         => 'IMAGE',
					'id'           => ! empty( $line['id'] ) ? $line['id'] : 'line_' . $line_num,
					'name'         => $line['label'],
					'reference'    => $img_ref_id,
					'side_id'      => $side_id,
					'placements'   => $placements,
					'isFieldImage' => true,
					'url'          => $default_img_url,
					'imageFit'     => $image_fit,
					'x'            => $box_l,
					'y'            => $box_t,
					'width'        => $box_w,
					'height'       => $box_h,
					'box_left'     => $box_l,
					'box_top'      => $box_t,
					'box_width'    => $box_w,
					'box_height'   => $box_h,
					'box_rotate'   => $box_r,
					'rotate'       => $box_r,
				);
				if ( $has_preview_url ) {
					$image_layer['previewUrl'] = $preview_img_url;
				}

				$layers[] = array(
					'type'    => 'GROUP',
					'name'    => $line['label'],
					'side_id' => $side_id,
					'items'   => array( $image_layer ),
				);
				continue;
			}

			$text_ref_id  = ! empty( $line['ref_id'] ) ? $line['ref_id'] : 'id-ref-text-line-' . $line_num;
			$color_ref_id = ! empty( $line['color_ref_id'] ) ? $line['color_ref_id'] : 'id-ref-color-line-' . $line_num;
			$font_id      = isset( $line['font'] ) ? $line['font'] : array_key_first( $fonts );
			$font_def     = isset( $fonts[ $font_id ] ) ? $fonts[ $font_id ] : FontRegistry::get_font( $font_id );
			$color_mode   = isset( $line['color_mode'] ) ? $line['color_mode'] : 'multi';

			$font_stroke_w   = isset( $font_def['stroke_width'] ) ? floatval( $font_def['stroke_width'] ) : 0.0;
			$font_stroke_hex = isset( $font_def['stroke'] ) ? (string) $font_def['stroke'] : 'transparent';
			$font_palette    = ( ! empty( $font_def['palette'] ) && is_array( $font_def['palette'] ) ) ? array_values( $font_def['palette'] ) : array();
			$line_cset_id    = ! empty( $line['color_set_id'] ) ? (string) $line['color_set_id'] : '';
			if ( empty( $font_palette ) && '' !== $line_cset_id && isset( $color_sets[ $line_cset_id ]['colors'] ) && is_array( $color_sets[ $line_cset_id ]['colors'] ) ) {
				$cset_colors  = $color_sets[ $line_cset_id ]['colors'];
				$font_palette = array_values( array_filter( array_keys( $cset_colors ), function ( $k ) { return is_string( $k ) && 0 === strpos( $k, '#' ); } ) );
				if ( empty( $font_palette ) ) {
					$font_palette = array_values( array_filter( $cset_colors, function ( $v ) { return is_string( $v ) && 0 === strpos( $v, '#' ); } ) );
				}
			} elseif ( count( $font_palette ) <= 1 && 'multi' === $color_mode && '' !== $line_cset_id && ! empty( $color_sets[ $line_cset_id ]['multiple'] ) && ! empty( $color_sets[ $line_cset_id ]['colors'] ) ) {
				$font_palette = array_values( $color_sets[ $line_cset_id ]['colors'] );
			}
			$has_multi_palette = ! empty( $font_def['multi_color'] ) || count( $font_palette ) > 1;
			$outside_only      = ! isset( $font_def['outside_only'] ) || ! empty( $font_def['outside_only'] );

			$references[] = array(
				'id'               => $text_ref_id,
				'type'             => 'TEXT',
				'name'             => $line['label'],
				'sideId'           => $side_id,
				'value'            => $line['default_text'],
				'editable'         => true,
				'multiLine'        => ! empty( $line['multiline'] ),
				'maxLines'         => ! empty( $line['multiline'] )
					? ( ! empty( $line['max_lines'] ) ? max( 2, intval( $line['max_lines'] ) ) : 3 )
					: 1,
				'lineHeight'       => isset( $line['line_height'] ) ? floatval( $line['line_height'] ) : 0.95,
				'maxCharsPerLine'  => ! empty( $line['max_chars'] ) ? intval( $line['max_chars'] ) : 40,
				'validCharacters'  => "^[a-zA-Z0-9À-ÿ\\s'&.!\\-\n]*$",
				'fontId'           => $font_id,
				'fontFamily'       => $font_def['family'],
				'letterSpacing'    => isset( $font_def['letter_spacing'] ) ? floatval( $font_def['letter_spacing'] ) : 0.05,
				'strokeWidth'      => $font_stroke_w,
				'strokeColor'      => $font_stroke_hex,
				'casing'           => isset( $line['casing'] ) ? $line['casing'] : ( ! empty( $font_def['uppercase'] ) ? 'UPPER' : 'ORIGINAL' ),
				'multiColor'       => $has_multi_palette,
				'allowFontPick'    => ! empty( $line['allow_font_pick'] ),
				'allowColorPick'   => ! empty( $line['allow_color_pick'] ),
				'colorRefId'       => $color_ref_id,
				'customProperties' => array(
					array( 'key' => 'edited',  'value' => false ),
					array( 'key' => 'warning', 'value' => ! empty( $line['warning_unedited'] ) ),
				),
			);

			if ( ! in_array( $color_ref_id, $created_color_refs, true ) ) {
				$references[] = array(
					'id'            => $color_ref_id,
					'type'          => 'COLOR_SET',
					'name'          => 'Couleur ' . $line['label'],
					'editable'      => ! empty( $line['allow_color_pick'] ),
					'colorMode'     => $color_mode,
					'colorHex'      => isset( $line['color_hex'] ) ? $line['color_hex'] : '#ffffff',
					'strokeHex'     => isset( $line['stroke_hex'] ) ? $line['stroke_hex'] : ( 'transparent' !== $font_stroke_hex ? $font_stroke_hex : '#000000' ),
					'palette'       => $font_palette,
					'outsideOnly'   => $outside_only,
					'strokeWidth'   => $font_stroke_w,
					'variationType' => 'LETTER',
				);
				$created_color_refs[] = $color_ref_id;
			}

			$center_x  = $box_l + ( $box_w / 2.0 );
			$center_y  = $box_t + ( $box_h / 2.0 );
			$font_size = isset( $line['font_size'] ) && floatval( $line['font_size'] ) > 0 ? floatval( $line['font_size'] ) : ( $box_h * 0.85 );

			$text_layer = array(
				'type'               => 'TEXT',
				'name'               => $line['label'],
				'reference'          => $text_ref_id,
				'colorReference'     => $color_ref_id,
				'side_id'            => $side_id,
				'placements'         => $placements,
				'fontId'             => $font_id,
				'fontFamily'         => $font_def['family'],
				'x'                  => $center_x,
				'y'                  => $center_y,
				'box_left'           => $box_l,
				'box_top'            => $box_t,
				'box_width'          => $box_w,
				'box_height'         => $box_h,
				'box_rotate'         => $box_r,
				'rotate'             => $box_r,
				'fontSize'           => $font_size,
				'maxWidth'           => $box_w * 0.95,
				'maxHeight'          => $box_h * 0.92,
				'textAnchor'         => 'middle',
				'textAnchorVertical' => 'middle',
				'multiLine'          => ! empty( $line['multiline'] ),
				'lineHeight'         => isset( $line['line_height'] ) ? floatval( $line['line_height'] ) : 0.95,
				'casing'             => isset( $line['casing'] ) ? $line['casing'] : ( ! empty( $font_def['uppercase'] ) ? 'UPPER' : 'ORIGINAL' ),
				'letterSpacing'      => isset( $font_def['letter_spacing'] ) ? floatval( $font_def['letter_spacing'] ) : 0.05,
				'stroke'             => array(
					'width'       => $font_stroke_w,
					'outsideOnly' => $outside_only,
					'color'       => $font_stroke_hex,
				),
				'multiColor'         => $has_multi_palette,
			);

			if ( ! empty( $line['is_masked'] ) ) {
				$layers[] = array(
					'type'       => 'MASK',
					'name'       => 'Masque ' . $line['label'],
					'side_id'    => $side_id,
					'placements' => $placements,
					'textureUrl' => ! empty( $line['texture_url'] ) ? $line['texture_url'] : MR_TEE_EDITOR_URL . 'assets/images/leopard-pattern.png',
					'x'          => $box_l,
					'y'          => $box_t,
					'width'      => $box_w,
					'height'     => $box_h,
					'box_left'   => $box_l,
					'box_top'    => $box_t,
					'box_width'  => $box_w,
					'box_height' => $box_h,
					'box_rotate' => $box_r,
					'items'      => array( $text_layer ),
				);
			} else {
				$layers[] = array(
					'type'    => 'GROUP',
					'name'    => $line['label'],
					'side_id' => $side_id,
					'items'   => array( $text_layer ),
				);
			}
		}

		// 1b. Build Vector Clipart Layer (e.g. Heart divider in #34455)
		if ( ! empty( $config['vector_clipart'] ) && is_array( $config['vector_clipart'] ) ) {
			$clip = $config['vector_clipart'];
			$layers[] = array(
				'type'           => 'PATH',
				'name'           => ! empty( $clip['name'] ) ? $clip['name'] : 'Clipart',
				'side_id'        => $default_side_id,
				'path'           => $clip['path'],
				'fill'           => array( 'color' => array( 'hex' => ! empty( $clip['color_hex'] ) ? $clip['color_hex'] : '#000000' ) ),
				'transform'      => isset( $clip['transform'] ) ? $clip['transform'] : '',
				'colorReference' => isset( $clip['color_ref_id'] ) ? $clip['color_ref_id'] : null,
				'y'              => isset( $clip['y_pct'] ) ? floatval( $clip['y_pct'] ) : 50.0,
			);
		}

		// 2. Build 2-Row Mushroom Repeater Layers (`Ligne 1` [1..3] and `Ligne 2` [4..6])
		$cfg_items = array();
		if ( ! empty( $rep['enabled'] ) ) {
			$rep         = wp_parse_args( $rep, self::get_default_repeater_config() );
			$item_label  = ! empty( $rep['item_label'] ) ? (string) $rep['item_label'] : __( 'Élément', 'mr-tee-editor' );
			$vis_row1_id = 'id-ref-vis-ligne-1';
			$vis_row2_id = 'id-ref-vis-ligne-2';

			$references[] = array(
				'id'       => $vis_row1_id,
				'type'     => 'VISIBILITY',
				'name'     => 'Visibilité Ligne 1',
				'editable' => false,
				'visible'  => $def_count >= 1,
			);
			$references[] = array(
				'id'       => $vis_row2_id,
				'type'     => 'VISIBILITY',
				'name'     => 'Visibilité Ligne 2',
				'editable' => false,
				'visible'  => $def_count >= 4,
			);

			$row1_items = array();
			$row2_items = array();
			$col_xs     = ! empty( $rep['col_x_centers'] ) ? $rep['col_x_centers'] : array( 30.0, 50.0, 70.0 );

			for ( $i = 0; $i < $max_items; $i++ ) {
				$item_num   = $i + 1;
				$row_index  = ( $i < 3 ) ? 1 : 2;
				$col_index  = $i % 3;
				$center_x   = isset( $col_xs[ $col_index ] ) ? floatval( $col_xs[ $col_index ] ) : ( 30.0 + $col_index * 20.0 );
				$icon_y     = ( 1 === $row_index ) ? floatval( $rep['row1_y_pct'] ) : floatval( $rep['row2_y_pct'] );
				$icon_w     = max( 1.0, floatval( $rep['icon_width'] ) );
				$icon_h     = max( 1.0, floatval( $rep['icon_height'] ) );
				$text_y     = ( 1 === $row_index )
					? ( isset( $rep['row1_text_y'] ) ? floatval( $rep['row1_text_y'] ) : round( $icon_y + ( $icon_h / 2.0 ) + 2.5, 3 ) )
					: ( isset( $rep['row2_text_y'] ) ? floatval( $rep['row2_text_y'] ) : round( $icon_y + ( $icon_h / 2.0 ) + 2.5, 3 ) );
				$name_size  = max( 1.5, floatval( $rep['name_size'] ) );
				$name_max_w = max( 5.0, floatval( $rep['name_max_w'] ) );

				$def_item   = isset( $rep['defaults'][ $i ] ) ? $rep['defaults'][ $i ] : array( 'name' => 'Prénom ' . $item_num, 'icon' => 'mushroom_red' );
				$icon_key   = isset( $def_item['icon'] ) && isset( $icons[ $def_item['icon'] ] ) ? $def_item['icon'] : 'mushroom_red';
				$is_active  = ( $item_num <= $def_count );

				$vis_ref_id   = 'id-ref-vis-champ-' . $item_num;
				$group_ref_id = 'id-ref-group-champ-' . $item_num;
				$text_ref_id  = 'id-ref-text-champ-' . $item_num;
				$img_ref_id   = 'id-ref-img-champ-' . $item_num;

				$references[] = array(
					'id'       => $vis_ref_id,
					'type'     => 'VISIBILITY',
					'name'     => 'Visibilité ' . $item_label . ' ' . $item_num,
					'editable' => false,
					'visible'  => $is_active,
				);

				$references[] = array(
					'id'       => $group_ref_id,
					'type'     => 'GROUP_REFS',
					'name'     => $item_label . ' ' . $item_num,
					'editable' => $is_active,
					'items'    => array(
						array(
							'id'               => $text_ref_id,
							'type'             => 'TEXT',
							'name'             => 'Prénom ' . $item_num,
							'sideId'           => $default_side_id,
							'value'            => $def_item['name'],
							'editable'         => true,
							'multiLine'        => false,
							'maxLines'         => 1,
							'maxCharsPerLine'  => ! empty( $rep['max_chars'] ) ? intval( $rep['max_chars'] ) : 20,
							'validCharacters'  => "^[a-zA-Z0-9À-ÿ\\s'&.!\\-]*$",
							'customProperties' => array(
								array( 'key' => 'edited',  'value' => false ),
								array( 'key' => 'warning', 'value' => true ),
							),
						),
						array(
							'id'               => $img_ref_id,
							'type'             => 'IMAGE',
							'name'             => 'Visuel',
							'sideId'           => $default_side_id,
							'iconKey'          => $icon_key,
							'url'              => $icons[ $icon_key ]['url'],
							'editable'         => true,
							'customProperties' => array(
								array( 'key' => 'id_perso_img_set', 'value' => 693 ),
								array( 'key' => 'edited',           'value' => false ),
								array( 'key' => 'warning',          'value' => false ),
							),
						),
					),
				);

				$cfg_items[] = array(
					'index'             => $item_num,
					'visibility_ref_id' => $vis_ref_id,
					'group_ref_id'      => $group_ref_id,
				);

				$champ_group = array(
					'type'       => 'GROUP',
					'name'       => $item_label . ' ' . $item_num,
					'side_id'    => $default_side_id,
					'slotIndex'  => $i,
					'rowIndex'   => $row_index,
					'colIndex'   => $col_index,
					'visibility' => array( 'reference' => $vis_ref_id ),
					'items'      => array(
						array(
							'type'               => 'TEXT',
							'name'               => 'Prénom ' . $item_num,
							'reference'          => $text_ref_id,
							'side_id'            => $default_side_id,
							'placements'         => array(),
							'x'                  => $center_x,
							'y'                  => $text_y,
							'fontSize'           => $name_size,
							'maxWidth'           => $name_max_w,
							'fontFamily'         => "'Bebas Neue', 'BebasNeue', Arial Black, sans-serif",
							'textAnchor'         => 'middle',
							'textAnchorVertical' => 'middle',
							'fill'               => '#111827',
						),
						array(
							'type'       => 'IMAGE',
							'name'       => 'Visuel ' . $item_num,
							'reference'  => $img_ref_id,
							'side_id'    => $default_side_id,
							'placements' => array(),
							'x'          => $center_x - ( $icon_w / 2.0 ),
							'y'          => $icon_y - ( $icon_h / 2.0 ),
							'centerX'    => $center_x,
							'centerY'    => $icon_y,
							'width'      => $icon_w,
							'height'     => $icon_h,
						),
					),
				);

				if ( 1 === $row_index ) {
					$row1_items[] = $champ_group;
				} else {
					$row2_items[] = $champ_group;
				}
			}

			$layers[] = array(
				'type'          => 'GROUP',
				'name'          => 'Ligne 1',
				'side_id'       => $default_side_id,
				'rowNumber'     => 1,
				'itemAnchorsId' => 'ancre-ligne-1',
				'visibility'    => array( 'reference' => $vis_row1_id ),
				'items'         => $row1_items,
			);

			$layers[] = array(
				'type'          => 'GROUP',
				'name'          => 'Ligne 2',
				'side_id'       => $default_side_id,
				'rowNumber'     => 2,
				'itemAnchorsId' => 'ancre-ligne-2',
				'visibility'    => array( 'reference' => $vis_row2_id ),
				'items'         => $row2_items,
			);
		}

		return array(
			'id_perso_visual'  => 5779,
			'layers'           => $layers,
			'references'       => $references,
			'perso_visual_cfg' => array(
				'title'    => 'Personnaliser',
				'sections' => array(
					array(
						'id_perso_visual_cfg_section' => isset( $rep['section_id'] ) ? intval( $rep['section_id'] ) : 0,
						'title'                       => isset( $rep['label'] ) ? $rep['label'] : '',
						'subtitle'                    => isset( $rep['subtitle'] ) ? $rep['subtitle'] : '',
						'min'                         => isset( $rep['min_items'] ) ? intval( $rep['min_items'] ) : 0,
						'max'                         => $max_items,
						'default_count'               => $def_count,
						'row1_vis_ref_id'             => 'id-ref-vis-ligne-1',
						'row2_vis_ref_id'             => 'id-ref-vis-ligne-2',
						'items'                       => $cfg_items,
					),
				),
			),
			'area'             => array(
				'width'        => intval( $config['print_width_px'] ),
				'height'       => intval( $config['print_height_px'] ),
				'real_width'   => isset( $config['print_real_width'] ) ? floatval( $config['print_real_width'] ) : 30.0,
				'real_height'  => isset( $config['print_real_height'] ) ? floatval( $config['print_real_height'] ) : 40.0,
				'unit'         => isset( $config['print_unit'] ) ? $config['print_unit'] : 'cm',
				'aspect_ratio' => isset( $config['print_aspect_ratio'] ) ? floatval( $config['print_aspect_ratio'] ) : 0.75,
				'product_type' => isset( $config['product_type'] ) ? $config['product_type'] : 'garment',
				'higherAnchor' => 'top',
				'widerAnchor'  => 'middle',
				'transform'    => array(
					'scale'  => floatval( $config['perso_scale'] ),
					'x'      => floatval( $config['perso_translate_x'] ),
					'y'      => floatval( $config['perso_translate_y'] ),
					'rotate' => floatval( $config['perso_rotate_degree'] ),
				),
			),
		);
	}
}
