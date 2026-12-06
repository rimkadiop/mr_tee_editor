<?php
/**
 * Mr. Tee Editor - Extensible AI Provider & Model Registry
 *
 * Central global manager (modeled on FontRegistry) for:
 * - Runware API Key (stored strictly server-side in wp_options; never exposed to storefront JS)
 * - Global Default AI Model
 * - Extensible AI Image Generation Model catalog (add, edit, delete multiple models)
 * - Per-product / per-field model resolution
 *
 * @package MrTeeEditor\Registry
 */

namespace MrTeeEditor\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AiRegistry {

	/**
	 * WordPress option key storing global AI settings & models.
	 */
	const OPTION_KEY = 'mr_tee_ai_settings';

	/**
	 * Per-request in-memory cache of settings.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $settings_cache = null;

	/**
	 * Supported fallback background-removal models for non-native-transparent models.
	 *
	 * @return array<string, string>
	 */
	public static function get_rmbg_model_choices() {
		return array(
			'runware:112@9'               => __( 'BiRefNet Matting (runware:112@9 · ~$0.0006/img · Recommandé)', 'mr-tee-editor' ),
			'runware:112@5'               => __( 'BiRefNet General (runware:112@5 · ~$0.0006/img)', 'mr-tee-editor' ),
			'runware:112@10'              => __( 'BiRefNet Portrait (runware:112@10 · ~$0.0006/img)', 'mr-tee-editor' ),
			'bria:2@1'                    => __( 'Bria RMBG v2.0 (bria:2@1 · $0.018/img · Studio)', 'mr-tee-editor' ),
			'ideogram:remove-background@0' => __( 'Ideogram Background Remover ($0.010/img)', 'mr-tee-editor' ),
			'runware:110@1'               => __( 'RMBG v2.0 Legacy (runware:110@1 · $0.018/img)', 'mr-tee-editor' ),
		);
	}

