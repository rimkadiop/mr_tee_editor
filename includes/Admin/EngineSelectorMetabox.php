<?php
/**
 * Mr. Tee Editor - Engine Selector & Product Configuration Metabox
 *
 * Implements the WooCommerce product-level engine selector:
 * - None (Standard WooCommerce Product)
 * - NBDesigner (Native NBDesigner Canvas & Toolbars)
 * - Mr. Tee Editor (Live In-Page Visual Configurator & SVG Preview Editor)
 *
 * @package MrTeeEditor\Admin
 */

namespace MrTeeEditor\Admin;

use MrTeeEditor\Domain\SceneGraphSchema;
use MrTeeEditor\Registry\FontRegistry;
use MrTeeEditor\Registry\AiRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EngineSelectorMetabox {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_boxes' ) );
		add_action( 'save_post_product', array( __CLASS__, 'save_meta_box' ), 20, 2 );
		add_filter( 'use_block_editor_for_post_type', array( __CLASS__, 'disable_block_editor_for_products' ), 100, 2 );
	}

	/**
	 * Ensure WooCommerce products use the fast native Classic Product Editor even when a theme
	 * (such as Shoptimizer's `shoptimizer_activate_gutenberg_product`) overrides
	 * `WC_Post_Types::gutenberg_can_edit_post_type` at priority 10.
	 *
	 * @param bool   $can_edit  Whether the post type can be edited with the block editor.
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	public static function disable_block_editor_for_products( $can_edit, $post_type ) {
		if ( 'product' === $post_type ) {
			return (bool) apply_filters( 'mr_tee_use_block_editor_for_product', false, $can_edit );
		}
		return $can_edit;
	}

	/**
	 * Add the Mr. Tee Editor metabox to the product editing screen.
	 */
	public static function add_meta_boxes() {
		add_meta_box(
			'mr_tee_editor_config',
			__( 'Mr. Tee Editor — Configurateur Produit', 'mr-tee-editor' ),
			array( __CLASS__, 'render_metabox' ),
			'product',
			'normal',
			'high'
		);
	}

	/**
	 * Render the metabox HTML.
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public static function render_metabox( $post ) {
		wp_nonce_field( 'mr_tee_save_metabox', 'mr_tee_nonce' );

		$config             = SceneGraphSchema::get_product_config( $post->ID, array( 'compile_scene_graph' => false ) );
		$engine             = ! empty( $config['engine'] ) ? $config['engine'] : 'none';
		$is_mr_tee          = ( 'mr_tee_editor' === $engine );
		$fonts              = FontRegistry::get_fonts();
		$allowed_fonts      = VisualPlacementStage::resolve_allowed_fonts( $config, $fonts );
		$thumb_id           = get_post_thumbnail_id( $post->ID );
		$thumb_url          = $thumb_id ? ( wp_get_attachment_image_url( $thumb_id, 'large' ) ?: wp_get_attachment_image_url( $thumb_id, 'full' ) ) : '';
		$thumb_url          = is_string( $thumb_url ) ? SceneGraphSchema::normalize_url_scheme( $thumb_url ) : '';
		$include_wc_gallery = isset( $config['include_wc_gallery_slides'] ) ? (bool) $config['include_wc_gallery_slides'] : true;
		$rep                = ! empty( $config['repeater'] ) && is_array( $config['repeater'] ) ? $config['repeater'] : array();
		$rep_enabled        = ! empty( $rep['enabled'] );

		$svg_font_count    = 0;
		$ttf_font_count    = 0;
		$custom_font_count = 0;
		foreach ( $fonts as $f_data ) {
			if ( ( ! empty( $f_data['font_type'] ) && 'opentype_svg' === $f_data['font_type'] ) || ! empty( $f_data['color_svg'] ) ) {
				$svg_font_count++;
			} else {
				$ttf_font_count++;
			}
			if ( ! empty( $f_data['is_custom'] ) ) {
				$custom_font_count++;
			}
		}

		$print_sides         = ! empty( $config['print_sides'] ) && is_array( $config['print_sides'] ) ? $config['print_sides'] : array();
		$side_export_metrics = ! empty( $config['side_export_metrics'] ) && is_array( $config['side_export_metrics'] ) ? $config['side_export_metrics'] : array();
		$current_preset_id   = ! empty( $config['template_preset'] ) ? (string) $config['template_preset'] : 'classic_custom_text';
		?>
		<div class="mr-tee-admin-wrap" data-product-id="<?php echo esc_attr( $post->ID ); ?>" data-thumb-url="<?php echo esc_url( $thumb_url ); ?>">
			<!-- Engine Mode Selector (Compact Segmented Strip when Mr. Tee Editor is active) -->
			<div class="mr-tee-engine-selector-box <?php echo $is_mr_tee ? 'is-compact' : ''; ?>" id="mr-tee-engine-selector-box">
				<div class="mr-tee-engine-header">
					<strong class="mr-tee-engine-title"><?php esc_html_e( 'Moteur de personnalisation', 'mr-tee-editor' ); ?></strong>
					<p class="mr-tee-engine-subtitle description">
						<?php esc_html_e( 'Choisissez le moteur actif pour ce produit WooCommerce.', 'mr-tee-editor' ); ?>
					</p>
				</div>
				<div class="mr-tee-engine-options">
					<label class="mr-tee-engine-option <?php echo 'none' === $engine ? 'is-selected' : ''; ?>">
						<input type="radio" name="mr_tee_engine_mode" value="none" <?php checked( $engine, 'none' ); ?> />
						<div class="mr-tee-engine-card">
							<span class="dashicons dashicons-products" aria-hidden="true"></span>
							<strong><?php esc_html_e( 'Aucun (Standard)', 'mr-tee-editor' ); ?></strong>
							<span class="mr-tee-engine-card-desc"><?php esc_html_e( 'Produit WooCommerce simple sans personnalisateur', 'mr-tee-editor' ); ?></span>
						</div>
					</label>

					<label class="mr-tee-engine-option <?php echo 'nbdesigner' === $engine ? 'is-selected' : ''; ?>">
						<input type="radio" name="mr_tee_engine_mode" value="nbdesigner" <?php checked( $engine, 'nbdesigner' ); ?> />
						<div class="mr-tee-engine-card">
							<span class="dashicons dashicons-art" aria-hidden="true"></span>
							<strong><?php esc_html_e( 'NBDesigner', 'mr-tee-editor' ); ?></strong>
							<span class="mr-tee-engine-card-desc"><?php esc_html_e( 'Éditeur studio NBDesigner natif', 'mr-tee-editor' ); ?></span>
						</div>
					</label>

					<label class="mr-tee-engine-option <?php echo $is_mr_tee ? 'is-selected' : ''; ?>">
						<input type="radio" name="mr_tee_engine_mode" value="mr_tee_editor" <?php checked( $engine, 'mr_tee_editor' ); ?> />
						<div class="mr-tee-engine-card">
							<span class="dashicons dashicons-edit" aria-hidden="true"></span>
							<strong><?php esc_html_e( 'Mr. Tee Editor', 'mr-tee-editor' ); ?></strong>
							<span class="mr-tee-engine-card-desc"><?php esc_html_e( 'Studio visuel & aperçu en direct sur la fiche produit', 'mr-tee-editor' ); ?></span>
						</div>
					</label>
				</div>
			</div>

			<!-- Mr. Tee Editor Configuration Settings (Disabled & Hidden when engine !== mr_tee_editor) -->
			<div id="mr-tee-settings-panel" class="mr-tee-settings-panel" style="<?php echo $is_mr_tee ? '' : 'display:none;'; ?>">
				<fieldset id="mr-tee-settings-fieldset" class="mr-tee-settings-fieldset" <?php disabled( ! $is_mr_tee ); ?>>
					<!-- Compact Top Navigation Row: 5 Tabs + Dirty Indicator + Inline Preset Loader -->
					<?php
					$ai_models_list = AiRegistry::get_models();
					$can_manage_ai  = current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
					$preview_3d     = SceneGraphSchema::normalize_preview_3d_config( isset( $config['preview_3d'] ) ? $config['preview_3d'] : array() );
					$p3d_enabled    = ! empty( $preview_3d['enabled'] );
					$preview_views  = ( ! empty( $config['preview_views'] ) && is_array( $config['preview_views'] ) ) ? array_values( $config['preview_views'] ) : array();
					?>
					<div class="mr-tee-topbar">
						<div class="mr-tee-tabs-nav" role="tablist" aria-label="<?php esc_attr_e( 'Sections du configurateur', 'mr-tee-editor' ); ?>">
							<button type="button" id="mr-tee-tab-btn-stage" class="mr-tee-tab-btn is-active" data-tab="tab-stage" role="tab" aria-selected="true" aria-controls="tab-stage">
								<span aria-hidden="true">🎨</span> <?php esc_html_e( 'Studio Visuel', 'mr-tee-editor' ); ?>
							</button>
							<button type="button" id="mr-tee-tab-btn-3d" class="mr-tee-tab-btn" data-tab="tab-3d" role="tab" aria-selected="false" aria-controls="tab-3d">
								<span aria-hidden="true">🧊</span> <?php esc_html_e( 'Aperçu 3D', 'mr-tee-editor' ); ?>
								<span class="mr-tee-tab-count mr-tee-tab-3d-badge <?php echo $p3d_enabled ? 'is-on' : ''; ?>" id="mr-tee-tab-3d-badge"><?php echo $p3d_enabled ? esc_html__( 'ON', 'mr-tee-editor' ) : esc_html__( 'OFF', 'mr-tee-editor' ); ?></span>
							</button>
							<button type="button" id="mr-tee-tab-btn-fonts" class="mr-tee-tab-btn" data-tab="tab-fonts" role="tab" aria-selected="false" aria-controls="tab-fonts">
								<span aria-hidden="true">🔤</span> <?php esc_html_e( 'Polices', 'mr-tee-editor' ); ?>
								<span class="mr-tee-tab-count" id="mr-tee-tab-fonts-badge"><?php echo esc_html( count( $allowed_fonts ) ); ?></span>
							</button>
							<?php if ( $can_manage_ai ) : ?>
								<button type="button" id="mr-tee-tab-btn-ai" class="mr-tee-tab-btn" data-tab="tab-ai" role="tab" aria-selected="false" aria-controls="tab-ai">
									<span aria-hidden="true">✨</span> <?php esc_html_e( 'IA', 'mr-tee-editor' ); ?>
									<span class="mr-tee-tab-count" id="mr-tee-tab-ai-badge"><?php echo esc_html( count( $ai_models_list ) ); ?></span>
								</button>
							<?php endif; ?>
							<button type="button" id="mr-tee-tab-btn-export" class="mr-tee-tab-btn" data-tab="tab-export" role="tab" aria-selected="false" aria-controls="tab-export">
								<span aria-hidden="true">⚙️</span> <?php esc_html_e( 'Export & Avancé', 'mr-tee-editor' ); ?>
							</button>
						</div>

						<div class="mr-tee-topbar-right">
							<span class="mr-tee-dirty-badge" id="mr-tee-dirty-badge" hidden aria-live="polite">
								<span class="mr-tee-dirty-dot" aria-hidden="true"></span>
								<?php esc_html_e( 'Non enregistré', 'mr-tee-editor' ); ?>
							</span>

							<div class="mr-tee-preset-bar">
								<label for="mr_tee_template_preset" class="mr-tee-preset-label"><?php esc_html_e( 'Modèle de départ :', 'mr-tee-editor' ); ?></label>
								<select name="mr_tee_preset_choice" id="mr_tee_template_preset" class="mr-tee-preset-select">
									<?php foreach ( SceneGraphSchema::get_presets() as $p_id => $preset ) : ?>
										<option value="<?php echo esc_attr( $p_id ); ?>" <?php selected( $current_preset_id, $p_id ); ?>><?php echo esc_html( $preset['name'] ); ?></option>
									<?php endforeach; ?>
								</select>
								<button type="button" class="button button-small mr-tee-btn-apply-preset" id="mr_tee_btn_apply_preset">
									<?php esc_html_e( 'Appliquer ce modèle', 'mr-tee-editor' ); ?>
								</button>
								<input type="hidden" name="mr_tee_apply_preset" id="mr_tee_apply_preset" value="0" />
							</div>
						</div>
					</div>

					<!-- TAB 1: Visual Studio (Canvas Immediately Above the Fold) -->
					<div id="tab-stage" class="mr-tee-tab-pane is-active" role="tabpanel" aria-labelledby="mr-tee-tab-btn-stage">
						<?php VisualPlacementStage::render_stage( $config, $thumb_url ); ?>
					</div>

					<!-- TAB 2: 3D Preview & UV Map Studio (oframe/ogl) -->
					<div id="tab-3d" class="mr-tee-tab-pane" role="tabpanel" aria-labelledby="mr-tee-tab-btn-3d">
						<?php
						$p3d_shape      = $preview_3d['shape_preset'];
						$p3d_model_url  = $preview_3d['model_url'];
						$p3d_model_fn   = $preview_3d['model_filename'];
						$p3d_target     = $preview_3d['target_mesh'];
						$p3d_finish     = $preview_3d['material_finish'];
						$p3d_base_col   = $preview_3d['base_color'];
						$p3d_accent_col = $preview_3d['accent_color'];
						$p3d_uv_view_id = $preview_3d['uv_view_id'];
						$p3d_uv_tpl_url = $preview_3d['uv_template_url'];
						$p3d_side_map   = ! empty( $preview_3d['side_mesh_map'] ) && is_array( $preview_3d['side_mesh_map'] ) ? $preview_3d['side_mesh_map'] : array();
						$p3d_btn_label  = $preview_3d['button_label'];
						?>
						<div class="mr-tee-3d-admin-shell" id="mr-tee-3d-admin-shell">
							<!-- Top Enable Bar -->
							<div class="mr-tee-3d-admin-header-card">
								<div class="mr-tee-3d-admin-header-main">
									<label class="mr-tee-3d-enable-toggle" for="mr_tee_3d_enabled">
										<input type="hidden" name="mr_tee_config[preview_3d][enabled]" value="0" />
										<input type="checkbox" id="mr_tee_3d_enabled" name="mr_tee_config[preview_3d][enabled]" value="1" <?php checked( $p3d_enabled ); ?> />
										<span class="mr-tee-3d-switch" aria-hidden="true"></span>
										<span>
											<strong><?php esc_html_e( 'Activer l\'aperçu 3D interactif sur la fiche produit', 'mr-tee-editor' ); ?></strong>
											<span class="mr-tee-3d-sub"><?php esc_html_e( 'Ajoute un bouton « Aperçu 3D » en bas de l\'image produit. Chargé uniquement au clic (0 Ko au chargement initial).', 'mr-tee-editor' ); ?></span>
										</span>
									</label>
								</div>
								<div class="mr-tee-3d-header-quick">
									<label for="mr_tee_3d_button_label" class="mr-tee-3d-inline-label">
										<span><?php esc_html_e( 'Libellé du bouton :', 'mr-tee-editor' ); ?></span>
										<input type="text" id="mr_tee_3d_button_label" name="mr_tee_config[preview_3d][button_label]" value="<?php echo esc_attr( $p3d_btn_label ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Aperçu 3D', 'mr-tee-editor' ); ?>" />
									</label>
									<label for="mr_tee_3d_default_open_3d" class="mr-tee-3d-inline-label" style="margin-top:6px;">
										<input type="hidden" name="mr_tee_config[preview_3d][default_open_3d]" value="0" />
										<input type="checkbox" id="mr_tee_3d_default_open_3d" name="mr_tee_config[preview_3d][default_open_3d]" value="1" <?php checked( ! empty( $preview_3d['default_open_3d'] ) ); ?> />
										<span><?php esc_html_e( 'Afficher la vue 3D dès l\'ouverture de la fiche produit (recommandé pour les .glb à carte UV)', 'mr-tee-editor' ); ?></span>
									</label>
								</div>
							</div>

							<div class="mr-tee-3d-admin-grid">
								<!-- Left Column: Live 3D Inspector + UV Map Background Generator -->
								<div class="mr-tee-3d-admin-col-stage">
									<div class="mr-tee-3d-card">
										<div class="mr-tee-3d-card-head">
											<h4><span aria-hidden="true">🧊</span> <?php esc_html_e( 'Inspecteur 3D en Direct', 'mr-tee-editor' ); ?></h4>
											<div class="mr-tee-3d-stage-actions">
												<button type="button" class="button button-small" id="mr_tee_3d_admin_refresh" title="<?php esc_attr_e( 'Rafraîchir le design 2D sur l\'objet 3D', 'mr-tee-editor' ); ?>">↻ <?php esc_html_e( 'Actualiser', 'mr-tee-editor' ); ?></button>
												<button type="button" class="button button-small" id="mr_tee_3d_admin_reset"><?php esc_html_e( '↺ Recentrer', 'mr-tee-editor' ); ?></button>
												<button type="button" class="button button-small" id="mr_tee_3d_admin_spin" aria-pressed="<?php echo ! empty( $preview_3d['auto_rotate'] ) ? 'true' : 'false'; ?>"><?php esc_html_e( '⟳ Rotation', 'mr-tee-editor' ); ?></button>
											</div>
										</div>
										<div class="mr-tee-3d-viewport-box" id="mr-tee-3d-admin-viewport">
											<div class="mr-tee-3d-admin-host" id="mr-tee-3d-admin-host"></div>
											<div class="mr-tee-3d-admin-loader" id="mr-tee-3d-admin-loader" hidden>
												<span class="spinner is-active"></span>
												<span><?php esc_html_e( 'Chargement du modèle 3D...', 'mr-tee-editor' ); ?></span>
											</div>
											<div class="mr-tee-3d-admin-hint"><?php esc_html_e( 'Glissez pour pivoter à 360° · Molette pour zoomer', 'mr-tee-editor' ); ?></div>
										</div>
									</div>

									<!-- UV Map -> 2D Studio Background Bridge -->
									<div class="mr-tee-3d-card mr-tee-3d-uv-card">
										<div class="mr-tee-3d-card-head">
											<h4><span aria-hidden="true">🗺️</span> <?php esc_html_e( 'Carte UV comme Fond du Studio 2D', 'mr-tee-editor' ); ?></h4>
											<span class="mr-tee-3d-uv-dims" id="mr-tee-3d-uv-dims">—</span>
										</div>
										<p class="description">
											<?php esc_html_e( 'La carte UV de la surface imprimable sert directement d\'image de fond dans le Studio Visuel : placez-y vos champs Texte (TTF ou OpenType-SVG 3D), Image ou Image IA comme sur un produit classique.', 'mr-tee-editor' ); ?>
										</p>
										<div class="mr-tee-3d-uv-preview-row">
											<div class="mr-tee-3d-uv-thumb-wrap" id="mr-tee-3d-uv-thumb-wrap">
												<img id="mr-tee-3d-uv-thumb" src="<?php echo esc_url( $p3d_uv_tpl_url ); ?>" alt="" <?php echo '' === $p3d_uv_tpl_url ? 'style="display:none;"' : ''; ?> />
												<span class="mr-tee-3d-uv-placeholder" id="mr-tee-3d-uv-placeholder" <?php echo '' !== $p3d_uv_tpl_url ? 'style="display:none;"' : ''; ?>><?php esc_html_e( 'Aperçu UV généré automatiquement', 'mr-tee-editor' ); ?></span>
											</div>
											<div class="mr-tee-3d-uv-actions">
												<label class="mr-tee-3d-uv-opt">
													<input type="checkbox" id="mr_tee_3d_uv_sync_dims" checked />
													<span><?php esc_html_e( 'Verrouiller automatiquement le ratio et les dimensions physiques (Objet Plat)', 'mr-tee-editor' ); ?></span>
												</label>
												<label class="mr-tee-3d-uv-opt">
													<input type="checkbox" id="mr_tee_3d_uv_auto_zone" checked />
													<span><?php esc_html_e( 'Centrer & orienter automatiquement le 1er champ sur la face avant 3D', 'mr-tee-editor' ); ?></span>
												</label>
												<button type="button" class="button button-primary" id="mr_tee_3d_apply_uv_btn">
													<span aria-hidden="true">🗺️</span> <?php esc_html_e( 'Appliquer la carte UV + Configurer le Studio 2D', 'mr-tee-editor' ); ?>
												</button>
												<button type="button" class="button button-secondary" id="mr_tee_3d_auto_zone_btn">
													<span aria-hidden="true">🎯</span> <?php esc_html_e( 'Auto-centrer le champ actif sur la face avant 3D', 'mr-tee-editor' ); ?>
												</button>
												<button type="button" class="button button-secondary" id="mr_tee_3d_go_studio_btn">
													<?php esc_html_e( 'Ouvrir le Studio Visuel 2D →', 'mr-tee-editor' ); ?>
												</button>
												<span class="mr-tee-3d-status" id="mr-tee-3d-uv-status" aria-live="polite"></span>
											</div>
										</div>
										<input type="hidden" id="mr_tee_3d_uv_template_url" name="mr_tee_config[preview_3d][uv_template_url]" value="<?php echo esc_url( $p3d_uv_tpl_url ); ?>" />
									</div>
								</div>

								<!-- Right Column: Model Picker, Custom GLB Upload, Mesh Mapping & Material Controls -->
								<div class="mr-tee-3d-admin-col-controls">
									<!-- 1. 3D Object Source -->
									<div class="mr-tee-3d-card">
										<h4><?php esc_html_e( '1. Modèle 3D de l\'objet', 'mr-tee-editor' ); ?></h4>
										<div class="mr-tee-3d-shape-grid" role="radiogroup" aria-label="<?php esc_attr_e( 'Forme 3D du produit', 'mr-tee-editor' ); ?>">
											<label class="mr-tee-3d-shape-card <?php echo 'mug_11oz' === $p3d_shape ? 'is-selected' : ''; ?>">
												<input type="radio" name="mr_tee_config[preview_3d][shape_preset]" value="mug_11oz" <?php checked( $p3d_shape, 'mug_11oz' ); ?> />
												<span class="mr-tee-3d-shape-icon" aria-hidden="true">☕</span>
												<strong><?php esc_html_e( 'Mug 330ml', 'mr-tee-editor' ); ?></strong>
												<small><?php esc_html_e( 'Wrap 20×9.5 cm', 'mr-tee-editor' ); ?></small>
											</label>
											<label class="mr-tee-3d-shape-card <?php echo 'tumbler' === $p3d_shape ? 'is-selected' : ''; ?>">
												<input type="radio" name="mr_tee_config[preview_3d][shape_preset]" value="tumbler" <?php checked( $p3d_shape, 'tumbler' ); ?> />
												<span class="mr-tee-3d-shape-icon" aria-hidden="true">🧴</span>
												<strong><?php esc_html_e( 'Gourde / Tumbler', 'mr-tee-editor' ); ?></strong>
												<small><?php esc_html_e( 'Wrap 360° 22×13 cm', 'mr-tee-editor' ); ?></small>
											</label>
											<label class="mr-tee-3d-shape-card <?php echo 'flat_3d' === $p3d_shape ? 'is-selected' : ''; ?>">
												<input type="radio" name="mr_tee_config[preview_3d][shape_preset]" value="flat_3d" <?php checked( $p3d_shape, 'flat_3d' ); ?> />
												<span class="mr-tee-3d-shape-icon" aria-hidden="true">📇</span>
												<strong><?php esc_html_e( 'Objet Plat / Cadre', 'mr-tee-editor' ); ?></strong>
												<small><?php esc_html_e( 'Recto / Verso 3D', 'mr-tee-editor' ); ?></small>
											</label>
											<label class="mr-tee-3d-shape-card <?php echo 'custom_glb' === $p3d_shape ? 'is-selected' : ''; ?>">
												<input type="radio" name="mr_tee_config[preview_3d][shape_preset]" value="custom_glb" <?php checked( $p3d_shape, 'custom_glb' ); ?> />
												<span class="mr-tee-3d-shape-icon" aria-hidden="true">📦</span>
												<strong><?php esc_html_e( 'Fichier .glb Perso', 'mr-tee-editor' ); ?></strong>
												<small><?php esc_html_e( 'Export Blender glTF', 'mr-tee-editor' ); ?></small>
											</label>
										</div>

										<!-- Custom GLB Upload Panel -->
										<div class="mr-tee-3d-glb-panel" id="mr-tee-3d-glb-panel" <?php echo 'custom_glb' === $p3d_shape ? '' : 'style="display:none;"'; ?>>
											<div class="mr-tee-3d-glb-upload-row">
												<input type="file" id="mr_tee_3d_glb_file" accept=".glb,.gltf" class="screen-reader-text" />
												<button type="button" class="button button-primary" id="mr_tee_3d_glb_upload_btn">
													<span aria-hidden="true">📤</span> <?php esc_html_e( 'Importer un modèle 3D (.glb / .gltf)', 'mr-tee-editor' ); ?>
												</button>
												<span class="mr-tee-3d-glb-filename" id="mr-tee-3d-glb-filename">
													<?php echo '' !== $p3d_model_fn ? esc_html( $p3d_model_fn ) : ( '' !== $p3d_model_url ? esc_html( basename( wp_parse_url( $p3d_model_url, PHP_URL_PATH ) ) ) : esc_html__( 'Aucun fichier importé', 'mr-tee-editor' ) ); ?>
												</span>
											</div>
											<div class="mr-tee-3d-glb-url-row">
												<label for="mr_tee_3d_model_url"><?php esc_html_e( 'Ou URL directe du fichier .glb :', 'mr-tee-editor' ); ?></label>
												<div class="mr-tee-3d-url-input-group">
													<input type="url" id="mr_tee_3d_model_url" name="mr_tee_config[preview_3d][model_url]" value="<?php echo esc_url( $p3d_model_url ); ?>" placeholder="https://.../mon-objet.glb" class="regular-text" />
													<button type="button" class="button button-small" id="mr_tee_3d_load_url_btn"><?php esc_html_e( 'Charger', 'mr-tee-editor' ); ?></button>
												</div>
												<input type="hidden" id="mr_tee_3d_model_filename" name="mr_tee_config[preview_3d][model_filename]" value="<?php echo esc_attr( $p3d_model_fn ); ?>" />
											</div>
											<p class="description">
												<?php esc_html_e( 'Astuce Blender : séparez la surface imprimable en un mesh distinct avec UV déplié (0..1), puis exportez en glTF Binary (.glb).', 'mr-tee-editor' ); ?>
											</p>
											<span class="mr-tee-3d-status" id="mr-tee-3d-glb-status" aria-live="polite"></span>
										</div>
									</div>

									<!-- 2. Printable Mesh & UV Source Mapping -->
									<div class="mr-tee-3d-card">
										<h4><?php esc_html_e( '2. Zone Imprimable (Mesh UV)', 'mr-tee-editor' ); ?></h4>
										<div class="mr-tee-3d-field-row">
											<label for="mr_tee_3d_target_mesh_select"><?php esc_html_e( 'Mesh imprimable détecté :', 'mr-tee-editor' ); ?></label>
											<div class="mr-tee-3d-mesh-picker-row">
												<select id="mr_tee_3d_target_mesh_select" class="mr-tee-3d-select">
													<option value="<?php echo esc_attr( $p3d_target ); ?>"><?php echo esc_html( $p3d_target ); ?></option>
												</select>
												<button type="button" class="button button-small" id="mr_tee_3d_highlight_mesh_btn" aria-pressed="false" title="<?php esc_attr_e( 'Surligner la surface imprimable en bleu sur l\'objet 3D', 'mr-tee-editor' ); ?>">
													<span aria-hidden="true">🔦</span> <?php esc_html_e( 'Surligner', 'mr-tee-editor' ); ?>
												</button>
											</div>
											<input type="hidden" id="mr_tee_3d_target_mesh" name="mr_tee_config[preview_3d][target_mesh]" value="<?php echo esc_attr( $p3d_target ); ?>" />
										</div>

										<div class="mr-tee-3d-field-row">
											<label for="mr_tee_3d_uv_view_id"><?php esc_html_e( 'Vue 2D source pour la texture UV :', 'mr-tee-editor' ); ?></label>
											<select id="mr_tee_3d_uv_view_id" name="mr_tee_config[preview_3d][uv_view_id]" class="mr-tee-3d-select">
												<option value="" <?php selected( $p3d_uv_view_id, '' ); ?>><?php esc_html_e( 'Automatique (Vue principale de la face)', 'mr-tee-editor' ); ?></option>
												<?php foreach ( $preview_views as $pv ) : ?>
													<?php $pvid = ! empty( $pv['id'] ) ? $pv['id'] : ''; ?>
													<?php if ( '' !== $pvid ) : ?>
														<option value="<?php echo esc_attr( $pvid ); ?>" <?php selected( $p3d_uv_view_id, $pvid ); ?>><?php echo esc_html( ! empty( $pv['label'] ) ? $pv['label'] : $pvid ); ?></option>
													<?php endif; ?>
												<?php endforeach; ?>
											</select>
											<p class="description"><?php esc_html_e( 'Laissez sur Automatique si la vue principale utilise la carte UV, ou choisissez une vue UV dédiée si votre 1ère slide est une photo studio.', 'mr-tee-editor' ); ?></p>
										</div>

										<!-- Optional Multi-Side Mesh Mapping (auto-populated by JS when >1 print side) -->
										<div class="mr-tee-3d-sidemap-wrap" id="mr-tee-3d-sidemap-wrap" <?php echo count( $print_sides ) > 1 ? '' : 'style="display:none;"'; ?>>
											<label class="mr-tee-3d-sublabel"><?php esc_html_e( 'Correspondance Faces → Meshes (Multi-faces) :', 'mr-tee-editor' ); ?></label>
											<div id="mr-tee-3d-sidemap-list" class="mr-tee-3d-sidemap-list"></div>
											<input type="hidden" id="mr_tee_3d_side_mesh_map" name="mr_tee_config[preview_3d][side_mesh_map]" value="<?php echo esc_attr( wp_json_encode( $p3d_side_map ) ); ?>" />
										</div>
									</div>

									<!-- 3. Material Finish & Colors -->
									<div class="mr-tee-3d-card">
										<h4><?php esc_html_e( '3. Matériau & Couleurs de l\'Objet', 'mr-tee-editor' ); ?></h4>
										<div class="mr-tee-3d-controls-grid">
											<div class="mr-tee-3d-field-row">
												<label for="mr_tee_3d_material_finish"><?php esc_html_e( 'Finition de surface', 'mr-tee-editor' ); ?></label>
												<select id="mr_tee_3d_material_finish" name="mr_tee_config[preview_3d][material_finish]" class="mr-tee-3d-select">
													<option value="ceramic_gloss" <?php selected( $p3d_finish, 'ceramic_gloss' ); ?>><?php esc_html_e( '✨ Céramique brillante (Mug / Émail)', 'mr-tee-editor' ); ?></option>
													<option value="matte_cotton" <?php selected( $p3d_finish, 'matte_cotton' ); ?>><?php esc_html_e( '🧵 Mat / Coton / Papier', 'mr-tee-editor' ); ?></option>
													<option value="brushed_metal" <?php selected( $p3d_finish, 'brushed_metal' ); ?>><?php esc_html_e( '🪙 Métal brossé (Gourde / Plaque Alu)', 'mr-tee-editor' ); ?></option>
												</select>
											</div>

											<div class="mr-tee-3d-color-pair">
												<div class="mr-tee-3d-field-row">
													<label for="mr_tee_3d_base_color"><?php esc_html_e( 'Couleur du corps', 'mr-tee-editor' ); ?></label>
													<input type="color" id="mr_tee_3d_base_color" name="mr_tee_config[preview_3d][base_color]" value="<?php echo esc_attr( $p3d_base_col ); ?>" class="mr-tee-3d-color-input" />
												</div>
												<div class="mr-tee-3d-field-row">
													<label for="mr_tee_3d_accent_color"><?php esc_html_e( 'Anse / Intérieur / Bord', 'mr-tee-editor' ); ?></label>
													<input type="color" id="mr_tee_3d_accent_color" name="mr_tee_config[preview_3d][accent_color]" value="<?php echo esc_attr( $p3d_accent_col ); ?>" class="mr-tee-3d-color-input" />
												</div>
											</div>
										</div>

										<label class="mr-tee-3d-checkbox-row" for="mr_tee_3d_auto_rotate">
											<input type="hidden" name="mr_tee_config[preview_3d][auto_rotate]" value="0" />
											<input type="checkbox" id="mr_tee_3d_auto_rotate" name="mr_tee_config[preview_3d][auto_rotate]" value="1" <?php checked( ! empty( $preview_3d['auto_rotate'] ) ); ?> />
											<span><?php esc_html_e( 'Rotation automatique lente à l\'ouverture (s\'arrête au toucher)', 'mr-tee-editor' ); ?></span>
										</label>

										<!-- Fine UV Calibration Drawer -->
										<details class="mr-tee-3d-uv-advanced">
											<summary><?php esc_html_e( 'Réglages UV avancés (modèles .glb personnalisés)', 'mr-tee-editor' ); ?></summary>
											<div class="mr-tee-3d-uv-advanced-body">
												<label class="mr-tee-3d-checkbox-row" for="mr_tee_3d_uv_flip_y">
													<input type="hidden" name="mr_tee_config[preview_3d][uv_flip_y]" value="0" />
													<input type="checkbox" id="mr_tee_3d_uv_flip_y" name="mr_tee_config[preview_3d][uv_flip_y]" value="1" <?php checked( ! empty( $preview_3d['uv_flip_y'] ) ); ?> />
													<span><?php esc_html_e( 'Inverser l\'axe vertical UV (Flip Y)', 'mr-tee-editor' ); ?></span>
												</label>
												<div class="mr-tee-3d-uv-nums">
													<label>
														<span><?php esc_html_e( 'Décalage X', 'mr-tee-editor' ); ?></span>
														<input type="number" step="0.01" min="-1" max="1" id="mr_tee_3d_uv_offset_x" name="mr_tee_config[preview_3d][uv_offset_x]" value="<?php echo esc_attr( $preview_3d['uv_offset_x'] ); ?>" />
													</label>
													<label>
														<span><?php esc_html_e( 'Décalage Y', 'mr-tee-editor' ); ?></span>
														<input type="number" step="0.01" min="-1" max="1" id="mr_tee_3d_uv_offset_y" name="mr_tee_config[preview_3d][uv_offset_y]" value="<?php echo esc_attr( $preview_3d['uv_offset_y'] ); ?>" />
													</label>
													<label>
														<span><?php esc_html_e( 'Échelle X', 'mr-tee-editor' ); ?></span>
														<input type="number" step="0.05" min="0.1" max="4" id="mr_tee_3d_uv_scale_x" name="mr_tee_config[preview_3d][uv_scale_x]" value="<?php echo esc_attr( $preview_3d['uv_scale_x'] ); ?>" />
													</label>
													<label>
														<span><?php esc_html_e( 'Échelle Y', 'mr-tee-editor' ); ?></span>
														<input type="number" step="0.05" min="0.1" max="4" id="mr_tee_3d_uv_scale_y" name="mr_tee_config[preview_3d][uv_scale_y]" value="<?php echo esc_attr( $preview_3d['uv_scale_y'] ); ?>" />
													</label>
												</div>
												<button type="button" class="button button-small" id="mr_tee_3d_uv_reset_btn"><?php esc_html_e( 'Réinitialiser le calibrage UV', 'mr-tee-editor' ); ?></button>
											</div>
										</details>
									</div>
								</div>
							</div>
						</div>
					</div>

					<!-- TAB 2: All Font Management (Allowed Fonts + Uploader + Interactive Searchable Library) -->
					<div id="tab-fonts" class="mr-tee-tab-pane" role="tabpanel" aria-labelledby="mr-tee-tab-btn-fonts">
						<!-- 2A. Allowed Fonts & Display Order -->
						<div class="mr-tee-allowed-fonts-card" id="mr-tee-allowed-fonts-card">
							<div class="mr-tee-allowed-fonts-header">
								<div>
									<h4 class="mr-tee-allowed-fonts-title">
										<span aria-hidden="true">🔤</span> <?php esc_html_e( 'Polices Autorisées & Ordre d\'Affichage', 'mr-tee-editor' ); ?>
									</h4>
									<p class="mr-tee-allowed-fonts-desc">
										<?php esc_html_e( 'Seules les polices listées ci-dessous sont chargées sur cette fiche produit pour un affichage rapide. La police #1 est utilisée par défaut pour les nouveaux champs.', 'mr-tee-editor' ); ?>
									</p>
								</div>
								<div class="mr-tee-allowed-fonts-stats">
									<span id="mr-tee-allowed-fonts-count"><?php echo esc_html( count( $allowed_fonts ) ); ?></span> <?php esc_html_e( 'police(s) active(s)', 'mr-tee-editor' ); ?>
								</div>
							</div>

							<div class="mr-tee-allowed-fonts-list" id="mr-tee-allowed-fonts-list">
								<?php foreach ( $allowed_fonts as $order_idx => $af_id ) : ?>
									<?php
									$f_info      = isset( $fonts[ $af_id ] ) ? $fonts[ $af_id ] : array( 'name' => $af_id, 'font_type' => 'ttf' );
									$is_svg      = ( ! empty( $f_info['font_type'] ) && 'opentype_svg' === $f_info['font_type'] ) || ! empty( $f_info['color_svg'] );
									$is_default  = ( 0 === $order_idx );
									$f_thumb_url = ! empty( $f_info['thumb_url'] ) ? SceneGraphSchema::normalize_url_scheme( $f_info['thumb_url'] ) : '';
									?>
									<div class="mr-tee-allowed-font-item <?php echo $is_default ? 'is-default-font' : ''; ?>" data-font-id="<?php echo esc_attr( $af_id ); ?>">
										<div class="mr-tee-allowed-font-info">
											<span class="mr-tee-font-order-badge <?php echo $is_default ? 'is-default' : 'is-option'; ?>">
												<?php echo $is_default ? esc_html__( '#1 DÉFAUT', 'mr-tee-editor' ) : esc_html( '#' . ( $order_idx + 1 ) . ' OPTION' ); ?>
											</span>
											<span class="mr-tee-font-type-pill <?php echo $is_svg ? 'is-svg' : 'is-ttf'; ?>">
												<?php echo $is_svg ? 'SVG 3D' : 'TTF'; ?>
											</span>
											<?php if ( ! empty( $f_thumb_url ) ) : ?>
												<img src="<?php echo esc_url( $f_thumb_url ); ?>" alt="" loading="lazy" decoding="async" class="mr-tee-font-mini-thumb" />
											<?php endif; ?>
											<strong class="mr-tee-font-name-label"><?php echo esc_html( $f_info['name'] ); ?></strong>
										</div>
										<div class="mr-tee-allowed-font-actions">
											<button type="button" class="mr-tee-btn-font-action mr-tee-btn-font-up" title="<?php esc_attr_e( 'Monter', 'mr-tee-editor' ); ?>" aria-label="<?php esc_attr_e( 'Monter cette police', 'mr-tee-editor' ); ?>" <?php echo $is_default ? 'disabled' : ''; ?>>▲</button>
											<button type="button" class="mr-tee-btn-font-action mr-tee-btn-font-down" title="<?php esc_attr_e( 'Descendre', 'mr-tee-editor' ); ?>" aria-label="<?php esc_attr_e( 'Descendre cette police', 'mr-tee-editor' ); ?>" <?php echo ( $order_idx === count( $allowed_fonts ) - 1 ) ? 'disabled' : ''; ?>>▼</button>
											<button type="button" class="mr-tee-btn-font-action mr-tee-btn-font-delete" title="<?php esc_attr_e( 'Retirer cette police', 'mr-tee-editor' ); ?>" aria-label="<?php esc_attr_e( 'Retirer cette police', 'mr-tee-editor' ); ?>" <?php echo ( count( $allowed_fonts ) <= 1 ) ? 'disabled' : ''; ?>>✕</button>
										</div>
									</div>
								<?php endforeach; ?>
							</div>

							<input type="hidden" name="mr_tee_config[allowed_fonts]" id="mr_tee_allowed_fonts_json" value="<?php echo esc_attr( wp_json_encode( array_values( $allowed_fonts ) ) ); ?>" />

							<div class="mr-tee-allowed-fonts-toolbar">
								<div class="mr-tee-add-font-controls">
									<label for="mr_tee_add_font_picker" class="screen-reader-text"><?php esc_html_e( 'Choisir une police à ajouter', 'mr-tee-editor' ); ?></label>
									<select id="mr_tee_add_font_picker" class="mr-tee-add-font-picker">
										<option value=""><?php esc_html_e( '-- Choisir une police à ajouter --', 'mr-tee-editor' ); ?></option>
										<optgroup label="<?php esc_attr_e( 'Polices OpenType-SVG', 'mr-tee-editor' ); ?>">
											<?php foreach ( $fonts as $f_id => $f_data ) : ?>
												<?php $is_svg_picker = ( ! empty( $f_data['font_type'] ) && 'opentype_svg' === $f_data['font_type'] ) || ! empty( $f_data['color_svg'] ); ?>
												<?php if ( $is_svg_picker ) : ?>
													<?php $in_allowed = in_array( $f_id, $allowed_fonts, true ); ?>
													<option value="<?php echo esc_attr( $f_id ); ?>" <?php echo $in_allowed ? 'disabled' : ''; ?>><?php echo esc_html( trim( $f_data['name'] ) . ( $in_allowed ? ' (déjà active)' : '' ) ); ?></option>
												<?php endif; ?>
											<?php endforeach; ?>
										</optgroup>
										<optgroup label="<?php esc_attr_e( 'Polices Stylisées TTF', 'mr-tee-editor' ); ?>">
											<?php foreach ( $fonts as $f_id => $f_data ) : ?>
												<?php $is_svg_picker = ( ! empty( $f_data['font_type'] ) && 'opentype_svg' === $f_data['font_type'] ) || ! empty( $f_data['color_svg'] ); ?>
												<?php if ( ! $is_svg_picker ) : ?>
													<?php $in_allowed = in_array( $f_id, $allowed_fonts, true ); ?>
													<option value="<?php echo esc_attr( $f_id ); ?>" <?php echo $in_allowed ? 'disabled' : ''; ?>><?php echo esc_html( trim( $f_data['name'] ) . ( $in_allowed ? ' (déjà active)' : '' ) ); ?></option>
												<?php endif; ?>
											<?php endforeach; ?>
										</optgroup>
									</select>
									<button type="button" class="button button-primary" id="mr_tee_btn_add_allowed_font">
										+ <?php esc_html_e( 'Ajouter', 'mr-tee-editor' ); ?>
									</button>
								</div>

								<div class="mr-tee-allowed-font-presets">
									<span class="mr-tee-fast-label"><?php esc_html_e( 'Raccourcis :', 'mr-tee-editor' ); ?></span>
									<button type="button" class="button button-small" id="mr_tee_preset_only_first" title="<?php esc_attr_e( 'Conserver uniquement la police #1', 'mr-tee-editor' ); ?>">
										<span aria-hidden="true">🎯</span> <?php esc_html_e( 'Police #1 Seule', 'mr-tee-editor' ); ?>
									</button>
									<button type="button" class="button button-small" id="mr_tee_preset_all_svg" title="<?php esc_attr_e( 'Sélectionner toutes les polices OpenType-SVG', 'mr-tee-editor' ); ?>">
										<span aria-hidden="true">✨</span> <span id="mr-tee-svg-fonts-total-count"><?php echo esc_html( $svg_font_count ); ?></span> <?php esc_html_e( 'Polices OpenType-SVG', 'mr-tee-editor' ); ?>
									</button>
									<button type="button" class="button button-small" id="mr_tee_preset_all_fonts" title="<?php esc_attr_e( 'Activer toutes les polices de la boutique', 'mr-tee-editor' ); ?>">
										<span aria-hidden="true">🔤</span> <?php esc_html_e( 'Toutes les polices', 'mr-tee-editor' ); ?>
									</button>
								</div>
							</div>
						</div>

						<!-- 2B. Font Importer (.ttf, .otf, .zip) -->
						<div class="mr-tee-fonts-library-panel">
							<div class="mr-tee-font-upload-card">
								<span class="dashicons dashicons-cloud-upload mr-tee-upload-icon" aria-hidden="true"></span>
								<h4><?php esc_html_e( 'Importer une Nouvelle Police (.ttf, .otf, .zip)', 'mr-tee-editor' ); ?></h4>
								<p class="description">
									<?php esc_html_e( 'Glissez-déposez ou sélectionnez une police standard (TTF/OTF) ou OpenType-SVG couleur. Les nouvelles polices sont automatiquement ajoutées aux polices autorisées de ce produit.', 'mr-tee-editor' ); ?>
								</p>
								<div class="mr-tee-upload-controls">
									<input type="file" id="mr_tee_tab2_font_input" accept=".ttf,.otf,.zip" class="screen-reader-text" />
									<button type="button" class="button button-primary" id="mr_tee_tab2_btn_select">
										<span aria-hidden="true">📤</span> <?php esc_html_e( 'Choisir un fichier (.ttf, .otf, .zip)', 'mr-tee-editor' ); ?>
									</button>
									<span id="mr_tee_tab2_file_name" class="mr-tee-upload-filename"></span>
									<button type="button" class="button button-secondary" id="mr_tee_tab2_btn_upload" style="display:none;">
										<span aria-hidden="true">⚡</span> <?php esc_html_e( 'Analyser et Enregistrer', 'mr-tee-editor' ); ?>
									</button>
								</div>
								<div id="mr_tee_tab2_upload_status" class="mr-tee-upload-status" aria-live="polite"></div>
							</div>

							<!-- 2C. Full Interactive Registered Font Library Grid (Click any card to activate/deactivate) -->
							<div class="mr-tee-library-header">
								<div>
									<h4><?php esc_html_e( 'Bibliothèque Complète de Polices', 'mr-tee-editor' ); ?> (<span id="mr-tee-library-visible-count"><?php echo esc_html( count( $fonts ) ); ?></span>/<span id="mr-tee-library-total-count"><?php echo esc_html( count( $fonts ) ); ?></span>)</h4>
									<p class="description mr-tee-library-hint"><?php esc_html_e( 'Cliquez sur une carte pour l\'activer ou la retirer instantanément de ce produit.', 'mr-tee-editor' ); ?></p>
								</div>
								<button type="button" class="button button-small" id="mr-tee-btn-back-to-studio">
									← <?php esc_html_e( 'Retour au Studio Visuel', 'mr-tee-editor' ); ?>
								</button>
							</div>

							<div class="mr-tee-library-filters" id="mr-tee-library-filters">
								<div class="mr-tee-library-search-wrap">
									<label for="mr_tee_font_lib_search" class="screen-reader-text"><?php esc_html_e( 'Rechercher une police', 'mr-tee-editor' ); ?></label>
									<input
										type="search"
										id="mr_tee_font_lib_search"
										class="mr-tee-library-search-input"
										placeholder="<?php esc_attr_e( 'Rechercher une police (ex : Bebas, Mario, Pacifico)...', 'mr-tee-editor' ); ?>"
										autocomplete="off"
									/>
								</div>
								<div class="mr-tee-library-filter-pills" role="group" aria-label="<?php esc_attr_e( 'Filtrer la bibliothèque de polices', 'mr-tee-editor' ); ?>">
									<button type="button" class="mr-tee-filter-pill is-active" data-filter="all"><?php esc_html_e( 'Toutes', 'mr-tee-editor' ); ?></button>
									<button type="button" class="mr-tee-filter-pill" data-filter="svg"><?php esc_html_e( 'SVG 3D', 'mr-tee-editor' ); ?></button>
									<button type="button" class="mr-tee-filter-pill" data-filter="ttf"><?php esc_html_e( 'TTF', 'mr-tee-editor' ); ?></button>
									<button type="button" class="mr-tee-filter-pill" data-filter="active"><?php esc_html_e( 'Actives', 'mr-tee-editor' ); ?></button>
									<button type="button" class="mr-tee-filter-pill" data-filter="custom"><?php esc_html_e( 'Perso', 'mr-tee-editor' ); ?></button>
								</div>
							</div>

							<div class="mr-tee-fonts-library-grid" id="mr-tee-fonts-library-grid">
								<?php foreach ( $fonts as $f_id => $f_data ) : ?>
									<?php
									$is_svg_card   = ( ! empty( $f_data['font_type'] ) && 'opentype_svg' === $f_data['font_type'] ) || ! empty( $f_data['color_svg'] );
									$is_custom     = ! empty( $f_data['is_custom'] );
									$is_allowed    = in_array( $f_id, $allowed_fonts, true );
									$card_thumb    = ! empty( $f_data['thumb_url'] ) ? SceneGraphSchema::normalize_url_scheme( $f_data['thumb_url'] ) : '';
									$card_family   = ! empty( $f_data['family'] ) ? str_replace( array( "'", '"' ), '', $f_data['family'] ) : 'sans-serif';
									$card_file     = ! empty( $f_data['file'] ) ? $f_data['file'] : $f_id;
									$search_hay    = strtolower( $f_data['name'] . ' ' . $card_file . ' ' . $f_id );
									?>
									<div
										class="mr-tee-font-lib-card <?php echo $is_svg_card ? 'is-svg' : 'is-ttf'; ?> <?php echo $is_allowed ? 'is-allowed' : ''; ?>"
										data-font-id="<?php echo esc_attr( $f_id ); ?>"
										data-font-type="<?php echo $is_svg_card ? 'svg' : 'ttf'; ?>"
										data-is-custom="<?php echo $is_custom ? '1' : '0'; ?>"
										data-is-allowed="<?php echo $is_allowed ? '1' : '0'; ?>"
										data-search="<?php echo esc_attr( $search_hay ); ?>"
									>
										<button
											type="button"
											class="mr-tee-font-lib-toggle"
											data-font-id="<?php echo esc_attr( $f_id ); ?>"
											aria-pressed="<?php echo $is_allowed ? 'true' : 'false'; ?>"
										>
											<span class="mr-tee-font-lib-preview">
												<?php if ( ! empty( $card_thumb ) ) : ?>
													<img src="<?php echo esc_url( $card_thumb ); ?>" alt="" loading="lazy" decoding="async" />
												<?php else : ?>
													<span class="mr-tee-font-lib-sample" style="font-family: '<?php echo esc_attr( $card_family ); ?>', sans-serif;">Aa</span>
												<?php endif; ?>
											</span>
											<span class="mr-tee-font-lib-meta">
												<strong><?php echo esc_html( $f_data['name'] ); ?></strong>
												<span class="mr-tee-font-lib-file"><?php echo esc_html( $card_file ); ?></span>
											</span>
											<span class="mr-tee-font-lib-badges">
												<span class="mr-tee-font-type-pill <?php echo $is_svg_card ? 'is-svg' : 'is-ttf'; ?>">
													<?php echo $is_svg_card ? 'SVG' : 'TTF'; ?>
												</span>
												<span class="mr-tee-font-lib-state">
													<?php echo $is_allowed ? esc_html__( '✓ Active', 'mr-tee-editor' ) : esc_html__( '+ Activer', 'mr-tee-editor' ); ?>
												</span>
											</span>
										</button>
										<?php if ( $is_custom ) : ?>
											<button
												type="button"
												class="mr-tee-btn-delete-custom-font"
												data-font-id="<?php echo esc_attr( $f_id ); ?>"
												data-font-name="<?php echo esc_attr( $f_data['name'] ); ?>"
												title="<?php esc_attr_e( 'Supprimer définitivement cette police personnalisée', 'mr-tee-editor' ); ?>"
												aria-label="<?php echo esc_attr( sprintf( __( 'Supprimer définitivement %s', 'mr-tee-editor' ), $f_data['name'] ) ); ?>"
											>✕</button>
										<?php endif; ?>
									</div>
								<?php endforeach; ?>
							</div>
							<p class="mr-tee-library-empty" id="mr-tee-library-empty" hidden>
								<?php esc_html_e( 'Aucune police ne correspond à ce filtre.', 'mr-tee-editor' ); ?>
							</p>
						</div>
					</div>

					<?php if ( $can_manage_ai ) : ?>
						<!-- TAB 3: Dedicated AI Manager (Runware API Key + Multi-Model Library, just like Font Manager) -->
						<div id="tab-ai" class="mr-tee-tab-pane" role="tabpanel" aria-labelledby="mr-tee-tab-btn-ai">
							<?php AiSettingsPage::render_manager_panel( 'metabox' ); ?>
						</div>
					<?php endif; ?>

					<!-- TAB 4: Export, Gallery, NBDesigner Bridge & Advanced Repeater -->
					<div id="tab-export" class="mr-tee-tab-pane" role="tabpanel" aria-labelledby="mr-tee-tab-btn-export">
						<!-- 3A. Read-Only Summary of Configured Print Sides & Export Resolutions -->
						<div class="mr-tee-export-card">
							<div class="mr-tee-export-card-header">
								<h4><?php esc_html_e( 'Résumé des Faces d\'Impression & Résolutions', 'mr-tee-editor' ); ?></h4>
								<span class="description"><?php esc_html_e( 'Modifiez les dimensions physiques et la résolution DPI depuis le Studio Visuel (Format & Dimensions).', 'mr-tee-editor' ); ?></span>
							</div>
							<div id="mr-tee-export-sides-summary" class="mr-tee-export-sides-summary">
								<?php foreach ( $print_sides as $side ) : ?>
									<?php
									$sid     = ! empty( $side['id'] ) ? $side['id'] : 'front';
									$metrics = isset( $side_export_metrics[ $sid ] ) ? $side_export_metrics[ $sid ] : null;
									$s_type  = ( isset( $side['product_type'] ) && 'flat_object' === $side['product_type'] )
										? __( 'Objet plat', 'mr-tee-editor' )
										: __( 'Vêtement', 'mr-tee-editor' );
									$s_unit  = ! empty( $side['print_unit'] ) ? $side['print_unit'] : 'cm';
									$s_dpi   = isset( $side['dpi'] ) ? intval( $side['dpi'] ) : 300;
									?>
									<div class="mr-tee-export-side-row">
										<div class="mr-tee-export-side-name">
											<strong><?php echo esc_html( ! empty( $side['label'] ) ? $side['label'] : $sid ); ?></strong>
											<span class="mr-tee-export-type-tag"><?php echo esc_html( $s_type ); ?></span>
										</div>
										<div class="mr-tee-export-side-specs">
											<span><?php echo esc_html( sprintf( __( 'Surface : %s × %s %s', 'mr-tee-editor' ), $side['print_real_width'], $side['print_real_height'], $s_unit ) ); ?></span>
											<span aria-hidden="true">·</span>
											<span><?php echo esc_html( $s_dpi . ' DPI' ); ?></span>
											<?php if ( $metrics ) : ?>
												<span aria-hidden="true">·</span>
												<strong class="mr-tee-export-px"><?php echo esc_html( sprintf( __( 'Export : %s × %s %s (%d × %d px)', 'mr-tee-editor' ), $metrics['print_real_width'], $metrics['print_real_height'], $s_unit, $metrics['width_px'], $metrics['height_px'] ) ); ?></strong>
											<?php endif; ?>
											<button type="button" class="button button-small mr-tee-btn-edit-side-dims" data-side-id="<?php echo esc_attr( $sid ); ?>">
												<?php esc_html_e( 'Modifier →', 'mr-tee-editor' ); ?>
											</button>
										</div>
									</div>
								<?php endforeach; ?>
							</div>
						</div>

						<!-- 3B. Storefront Gallery & NBDesigner Bridge -->
						<div class="mr-tee-export-card">
							<h4><?php esc_html_e( 'Passerelle NBDesigner & Galerie Storefront', 'mr-tee-editor' ); ?></h4>
							<table class="form-table mr-tee-compact-table">
								<tr>
									<th><label for="mr_tee_nbd_handshake"><?php esc_html_e( 'Bridge NBDesigner', 'mr-tee-editor' ); ?></label></th>
									<td>
										<label class="mr-tee-checkbox-label">
											<input type="hidden" name="mr_tee_config[nbd_handshake]" value="0" />
											<input type="checkbox" id="mr_tee_nbd_handshake" name="mr_tee_config[nbd_handshake]" value="1" <?php checked( ! empty( $config['nbd_handshake'] ) ); ?> />
											<span><?php esc_html_e( 'Générer les artefacts NBDesigner à la commande (frame_0.png, frame_0.svg, config.json, option.json, nbd_data)', 'mr-tee-editor' ); ?></span>
										</label>
									</td>
								</tr>
								<tr>
									<th><label for="mr_tee_include_wc_gallery"><?php esc_html_e( 'Galerie Storefront', 'mr-tee-editor' ); ?></label></th>
									<td>
										<label class="mr-tee-checkbox-label">
											<input type="hidden" name="mr_tee_config[include_wc_gallery_slides]" value="0" />
											<input
												type="checkbox"
												id="mr_tee_include_wc_gallery"
												name="mr_tee_config[include_wc_gallery_slides]"
												value="1"
												<?php checked( $include_wc_gallery ); ?>
											/>
											<span><?php esc_html_e( 'Inclure les autres photos de la galerie WooCommerce après les vues de personnalisation', 'mr-tee-editor' ); ?></span>
										</label>
									</td>
								</tr>
							</table>
						</div>

						<!-- 3C. Advanced Module: 2-Row Avatar / Icon Repeater -->
						<div class="mr-tee-export-card">
							<div class="mr-tee-repeater-header">
								<div>
									<h4><?php esc_html_e( 'Module Avancé : Grille d\'Avatars / Icônes (Répéteur 2 Rangées)', 'mr-tee-editor' ); ?></h4>
									<p class="description">
										<?php esc_html_e( 'Permet au client d\'ajouter de 0 à 6 icônes avec prénoms disposées automatiquement sur 2 rangées centrées (Rangée 1 : 1–3, Rangée 2 : 4–6).', 'mr-tee-editor' ); ?>
									</p>
								</div>
								<label class="mr-tee-toggle-pill" for="mr_tee_repeater_enabled">
									<input type="hidden" name="mr_tee_config[repeater][enabled]" value="0" />
									<input type="checkbox" id="mr_tee_repeater_enabled" name="mr_tee_config[repeater][enabled]" value="1" <?php checked( $rep_enabled ); ?> />
									<span><?php esc_html_e( 'Activer ce module', 'mr-tee-editor' ); ?></span>
								</label>
							</div>

							<div id="mr-tee-repeater-body" style="<?php echo $rep_enabled ? '' : 'display:none;'; ?>">
								<table class="form-table mr-tee-compact-table">
									<tr>
										<th><label for="mr_tee_rep_label"><?php esc_html_e( 'Titre du sélecteur', 'mr-tee-editor' ); ?></label></th>
										<td><input type="text" id="mr_tee_rep_label" name="mr_tee_config[repeater][label]" value="<?php echo esc_attr( isset( $rep['label'] ) ? $rep['label'] : '' ); ?>" class="regular-text" /></td>
									</tr>
									<tr>
										<th><label for="mr_tee_rep_default_count"><?php esc_html_e( 'Nombre par défaut / Max', 'mr-tee-editor' ); ?></label></th>
										<td>
											<div class="mr-tee-repeater-pair">
												<label for="mr_tee_rep_default_count"><?php esc_html_e( 'Par défaut :', 'mr-tee-editor' ); ?> <input type="number" id="mr_tee_rep_default_count" name="mr_tee_config[repeater][default_count]" value="<?php echo esc_attr( isset( $rep['default_count'] ) ? max( 0, min( 6, intval( $rep['default_count'] ) ) ) : 0 ); ?>" min="0" max="6" step="1" class="small-text" /></label>
												<label for="mr_tee_rep_max_items"><?php esc_html_e( 'Maximum :', 'mr-tee-editor' ); ?> <input type="number" id="mr_tee_rep_max_items" name="mr_tee_config[repeater][max_items]" value="<?php echo esc_attr( isset( $rep['max_items'] ) ? max( 0, min( 6, intval( $rep['max_items'] ) ) ) : 0 ); ?>" min="0" max="6" step="1" class="small-text" /></label>
											</div>
										</td>
									</tr>
									<tr>
										<th><label for="mr_tee_rep_row1_y"><?php esc_html_e( 'Position verticale Rangée 1 / 2 (%)', 'mr-tee-editor' ); ?></label></th>
										<td>
											<div class="mr-tee-repeater-pair">
												<label for="mr_tee_rep_row1_y"><?php esc_html_e( 'Rangée 1 Y :', 'mr-tee-editor' ); ?> <input type="number" id="mr_tee_rep_row1_y" step="any" min="0" max="100" name="mr_tee_config[repeater][row1_y_pct]" value="<?php echo esc_attr( isset( $rep['row1_y_pct'] ) ? $rep['row1_y_pct'] : 50.2 ); ?>" class="small-text" /> %</label>
												<label for="mr_tee_rep_row2_y"><?php esc_html_e( 'Rangée 2 Y :', 'mr-tee-editor' ); ?> <input type="number" id="mr_tee_rep_row2_y" step="any" min="0" max="100" name="mr_tee_config[repeater][row2_y_pct]" value="<?php echo esc_attr( isset( $rep['row2_y_pct'] ) ? $rep['row2_y_pct'] : 73.2 ); ?>" class="small-text" /> %</label>
											</div>
										</td>
									</tr>
									<tr>
										<th><label for="mr_tee_rep_icon_w"><?php esc_html_e( 'Dimensions des icônes (%)', 'mr-tee-editor' ); ?></label></th>
										<td>
											<div class="mr-tee-repeater-pair">
												<label for="mr_tee_rep_icon_w"><?php esc_html_e( 'Largeur :', 'mr-tee-editor' ); ?> <input type="number" id="mr_tee_rep_icon_w" step="any" min="1" max="100" name="mr_tee_config[repeater][icon_width]" value="<?php echo esc_attr( isset( $rep['icon_width'] ) ? $rep['icon_width'] : 20 ); ?>" class="small-text" /> %</label>
												<label for="mr_tee_rep_icon_h"><?php esc_html_e( 'Hauteur :', 'mr-tee-editor' ); ?> <input type="number" id="mr_tee_rep_icon_h" step="any" min="1" max="100" name="mr_tee_config[repeater][icon_height]" value="<?php echo esc_attr( isset( $rep['icon_height'] ) ? $rep['icon_height'] : 20 ); ?>" class="small-text" /> %</label>
											</div>
										</td>
									</tr>
								</table>
							</div>
						</div>
					</div>
				</fieldset>
			</div>
		</div>
		<?php
	}

	/**
	 * Strip runtime-only keys so `_mr_tee_config` postmeta stays lean and free of duplicated registries.
	 *
	 * @param array<string, mixed> $config Configuration array to prune.
	 * @return array<string, mixed>
	 */
	private static function strip_runtime_keys( array $config ) {
		unset(
			$config['fonts'],
			$config['icons'],
			$config['color_sets'],
			$config['solid_colors'],
			$config['garment_colors'],
			$config['perso_visual'],
			$config['side_export_metrics'],
			$config['cumulative_design_area']
		);

		// Avoid baking identical default color_swatches maps into postmeta (preserves custom preset swatches like vintage_date_names_34359)
		if ( ! empty( $config['text_lines'] ) && is_array( $config['text_lines'] ) ) {
			$default_swatches = SceneGraphSchema::get_default_color_swatches_map();
			foreach ( $config['text_lines'] as $i => $tl ) {
				if ( is_array( $tl ) && isset( $tl['color_swatches'] ) && $tl['color_swatches'] === $default_swatches ) {
					unset( $config['text_lines'][ $i ]['color_swatches'] );
				}
			}
		}

		return $config;
	}

	/**
	 * Decode a JSON string or array safely, returning a non-empty array only if valid JSON.
	 *
	 * @param mixed $raw Raw posted value.
	 * @return array<int|string, mixed>|null
	 */
	private static function decode_non_empty_json_array( $raw ) {
		if ( is_array( $raw ) ) {
			return ! empty( $raw ) ? $raw : null;
		}
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return null;
		}
		$decoded = json_decode( $trimmed, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) || empty( $decoded ) ) {
			return null;
		}
		return $decoded;
	}

	/**
	 * Save metabox data.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	public static function save_meta_box( $post_id, $post ) {
		if ( ! isset( $_POST['mr_tee_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mr_tee_nonce'] ) ), 'mr_tee_save_metabox' ) ) {
			return;
		}

		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_product', $post_id ) ) {
			return;
		}

		$engine = isset( $_POST['mr_tee_engine_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mr_tee_engine_mode'] ) ) : 'none';
		if ( ! in_array( $engine, array( 'none', 'nbdesigner', 'mr_tee_editor' ), true ) ) {
			$engine = 'none';
		}

		update_post_meta( $post_id, '_mr_tee_engine_mode', $engine );
		if ( 'nbdesigner' === $engine ) {
			update_post_meta( $post_id, '_nbdesigner_enable', '1' );
		} else {
			delete_post_meta( $post_id, '_nbdesigner_enable' );
		}

		// Guard: never persist `_mr_tee_config` when saving a standard or NBDesigner product
		if ( 'mr_tee_editor' !== $engine ) {
			SceneGraphSchema::clear_product_config_cache( $post_id );
			return;
		}

		$apply_preset = isset( $_POST['mr_tee_apply_preset'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['mr_tee_apply_preset'] ) );

		// Explicit Preset Apply: validate preset ID and replace cleanly with preset defaults
		if ( $apply_preset ) {
			$raw_preset_choice = isset( $_POST['mr_tee_preset_choice'] )
				? sanitize_key( wp_unslash( $_POST['mr_tee_preset_choice'] ) )
				: ( isset( $_POST['mr_tee_config']['template_preset'] ) ? sanitize_key( wp_unslash( $_POST['mr_tee_config']['template_preset'] ) ) : 'classic_custom_text' );
			$valid_presets     = SceneGraphSchema::get_presets();
			$new_preset        = isset( $valid_presets[ $raw_preset_choice ] ) ? $raw_preset_choice : 'classic_custom_text';
			$preset_config     = SceneGraphSchema::get_default_config( $new_preset );
			$preset_config['engine'] = 'mr_tee_editor';
			$preset_config     = self::strip_runtime_keys( $preset_config );
			update_post_meta( $post_id, '_mr_tee_config', $preset_config );
			SceneGraphSchema::clear_product_config_cache( $post_id );
			return;
		}

		if ( ! isset( $_POST['mr_tee_config'] ) || ! is_array( $_POST['mr_tee_config'] ) ) {
			SceneGraphSchema::clear_product_config_cache( $post_id );
			return;
		}

		$raw_config = wp_unslash( $_POST['mr_tee_config'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$config     = SceneGraphSchema::get_product_config( $post_id, array( 'compile_scene_graph' => false ) );

		// Sanitize ordered allowed_fonts list chosen by the admin (always keep at least 1 valid font)
		$available_fonts = FontRegistry::get_fonts();
		if ( isset( $raw_config['allowed_fonts'] ) ) {
			$parsed_allowed = $raw_config['allowed_fonts'];
			if ( is_string( $parsed_allowed ) ) {
				$decoded = json_decode( $parsed_allowed, true );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
					$parsed_allowed = $decoded;
				} else {
					$parsed_allowed = array_filter( array_map( 'trim', explode( ',', $parsed_allowed ) ) );
				}
			}
			if ( is_array( $parsed_allowed ) ) {
				$sanitized_allowed = array();
				foreach ( $parsed_allowed as $af_id ) {
					$sanitized_id = sanitize_key( $af_id );
					if ( isset( $available_fonts[ $sanitized_id ] ) && ! in_array( $sanitized_id, $sanitized_allowed, true ) ) {
						$sanitized_allowed[] = $sanitized_id;
					}
				}
				if ( empty( $sanitized_allowed ) && ! empty( $available_fonts ) ) {
					$sanitized_allowed = array( array_key_first( $available_fonts ) );
				}
				$config['allowed_fonts'] = $sanitized_allowed;
			}
		}

		// Parse toolbar physical dimensions as fallback defaults for side 0
		$toolbar_prod_type = isset( $raw_config['product_type'] ) ? sanitize_key( $raw_config['product_type'] ) : ( ! empty( $config['product_type'] ) ? sanitize_key( $config['product_type'] ) : 'garment' );
		if ( ! in_array( $toolbar_prod_type, array( 'garment', 'flat_object' ), true ) ) {
			$toolbar_prod_type = 'garment';
		}
		$toolbar_unit = isset( $raw_config['print_unit'] ) ? sanitize_key( $raw_config['print_unit'] ) : ( ! empty( $config['print_unit'] ) ? sanitize_key( $config['print_unit'] ) : 'cm' );
		if ( ! in_array( $toolbar_unit, array( 'cm', 'mm', 'in' ), true ) ) {
			$toolbar_unit = 'cm';
		}
		$toolbar_real_w = isset( $raw_config['print_real_width'] ) ? max( 0.1, floatval( $raw_config['print_real_width'] ) ) : ( isset( $config['print_real_width'] ) ? max( 0.1, floatval( $config['print_real_width'] ) ) : 30.0 );
		$toolbar_real_h = isset( $raw_config['print_real_height'] ) ? max( 0.1, floatval( $raw_config['print_real_height'] ) ) : ( isset( $config['print_real_height'] ) ? max( 0.1, floatval( $config['print_real_height'] ) ) : 40.0 );
		$toolbar_dpi    = isset( $raw_config['dpi'] ) ? max( 72, min( 1200, intval( $raw_config['dpi'] ) ) ) : ( isset( $config['dpi'] ) ? max( 72, min( 1200, intval( $config['dpi'] ) ) ) : 300 );
		$toolbar_lock   = ! empty( $raw_config['lock_aspect_ratio'] ) || ( 'flat_object' === $toolbar_prod_type );

		$fallback_side_dims = array(
			'print_real_width'  => $toolbar_real_w,
			'print_real_height' => $toolbar_real_h,
			'print_unit'        => $toolbar_unit,
			'dpi'               => $toolbar_dpi,
			'product_type'      => $toolbar_prod_type,
			'lock_aspect_ratio' => $toolbar_lock,
		);

		// Parse & sanitize print_sides safely: decode before replacing so malformed/"[]" JSON never wipes existing sides
		$decoded_sides = isset( $raw_config['print_sides'] ) ? self::decode_non_empty_json_array( $raw_config['print_sides'] ) : null;
		if ( null !== $decoded_sides ) {
			$print_sides = SceneGraphSchema::normalize_print_sides( $decoded_sides, $fallback_side_dims );
		} else {
			$existing_sides = ! empty( $config['print_sides'] ) ? $config['print_sides'] : array();
			$print_sides    = SceneGraphSchema::normalize_print_sides( $existing_sides, $fallback_side_dims );
			// Only apply fallback toolbar dims to side 0 when product has a single side (avoids Side 2 toolbar overwriting Side 1)
			if ( 1 === count( $print_sides ) ) {
				$print_sides[0]['print_real_width']  = $toolbar_real_w;
				$print_sides[0]['print_real_height'] = $toolbar_real_h;
				$print_sides[0]['print_unit']        = $toolbar_unit;
				$print_sides[0]['dpi']               = $toolbar_dpi;
				$print_sides[0]['product_type']      = $toolbar_prod_type;
				$print_sides[0]['lock_aspect_ratio'] = $toolbar_lock;
			}
		}

		$config['print_sides'] = $print_sides;
		$valid_side_ids        = array_column( $print_sides, 'id' );
		$default_side_id       = $print_sides[0]['id'];

		// Sync top-level physical dimensions from side 0
		$primary_side                = $print_sides[0];
		$config['product_type']      = $primary_side['product_type'];
		$config['print_unit']        = $primary_side['print_unit'];
		$config['print_real_width']  = $primary_side['print_real_width'];
		$config['print_real_height'] = $primary_side['print_real_height'];
		$config['dpi']               = $primary_side['dpi'];
		$config['lock_aspect_ratio'] = $primary_side['lock_aspect_ratio'];

		// Parse & sanitize preview_views safely: decode before replacing so malformed/"[]" JSON never wipes existing views
		$thumb_id     = (int) get_post_thumbnail_id( $post_id );
		$featured_url = $thumb_id ? ( wp_get_attachment_image_url( $thumb_id, 'large' ) ?: wp_get_attachment_image_url( $thumb_id, 'full' ) ) : '';
		if ( ! is_string( $featured_url ) ) {
			$featured_url = '';
		}
		$decoded_views = isset( $raw_config['preview_views'] ) ? self::decode_non_empty_json_array( $raw_config['preview_views'] ) : null;
		if ( null !== $decoded_views ) {
			$preview_views = SceneGraphSchema::normalize_preview_views( $decoded_views, $print_sides, $thumb_id, $featured_url );
		} else {
			$existing_views = ! empty( $config['preview_views'] ) ? $config['preview_views'] : array();
			$preview_views  = SceneGraphSchema::normalize_preview_views( $existing_views, $print_sides, $thumb_id, $featured_url );
		}
		$config['preview_views'] = $preview_views;

		// Sanitize WooCommerce gallery inclusion toggle
		if ( isset( $raw_config['include_wc_gallery_slides'] ) ) {
			$config['include_wc_gallery_slides'] = ! empty( $raw_config['include_wc_gallery_slides'] );
		} elseif ( ! isset( $config['include_wc_gallery_slides'] ) ) {
			$config['include_wc_gallery_slides'] = true;
		}

		// Sanitize fields (supports adding/deleting/reordering dynamic text & image fields and per-line rectangles)
		if ( isset( $raw_config['text_lines'] ) && is_array( $raw_config['text_lines'] ) ) {
			$existing_by_id = array();
			if ( ! empty( $config['text_lines'] ) && is_array( $config['text_lines'] ) ) {
				foreach ( $config['text_lines'] as $ex_line ) {
					if ( ! empty( $ex_line['id'] ) ) {
						$existing_by_id[ (string) $ex_line['id'] ] = $ex_line;
					}
				}
			}

			$sanitized_lines = array();
			$used_ids        = array();
			$used_ref_ids    = array();
			$line_index      = 0;

			foreach ( $raw_config['text_lines'] as $idx => $line_data ) {
				if ( ! is_array( $line_data ) ) {
					continue;
				}

				$line_num   = $line_index + 1;
				$sub_id     = isset( $line_data['id'] ) ? preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $line_data['id'] ) : '';
				$sub_ref_id = isset( $line_data['ref_id'] ) ? preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $line_data['ref_id'] ) : '';
				$sub_cref   = isset( $line_data['color_ref_id'] ) ? preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $line_data['color_ref_id'] ) : '';

				if ( '' !== $sub_id && isset( $existing_by_id[ $sub_id ] ) ) {
					$existing = $existing_by_id[ $sub_id ];
				} elseif ( '' === $sub_id && isset( $config['text_lines'][ $idx ] ) ) {
					$existing = $config['text_lines'][ $idx ];
				} else {
					$existing = array();
				}

				$field_type    = SceneGraphSchema::normalize_field_type( isset( $line_data['field_type'] ) ? $line_data['field_type'] : 'text' );
				$existing_type = SceneGraphSchema::normalize_field_type( isset( $existing['field_type'] ) ? $existing['field_type'] : 'text' );
				$is_image_like = SceneGraphSchema::is_image_field_type( $field_type );
				$is_ai_image   = ( 'ai_image' === $field_type );

				$field_id = '' !== $sub_id ? $sub_id : ( ! empty( $existing['id'] ) ? $existing['id'] : 'line_' . $line_num );
				while ( isset( $used_ids[ $field_id ] ) ) {
					$field_id .= '_' . $line_num;
				}
				$used_ids[ $field_id ] = true;

				$default_ref_prefix = $is_ai_image ? 'id-ref-ai-image-line-' : ( $is_image_like ? 'id-ref-image-line-' : 'id-ref-text-line-' );
				$ref_id             = '' !== $sub_ref_id ? $sub_ref_id : ( ! empty( $existing['ref_id'] ) ? $existing['ref_id'] : $default_ref_prefix . $line_num );
				$existing_ref_slug  = 'id-ref-' . str_replace( '_', '-', $existing_type ) . '-';
				$next_ref_slug      = 'id-ref-' . str_replace( '_', '-', $field_type ) . '-';
				if ( $field_type !== $existing_type && 0 === strpos( $ref_id, $existing_ref_slug ) ) {
					$ref_id = $next_ref_slug . substr( $ref_id, strlen( $existing_ref_slug ) );
				}
				while ( isset( $used_ref_ids[ $ref_id ] ) ) {
					$ref_id .= '_' . $line_num;
				}
				$used_ref_ids[ $ref_id ] = true;

				// Preserve intentionally shared color_ref_id (e.g. vintage_date_names_34359's 'id-ref-color-shared-1')
				$color_ref_id = '' !== $sub_cref ? $sub_cref : ( ! empty( $existing['color_ref_id'] ) ? $existing['color_ref_id'] : 'id-ref-color-line-' . $line_num );

				$raw_label = isset( $line_data['label'] ) ? trim( sanitize_text_field( $line_data['label'] ) ) : '';
				$label     = '' !== $raw_label
					? $raw_label
					: ( ! empty( $existing['label'] ) ? (string) $existing['label'] : sprintf( __( 'Champ %d', 'mr-tee-editor' ), $line_num ) );
				$warning   = isset( $line_data['warning_unedited'] ) ? ! empty( $line_data['warning_unedited'] ) : ( isset( $existing['warning_unedited'] ) ? ! empty( $existing['warning_unedited'] ) : false );

				// Sanitize printable side assignment
				$raw_side_id   = isset( $line_data['side_id'] ) ? sanitize_key( $line_data['side_id'] ) : ( ! empty( $existing['side_id'] ) ? sanitize_key( $existing['side_id'] ) : $default_side_id );
				$field_side_id = in_array( $raw_side_id, $valid_side_ids, true ) ? $raw_side_id : $default_side_id;

				// Per-field rectangle dimensions & orientation (clamped strictly to valid canvas bounds)
				$raw_w = isset( $line_data['box_width'] ) && '' !== trim( (string) $line_data['box_width'] ) ? floatval( $line_data['box_width'] ) : ( isset( $existing['box_width'] ) ? floatval( $existing['box_width'] ) : 40.0 );
				$raw_h = isset( $line_data['box_height'] ) && '' !== trim( (string) $line_data['box_height'] ) ? floatval( $line_data['box_height'] ) : ( isset( $existing['box_height'] ) ? floatval( $existing['box_height'] ) : ( $is_image_like ? 30.0 : 8.5 ) );
				$box_w = max( 2.0, min( 100.0, $raw_w ) );
				$box_h = max( 2.0, min( 100.0, $raw_h ) );
				$raw_l = isset( $line_data['box_left'] ) && '' !== trim( (string) $line_data['box_left'] ) ? floatval( $line_data['box_left'] ) : ( isset( $existing['box_left'] ) ? floatval( $existing['box_left'] ) : 30.0 );
				$raw_t = isset( $line_data['box_top'] ) && '' !== trim( (string) $line_data['box_top'] ) ? floatval( $line_data['box_top'] ) : ( isset( $existing['box_top'] ) ? floatval( $existing['box_top'] ) : ( 25.0 + $line_index * 12.0 ) );
				$box_l = max( 0.0, min( 100.0 - $box_w, $raw_l ) );
				$box_t = max( 0.0, min( 100.0 - $box_h, $raw_t ) );
				$raw_r = isset( $line_data['box_rotate'] ) && '' !== trim( (string) $line_data['box_rotate'] ) ? floatval( $line_data['box_rotate'] ) : ( isset( $existing['box_rotate'] ) ? floatval( $existing['box_rotate'] ) : 0.0 );
				$box_r = max( -180.0, min( 180.0, $raw_r ) );

				$base_box = array(
					'box_left'   => $box_l,
					'box_top'    => $box_t,
					'box_width'  => $box_w,
					'box_height' => $box_h,
					'box_rotate' => $box_r,
				);

				$ref_view = SceneGraphSchema::get_side_reference_view( $preview_views, $field_side_id );

				// Parse & sanitize per-view placements map (JSON string or array)
				$decoded_p = isset( $line_data['placements'] ) ? self::decode_non_empty_json_array( $line_data['placements'] ) : null;
				if ( null !== $decoded_p ) {
					$placements = SceneGraphSchema::normalize_field_placements( $decoded_p, $base_box, $preview_views, $field_side_id );
				} else {
					$legacy_placements = ( ! empty( $existing['placements'] ) && is_array( $existing['placements'] ) ) ? $existing['placements'] : array();
					if ( $ref_view && ! empty( $ref_view['id'] ) ) {
						$legacy_placements[ $ref_view['id'] ] = $base_box;
					}
					$placements = SceneGraphSchema::normalize_field_placements( $legacy_placements, $base_box, $preview_views, $field_side_id );
				}

				// Keep top-level box coordinates synced with the side's reference view
				if ( $ref_view && isset( $placements[ $ref_view['id'] ] ) ) {
					$ref_p = $placements[ $ref_view['id'] ];
					$box_l = $ref_p['box_left'];
					$box_t = $ref_p['box_top'];
					$box_w = $ref_p['box_width'];
					$box_h = $ref_p['box_height'];
					$box_r = $ref_p['box_rotate'];
				}

				if ( $is_image_like ) {
					$was_image_like   = SceneGraphSchema::is_image_field_type( $existing_type );
					$default_img_url  = isset( $line_data['default_image'] ) ? esc_url_raw( trim( $line_data['default_image'] ) ) : ( ( $was_image_like && isset( $existing['default_image'] ) ) ? esc_url_raw( $existing['default_image'] ) : '' );
					$default_img_id   = isset( $line_data['default_image_id'] ) ? absint( $line_data['default_image_id'] ) : ( ( $was_image_like && isset( $existing['default_image_id'] ) ) ? absint( $existing['default_image_id'] ) : 0 );
					$image_fit        = ( isset( $line_data['image_fit'] ) && 'cover' === $line_data['image_fit'] ) ? 'cover' : 'contain';
					$allow_img_upload = $is_ai_image ? true : ( isset( $line_data['allow_image_upload'] ) ? ! empty( $line_data['allow_image_upload'] ) : true );

					$sanitized_line = array(
						'id'                 => $field_id,
						'ref_id'             => $ref_id,
						'color_ref_id'       => $color_ref_id,
						'field_type'         => $field_type,
						'side_id'            => $field_side_id,
						'placements'         => $placements,
						'label'              => $label,
						'default_text'       => '',
						'default_image'      => $default_img_url,
						'default_image_id'   => $default_img_id,
						'image_fit'          => $image_fit,
						'allow_image_upload' => $allow_img_upload,
						'box_left'           => $box_l,
						'box_top'            => $box_t,
						'box_width'          => $box_w,
						'box_height'         => $box_h,
						'box_rotate'         => $box_r,
						'warning_unedited'   => $warning,
					);

					if ( $is_ai_image ) {
						$ai_model          = isset( $line_data['ai_model'] ) ? sanitize_key( (string) $line_data['ai_model'] ) : ( ( 'ai_image' === $existing_type && ! empty( $existing['ai_model'] ) ) ? sanitize_key( (string) $existing['ai_model'] ) : '' );
						$ai_prompt         = isset( $line_data['ai_prompt'] ) ? sanitize_textarea_field( (string) $line_data['ai_prompt'] ) : ( ( 'ai_image' === $existing_type && isset( $existing['ai_prompt'] ) ) ? (string) $existing['ai_prompt'] : '' );
						$ai_use_def_as_ref = isset( $line_data['ai_use_default_as_ref'] ) ? ! empty( $line_data['ai_use_default_as_ref'] ) : ( ( 'ai_image' === $existing_type && isset( $existing['ai_use_default_as_ref'] ) ) ? ! empty( $existing['ai_use_default_as_ref'] ) : false );
						$raw_size_mode     = isset( $line_data['ai_size_mode'] ) ? sanitize_key( (string) $line_data['ai_size_mode'] ) : 'auto_box';
						$ai_size_mode      = in_array( $raw_size_mode, array( 'auto_box', 'match_reference', 'custom_dim' ), true ) ? $raw_size_mode : 'auto_box';
						$ai_quality        = isset( $line_data['ai_quality'] ) ? trim( sanitize_text_field( (string) $line_data['ai_quality'] ) ) : '';
						if ( strlen( $ai_quality ) > 32 ) {
							$ai_quality = substr( $ai_quality, 0, 32 );
						}
						$ai_dimension      = isset( $line_data['ai_dimension'] ) ? trim( sanitize_text_field( (string) $line_data['ai_dimension'] ) ) : '';
						if ( 'custom' !== $ai_dimension && ! preg_match( '/^\d{2,5}x\d{2,5}$/i', $ai_dimension ) ) {
							$ai_dimension = '';
						} else {
							$ai_dimension = strtolower( $ai_dimension );
						}
						$ai_custom_width   = isset( $line_data['ai_custom_width'] ) ? absint( $line_data['ai_custom_width'] ) : 0;
						$ai_custom_height  = isset( $line_data['ai_custom_height'] ) ? absint( $line_data['ai_custom_height'] ) : 0;
						$ai_custom_width   = $ai_custom_width > 0 ? max( 64, min( 16384, $ai_custom_width ) ) : 0;
						$ai_custom_height  = $ai_custom_height > 0 ? max( 64, min( 16384, $ai_custom_height ) ) : 0;
						$ai_transparent_bg = isset( $line_data['ai_transparent_bg'] ) ? ! empty( $line_data['ai_transparent_bg'] ) : false;
						$raw_out_fmt       = isset( $line_data['ai_output_format'] ) ? strtoupper( trim( sanitize_text_field( (string) $line_data['ai_output_format'] ) ) ) : '';
						$ai_output_format  = in_array( $raw_out_fmt, array( 'JPG', 'PNG', 'WEBP', 'SVG' ), true ) ? $raw_out_fmt : '';
						$ai_remove_bg      = isset( $line_data['ai_remove_bg'] ) ? ! empty( $line_data['ai_remove_bg'] ) : false;
						$ai_upscale        = isset( $line_data['ai_upscale'] ) ? ! empty( $line_data['ai_upscale'] ) : false;
						$ai_btn_lbl_raw    = isset( $line_data['ai_button_label'] ) ? trim( sanitize_text_field( (string) $line_data['ai_button_label'] ) ) : '';
						$ai_btn_label      = '' !== $ai_btn_lbl_raw ? $ai_btn_lbl_raw : __( 'Générer', 'mr-tee-editor' );

						$clean_ai_refs = array();
						$raw_refs_in   = isset( $line_data['ai_reference_images'] ) ? $line_data['ai_reference_images'] : array();
						if ( is_string( $raw_refs_in ) ) {
							$decoded_refs = json_decode( $raw_refs_in, true );
							$raw_refs_in  = is_array( $decoded_refs ) ? $decoded_refs : array();
						}
						if ( is_array( $raw_refs_in ) ) {
							foreach ( $raw_refs_in as $r_entry ) {
								if ( count( $clean_ai_refs ) >= 6 ) {
									break;
								}
								$r_id  = 0;
								$r_url = '';
								if ( is_array( $r_entry ) ) {
									$r_id  = ! empty( $r_entry['id'] ) ? absint( $r_entry['id'] ) : 0;
									$r_url = ! empty( $r_entry['url'] ) ? esc_url_raw( trim( (string) $r_entry['url'] ) ) : '';
								} elseif ( is_string( $r_entry ) ) {
									$r_url = esc_url_raw( trim( $r_entry ) );
								}
								if ( '' !== $r_url || $r_id > 0 ) {
									$clean_ai_refs[] = array(
										'id'  => $r_id,
										'url' => $r_url,
									);
								}
							}
						}

						$sanitized_line['ai_model']              = $ai_model;
						$sanitized_line['ai_prompt']             = $ai_prompt;
						$sanitized_line['ai_use_default_as_ref'] = $ai_use_def_as_ref;
						$sanitized_line['ai_reference_images']   = $clean_ai_refs;
						$sanitized_line['ai_size_mode']          = $ai_size_mode;
						$sanitized_line['ai_quality']            = $ai_quality;
						$sanitized_line['ai_dimension']          = $ai_dimension;
						$sanitized_line['ai_custom_width']       = $ai_custom_width;
						$sanitized_line['ai_custom_height']      = $ai_custom_height;
						$sanitized_line['ai_transparent_bg']     = $ai_transparent_bg;
						$sanitized_line['ai_output_format']      = $ai_output_format;
						$sanitized_line['ai_remove_bg']          = $ai_remove_bg;
						$sanitized_line['ai_upscale']            = $ai_upscale;
						$sanitized_line['ai_button_label']       = $ai_btn_label;
					}
				} else {
					$existing_text = ( 'text' === $existing_type ) ? $existing : array();
					unset(
						$existing_text['default_image'],
						$existing_text['default_image_id'],
						$existing_text['image_fit'],
						$existing_text['allow_image_upload'],
						$existing_text['ai_model'],
						$existing_text['ai_prompt'],
						$existing_text['ai_use_default_as_ref'],
						$existing_text['ai_reference_images'],
						$existing_text['ai_size_mode'],
						$existing_text['ai_quality'],
						$existing_text['ai_dimension'],
						$existing_text['ai_custom_width'],
						$existing_text['ai_custom_height'],
						$existing_text['ai_transparent_bg'],
						$existing_text['ai_output_format'],
						$existing_text['ai_remove_bg'],
						$existing_text['ai_upscale'],
						$existing_text['ai_button_label']
					);

					$default_text = isset( $line_data['default_text'] ) ? sanitize_textarea_field( $line_data['default_text'] ) : ( isset( $existing_text['default_text'] ) ? $existing_text['default_text'] : sprintf( __( 'Texte %d', 'mr-tee-editor' ), $line_num ) );
					$font         = isset( $line_data['font'] ) ? sanitize_key( $line_data['font'] ) : ( isset( $existing_text['font'] ) ? sanitize_key( $existing_text['font'] ) : 'super_mario' );

					// If product-level allowed_fonts is defined, fall back to first font only when unset or disallowed
					if ( ! empty( $config['allowed_fonts'] ) && is_array( $config['allowed_fonts'] ) ) {
						if ( '' === $font || ! in_array( $font, $config['allowed_fonts'], true ) ) {
							$font = $config['allowed_fonts'][0];
						}
					} elseif ( '' === $font || ! isset( $available_fonts[ $font ] ) ) {
						$font = array_key_first( $available_fonts ) ?: 'super_mario';
					}

					$font_pick  = isset( $line_data['allow_font_pick'] ) ? ! empty( $line_data['allow_font_pick'] ) : ( isset( $existing_text['allow_font_pick'] ) ? ! empty( $existing_text['allow_font_pick'] ) : true );
					$color_mode = ( isset( $line_data['color_mode'] ) && in_array( $line_data['color_mode'], array( 'multi', 'solid' ), true ) )
						? $line_data['color_mode']
						: ( isset( $existing_text['color_mode'] ) ? $existing_text['color_mode'] : 'multi' );
					$raw_hex    = isset( $line_data['color_hex'] ) ? trim( (string) $line_data['color_hex'] ) : '';
					$color_hex  = function_exists( 'sanitize_hex_color' ) ? sanitize_hex_color( $raw_hex ) : ( preg_match( '/^#[0-9a-fA-F]{6}$/', $raw_hex ) ? $raw_hex : '' );
					if ( empty( $color_hex ) ) {
						$color_hex = ! empty( $existing_text['color_hex'] ) ? $existing_text['color_hex'] : '#111827';
					}
					$allow_color_pick = isset( $line_data['allow_color_pick'] )
						? ! empty( $line_data['allow_color_pick'] )
						: ( isset( $existing_text['allow_color_pick'] ) ? ! empty( $existing_text['allow_color_pick'] ) : true );

					$multiline = ! empty( $line_data['multiline'] );
					$max_lines = $multiline
						? ( isset( $line_data['max_lines'] ) ? max( 2, min( 10, intval( $line_data['max_lines'] ) ) ) : ( ! empty( $existing_text['max_lines'] ) ? max( 2, intval( $existing_text['max_lines'] ) ) : 3 ) )
						: 1;
					$max_chars = isset( $line_data['max_chars'] ) ? max( 1, min( 500, intval( $line_data['max_chars'] ) ) ) : ( isset( $existing_text['max_chars'] ) ? max( 1, min( 500, intval( $existing_text['max_chars'] ) ) ) : 25 );
					$font_size = isset( $line_data['font_size'] ) ? floatval( $line_data['font_size'] ) : round( $box_h * 0.85, 2 );
					$y_pct     = isset( $line_data['y_pct'] ) ? floatval( $line_data['y_pct'] ) : round( $box_t + ( $box_h / 2.0 ), 2 );

					$sanitized_line = wp_parse_args(
						array(
							'id'               => $field_id,
							'ref_id'           => $ref_id,
							'color_ref_id'     => $color_ref_id,
							'field_type'       => 'text',
							'side_id'          => $field_side_id,
							'placements'       => $placements,
							'label'            => $label,
							'default_text'     => $default_text,
							'font'             => $font,
							'allowed_fonts'    => ! empty( $config['allowed_fonts'] ) ? $config['allowed_fonts'] : ( isset( $existing_text['allowed_fonts'] ) ? $existing_text['allowed_fonts'] : array_keys( $available_fonts ) ),
							'allow_font_pick'  => $font_pick,
							'color_mode'       => $color_mode,
							'color_hex'        => $color_hex,
							'allow_color_pick' => $allow_color_pick,
							'multiline'        => $multiline,
							'max_lines'        => $max_lines,
							'max_chars'        => $max_chars,
							'box_left'         => $box_l,
							'box_top'          => $box_t,
							'box_width'        => $box_w,
							'box_height'       => $box_h,
							'box_rotate'       => $box_r,
							'y_pct'            => $y_pct,
							'font_size'        => $font_size,
							'warning_unedited' => $warning,
						),
						$existing_text
					);
				}

				$sanitized_lines[] = $sanitized_line;
				$line_index++;
			}

			if ( ! empty( $sanitized_lines ) ) {
				$config['text_lines'] = array_values( $sanitized_lines );
			}
		}

		// Sanitize repeater (seed complete structural defaults, clamp 0..6, keep icon text labels aligned)
		if ( isset( $raw_config['repeater'] ) && is_array( $raw_config['repeater'] ) ) {
			$r          = $raw_config['repeater'];
			$prev_rep   = ( ! empty( $config['repeater'] ) && is_array( $config['repeater'] ) ) ? $config['repeater'] : array();
			$config['repeater'] = wp_parse_args( $prev_rep, SceneGraphSchema::get_default_repeater_config() );
			$was_enabled = ! empty( $prev_rep['enabled'] );
			$is_enabled  = ! empty( $r['enabled'] );
			$config['repeater']['enabled'] = $is_enabled;

			if ( isset( $r['label'] ) ) {
				$clean_rep_label = trim( sanitize_text_field( $r['label'] ) );
				$config['repeater']['label'] = '' !== $clean_rep_label ? $clean_rep_label : __( 'Nombre d\'éléments', 'mr-tee-editor' );
			}

			$max_items = isset( $r['max_items'] )
				? max( 0, min( 6, intval( $r['max_items'] ) ) )
				: max( 0, min( 6, intval( $config['repeater']['max_items'] ) ) );
			$def_count = isset( $r['default_count'] )
				? max( 0, min( 6, intval( $r['default_count'] ) ) )
				: max( 0, min( 6, intval( $config['repeater']['default_count'] ) ) );

			// If newly enabled with 0/0 defaults, seed usable defaults (max 6, default 2)
			if ( $is_enabled && ! $was_enabled && 0 === $max_items ) {
				$max_items = 6;
				if ( 0 === $def_count ) {
					$def_count = 2;
				}
			}
			$def_count = min( $def_count, $max_items );

			$config['repeater']['max_items']     = $max_items;
			$config['repeater']['default_count'] = $def_count;

			$prev_r1 = floatval( $config['repeater']['row1_y_pct'] );
			$prev_r2 = floatval( $config['repeater']['row2_y_pct'] );
			$prev_ih = floatval( $config['repeater']['icon_height'] );

			if ( isset( $r['row1_y_pct'] ) ) {
				$config['repeater']['row1_y_pct'] = round( max( 0.0, min( 100.0, floatval( $r['row1_y_pct'] ) ) ), 2 );
			}
			if ( isset( $r['row2_y_pct'] ) ) {
				$config['repeater']['row2_y_pct'] = round( max( 0.0, min( 100.0, floatval( $r['row2_y_pct'] ) ) ), 2 );
			}
			if ( isset( $r['icon_width'] ) ) {
				$config['repeater']['icon_width'] = round( max( 1.0, min( 100.0, floatval( $r['icon_width'] ) ) ), 2 );
			}
			if ( isset( $r['icon_height'] ) ) {
				$config['repeater']['icon_height'] = round( max( 1.0, min( 100.0, floatval( $r['icon_height'] ) ) ), 2 );
			}

			// Re-align row text Y coordinates whenever row Y or icon height was modified
			if ( abs( $config['repeater']['row1_y_pct'] - $prev_r1 ) > 0.01 || abs( $config['repeater']['icon_height'] - $prev_ih ) > 0.01 ) {
				$config['repeater']['row1_text_y'] = round( min( 98.0, $config['repeater']['row1_y_pct'] + ( $config['repeater']['icon_height'] / 2.0 ) + 2.5 ), 3 );
			}
			if ( abs( $config['repeater']['row2_y_pct'] - $prev_r2 ) > 0.01 || abs( $config['repeater']['icon_height'] - $prev_ih ) > 0.01 ) {
				$config['repeater']['row2_text_y'] = round( min( 98.0, $config['repeater']['row2_y_pct'] + ( $config['repeater']['icon_height'] / 2.0 ) + 2.5 ), 3 );
			}
		}

		// Sanitize 3D Preview settings (oframe/ogl)
		if ( isset( $raw_config['preview_3d'] ) && is_array( $raw_config['preview_3d'] ) ) {
			$config['preview_3d'] = SceneGraphSchema::normalize_preview_3d_config( $raw_config['preview_3d'] );
		} elseif ( ! isset( $config['preview_3d'] ) ) {
			$config['preview_3d'] = SceneGraphSchema::get_default_preview_3d_config();
		}

		// NBDesigner handshake & derived print dimensions (top-level physical dims synced from side 0)
		$config['nbd_handshake'] = ! empty( $raw_config['nbd_handshake'] );

		$unit   = ! empty( $config['print_unit'] ) ? $config['print_unit'] : 'cm';
		$real_w = isset( $config['print_real_width'] ) ? $config['print_real_width'] : 30.0;
		$real_h = isset( $config['print_real_height'] ) ? $config['print_real_height'] : 40.0;
		$dpi    = isset( $config['dpi'] ) ? $config['dpi'] : 300;

		$computed_dims                = SceneGraphSchema::compute_print_dimensions( $real_w, $real_h, $unit, $dpi );
		$config['print_aspect_ratio'] = $computed_dims['aspect_ratio'];
		$config['print_ratio_str']    = $computed_dims['ratio_str'];
		$config['print_width_px']     = $computed_dims['width_px'];
		$config['print_height_px']    = $computed_dims['height_px'];
		$config['engine']             = $engine;

		$config = self::strip_runtime_keys( $config );
		update_post_meta( $post_id, '_mr_tee_config', $config );

		SceneGraphSchema::clear_product_config_cache( $post_id );
	}
}
