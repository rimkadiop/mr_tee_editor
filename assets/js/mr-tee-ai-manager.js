/**
 * Mr. Tee Editor — Dedicated AI Manager Controller (WP Admin)
 *
 * Powers BOTH:
 * 1. Standalone General AI Settings page (WooCommerce -> Mr. Tee IA)
 * 2. Product Configurator "✨ IA" tab (right beside "🔤 Polices" Font Manager)
 *
 * Features:
 * - Instant Runware OpenAPI spec auto-detection on pasting/entering any AIR ID
 *   (qualities, resolutions, discrete/continuous dimensions, native transparent background,
 *   output formats, max refs, live USD pricing, deprecation warnings).
 * - Persists normalized `spec` per model so Product Configurator AI Image fields display
 *   exact selectable buttons matching what each Runware model actually supports.
 * - Live synchronization of all AI model dropdowns & capability panels across every product field.
 */
(function($) {
	'use strict';

	const AIR_ID_REGEX = /^[a-z0-9][a-z0-9._-]*:[a-z0-9._\/-]+@[a-z0-9._-]+$/i;

	function getConfig() {
		if (window.mrTeeAiManagerData) {
			return {
				ajaxUrl: window.mrTeeAiManagerData.ajaxUrl,
				nonce: window.mrTeeAiManagerData.nonce,
				state: window.mrTeeAiManagerData.state || {},
			};
		}
		if (window.mrTeeAdminData) {
			return {
				ajaxUrl: window.mrTeeAdminData.ajaxUrl,
				nonce: window.mrTeeAdminData.nonce,
				state: window.mrTeeAdminData.ai || {},
			};
		}
		return null;
	}

	function escapeHtml(str) {
		return String(str === undefined || str === null ? '' : str)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	function setStatus($el, message, type) {
		if (!$el || !$el.length) return;
		$el.removeClass('is-ok is-error is-loading').text(message || '');
		if (type) {
			$el.addClass('is-' + type);
		}
	}

	function formatSpecPreviewHtml(spec, airId, name) {
		if (!spec || typeof spec !== 'object' || !Object.keys(spec).length) {
			return '';
		}

		const isDep = spec.status === 'deprecated';
		const tMode = spec.transparency_mode || 'none';
		const hasAlpha = Boolean(spec.supports_transparency) && tMode !== 'none';
		const qOpts = Array.isArray(spec.quality_options) ? spec.quality_options : [];
		const fmts = Array.isArray(spec.output_formats) ? spec.output_formats : [];
		const presets = Array.isArray(spec.dimension_presets) ? spec.dimension_presets : [];
		const maxRefs = parseInt(spec.max_refs, 10) || 0;
		const price = spec.pricing_label || '';

		let alphaBadge = '<span class="mr-tee-ai-spec-pill is-muted">✕ Fond opaque uniquement (détourage post-traitement disponible)</span>';
		if (hasAlpha) {
			if (tMode === 'settings_background_ref_only') {
				alphaBadge = '<span class="mr-tee-ai-spec-pill is-warn">⚠️ Transparence native sur 1 seule réf. déjà transparente (PNG/WEBP)</span>';
			} else if (tMode === 'vector_svg') {
				alphaBadge = '<span class="mr-tee-ai-spec-pill is-alpha">✓ Vecteur SVG (fond transparent par nature)</span>';
			} else if (tMode === 'prompt_rgba') {
				alphaBadge = '<span class="mr-tee-ai-spec-pill is-alpha">✓ Fond transparent natif RGBA (PNG/WEBP)</span>';
			} else if (tMode === 'settings_background_mode') {
				alphaBadge = '<span class="mr-tee-ai-spec-pill is-alpha">✓ Fond transparent natif (backgroundMode · PNG/WEBP)</span>';
			} else {
				alphaBadge = '<span class="mr-tee-ai-spec-pill is-alpha">✓ Fond transparent natif (PNG/WEBP)</span>';
			}
		}

		let dimSummary = '';
		if (spec.dimensions_mode === 'discrete') {
			const sample = presets.slice(0, 5).map(p => `${p.w}×${p.h}`).join(', ');
			dimSummary = `<strong>${presets.length} formats exacts</strong>${sample ? ` (${escapeHtml(sample)}${presets.length > 5 ? '…' : ''})` : ''}`;
		} else {
			const wMin = spec.width_min || 256;
			const wMax = spec.width_max || 2048;
			const mult = spec.multiple_of || 16;
			const areaInfo = spec.area_max ? ` · aire ${(spec.area_min / 1e6).toFixed(2)}–${(spec.area_max / 1e6).toFixed(2)} MP` : '';
			dimSummary = `<strong>Dimensions libres</strong> (${wMin}–${wMax} px, ×${mult}${areaInfo}) + ${presets.length} présets`;
		}

		const qualHtml = qOpts.length
			? qOpts.map(q => `<span class="mr-tee-ai-spec-chip">${escapeHtml(q.label || q.value)}</span>`).join('')
			: '<span class="mr-tee-ai-spec-chip is-muted">Standard (pas de palier qualité)</span>';

		const fmtHtml = fmts.length
			? fmts.map(f => `<span class="mr-tee-ai-spec-chip">${escapeHtml(f)}</span>`).join('')
			: '<span class="mr-tee-ai-spec-chip">JPG</span>';

		const srcLabel = spec.source === 'runware_model_search' ? 'Runware modelSearch' : 'Runware OpenAPI Spec';

		return `
			<div class="mr-tee-ai-spec-preview-inner">
				<div class="mr-tee-ai-spec-preview-head">
					<div class="mr-tee-ai-spec-preview-title">
						<span class="mr-tee-ai-spec-pill is-ok">✓ ${escapeHtml(srcLabel)}</span>
						${isDep ? '<span class="mr-tee-ai-spec-pill is-error">⚠️ Modèle déprécié sur Runware</span>' : ''}
						${name ? `<strong>${escapeHtml(name)}</strong>` : ''}
						${airId ? `<code>${escapeHtml(airId)}</code>` : ''}
					</div>
					${price ? `<span class="mr-tee-ai-spec-pill is-price">${escapeHtml(price)}</span>` : ''}
				</div>
				<div class="mr-tee-ai-spec-preview-rows">
					<div class="mr-tee-ai-spec-row">
						<span class="mr-tee-ai-spec-row-label">Transparence :</span>
						<span class="mr-tee-ai-spec-row-val">${alphaBadge}</span>
					</div>
					<div class="mr-tee-ai-spec-row">
						<span class="mr-tee-ai-spec-row-label">Qualités :</span>
						<span class="mr-tee-ai-spec-row-val">${qualHtml}</span>
					</div>
					<div class="mr-tee-ai-spec-row">
						<span class="mr-tee-ai-spec-row-label">Dimensions :</span>
						<span class="mr-tee-ai-spec-row-val">${dimSummary}</span>
					</div>
					<div class="mr-tee-ai-spec-row">
						<span class="mr-tee-ai-spec-row-label">Formats & Réf. :</span>
						<span class="mr-tee-ai-spec-row-val">
							${fmtHtml}
							<span class="mr-tee-ai-spec-chip">${maxRefs > 0 ? `Max ${maxRefs} réf.` : 'Text-to-Image uniquement'}</span>
						</span>
					</div>
				</div>
			</div>
		`;
	}

	function renderSpecPreview($form, spec, airId, name) {
		const $box = $form.find('.mr-tee-ai-spec-preview');
		if (!$box.length) return;
		const html = formatSpecPreviewHtml(spec, airId, name);
		if (html) {
			$box.html(html).show();
		} else {
			$box.empty().hide();
		}
	}

	function syncGlobalState(newState) {
		if (!newState || typeof newState !== 'object') return;
		if (window.mrTeeAiManagerData) {
			window.mrTeeAiManagerData.state = newState;
		}
		if (window.mrTeeAdminData) {
			window.mrTeeAdminData.ai = newState;
		}

		// Update all AI Manager panels on the page
		$('.mr-tee-ai-manager-panel').each(function() {
			renderPanelFromState($(this), newState);
		});

		// Update Product Configurator tab badge count
		const count = Array.isArray(newState.models) ? newState.models.length : 0;
		$('#mr-tee-tab-ai-badge').text(count);

		// Sync every `ai_image` field's model <select> & API key warning in Visual Placement Stage live
		syncAllFieldModelDropdowns(newState);
		$('.mr-tee-ai-key-warn').toggle(!newState.hasApiKey);

		// Notify VisualPlacementStage & any external listeners to refresh per-field capability buttons
		$(document).trigger('mrTeeAiStateUpdated', [newState]);
	}

	function syncAllFieldModelDropdowns(state) {
		const models = Array.isArray(state.models) ? state.models : [];
		const defId = state.defaultModelId || '';
		const defModel = models.find(m => m && m.id === defId) || models[0] || null;
		const defLabel = defModel ? `Par défaut (${defModel.name})` : 'Par défaut (Réglages IA)';

		$('.mr-tee-field-ai-model').each(function() {
			const $sel = $(this);
			const prevVal = $sel.val() || '';
			let html = `<option value="">${escapeHtml(defLabel)}</option>`;
			models.forEach(m => {
				if (!m || !m.id) return;
				const label = `${m.name} [${m.air_id}]`;
				const selected = (prevVal === m.id) ? ' selected' : '';
				html += `<option value="${escapeHtml(m.id)}"${selected}>${escapeHtml(label)}</option>`;
			});
			$sel.html(html);
		});
	}

	function renderPanelFromState($panel, state) {
		const models = Array.isArray(state.models) ? state.models : [];
		const defId = state.defaultModelId || '';

		// 1. Key status pill & clear-key button
		const $pill = $panel.find('[data-ai-key-pill]');
		const $clearBtn = $panel.find('.mr-tee-ai-btn-clear-key');
		if (state.hasApiKey) {
			$pill
				.removeClass('is-missing')
				.addClass('is-configured')
				.text(`✓ Clé active (${state.maskedApiKey || '••••'})`);
			$panel.find('.mr-tee-ai-api-key-input').attr('placeholder', 'Laisser vide pour conserver la clé enregistrée (ou coller une nouvelle clé)...');
			$clearBtn.show();
		} else {
			$pill
				.removeClass('is-configured')
				.addClass('is-missing')
				.text('⚠️ Clé API non configurée');
			$panel.find('.mr-tee-ai-api-key-input').attr('placeholder', 'Collez votre clé API Runware (https://my.runware.ai)...');
			$clearBtn.hide();
		}

		// 2. Global default model select, RMBG model & numeric limits
		const $defSel = $panel.find('.mr-tee-ai-default-model-select');
		if ($defSel.length) {
			let optsHtml = '';
			models.forEach(m => {
				if (!m || !m.id) return;
				const sel = m.id === defId ? ' selected' : '';
				optsHtml += `<option value="${escapeHtml(m.id)}"${sel}>${escapeHtml(m.name)} [${escapeHtml(m.air_id)}]</option>`;
			});
			$defSel.html(optsHtml);
		}
		if (state.rmbgModel) {
			$panel.find('.mr-tee-ai-rmbg-model-select').val(state.rmbgModel);
		}
		if (state.rateLimitPerHour !== undefined) {
			$panel.find('.mr-tee-ai-rate-limit-input').val(state.rateLimitPerHour);
		}
		if (state.cleanupDays !== undefined) {
			$panel.find('.mr-tee-ai-cleanup-days-input').val(state.cleanupDays);
		}

		// 3. Models count & grid
		$panel.find('.mr-tee-ai-models-count').text(models.length);
		const $grid = $panel.find('.mr-tee-ai-models-grid');
		if (!$grid.length) return;

		if (!models.length) {
			$grid.html('<p class="description">Aucun modèle IA configuré. Collez un Model ID Runware ci-dessus pour ajouter votre premier modèle.</p>');
			return;
		}

		let gridHtml = '';
		models.forEach(m => {
			if (!m || !m.id) return;
			const isDef = m.id === defId;
			const spec = (m.spec && typeof m.spec === 'object' && Object.keys(m.spec).length) ? m.spec : null;
			const tMode = spec ? (spec.transparency_mode || 'none') : 'none';
			const hasAlpha = Boolean(spec && spec.supports_transparency && tMode !== 'none');
			const isDep = Boolean(spec && spec.status === 'deprecated');
			const qOpts = (spec && Array.isArray(spec.quality_options)) ? spec.quality_options : [];
			const fmts = (spec && Array.isArray(spec.output_formats)) ? spec.output_formats : [];
			const maxRefs = (spec && parseInt(spec.max_refs, 10)) || 0;
			const price = (spec && spec.pricing_label) || '';

			let alphaBadge = '<span class="mr-tee-ai-badge is-warn">Non synchronisé</span>';
			if (hasAlpha) {
				alphaBadge = tMode === 'settings_background_ref_only'
					? '<span class="mr-tee-ai-badge is-alpha">✨ Alpha (1 réf.)</span>'
					: '<span class="mr-tee-ai-badge is-alpha">✨ Fond transparent natif</span>';
			} else if (spec) {
				alphaBadge = '<span class="mr-tee-ai-badge is-muted">Fond opaque</span>';
			}

			let capsHtml = '';
			if (qOpts.length) {
				const qStr = qOpts.map(q => (typeof q === 'object' ? (q.value || '') : String(q))).filter(Boolean).join(' · ');
				capsHtml += `<span class="mr-tee-ai-cap-chip"><strong>Qualités :</strong> ${escapeHtml(qStr)}</span>`;
			} else if (m.quality) {
				capsHtml += `<span class="mr-tee-ai-cap-chip"><strong>Qualité :</strong> ${escapeHtml(String(m.quality).toUpperCase())}</span>`;
			}
			if (fmts.length) {
				capsHtml += `<span class="mr-tee-ai-cap-chip">${escapeHtml(fmts.join('/'))}</span>`;
			}
			if (maxRefs > 0) {
				capsHtml += `<span class="mr-tee-ai-cap-chip">Max ${maxRefs} réf.</span>`;
			} else if (spec && (!spec.input_key || spec.input_key === 'none')) {
				capsHtml += '<span class="mr-tee-ai-cap-chip">Text-to-Image</span>';
			}
			if (spec) {
				const dimChip = spec.dimensions_mode === 'discrete'
					? `${(spec.dimension_presets || []).length} formats fixes`
					: `Dimensions libres (${spec.width_min || 256}–${spec.width_max || 2048} px)`;
				capsHtml += `<span class="mr-tee-ai-cap-chip">${escapeHtml(dimChip)}</span>`;
			}
			if (price) {
				capsHtml += `<span class="mr-tee-ai-cap-chip is-price">${escapeHtml(price)}</span>`;
			}

			gridHtml += `
				<div class="mr-tee-ai-model-card ${isDef ? 'is-default' : ''}" data-model-id="${escapeHtml(m.id)}">
					<div class="mr-tee-ai-model-card-top">
						<div class="mr-tee-ai-model-card-title-wrap">
							<strong class="mr-tee-ai-model-card-name">${escapeHtml(m.name)}</strong>
							<code class="mr-tee-ai-model-card-air">${escapeHtml(m.air_id)}</code>
						</div>
						<div class="mr-tee-ai-model-card-badges">
							${isDef ? '<span class="mr-tee-ai-badge is-default">★ Défaut</span>' : ''}
							${isDep ? '<span class="mr-tee-ai-badge is-warn">⚠️ Déprécié</span>' : ''}
							${alphaBadge}
						</div>
					</div>
					<div class="mr-tee-ai-model-card-caps">${capsHtml}</div>
					<div class="mr-tee-ai-model-card-actions">
						${!isDef ? `<button type="button" class="button button-small mr-tee-ai-card-set-default" data-model-id="${escapeHtml(m.id)}">★ Par défaut</button>` : ''}
						<button type="button" class="button button-small mr-tee-ai-card-sync" data-model-id="${escapeHtml(m.id)}" title="Synchroniser les caractéristiques depuis Runware">↻ Sync</button>
						<button type="button" class="button button-small mr-tee-ai-card-edit" data-model-id="${escapeHtml(m.id)}">✏️ Modifier</button>
						<button type="button" class="button button-small mr-tee-ai-card-delete" data-model-id="${escapeHtml(m.id)}">✕ Supprimer</button>
					</div>
				</div>
			`;
		});
		$grid.html(gridHtml);
	}

	function resetModelForm($panel) {
		const $form = $panel.find('.mr-tee-ai-model-form');
		$form.attr('data-editing-id', '');
		$form.data('lastInspectedAir', '');
		$form.data('autoFilledName', '');
		$form.find('.mr-tee-ai-mf-spec-json').val('');
		$form.find('.mr-tee-ai-mf-name').val('');
		$form.find('.mr-tee-ai-mf-air').val('');
		$form.find('.mr-tee-ai-mf-quality').val('');
		$form.find('.mr-tee-ai-mf-ref-format').val('auto');
		$form.find('.mr-tee-ai-mf-dimensions').val('');
		$form.find('.mr-tee-ai-mf-neg').val('');
		$form.find('.mr-tee-ai-mf-set-default').prop('checked', false);
		$form.find('.mr-tee-ai-spec-preview').empty().hide();
		setStatus($form.find('.mr-tee-ai-detect-status'), '', '');
		$panel.find('.mr-tee-ai-form-heading').html('<span aria-hidden="true">➕</span> Ajouter un Modèle de Génération d\'Image IA');
		$form.find('.mr-tee-ai-mf-submit').html('<span aria-hidden="true">✨</span> Ajouter le modèle IA');
		$form.find('.mr-tee-ai-mf-cancel').hide();
	}

	function inspectRunwareModel($panel, forceRefresh) {
		const cfg = getConfig();
		if (!cfg) return;

		const $form = $panel.find('.mr-tee-ai-model-form');
		const $airInput = $form.find('.mr-tee-ai-mf-air');
		const $detectBtn = $form.find('.mr-tee-ai-mf-detect-btn');
		const $detectStatus = $form.find('.mr-tee-ai-detect-status');
		const airId = ($airInput.val() || '').trim();

		if (!airId || !airId.includes(':')) {
			if (forceRefresh) {
				setStatus($detectStatus, 'Veuillez saisir un Model ID Runware valide (ex : bytedance:seedream@5.5).', 'error');
				$airInput.trigger('focus');
			}
			return;
		}

		const airKey = airId.toLowerCase();
		if (!forceRefresh && ($form.data('lastInspectedAir') === airKey || $form.data('inFlightAir') === airKey)) {
			return;
		}

		// Cancel any in-flight inspect request on this form
		const prevXhr = $form.data('inspectXhr');
		if (prevXhr && typeof prevXhr.abort === 'function') {
			prevXhr.abort();
		}

		$detectBtn.prop('disabled', true);
		$form.data('inFlightAir', airKey);
		setStatus($detectStatus, `⏳ Détection automatique de « ${airId} » sur Runware...`, 'loading');

		const xhr = $.post(cfg.ajaxUrl, {
			action: 'mr_tee_ai_inspect_model',
			nonce: cfg.nonce,
			air_id: airId,
			force_refresh: forceRefresh ? 1 : 0,
		});
		$form.data('inspectXhr', xhr);

		xhr
			.done(function(resp) {
				if ($form.data('inspectXhr') !== xhr) return;
				if (resp && resp.success && resp.data && resp.data.model) {
					const m = resp.data.model;
					const spec = m.spec || {};
					$form.data('lastInspectedAir', airKey);
					$form.find('.mr-tee-ai-mf-spec-json').val(JSON.stringify(spec));

					// Auto-populate Name (only if empty or previously auto-filled, so custom edits aren't clobbered)
					const $nameInput = $form.find('.mr-tee-ai-mf-name');
					const curName = ($nameInput.val() || '').trim();
					const prevAuto = String($form.data('autoFilledName') || '');
					if (m.name && (!curName || curName === prevAuto || !$form.attr('data-editing-id'))) {
						$nameInput.val(m.name);
						$form.data('autoFilledName', m.name);
					}

					if (m.air_id) {
						$airInput.val(m.air_id);
					}
					if (m.quality !== undefined) {
						$form.find('.mr-tee-ai-mf-quality').val(m.quality || '');
					}
					if (m.ref_format) {
						$form.find('.mr-tee-ai-mf-ref-format').val(m.ref_format);
					}
					if (m.dimensions !== undefined) {
						$form.find('.mr-tee-ai-mf-dimensions').val(m.dimensions || '');
					}
					if (m.negative_prompt && !($form.find('.mr-tee-ai-mf-neg').val() || '').trim()) {
						$form.find('.mr-tee-ai-mf-neg').val(m.negative_prompt);
					}

					renderSpecPreview($form, spec, m.air_id || airId, m.name || '');

					const alphaSummary = spec.supports_transparency ? 'Fond transparent natif ✓' : 'Fond opaque';
					const qCount = Array.isArray(spec.quality_options) ? spec.quality_options.length : 0;
					setStatus(
						$detectStatus,
						`✓ Caractéristiques détectées (${alphaSummary}${qCount ? ` · ${qCount} qualité(s)` : ''}${spec.pricing_label ? ` · ${spec.pricing_label}` : ''}). Cliquez sur Enregistrer pour sauvegarder.`,
						'ok'
					);
				} else {
					const msg = (resp && resp.data && resp.data.message) || 'Modèle non trouvé dans le catalogue Runware.';
					setStatus($detectStatus, '⚠️ ' + msg, 'error');
					renderSpecPreview($form, null);
				}
			})
			.fail(function(jqXhr, textStatus) {
				if (textStatus === 'abort' || $form.data('inspectXhr') !== xhr) return;
				const msg = (jqXhr && jqXhr.responseJSON && jqXhr.responseJSON.data && jqXhr.responseJSON.data.message) || 'Impossible de récupérer les caractéristiques depuis Runware.';
				setStatus($detectStatus, '⚠️ ' + msg, 'error');
				renderSpecPreview($form, null);
			})
			.always(function() {
				if ($form.data('inspectXhr') === xhr) {
					$form.data('inFlightAir', '');
					$detectBtn.prop('disabled', false);
				}
			});
	}

	function initAiManager() {
		if (window.__mrTeeAiManagerBound) return;
		window.__mrTeeAiManagerBound = true;

		let airDebounceTimer = null;

		// Auto-detect on PASTE into AIR ID field (clears debounce timer to avoid duplicate XHR)
		$(document).on('paste', '.mr-tee-ai-mf-air', function() {
			const $panel = $(this).closest('.mr-tee-ai-manager-panel');
			clearTimeout(airDebounceTimer);
			setTimeout(function() {
				clearTimeout(airDebounceTimer);
				const val = ($panel.find('.mr-tee-ai-mf-air').val() || '').trim();
				if (AIR_ID_REGEX.test(val)) {
					inspectRunwareModel($panel, false);
				}
			}, 60);
		});

		// Prevent Enter key inside AI Manager form inputs from accidentally submitting the outer WP Product #post form
		$(document).on('keydown', '.mr-tee-ai-model-form input[type="text"]', function(e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				if ($(this).hasClass('mr-tee-ai-mf-air')) {
					const $panel = $(this).closest('.mr-tee-ai-manager-panel');
					clearTimeout(airDebounceTimer);
					inspectRunwareModel($panel, false);
				}
			}
		});

		// Auto-detect on debounced typing of a complete AIR ID (provider:model@version)
		$(document).on('input', '.mr-tee-ai-mf-air', function() {
			const $input = $(this);
			const $panel = $input.closest('.mr-tee-ai-manager-panel');
			const $form = $panel.find('.mr-tee-ai-model-form');
			const val = ($input.val() || '').trim();

			if ($form.data('lastInspectedAir') && $form.data('lastInspectedAir') !== val.toLowerCase()) {
				$form.find('.mr-tee-ai-mf-spec-json').val('');
			}

			clearTimeout(airDebounceTimer);
			if (AIR_ID_REGEX.test(val)) {
				airDebounceTimer = setTimeout(function() {
					inspectRunwareModel($panel, false);
				}, 550);
			}
		});

		// Explicit "⚡ Détecter depuis Runware" button (forces fresh schema check)
		$(document).on('click', '.mr-tee-ai-mf-detect-btn', function() {
			const $panel = $(this).closest('.mr-tee-ai-manager-panel');
			clearTimeout(airDebounceTimer);
			inspectRunwareModel($panel, true);
		});

		// Save Global Runware API Key, Default Model, RMBG Model, Rate Limit & Cleanup Days
		$(document).on('click', '.mr-tee-ai-btn-save-settings', function() {
			const cfg = getConfig();
			if (!cfg) return;

			const $btn = $(this);
			const $panel = $btn.closest('.mr-tee-ai-manager-panel');
			const $status = $panel.find('.mr-tee-ai-settings-status');
			const $keyInput = $panel.find('.mr-tee-ai-api-key-input');

			$btn.prop('disabled', true);
			setStatus($status, 'Enregistrement en cours...', 'loading');

			const rawRateLimit = $panel.find('.mr-tee-ai-rate-limit-input').val();
			$.post(cfg.ajaxUrl, {
				action: 'mr_tee_ai_save_settings',
				nonce: cfg.nonce,
				api_key: ($keyInput.val() || '').trim(),
				default_model_id: $panel.find('.mr-tee-ai-default-model-select').val() || '',
				rmbg_model: $panel.find('.mr-tee-ai-rmbg-model-select').val() || 'runware:112@9',
				rate_limit_per_hour: rawRateLimit !== undefined && rawRateLimit !== '' ? rawRateLimit : 15,
				cleanup_days: $panel.find('.mr-tee-ai-cleanup-days-input').val() || 14,
			})
				.done(function(resp) {
					if (resp && resp.success && resp.data) {
						$keyInput.val('');
						syncGlobalState(resp.data.state);
						setStatus($status, resp.data.message || 'Paramètres enregistrés.', 'ok');
					} else {
						setStatus($status, (resp && resp.data && resp.data.message) || 'Erreur lors de l\'enregistrement.', 'error');
					}
				})
				.fail(function(xhr) {
					const msg = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || 'Erreur réseau lors de l\'enregistrement.';
					setStatus($status, '✕ ' + msg, 'error');
				})
				.always(function() {
					$btn.prop('disabled', false);
				});
		});

		// Instant save when changing RMBG fallback model dropdown
		$(document).on('change', '.mr-tee-ai-rmbg-model-select', function() {
			const cfg = getConfig();
			if (!cfg) return;
			const $sel = $(this);
			const $panel = $sel.closest('.mr-tee-ai-manager-panel');
			const $status = $panel.find('.mr-tee-ai-settings-status');
			$sel.prop('disabled', true);
			setStatus($status, 'Mise à jour du modèle de détourage...', 'loading');
			$.post(cfg.ajaxUrl, {
				action: 'mr_tee_ai_save_settings',
				nonce: cfg.nonce,
				rmbg_model: $sel.val() || 'runware:112@9',
			})
				.done(function(resp) {
					if (resp && resp.success && resp.data) {
						syncGlobalState(resp.data.state);
						setStatus($status, '✓ Modèle de détourage mis à jour.', 'ok');
					}
				})
				.always(function() {
					$sel.prop('disabled', false);
				});
		});

		// Revoke / Clear stored Runware API Key
		$(document).on('click', '.mr-tee-ai-btn-clear-key', function() {
			const cfg = getConfig();
			if (!cfg) return;
			if (!window.confirm('Supprimer la clé API Runware enregistrée ? Les générations IA seront désactivées tant qu\'une nouvelle clé ne sera pas ajoutée.')) {
				return;
			}

			const $btn = $(this);
			const $panel = $btn.closest('.mr-tee-ai-manager-panel');
			const $status = $panel.find('.mr-tee-ai-settings-status');
			const $keyInput = $panel.find('.mr-tee-ai-api-key-input');

			$btn.prop('disabled', true);
			setStatus($status, 'Suppression de la clé en cours...', 'loading');

			$.post(cfg.ajaxUrl, {
				action: 'mr_tee_ai_save_settings',
				nonce: cfg.nonce,
				clear_api_key: 1,
			})
				.done(function(resp) {
					if (resp && resp.success && resp.data) {
						$keyInput.val('');
						syncGlobalState(resp.data.state);
						setStatus($status, resp.data.message || 'Clé API supprimée.', 'ok');
					} else {
						setStatus($status, (resp && resp.data && resp.data.message) || 'Impossible de supprimer la clé.', 'error');
					}
				})
				.fail(function(xhr) {
					const msg = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || 'Erreur réseau lors de la suppression de la clé.';
					setStatus($status, '✕ ' + msg, 'error');
				})
				.always(function() {
					$btn.prop('disabled', false);
				});
		});

		// Instant save when changing default model dropdown
		$(document).on('change', '.mr-tee-ai-default-model-select', function() {
			const cfg = getConfig();
			if (!cfg) return;
			const $sel = $(this);
			const $panel = $sel.closest('.mr-tee-ai-manager-panel');
			const $status = $panel.find('.mr-tee-ai-settings-status');
			const modelId = $sel.val() || '';
			if (!modelId) return;

			const prevModelId = (cfg.state && cfg.state.defaultModelId) || '';
			$sel.prop('disabled', true);
			setStatus($status, 'Mise à jour du modèle par défaut...', 'loading');

			$.post(cfg.ajaxUrl, {
				action: 'mr_tee_ai_set_default_model',
				nonce: cfg.nonce,
				model_id: modelId,
			})
				.done(function(resp) {
					if (resp && resp.success && resp.data) {
						syncGlobalState(resp.data.state);
						setStatus($status, resp.data.message || 'Modèle par défaut mis à jour.', 'ok');
					} else {
						if (prevModelId) $sel.val(prevModelId);
						setStatus($status, '✕ ' + ((resp && resp.data && resp.data.message) || 'Impossible de mettre à jour le modèle par défaut.'), 'error');
					}
				})
				.fail(function(xhr) {
					if (prevModelId) $sel.val(prevModelId);
					const msg = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || 'Erreur réseau lors de la mise à jour du modèle par défaut.';
					setStatus($status, '✕ ' + msg, 'error');
				})
				.always(function() {
					$sel.prop('disabled', false);
				});
		});

		// Test Runware API Connection
		$(document).on('click', '.mr-tee-ai-btn-test-key', function() {
			const cfg = getConfig();
			if (!cfg) return;

			const $btn = $(this);
			const $panel = $btn.closest('.mr-tee-ai-manager-panel');
			const $status = $panel.find('.mr-tee-ai-settings-status');
			const typedKey = ($panel.find('.mr-tee-ai-api-key-input').val() || '').trim();

			$btn.prop('disabled', true);
			setStatus($status, 'Test de connexion à l\'API Runware...', 'loading');

			$.post(cfg.ajaxUrl, {
				action: 'mr_tee_ai_test_connection',
				nonce: cfg.nonce,
				api_key: typedKey,
			})
				.done(function(resp) {
					if (resp && resp.success && resp.data) {
						setStatus($status, '✓ ' + (resp.data.message || 'Connexion réussie !'), 'ok');
					} else {
						setStatus($status, '✕ ' + ((resp && resp.data && resp.data.message) || 'Échec de connexion Runware.'), 'error');
					}
				})
				.fail(function(xhr) {
					const msg = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || 'Impossible de joindre le serveur.';
					setStatus($status, '✕ ' + msg, 'error');
				})
				.always(function() {
					$btn.prop('disabled', false);
				});
		});

		// Add or Update AI Model (includes detected Runware `spec_json`)
		$(document).on('click', '.mr-tee-ai-mf-submit', function() {
			const cfg = getConfig();
			if (!cfg) return;

			const $btn = $(this);
			const $panel = $btn.closest('.mr-tee-ai-manager-panel');
			const $form = $panel.find('.mr-tee-ai-model-form');
			const $status = $panel.find('.mr-tee-ai-model-form-status');

			const name = ($form.find('.mr-tee-ai-mf-name').val() || '').trim();
			const airId = ($form.find('.mr-tee-ai-mf-air').val() || '').trim();
			if (!airId) {
				setStatus($status, 'Veuillez renseigner le Model ID (AIR ID, ex : bytedance:seedream@5.5).', 'error');
				$form.find('.mr-tee-ai-mf-air').trigger('focus');
				return;
			}

			$btn.prop('disabled', true);
			setStatus($status, 'Enregistrement & sauvegarde des caractéristiques Runware...', 'loading');

			$.post(cfg.ajaxUrl, {
				action: 'mr_tee_ai_save_model',
				nonce: cfg.nonce,
				editing_id: $form.attr('data-editing-id') || '',
				name: name || airId,
				air_id: airId,
				quality: ($form.find('.mr-tee-ai-mf-quality').val() || '').trim(),
				ref_format: $form.find('.mr-tee-ai-mf-ref-format').val() || 'auto',
				dimensions: ($form.find('.mr-tee-ai-mf-dimensions').val() || '').trim(),
				negative_prompt: ($form.find('.mr-tee-ai-mf-neg').val() || '').trim(),
				spec_json: ($form.find('.mr-tee-ai-mf-spec-json').val() || '').trim(),
				set_default: $form.find('.mr-tee-ai-mf-set-default').is(':checked') ? 1 : 0,
			})
				.done(function(resp) {
					if (resp && resp.success && resp.data) {
						syncGlobalState(resp.data.state);
						resetModelForm($panel);
						setStatus($status, '✓ ' + (resp.data.message || 'Modèle IA enregistré.'), 'ok');
					} else {
						setStatus($status, '✕ ' + ((resp && resp.data && resp.data.message) || 'Erreur lors de l\'enregistrement.'), 'error');
					}
				})
				.fail(function(xhr) {
					const msg = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || 'Erreur réseau.';
					setStatus($status, '✕ ' + msg, 'error');
				})
				.always(function() {
					$btn.prop('disabled', false);
				});
		});

		// Cancel Editing Model
		$(document).on('click', '.mr-tee-ai-mf-cancel', function() {
			const $panel = $(this).closest('.mr-tee-ai-manager-panel');
			resetModelForm($panel);
			setStatus($panel.find('.mr-tee-ai-model-form-status'), '', '');
		});

		// Edit Model Card -> populate form & show saved Runware spec preview
		$(document).on('click', '.mr-tee-ai-card-edit', function() {
			const cfg = getConfig();
			if (!cfg || !cfg.state || !Array.isArray(cfg.state.models)) return;

			const modelId = $(this).attr('data-model-id') || '';
			const model = cfg.state.models.find(m => m && m.id === modelId);
			if (!model) return;

			const $panel = $(this).closest('.mr-tee-ai-manager-panel');
			const $form = $panel.find('.mr-tee-ai-model-form');

			$form.attr('data-editing-id', model.id);
			$form.data('lastInspectedAir', (model.air_id || '').toLowerCase());
			$form.data('autoFilledName', '');
			$form.find('.mr-tee-ai-mf-name').val(model.name || '');
			$form.find('.mr-tee-ai-mf-air').val(model.air_id || '');
			$form.find('.mr-tee-ai-mf-quality').val(model.quality || '');
			$form.find('.mr-tee-ai-mf-ref-format').val(model.ref_format || 'auto');
			$form.find('.mr-tee-ai-mf-dimensions').val(model.dimensions || '');
			$form.find('.mr-tee-ai-mf-neg').val(model.negative_prompt || '');
			$form.find('.mr-tee-ai-mf-set-default').prop('checked', model.id === cfg.state.defaultModelId);

			const hasSpec = model.spec && typeof model.spec === 'object' && Object.keys(model.spec).length > 0;
			$form.find('.mr-tee-ai-mf-spec-json').val(hasSpec ? JSON.stringify(model.spec) : '');
			renderSpecPreview($form, hasSpec ? model.spec : null, model.air_id, model.name);
			setStatus($form.find('.mr-tee-ai-detect-status'), '', '');

			$panel.find('.mr-tee-ai-form-heading').html(`<span aria-hidden="true">✏️</span> Modifier le modèle : ${escapeHtml(model.name)}`);
			$form.find('.mr-tee-ai-mf-submit').html('<span aria-hidden="true">💾</span> Mettre à jour le modèle');
			$form.find('.mr-tee-ai-mf-cancel').show();
			$form.find('.mr-tee-ai-mf-air').trigger('focus');
		});

		// Sync single saved model card from Runware
		$(document).on('click', '.mr-tee-ai-card-sync', function() {
			const cfg = getConfig();
			if (!cfg) return;

			const $btn = $(this);
			const $panel = $btn.closest('.mr-tee-ai-manager-panel');
			const $libStatus = $panel.find('.mr-tee-ai-library-status');
			const modelId = $btn.attr('data-model-id') || '';
			if (!modelId) return;

			$btn.prop('disabled', true);
			setStatus($libStatus, '⏳ Synchronisation depuis Runware...', 'loading');

			$.post(cfg.ajaxUrl, {
				action: 'mr_tee_ai_sync_model',
				nonce: cfg.nonce,
				model_id: modelId,
			})
				.done(function(resp) {
					if (resp && resp.success && resp.data) {
						syncGlobalState(resp.data.state);
						setStatus($libStatus, '✓ ' + (resp.data.message || 'Modèle synchronisé.'), 'ok');
					} else {
						setStatus($libStatus, '✕ ' + ((resp && resp.data && resp.data.message) || 'Impossible de synchroniser ce modèle.'), 'error');
					}
				})
				.fail(function(xhr) {
					const msg = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || 'Erreur réseau lors de la synchronisation.';
					setStatus($libStatus, '✕ ' + msg, 'error');
				})
				.always(function() {
					$btn.prop('disabled', false);
				});
		});

		// Sync ALL saved models from Runware
		$(document).on('click', '.mr-tee-ai-btn-sync-all', function() {
			const cfg = getConfig();
			if (!cfg) return;

			const $btn = $(this);
			const $panel = $btn.closest('.mr-tee-ai-manager-panel');
			const $libStatus = $panel.find('.mr-tee-ai-library-status');

			$btn.prop('disabled', true);
			setStatus($libStatus, '⏳ Synchronisation de tous les modèles avec Runware OpenAPI...', 'loading');

			$.post(cfg.ajaxUrl, {
				action: 'mr_tee_ai_sync_model',
				nonce: cfg.nonce,
				sync_all: 1,
			})
				.done(function(resp) {
					if (resp && resp.success && resp.data) {
						syncGlobalState(resp.data.state);
						setStatus($libStatus, '✓ ' + (resp.data.message || 'Modèles synchronisés.'), 'ok');
					} else {
						setStatus($libStatus, '✕ ' + ((resp && resp.data && resp.data.message) || 'Synchronisation échouée.'), 'error');
					}
				})
				.fail(function(xhr) {
					const msg = (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || 'Erreur réseau.';
					setStatus($libStatus, '✕ ' + msg, 'error');
				})
				.always(function() {
					$btn.prop('disabled', false);
				});
		});

		// Set Default Model from Card
		$(document).on('click', '.mr-tee-ai-card-set-default', function() {
			const cfg = getConfig();
			if (!cfg) return;

			const $btn = $(this);
			const modelId = $btn.attr('data-model-id') || '';
			if (!modelId) return;

			$btn.prop('disabled', true);
			$.post(cfg.ajaxUrl, {
				action: 'mr_tee_ai_set_default_model',
				nonce: cfg.nonce,
				model_id: modelId,
			})
				.done(function(resp) {
					if (resp && resp.success && resp.data) {
						syncGlobalState(resp.data.state);
					}
				})
				.always(function() {
					$btn.prop('disabled', false);
				});
		});

		// Delete Model from Card
		$(document).on('click', '.mr-tee-ai-card-delete', function() {
			const cfg = getConfig();
			if (!cfg) return;

			const $btn = $(this);
			const modelId = $btn.attr('data-model-id') || '';
			if (!modelId) return;

			const cardName = $btn.closest('.mr-tee-ai-model-card').find('.mr-tee-ai-model-card-name').text() || modelId;
			if (!window.confirm(`Supprimer le modèle IA « ${cardName} » ?`)) {
				return;
			}

			$btn.prop('disabled', true);
			$.post(cfg.ajaxUrl, {
				action: 'mr_tee_ai_delete_model',
				nonce: cfg.nonce,
				model_id: modelId,
			})
				.done(function(resp) {
					if (resp && resp.success && resp.data) {
						syncGlobalState(resp.data.state);
					} else {
						window.alert((resp && resp.data && resp.data.message) || 'Impossible de supprimer ce modèle.');
					}
				})
				.always(function() {
					$btn.prop('disabled', false);
				});
		});

		// Metabox convenience button: Back to Visual Studio tab
		$(document).on('click', '.mr-tee-ai-btn-back-to-studio', function() {
			$('#mr-tee-tab-btn-stage').trigger('click');
		});

		// Metabox convenience link inside AI field inspector: Jump to AI Manager tab
		$(document).on('click', '.mr-tee-btn-open-ai-manager-tab', function(e) {
			e.preventDefault();
			$('#mr-tee-tab-btn-ai').trigger('click');
		});

		// Expose syncGlobalState cleanly so Product Studio inline "Sync spec" button can update shared state
		window.mrTeeAiSyncGlobalState = syncGlobalState;
	}

	$(document).ready(initAiManager);
})(jQuery);