	/**
	 * Return built-in starter AI models pre-seeded on first use (with verified 2026 Runware specs).
	 * Admin can freely add, edit, sync, or delete models in the AI Manager.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_default_models() {
		return array(
			'flux_2_klein_9b_kv'   => array(
				'id'              => 'flux_2_klein_9b_kv',
				'name'            => 'FLUX.2 [klein] 9B KV (Ultra-Éco · Multi-Ref)',
				'air_id'          => 'runware:400@6',
				'quality'         => '4',
				'dimensions'      => '1024x1024, 1280x832, 1344x768, 896x1152, 832x1248, 768x1344',
				'negative_prompt' => '',
				'ref_format'      => 'inputs',
				'is_custom'       => false,
				'spec'            => array(
					'source'                    => 'runware_schema',
					'status'                    => 'live',
					'task_type'                 => 'imageInference',
					'output_formats'            => array( 'JPG', 'PNG', 'WEBP' ),
					'output_format_default'     => 'JPG',
					'has_output_quality'        => true,
					'quality_field'             => 'steps',
					'quality_options'           => array(
						array( 'value' => '4', 'label' => '4 steps' ),
						array( 'value' => '6', 'label' => '6 steps' ),
						array( 'value' => '8', 'label' => '8 steps' ),
						array( 'value' => '12', 'label' => '12 steps' ),
					),
					'quality_default'           => '4',
					'resolution_enum'           => array(),
					'steps_supported'           => true,
					'steps_min'                 => 1,
					'steps_max'                 => 20,
					'steps_default'             => 4,
					'acceleration_supported'    => true,
					'negative_prompt_supported' => true,
					'dimensions_mode'           => 'continuous',
					'dimension_presets'         => array(
						array( 'w' => 1024, 'h' => 1024, 'tier' => '', 'ratio' => '1:1', 'label' => 'Carré 1:1' ),
						array( 'w' => 1280, 'h' => 832, 'tier' => '', 'ratio' => '3:2', 'label' => 'Carte de visite 3:2' ),
						array( 'w' => 1184, 'h' => 896, 'tier' => '', 'ratio' => '4:3', 'label' => 'Paysage 4:3' ),
						array( 'w' => 1360, 'h' => 768, 'tier' => '', 'ratio' => '16:9', 'label' => 'Bannière 16:9' ),
						array( 'w' => 912, 'h' => 1136, 'tier' => '', 'ratio' => '4:5', 'label' => 'Portrait 4:5' ),
						array( 'w' => 880, 'h' => 1184, 'tier' => '', 'ratio' => '3:4', 'label' => 'Affiche 3:4' ),
						array( 'w' => 832, 'h' => 1248, 'tier' => '', 'ratio' => '2:3', 'label' => 'Vertical 2:3' ),
						array( 'w' => 768, 'h' => 1360, 'tier' => '', 'ratio' => '9:16', 'label' => 'Story 9:16' ),
					),
					'width_min'                 => 128,
					'width_max'                 => 2048,
					'height_min'                => 128,
					'height_max'                => 2048,
					'multiple_of'               => 16,
					'area_min'                  => 0,
					'area_max'                  => 0,
					'ratio_min'                 => 0.125,
					'ratio_max'                 => 8.0,
					'supports_transparency'     => false,
					'transparency_mode'         => 'none',
					'transparency_values'       => array(),
					'transparency_formats'      => array(),
					'input_key'                 => 'inputs.referenceImages',
					'max_refs'                  => 4,
					'min_price_usd'             => 0.00104,
					'pricing_label'             => '$0.00104–$0.00494 / img',
				),
			),
			'seedream_5_5'         => array(
				'id'              => 'seedream_5_5',
				'name'            => 'ByteDance Seedream 5.5 (Multi-Ref · Fond Transparent)',
				'air_id'          => 'bytedance:seedream@5.5',
				'quality'         => '2K',
				'dimensions'      => '2048x2048, 2544x1648, 2368x1776, 2720x1536, 1824x2288, 1776x2368, 1664x2496',
				'negative_prompt' => '',
				'ref_format'      => 'inputs',
				'is_custom'       => false,
				'spec'            => array(
					'source'                    => 'runware_schema',
					'status'                    => 'live',
					'task_type'                 => 'imageInference',
					'output_formats'            => array( 'JPG', 'PNG', 'WEBP' ),
					'output_format_default'     => 'JPG',
					'has_output_quality'        => true,
					'quality_field'             => 'resolution',
					'quality_options'           => array(
						array( 'value' => '1K', 'label' => '1K' ),
						array( 'value' => '1.5K', 'label' => '1.5K' ),
						array( 'value' => '2K', 'label' => '2K' ),
						array( 'value' => '3K', 'label' => '3K' ),
					),
					'quality_default'           => '2K',
					'resolution_enum'           => array( '1K', '1.5K', '2K', '3K' ),
					'resolution_requires_refs'  => false,
					'ref_only_resolutions'      => array( '3K' ),
					'steps_supported'           => false,
					'acceleration_supported'    => false,
					'negative_prompt_supported' => false,
					'dimensions_mode'           => 'continuous',
					'dimension_presets'         => array(
						array( 'w' => 1024, 'h' => 1024, 'tier' => '1K', 'ratio' => '1:1', 'label' => 'Carré 1:1' ),
						array( 'w' => 1280, 'h' => 832, 'tier' => '1K', 'ratio' => '3:2', 'label' => 'Carte de visite 3:2' ),
						array( 'w' => 1360, 'h' => 768, 'tier' => '1K', 'ratio' => '16:9', 'label' => 'Bannière 16:9' ),
						array( 'w' => 912, 'h' => 1136, 'tier' => '1K', 'ratio' => '4:5', 'label' => 'Portrait 4:5' ),
						array( 'w' => 1536, 'h' => 1536, 'tier' => '1.5K', 'ratio' => '1:1', 'label' => 'Carré 1:1' ),
						array( 'w' => 1904, 'h' => 1232, 'tier' => '1.5K', 'ratio' => '3:2', 'label' => 'Carte de visite 3:2' ),
						array( 'w' => 2048, 'h' => 1152, 'tier' => '1.5K', 'ratio' => '16:9', 'label' => 'Bannière 16:9' ),
						array( 'w' => 1376, 'h' => 1712, 'tier' => '1.5K', 'ratio' => '4:5', 'label' => 'Portrait 4:5' ),
						array( 'w' => 2048, 'h' => 2048, 'tier' => '2K', 'ratio' => '1:1', 'label' => 'Carré 1:1' ),
						array( 'w' => 2544, 'h' => 1648, 'tier' => '2K', 'ratio' => '3:2', 'label' => 'Carte de visite 3:2' ),
						array( 'w' => 2368, 'h' => 1776, 'tier' => '2K', 'ratio' => '4:3', 'label' => 'Paysage 4:3' ),
						array( 'w' => 2720, 'h' => 1536, 'tier' => '2K', 'ratio' => '16:9', 'label' => 'Bannière 16:9' ),
						array( 'w' => 1824, 'h' => 2288, 'tier' => '2K', 'ratio' => '4:5', 'label' => 'Portrait 4:5' ),
						array( 'w' => 1776, 'h' => 2368, 'tier' => '2K', 'ratio' => '3:4', 'label' => 'Affiche 3:4' ),
						array( 'w' => 1664, 'h' => 2496, 'tier' => '2K', 'ratio' => '2:3', 'label' => 'Vertical 2:3' ),
						array( 'w' => 1536, 'h' => 2720, 'tier' => '2K', 'ratio' => '9:16', 'label' => 'Story 9:16' ),
						array( 'w' => 2688, 'h' => 2688, 'tier' => '3K', 'ratio' => '1:1', 'label' => 'Carré 1:1' ),
						array( 'w' => 3344, 'h' => 2160, 'tier' => '3K', 'ratio' => '3:2', 'label' => 'Carte de visite 3:2' ),
					),
					'width_min'                 => 256,
					'width_max'                 => 16383,
					'height_min'                => 256,
					'height_max'                => 16383,
					'multiple_of'               => 16,
					'area_min'                  => 921600,
					'area_max'                  => 8294400,
					'ratio_min'                 => 0.0625,
					'ratio_max'                 => 16.0,
					'supports_transparency'     => true,
					'transparency_mode'         => 'settings_background',
					'transparency_values'       => array( 'auto', 'transparent', 'opaque' ),
					'transparency_formats'      => array( 'PNG', 'WEBP' ),
					'input_key'                 => 'inputs.referenceImages',
					'max_refs'                  => 10,
					'min_price_usd'             => 0.02,
					'pricing_label'             => '$0.02–$0.079 / img',
				),
			),
			'ideogram_4_6'         => array(
				'id'              => 'ideogram_4_6',
				'name'            => 'Ideogram 4.6 (Typo · Fond Transparent · dès $0.008)',
				'air_id'          => 'ideogram:4.6@0',
				'quality'         => 'medium',
				'dimensions'      => '1024x1024, 1280x832, 1360x768, 912x1136, 880x1184, 832x1248',
				'negative_prompt' => '',
				'ref_format'      => 'inputs',
				'is_custom'       => false,
				'spec'            => array(
					'source'                    => 'runware_schema',
					'status'                    => 'live',
					'task_type'                 => 'imageInference',
					'output_formats'            => array( 'JPG', 'PNG', 'WEBP' ),
					'output_format_default'     => 'JPG',
					'has_output_quality'        => true,
					'quality_field'             => 'settings.quality',
					'quality_options'           => array(
						array( 'value' => 'very_low', 'label' => 'Très rapide (Very Low)' ),
						array( 'value' => 'low', 'label' => 'Éco (Low)' ),
						array( 'value' => 'medium', 'label' => 'Standard (Medium)' ),
						array( 'value' => 'high', 'label' => 'Haute (High)' ),
					),
					'quality_default'           => 'medium',
					'resolution_enum'           => array(),
					'steps_supported'           => false,
					'acceleration_supported'    => false,
					'negative_prompt_supported' => false,
					'dimensions_mode'           => 'continuous',
					'dimension_presets'         => array(
						array( 'w' => 1024, 'h' => 1024, 'tier' => '', 'ratio' => '1:1', 'label' => 'Carré 1:1' ),
						array( 'w' => 1280, 'h' => 832, 'tier' => '', 'ratio' => '3:2', 'label' => 'Carte de visite 3:2' ),
						array( 'w' => 1184, 'h' => 896, 'tier' => '', 'ratio' => '4:3', 'label' => 'Paysage 4:3' ),
						array( 'w' => 1360, 'h' => 768, 'tier' => '', 'ratio' => '16:9', 'label' => 'Bannière 16:9' ),
						array( 'w' => 912, 'h' => 1136, 'tier' => '', 'ratio' => '4:5', 'label' => 'Portrait 4:5' ),
						array( 'w' => 880, 'h' => 1184, 'tier' => '', 'ratio' => '3:4', 'label' => 'Affiche 3:4' ),
						array( 'w' => 832, 'h' => 1248, 'tier' => '', 'ratio' => '2:3', 'label' => 'Vertical 2:3' ),
						array( 'w' => 768, 'h' => 1360, 'tier' => '', 'ratio' => '9:16', 'label' => 'Story 9:16' ),
					),
					'width_min'                 => 256,
					'width_max'                 => 4096,
					'height_min'                => 256,
					'height_max'                => 4096,
					'multiple_of'               => 16,
					'area_min'                  => 0,
					'area_max'                  => 0,
					'ratio_min'                 => 0.1666,
					'ratio_max'                 => 6.0,
					'supports_transparency'     => true,
					'transparency_mode'         => 'settings_background',
					'transparency_values'       => array( 'transparent', 'opaque' ),
					'transparency_formats'      => array( 'PNG', 'WEBP' ),
					'input_key'                 => 'inputs.referenceImages',
					'max_refs'                  => 5,
					'min_price_usd'             => 0.008,
					'pricing_label'             => '$0.008–$0.10 / img',
				),
			),
			'nano_banana_2_1'      => array(
				'id'              => 'nano_banana_2_1',
				'name'            => 'Google Nano Banana 2.1 (Multi-Ref / Swap)',
				'air_id'          => 'google:nano-banana@2.1',
				'quality'         => '1K',
				'dimensions'      => '1024x1024, 1264x848, 848x1264, 1200x896, 896x1200, 1376x768, 768x1376',
				'negative_prompt' => '',
				'ref_format'      => 'inputs',
				'is_custom'       => false,
				'spec'            => array(
					'source'                    => 'runware_schema',
					'status'                    => 'live',
					'task_type'                 => 'imageInference',
					'output_formats'            => array( 'JPG', 'PNG', 'WEBP' ),
					'output_format_default'     => 'JPG',
					'has_output_quality'        => true,
					'quality_field'             => 'resolution',
					'quality_options'           => array(
						array( 'value' => '1K', 'label' => '1K' ),
						array( 'value' => '2K', 'label' => '2K' ),
						array( 'value' => '4K', 'label' => '4K' ),
					),
					'quality_default'           => '1K',
					'resolution_enum'           => array( '1K', '2K', '4K' ),
					'resolution_requires_refs'  => true,
					'steps_supported'           => false,
					'acceleration_supported'    => false,
					'negative_prompt_supported' => false,
					'dimensions_mode'           => 'discrete',
					'dimension_presets'         => array(
						array( 'w' => 1024, 'h' => 1024, 'tier' => '1K', 'ratio' => '1:1', 'label' => 'Carré 1:1' ),
						array( 'w' => 1264, 'h' => 848, 'tier' => '1K', 'ratio' => '3:2', 'label' => 'Carte visite 3:2' ),
						array( 'w' => 1200, 'h' => 896, 'tier' => '1K', 'ratio' => '4:3', 'label' => 'Paysage 4:3' ),
						array( 'w' => 1376, 'h' => 768, 'tier' => '1K', 'ratio' => '16:9', 'label' => 'Paysage 16:9' ),
						array( 'w' => 928, 'h' => 1152, 'tier' => '1K', 'ratio' => '4:5', 'label' => 'Portrait 4:5' ),
						array( 'w' => 896, 'h' => 1200, 'tier' => '1K', 'ratio' => '3:4', 'label' => 'Affiche 3:4' ),
						array( 'w' => 848, 'h' => 1264, 'tier' => '1K', 'ratio' => '2:3', 'label' => 'Vertical 2:3' ),
						array( 'w' => 768, 'h' => 1376, 'tier' => '1K', 'ratio' => '9:16', 'label' => 'Story 9:16' ),
						array( 'w' => 2048, 'h' => 2048, 'tier' => '2K', 'ratio' => '1:1', 'label' => 'Carré 1:1' ),
						array( 'w' => 2528, 'h' => 1696, 'tier' => '2K', 'ratio' => '3:2', 'label' => 'Carte visite 3:2' ),
						array( 'w' => 2400, 'h' => 1792, 'tier' => '2K', 'ratio' => '4:3', 'label' => 'Paysage 4:3' ),
						array( 'w' => 2752, 'h' => 1536, 'tier' => '2K', 'ratio' => '16:9', 'label' => 'Paysage 16:9' ),
						array( 'w' => 1856, 'h' => 2304, 'tier' => '2K', 'ratio' => '4:5', 'label' => 'Portrait 4:5' ),
						array( 'w' => 1792, 'h' => 2400, 'tier' => '2K', 'ratio' => '3:4', 'label' => 'Affiche 3:4' ),
						array( 'w' => 1696, 'h' => 2528, 'tier' => '2K', 'ratio' => '2:3', 'label' => 'Vertical 2:3' ),
						array( 'w' => 1536, 'h' => 2752, 'tier' => '2K', 'ratio' => '9:16', 'label' => 'Story 9:16' ),
					),
					'width_min'                 => 768,
					'width_max'                 => 5504,
					'height_min'                => 768,
					'height_max'                => 5504,
					'multiple_of'               => 16,
					'supports_transparency'     => false,
					'transparency_mode'         => 'none',
					'input_key'                 => 'inputs.referenceImages',
					'max_refs'                  => 14,
					'min_price_usd'             => 0.0336,
					'pricing_label'             => '$0.0336–$0.0756 / img',
				),
			),
			'gpt_image_2_5_flare'  => array(
				'id'              => 'gpt_image_2_5_flare',
				'name'            => 'OpenAI GPT-Image-2.5 Flare (Multi-Ref · Fond Transparent)',
				'air_id'          => 'openai:gpt-image@2.5-flare',
				'quality'         => 'medium',
				'dimensions'      => '1024x1024, 1280x832, 1360x768, 912x1136, 832x1248',
				'negative_prompt' => '',
				'ref_format'      => 'inputs',
				'is_custom'       => false,
				'spec'            => array(
					'source'                    => 'runware_schema',
					'status'                    => 'live',
					'task_type'                 => 'imageInference',
					'output_formats'            => array( 'JPG', 'PNG', 'WEBP' ),
					'output_format_default'     => 'JPG',
					'has_output_quality'        => true,
					'quality_field'             => 'settings.quality',
					'quality_options'           => array(
						array( 'value' => 'auto', 'label' => 'Auto' ),
						array( 'value' => 'low', 'label' => 'Éco (Low)' ),
						array( 'value' => 'medium', 'label' => 'Standard (Medium)' ),
						array( 'value' => 'high', 'label' => 'Haute (High)' ),
						array( 'value' => 'xhigh', 'label' => 'Très haute (X-High)' ),
						array( 'value' => 'max', 'label' => 'Max' ),
					),
					'quality_default'           => 'medium',
					'resolution_enum'           => array(),
					'steps_supported'           => false,
					'acceleration_supported'    => false,
					'negative_prompt_supported' => false,
					'dimensions_mode'           => 'continuous',
					'dimension_presets'         => array(
						array( 'w' => 1024, 'h' => 1024, 'tier' => '', 'ratio' => '1:1', 'label' => 'Carré 1:1' ),
						array( 'w' => 1280, 'h' => 832, 'tier' => '', 'ratio' => '3:2', 'label' => 'Carte de visite 3:2' ),
						array( 'w' => 1184, 'h' => 896, 'tier' => '', 'ratio' => '4:3', 'label' => 'Paysage 4:3' ),
						array( 'w' => 1360, 'h' => 768, 'tier' => '', 'ratio' => '16:9', 'label' => 'Bannière 16:9' ),
						array( 'w' => 912, 'h' => 1136, 'tier' => '', 'ratio' => '4:5', 'label' => 'Portrait 4:5' ),
						array( 'w' => 832, 'h' => 1248, 'tier' => '', 'ratio' => '2:3', 'label' => 'Vertical 2:3' ),
					),
					'width_min'                 => 256,
					'width_max'                 => 3840,
					'height_min'                => 256,
					'height_max'                => 3840,
					'multiple_of'               => 16,
					'area_min'                  => 655360,
					'area_max'                  => 8294400,
					'ratio_min'                 => 0.3333,
					'ratio_max'                 => 3.0,
					'supports_transparency'     => true,
					'transparency_mode'         => 'settings_background',
					'transparency_values'       => array( 'auto', 'opaque', 'transparent' ),
					'transparency_formats'      => array( 'PNG', 'WEBP' ),
					'input_key'                 => 'inputs.referenceImages',
					'max_refs'                  => 16,
					'min_price_usd'             => 0.0228,
					'pricing_label'             => '~$0.023–$0.043 / img',
				),
			),
			'riverflow_2_5_fast'   => array(
				'id'              => 'riverflow_2_5_fast',
				'name'            => 'Sourceful Riverflow 2.5 Fast (Fond Transparent)',
				'air_id'          => 'sourceful:riverflow-2.5@fast',
				'quality'         => '1K',
				'dimensions'      => '1024x1024, 1248x832, 1152x896, 1344x768, 896x1152, 832x1248',
				'negative_prompt' => '',
				'ref_format'      => 'inputs',
				'is_custom'       => false,
				'spec'            => array(
					'source'                    => 'runware_schema',
					'status'                    => 'live',
					'task_type'                 => 'imageInference',
					'output_formats'            => array( 'JPG', 'PNG', 'WEBP' ),
					'output_format_default'     => 'JPG',
					'has_output_quality'        => true,
					'quality_field'             => 'resolution',
					'quality_options'           => array(
						array( 'value' => '1K', 'label' => '1K' ),
						array( 'value' => '2K', 'label' => '2K' ),
					),
					'quality_default'           => '1K',
					'resolution_enum'           => array( '1K', '2K' ),
					'resolution_requires_refs'  => true,
					'steps_supported'           => false,
					'acceleration_supported'    => false,
					'negative_prompt_supported' => false,
					'dimensions_mode'           => 'discrete',
					'dimension_presets'         => array(
						array( 'w' => 1024, 'h' => 1024, 'tier' => '1K', 'ratio' => '1:1', 'label' => 'Carré 1:1' ),
						array( 'w' => 1248, 'h' => 832, 'tier' => '1K', 'ratio' => '3:2', 'label' => 'Carte visite 3:2' ),
						array( 'w' => 1152, 'h' => 896, 'tier' => '1K', 'ratio' => '4:3', 'label' => 'Paysage 4:3' ),
						array( 'w' => 1344, 'h' => 768, 'tier' => '1K', 'ratio' => '16:9', 'label' => 'Paysage 16:9' ),
						array( 'w' => 896, 'h' => 1152, 'tier' => '1K', 'ratio' => '3:4', 'label' => 'Affiche 3:4' ),
						array( 'w' => 832, 'h' => 1248, 'tier' => '1K', 'ratio' => '2:3', 'label' => 'Vertical 2:3' ),
						array( 'w' => 2048, 'h' => 2048, 'tier' => '2K', 'ratio' => '1:1', 'label' => 'Carré 1:1' ),
						array( 'w' => 2496, 'h' => 1664, 'tier' => '2K', 'ratio' => '3:2', 'label' => 'Carte visite 3:2' ),
					),
					'width_min'                 => 768,
					'width_max'                 => 2496,
					'height_min'                => 768,
					'height_max'                => 2496,
					'multiple_of'               => 16,
					'supports_transparency'     => true,
					'transparency_mode'         => 'settings_background_mode',
					'transparency_values'       => array( 'original', 'transparent', 'solid' ),
					'transparency_formats'      => array( 'PNG', 'WEBP' ),
					'input_key'                 => 'inputs.referenceImages',
					'max_refs'                  => 4,
					'min_price_usd'             => 0.021,
					'pricing_label'             => '$0.021–$0.025 / img',
				),
			),
			'qwen_image_edit_plus' => array(
				'id'              => 'qwen_image_edit_plus',
				'name'            => 'Qwen-Image-Edit-Plus (Chinois Multi-Ref · Runware)',
				'air_id'          => 'runware:108@22',
				'quality'         => '20',
				'dimensions'      => '1024x1024, 1280x832, 1152x896, 896x1152, 768x1344, 1344x768',
				'negative_prompt' => '',
				'ref_format'      => 'inputs',
				'is_custom'       => false,
				'spec'            => array(
					'source'                    => 'runware_schema',
					'status'                    => 'live',
					'task_type'                 => 'imageInference',
					'output_formats'            => array( 'JPG', 'PNG', 'WEBP' ),
					'output_format_default'     => 'JPG',
					'has_output_quality'        => true,
					'quality_field'             => 'steps',
					'quality_options'           => array(
						array( 'value' => '12', 'label' => '12 steps' ),
						array( 'value' => '20', 'label' => '20 steps' ),
						array( 'value' => '28', 'label' => '28 steps' ),
						array( 'value' => '40', 'label' => '40 steps' ),
					),
					'quality_default'           => '20',
					'resolution_enum'           => array(),
					'steps_supported'           => true,
					'steps_min'                 => 1,
					'steps_max'                 => 50,
					'steps_default'             => 20,
					'acceleration_supported'    => false,
					'negative_prompt_supported' => true,
					'dimensions_mode'           => 'continuous',
					'dimension_presets'         => array(
						array( 'w' => 1024, 'h' => 1024, 'tier' => '', 'ratio' => '1:1', 'label' => 'Carré 1:1' ),
						array( 'w' => 1280, 'h' => 832, 'tier' => '', 'ratio' => '3:2', 'label' => 'Carte de visite 3:2' ),
						array( 'w' => 1152, 'h' => 896, 'tier' => '', 'ratio' => '4:3', 'label' => 'Paysage 4:3' ),
						array( 'w' => 1344, 'h' => 768, 'tier' => '', 'ratio' => '16:9', 'label' => 'Bannière 16:9' ),
						array( 'w' => 896, 'h' => 1152, 'tier' => '', 'ratio' => '3:4', 'label' => 'Affiche 3:4' ),
						array( 'w' => 768, 'h' => 1344, 'tier' => '', 'ratio' => '9:16', 'label' => 'Story 9:16' ),
					),
					'width_min'                 => 256,
					'width_max'                 => 2048,
					'height_min'                => 256,
					'height_max'                => 2048,
					'multiple_of'               => 16,
					'supports_transparency'     => false,
					'transparency_mode'         => 'none',
					'input_key'                 => 'inputs.referenceImages',
					'max_refs'                  => 3,
					'min_price_usd'             => 0.0149,
					'pricing_label'             => '$0.0149 / img',
				),
			),
		);
	}

	/**
	 * Clear per-request cached settings.
	 */
	public static function clear_cache() {
		self::$settings_cache = null;
	}

