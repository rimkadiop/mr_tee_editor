<?php
/**
 * Mr. Tee Editor - Dedicated General AI Manager (WP Admin Page + Reusable Metabox Panel)
 *
 * Modeled directly after the Font Manager:
 * - Standalone General Settings page under WooCommerce -> Mr. Tee IA
 * - Reusable `render_manager_panel()` embedded in the Product Configurator's "✨ IA" tab
 * - Manage global Runware API Key (masked, testable) + add/edit/delete multiple AI image
 *   generation models that become immediately selectable per AI Image field in every product.
 *
 * @package MrTeeEditor\Admin
 */

namespace MrTeeEditor\Admin;

use MrTeeEditor\Registry\AiRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AiSettingsPage {

	const MENU_SLUG = 'mr-tee-ai-manager';

	/**
	 * Register WP Admin submenu & dedicated page assets.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 65 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_page_assets' ) );
	}

	/**
	 * Add "Mr. Tee IA" under WooCommerce menu (or Settings fallback if WooCommerce menu unavailable).
	 */
	public static function register_menu() {
		$parent = class_exists( 'WooCommerce' ) ? 'woocommerce' : 'options-general.php';
		add_submenu_page(
			$parent,
			__( 'Mr. Tee Editor — Gestionnaire IA', 'mr-tee-editor' ),
			__( 'Mr. Tee IA', 'mr-tee-editor' ),
			'manage_woocommerce',
			self::MENU_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Enqueue styles & standalone AI Manager script strictly on our dedicated AI Manager admin screen.
	 *
	 * @param string $hook Current admin screen hook.
	 */
	public static function enqueue_page_assets( $hook ) {
		if ( false === strpos( (string) $hook, self::MENU_SLUG ) ) {
			return;
		}

		$css_path = MR_TEE_EDITOR_DIR . 'assets/css/mr-tee-admin.css';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : MR_TEE_EDITOR_VERSION;
		wp_enqueue_style(
			'mr-tee-admin-style',
			MR_TEE_EDITOR_URL . 'assets/css/mr-tee-admin.css',
			array(),
			$css_ver
		);

		$js_path = MR_TEE_EDITOR_DIR . 'assets/js/mr-tee-ai-manager.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : MR_TEE_EDITOR_VERSION;
		wp_enqueue_script(
			'mr-tee-ai-manager-js',
			MR_TEE_EDITOR_URL . 'assets/js/mr-tee-ai-manager.js',
			array( 'jquery' ),
			$js_ver,
			true
		);

		$proto = is_ssl() ? 'https' : 'http';
		wp_localize_script(
			'mr-tee-ai-manager-js',
			'mrTeeAiManagerData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php', $proto ),
				'nonce'   => wp_create_nonce( 'mr_tee_admin_nonce' ),
				'state'   => AiRegistry::get_admin_payload(),
			)
		);
	}

	/**
	 * Render the standalone WP Admin General AI Manager page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permissions insuffisantes.', 'mr-tee-editor' ) );
		}
		?>
		<div class="wrap mr-tee-ai-page-wrap">
			<div class="mr-tee-ai-page-header">
				<h1>
					<span aria-hidden="true">✨</span>
					<?php esc_html_e( 'Mr. Tee Editor — Gestionnaire IA (Runware)', 'mr-tee-editor' ); ?>
				</h1>
				<p class="description">
					<?php esc_html_e( 'Configurez votre clé API Runware et gérez tous vos modèles de génération d\'images IA. Chaque champ « Image IA » dans vos produits pourra ensuite sélectionner l\'un des modèles configurés ici.', 'mr-tee-editor' ); ?>
				</p>
			</div>

			<div class="mr-tee-admin-wrap mr-tee-ai-standalone-container">
				<?php self::render_manager_panel( 'page' ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the reusable AI Manager UI panel (used on BOTH the General Settings page AND
	 * the "✨ IA" tab inside the Product Configurator metabox — just like the Font Manager).
	 *
	 * @param string $context 'page' | 'metabox'.
	 */
	public static function render_manager_panel( $context = 'metabox' ) {
		$settings            = AiRegistry::get_settings();
		$has_key             = AiRegistry::has_api_key();
		$masked_key          = AiRegistry::get_masked_api_key();
		$models              = AiRegistry::get_models();
		$default_id          = AiRegistry::get_default_model_id();
		$cleanup_days        = ! empty( $settings['cleanup_days'] ) ? (int) $settings['cleanup_days'] : 14;
		$rate_limit_per_hour = isset( $settings['rate_limit_per_hour'] ) ? (int) $settings['rate_limit_per_hour'] : 15;
		$rmbg_model          = isset( $settings['rmbg_model'] ) ? (string) $settings['rmbg_model'] : 'runware:112@9';
		$rmbg_choices        = AiRegistry::get_rmbg_model_choices();
		$page_url            = admin_url( ( class_exists( 'WooCommerce' ) ? 'admin.php' : 'options-general.php' ) . '?page=' . self::MENU_SLUG );
		?>
		<div class="mr-tee-ai-manager-panel" data-ai-context="<?php echo esc_attr( $context ); ?>">
			<!-- 1. Runware API Credentials & Global Defaults Card -->
			<div class="mr-tee-ai-card mr-tee-ai-credentials-card">
				<div class="mr-tee-ai-card-header">
					<div>
						<h4 class="mr-tee-ai-card-title">
							<span aria-hidden="true">🔑</span> <?php esc_html_e( 'Clé API Runware & Paramètres Globaux', 'mr-tee-editor' ); ?>
						</h4>
						<p class="description">
							<?php esc_html_e( 'Une seule clé API Runware donne accès à tous vos modèles (Google Nano Banana, ByteDance Seedream, Ideogram, OpenAI GPT Image, BFL FLUX, etc.). La clé est stockée uniquement côté serveur.', 'mr-tee-editor' ); ?>
						</p>
					</div>
					<div class="mr-tee-ai-header-badges">
						<span class="mr-tee-ai-key-status-pill <?php echo $has_key ? 'is-configured' : 'is-missing'; ?>" data-ai-key-pill>
							<?php
							echo $has_key
								? esc_html( sprintf( __( '✓ Clé active (%s)', 'mr-tee-editor' ), $masked_key ) )
								: esc_html__( '⚠️ Clé API non configurée', 'mr-tee-editor' );
							?>
						</span>
						<?php if ( 'metabox' === $context ) : ?>
							<a href="<?php echo esc_url( $page_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-small">
								<?php esc_html_e( 'Ouvrir en pleine page ↗', 'mr-tee-editor' ); ?>
							</a>
						<?php endif; ?>
					</div>
				</div>

				<div class="mr-tee-ai-credentials-grid">
					<div class="mr-tee-ai-input-col mr-tee-ai-input-col-wide">
						<label class="mr-tee-ai-field-label" for="mr_tee_ai_api_key_input_<?php echo esc_attr( $context ); ?>">
							<?php esc_html_e( 'Clé API Runware (Bearer Token)', 'mr-tee-editor' ); ?>
						</label>
						<div class="mr-tee-ai-key-row">
							<input
								type="password"
								id="mr_tee_ai_api_key_input_<?php echo esc_attr( $context ); ?>"
								class="regular-text mr-tee-ai-api-key-input"
								autocomplete="new-password"
								placeholder="<?php echo $has_key ? esc_attr__( 'Laisser vide pour conserver la clé enregistrée (ou coller une nouvelle clé)...', 'mr-tee-editor' ) : esc_attr__( 'Collez votre clé API Runware (https://my.runware.ai)...', 'mr-tee-editor' ); ?>"
							/>
							<button type="button" class="button button-primary mr-tee-ai-btn-save-settings">
								<?php esc_html_e( 'Enregistrer', 'mr-tee-editor' ); ?>
							</button>
							<button type="button" class="button button-secondary mr-tee-ai-btn-test-key">
								<span aria-hidden="true">⚡</span> <?php esc_html_e( 'Tester la connexion', 'mr-tee-editor' ); ?>
							</button>
							<button
								type="button"
								class="button button-secondary mr-tee-ai-btn-clear-key"
								title="<?php esc_attr_e( 'Supprimer la clé API Runware enregistrée', 'mr-tee-editor' ); ?>"
								<?php echo $has_key ? '' : 'style="display:none;"'; ?>
							>
								<?php esc_html_e( 'Retirer la clé', 'mr-tee-editor' ); ?>
							</button>
						</div>
					</div>

					<div class="mr-tee-ai-input-col">
						<label class="mr-tee-ai-field-label" for="mr_tee_ai_default_model_<?php echo esc_attr( $context ); ?>">
							<?php esc_html_e( 'Modèle par défaut (global)', 'mr-tee-editor' ); ?>
						</label>
						<select id="mr_tee_ai_default_model_<?php echo esc_attr( $context ); ?>" class="mr-tee-ai-default-model-select">
							<?php foreach ( $models as $m_id => $m ) : ?>
								<option value="<?php echo esc_attr( $m_id ); ?>" <?php selected( $default_id, $m_id ); ?>>
									<?php echo esc_html( $m['name'] . ' [' . $m['air_id'] . ']' ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="mr-tee-ai-input-col">
						<label class="mr-tee-ai-field-label" for="mr_tee_ai_rmbg_model_<?php echo esc_attr( $context ); ?>">
							<?php esc_html_e( 'Détourage auto (modèles sans alpha natif)', 'mr-tee-editor' ); ?>
						</label>
						<select id="mr_tee_ai_rmbg_model_<?php echo esc_attr( $context ); ?>" class="mr-tee-ai-rmbg-model-select">
							<?php foreach ( $rmbg_choices as $r_air => $r_label ) : ?>
								<option value="<?php echo esc_attr( $r_air ); ?>" <?php selected( $rmbg_model, $r_air ); ?>>
									<?php echo esc_html( $r_label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="mr-tee-ai-input-col mr-tee-ai-input-col-narrow">
						<label class="mr-tee-ai-field-label" for="mr_tee_ai_rate_limit_<?php echo esc_attr( $context ); ?>">
							<?php esc_html_e( 'Max / heure / visiteur', 'mr-tee-editor' ); ?>
						</label>
						<input
							type="number"
							min="0"
							max="500"
							id="mr_tee_ai_rate_limit_<?php echo esc_attr( $context ); ?>"
							class="small-text mr-tee-ai-rate-limit-input"
							value="<?php echo esc_attr( $rate_limit_per_hour ); ?>"
							title="<?php esc_attr_e( 'Nombre maximal de générations IA par visiteur et par heure (0 = illimité). Les administrateurs ne sont pas limités.', 'mr-tee-editor' ); ?>"
						/>
					</div>

					<div class="mr-tee-ai-input-col mr-tee-ai-input-col-narrow">
						<label class="mr-tee-ai-field-label" for="mr_tee_ai_cleanup_days_<?php echo esc_attr( $context ); ?>">
							<?php esc_html_e( 'Nettoyage auto (jours)', 'mr-tee-editor' ); ?>
						</label>
						<input
							type="number"
							min="1"
							max="365"
							id="mr_tee_ai_cleanup_days_<?php echo esc_attr( $context ); ?>"
							class="small-text mr-tee-ai-cleanup-days-input"
							value="<?php echo esc_attr( $cleanup_days ); ?>"
							title="<?php esc_attr_e( 'Supprime les images IA temporaires non commandées après ce nombre de jours', 'mr-tee-editor' ); ?>"
						/>
					</div>
				</div>
				<div class="mr-tee-ai-settings-status" aria-live="polite"></div>
			</div>

			<!-- 2. Add / Edit AI Image Generation Model Card (Auto-Detects Characteristics from Runware OpenAPI Spec!) -->
			<div class="mr-tee-ai-card mr-tee-ai-add-model-card">
				<div class="mr-tee-ai-card-header">
					<div>
						<h4 class="mr-tee-ai-card-title mr-tee-ai-form-heading">
							<span aria-hidden="true">➕</span> <?php esc_html_e( 'Ajouter un Modèle de Génération d\'Image IA', 'mr-tee-editor' ); ?>
						</h4>
						<p class="description">
							<?php esc_html_e( 'Collez simplement le Model ID Runware (ex : bytedance:seedream@5.5, ideogram:4.6@0, openai:gpt-image@2.5-flare, sourceful:riverflow-2.5@fast, runware:400@6) : Mr. Tee détecte automatiquement ses qualités, dimensions, formats de sortie et le support natif du fond transparent.', 'mr-tee-editor' ); ?>
						</p>
					</div>
				</div>

				<div class="mr-tee-ai-model-form" data-editing-id="">
					<input type="hidden" class="mr-tee-ai-mf-spec-json" value="" />
					<div class="mr-tee-ai-model-form-grid">
						<div class="mr-tee-ai-mf-span2">
							<label class="mr-tee-ai-field-label"><?php esc_html_e( 'Model ID (Runware AIR ID) * — Détection auto au collage', 'mr-tee-editor' ); ?></label>
							<div class="mr-tee-ai-air-detect-row">
								<input type="text" class="regular-text mr-tee-ai-mf-air" placeholder="<?php esc_attr_e( 'Collez un AIR ID Runware : bytedance:seedream@5.5, ideogram:4.6@0, google:nano-banana@2.1, runware:400@6...', 'mr-tee-editor' ); ?>" />
								<button type="button" class="button button-secondary mr-tee-ai-mf-detect-btn">
									<span aria-hidden="true">⚡</span> <?php esc_html_e( 'Détecter depuis Runware', 'mr-tee-editor' ); ?>
								</button>
							</div>
							<div class="mr-tee-ai-detect-status" aria-live="polite"></div>
						</div>

						<!-- Live Auto-Detected Runware Characteristics Card -->
						<div class="mr-tee-ai-mf-span2 mr-tee-ai-spec-preview" style="display:none;"></div>

						<div>
							<label class="mr-tee-ai-field-label"><?php esc_html_e( 'Nom du modèle *', 'mr-tee-editor' ); ?></label>
							<input type="text" class="regular-text mr-tee-ai-mf-name" placeholder="<?php esc_attr_e( 'Auto-rempli depuis Runware (ex : Seedream 5.5)', 'mr-tee-editor' ); ?>" />
						</div>
						<div>
							<label class="mr-tee-ai-field-label"><?php esc_html_e( 'Qualité / Résolution / Steps par défaut', 'mr-tee-editor' ); ?></label>
							<input type="text" class="regular-text mr-tee-ai-mf-quality" placeholder="<?php esc_attr_e( 'Auto-détecté (ex : 2K, medium, 4)', 'mr-tee-editor' ); ?>" />
						</div>
						<div>
							<label class="mr-tee-ai-field-label"><?php esc_html_e( 'Format des images de référence', 'mr-tee-editor' ); ?></label>
							<select class="mr-tee-ai-mf-ref-format">
								<option value="auto"><?php esc_html_e( 'Auto (Recommandé)', 'mr-tee-editor' ); ?></option>
								<option value="inputs"><?php esc_html_e( 'Moderne — inputs.referenceImages (Nano Banana, Seedream, Ideogram, GPT, FLUX)', 'mr-tee-editor' ); ?></option>
								<option value="legacy"><?php esc_html_e( 'Classique — referenceImages / seedImage (SDXL, checkpoints Civitai)', 'mr-tee-editor' ); ?></option>
							</select>
						</div>
						<div>
							<label class="mr-tee-ai-field-label"><?php esc_html_e( 'Dimensions de référence (auto-détectées)', 'mr-tee-editor' ); ?></label>
							<input type="text" class="regular-text mr-tee-ai-mf-dimensions" placeholder="<?php esc_attr_e( 'Auto-rempli depuis Runware (ex : 1024x1024, 1280x832...)', 'mr-tee-editor' ); ?>" />
						</div>
						<div class="mr-tee-ai-mf-span2">
							<label class="mr-tee-ai-field-label"><?php esc_html_e( 'Negative Prompt par défaut (optionnel — modèles Diffusion)', 'mr-tee-editor' ); ?></label>
							<textarea rows="2" class="large-text mr-tee-ai-mf-neg" placeholder="<?php esc_attr_e( 'Optionnel : blurry, low quality, watermark...', 'mr-tee-editor' ); ?>"></textarea>
						</div>
					</div>
					<div class="mr-tee-ai-model-form-actions">
						<label class="mr-tee-inline-check">
							<input type="checkbox" class="mr-tee-ai-mf-set-default" value="1" />
							<?php esc_html_e( 'Définir comme modèle global par défaut', 'mr-tee-editor' ); ?>
						</label>
						<div class="mr-tee-ai-model-form-btns">
							<button type="button" class="button button-secondary mr-tee-ai-mf-cancel" style="display:none;">
								<?php esc_html_e( 'Annuler la modification', 'mr-tee-editor' ); ?>
							</button>
							<button type="button" class="button button-primary mr-tee-ai-mf-submit">
								<span aria-hidden="true">✨</span> <?php esc_html_e( 'Ajouter le modèle IA', 'mr-tee-editor' ); ?>
							</button>
						</div>
					</div>
					<div class="mr-tee-ai-model-form-status" aria-live="polite"></div>
				</div>
			</div>

			<!-- 3. Registered AI Models Library Grid -->
			<div class="mr-tee-ai-card mr-tee-ai-models-library-card">
				<div class="mr-tee-ai-card-header">
					<div>
						<h4 class="mr-tee-ai-card-title">
							<span aria-hidden="true">🤖</span>
							<?php esc_html_e( 'Bibliothèque des Modèles IA Configurés', 'mr-tee-editor' ); ?>
							(<span class="mr-tee-ai-models-count"><?php echo esc_html( count( $models ) ); ?></span>)
						</h4>
						<p class="description">
							<?php esc_html_e( 'Chaque modèle enregistré conserve ses caractéristiques Runware (qualités, dimensions, transparence native) pour proposer des boutons de sélection précis dans le configurateur produit.', 'mr-tee-editor' ); ?>
						</p>
					</div>
					<div class="mr-tee-ai-header-badges">
						<button type="button" class="button button-small mr-tee-ai-btn-sync-all" title="<?php esc_attr_e( 'Récupérer les dernières caractéristiques Runware pour tous les modèles enregistrés', 'mr-tee-editor' ); ?>">
							↻ <?php esc_html_e( 'Synchroniser tout depuis Runware', 'mr-tee-editor' ); ?>
						</button>
						<?php if ( 'metabox' === $context ) : ?>
							<button type="button" class="button button-small mr-tee-ai-btn-back-to-studio">
								← <?php esc_html_e( 'Retour au Studio Visuel', 'mr-tee-editor' ); ?>
							</button>
						<?php endif; ?>
					</div>
				</div>
				<div class="mr-tee-ai-library-status" aria-live="polite"></div>

				<div class="mr-tee-ai-models-grid">
					<?php foreach ( $models as $m_id => $m ) : ?>
						<?php
						$is_def   = ( $m_id === $default_id );
						$spec     = ( ! empty( $m['spec'] ) && is_array( $m['spec'] ) ) ? $m['spec'] : array();
						$has_spec = ! empty( $spec );
						$t_mode   = ! empty( $spec['transparency_mode'] ) ? (string) $spec['transparency_mode'] : 'none';
						$has_tr   = ! empty( $spec['supports_transparency'] ) && 'none' !== $t_mode;
						$is_dep   = ( isset( $spec['status'] ) && 'deprecated' === $spec['status'] );
						$q_opts   = ( ! empty( $spec['quality_options'] ) && is_array( $spec['quality_options'] ) ) ? $spec['quality_options'] : array();
						$fmts     = ( ! empty( $spec['output_formats'] ) && is_array( $spec['output_formats'] ) ) ? $spec['output_formats'] : array();
						$max_refs = ! empty( $spec['max_refs'] ) ? (int) $spec['max_refs'] : 0;
						$price    = ! empty( $spec['pricing_label'] ) ? (string) $spec['pricing_label'] : '';
						?>
						<div class="mr-tee-ai-model-card <?php echo $is_def ? 'is-default' : ''; ?>" data-model-id="<?php echo esc_attr( $m_id ); ?>">
							<div class="mr-tee-ai-model-card-top">
								<div class="mr-tee-ai-model-card-title-wrap">
									<strong class="mr-tee-ai-model-card-name"><?php echo esc_html( $m['name'] ); ?></strong>
									<code class="mr-tee-ai-model-card-air"><?php echo esc_html( $m['air_id'] ); ?></code>
								</div>
								<div class="mr-tee-ai-model-card-badges">
									<?php if ( $is_def ) : ?>
										<span class="mr-tee-ai-badge is-default"><?php esc_html_e( '★ Défaut', 'mr-tee-editor' ); ?></span>
									<?php endif; ?>
									<?php if ( $is_dep ) : ?>
										<span class="mr-tee-ai-badge is-warn"><?php esc_html_e( '⚠️ Déprécié', 'mr-tee-editor' ); ?></span>
									<?php endif; ?>
									<?php if ( $has_tr ) : ?>
										<span class="mr-tee-ai-badge is-alpha">
											<?php echo 'settings_background_ref_only' === $t_mode ? esc_html__( '✨ Alpha (1 réf.)', 'mr-tee-editor' ) : esc_html__( '✨ Fond transparent natif', 'mr-tee-editor' ); ?>
										</span>
									<?php elseif ( $has_spec ) : ?>
										<span class="mr-tee-ai-badge is-muted"><?php esc_html_e( 'Fond opaque', 'mr-tee-editor' ); ?></span>
									<?php else : ?>
										<span class="mr-tee-ai-badge is-warn"><?php esc_html_e( 'Non synchronisé', 'mr-tee-editor' ); ?></span>
									<?php endif; ?>
								</div>
							</div>
							<div class="mr-tee-ai-model-card-caps">
								<?php if ( ! empty( $q_opts ) ) : ?>
									<span class="mr-tee-ai-cap-chip">
										<strong><?php esc_html_e( 'Qualités :', 'mr-tee-editor' ); ?></strong>
										<?php echo esc_html( implode( ' · ', array_map( static function ( $o ) { return is_array( $o ) ? (string) ( $o['value'] ?? '' ) : (string) $o; }, $q_opts ) ) ); ?>
									</span>
								<?php elseif ( ! empty( $m['quality'] ) ) : ?>
									<span class="mr-tee-ai-cap-chip"><strong><?php esc_html_e( 'Qualité :', 'mr-tee-editor' ); ?></strong> <?php echo esc_html( strtoupper( $m['quality'] ) ); ?></span>
								<?php endif; ?>
								<?php if ( ! empty( $fmts ) ) : ?>
									<span class="mr-tee-ai-cap-chip"><?php echo esc_html( implode( '/', $fmts ) ); ?></span>
								<?php endif; ?>
								<?php if ( $max_refs > 0 ) : ?>
									<span class="mr-tee-ai-cap-chip"><?php echo esc_html( sprintf( __( 'Max %d réf.', 'mr-tee-editor' ), $max_refs ) ); ?></span>
								<?php elseif ( $has_spec && ( empty( $spec['input_key'] ) || 'none' === $spec['input_key'] ) ) : ?>
									<span class="mr-tee-ai-cap-chip"><?php esc_html_e( 'Text-to-Image', 'mr-tee-editor' ); ?></span>
								<?php endif; ?>
								<?php if ( $has_spec ) : ?>
									<span class="mr-tee-ai-cap-chip">
										<?php
										if ( isset( $spec['dimensions_mode'] ) && 'discrete' === $spec['dimensions_mode'] ) {
											echo esc_html( sprintf( __( '%d formats fixes', 'mr-tee-editor' ), count( $spec['dimension_presets'] ?? array() ) ) );
										} else {
											echo esc_html( sprintf( __( 'Dimensions libres (%d–%d px)', 'mr-tee-editor' ), (int) ( $spec['width_min'] ?? 256 ), (int) ( $spec['width_max'] ?? 2048 ) ) );
										}
										?>
									</span>
								<?php endif; ?>
								<?php if ( '' !== $price ) : ?>
									<span class="mr-tee-ai-cap-chip is-price"><?php echo esc_html( $price ); ?></span>
								<?php endif; ?>
							</div>
							<div class="mr-tee-ai-model-card-actions">
								<?php if ( ! $is_def ) : ?>
									<button type="button" class="button button-small mr-tee-ai-card-set-default" data-model-id="<?php echo esc_attr( $m_id ); ?>">
										★ <?php esc_html_e( 'Par défaut', 'mr-tee-editor' ); ?>
									</button>
								<?php endif; ?>
								<button type="button" class="button button-small mr-tee-ai-card-sync" data-model-id="<?php echo esc_attr( $m_id ); ?>" title="<?php esc_attr_e( 'Synchroniser les caractéristiques depuis Runware', 'mr-tee-editor' ); ?>">
									↻ <?php esc_html_e( 'Sync', 'mr-tee-editor' ); ?>
								</button>
								<button type="button" class="button button-small mr-tee-ai-card-edit" data-model-id="<?php echo esc_attr( $m_id ); ?>">
									✏️ <?php esc_html_e( 'Modifier', 'mr-tee-editor' ); ?>
								</button>
								<button type="button" class="button button-small mr-tee-ai-card-delete" data-model-id="<?php echo esc_attr( $m_id ); ?>">
									✕ <?php esc_html_e( 'Supprimer', 'mr-tee-editor' ); ?>
								</button>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<?php
	}
}
