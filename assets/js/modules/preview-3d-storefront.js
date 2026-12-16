/**
 * Mr. Tee Editor - Storefront Interactive 3D Preview Controller
 *
 * Lazily imported ONLY when a shopper clicks the "Aperçu 3D" button at the bottom
 * of the product image (0 KB impact on initial page load and non-3D products).
 *
 * Bridges live SVG customization layers (TTF fonts, OpenType-SVG 3D fonts, normal photos,
 * AI-generated images, cliparts, repeaters) onto the OGL 3D viewer in real time.
 *
 * @package MrTeeEditor\Assets\Modules
 */

import { MrTee3DViewer, SHAPE_PRESETS } from './preview-3d-engine.js?v=2.9.8';

export class StorefrontPreview3D {
	/**
	 * @param {Object} app Active MrTeeFrontendApp instance.
	 */
	constructor(app) {
		this.app = app;
		this.config = (app && app.config) || {};
		this.p3d = (this.config && this.config.preview_3d) || {};

		this.galleryRoot = document.getElementById('mr-tee-gallery-root');
		this.viewport = this.galleryRoot ? this.galleryRoot.querySelector('.mr-tee-gallery-viewport') : null;
		this.stageEl = this.galleryRoot ? this.galleryRoot.querySelector('.mr-tee-3d-stage') : null;
		this.canvasHost = this.stageEl ? this.stageEl.querySelector('.mr-tee-3d-canvas-host') : null;
		this.loaderEl = this.stageEl ? this.stageEl.querySelector('.mr-tee-3d-loader') : null;
		this.errorEl = this.stageEl ? this.stageEl.querySelector('.mr-tee-3d-error') : null;
		this.openBtn = this.galleryRoot ? this.galleryRoot.querySelector('.mr-tee-3d-toggle-btn') : null;
		this.closeBtn = this.stageEl ? this.stageEl.querySelector('.mr-tee-3d-close-btn') : null;
		this.resetBtn = this.stageEl ? this.stageEl.querySelector('.mr-tee-3d-reset-btn') : null;
		this.spinBtn = this.stageEl ? this.stageEl.querySelector('.mr-tee-3d-spin-btn') : null;

		this.viewer = null;
		this.isOpen = false;
		this.isLoaded = false;
		this._loadPromise = null;
		this._updateTimer = null;
		this._lastSyncQueuedAt = 0;
		this._lastSyncCompletedAt = 0;
		this._lastFocusedSideId = '';
		this._syncing = false;
		this._pendingResync = false;
		this._lastTextureKeyByMesh = new Map();

		this.bindStageControls();
	}

	bindStageControls() {
		if (!this.stageEl) return;

		// Stop pointer/touch gestures inside 3D stage from triggering underlying 2D gallery swipe
		['pointerdown', 'touchstart', 'touchmove', 'mousedown'].forEach((evt) => {
			this.stageEl.addEventListener(evt, (e) => {
				if (!this.isOpen) return;
				e.stopPropagation();
			}, { passive: true });
		});

		if (this.closeBtn) {
			this.closeBtn.addEventListener('click', (e) => {
				e.preventDefault();
				e.stopPropagation();
				this.close();
			});
		}

		if (this.resetBtn) {
			this.resetBtn.addEventListener('click', (e) => {
				e.preventDefault();
				e.stopPropagation();
				if (this.viewer) this.viewer.resetCamera(false);
			});
		}

		if (this.spinBtn) {
			this.spinBtn.addEventListener('click', (e) => {
				e.preventDefault();
				e.stopPropagation();
				if (!this.viewer) return;
				const next = !this.viewer.options.autoRotate;
				this.viewer.setAutoRotate(next);
				this.syncSpinButton(next);
			});
		}

		// Close 3D view on Escape key
		this._onKeyDown = (e) => {
			if (this.isOpen && e.key === 'Escape') {
				this.close();
			}
		};
		document.addEventListener('keydown', this._onKeyDown);
	}