	/**
	 * Load normalized global AI settings.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_settings() {
		if ( null !== self::$settings_cache ) {
			return self::$settings_cache;
		}

		$raw = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$api_key = isset( $raw['api_key'] ) && is_string( $raw['api_key'] ) ? trim( $raw['api_key'] ) : '';

		// Seed starter models if none have ever been saved yet.
		$has_saved_models = array_key_exists( 'models', $raw ) && is_array( $raw['models'] );
		$raw_models       = $has_saved_models ? $raw['models'] : self::get_default_models();
		$models           = array();

		foreach ( $raw_models as $key => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$san = self::sanitize_model_entry( $entry, is_string( $key ) ? $key : '' );
			if ( '' !== $san['id'] && '' !== $san['air_id'] ) {
				$models[ $san['id'] ] = $san;
			}
		}

		if ( empty( $models ) && ! $has_saved_models ) {
			$models = self::get_default_models();
		}

		$default_model_id = isset( $raw['default_model_id'] ) ? sanitize_key( (string) $raw['default_model_id'] ) : '';
		if ( '' === $default_model_id || ! isset( $models[ $default_model_id ] ) ) {
			$first_key        = array_key_first( $models );
			$default_model_id = $first_key ? (string) $first_key : '';
		}

		$cleanup_days        = isset( $raw['cleanup_days'] ) ? max( 1, min( 365, absint( $raw['cleanup_days'] ) ) ) : 14;
		$rate_limit_per_hour = array_key_exists( 'rate_limit_per_hour', $raw ) ? max( 0, min( 500, absint( $raw['rate_limit_per_hour'] ) ) ) : 15;
		$rmbg_choices        = self::get_rmbg_model_choices();
		$rmbg_model          = isset( $raw['rmbg_model'] ) && is_string( $raw['rmbg_model'] ) ? trim( $raw['rmbg_model'] ) : 'runware:112@9';
		if ( '' === $rmbg_model || ! isset( $rmbg_choices[ $rmbg_model ] ) ) {
			$rmbg_model = 'runware:112@9';
		}

		self::$settings_cache = array(
			'api_key'             => $api_key,
			'default_model_id'    => $default_model_id,
			'models'              => $models,
			'cleanup_days'        => $cleanup_days,
			'rate_limit_per_hour' => $rate_limit_per_hour,
			'rmbg_model'          => $rmbg_model,
		);

		return self::$settings_cache;
	}

	/**
	 * Persist global AI settings cleanly without autoloading secrets unnecessarily on frontend.
	 *
	 * @param array<string, mixed> $settings Settings array.
	 * @return bool
	 */
	public static function save_settings( array $settings ) {
		$current      = self::get_settings();
		$rmbg_choices = self::get_rmbg_model_choices();
		$rmbg_in      = isset( $settings['rmbg_model'] ) ? trim( (string) $settings['rmbg_model'] ) : $current['rmbg_model'];
		if ( ! isset( $rmbg_choices[ $rmbg_in ] ) ) {
			$rmbg_in = $current['rmbg_model'];
		}

		$merged = array(
			'api_key'             => isset( $settings['api_key'] ) ? trim( (string) $settings['api_key'] ) : $current['api_key'],
			'default_model_id'    => isset( $settings['default_model_id'] ) ? sanitize_key( (string) $settings['default_model_id'] ) : $current['default_model_id'],
			'models'              => isset( $settings['models'] ) && is_array( $settings['models'] ) ? $settings['models'] : $current['models'],
			'cleanup_days'        => isset( $settings['cleanup_days'] ) ? max( 1, min( 365, absint( $settings['cleanup_days'] ) ) ) : $current['cleanup_days'],
			'rate_limit_per_hour' => array_key_exists( 'rate_limit_per_hour', $settings ) ? max( 0, min( 500, absint( $settings['rate_limit_per_hour'] ) ) ) : $current['rate_limit_per_hour'],
			'rmbg_model'          => $rmbg_in,
		);

		$clean_models = array();
		foreach ( $merged['models'] as $k => $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			$san = self::sanitize_model_entry( $m, is_string( $k ) ? $k : '' );
			if ( '' !== $san['id'] && '' !== $san['air_id'] ) {
				$clean_models[ $san['id'] ] = $san;
			}
		}
		$merged['models'] = $clean_models;

		if ( '' === $merged['default_model_id'] || ! isset( $clean_models[ $merged['default_model_id'] ] ) ) {
			$first_key                  = array_key_first( $clean_models );
			$merged['default_model_id'] = $first_key ? (string) $first_key : '';
		}

		$exists = ( false !== get_option( self::OPTION_KEY, false ) );
		if ( $exists ) {
			update_option( self::OPTION_KEY, $merged, false );
		} else {
			add_option( self::OPTION_KEY, $merged, '', 'no' );
		}

		self::clear_cache();
		return true;
	}

