/**
 * Mr. Tee Editor - WP Admin 3D Studio & UV Map Template Controller
 *
 * Dynamically imported by mr-tee-admin.js ONLY when the admin opens the "Aperçu 3D" tab
 * or clicks the inline "Aperçu 3D" preview button in Studio Visuel.
 *
 * @package MrTeeEditor\Assets\Modules
 */

import {
	MrTee3DViewer,
	SHAPE_PRESETS,
	extractDocumentFontFaceCss,
} from './preview-3d-engine.js?v=2.9.8';

function escapeXmlAttr(str) {
	return String(str === undefined || str === null ? '' : str)
		.replace(/&/g, '&amp;')
		.replace(/"/g, '&quot;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;');
}

export class AdminPreview3DController {
	/**
	 * @param {Object} adminApp Active MrTeeAdminApp instance from mr-tee-admin.js.
	 */
	constructor(adminApp) {
		this.adminApp = adminApp;
		this.data = window.mrTeeAdminData || {};
		this.tabViewer = null;
		this.studioViewer = null;
		this.studio3dOpen = false;
		this.isHighlighting = false;
		this.lastMeshes = [];
		this.lastUvMeta = null;
		this._tabLoadedKey = '';
		this._studioLoadedKey = '';
		this._refreshTimer = null;

		this.bindEvents();
	}

	/**
	 * Read live 3D configuration from the #tab-3d form controls.
	 */
	readFormState() {
		const enabledEl = document.getElementById('mr_tee_3d_enabled');
		const shapeChecked = document.querySelector('input[name="mr_tee_config[preview_3d][shape_preset]"]:checked');
		const shapePreset = shapeChecked ? shapeChecked.value : 'mug_11oz';
		const modelUrlEl = document.getElementById('mr_tee_3d_model_url');
		const targetMeshEl = document.getElementById('mr_tee_3d_target_mesh');
		const finishEl = document.getElementById('mr_tee_3d_material_finish');
		const baseColorEl = document.getElementById('mr_tee_3d_base_color');
		const accentColorEl = document.getElementById('mr_tee_3d_accent_color');
		const autoRotateEl = document.getElementById('mr_tee_3d_auto_rotate');
		const uvFlipEl = document.getElementById('mr_tee_3d_uv_flip_y');
		const uvOffXEl = document.getElementById('mr_tee_3d_uv_offset_x');
		const uvOffYEl = document.getElementById('mr_tee_3d_uv_offset_y');
		const uvScaleXEl = document.getElementById('mr_tee_3d_uv_scale_x');
		const uvScaleYEl = document.getElementById('mr_tee_3d_uv_scale_y');
		const sideMapEl = document.getElementById('mr_tee_3d_side_mesh_map');

		let sideMeshMap = {};
		if (sideMapEl && sideMapEl.value) {
			try {
				const parsed = JSON.parse(sideMapEl.value);
				if (parsed && typeof parsed === 'object') sideMeshMap = parsed;
			} catch (e) {}
		}

		const realW = parseFloat(document.getElementById('mr_tee_real_width')?.value) || 20;
		const realH = parseFloat(document.getElementById('mr_tee_real_height')?.value) || 9.5;
		const aspectRatio = realH > 0 ? (realW / realH) : 2.1053;

		return {
			enabled: Boolean(enabledEl && enabledEl.checked),
			shapePreset,
			modelUrl: modelUrlEl ? modelUrlEl.value.trim() : '',
			targetMesh: (targetMeshEl && targetMeshEl.value.trim()) || 'print_area',
			sideMeshMap,
			materialFinish: finishEl ? finishEl.value : 'ceramic_gloss',
			baseColor: baseColorEl ? baseColorEl.value : '#ffffff',
			accentColor: accentColorEl ? accentColorEl.value : '#ffffff',
			autoRotate: autoRotateEl ? autoRotateEl.checked : true,
			uvFlipY: Boolean(uvFlipEl && uvFlipEl.checked),
			uvOffsetX: parseFloat(uvOffXEl ? uvOffXEl.value : 0) || 0,
			uvOffsetY: parseFloat(uvOffYEl ? uvOffYEl.value : 0) || 0,
			uvScaleX: Math.max(0.1, parseFloat(uvScaleXEl ? uvScaleXEl.value : 1) || 1),
			uvScaleY: Math.max(0.1, parseFloat(uvScaleYEl ? uvScaleYEl.value : 1) || 1),
			aspectRatio,
		};
	}

	/**
	 * Compose a single crisp SVG representing ALL visible fields on the active Studio Visuel canvas
	 * (supports TTF text, OpenType-SVG 3D color fonts, normal images, AI images, rotations & scaling).
	 */
	composeActiveSideSvg(targetRatio = 0) {
		const ratio = targetRatio > 0
			? targetRatio
			: (this.adminApp && typeof this.adminApp.getStageAspectRatio === 'function'
				? this.adminApp.getStageAspectRatio()
				: 1.0);
		const safeRatio = Math.max(0.2, Math.min(5.0, ratio || 1.0));
		const vbW = 1000;
		const vbH = Number((1000 / safeRatio).toFixed(2));

		const boxes = Array.from(document.querySelectorAll('#mr-tee-boxes-container .mr-tee-field-box:not(.is-other-side)'));
		const parts = [];

		for (const boxEl of boxes) {
			if (boxEl.style.display === 'none') continue;
			const idx = parseInt(boxEl.getAttribute('data-field-index'), 10);
			if (Number.isNaN(idx)) continue;

			const bl = parseFloat(document.getElementById(`mr_tee_field_left_${idx}`)?.value) || 0;
			const bt = parseFloat(document.getElementById(`mr_tee_field_top_${idx}`)?.value) || 0;
			const bw = parseFloat(document.getElementById(`mr_tee_field_width_${idx}`)?.value) || 40;
			const bh = parseFloat(document.getElementById(`mr_tee_field_height_${idx}`)?.value) || 10;
			const br = parseFloat(document.getElementById(`mr_tee_field_rotate_${idx}`)?.value) || 0;

			const x = (bl / 100) * vbW;
			const y = (bt / 100) * vbH;
			const w = (bw / 100) * vbW;
			const h = (bh / 100) * vbH;
			const cx = x + w / 2;
			const cy = y + h / 2;
			const rotAttr = Math.abs(br) > 0.01 ? ` transform="rotate(${br.toFixed(2)} ${cx.toFixed(2)} ${cy.toFixed(2)})"` : '';

			const holder = document.getElementById(`mr-tee-box-svg-${idx}`);
			if (!holder) continue;

			const fieldType = boxEl.getAttribute('data-field-type') || 'text';
			if (fieldType === 'image' || fieldType === 'ai_image') {
				const imgEl = holder.querySelector('img');
				const src = imgEl ? (imgEl.getAttribute('src') || '') : '';
				if (src) {
					const fitEl = document.querySelector(`[name="mr_tee_config[text_lines][${idx}][image_fit]"]`);
					const fit = (fitEl && fitEl.value === 'cover') ? 'xMidYMid slice' : 'xMidYMid meet';
					parts.push(`<g${rotAttr}><image x="${x.toFixed(2)}" y="${y.toFixed(2)}" width="${w.toFixed(2)}" height="${h.toFixed(2)}" href="${escapeXmlAttr(src)}" preserveAspectRatio="${fit}" /></g>`);
				}
				continue;
			}

			// Text field (standard TTF or OpenType-SVG 3D color font): embed the live box <svg> cleanly
			const innerSvg = holder.querySelector('svg');
			if (innerSvg) {
				const clone = innerSvg.cloneNode(true);
				clone.setAttribute('x', x.toFixed(2));
				clone.setAttribute('y', y.toFixed(2));
				clone.setAttribute('width', w.toFixed(2));
				clone.setAttribute('height', h.toFixed(2));
				clone.removeAttribute('style');
				clone.removeAttribute('class');
				const xml = new XMLSerializer().serializeToString(clone);
				parts.push(`<g${rotAttr}>${xml}</g>`);
			}
		}

		const fontCss = extractDocumentFontFaceCss();
		const styleTag = fontCss ? `<style>${fontCss}</style>` : '';
		return `<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 ${vbW} ${vbH}" width="${vbW}" height="${vbH}">${styleTag}${parts.join('')}</svg>`;
	}

	/* ========================================================================
	 * Event Binding
	 * ====================================================================== */

	bindEvents() {
		const enabledCb = document.getElementById('mr_tee_3d_enabled');
		if (enabledCb) {
			enabledCb.addEventListener('change', () => {
				this.syncEnabledBadge();
				if (this.adminApp && typeof this.adminApp.markDirty === 'function') this.adminApp.markDirty();
			});
		}

		// Shape preset cards
		document.querySelectorAll('input[name="mr_tee_config[preview_3d][shape_preset]"]').forEach((radio) => {
			radio.addEventListener('change', () => {
				const val = radio.value;
				document.querySelectorAll('.mr-tee-3d-shape-card').forEach((card) => {
					card.classList.toggle('is-selected', card.contains(radio));
				});
				const glbPanel = document.getElementById('mr-tee-3d-glb-panel');
				if (glbPanel) glbPanel.style.display = val === 'custom_glb' ? '' : 'none';

				// Auto-update recommended material finish & default mesh for built-in presets
				const preset = SHAPE_PRESETS[val];
				if (preset && val !== 'custom_glb') {
					const finishEl = document.getElementById('mr_tee_3d_material_finish');
					if (finishEl) finishEl.value = preset.finish;
					const meshHidden = document.getElementById('mr_tee_3d_target_mesh');
					if (meshHidden) meshHidden.value = preset.defaultMesh;
				}
				this.reloadTabModel(true);
			});
		});

		// Custom .glb upload button & file input
		const glbBtn = document.getElementById('mr_tee_3d_glb_upload_btn');
		const glbInput = document.getElementById('mr_tee_3d_glb_file');
		if (glbBtn && glbInput) {
			glbBtn.addEventListener('click', (e) => {
				e.preventDefault();
				glbInput.click();
			});
			glbInput.addEventListener('change', () => {
				if (glbInput.files && glbInput.files[0]) {
					this.uploadGlbFile(glbInput.files[0]);
					glbInput.value = '';
				}
			});
		}

		// Manual URL load button
		const loadUrlBtn = document.getElementById('mr_tee_3d_load_url_btn');
		if (loadUrlBtn) {
			loadUrlBtn.addEventListener('click', (e) => {
				e.preventDefault();
				this.reloadTabModel(true);
			});
		}

		// Mesh selector dropdown
		const meshSelect = document.getElementById('mr_tee_3d_target_mesh_select');
		if (meshSelect) {
			meshSelect.addEventListener('change', () => {
				const hidden = document.getElementById('mr_tee_3d_target_mesh');
				if (hidden) hidden.value = meshSelect.value;
				if (this.tabViewer) {
					this.tabViewer.applyMaterialSettings({ targetMesh: meshSelect.value });
					if (this.isHighlighting) {
						this.tabViewer.highlightMesh(meshSelect.value, 0.72);
					}
					this.refreshUvPreview();
					this.syncTabTexture();
				}
				if (this.adminApp && typeof this.adminApp.markDirty === 'function') this.adminApp.markDirty();
			});
		}

		// Highlight mesh toggle button
		const hlBtn = document.getElementById('mr_tee_3d_highlight_mesh_btn');
		if (hlBtn) {
			hlBtn.addEventListener('click', (e) => {
				e.preventDefault();
				this.isHighlighting = !this.isHighlighting;
				hlBtn.setAttribute('aria-pressed', this.isHighlighting ? 'true' : 'false');
				hlBtn.classList.toggle('button-primary', this.isHighlighting);
				if (this.tabViewer) {
					const st = this.readFormState();
					this.tabViewer.highlightMesh(this.isHighlighting ? st.targetMesh : '', 0.72);
				}
			});
		}

		// Material, colors & UV calibration live controls
		const liveIds = [
			'mr_tee_3d_material_finish',
			'mr_tee_3d_base_color',
			'mr_tee_3d_accent_color',
			'mr_tee_3d_auto_rotate',
			'mr_tee_3d_uv_flip_y',
			'mr_tee_3d_uv_offset_x',
			'mr_tee_3d_uv_offset_y',
			'mr_tee_3d_uv_scale_x',
			'mr_tee_3d_uv_scale_y',
		];
		liveIds.forEach((id) => {
			const el = document.getElementById(id);
			if (!el) return;
			const evt = (el.type === 'checkbox' || el.tagName === 'SELECT') ? 'change' : 'input';
			el.addEventListener(evt, () => {
				const st = this.readFormState();
				if (this.tabViewer) {
					this.tabViewer.applyMaterialSettings(st);
					this.tabViewer.setAutoRotate(st.autoRotate);
					if (id === 'mr_tee_3d_base_color' || id === 'mr_tee_3d_uv_flip_y') {
						this.refreshUvPreview();
						this.scheduleTextureRefresh();
					}
				}
				if (this.studioViewer && this.studio3dOpen) {
					this.studioViewer.applyMaterialSettings(st);
					this.studioViewer.setAutoRotate(st.autoRotate);
				}
			});
		});

		// Reset UV calibration button
		const uvResetBtn = document.getElementById('mr_tee_3d_uv_reset_btn');
		if (uvResetBtn) {
			uvResetBtn.addEventListener('click', (e) => {
				e.preventDefault();
				const setVal = (id, v) => {
					const el = document.getElementById(id);
					if (el) {
						if (el.type === 'checkbox') el.checked = Boolean(v);
						else el.value = String(v);
					}
				};
				setVal('mr_tee_3d_uv_flip_y', false);
				setVal('mr_tee_3d_uv_offset_x', 0);
				setVal('mr_tee_3d_uv_offset_y', 0);
				setVal('mr_tee_3d_uv_scale_x', 1);
				setVal('mr_tee_3d_uv_scale_y', 1);
				if (this.tabViewer) {
					this.tabViewer.applyMaterialSettings(this.readFormState());
					this.refreshUvPreview();
				}
				if (this.adminApp && typeof this.adminApp.markDirty === 'function') this.adminApp.markDirty();
			});
		}

		// Inspector stage micro-controls
		document.getElementById('mr_tee_3d_admin_refresh')?.addEventListener('click', (e) => {
			e.preventDefault();
			this.syncTabTexture();
		});
		document.getElementById('mr_tee_3d_admin_reset')?.addEventListener('click', (e) => {
			e.preventDefault();
			if (this.tabViewer) this.tabViewer.resetCamera(false);
		});
		document.getElementById('mr_tee_3d_admin_spin')?.addEventListener('click', (e) => {
			e.preventDefault();
			if (!this.tabViewer) return;
			const next = !this.tabViewer.options.autoRotate;
			this.tabViewer.setAutoRotate(next);
			e.currentTarget.setAttribute('aria-pressed', next ? 'true' : 'false');
		});

		// Apply UV Map as 2D Studio Background button
		document.getElementById('mr_tee_3d_apply_uv_btn')?.addEventListener('click', (e) => {
			e.preventDefault();
			this.applyUvTemplateAs2DBackground();
		});

		// Auto-center active field onto detected front printable UV face
		document.getElementById('mr_tee_3d_auto_zone_btn')?.addEventListener('click', (e) => {
			e.preventDefault();
			this.autoPlaceFieldOnFrontFace();
		});

		// Jump back to Studio Visuel 2D
		document.getElementById('mr_tee_3d_go_studio_btn')?.addEventListener('click', (e) => {
			e.preventDefault();
			if (this.adminApp && typeof this.adminApp.switchTab === 'function') {
				this.adminApp.switchTab('tab-stage');
			}
		});

		// Inline Studio Visuel 3D controls
		document.getElementById('mr-tee-studio-3d-back')?.addEventListener('click', (e) => {
			e.preventDefault();
			this.closeStudio3D();
		});
		document.getElementById('mr-tee-studio-3d-reset')?.addEventListener('click', (e) => {
			e.preventDefault();
			if (this.studioViewer) this.studioViewer.resetCamera(false);
		});
		document.getElementById('mr-tee-studio-3d-spin')?.addEventListener('click', (e) => {
			e.preventDefault();
			if (!this.studioViewer) return;
			const next = !this.studioViewer.options.autoRotate;
			this.studioViewer.setAutoRotate(next);
			e.currentTarget.setAttribute('aria-pressed', next ? 'true' : 'false');
		});
		document.getElementById('mr-tee-studio-3d-config')?.addEventListener('click', (e) => {
			e.preventDefault();
			this.closeStudio3D();
			if (this.adminApp && typeof this.adminApp.switchTab === 'function') {
				this.adminApp.switchTab('tab-3d');
			}
		});
	}

	syncEnabledBadge() {
		const enabled = Boolean(document.getElementById('mr_tee_3d_enabled')?.checked);
		const badge = document.getElementById('mr-tee-tab-3d-badge');
		if (badge) {
			badge.textContent = enabled ? 'ON' : 'OFF';
			badge.classList.toggle('is-on', enabled);
		}
	}

	setStatus(elId, message, tone = 'info') {
		const el = document.getElementById(elId);
		if (!el) return;
		el.textContent = message || '';
		el.classList.remove('is-info', 'is-success', 'is-error');
		if (message) el.classList.add(`is-${tone}`);
	}

	/* ========================================================================
	 * Tab 2: Live 3D Inspector
	 * ====================================================================== */

	async onTabActivated() {
		this.syncUvViewDropdown();
		const host = document.getElementById('mr-tee-3d-admin-host');
		if (!host) return;

		if (!this.tabViewer) {
			const st = this.readFormState();
			this.tabViewer = new MrTee3DViewer(host, { ...st, preserveDrawingBuffer: true });
			await this.reloadTabModel(true);
		} else {
			this.tabViewer.resize();
			const st = this.readFormState();
			const key = `${st.shapePreset}|${st.modelUrl}|${st.shapePreset === 'flat_3d' ? st.aspectRatio.toFixed(3) : ''}`;
			if (key !== this._tabLoadedKey) {
				await this.reloadTabModel(true);
			} else {
				this.tabViewer.applyMaterialSettings(st);
				await this.syncTabTexture();
			}
		}
	}

	onTabDeactivated() {
		if (this.tabViewer) {
			this.tabViewer.setAutoRotate(false);
		}
	}

	async reloadTabModel(force = false) {
		if (!this.tabViewer) return;
		const st = this.readFormState();
		const key = `${st.shapePreset}|${st.modelUrl}|${st.shapePreset === 'flat_3d' ? st.aspectRatio.toFixed(3) : ''}`;
		if (!force && key === this._tabLoadedKey) return;

		const loader = document.getElementById('mr-tee-3d-admin-loader');
		if (loader) loader.hidden = false;
		this.setStatus('mr-tee-3d-glb-status', '');

		try {
			const meshes = await this.tabViewer.loadModel(st);
			this._tabLoadedKey = key;
			this.lastMeshes = meshes || [];

			// Sync auto-detected targetMesh back to input if custom_glb picked a new mesh
			const activeTarget = this.tabViewer.options.targetMesh || st.targetMesh;
			const targetHidden = document.getElementById('mr_tee_3d_target_mesh');
			if (targetHidden && activeTarget) {
				targetHidden.value = activeTarget;
			}

			this.populateMeshSelectors(this.lastMeshes, activeTarget);
			this.refreshUvPreview();
			await this.syncTabTexture();

			if (this.isHighlighting) {
				this.tabViewer.highlightMesh(activeTarget, 0.72);
			}
		} catch (err) {
			this.setStatus('mr-tee-3d-glb-status', err.message || 'Erreur lors du chargement du modèle 3D.', 'error');
		} finally {
			if (loader) loader.hidden = true;
		}
	}

	populateMeshSelectors(meshes, selectedMesh) {
		const sel = document.getElementById('mr_tee_3d_target_mesh_select');
		if (sel) {
			sel.innerHTML = '';
			const list = Array.isArray(meshes) && meshes.length > 0
				? meshes
				: [{ name: selectedMesh || 'print_area', hasUv: true, uvAspectRatio: 1 }];

			list.forEach((m) => {
				const opt = document.createElement('option');
				opt.value = m.name;
				const ratioTxt = m.hasUv && m.uvAspectRatio ? ` · UV ${m.uvAspectRatio}:1` : (m.hasUv ? ' · UV' : ' · sans UV');
				const matTxt = m.materialName ? ` [${m.materialName}]` : '';
				opt.textContent = `${m.name}${matTxt}${ratioTxt}`;
				if (m.name === selectedMesh) opt.selected = true;
				sel.appendChild(opt);
			});

			if (sel.value) {
				const hidden = document.getElementById('mr_tee_3d_target_mesh');
				if (hidden) hidden.value = sel.value;
			}
		}

		this.populateSideMeshMapUI(meshes);
	}

	populateSideMeshMapUI(meshes) {
		const wrap = document.getElementById('mr-tee-3d-sidemap-wrap');
		const listEl = document.getElementById('mr-tee-3d-sidemap-list');
		const hiddenEl = document.getElementById('mr_tee_3d_side_mesh_map');
		if (!wrap || !listEl || !hiddenEl) return;

		const sides = (this.adminApp && Array.isArray(this.adminApp.printSides)) ? this.adminApp.printSides : [];
		if (sides.length <= 1) {
			wrap.style.display = 'none';
			return;
		}
		wrap.style.display = '';

		let map = {};
		try {
			const parsed = JSON.parse(hiddenEl.value || '{}');
			if (parsed && typeof parsed === 'object') map = parsed;
		} catch (e) {}

		listEl.innerHTML = '';
		sides.forEach((side, idx) => {
			const row = document.createElement('div');
			row.className = 'mr-tee-3d-sidemap-row';

			const lbl = document.createElement('span');
			lbl.textContent = side.label || side.id;
			row.appendChild(lbl);

			const select = document.createElement('select');
			select.className = 'mr-tee-3d-select';
			const defOpt = document.createElement('option');
			defOpt.value = '';
			defOpt.textContent = idx === 0 ? '— Mesh principal —' : '— Aucun (non mappé) —';
			select.appendChild(defOpt);

			(meshes || []).forEach((m) => {
				const o = document.createElement('option');
				o.value = m.name;
				o.textContent = m.name;
				if (map[side.id] === m.name) o.selected = true;
				select.appendChild(o);
			});

			select.addEventListener('change', () => {
				if (select.value) map[side.id] = select.value;
				else delete map[side.id];
				hiddenEl.value = JSON.stringify(map);
				if (this.tabViewer) {
					this.tabViewer.applyMaterialSettings({ sideMeshMap: map });
				}
				if (this.adminApp && typeof this.adminApp.markDirty === 'function') this.adminApp.markDirty();
			});

			row.appendChild(select);
			listEl.appendChild(row);
		});
	}

	syncUvViewDropdown() {
		const sel = document.getElementById('mr_tee_3d_uv_view_id');
		if (!sel || !this.adminApp || !Array.isArray(this.adminApp.previewViews)) return;
		const curVal = sel.value;
		sel.innerHTML = '<option value="">Automatique (Vue principale de la face)</option>';
		this.adminApp.previewViews.forEach((v) => {
			if (!v || !v.id) return;
			const opt = document.createElement('option');
			opt.value = v.id;
			opt.textContent = v.label || v.id;
			if (v.id === curVal) opt.selected = true;
			sel.appendChild(opt);
		});
	}

	refreshUvPreview() {
		if (!this.tabViewer) return;
		const st = this.readFormState();
		const uvMeta = this.tabViewer.generateUvTemplateDataUrl(st.targetMesh, {
			maxWidth: 1200,
			baseColor: st.baseColor,
		});
		this.lastUvMeta = uvMeta;

		const dimsEl = document.getElementById('mr-tee-3d-uv-dims');
		const thumbEl = document.getElementById('mr-tee-3d-uv-thumb');
		const phEl = document.getElementById('mr-tee-3d-uv-placeholder');

		if (uvMeta) {
			if (dimsEl) {
				dimsEl.textContent = `${uvMeta.suggestedRealW} × ${uvMeta.suggestedRealH} cm (ratio ${uvMeta.aspectRatio}:1)`;
			}
			if (thumbEl) {
				thumbEl.src = uvMeta.dataUrl;
				thumbEl.style.display = 'block';
			}
			if (phEl) phEl.style.display = 'none';
		} else if (dimsEl) {
			dimsEl.textContent = 'UV non détecté sur ce mesh';
		}
	}

	scheduleTextureRefresh() {
		if (this._refreshTimer) clearTimeout(this._refreshTimer);
		this._refreshTimer = setTimeout(() => {
			this._refreshTimer = null;
			this.syncTabTexture();
			if (this.studio3dOpen) this.syncStudioTexture();
		}, 160);
	}

	async syncTabTexture() {
		if (!this.tabViewer) return;
		const st = this.readFormState();
		const ratio = (this.lastUvMeta && this.lastUvMeta.aspectRatio) || st.aspectRatio;
		const svg = this.composeActiveSideSvg(ratio);
		await this.tabViewer.updateDesignFromSvg(svg, {
			meshName: st.targetMesh,
			aspectRatio: ratio,
			maxSize: 1024,
			baseColor: st.baseColor,
		});
	}

	/* ========================================================================
	 * AJAX Uploads (.glb 3D model + Persistent UV Map Background PNG)
	 * ====================================================================== */

	async uploadGlbFile(file) {
		if (!file) return;
		const btn = document.getElementById('mr_tee_3d_glb_upload_btn');
		if (btn) btn.disabled = true;
		this.setStatus('mr-tee-3d-glb-status', `Envoi de ${file.name}...`, 'info');

		try {
			const fd = new FormData();
			fd.append('action', 'mr_tee_upload_3d_model');
			fd.append('nonce', this.data.nonce || '');
			fd.append('product_id', String(this.data.productId || 0));
			fd.append('model_file', file);

			const resp = await fetch(this.data.ajaxUrl || window.ajaxurl, {
				method: 'POST',
				body: fd,
				credentials: 'same-origin',
			});
			const json = await resp.json();
			if (!json || !json.success || !json.data || !json.data.url) {
				throw new Error((json && json.data && json.data.message) || 'Échec de l\'upload du modèle 3D.');
			}

			const urlEl = document.getElementById('mr_tee_3d_model_url');
			const fnHidden = document.getElementById('mr_tee_3d_model_filename');
			const fnSpan = document.getElementById('mr-tee-3d-glb-filename');
			if (urlEl) urlEl.value = json.data.url;
			if (fnHidden) fnHidden.value = json.data.filename || file.name;
			if (fnSpan) fnSpan.textContent = json.data.filename || file.name;

			// Auto-enable 3D preview & auto-open 3D on storefront when admin uploads a custom UV-mapped .glb
			const enCb = document.getElementById('mr_tee_3d_enabled');
			if (enCb && !enCb.checked) {
				enCb.checked = true;
				this.syncEnabledBadge();
			}
			const autoOpenCb = document.getElementById('mr_tee_3d_default_open_3d');
			if (autoOpenCb && !autoOpenCb.checked) {
				autoOpenCb.checked = true;
			}
			if (this.adminApp && typeof this.adminApp.markDirty === 'function') this.adminApp.markDirty();

			await this.reloadTabModel(true);
			const meshCount = this.lastMeshes.length;
			this.setStatus('mr-tee-3d-glb-status', `✓ Modèle chargé (${meshCount} mesh${meshCount > 1 ? 'es' : ''} détecté${meshCount > 1 ? 's' : ''}). Cliquez « Appliquer la carte UV + Configurer le Studio 2D » pour tout configurer en 1 clic !`, 'success');
		} catch (err) {
			this.setStatus('mr-tee-3d-glb-status', err.message || 'Erreur lors de l\'envoi du modèle 3D.', 'error');
		} finally {
			if (btn) btn.disabled = false;
		}
	}

	async autoPlaceFieldOnFrontFace(preferredIdx = null) {
		if (!this.tabViewer) {
			await this.onTabActivated();
		}
		if (!this.tabViewer || typeof this.tabViewer.detectFrontPrintZone !== 'function') return null;
		const st = this.readFormState();
		const zone = this.tabViewer.detectFrontPrintZone(st.targetMesh);
		if (!zone) {
			this.setStatus('mr-tee-3d-uv-status', 'Impossible de détecter une face avant UV sur ce mesh.', 'error');
			return null;
		}
		if (this.adminApp && typeof this.adminApp.applyAutoZoneToField === 'function') {
			const applied = this.adminApp.applyAutoZoneToField(zone, preferredIdx);
			if (applied) {
				await this.syncTabTexture();
				this.setStatus(
					'mr-tee-3d-uv-status',
					`✓ Champ centré sur la face avant 3D (X:${zone.box_left}%, Y:${zone.box_top}%, L:${zone.box_width}%, rot:${zone.box_rotate}°).`,
					'success'
				);
			}
		}
		return zone;
	}

	async applyUvTemplateAs2DBackground() {
		if (!this.tabViewer) {
			await this.onTabActivated();
		}
		if (!this.lastUvMeta) {
			this.refreshUvPreview();
		}
		if (!this.lastUvMeta || !this.lastUvMeta.dataUrl) {
			this.setStatus('mr-tee-3d-uv-status', 'Impossible de générer la carte UV pour ce mesh (aucune coordonnée UV trouvée).', 'error');
			return;
		}

		const btn = document.getElementById('mr_tee_3d_apply_uv_btn');
		if (btn) btn.disabled = true;
		this.setStatus('mr-tee-3d-uv-status', 'Enregistrement de la carte UV...', 'info');

		try {
			const st = this.readFormState();
			const fd = new FormData();
			fd.append('action', 'mr_tee_save_uv_template');
			fd.append('nonce', this.data.nonce || '');
			fd.append('product_id', String(this.data.productId || 0));
			fd.append('mesh_name', this.lastUvMeta.meshName || st.targetMesh || 'print_area');
			fd.append('image_data', this.lastUvMeta.dataUrl);

			const resp = await fetch(this.data.ajaxUrl || window.ajaxurl, {
				method: 'POST',
				body: fd,
				credentials: 'same-origin',
			});
			const json = await resp.json();
			if (!json || !json.success || !json.data || !json.data.url) {
				throw new Error((json && json.data && json.data.message) || 'Échec de l\'enregistrement de la carte UV.');
			}

			const savedUrl = json.data.url;
			const uvUrlInput = document.getElementById('mr_tee_3d_uv_template_url');
			if (uvUrlInput) uvUrlInput.value = savedUrl;

			// Auto-enable 3D preview when applying UV template
			const enCb = document.getElementById('mr_tee_3d_enabled');
			if (enCb && !enCb.checked) {
				enCb.checked = true;
				this.syncEnabledBadge();
			}

			const syncDims = Boolean(document.getElementById('mr_tee_3d_uv_sync_dims')?.checked);
			const autoZoneChecked = Boolean(document.getElementById('mr_tee_3d_uv_auto_zone')?.checked);
			const detectedZone = (autoZoneChecked && this.tabViewer && typeof this.tabViewer.detectFrontPrintZone === 'function')
				? this.tabViewer.detectFrontPrintZone(st.targetMesh)
				: null;

			if (this.adminApp && typeof this.adminApp.applyUvTemplateToActiveView === 'function') {
				this.adminApp.applyUvTemplateToActiveView(savedUrl, {
					realWidth: this.lastUvMeta.suggestedRealW,
					realHeight: this.lastUvMeta.suggestedRealH,
					unit: 'cm',
					syncDims,
					autoZone: detectedZone,
				});
			}

			await this.syncTabTexture();
			const zoneNote = detectedZone ? ` + 1er champ centré (rot ${detectedZone.box_rotate}°)` : '';
			this.setStatus(
				'mr-tee-3d-uv-status',
				`✓ Carte UV (${this.lastUvMeta.suggestedRealW}×${this.lastUvMeta.suggestedRealH} cm) appliquée${zoneNote} !`,
				'success'
			);
		} catch (err) {
			this.setStatus('mr-tee-3d-uv-status', err.message || 'Erreur lors de l\'application de la carte UV.', 'error');
		} finally {
			if (btn) btn.disabled = false;
		}
	}

	/* ========================================================================
	 * Tab 1 (Studio Visuel): Inline Live 3D Toggle Overlay
	 * ====================================================================== */

	async toggleStudio3D() {
		if (this.studio3dOpen) {
			this.closeStudio3D();
		} else {
			await this.openStudio3D();
		}
	}

	async openStudio3D() {
		const panel = document.getElementById('mr-tee-studio-3d-panel');
		const host = document.getElementById('mr-tee-studio-3d-host');
		const wrap2d = document.getElementById('mr-tee-stage-canvas-wrap');
		const toggleBtn = document.getElementById('mr-tee-stage-3d-toggle');
		const loader = document.getElementById('mr-tee-studio-3d-loader');
		if (!panel || !host) return;

		this.studio3dOpen = true;
		if (wrap2d) wrap2d.style.display = 'none';
		panel.hidden = false;
		if (toggleBtn) {
			toggleBtn.classList.add('is-active');
			toggleBtn.setAttribute('aria-pressed', 'true');
		}

		const st = this.readFormState();
		const key = `${st.shapePreset}|${st.modelUrl}|${st.shapePreset === 'flat_3d' ? st.aspectRatio.toFixed(3) : ''}`;

		if (loader) loader.hidden = false;
		try {
			if (!this.studioViewer) {
				this.studioViewer = new MrTee3DViewer(host, st);
				await this.studioViewer.loadModel(st);
				this._studioLoadedKey = key;
			} else {
				this.studioViewer.resize();
				if (key !== this._studioLoadedKey) {
					await this.studioViewer.loadModel(st);
					this._studioLoadedKey = key;
				} else {
					this.studioViewer.applyMaterialSettings(st);
				}
				this.studioViewer.setAutoRotate(st.autoRotate);
			}
			await this.syncStudioTexture();
		} catch (err) {
			console.error('[MrTee 3D Studio] Preview error:', err);
		} finally {
			if (loader) loader.hidden = true;
		}
	}

	closeStudio3D() {
		const panel = document.getElementById('mr-tee-studio-3d-panel');
		const wrap2d = document.getElementById('mr-tee-stage-canvas-wrap');
		const toggleBtn = document.getElementById('mr-tee-stage-3d-toggle');

		this.studio3dOpen = false;
		if (panel) panel.hidden = true;
		if (wrap2d) wrap2d.style.display = '';
		if (toggleBtn) {
			toggleBtn.classList.remove('is-active');
			toggleBtn.setAttribute('aria-pressed', 'false');
		}
		if (this.studioViewer) {
			this.studioViewer.setAutoRotate(false);
		}
	}

	async syncStudioTexture() {
		if (!this.studioViewer || !this.studio3dOpen) return;
		const st = this.readFormState();
		const svg = this.composeActiveSideSvg(st.aspectRatio);
		await this.studioViewer.updateDesignFromSvg(svg, {
			meshName: st.targetMesh,
			aspectRatio: st.aspectRatio,
			maxSize: 1024,
			baseColor: st.baseColor,
		});
	}
}