	syncSpinButton(active) {
		if (!this.spinBtn) return;
		this.spinBtn.classList.toggle('is-active', Boolean(active));
		this.spinBtn.setAttribute('aria-pressed', active ? 'true' : 'false');
	}

	setLoading(loading) {
		if (this.loaderEl) {
			this.loaderEl.hidden = !loading;
		}
		if (this.stageEl) {
			this.stageEl.classList.toggle('is-loading', Boolean(loading));
		}
	}

	setError(message = '') {
		if (!this.errorEl) return;
		if (message) {
			this.errorEl.textContent = message;
			this.errorEl.hidden = false;
		} else {
			this.errorEl.textContent = '';
			this.errorEl.hidden = true;
		}
	}

	/**
	 * Resolve the UV aspect ratio for a print side.
	 */
	getSideAspectRatio(sideId = 'front') {
		const sideDef = (this.app && typeof this.app.getSideDef === 'function')
			? this.app.getSideDef(sideId)
			: null;
		const rw = (sideDef && parseFloat(sideDef.print_real_width)) || parseFloat(this.config.print_real_width) || 0;
		const rh = (sideDef && parseFloat(sideDef.print_real_height)) || parseFloat(this.config.print_real_height) || 0;
		if (rw > 0 && rh > 0) return rw / rh;
		const preset = SHAPE_PRESETS[this.p3d.shape_preset || 'mug_11oz'] || SHAPE_PRESETS.mug_11oz;
		return (preset.realWidth || 20) / (preset.realHeight || 9.5);
	}

	/**
	 * Resolve which preview view ID provides the 2D UV layout for a given print side.
	 */
	resolveViewIdForSide(sideId = 'front') {
		const views = Array.isArray(this.config.preview_views) ? this.config.preview_views : [];
		const explicitUvView = this.p3d.uv_view_id ? String(this.p3d.uv_view_id) : '';
		if (explicitUvView && (sideId === 'front' || !sideId)) {
			const hit = views.find((v) => v && String(v.id) === explicitUvView);
			if (hit) return String(hit.id);
		}
		const sideViews = views.filter((v) => v && String(v.side_id || 'front') === String(sideId || 'front'));
		const fullMatch = sideViews.find((v) => v.view_role === 'full') || sideViews[0];
		if (fullMatch && fullMatch.id) return String(fullMatch.id);
		if (this.app && this.app.stage && typeof this.app.stage.getActiveViewId === 'function') {
			const activeVid = this.app.stage.getActiveViewId() || '';
			if (activeVid && typeof this.app.getViewMeta === 'function') {
				const meta = this.app.getViewMeta(activeVid);
				if (meta && meta.customizable === false) {
					return '';
				}
			}
			return activeVid;
		}
		return views[0] && views[0].id ? String(views[0].id) : '';
	}