	/**
	 * Sanitize a detected Runware OpenAPI model specification blob for safe DB storage.
	 *
	 * @param mixed $raw_spec Raw spec array (or JSON string).
	 * @return array<string, mixed>
	 */
	public static function sanitize_model_spec( $raw_spec ) {
		if ( is_string( $raw_spec ) && '' !== trim( $raw_spec ) ) {
			$decoded  = json_decode( $raw_spec, true );
			$raw_spec = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $raw_spec ) || empty( $raw_spec ) ) {
			return array();
		}

		$clean_str_list = static function ( $arr, $upper = false, $limit = 20 ) {
			$out = array();
			if ( ! is_array( $arr ) ) {
				return $out;
			}
			foreach ( $arr as $v ) {
				if ( ! is_scalar( $v ) ) {
					continue;
				}
				$s = trim( sanitize_text_field( (string) $v ) );
				if ( '' === $s ) {
					continue;
				}
				if ( $upper ) {
					$s = strtoupper( $s );
				}
				if ( ! in_array( $s, $out, true ) ) {
					$out[] = $s;
				}
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
			return $out;
		};

		$quality_options = array();
		if ( ! empty( $raw_spec['quality_options'] ) && is_array( $raw_spec['quality_options'] ) ) {
			foreach ( $raw_spec['quality_options'] as $qo ) {
				if ( is_array( $qo ) && isset( $qo['value'] ) && '' !== trim( (string) $qo['value'] ) ) {
					$val = trim( sanitize_text_field( (string) $qo['value'] ) );
					$lbl = isset( $qo['label'] ) && '' !== trim( (string) $qo['label'] ) ? trim( sanitize_text_field( (string) $qo['label'] ) ) : $val;
					$quality_options[] = array(
						'value' => $val,
						'label' => $lbl,
					);
				} elseif ( is_scalar( $qo ) && '' !== trim( (string) $qo ) ) {
					$val = trim( sanitize_text_field( (string) $qo ) );
					$quality_options[] = array(
						'value' => $val,
						'label' => $val,
					);
				}
				if ( count( $quality_options ) >= 16 ) {
					break;
				}
			}
		}

		$dim_presets = array();
		if ( ! empty( $raw_spec['dimension_presets'] ) && is_array( $raw_spec['dimension_presets'] ) ) {
			foreach ( $raw_spec['dimension_presets'] as $dp ) {
				if ( ! is_array( $dp ) ) {
					continue;
				}
				$w = isset( $dp['w'] ) ? max( 64, min( 16384, (int) $dp['w'] ) ) : 0;
				$h = isset( $dp['h'] ) ? max( 64, min( 16384, (int) $dp['h'] ) ) : 0;
				if ( $w < 64 || $h < 64 ) {
					continue;
				}
				$dim_presets[] = array(
					'w'     => $w,
					'h'     => $h,
					'tier'  => isset( $dp['tier'] ) ? strtoupper( trim( sanitize_text_field( (string) $dp['tier'] ) ) ) : '',
					'ratio' => isset( $dp['ratio'] ) ? trim( sanitize_text_field( (string) $dp['ratio'] ) ) : '',
					'label' => isset( $dp['label'] ) ? trim( sanitize_text_field( (string) $dp['label'] ) ) : ( $w . '×' . $h ),
				);
				if ( count( $dim_presets ) >= 64 ) {
					break;
				}
			}
		}

		$pricing_tiers = array();
		if ( ! empty( $raw_spec['pricing_tiers'] ) && is_array( $raw_spec['pricing_tiers'] ) ) {
			foreach ( $raw_spec['pricing_tiers'] as $pt ) {
				if ( is_array( $pt ) && ! empty( $pt['display'] ) ) {
					$pricing_tiers[] = array(
						'label'   => isset( $pt['label'] ) ? trim( sanitize_text_field( (string) $pt['label'] ) ) : '',
						'display' => trim( sanitize_text_field( (string) $pt['display'] ) ),
					);
				}
				if ( count( $pricing_tiers ) >= 8 ) {
					break;
				}
			}
		}

		$t_mode = isset( $raw_spec['transparency_mode'] ) ? sanitize_key( (string) $raw_spec['transparency_mode'] ) : 'none';
		if ( ! in_array( $t_mode, array( 'none', 'settings_background', 'settings_background_mode', 'settings_background_ref_only', 'provider_background', 'prompt_rgba', 'vector_svg' ), true ) ) {
			$t_mode = 'none';
		}
		$t_path = isset( $raw_spec['transparency_path'] ) ? trim( preg_replace( '/[^a-zA-Z0-9._]/', '', (string) $raw_spec['transparency_path'] ) ) : '';

		$dims_mode = ( isset( $raw_spec['dimensions_mode'] ) && 'discrete' === $raw_spec['dimensions_mode'] ) ? 'discrete' : 'continuous';
		$q_field   = isset( $raw_spec['quality_field'] ) ? trim( preg_replace( '/[^a-zA-Z0-9._]/', '', (string) $raw_spec['quality_field'] ) ) : '';
		$in_key    = isset( $raw_spec['input_key'] ) ? trim( preg_replace( '/[^a-zA-Z0-9._]/', '', (string) $raw_spec['input_key'] ) ) : '';

		return array(
			'source'                    => isset( $raw_spec['source'] ) ? sanitize_key( (string) $raw_spec['source'] ) : 'runware_schema',
			'detected_at'               => isset( $raw_spec['detected_at'] ) ? absint( $raw_spec['detected_at'] ) : time(),
			'status'                    => ( isset( $raw_spec['status'] ) && 'deprecated' === $raw_spec['status'] ) ? 'deprecated' : 'live',
			'task_type'                 => isset( $raw_spec['task_type'] ) ? trim( preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $raw_spec['task_type'] ) ) : 'imageInference',
			'capabilities'              => $clean_str_list( $raw_spec['capabilities'] ?? array(), false, 16 ),
			'output_formats'            => $clean_str_list( $raw_spec['output_formats'] ?? array( 'JPG', 'PNG', 'WEBP' ), true, 8 ),
			'output_format_default'     => isset( $raw_spec['output_format_default'] ) ? strtoupper( trim( sanitize_text_field( (string) $raw_spec['output_format_default'] ) ) ) : 'JPG',
			'has_output_quality'        => ! isset( $raw_spec['has_output_quality'] ) || ! empty( $raw_spec['has_output_quality'] ),
			'quality_field'             => $q_field,
			'quality_options'           => $quality_options,
			'quality_default'           => isset( $raw_spec['quality_default'] ) ? trim( sanitize_text_field( (string) $raw_spec['quality_default'] ) ) : '',
			'resolution_enum'           => $clean_str_list( $raw_spec['resolution_enum'] ?? array(), true, 10 ),
			'resolution_requires_refs'  => ! empty( $raw_spec['resolution_requires_refs'] ),
			'ref_only_resolutions'      => $clean_str_list( $raw_spec['ref_only_resolutions'] ?? array(), true, 8 ),
			'steps_supported'           => ! empty( $raw_spec['steps_supported'] ),
			'steps_min'                 => isset( $raw_spec['steps_min'] ) ? max( 1, (int) $raw_spec['steps_min'] ) : 1,
			'steps_max'                 => isset( $raw_spec['steps_max'] ) ? max( 1, min( 150, (int) $raw_spec['steps_max'] ) ) : 50,
			'steps_default'             => isset( $raw_spec['steps_default'] ) ? max( 0, min( 150, (int) $raw_spec['steps_default'] ) ) : 0,
			'acceleration_supported'    => ! empty( $raw_spec['acceleration_supported'] ),
			'negative_prompt_supported' => ! empty( $raw_spec['negative_prompt_supported'] ),
			'dimensions_mode'           => $dims_mode,
			'dimension_presets'         => $dim_presets,
			'width_min'                 => isset( $raw_spec['width_min'] ) ? max( 0, (int) $raw_spec['width_min'] ) : 0,
			'width_max'                 => isset( $raw_spec['width_max'] ) ? max( 0, (int) $raw_spec['width_max'] ) : 0,
			'height_min'                => isset( $raw_spec['height_min'] ) ? max( 0, (int) $raw_spec['height_min'] ) : 0,
			'height_max'                => isset( $raw_spec['height_max'] ) ? max( 0, (int) $raw_spec['height_max'] ) : 0,
			'multiple_of'               => isset( $raw_spec['multiple_of'] ) ? max( 1, min( 256, (int) $raw_spec['multiple_of'] ) ) : 16,
			'area_min'                  => isset( $raw_spec['area_min'] ) ? max( 0, (int) $raw_spec['area_min'] ) : 0,
			'area_max'                  => isset( $raw_spec['area_max'] ) ? max( 0, (int) $raw_spec['area_max'] ) : 0,
			'ratio_min'                 => isset( $raw_spec['ratio_min'] ) ? max( 0.0, floatval( $raw_spec['ratio_min'] ) ) : 0.0,
			'ratio_max'                 => isset( $raw_spec['ratio_max'] ) ? max( 0.0, floatval( $raw_spec['ratio_max'] ) ) : 0.0,
			'supports_transparency'     => ! empty( $raw_spec['supports_transparency'] ) && 'none' !== $t_mode,
			'transparency_mode'         => $t_mode,
			'transparency_path'         => $t_path,
			'transparency_values'       => $clean_str_list( $raw_spec['transparency_values'] ?? array(), false, 8 ),
			'transparency_formats'      => $clean_str_list( $raw_spec['transparency_formats'] ?? array(), true, 6 ),
			'input_key'                 => $in_key,
			'max_refs'                  => isset( $raw_spec['max_refs'] ) ? max( 0, min( 32, (int) $raw_spec['max_refs'] ) ) : 0,
			'min_price_usd'             => isset( $raw_spec['min_price_usd'] ) ? max( 0.0, round( floatval( $raw_spec['min_price_usd'] ), 6 ) ) : 0.0,
			'pricing_label'             => isset( $raw_spec['pricing_label'] ) ? trim( sanitize_text_field( (string) $raw_spec['pricing_label'] ) ) : '',
			'pricing_tiers'             => $pricing_tiers,
		);
	}

	/**
	 * Sanitize a single AI model definition.
	 *
	 * @param array<string, mixed> $entry       Raw model array.
	 * @param string               $fallback_id Optional fallback slug.
	 * @return array<string, mixed>
	 */
	public static function sanitize_model_entry( array $entry, $fallback_id = '' ) {
		$air_id = isset( $entry['air_id'] ) ? trim( sanitize_text_field( (string) $entry['air_id'] ) ) : '';
		$air_id = preg_replace( '/[^a-zA-Z0-9:_@.\-\/]/', '', $air_id );

		$name = isset( $entry['name'] ) ? trim( sanitize_text_field( (string) $entry['name'] ) ) : '';
		if ( '' === $name && '' !== $air_id ) {
			$name = $air_id;
		}

		$raw_id = isset( $entry['id'] ) ? (string) $entry['id'] : $fallback_id;
		$id     = sanitize_key( $raw_id );
		if ( '' === $id && '' !== $name ) {
			$slug_src = function_exists( 'remove_accents' ) ? remove_accents( $name ) : $name;
			$slug_src = preg_replace( '/[^a-zA-Z0-9]+/', '_', strtolower( $slug_src ) );
			$id       = trim( sanitize_key( (string) $slug_src ), '_' );
		}
		if ( '' === $id && '' !== $air_id ) {
			$slug_src = preg_replace( '/[^a-zA-Z0-9]+/', '_', strtolower( $air_id ) );
			$id       = trim( sanitize_key( (string) $slug_src ), '_' );
		}
		if ( strlen( $id ) > 48 ) {
			$id = trim( substr( $id, 0, 48 ), '_' );
		}

		$quality = isset( $entry['quality'] ) ? trim( sanitize_text_field( (string) $entry['quality'] ) ) : '';
		if ( strlen( $quality ) > 64 ) {
			$quality = substr( $quality, 0, 64 );
		}

		$dimensions = isset( $entry['dimensions'] ) ? trim( sanitize_text_field( (string) $entry['dimensions'] ) ) : '';
		if ( strlen( $dimensions ) > 600 ) {
			$dimensions = substr( $dimensions, 0, 600 );
		}

		$negative_prompt = isset( $entry['negative_prompt'] ) ? trim( sanitize_textarea_field( (string) $entry['negative_prompt'] ) ) : '';
		if ( strlen( $negative_prompt ) > 1000 ) {
			$negative_prompt = substr( $negative_prompt, 0, 1000 );
		}

		$ref_format = isset( $entry['ref_format'] ) ? sanitize_key( (string) $entry['ref_format'] ) : 'auto';
		if ( ! in_array( $ref_format, array( 'auto', 'inputs', 'legacy' ), true ) ) {
			$ref_format = 'auto';
		}

		$spec = isset( $entry['spec'] ) ? self::sanitize_model_spec( $entry['spec'] ) : array();

		return array(
			'id'              => $id,
			'name'            => $name,
			'air_id'          => $air_id,
			'quality'         => $quality,
			'dimensions'      => $dimensions,
			'negative_prompt' => $negative_prompt,
			'ref_format'      => $ref_format,
			'is_custom'       => ! empty( $entry['is_custom'] ),
			'spec'            => $spec,
		);
	}

	/**
	 * Return raw Runware API key (server-side use ONLY).
	 *
	 * @return string
	 */
	public static function get_api_key() {
		$settings = self::get_settings();
		return ! empty( $settings['api_key'] ) ? (string) $settings['api_key'] : '';
	}

	/**
	 * Check whether an API key is configured.
	 *
	 * @return bool
	 */
	public static function has_api_key() {
		return '' !== self::get_api_key();
	}

	/**
	 * Return a safe masked representation of the saved API key for WP Admin UI.
	 *
	 * @return string
	 */
	public static function get_masked_api_key() {
		$key = self::get_api_key();
		if ( '' === $key ) {
			return '';
		}
		$len = strlen( $key );
		if ( $len <= 8 ) {
			return str_repeat( '•', $len );
		}
		return substr( $key, 0, 3 ) . str_repeat( '•', min( 16, $len - 7 ) ) . substr( $key, -4 );
	}

	/**
	 * Return all registered AI models.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_models() {
		$settings = self::get_settings();
		return ! empty( $settings['models'] ) && is_array( $settings['models'] ) ? $settings['models'] : array();
	}

	/**
	 * Return the global default model ID.
	 *
	 * @return string
	 */
	public static function get_default_model_id() {
		$settings = self::get_settings();
		return ! empty( $settings['default_model_id'] ) ? (string) $settings['default_model_id'] : '';
	}

	/**
	 * Resolve a model by ID (or by AIR ID fallback), falling back to global default if empty.
	 *
	 * @param string $model_id Optional model key or AIR ID.
	 * @return array<string, mixed>|null
	 */
	public static function resolve_model( $model_id = '' ) {
		$models = self::get_models();
		if ( empty( $models ) ) {
			return null;
		}

		$key = trim( (string) $model_id );
		if ( '' !== $key ) {
			$san_key = sanitize_key( $key );
			if ( isset( $models[ $san_key ] ) ) {
				return $models[ $san_key ];
			}
			// Match by AIR ID directly if a raw AIR ID was stored.
			foreach ( $models as $m ) {
				if ( isset( $m['air_id'] ) && $m['air_id'] === $key ) {
					return $m;
				}
			}
		}

		$default_id = self::get_default_model_id();
		if ( '' !== $default_id && isset( $models[ $default_id ] ) ) {
			return $models[ $default_id ];
		}

		$first = reset( $models );
		return is_array( $first ) ? $first : null;
	}

	/**
	 * Add or update a model in the global catalog.
	 *
	 * @param array<string, mixed> $model_data Raw model payload.
	 * @param bool                 $set_default Optionally set as global default.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function upsert_model( array $model_data, $set_default = false ) {
		$san = self::sanitize_model_entry( $model_data );
		if ( '' === $san['air_id'] ) {
			return new \WP_Error( 'missing_air_id', __( 'L\'identifiant technique du modèle (AIR ID, ex : google:nano-banana@2.1) est obligatoire.', 'mr-tee-editor' ) );
		}
		if ( '' === $san['name'] ) {
			$san['name'] = $san['air_id'];
		}

		$settings = self::get_settings();
		$models   = $settings['models'];

		// Generate unique ID when creating a new model without explicit ID collision intent.
		if ( empty( $model_data['editing_id'] ) ) {
			$base_id = $san['id'];
			$counter = 2;
			while ( isset( $models[ $san['id'] ] ) ) {
				$san['id'] = substr( $base_id, 0, 42 ) . '_' . $counter;
				$counter++;
			}
			$san['is_custom'] = true;
		} else {
			$edit_id = sanitize_key( (string) $model_data['editing_id'] );
			if ( '' !== $edit_id && isset( $models[ $edit_id ] ) ) {
				$san['id']        = $edit_id;
				$san['is_custom'] = ! empty( $models[ $edit_id ]['is_custom'] );
				// Preserve previously detected spec when editing metadata without changing AIR ID.
				if ( empty( $san['spec'] ) && ! empty( $models[ $edit_id ]['spec'] ) && strtolower( (string) $models[ $edit_id ]['air_id'] ) === strtolower( (string) $san['air_id'] ) ) {
					$san['spec'] = $models[ $edit_id ]['spec'];
				}
			}
		}

		$models[ $san['id'] ] = $san;
		$default_id           = $settings['default_model_id'];
		if ( $set_default || '' === $default_id || ! isset( $models[ $default_id ] ) ) {
			$default_id = $san['id'];
		}

		self::save_settings(
			array(
				'models'           => $models,
				'default_model_id' => $default_id,
			)
		);

		return $san;
	}

	/**
	 * Fetch live Runware OpenAPI specification for an existing saved model and persist it.
	 *
	 * @param string $model_id      Model slug key.
	 * @param bool   $force_refresh Bypass cached Runware catalog/schema transients.
	 * @return array<string, mixed>|\WP_Error Updated model record.
	 */
	public static function sync_model_spec( $model_id, $force_refresh = true ) {
		$id       = sanitize_key( (string) $model_id );
		$settings = self::get_settings();
		$models   = $settings['models'];

		if ( '' === $id || ! isset( $models[ $id ] ) ) {
			return new \WP_Error( 'not_found', __( 'Modèle IA introuvable.', 'mr-tee-editor' ) );
		}

		$existing  = $models[ $id ];
		$inspected = \MrTeeEditor\AI\RunwareSchemaInspector::inspect_air_id( $existing['air_id'], $force_refresh );
		if ( is_wp_error( $inspected ) ) {
			return $inspected;
		}

		$updated               = $existing;
		$updated['spec']       = ! empty( $inspected['spec'] ) ? $inspected['spec'] : array();
		$updated['ref_format'] = ! empty( $inspected['ref_format'] ) ? (string) $inspected['ref_format'] : $existing['ref_format'];
		if ( ! empty( $inspected['dimensions'] ) ) {
			$updated['dimensions'] = (string) $inspected['dimensions'];
		}
		if ( '' === trim( (string) $updated['quality'] ) && ! empty( $inspected['quality'] ) ) {
			$updated['quality'] = (string) $inspected['quality'];
		}

		$san            = self::sanitize_model_entry( $updated, $id );
		$san['id']      = $id;
		$models[ $id ]  = $san;

		self::save_settings( array( 'models' => $models ) );
		return $san;
	}

	/**
	 * Return configured fallback background-removal model AIR ID.
	 *
	 * @return string
	 */
	public static function get_rmbg_model() {
		$settings = self::get_settings();
		return ! empty( $settings['rmbg_model'] ) ? (string) $settings['rmbg_model'] : 'runware:112@9';
	}

	/**
	 * Delete a model by ID from the global catalog.
	 *
	 * @param string $model_id Model key.
	 * @return bool|\WP_Error
	 */
	public static function delete_model( $model_id ) {
		$id       = sanitize_key( (string) $model_id );
		$settings = self::get_settings();
		$models   = $settings['models'];

		if ( '' === $id || ! isset( $models[ $id ] ) ) {
			return new \WP_Error( 'not_found', __( 'Modèle IA introuvable.', 'mr-tee-editor' ) );
		}

		unset( $models[ $id ] );
		$default_id = $settings['default_model_id'];
		if ( $default_id === $id ) {
			$first_key  = array_key_first( $models );
			$default_id = $first_key ? (string) $first_key : '';
		}

		self::save_settings(
			array(
				'models'           => $models,
				'default_model_id' => $default_id,
			)
		);

		return true;
	}

	/**
	 * Parse a model's comma-separated dimensions string into validated `[width, height]` pairs.
	 *
	 * @param string $dimensions_str Raw dimensions string (e.g. "1024x1024, 896x1152").
	 * @return array<int, array{0: int, 1: int}>
	 */
	public static function parse_dimensions_list( $dimensions_str ) {
		$raw = trim( (string) $dimensions_str );
		if ( '' === $raw ) {
			return array();
		}
		$parts = preg_split( '/[,;\n]+/', $raw );
		$pairs = array();
		foreach ( $parts as $p ) {
			$p = trim( $p );
			if ( preg_match( '/^(\d{3,4})\s*[xX×*:\-]\s*(\d{3,4})$/', $p, $m ) ) {
				$w = max( 128, min( 6400, (int) $m[1] ) );
				$h = max( 128, min( 6400, (int) $m[2] ) );
				$pairs[] = array( $w, $h );
			}
		}
		return $pairs;
	}

	/**
	 * Return safe admin-client snapshot of AI registry state (NEVER includes raw API key).
	 *
	 * @return array<string, mixed>
	 */
	public static function get_admin_payload() {
		$settings = self::get_settings();
		return array(
			'hasApiKey'        => self::has_api_key(),
			'maskedApiKey'     => self::get_masked_api_key(),
			'defaultModelId'   => $settings['default_model_id'],
			'cleanupDays'      => $settings['cleanup_days'],
			'rateLimitPerHour' => isset( $settings['rate_limit_per_hour'] ) ? (int) $settings['rate_limit_per_hour'] : 15,
			'rmbgModel'        => isset( $settings['rmbg_model'] ) ? (string) $settings['rmbg_model'] : 'runware:112@9',
			'models'           => array_values( $settings['models'] ),
		);
	}
}