	/**
	 * Ensure any active OpenType-SVG fonts (including partial bootstrap upgrades for newly typed chars)
	 * are loaded before rasterizing the 3D texture, without downloading the 68 KB PrintExporter module.
	 */
	async ensureSvgFontsReady() {
		const renderer = typeof window !== 'undefined' ? window.mrTeeSvgRenderer : null;
		if (!renderer || typeof renderer.ensureSvgFontLoaded !== 'function') return;
		const fonts = (window.mrTeeProductData && window.mrTeeProductData.fonts) || {};
		const neededTextByFont = new Map();

		const walk = (nodes) => {
			if (!Array.isArray(nodes)) return;
			for (const n of nodes) {
				if (!n || typeof n !== 'object' || n.hide) continue;
				if (n.fontId) {
					const fId = String(n.fontId);
					const prev = neededTextByFont.get(fId) || '';
					neededTextByFont.set(fId, prev + String(n.value || ''));
				}
				if (Array.isArray(n.items)) walk(n.items);
			}
		};
		walk(this.app && this.app.currentLayers);

		const hasMissingPartialChar = (fontData, text) => {
			if (!fontData || !fontData.partial || !text) return false;
			const glyphs = fontData.glyphs || {};
			for (const ch of Array.from(String(text))) {
				if (/^\s$/.test(ch)) continue;
				const g = typeof renderer.resolveSvgGlyph === 'function'
					? renderer.resolveSvgGlyph(glyphs, ch, fontData.defaultAdv || 500)
					: glyphs[ch];
				if (!g || !g.svg) return true;
			}
			return false;
		};

		const tasks = [];
		for (const [fId, rawText] of neededTextByFont.entries()) {
			const cleanKey = fId.toLowerCase().replace(/[\s\-]+/g, '_');
			const fDef = fonts[fId] || fonts[cleanKey] || null;
			if (!fDef || (fDef.font_type !== 'opentype_svg' && !fDef.color_svg)) continue;
			const existing = renderer.getSvgFontData(fId);
			const priorityText = fDef.uppercase ? rawText.toUpperCase() : rawText;
			if (!existing || hasMissingPartialChar(existing, priorityText)) {
				tasks.push(
					renderer.ensureSvgFontLoaded(fId, fDef, {
						prewarmGlyphs: false,
						priorityText,
						uppercaseOnly: Boolean(fDef.uppercase),
					}).catch(() => null)
				);
			}
		}
		if (tasks.length > 0) {
			await Promise.all(tasks);
		}
	}

	/**
	 * Open the interactive 3D preview overlay inside the gallery viewport.
	 */
	async open() {
		if (!this.stageEl || !this.canvasHost) return;
		this.isOpen = true;
		this.stageEl.hidden = false;
		this.stageEl.classList.add('is-open');
		if (this.galleryRoot) {
			this.galleryRoot.classList.add('is-3d-open');
		}
		if (this.openBtn) {
			this.openBtn.setAttribute('aria-expanded', 'true');
		}
		this.setError('');

		try {
			// Let mobile browser lay out the newly visible stage before measuring canvas bounds
			await new Promise((r) => requestAnimationFrame(() => r()));
			await this.ensureViewerLoaded();
			if (this.viewer) {
				if (typeof this.viewer.setVisible === 'function') {
					this.viewer.setVisible(true);
				}
				this.viewer.resize();
				this.viewer.setAutoRotate(this.p3d.auto_rotate !== false);
				this.syncSpinButton(this.viewer.options.autoRotate);
				this.viewer.renderNow();
			}
			await this.syncTexturesNow();
			if (this.viewer && this.isOpen) {
				requestAnimationFrame(() => {
					if (!this.viewer || !this.isOpen) return;
					if (typeof this.viewer.setVisible === 'function') this.viewer.setVisible(true);
					this.viewer.resize();
					this.viewer.renderNow();
				});
			}
		} catch (err) {
			console.error('[MrTee 3D Storefront] Failed to initialize 3D preview:', err);
			const i18n = (window.mrTeeProductData && window.mrTeeProductData.i18n) || {};
			this.setError(i18n.preview3dError || 'Impossible de charger l\'aperçu 3D sur cet appareil.');
		} finally {
			this.setLoading(false);
		}
	}

	/**
	 * Close the 3D overlay and return cleanly to the 2D product image view.
	 */
	close() {
		this.isOpen = false;
		if (this._updateTimer) {
			clearTimeout(this._updateTimer);
			this._updateTimer = null;
		}
		if (this.stageEl) {
			this.stageEl.classList.remove('is-open');
			this.stageEl.hidden = true;
		}
		if (this.galleryRoot) {
			this.galleryRoot.classList.remove('is-3d-open');
		}
		if (this.openBtn) {
			this.openBtn.setAttribute('aria-expanded', 'false');
		}
		if (this.viewer) {
			// Pause auto-rotation while hidden so background GPU usage is 0%
			this.viewer.setAutoRotate(false);
		}
	}

	toggle() {
		if (this.isOpen) {
			this.close();
		} else {
			this.open();
		}
	}

	async ensureViewerLoaded() {
		if (this.isLoaded && this.viewer) return;
		if (this._loadPromise) return this._loadPromise;

		this.setLoading(true);
		this._loadPromise = (async () => {
			const primarySideId = (Array.isArray(this.config.print_sides) && this.config.print_sides[0] && this.config.print_sides[0].id)
				? String(this.config.print_sides[0].id)
				: 'front';
			this._lastFocusedSideId = primarySideId;
			const ratio = this.getSideAspectRatio(primarySideId);

			this.viewer = new MrTee3DViewer(this.canvasHost, {
				shapePreset: this.p3d.shape_preset || 'mug_11oz',
				modelUrl: this.p3d.model_url || '',
				targetMesh: this.p3d.target_mesh || 'print_area',
				sideMeshMap: (this.p3d.side_mesh_map && typeof this.p3d.side_mesh_map === 'object') ? this.p3d.side_mesh_map : {},
				baseColor: this.p3d.base_color || '#ffffff',
				accentColor: this.p3d.accent_color || this.p3d.base_color || '#ffffff',
				materialFinish: this.p3d.material_finish || 'ceramic_gloss',
				uvFlipY: Boolean(this.p3d.uv_flip_y),
				uvOffsetX: parseFloat(this.p3d.uv_offset_x) || 0,
				uvOffsetY: parseFloat(this.p3d.uv_offset_y) || 0,
				uvScaleX: parseFloat(this.p3d.uv_scale_x) || 1,
				uvScaleY: parseFloat(this.p3d.uv_scale_y) || 1,
				autoRotate: this.p3d.auto_rotate !== false,
				wheelRequiresModifier: true,
				aspectRatio: ratio,
			});

			await this.viewer.loadModel();
			this.isLoaded = true;
		})().catch((err) => {
			this._loadPromise = null;
			throw err;
		});

		return this._loadPromise;
	}

	/**
	 * Responsive leading + trailing live update triggered whenever the shopper types, deletes,
	 * switches fonts (TTF or OpenType-SVG), uploads a photo, or generates an AI image.
	 */
	scheduleTextureUpdate(delayMs) {
		if (!this.isOpen || !this.isLoaded || !this.viewer) return;

		if (this._syncing) {
			this._pendingResync = true;
			return;
		}

		const isMobile = typeof window !== 'undefined' && window.innerWidth < 768;
		const baseWait = typeof delayMs === 'number' ? delayMs : (isMobile ? 90 : 60);
		const now = Date.now();
		const sinceLastComplete = now - this._lastSyncCompletedAt;

		// Fire immediately (16ms) if no sync ran recently so the first keystroke/edit feels instant,
		// and guarantee periodic updates every <= 140ms even during continuous fast typing/deleting
		let wait = baseWait;
		if (sinceLastComplete > 220 && !this._updateTimer) {
			wait = 16;
		} else if (this._lastSyncQueuedAt > 0 && (now - this._lastSyncQueuedAt) >= 140) {
			wait = 0;
		}

		if (!this._lastSyncQueuedAt) {
			this._lastSyncQueuedAt = now;
		}
		if (this._updateTimer) clearTimeout(this._updateTimer);
		this._updateTimer = setTimeout(() => {
			this._updateTimer = null;
			this._lastSyncQueuedAt = 0;
			this.syncTexturesNow().catch(() => {});
		}, wait);
	}

	/**
	 * Render current live SVG design layer(s) onto the 3D object's UV-mapped printable mesh(es),
	 * skipping redundant rasterizations when the generated SVG has not changed.
	 */
	async syncTexturesNow() {
		if (!this.isOpen || !this.viewer || !this.app) return;
		if (this._syncing) {
			this._pendingResync = true;
			return;
		}

		this._syncing = true;
		try {
			if (typeof this.app.computeMergedScene === 'function') {
				this.app.computeMergedScene();
			}

			await this.ensureSvgFontsReady();

			const printSides = Array.isArray(this.config.print_sides) && this.config.print_sides.length > 0
				? this.config.print_sides
				: [{ id: 'front' }];
			const primarySideId = String(printSides[0].id || 'front');
			const sideMeshMap = (this.p3d.side_mesh_map && typeof this.p3d.side_mesh_map === 'object')
				? this.p3d.side_mesh_map
				: {};

			// Build list of (sideId -> targetMeshName) pairs to paint onto the 3D object
			const targets = [];
			const primaryMesh = sideMeshMap[primarySideId] || this.p3d.target_mesh || 'print_area';
			targets.push({ sideId: primarySideId, meshName: primaryMesh });

			for (let i = 1; i < printSides.length; i++) {
				const sid = String(printSides[i].id || '');
				if (!sid) continue;
				let meshName = sideMeshMap[sid] || '';
				// Built-in flat_3d supports Recto/Verso out of the box on print_area_back
				if (!meshName && this.p3d.shape_preset === 'flat_3d' && sid === 'back') {
					meshName = 'print_area_back';
				}
				if (meshName) {
					targets.push({ sideId: sid, meshName });
				}
			}

			const isMobile = typeof window !== 'undefined' && window.innerWidth < 768;
			const maxSize = isMobile ? 768 : 1024;
			const baseColor = this.p3d.base_color || '#ffffff';

			for (const t of targets) {
				const viewId = this.resolveViewIdForSide(t.sideId);
				const ratio = this.getSideAspectRatio(t.sideId);
				const svgMarkup = this.app.renderViewSvg(viewId, {
					sideId: t.sideId,
					aspectRatio: ratio,
					idPrefix: `p3d-${t.sideId}-`,
				});

				const cacheKey = `${baseColor}|${maxSize}|${svgMarkup}`;
				if (this._lastTextureKeyByMesh.get(t.meshName) === cacheKey) {
					continue;
				}

				const updated = await this.viewer.updateDesignFromSvg(svgMarkup, {
					meshName: t.meshName,
					aspectRatio: ratio,
					maxSize,
					baseColor,
				});
				if (updated) {
					this._lastTextureKeyByMesh.set(t.meshName, cacheKey);
				}
			}
		} catch (err) {
			console.warn('[MrTee 3D Storefront] Texture sync warning:', err);
		} finally {
			this._syncing = false;
			this._lastSyncCompletedAt = Date.now();
			if (this._pendingResync) {
				this._pendingResync = false;
				this.scheduleTextureUpdate(30);
			}
		}
	}

	/**
	 * Orient the 3D camera toward a side ONLY when switching to a DIFFERENT side on a multi-side
	 * product (so typing/editing on the active side never snaps or overrides the shopper's 3D rotation!).
	 */
	focusSide(sideId, force = false) {
		if (!this.isOpen || !this.viewer || !sideId) return;
		const nextSide = String(sideId);
		const printSides = Array.isArray(this.config.print_sides) ? this.config.print_sides : [];
		if (!force) {
			if (printSides.length <= 1) {
				this._lastFocusedSideId = nextSide;
				return;
			}
			if (this._lastFocusedSideId === nextSide) {
				return;
			}
		}
		this._lastFocusedSideId = nextSide;
		this.viewer.focusSide(nextSide);
	}

	destroy() {
		if (this._updateTimer) clearTimeout(this._updateTimer);
		if (this._onKeyDown) document.removeEventListener('keydown', this._onKeyDown);
		this._lastTextureKeyByMesh.clear();
		if (this.viewer) {
			this.viewer.destroy();
			this.viewer = null;
		}
	}
}
