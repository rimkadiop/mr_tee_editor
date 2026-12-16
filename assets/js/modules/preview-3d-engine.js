/**
 * Mr. Tee Editor - Lightweight 3D Preview Engine (oframe/ogl)
 *
 * Zero-dependency ES6 WebGL viewer powering both the Storefront interactive 3D preview
 * and the WP Admin 3D Inspector / UV Template Generator.
 *
 * Features:
 * - Built-in UV-mapped 3D shapes (Mug 330ml, Insulated Tumbler, Beveled 3D Flat Card/Plaque)
 * - Custom Blender/glTF `.glb` / `.gltf` model loading via OGL GLTFLoader
 * - Automatic mesh inspection & UV map template generation for the 2D Configurator background
 * - Studio 3-point + hemisphere + Fresnel specular shader with material finish presets
 * - Live SVG-to-WebGL texture bridge (TTF fonts, OpenType-SVG 3D fonts, normal & AI images)
 * - Render-on-demand loop (0% GPU usage when idle)
 *
 * @package MrTeeEditor\Assets\Modules
 */

import {
	Renderer,
	Camera,
	Transform,
	Geometry,
	Program,
	Mesh,
	Texture,
	Vec3,
	Color,
	Orbit,
	GLTFLoader,
} from '../lib/ogl-lite.min.js?v=2.9.6';

/* ============================================================================
 * Material Finish & Shape Preset Metadata
 * ========================================================================== */

export const MATERIAL_PRESETS = {
	ceramic_gloss: {
		shininess: 88.0,
		specStrength: 0.48,
		fresnelStrength: 0.14,
		ambientBoost: 0.0,
	},
	matte_cotton: {
		shininess: 14.0,
		specStrength: 0.06,
		fresnelStrength: 0.03,
		ambientBoost: 0.05,
	},
	brushed_metal: {
		shininess: 48.0,
		specStrength: 0.58,
		fresnelStrength: 0.24,
		ambientBoost: -0.02,
	},
};

export const SHAPE_PRESETS = {
	mug_11oz: {
		id: 'mug_11oz',
		label: 'Mug 330ml (11oz)',
		defaultMesh: 'print_area',
		realWidth: 20,
		realHeight: 9.5,
		unit: 'cm',
		finish: 'ceramic_gloss',
		camera: { theta: 0.78, phi: 1.16, radius: 2.62 },
	},
	tumbler: {
		id: 'tumbler',
		label: 'Gourde / Tumbler 500ml',
		defaultMesh: 'print_area',
		realWidth: 22,
		realHeight: 13,
		unit: 'cm',
		finish: 'brushed_metal',
		camera: { theta: 0.35, phi: 1.32, radius: 2.85 },
	},
	flat_3d: {
		id: 'flat_3d',
		label: 'Objet Plat / Cadre 3D',
		defaultMesh: 'print_area',
		defaultBackMesh: 'print_area_back',
		realWidth: 15,
		realHeight: 10,
		unit: 'cm',
		finish: 'matte_cotton',
		camera: { theta: 0.26, phi: 1.42, radius: 2.45 },
	},
	custom_glb: {
		id: 'custom_glb',
		label: 'Modèle 3D personnalisé (.glb)',
		defaultMesh: 'print_area',
		realWidth: 20,
		realHeight: 9.5,
		unit: 'cm',
		finish: 'ceramic_gloss',
		camera: { theta: 0.52, phi: 1.24, radius: 2.65 },
	},
};

/* ============================================================================
 * WebGL1-Compatible Studio PBR-Inspired GLSL Shaders
 * ========================================================================== */

const STUDIO_VERTEX_SHADER = /* glsl */ `
precision highp float;

attribute vec3 position;
attribute vec3 normal;
attribute vec2 uv;

uniform mat4 modelMatrix;
uniform mat4 modelViewMatrix;
uniform mat4 projectionMatrix;
uniform mat3 normalMatrix;

varying vec3 vNormal;
varying vec3 vViewPos;
varying vec2 vUv;
varying vec3 vLocalPos;

void main() {
	vUv = uv;
	vLocalPos = position;
	vNormal = normalize(normalMatrix * normal);
	vec4 mvPos = modelViewMatrix * vec4(position, 1.0);
	vViewPos = -mvPos.xyz;
	gl_Position = projectionMatrix * mvPos;
}
`;

const STUDIO_FRAGMENT_SHADER = /* glsl */ `
#ifdef GL_FRAGMENT_PRECISION_HIGH
precision highp float;
#else
precision mediump float;
#endif

uniform vec3 uBaseColor;
uniform sampler2D uMap;
uniform float uHasMap;
uniform sampler2D uModelMap;
uniform float uHasModelMap;
uniform float uModelMapStrength;
uniform vec2 uUvOffset;
uniform vec2 uUvScale;
uniform float uUvFlipY;
uniform float uShininess;
uniform float uSpecStrength;
uniform float uFresnelStrength;
uniform float uAmbientBoost;
uniform float uHighlight;
uniform float uIsPrintSurface;
uniform float uInteriorAo;

varying vec3 vNormal;
varying vec3 vViewPos;
varying vec2 vUv;
varying vec3 vLocalPos;

void main() {
	vec3 N = normalize(vNormal);
	if (!gl_FrontFacing) {
		N = -N;
	}
	vec3 V = normalize(vViewPos);

	// Preserve original baked glTF diffuse / soft AO texture (tinted by uBaseColor when needed)
	vec3 baseAlbedo = uBaseColor;
	if (uHasModelMap > 0.5) {
		vec3 modelTex = texture2D(uModelMap, vUv).rgb;
		baseAlbedo = mix(uBaseColor, uBaseColor * modelTex, clamp(uModelMapStrength, 0.0, 1.0));
	}

	// Composite live transparent SVG design canvas (uMap) directly over baseAlbedo
	vec3 albedo = baseAlbedo;
	if (uHasMap > 0.5) {
		vec2 sampleUv = vUv;
		if (uUvFlipY > 0.5) {
			sampleUv.y = 1.0 - sampleUv.y;
		}
		sampleUv = (sampleUv - vec2(0.5)) / max(uUvScale, vec2(0.001)) + vec2(0.5) - uUvOffset;

		if (uIsPrintSurface > 0.5) {
			if (sampleUv.x >= 0.0 && sampleUv.x <= 1.0 && sampleUv.y >= 0.0 && sampleUv.y <= 1.0) {
				vec4 tex = texture2D(uMap, sampleUv);
				albedo = mix(baseAlbedo, tex.rgb, tex.a);
			}
		} else {
			vec4 tex = texture2D(uMap, sampleUv);
			albedo = baseAlbedo * tex.rgb;
		}
	}

	// Studio 3-point + hemisphere lighting calibrated so white ceramic shows realistic cylindrical curvature
	vec3 keyDir = normalize(vec3(0.68, 0.58, 0.72));
	vec3 fillDir = normalize(vec3(-0.82, 0.18, 0.48));
	vec3 rimDir = normalize(vec3(-0.35, 0.45, -0.82));

	float nDotKey = max(dot(N, keyDir), 0.0);
	float nDotFill = max(dot(N, fillDir), 0.0);
	float nDotRim = max(dot(N, rimDir), 0.0);

	float wrapKey = clamp((dot(N, keyDir) + 0.25) / 1.25, 0.0, 1.0);
	float wrapFill = clamp((dot(N, fillDir) + 0.30) / 1.30, 0.0, 1.0);

	float hemi = N.y * 0.5 + 0.5;
	vec3 ambientColor = mix(vec3(0.84, 0.86, 0.90), vec3(0.99, 0.995, 1.0), hemi);

	vec3 diffuseLight = ambientColor * (0.64 + uAmbientBoost)
		+ vec3(1.0, 0.996, 0.99) * (wrapKey * 0.36)
		+ vec3(0.93, 0.96, 1.0) * (wrapFill * 0.16)
		+ vec3(0.96, 0.98, 1.0) * (nDotRim * 0.08);

	// Realistic ceramic interior depth shadow (darkens deeper inside the mug cavity)
	if (uInteriorAo > 0.5) {
		float depthFactor = smoothstep(-0.41, 0.44, vLocalPos.y);
		float ao = mix(0.62, 0.95, depthFactor);
		diffuseLight *= ao;
	}

	// Soft vertical bottom bounce darkening near the table contact plane
	float bottomAo = mix(0.91, 1.0, smoothstep(-0.50, -0.22, vLocalPos.y));
	diffuseLight *= bottomAo;

	// Blinn-Phong studio softbox specular reflections (creates crisp vertical gloss streak on ceramic)
	vec3 HKey = normalize(keyDir + V);
	float specKey = pow(max(dot(N, HKey), 0.0), uShininess) * uSpecStrength * (0.25 + 0.75 * nDotKey);

	vec3 HFill = normalize(fillDir + V);
	float specFill = pow(max(dot(N, HFill), 0.0), max(uShininess * 0.45, 8.0)) * (uSpecStrength * 0.24) * nDotFill;

	// Subtle cool studio edge Fresnel (kept gentle so edges never blow out)
	float fresnel = pow(1.0 - max(dot(N, V), 0.0), 3.6) * uFresnelStrength * (1.0 - uInteriorAo * 0.7);

	vec3 color = albedo * diffuseLight + vec3(1.0) * (specKey + specFill) + vec3(0.90, 0.94, 1.0) * fresnel;

	// Subtle admin mesh highlight tint when inspecting printable surface
	if (uHighlight > 0.01) {
		float edge = 0.28 + 0.45 * pow(1.0 - max(dot(N, V), 0.0), 2.0);
		color = mix(color, vec3(0.16, 0.44, 0.96), clamp(edge * uHighlight, 0.0, 0.55));
	}

	gl_FragColor = vec4(clamp(color, 0.0, 1.0), 1.0);
}
`;

const SHADOW_VERTEX_SHADER = /* glsl */ `
precision highp float;
attribute vec3 position;
attribute vec2 uv;
uniform mat4 modelViewMatrix;
uniform mat4 projectionMatrix;
varying vec2 vUv;
void main() {
	vUv = uv;
	gl_Position = projectionMatrix * modelViewMatrix * vec4(position, 1.0);
}
`;

const SHADOW_FRAGMENT_SHADER = /* glsl */ `
#ifdef GL_FRAGMENT_PRECISION_HIGH
precision highp float;
#else
precision mediump float;
#endif
varying vec2 vUv;
void main() {
	float d = length((vUv - vec2(0.5)) * 2.0);
	float alpha = smoothstep(1.0, 0.05, d) * 0.22;
	// Premultiplied RGB for artifact-free compositing with premultipliedAlpha: true
	vec3 col = vec3(0.08, 0.12, 0.20) * alpha;
	gl_FragColor = vec4(col, alpha);
}
`;

/* ============================================================================
 * Geometry Builders (Verified Outward Winding & Clean 0..1 UVs)
 * ========================================================================== */

function hexToRgbArray(hex, fallback = [1, 1, 1]) {
	if (!hex || typeof hex !== 'string') return fallback;
	const clean = hex.trim();
	if (!/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(clean)) return fallback;
	const c = new Color(clean);
	return [c[0], c[1], c[2]];
}

function buildLatheGeometry(gl, profilePoints, radialSegs = 64, flipNormals = false) {
	const ringCount = profilePoints.length;
	const cols = radialSegs + 1;
	const positions = new Float32Array(ringCount * cols * 3);
	const normals = new Float32Array(ringCount * cols * 3);
	const uvs = new Float32Array(ringCount * cols * 2);

	// Precompute 2D profile tangents & outward normals (r, y)
	const profNormals = [];
	for (let i = 0; i < ringCount; i++) {
		const prev = profilePoints[Math.max(0, i - 1)];
		const next = profilePoints[Math.min(ringCount - 1, i + 1)];
		const dr = next[0] - prev[0];
		const dy = next[1] - prev[1];
		// Profile goes bottom -> top -> rim -> inside -> floor; outward normal is (dy, -dr)
		let nr = dy;
		let ny = -dr;
		const len = Math.hypot(nr, ny) || 1;
		nr /= len;
		ny /= len;
		if (flipNormals) {
			nr = -nr;
			ny = -ny;
		}
		profNormals.push([nr, ny]);
	}

	let pIdx = 0;
	let uIdx = 0;
	for (let iy = 0; iy < ringCount; iy++) {
		const [r, y] = profilePoints[iy];
		const [nr, ny] = profNormals[iy];
		const v = iy / Math.max(1, ringCount - 1);

		for (let ix = 0; ix <= radialSegs; ix++) {
			const u = ix / radialSegs;
			const theta = u * Math.PI * 2;
			const sinT = Math.sin(theta);
			const cosT = Math.cos(theta);

			positions[pIdx] = r * sinT;
			positions[pIdx + 1] = y;
			positions[pIdx + 2] = r * cosT;

			normals[pIdx] = nr * sinT;
			normals[pIdx + 1] = ny;
			normals[pIdx + 2] = nr * cosT;
			pIdx += 3;

			uvs[uIdx] = u;
			uvs[uIdx + 1] = v;
			uIdx += 2;
		}
	}

	const indices = [];
	for (let iy = 0; iy < ringCount - 1; iy++) {
		for (let ix = 0; ix < radialSegs; ix++) {
			const a = iy * cols + ix;
			const b = iy * cols + ix + 1;
			const c = (iy + 1) * cols + ix;
			const d = (iy + 1) * cols + ix + 1;
			if (!flipNormals) {
				indices.push(a, b, d, a, d, c);
			} else {
				indices.push(a, d, b, a, c, d);
			}
		}
	}

	const IndexArray = positions.length / 3 > 65535 ? Uint32Array : Uint16Array;
	return new Geometry(gl, {
		position: { size: 3, data: positions },
		normal: { size: 3, data: normals },
		uv: { size: 2, data: uvs },
		index: { data: new IndexArray(indices) },
	});
}

/**
 * Cylindrical / conical printable wrap surface with exact 0..1 UVs
 * (u = 0 left -> 1 right looking from +Z; v = 0 top -> 1 bottom matching HTML5 Canvas).
 */
function buildWrapGeometry(gl, {
	radiusTop = 0.412,
	radiusBottom = 0.412,
	yTop = 0.395,
	yBottom = -0.395,
	thetaStart = -Math.PI * 0.78,
	thetaEnd = Math.PI * 0.78,
	radialSegs = 64,
	heightSegs = 4,
} = {}) {
	const rows = heightSegs + 1;
	const cols = radialSegs + 1;
	const positions = new Float32Array(rows * cols * 3);
	const normals = new Float32Array(rows * cols * 3);
	const uvs = new Float32Array(rows * cols * 2);

	const slope = (radiusBottom - radiusTop) / Math.max(0.0001, yTop - yBottom);
	const nyBase = slope;
	const nrBase = 1.0;
	const nLen = Math.hypot(nrBase, nyBase) || 1;
	const nr = nrBase / nLen;
	const ny = nyBase / nLen;

	let pIdx = 0;
	let uIdx = 0;
	for (let iy = 0; iy <= heightSegs; iy++) {
		const v = iy / heightSegs; // 0 = top, 1 = bottom
		const y = yTop + (yBottom - yTop) * v;
		const r = radiusTop + (radiusBottom - radiusTop) * v;

		for (let ix = 0; ix <= radialSegs; ix++) {
			const u = ix / radialSegs; // 0 = left, 1 = right
			const theta = thetaStart + (thetaEnd - thetaStart) * u;
			const sinT = Math.sin(theta);
			const cosT = Math.cos(theta);

			positions[pIdx] = r * sinT;
			positions[pIdx + 1] = y;
			positions[pIdx + 2] = r * cosT;

			normals[pIdx] = nr * sinT;
			normals[pIdx + 1] = ny;
			normals[pIdx + 2] = nr * cosT;
			pIdx += 3;

			uvs[uIdx] = u;
			uvs[uIdx + 1] = v;
			uIdx += 2;
		}
	}

	const indices = [];
	for (let iy = 0; iy < heightSegs; iy++) {
		for (let ix = 0; ix < radialSegs; ix++) {
			const a = iy * cols + ix;         // top-left
			const b = iy * cols + ix + 1;     // top-right
			const c = (iy + 1) * cols + ix;   // bot-left
			const d = (iy + 1) * cols + ix + 1; // bot-right
			// Verified outward CCW: (a, c, d) and (a, d, b)
			indices.push(a, c, d, a, d, b);
		}
	}

	return new Geometry(gl, {
		position: { size: 3, data: positions },
		normal: { size: 3, data: normals },
		uv: { size: 2, data: uvs },
		index: { data: new Uint16Array(indices) },
	});
}

/**
 * Smooth ergonomic ceramic C-handle swept along a cubic Bezier curve on the -Z side of the mug.
 */
function buildMugHandleGeometry(gl, {
	attachRadius = 0.39,
	yTop = 0.28,
	yBottom = -0.26,
	outReach = 0.72,
	tubeRadiusX = 0.055,
	tubeRadiusY = 0.036,
	pathSegs = 28,
	ringSegs = 16,
} = {}) {
	// Cubic Bezier control points in YZ plane (x = 0, z <= 0)
	const p0 = [0, yTop, -attachRadius];
	const p1 = [0, yTop + 0.06, -outReach - 0.04];
	const p2 = [0, yBottom - 0.06, -outReach - 0.02];
	const p3 = [0, yBottom, -attachRadius];

	const evalPoint = (t) => {
		const mt = 1 - t;
		const mt2 = mt * mt;
		const t2 = t * t;
		return [
			0,
			mt2 * mt * p0[1] + 3 * mt2 * t * p1[1] + 3 * mt * t2 * p2[1] + t2 * t * p3[1],
			mt2 * mt * p0[2] + 3 * mt2 * t * p1[2] + 3 * mt * t2 * p2[2] + t2 * t * p3[2],
		];
	};

	const evalTangent = (t) => {
		const mt = 1 - t;
		const ty = 3 * mt * mt * (p1[1] - p0[1]) + 6 * mt * t * (p2[1] - p1[1]) + 3 * t * t * (p3[1] - p2[1]);
		const tz = 3 * mt * mt * (p1[2] - p0[2]) + 6 * mt * t * (p2[2] - p1[2]) + 3 * t * t * (p3[2] - p2[2]);
		const len = Math.hypot(ty, tz) || 1;
		return [0, ty / len, tz / len];
	};

	const rows = pathSegs + 1;
	const cols = ringSegs + 1;
	const positions = new Float32Array(rows * cols * 3);
	const normals = new Float32Array(rows * cols * 3);
	const uvs = new Float32Array(rows * cols * 2);

	let pIdx = 0;
	let uIdx = 0;
	for (let i = 0; i <= pathSegs; i++) {
		const t = i / pathSegs;
		const pt = evalPoint(t);
		const tan = evalTangent(t);
		// Planar frame: binormal B = (1, 0, 0), normal N = B × T = (0, -tan.z, tan.y)
		const nxAxis = [0, -tan[2], tan[1]];
		// Slight flare near attachment roots for ceramic realism
		const rootFlare = 1 + 0.14 * Math.pow(Math.max(0, 1 - Math.min(t, 1 - t) * 7), 2);
		const rx = tubeRadiusX * rootFlare;
		const ry = tubeRadiusY * rootFlare;

		for (let j = 0; j <= ringSegs; j++) {
			const phi = (j / ringSegs) * Math.PI * 2;
			const cosP = Math.cos(phi);
			const sinP = Math.sin(phi);

			const ox = rx * cosP;
			const oy = ry * sinP * nxAxis[1];
			const oz = ry * sinP * nxAxis[2];

			positions[pIdx] = pt[0] + ox;
			positions[pIdx + 1] = pt[1] + oy;
			positions[pIdx + 2] = pt[2] + oz;

			const nX = cosP / rx;
			const nY = (sinP / ry) * nxAxis[1];
			const nZ = (sinP / ry) * nxAxis[2];
			const nL = Math.hypot(nX, nY, nZ) || 1;
			normals[pIdx] = nX / nL;
			normals[pIdx + 1] = nY / nL;
			normals[pIdx + 2] = nZ / nL;
			pIdx += 3;

			uvs[uIdx] = j / ringSegs;
			uvs[uIdx + 1] = t;
			uIdx += 2;
		}
	}

	const indices = [];
	for (let i = 0; i < pathSegs; i++) {
		for (let j = 0; j < ringSegs; j++) {
			const a = i * cols + j;
			const b = i * cols + j + 1;
			const c = (i + 1) * cols + j;
			const d = (i + 1) * cols + j + 1;
			indices.push(a, c, d, a, d, b);
		}
	}

	return new Geometry(gl, {
		position: { size: 3, data: positions },
		normal: { size: 3, data: normals },
		uv: { size: 2, data: uvs },
		index: { data: new Uint16Array(indices) },
	});
}

function buildPlaneFaceGeometry(gl, width, height, zOffset, flipZ = false) {
	const hw = width / 2;
	const hh = height / 2;
	const nz = flipZ ? -1 : 1;

	// Viewed from front (+Z): top-left (-hw, +hh), top-right (+hw, +hh), bot-left (-hw, -hh), bot-right (+hw, -hh)
	// Viewed from back (-Z): left on screen is (+hw), right on screen is (-hw)
	const positions = flipZ
		? new Float32Array([
			hw, hh, zOffset,
			-hw, hh, zOffset,
			hw, -hh, zOffset,
			-hw, -hh, zOffset,
		])
		: new Float32Array([
			-hw, hh, zOffset,
			hw, hh, zOffset,
			-hw, -hh, zOffset,
			hw, -hh, zOffset,
		]);

	const normals = new Float32Array([
		0, 0, nz,
		0, 0, nz,
		0, 0, nz,
		0, 0, nz,
	]);

	// v = 0 at top, v = 1 at bottom (matching flipY: false canvas texture)
	const uvs = new Float32Array([
		0, 0,
		1, 0,
		0, 1,
		1, 1,
	]);

	const indices = new Uint16Array([0, 2, 3, 0, 3, 1]);

	return new Geometry(gl, {
		position: { size: 3, data: positions },
		normal: { size: 3, data: normals },
		uv: { size: 2, data: uvs },
		index: { data: indices },
	});
}

function buildSlabEdgeGeometry(gl, width, height, depth) {
	const hw = width / 2;
	const hh = height / 2;
	const hd = depth / 2;

	// 4 perimeter sides (top, bottom, right, left)
	const positions = new Float32Array([
		// Top (+Y)
		-hw, hh, -hd, hw, hh, -hd, -hw, hh, hd, hw, hh, hd,
		// Bottom (-Y)
		-hw, -hh, hd, hw, -hh, hd, -hw, -hh, -hd, hw, -hh, -hd,
		// Right (+X)
		hw, hh, hd, hw, hh, -hd, hw, -hh, hd, hw, -hh, -hd,
		// Left (-X)
		-hw, hh, -hd, -hw, hh, hd, -hw, -hh, -hd, -hw, -hh, hd,
	]);

	const normals = new Float32Array([
		0, 1, 0, 0, 1, 0, 0, 1, 0, 0, 1, 0,
		0, -1, 0, 0, -1, 0, 0, -1, 0, 0, -1, 0,
		1, 0, 0, 1, 0, 0, 1, 0, 0, 1, 0, 0,
		-1, 0, 0, -1, 0, 0, -1, 0, 0, -1, 0, 0,
	]);

	const uvs = new Float32Array([
		0, 0, 1, 0, 0, 1, 1, 1,
		0, 0, 1, 0, 0, 1, 1, 1,
		0, 0, 1, 0, 0, 1, 1, 1,
		0, 0, 1, 0, 0, 1, 1, 1,
	]);

	const indices = new Uint16Array([
		0, 2, 3, 0, 3, 1,
		4, 6, 7, 4, 7, 5,
		8, 10, 11, 8, 11, 9,
		12, 14, 15, 12, 15, 13,
	]);

	return new Geometry(gl, {
		position: { size: 3, data: positions },
		normal: { size: 3, data: normals },
		uv: { size: 2, data: uvs },
		index: { data: indices },
	});
}

function buildShadowDiscGeometry(gl, radius = 0.72) {
	const r = radius;
	return new Geometry(gl, {
		position: {
			size: 3,
			data: new Float32Array([
				-r, 0, -r,
				r, 0, -r,
				-r, 0, r,
				r, 0, r,
			]),
		},
		uv: {
			size: 2,
			data: new Float32Array([
				0, 0,
				1, 0,
				0, 1,
				1, 1,
			]),
		},
		index: { data: new Uint16Array([0, 2, 3, 0, 3, 1]) },
	});
}

/**
 * Compute smooth vertex normals when a custom .glb omits the NORMAL attribute.
 */
function ensureGeometryNormals(gl, geometry) {
	if (!geometry || !geometry.attributes || !geometry.attributes.position) return;
	if (geometry.attributes.normal) return;

	const pos = geometry.attributes.position.data;
	const idxAttr = geometry.attributes.index;
	const vCount = pos.length / 3;
	const norm = new Float32Array(pos.length);

	const addFaceNormal = (i0, i1, i2) => {
		const ax = pos[i0 * 3], ay = pos[i0 * 3 + 1], az = pos[i0 * 3 + 2];
		const bx = pos[i1 * 3], by = pos[i1 * 3 + 1], bz = pos[i1 * 3 + 2];
		const cx = pos[i2 * 3], cy = pos[i2 * 3 + 1], cz = pos[i2 * 3 + 2];
		const e1x = bx - ax, e1y = by - ay, e1z = bz - az;
		const e2x = cx - ax, e2y = cy - ay, e2z = cz - az;
		const nx = e1y * e2z - e1z * e2y;
		const ny = e1z * e2x - e1x * e2z;
		const nz = e1x * e2y - e1y * e2x;
		norm[i0 * 3] += nx; norm[i0 * 3 + 1] += ny; norm[i0 * 3 + 2] += nz;
		norm[i1 * 3] += nx; norm[i1 * 3 + 1] += ny; norm[i1 * 3 + 2] += nz;
		norm[i2 * 3] += nx; norm[i2 * 3 + 1] += ny; norm[i2 * 3 + 2] += nz;
	};

	if (idxAttr && idxAttr.data) {
		const idx = idxAttr.data;
		for (let i = 0; i + 2 < idx.length; i += 3) {
			addFaceNormal(idx[i], idx[i + 1], idx[i + 2]);
		}
	} else {
		for (let i = 0; i + 2 < vCount; i += 3) {
			addFaceNormal(i, i + 1, i + 2);
		}
	}

	for (let i = 0; i < vCount; i++) {
		const nx = norm[i * 3], ny = norm[i * 3 + 1], nz = norm[i * 3 + 2];
		const len = Math.hypot(nx, ny, nz) || 1;
		norm[i * 3] = nx / len;
		norm[i * 3 + 1] = ny / len;
		norm[i * 3 + 2] = nz / len;
	}

	geometry.addAttribute('normal', { size: 3, data: norm });
}

function ensureGeometryUv(gl, geometry) {
	if (!geometry || !geometry.attributes || !geometry.attributes.position) return;
	if (geometry.attributes.uv) return;
	const vCount = geometry.attributes.position.data.length / 3;
	geometry.addAttribute('uv', { size: 2, data: new Float32Array(vCount * 2) });
}

/* ============================================================================
 * SVG -> Canvas Texture Bridge (Fast, Cached, Downsampled & Flicker-Free)
 * ========================================================================== */

const _inlineImgCache = new Map();
const _inlineFontCache = new Map();
const _inFlightFetches = new Map();
let _cachedFontFaceCss = '';
let _cachedSheetCount = -1;

function normalizeSameHostUrl(rawUrl) {
	if (!rawUrl || typeof rawUrl !== 'string') return '';
	const trimmed = rawUrl.trim();
	if (trimmed.startsWith('data:') || trimmed.startsWith('blob:')) return trimmed;
	try {
		if (typeof window !== 'undefined' && window.location) {
			const parsed = new URL(trimmed, window.location.href);
			if (parsed.hostname === window.location.hostname) {
				parsed.protocol = window.location.protocol;
			}
			return parsed.href;
		}
	} catch (e) {}
	return trimmed;
}

function getSharedFontCache() {
	if (typeof window !== 'undefined') {
		window.mrTeeFontB64Cache = window.mrTeeFontB64Cache || {};
		return window.mrTeeFontB64Cache;
	}
	return null;
}

function getSharedThumbCache() {
	if (typeof window !== 'undefined') {
		window.mrTeeThumbB64Cache = window.mrTeeThumbB64Cache || {};
		return window.mrTeeThumbB64Cache;
	}
	return null;
}

async function fetchFontDataUrl(rawUrl, mimeOverride = '') {
	if (!rawUrl || rawUrl.startsWith('data:')) return rawUrl || '';
	const url = normalizeSameHostUrl(rawUrl);
	const shared = getSharedFontCache();
	if (shared && (shared[rawUrl] || shared[url])) {
		return shared[rawUrl] || shared[url];
	}
	if (_inlineFontCache.has(url)) return _inlineFontCache.get(url);

	const dedupKey = `font:${url}`;
	if (_inFlightFetches.has(dedupKey)) return _inFlightFetches.get(dedupKey);

	const task = (async () => {
		try {
			let resp = null;
			try {
				resp = await fetchWithTimeout(url, { cache: 'force-cache', credentials: 'same-origin' }, 5000);
			} catch (e) {
				resp = null;
			}
			if (!resp || !resp.ok) {
				try {
					resp = await fetchWithTimeout(url, { cache: 'force-cache', mode: 'cors', credentials: 'omit' }, 5000);
				} catch (e2) {
					resp = null;
				}
			}
			if (!resp || !resp.ok) return '';
			const buf = await resp.arrayBuffer();
			const mime = mimeOverride || resp.headers.get('content-type') || 'font/ttf';
			const blob = new Blob([buf], { type: mime });
			const b64 = await new Promise((res) => {
				const reader = new FileReader();
				reader.onloadend = () => res(typeof reader.result === 'string' ? reader.result : '');
				reader.onerror = () => res('');
				reader.readAsDataURL(blob);
			});
			if (b64) {
				_inlineFontCache.set(url, b64);
				if (shared) {
					shared[rawUrl] = b64;
					shared[url] = b64;
				}
			}
			return b64 || '';
		} catch (e) {
			return '';
		} finally {
			_inFlightFetches.delete(dedupKey);
		}
	})();

	_inFlightFetches.set(dedupKey, task);
	return task;
}

function makeCollisionFreeCacheKey(prefix, raw) {
	if (!raw) return prefix;
	if (raw.length <= 256) return `${prefix}|${raw}`;
	const mid = Math.floor(raw.length / 2);
	return `${prefix}|${raw.slice(0, 64)}|${raw.slice(mid - 32, mid + 32)}|${raw.slice(-64)}#${raw.length}`;
}

async function fetchWithTimeout(url, options = {}, timeoutMs = 5000) {
	if (typeof AbortController === 'function') {
		const ctrl = new AbortController();
		const timer = setTimeout(() => ctrl.abort(), timeoutMs);
		try {
			return await fetch(url, { ...options, signal: ctrl.signal });
		} finally {
			clearTimeout(timer);
		}
	}
	return fetch(url, options);
}

/**
 * Fetch and optionally downsample raster images to maxDim (default 768px) before inlining
 * into 3D preview SVGs so huge phone photos never stall main-thread SVG rasterization.
 */
async function fetchImageThumbDataUrl(rawUrl, maxDim = 768) {
	if (!rawUrl) return '';
	const isOversizedData = rawUrl.startsWith('data:image/') && !rawUrl.startsWith('data:image/svg+xml') && rawUrl.length > 90 * 1024;
	if (rawUrl.startsWith('data:') && !isOversizedData) return rawUrl;

	const url = rawUrl.startsWith('data:') ? rawUrl : normalizeSameHostUrl(rawUrl);
	const cacheKey = makeCollisionFreeCacheKey(String(maxDim), url);
	const shared = getSharedThumbCache();
	if (shared && shared[cacheKey]) return shared[cacheKey];
	if (_inlineImgCache.has(cacheKey)) return _inlineImgCache.get(cacheKey);

	const dedupKey = `img:${cacheKey}`;
	if (_inFlightFetches.has(dedupKey)) return _inFlightFetches.get(dedupKey);

	const task = (async () => {
		try {
			let sourceUrl = url;
			let objectUrlToRevoke = '';

			if (!url.startsWith('data:') && !url.startsWith('blob:')) {
				let resp = null;
				try {
					resp = await fetchWithTimeout(url, { cache: 'force-cache', credentials: 'same-origin' }, 5000);
				} catch (e) {
					resp = null;
				}
				if (!resp || !resp.ok) {
					try {
						resp = await fetchWithTimeout(url, { cache: 'force-cache', mode: 'cors', credentials: 'omit' }, 5000);
					} catch (e2) {
						resp = null;
					}
				}
				if (!resp || !resp.ok) return '';
				const blob = await resp.blob();
				const isDirectSmall = blob.type === 'image/svg+xml'
					|| (blob.type === 'image/webp' && blob.size <= 160 * 1024)
					|| blob.size <= 64 * 1024;
				if (isDirectSmall) {
					const direct = await new Promise((res) => {
						const r = new FileReader();
						r.onloadend = () => res(typeof r.result === 'string' ? r.result : '');
						r.onerror = () => res('');
						r.readAsDataURL(blob);
					});
					if (direct) {
						_inlineImgCache.set(cacheKey, direct);
						if (shared) shared[cacheKey] = direct;
					}
					return direct;
				}
				objectUrlToRevoke = URL.createObjectURL(blob);
				sourceUrl = objectUrlToRevoke;
			}

			try {
				const img = await new Promise((res, rej) => {
					const el = new Image();
					let settled = false;
					const timer = setTimeout(() => {
						if (!settled) {
							settled = true;
							rej(new Error('Image decode timeout'));
						}
					}, 4500);
					el.decoding = 'async';
					el.onload = () => {
						if (settled) return;
						settled = true;
						clearTimeout(timer);
						res(el);
					};
					el.onerror = (err) => {
						if (settled) return;
						settled = true;
						clearTimeout(timer);
						rej(err);
					};
					el.src = sourceUrl;
				});

				const natW = img.naturalWidth || img.width || 0;
				const natH = img.naturalHeight || img.height || 0;
				if (natW <= 0 || natH <= 0) return '';

				const scale = Math.min(1, maxDim / Math.max(natW, natH));
				const w = Math.max(1, Math.round(natW * scale));
				const h = Math.max(1, Math.round(natH * scale));
				const c = document.createElement('canvas');
				c.width = w;
				c.height = h;
				const ctx = c.getContext('2d');
				ctx.imageSmoothingEnabled = true;
				ctx.imageSmoothingQuality = 'high';
				ctx.drawImage(img, 0, 0, w, h);

				// Preserve alpha for PNG/WebP/transparent artwork; compact JPEG for opaque photos
				const isLikelyOpaque = /\.(jpe?g)(\?|$)/i.test(rawUrl) || rawUrl.startsWith('data:image/jpeg');
				const out = isLikelyOpaque ? c.toDataURL('image/jpeg', 0.86) : c.toDataURL('image/png');
				if (out) {
					_inlineImgCache.set(cacheKey, out);
					if (shared) shared[cacheKey] = out;
				}
				return out || '';
			} finally {
				if (objectUrlToRevoke) URL.revokeObjectURL(objectUrlToRevoke);
			}
		} catch (e) {
			return '';
		} finally {
			_inFlightFetches.delete(dedupKey);
		}
	})();

	_inFlightFetches.set(dedupKey, task);
	return task;
}

function decodeXmlEntities(val) {
	return String(val || '')
		.replace(/&apos;|&#0*39;/gi, "'")
		.replace(/&quot;/gi, '"')
		.replace(/&amp;/gi, '&');
}

export function extractDocumentFontFaceCss(forceRefresh = false) {
	if (typeof document === 'undefined') return '';
	const inlineEl = document.getElementById('mr-tee-frontend-style-inline-css');
	const inlineCss = (inlineEl && inlineEl.textContent) ? inlineEl.textContent : '';
	const fontMap = (typeof window !== 'undefined' && (
		(window.mrTeeProductData && window.mrTeeProductData.fonts)
		|| (window.mrTeeAdminData && window.mrTeeAdminData.fonts)
	)) || null;
	const fontCount = fontMap ? Object.keys(fontMap).length : 0;
	const sheetCount = (document.styleSheets ? document.styleSheets.length : 0) + (inlineCss.length * 1000) + (fontCount * 17);
	if (!forceRefresh && _cachedSheetCount === sheetCount && _cachedFontFaceCss) {
		return _cachedFontFaceCss;
	}

	const chunks = [];
	if (inlineCss && inlineCss.includes('@font-face')) {
		const inlineRules = inlineCss.match(/@font-face\s*\{[^}]*\}/gi);
		if (inlineRules && inlineRules.length > 0) {
			chunks.push(inlineRules.join('\n'));
		}
	}

	if (typeof window !== 'undefined') {
		const preCss = (window.mrTeeProductData && window.mrTeeProductData.fontFaceCss)
			|| (window.mrTeeOrderExportData && window.mrTeeOrderExportData.fontFaceCss)
			|| '';
		if (preCss && preCss.includes('@font-face') && (!preCss.includes('data:font') || preCss.length < 50000)) {
			chunks.push(preCss);
		}
	}

	if (document.styleSheets) {
		for (const sheet of Array.from(document.styleSheets)) {
			let rules;
			try {
				rules = sheet.cssRules || sheet.rules;
			} catch (e) {
				continue;
			}
			if (!rules) continue;
			for (const rule of Array.from(rules)) {
				if (rule && rule.type === CSSRule.FONT_FACE_RULE && rule.cssText) {
					if (!rule.cssText.includes('data:font') || rule.cssText.length < 5000) {
						chunks.push(rule.cssText);
					}
				}
			}
		}
	}

	// Synthesize @font-face rules directly from localized font registry so newly chosen fancy TTF/WOFF2 fonts
	// render immediately on the 3D texture even before their pill stylesheet rule is hydrated
	if (fontMap) {
		for (const def of Object.values(fontMap)) {
			if (!def || typeof def !== 'object') continue;
			if (def.font_type === 'opentype_svg' || def.color_svg) continue;
			const url = def.url ? String(def.url).trim() : '';
			const fam = def.family ? String(def.family).split(',')[0].trim().replace(/^['"]+|['"]+$/g, '').trim() : '';
			if (!url || !fam) continue;
			const clean = url.split('?')[0].split('#')[0].toLowerCase();
			const fmt = clean.endsWith('.woff2') ? 'woff2'
				: clean.endsWith('.woff') ? 'woff'
				: clean.endsWith('.otf') ? 'opentype'
				: 'truetype';
			chunks.push(`@font-face { font-family: '${fam.replace(/'/g, "\\'")}'; src: url('${url}') format('${fmt}'); font-display: swap; }`);
		}
	}

	const css = chunks.join('\n');
	_cachedSheetCount = sheetCount;
	_cachedFontFaceCss = css;
	return css;
}

const FONT_KIND_RANK = { woff2: 0, woff: 1, ttf: 2, otf: 3, other: 4 };

function pickSingleBestFontEntry(ruleBody) {
	const entries = [];
	const urlRe = /url\(\s*(?:['"]([^'"]+)['"]|([^)\s'"]+))\s*\)(?:\s*format\(\s*['"]?([^)'"]+)['"]?\s*\))?/gi;
	for (const m of ruleBody.matchAll(urlRe)) {
		const rawUrl = (m[1] || m[2] || '').trim();
		if (!rawUrl) continue;
		const clean = decodeXmlEntities(rawUrl).split('?')[0].split('#')[0].toLowerCase();
		const fmt = String(m[3] || '').toLowerCase();
		let kind = 'other';
		let cssFormat = 'truetype';
		let mime = 'font/ttf';
		if (clean.endsWith('.woff2') || fmt === 'woff2' || rawUrl.startsWith('data:font/woff2')) {
			kind = 'woff2'; cssFormat = 'woff2'; mime = 'font/woff2';
		} else if (clean.endsWith('.woff') || fmt === 'woff' || rawUrl.startsWith('data:font/woff')) {
			kind = 'woff'; cssFormat = 'woff'; mime = 'font/woff';
		} else if (clean.endsWith('.ttf') || fmt === 'truetype' || rawUrl.startsWith('data:font/ttf')) {
			kind = 'ttf'; cssFormat = 'truetype'; mime = 'font/ttf';
		} else if (clean.endsWith('.otf') || fmt === 'opentype' || rawUrl.startsWith('data:font/otf')) {
			kind = 'otf'; cssFormat = 'opentype'; mime = 'font/otf';
		}
		entries.push({ rawUrl, kind, cssFormat, mime });
	}
	if (entries.length <= 1) return entries[0] || null;
	entries.sort((a, b) => (FONT_KIND_RANK[a.kind] ?? 4) - (FONT_KIND_RANK[b.kind] ?? 4));
	return entries[0];
}

async function inlineSvgAssetsFast(svgMarkup, maxThumbDim = 768) {
	if (!svgMarkup) return '';
	let out = svgMarkup;

	// 1. Inline external or oversized raster <image href="..."> (both double and single quotes)
	const hrefRe = /(xlink:href|href)=(["'])([^"']+)\2/g;
	const imgUrls = [];
	for (const m of out.matchAll(hrefRe)) {
		const u = m[3];
		if (!u || u.startsWith('#')) continue;
		const isExternal = u.startsWith('http://') || u.startsWith('https://') || u.startsWith('/') || u.startsWith('blob:');
		const isHugeData = u.startsWith('data:image/') && !u.startsWith('data:image/svg+xml') && u.length > 90 * 1024;
		if ((isExternal || isHugeData) && !imgUrls.includes(u)) {
			imgUrls.push(u);
		}
	}
	if (imgUrls.length > 0) {
		const map = Object.create(null);
		await Promise.all(imgUrls.map(async (u) => {
			const clean = decodeXmlEntities(u);
			const b64 = await fetchImageThumbDataUrl(clean, maxThumbDim);
			if (b64) map[u] = b64;
		}));
		out = out.replace(hrefRe, (full, attr, quote, raw) => {
			return Object.prototype.hasOwnProperty.call(map, raw) ? `${attr}=${quote}${map[raw]}${quote}` : full;
		});
	}

	// 2. Collect strictly the font families used by SVG elements (handling &apos;, nested quotes, and style="")
	const usedFamilies = new Set();
	const bodyNoStyle = out.replace(/<style\b[^>]*>[\s\S]*?<\/style>/gi, '');
	const addFamilies = (rawList) => {
		if (!rawList) return;
		const decoded = decodeXmlEntities(rawList);
		for (const part of decoded.split(',')) {
			const clean = part.trim().replace(/^['"]+|['"]+$/g, '').trim().toLowerCase();
			if (clean) usedFamilies.add(clean);
		}
	};
	for (const m of bodyNoStyle.matchAll(/\bfont-family\s*=\s*(?:"([^"]*)"|'([^']*)')/gi)) {
		addFamilies(m[1] !== undefined ? m[1] : m[2]);
	}
	for (const m of bodyNoStyle.matchAll(/\bstyle\s*=\s*(?:"([^"]*)"|'([^']*)')/gi)) {
		const styleStr = decodeXmlEntities(m[1] !== undefined ? m[1] : m[2]);
		for (const fm of styleStr.matchAll(/\bfont-family\s*:\s*([^;]+)/gi)) {
			addFamilies(fm[1]);
		}
	}

	if (usedFamilies.size > 0 && !out.includes('@font-face')) {
		const docFontsCss = extractDocumentFontFaceCss();
		if (docFontsCss) {
			out = out.replace(/(<svg\b[^>]*>)/i, `$1<style>${docFontsCss}</style>`);
		}
	}

	if (usedFamilies.size > 0 && out.includes('@font-face')) {
		// Pick strictly ONE highest-priority format (woff2 > woff > ttf > otf) per active family BEFORE fetching
		const bestByFamily = new Map();
		for (const sm of out.matchAll(/<style\b[^>]*>([\s\S]*?)<\/style>/gi)) {
			for (const rm of sm[1].matchAll(/@font-face\s*\{([^}]*)\}/gi)) {
				const famM = rm[1].match(/font-family\s*:\s*(?:'([^']*)'|"([^"]*)"|([^;]+))/i);
				const fam = famM ? decodeXmlEntities(famM[1] || famM[2] || famM[3] || '').trim().replace(/^['"]+|['"]+$/g, '').trim().toLowerCase() : '';
				if (!fam || !usedFamilies.has(fam)) continue;
				const best = pickSingleBestFontEntry(rm[1]);
				if (!best) continue;
				const prev = bestByFamily.get(fam);
				if (!prev || (FONT_KIND_RANK[best.kind] ?? 4) < (FONT_KIND_RANK[prev.kind] ?? 4)) {
					bestByFamily.set(fam, best);
				}
			}
		}

		const fMap = Object.create(null);
		const toFetch = [];
		const seenUrls = new Set();
		for (const entry of bestByFamily.values()) {
			if (!entry.rawUrl.startsWith('data:') && !seenUrls.has(entry.rawUrl)) {
				seenUrls.add(entry.rawUrl);
				toFetch.push(entry);
			}
		}
		if (toFetch.length > 0) {
			await Promise.all(toFetch.map(async (entry) => {
				const clean = decodeXmlEntities(entry.rawUrl);
				const b64 = await fetchFontDataUrl(clean, entry.mime);
				if (b64) fMap[entry.rawUrl] = b64;
			}));
		}

		const srcDeclRe = /\bsrc\s*:\s*(?:[^;'"()]|'[^']*'|"[^"]*"|\([^)]*\))+\s*;?/gi;
		const seenFamilies = new Set();
		out = out.replace(/<style\b([^>]*)>([\s\S]*?)<\/style>/gi, (full, attrs, cssBody) => {
			const nextCss = cssBody.replace(/@font-face\s*\{([^}]*)\}/gi, (ruleFull, ruleBody) => {
				const famM = ruleBody.match(/font-family\s*:\s*(?:'([^']*)'|"([^"]*)"|([^;]+))/i);
				const fam = famM ? decodeXmlEntities(famM[1] || famM[2] || famM[3] || '').trim().replace(/^['"]+|['"]+$/g, '').trim().toLowerCase() : '';
				if (!fam || !usedFamilies.has(fam) || seenFamilies.has(fam)) return '';
				const chosen = bestByFamily.get(fam);
				if (!chosen) return '';
				const inlined = chosen.rawUrl.startsWith('data:') ? chosen.rawUrl : fMap[chosen.rawUrl];
				if (!inlined) return '';
				seenFamilies.add(fam);
				let done = false;
				const rewritten = ruleBody.replace(srcDeclRe, () => {
					if (done) return '';
					done = true;
					return `src: url('${inlined}') format('${chosen.cssFormat}');`;
				});
				return `@font-face {${rewritten}}`;
			});
			return nextCss.trim() ? `<style${attrs}>${nextCss}</style>` : '';
		});
	}

	return out;
}

/**
 * Rasterize an SVG markup string onto an HTML5 Canvas with base background color.
 * Paints atomically inside img.onload so live 3D textures never flash blank during async decode.
 *
 * @param {string} svgMarkup SVG XML string (may contain external images/fonts).
 * @param {Object} opts Options: { canvas, width, height, baseColor }
 * @return {Promise<HTMLCanvasElement>}
 */
export async function rasterizeSvgToCanvas(svgMarkup, opts = {}) {
	const width = Math.max(64, Math.min(2048, Math.round(opts.width || 1024)));
	const height = Math.max(64, Math.min(2048, Math.round(opts.height || 512)));
	const baseColor = opts.baseColor || '#ffffff';
	const canvas = opts.canvas || document.createElement('canvas');

	if (!svgMarkup || typeof svgMarkup !== 'string' || !svgMarkup.includes('<svg')) {
		if (canvas.width !== width) canvas.width = width;
		if (canvas.height !== height) canvas.height = height;
		const ctx = canvas.getContext('2d');
		if (baseColor && baseColor !== 'transparent') {
			ctx.fillStyle = baseColor;
			ctx.fillRect(0, 0, width, height);
		} else {
			ctx.clearRect(0, 0, width, height);
		}
		return canvas;
	}

	const maxThumbDim = Math.min(768, Math.max(width, height));
	let finalSvg = svgMarkup;
	if (!opts.alreadyInlined) {
		finalSvg = await inlineSvgAssetsFast(finalSvg, maxThumbDim);
	}

	// Parse SVG viewBox aspect ratio so mismatched 2D mockups never stretch on wide UV wraps
	let svgAspect = 0;
	const vbMatch = finalSvg.match(/\bviewBox\s*=\s*["']\s*([-\d.]+)[,\s]+([-\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)\s*["']/i);
	if (vbMatch) {
		const vbW = parseFloat(vbMatch[3]);
		const vbH = parseFloat(vbMatch[4]);
		if (vbW > 0 && vbH > 0) svgAspect = vbW / vbH;
	}
	const targetAspect = width / height;
	const useExactStretch = !svgAspect || (Math.abs(svgAspect - targetAspect) / Math.max(targetAspect, 0.01) <= 0.08);
	let drawX = 0;
	let drawY = 0;
	let drawW = width;
	let drawH = height;
	if (!useExactStretch) {
		if (svgAspect < targetAspect) {
			drawH = height;
			drawW = Math.round(height * svgAspect);
			drawX = Math.round((width - drawW) / 2);
		} else {
			drawW = width;
			drawH = Math.round(width / svgAspect);
			drawY = Math.round((height - drawH) / 2);
		}
	}

	// Ensure explicit width/height attributes on root <svg> matching drawW x drawH so Safari & Firefox rasterize crisply
	finalSvg = finalSvg.replace(/<svg\b([^>]*)>/i, (m, attrs) => {
		let next = attrs.replace(/\s(width|height)\s*=\s*["'][^"']*["']/gi, '');
		if (!/\bxmlns\s*=/.test(next)) {
			next += ' xmlns="http://www.w3.org/2000/svg"';
		}
		return `<svg${next} width="${drawW}" height="${drawH}">`;
	});

	const blob = new Blob([finalSvg], { type: 'image/svg+xml;charset=utf-8' });
	const blobUrl = URL.createObjectURL(blob);
	try {
		await new Promise((resolve, reject) => {
			const img = new Image();
			let settled = false;
			const timer = setTimeout(() => {
				if (!settled) {
					settled = true;
					reject(new Error('SVG rasterize timeout'));
				}
			}, 4500);
			img.decoding = 'async';
			img.onload = () => {
				if (settled) return;
				settled = true;
				clearTimeout(timer);
				if (canvas.width !== width) canvas.width = width;
				if (canvas.height !== height) canvas.height = height;
				const ctx = canvas.getContext('2d');
				ctx.save();
				ctx.clearRect(0, 0, width, height);
				if (baseColor && baseColor !== 'transparent') {
					ctx.fillStyle = baseColor;
					ctx.fillRect(0, 0, width, height);
				}
				ctx.imageSmoothingEnabled = true;
				ctx.imageSmoothingQuality = 'high';
				ctx.drawImage(img, drawX, drawY, drawW, drawH);
				ctx.restore();
				resolve();
			};
			img.onerror = (err) => {
				if (settled) return;
				settled = true;
				clearTimeout(timer);
				reject(err);
			};
			img.src = blobUrl;
		});
	} finally {
		URL.revokeObjectURL(blobUrl);
	}

	return canvas;
}

/* ============================================================================
 * Main 3D Viewer Class (Shared by Storefront & WP Admin)
 * ========================================================================== */

export class MrTee3DViewer {
	/**
	 * @param {HTMLElement} container DOM element that hosts the WebGL canvas.
	 * @param {Object} options Initial 3D configuration.
	 */
	constructor(container, options = {}) {
		this.container = container;
		this.options = {
			shapePreset: 'mug_11oz',
			modelUrl: '',
			targetMesh: 'print_area',
			sideMeshMap: {},
			baseColor: '#ffffff',
			accentColor: '#ffffff',
			materialFinish: 'ceramic_gloss',
			uvFlipY: false,
			uvOffsetX: 0,
			uvOffsetY: 0,
			uvScaleX: 1,
			uvScaleY: 1,
			autoRotate: true,
			autoRotateSpeed: 1.4,
			wheelRequiresModifier: false,
			aspectRatio: 20 / 9.5,
			backgroundColor: null, // transparent canvas blends cleanly over CSS studio backdrop
			onLoad: null,
			onError: null,
			...options,
		};

		this.renderer = null;
		this.gl = null;
		this.scene = null;
		this.modelRoot = null;
		this.camera = null;
		this.controls = null;
		this.shadowMesh = null;

		this.allMeshes = [];
		this.meshEntries = []; // [{ mesh, id, name, nodeName, meshName, materialName, hasUv, uvAspectRatio, gltfMaterial }]
		this.printTextures = new Map(); // meshKey -> { texture, canvas }
		this.dummyTexture = null;

		this._rafId = null;
		this._dirty = true;
		this._destroyed = false;
		this._isVisible = true;
		this._contextLost = false;
		this._resizeObserver = null;
		this._intersectionObserver = null;
		this._onVisibilityChange = null;
		this._onContextLost = null;
		this._onContextRestored = null;
		this._textureTokenByMesh = new Map();
		this._highlightMesh = '';
		this._initialCamera = { theta: 0.78, phi: 1.16, radius: 2.62 };

		this.initWebGL();
	}

	initWebGL() {
		if (!this.container) {
			throw new Error('MrTee3DViewer requires a valid container element.');
		}

		const rect = this.container.getBoundingClientRect();
		const width = Math.max(120, Math.round(rect.width || this.container.clientWidth || 360));
		const height = Math.max(120, Math.round(rect.height || this.container.clientHeight || 360));
		const isMobile = typeof window !== 'undefined' && window.innerWidth < 768;
		const dpr = Math.min(window.devicePixelRatio || 1, isMobile ? 1.5 : 2);
		const wantPreserve = Boolean(this.options.preserveDrawingBuffer);

		// Progressive WebGL fallback chain for constrained mobile GPUs & Android/iOS WebViews
		const attempts = [
			{ dpr, alpha: true, antialias: true, premultipliedAlpha: true, preserveDrawingBuffer: wantPreserve, powerPreference: 'default' },
			{ dpr: Math.min(dpr, 1.25), alpha: true, antialias: false, premultipliedAlpha: true, preserveDrawingBuffer: wantPreserve, powerPreference: 'default' },
			{ dpr: 1, alpha: true, antialias: false, premultipliedAlpha: true, preserveDrawingBuffer: false, webgl: 1 },
		];
		let lastErr = null;
		for (const cfg of attempts) {
			try {
				const r = new Renderer(cfg);
				if (r && r.gl) {
					this.renderer = r;
					break;
				}
			} catch (err) {
				lastErr = err;
			}
		}
		this.gl = this.renderer && this.renderer.gl;
		if (!this.gl) {
			throw new Error((lastErr && lastErr.message) || 'WebGL context could not be created.');
		}
		// Enable 32-bit indices on WebGL1 mobile devices whenever supported
		if (this.renderer && !this.renderer.isWebgl2 && typeof this.gl.getExtension === 'function') {
			try { this.gl.getExtension('OES_element_index_uint'); } catch (e) {}
		}
		this.gl.clearColor(0, 0, 0, 0);

		const canvas = this.gl.canvas;
		canvas.className = 'mr-tee-3d-canvas';
		canvas.style.display = 'block';
		canvas.style.touchAction = 'none';
		this.container.appendChild(canvas);

		this.renderer.setSize(width, height);
		// Keep responsive 100% CSS fill AFTER OGL setSize() (which writes pixel width/height)
		canvas.style.width = '100%';
		canvas.style.height = '100%';

		this.scene = new Transform();
		this.modelRoot = new Transform();
		this.modelRoot.setParent(this.scene);

		this.camera = new Camera(this.gl, {
			fov: 34,
			aspect: width / height,
			near: 0.1,
			far: 100,
		});
		this.camera.position.set(1.4, 0.48, 2.1);

		this.controls = new Orbit(this.camera, {
			element: canvas,
			target: new Vec3(0, 0, 0),
			ease: 0.16,
			inertia: 0.86,
			enablePan: false,
			enableZoom: true,
			enableRotate: true,
			rotateSpeed: 0.22,
			zoomSpeed: 0.85,
			minPolarAngle: 0.28,
			maxPolarAngle: Math.PI - 0.25,
			minDistance: 1.45,
			maxDistance: 5.2,
			autoRotate: Boolean(this.options.autoRotate),
			autoRotateSpeed: this.options.autoRotateSpeed || 1.4,
			wheelRequiresModifier: Boolean(this.options.wheelRequiresModifier),
		});
		this.controls.wheelRequiresModifier = Boolean(this.options.wheelRequiresModifier);

		// Wake render loop immediately on pointer/touch/wheel interaction
		this._onWake = () => {
			this._isVisible = true;
			this.requestRender();
		};
		['mousedown', 'mousemove', 'wheel', 'touchstart', 'touchmove'].forEach((evt) => {
			canvas.addEventListener(evt, this._onWake, { passive: true });
		});

		// Handle GPU context loss/restoration gracefully on mobile/low-VRAM devices
		this._onContextLost = (e) => {
			if (e && typeof e.preventDefault === 'function') e.preventDefault();
			this._contextLost = true;
			if (this._rafId) {
				cancelAnimationFrame(this._rafId);
				this._rafId = null;
			}
		};
		this._onContextRestored = () => {
			if (this._destroyed) return;
			this._contextLost = false;
			this.loadModel()
				.then(() => {
					for (const slot of this.printTextures.values()) {
						if (slot && slot.texture) slot.texture.needsUpdate = true;
					}
					this.applyMaterialSettings();
					this.requestRender();
				})
				.catch(() => {});
		};
		canvas.addEventListener('webglcontextlost', this._onContextLost, false);
		canvas.addEventListener('webglcontextrestored', this._onContextRestored, false);

		// 1x1 white placeholder texture so samplers are always bound validly
		this.dummyTexture = new Texture(this.gl, {
			image: new Uint8Array([255, 255, 255, 255]),
			width: 1,
			height: 1,
			generateMipmaps: false,
		});

		// Soft studio floor contact shadow
		const shadowGeo = buildShadowDiscGeometry(this.gl, 0.84);
		const shadowProg = new Program(this.gl, {
			vertex: SHADOW_VERTEX_SHADER,
			fragment: SHADOW_FRAGMENT_SHADER,
			transparent: true,
			depthWrite: false,
			cullFace: false,
		});
		this.shadowMesh = new Mesh(this.gl, { geometry: shadowGeo, program: shadowProg });
		this.shadowMesh.position.set(0, -0.52, 0);
		this.shadowMesh.setParent(this.scene);

		if (typeof window !== 'undefined' && typeof window.ResizeObserver === 'function') {
			this._resizeObserver = new window.ResizeObserver(() => this.resize());
			this._resizeObserver.observe(this.container);
		}

		// Pause GPU rendering ONLY when truly scrolled outside the viewport (guard against mobile
		// IntersectionObserver false-negatives on freshly unhidden position:absolute stages)
		if (typeof window !== 'undefined' && typeof window.IntersectionObserver === 'function') {
			this._intersectionObserver = new window.IntersectionObserver((entries) => {
				if (this._destroyed || !entries || !entries.length) return;
				const intersecting = entries.some((entry) => entry.isIntersecting);
				if (!intersecting && this.container) {
					const r = this.container.getBoundingClientRect();
					const vh = window.innerHeight || 1000;
					if (r.width > 0 && r.height > 0 && r.bottom > 0 && r.top < vh) {
						this.setVisible(true);
						return;
					}
				}
				this.setVisible(intersecting);
			}, { threshold: 0 });
			this._intersectionObserver.observe(this.container);
		}

		if (typeof window !== 'undefined' && window.visualViewport && typeof window.visualViewport.addEventListener === 'function') {
			this._onViewportResize = () => {
				if (this._destroyed || !this.container) return;
				const r = this.container.getBoundingClientRect();
				if (r.width > 0 && r.height > 0 && r.bottom > 0 && r.top < (window.innerHeight || 1000)) {
					this.setVisible(true);
				}
			};
			window.visualViewport.addEventListener('resize', this._onViewportResize, { passive: true });
			window.visualViewport.addEventListener('scroll', this._onViewportResize, { passive: true });
		}

		// Pause GPU rendering automatically when the browser tab is hidden
		if (typeof document !== 'undefined') {
			this._onVisibilityChange = () => {
				if (this._destroyed) return;
				if (document.hidden) {
					if (this._rafId) {
						cancelAnimationFrame(this._rafId);
						this._rafId = null;
					}
				} else {
					this.setVisible(true);
				}
			};
			document.addEventListener('visibilitychange', this._onVisibilityChange);
		}
	}

	resize() {
		if (this._destroyed || !this.renderer || !this.container) return;
		const rect = this.container.getBoundingClientRect();
		const width = Math.max(100, Math.round(rect.width || this.container.clientWidth || 320));
		const height = Math.max(100, Math.round(rect.height || this.container.clientHeight || 320));
		this.renderer.setSize(width, height);
		if (this.gl && this.gl.canvas) {
			this.gl.canvas.style.width = '100%';
			this.gl.canvas.style.height = '100%';
		}
		if (this.camera) {
			this.camera.perspective({ aspect: width / height });
		}
		this.requestRender();
	}

	createStudioProgram({
		baseColor = [1, 1, 1],
		texture = null,
		modelMap = null,
		modelMapStrength = 0.0,
		isPrintSurface = false,
		doubleSided = false,
		finish = null,
		interiorAo = false,
	} = {}) {
		const preset = MATERIAL_PRESETS[finish || this.options.materialFinish] || MATERIAL_PRESETS.ceramic_gloss;
		return new Program(this.gl, {
			vertex: STUDIO_VERTEX_SHADER,
			fragment: STUDIO_FRAGMENT_SHADER,
			cullFace: doubleSided ? false : this.gl.BACK,
			uniforms: {
				uBaseColor: { value: new Color(baseColor[0], baseColor[1], baseColor[2]) },
				uMap: { value: texture || this.dummyTexture },
				uHasMap: { value: texture ? 1.0 : 0.0 },
				uModelMap: { value: modelMap || this.dummyTexture },
				uHasModelMap: { value: modelMap ? 1.0 : 0.0 },
				uModelMapStrength: { value: modelMapStrength || 0.0 },
				uUvOffset: { value: [this.options.uvOffsetX || 0, this.options.uvOffsetY || 0] },
				uUvScale: { value: [this.options.uvScaleX || 1, this.options.uvScaleY || 1] },
				uUvFlipY: { value: this.options.uvFlipY ? 1.0 : 0.0 },
				uShininess: { value: preset.shininess },
				uSpecStrength: { value: preset.specStrength },
				uFresnelStrength: { value: preset.fresnelStrength },
				uAmbientBoost: { value: preset.ambientBoost },
				uHighlight: { value: 0.0 },
				uIsPrintSurface: { value: isPrintSurface ? 1.0 : 0.0 },
				uInteriorAo: { value: interiorAo ? 1.0 : 0.0 },
			},
		});
	}

	_disposeMeshGpuResources(meshes) {
		const gl = this.gl;
		if (!gl || !Array.isArray(meshes) || meshes.length === 0) return;
		const seenBuffers = new Set();
		const seenPrograms = new Set();
		const seenGeos = new Set();
		for (const mesh of meshes) {
			if (!mesh) continue;
			const geo = mesh.geometry;
			if (geo && !seenGeos.has(geo)) {
				seenGeos.add(geo);
				if (geo.attributes) {
					for (const key in geo.attributes) {
						const attr = geo.attributes[key];
						if (attr && attr.buffer && !seenBuffers.has(attr.buffer)) {
							seenBuffers.add(attr.buffer);
							try { gl.deleteBuffer(attr.buffer); } catch (e) {}
						}
					}
				}
				if (geo.VAOs) {
					for (const k in geo.VAOs) {
						const vao = geo.VAOs[k];
						if (vao && gl.renderer && typeof gl.renderer.deleteVertexArray === 'function') {
							try { gl.renderer.deleteVertexArray(vao); } catch (e) {}
						}
					}
				}
			}
			const prog = mesh.program;
			if (prog && prog.program && !seenPrograms.has(prog.program)) {
				seenPrograms.add(prog.program);
				try { gl.deleteProgram(prog.program); } catch (e) {}
			}
		}
	}

	clearCurrentModel() {
		this._disposeMeshGpuResources(this.allMeshes);
		if (this.modelRoot) {
			while (this.modelRoot.children.length > 0) {
				const child = this.modelRoot.children[0];
				child.setParent(null);
			}
			this.modelRoot.position.set(0, 0, 0);
			this.modelRoot.scale.set(1, 1, 1);
			this.modelRoot.rotation.set(0, 0, 0);
		}
		this.allMeshes = [];
		this.meshEntries = [];
	}

	/**
	 * Load a built-in shape preset or custom `.glb`/`.gltf` model URL.
	 *
	 * @param {Object} modelConfig Partial overrides merged into options.
	 * @return {Promise<Array>} Inspected mesh metadata entries.
	 */
	async loadModel(modelConfig = {}) {
		Object.assign(this.options, modelConfig);
		this.clearCurrentModel();

		const shape = this.options.shapePreset || 'mug_11oz';
		const modelUrl = (this.options.modelUrl || '').trim();

		try {
			if (shape === 'custom_glb' && modelUrl) {
				await this._loadCustomGlb(modelUrl);
			} else if (shape === 'tumbler') {
				this._buildTumblerPreset();
			} else if (shape === 'flat_3d') {
				this._buildFlat3DPreset();
			} else {
				this._buildMugPreset();
			}

			this.applyMaterialSettings();
			this.resetCamera(true);
			this.requestRender();

			if (typeof this.options.onLoad === 'function') {
				this.options.onLoad(this.getMeshList());
			}
			return this.getMeshList();
		} catch (err) {
			console.error('[MrTee 3D] Model load failed:', err);
			if (typeof this.options.onError === 'function') {
				this.options.onError(err);
			}
			throw err;
		}
	}

	_registerMesh(mesh, meta = {}) {
		const id = meta.name || mesh.name || `mesh_${this.meshEntries.length + 1}`;
		const geo = mesh.geometry;
		const hasUv = Boolean(geo && geo.attributes && geo.attributes.uv && geo.attributes.uv.data && geo.attributes.uv.data.length >= 6);
		const uvStats = hasUv ? this._analyzeMeshUv(geo) : { aspectRatio: 1, minU: 0, maxU: 1, minV: 0, maxV: 1 };

		const entry = {
			mesh,
			id,
			name: id,
			nodeName: meta.nodeName || '',
			meshName: meta.meshName || mesh.name || id,
			materialName: meta.materialName || '',
			role: meta.role || 'body', // 'print' | 'body' | 'accent'
			hasUv,
			uvAspectRatio: uvStats.aspectRatio,
			uvBounds: uvStats,
			vertexCount: (geo && geo.attributes && geo.attributes.position) ? Math.round(geo.attributes.position.data.length / 3) : 0,
			gltfMaterial: meta.gltfMaterial || null,
			modelMap: meta.modelMap || null,
			modelMapStrength: meta.modelMapStrength || 0.0,
			modelMapKind: meta.modelMapKind || '',
			doubleSided: Boolean(meta.doubleSided),
		};

		this.allMeshes.push(mesh);
		this.meshEntries.push(entry);
		return entry;
	}

	_buildMugPreset() {
		const gl = this.gl;
		const baseRgb = hexToRgbArray(this.options.baseColor, [1, 1, 1]);
		const accentRgb = hexToRgbArray(this.options.accentColor, baseRgb);

		// Outer ceramic profile: recessed bottom -> bevel -> outer wall -> rounded top rim
		const outerProfile = [
			[0.0, -0.445],
			[0.33, -0.445],
			[0.355, -0.475],
			[0.382, -0.475],
			[0.402, -0.455],
			[0.410, -0.415],
			[0.410, 0.435],
			[0.406, 0.464],
			[0.392, 0.476],
			[0.376, 0.464],
			[0.368, 0.440],
		];
		const outerMesh = new Mesh(gl, {
			geometry: buildLatheGeometry(gl, outerProfile, 64, false),
			program: this.createStudioProgram({ baseColor: baseRgb }),
		});
		outerMesh.name = 'mug_body';
		outerMesh.setParent(this.modelRoot);
		this._registerMesh(outerMesh, { name: 'mug_body', role: 'body' });

		// Inner ceramic cavity (uses accentColor so two-tone mugs work effortlessly!)
		const innerProfile = [
			[0.368, 0.440],
			[0.364, 0.35],
			[0.362, -0.34],
			[0.342, -0.388],
			[0.29, -0.405],
			[0.0, -0.408],
		];
		const innerMesh = new Mesh(gl, {
			geometry: buildLatheGeometry(gl, innerProfile, 64, false),
			program: this.createStudioProgram({ baseColor: accentRgb, interiorAo: true }),
		});
		innerMesh.name = 'mug_interior';
		innerMesh.setParent(this.modelRoot);
		this._registerMesh(innerMesh, { name: 'mug_interior', role: 'accent' });

		// C-shaped ceramic handle on -Z side (uses accentColor)
		const handleMesh = new Mesh(gl, {
			geometry: buildMugHandleGeometry(gl, {
				attachRadius: 0.39,
				yTop: 0.29,
				yBottom: -0.27,
				outReach: 0.77,
				tubeRadiusX: 0.058,
				tubeRadiusY: 0.038,
			}),
			program: this.createStudioProgram({ baseColor: accentRgb }),
		});
		handleMesh.name = 'mug_handle';
		handleMesh.setParent(this.modelRoot);
		this._registerMesh(handleMesh, { name: 'mug_handle', role: 'accent' });

		// Printable outer cylindrical sublimation wrap (exact 20 × 9.5 cm = 2.105:1 ratio, 0..1 UVs)
		const wrapGeo = buildWrapGeometry(gl, {
			radiusTop: 0.4125,
			radiusBottom: 0.4125,
			yTop: 0.425,
			yBottom: -0.425,
			thetaStart: -Math.PI * 0.695,
			thetaEnd: Math.PI * 0.695,
			radialSegs: 64,
			heightSegs: 4,
		});
		const wrapMesh = new Mesh(gl, {
			geometry: wrapGeo,
			program: this.createStudioProgram({ baseColor: baseRgb, isPrintSurface: true }),
		});
		wrapMesh.name = 'print_area';
		wrapMesh.setParent(this.modelRoot);
		this._registerMesh(wrapMesh, { name: 'print_area', role: 'print' });

		this.shadowMesh.position.set(0, -0.485, 0);
		this.shadowMesh.scale.set(1.0, 1.0, 1.0);
		this._initialCamera = { ...SHAPE_PRESETS.mug_11oz.camera };
	}

	_buildTumblerPreset() {
		const gl = this.gl;
		const baseRgb = hexToRgbArray(this.options.baseColor, [1, 1, 1]);
		const accentRgb = hexToRgbArray(this.options.accentColor, [0.18, 0.21, 0.26]);

		// Tapered tumbler body
		const bodyProfile = [
			[0.0, -0.71],
			[0.275, -0.71],
			[0.298, -0.69],
			[0.305, -0.63],
			[0.358, 0.56],
			[0.354, 0.595],
			[0.335, 0.605],
			[0.325, 0.57],
		];
		const bodyMesh = new Mesh(gl, {
			geometry: buildLatheGeometry(gl, bodyProfile, 64, false),
			program: this.createStudioProgram({ baseColor: baseRgb }),
		});
		bodyMesh.name = 'tumbler_body';
		bodyMesh.setParent(this.modelRoot);
		this._registerMesh(bodyMesh, { name: 'tumbler_body', role: 'body' });

		// Insulated lid / rim (uses accentColor)
		const lidProfile = [
			[0.336, 0.585],
			[0.365, 0.595],
			[0.368, 0.665],
			[0.352, 0.690],
			[0.310, 0.698],
			[0.295, 0.720],
			[0.14, 0.722],
			[0.0, 0.722],
		];
		const lidMesh = new Mesh(gl, {
			geometry: buildLatheGeometry(gl, lidProfile, 64, false),
			program: this.createStudioProgram({ baseColor: accentRgb, finish: 'matte_cotton' }),
		});
		lidMesh.name = 'tumbler_lid';
		lidMesh.setParent(this.modelRoot);
		this._registerMesh(lidMesh, { name: 'tumbler_lid', role: 'accent' });

		// Base metallic ring
		const baseRingProfile = [
			[0.285, -0.715],
			[0.304, -0.705],
			[0.308, -0.635],
			[0.305, -0.630],
		];
		const ringMesh = new Mesh(gl, {
			geometry: buildLatheGeometry(gl, baseRingProfile, 64, false),
			program: this.createStudioProgram({ baseColor: accentRgb, finish: 'brushed_metal' }),
		});
		ringMesh.name = 'tumbler_base';
		ringMesh.setParent(this.modelRoot);
		this._registerMesh(ringMesh, { name: 'tumbler_base', role: 'accent' });

		// Full 360° tapered wrap printable area
		const wrapGeo = buildWrapGeometry(gl, {
			radiusTop: 0.356,
			radiusBottom: 0.311,
			yTop: 0.52,
			yBottom: -0.56,
			thetaStart: -Math.PI,
			thetaEnd: Math.PI,
			radialSegs: 64,
			heightSegs: 4,
		});
		const wrapMesh = new Mesh(gl, {
			geometry: wrapGeo,
			program: this.createStudioProgram({ baseColor: baseRgb, isPrintSurface: true }),
		});
		wrapMesh.name = 'print_area';
		wrapMesh.setParent(this.modelRoot);
		this._registerMesh(wrapMesh, { name: 'print_area', role: 'print' });

		this.shadowMesh.position.set(0, -0.73, 0);
		this.shadowMesh.scale.set(0.85, 1.0, 0.85);
		this._initialCamera = { ...SHAPE_PRESETS.tumbler.camera };
	}

	_buildFlat3DPreset() {
		const gl = this.gl;
		const ratio = Math.max(0.35, Math.min(3.5, parseFloat(this.options.aspectRatio) || 1.5));
		const baseRgb = hexToRgbArray(this.options.baseColor, [1, 1, 1]);
		const accentRgb = hexToRgbArray(this.options.accentColor, [0.92, 0.94, 0.96]);

		let w = 1.28;
		let h = w / ratio;
		if (h > 1.18) {
			h = 1.18;
			w = h * ratio;
		}
		const depth = 0.065;

		// Edge frame
		const edgeMesh = new Mesh(gl, {
			geometry: buildSlabEdgeGeometry(gl, w, h, depth),
			program: this.createStudioProgram({ baseColor: accentRgb }),
		});
		edgeMesh.name = 'frame_edges';
		edgeMesh.setParent(this.modelRoot);
		this._registerMesh(edgeMesh, { name: 'frame_edges', role: 'accent' });

		// Front printable face (+Z)
		const frontMesh = new Mesh(gl, {
			geometry: buildPlaneFaceGeometry(gl, w, h, depth / 2 + 0.001, false),
			program: this.createStudioProgram({ baseColor: baseRgb, isPrintSurface: true }),
		});
		frontMesh.name = 'print_area';
		frontMesh.setParent(this.modelRoot);
		this._registerMesh(frontMesh, { name: 'print_area', role: 'print' });

		// Back printable face (-Z)
		const backMesh = new Mesh(gl, {
			geometry: buildPlaneFaceGeometry(gl, w, h, -(depth / 2 + 0.001), true),
			program: this.createStudioProgram({ baseColor: baseRgb, isPrintSurface: true }),
		});
		backMesh.name = 'print_area_back';
		backMesh.setParent(this.modelRoot);
		this._registerMesh(backMesh, { name: 'print_area_back', role: 'print' });

		this.shadowMesh.position.set(0, -(h / 2) - 0.10, 0);
		this.shadowMesh.scale.set(Math.max(0.85, w * 0.72), 1.0, 0.55);
		this._initialCamera = { ...SHAPE_PRESETS.flat_3d.camera };
	}

	async _loadCustomGlb(modelUrl) {
		const gl = this.gl;
		const normalizedUrl = normalizeSameHostUrl(modelUrl);
		const gltf = await GLTFLoader.load(gl, normalizedUrl);

		const rootNodes = Array.isArray(gltf.scene) ? gltf.scene : [];
		if (rootNodes.length === 0) {
			throw new Error('Le fichier 3D .glb ne contient aucune scène valide.');
		}

		// Attach root nodes to modelRoot and collect all meshes
		const container = new Transform();
		container.setParent(this.modelRoot);
		for (const node of rootNodes) {
			node.setParent(container);
		}
		this.modelRoot.updateMatrixWorld(true);

		// Compute bounding box across all meshes to auto-center & auto-scale to ~1.35 units
		const min = [Infinity, Infinity, Infinity];
		const max = [-Infinity, -Infinity, -Infinity];
		const tmpV = new Vec3();
		const discoveredMeshes = [];

		const traverse = (node, parentNodeName = '') => {
			if (!node) return;
			const curNodeName = node.name || parentNodeName;
			if (node instanceof Mesh && node.geometry && node.geometry.attributes && node.geometry.attributes.position) {
				discoveredMeshes.push({ mesh: node, nodeName: curNodeName });
				const pos = node.geometry.attributes.position.data;
				const wm = node.worldMatrix;
				const step = pos.length > 30000 ? 9 : 3;
				for (let i = 0; i < pos.length; i += step) {
					tmpV.set(pos[i], pos[i + 1], pos[i + 2]).applyMatrix4(wm);
					if (tmpV.x < min[0]) min[0] = tmpV.x;
					if (tmpV.y < min[1]) min[1] = tmpV.y;
					if (tmpV.z < min[2]) min[2] = tmpV.z;
					if (tmpV.x > max[0]) max[0] = tmpV.x;
					if (tmpV.y > max[1]) max[1] = tmpV.y;
					if (tmpV.z > max[2]) max[2] = tmpV.z;
				}
			}
			if (Array.isArray(node.children)) {
				for (const ch of node.children) {
					traverse(ch, curNodeName);
				}
			}
		};
		traverse(container, '');

		if (discoveredMeshes.length === 0) {
			throw new Error('Aucun maillage (mesh) trouvé dans ce fichier .glb.');
		}

		if (Number.isFinite(min[0]) && Number.isFinite(max[0])) {
			const cx = (min[0] + max[0]) / 2;
			const cy = (min[1] + max[1]) / 2;
			const cz = (min[2] + max[2]) / 2;
			const sizeX = max[0] - min[0];
			const sizeY = max[1] - min[1];
			const sizeZ = max[2] - min[2];
			const maxDim = Math.max(sizeX, sizeY, sizeZ, 0.0001);
			const targetScale = 1.35 / maxDim;

			container.scale.set(targetScale, targetScale, targetScale);
			container.position.set(-cx * targetScale, -cy * targetScale, -cz * targetScale);

			const halfScaledH = (sizeY * targetScale) / 2;
			const maxHoriz = Math.max(sizeX, sizeZ) * targetScale;
			this.shadowMesh.position.set(0, -halfScaledH - 0.03, 0);
			this.shadowMesh.scale.set(Math.max(0.75, maxHoriz * 0.78), 1.0, Math.max(0.75, maxHoriz * 0.78));
		}

		// Replace default NormalProgram with studio lighting program & register metadata
		const usedIds = new Set();
		const usedTextures = new Set();
		const allGltfTextures = new Set();
		const isMobile = typeof window !== 'undefined' && window.innerWidth < 768;
		const maxModelTexDim = isMobile ? 1024 : 2048;

		// Downcast 32-bit indices -> 16-bit whenever max index < 65535 (universal WebGL1 mobile safety + 50% less buffer RAM)
		const downcastIndexIfSafe = (geo) => {
			if (!geo || !geo.attributes || !geo.attributes.index) return;
			const idxAttr = geo.attributes.index;
			if (idxAttr.type !== 5125 || !(idxAttr.data instanceof Uint32Array)) return;
			const src = idxAttr.data;
			let maxIdx = 0;
			for (let i = 0; i < src.length; i++) {
				if (src[i] > maxIdx) maxIdx = src[i];
				if (maxIdx >= 65535) return;
			}
			const u16 = new Uint16Array(src.length);
			for (let i = 0; i < src.length; i++) u16[i] = src[i];
			const prevBuf = idxAttr.buffer;
			idxAttr.data = u16;
			idxAttr.type = 5123; // UNSIGNED_SHORT
			idxAttr.buffer = gl.createBuffer();
			gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER, idxAttr.buffer);
			gl.bufferData(gl.ELEMENT_ARRAY_BUFFER, u16, gl.STATIC_DRAW);
			idxAttr.needsUpdate = false;
			if (prevBuf) {
				try { gl.deleteBuffer(prevBuf); } catch (e) {}
			}
		};

		const pendingModelMaps = [];

		discoveredMeshes.forEach(({ mesh, nodeName }, idx) => {
			downcastIndexIfSafe(mesh.geometry);
			ensureGeometryNormals(gl, mesh.geometry);
			ensureGeometryUv(gl, mesh.geometry);

			const gltfMat = mesh.program ? mesh.program.gltfMaterial : null;
			const matName = (gltfMat && gltfMat.name) ? String(gltfMat.name) : '';
			const rawMeshName = mesh.name ? String(mesh.name) : '';
			// Prefer Blender object name (nodeName) when distinct, otherwise mesh name
			let cleanName = rawMeshName || nodeName || `mesh_${idx + 1}`;
			if (nodeName && (!rawMeshName || /^(cylinder|cube|plane|sphere|mesh)(\.\d+)?$/i.test(rawMeshName))) {
				cleanName = nodeName;
			}
			let uniqueId = cleanName;
			let suffix = 2;
			while (usedIds.has(uniqueId)) {
				uniqueId = `${cleanName}_${suffix++}`;
			}
			usedIds.add(uniqueId);

			const bcf = (gltfMat && Array.isArray(gltfMat.baseColorFactor))
				? [gltfMat.baseColorFactor[0], gltfMat.baseColorFactor[1], gltfMat.baseColorFactor[2]]
				: [0.96, 0.96, 0.96];

			if (gltfMat) {
				['baseColorTexture', 'occlusionTexture', 'normalTexture', 'metallicRoughnessTexture', 'emissiveTexture'].forEach((k) => {
					if (gltfMat[k] && gltfMat[k].texture) allGltfTextures.add(gltfMat[k].texture);
				});
			}

			const diffTex = (gltfMat && gltfMat.baseColorTexture && gltfMat.baseColorTexture.texture)
				? gltfMat.baseColorTexture.texture
				: null;
			const occTex = (!diffTex && gltfMat && gltfMat.occlusionTexture && gltfMat.occlusionTexture.texture)
				? gltfMat.occlusionTexture.texture
				: null;
			const modelMap = diffTex || occTex || null;
			const modelMapStrength = diffTex ? 1.0 : (occTex ? 0.45 : 0.0);
			const modelMapKind = diffTex ? 'diffuse' : (occTex ? 'occlusion' : '');

			if (modelMap) {
				usedTextures.add(modelMap);
				pendingModelMaps.push(modelMap);
			}

			mesh.program = this.createStudioProgram({
				baseColor: bcf,
				texture: null,
				modelMap,
				modelMapStrength,
				isPrintSurface: false,
				doubleSided: Boolean(gltfMat && gltfMat.doubleSided),
			});

			this._registerMesh(mesh, {
				name: uniqueId,
				nodeName,
				meshName: rawMeshName || uniqueId,
				materialName: matName,
				role: 'body',
				gltfMaterial: gltfMat,
				modelMap,
				modelMapStrength,
				modelMapKind,
				doubleSided: Boolean(gltfMat && gltfMat.doubleSided),
			});
		});

		// Free unused PBR GPU textures (normal/roughness/emissive) immediately to save up to ~48 MB VRAM on mobile
		for (const tex of allGltfTextures) {
			if (!usedTextures.has(tex) && tex && tex.texture) {
				try { gl.deleteTexture(tex.texture); } catch (e) {}
				tex.image = null;
			}
		}

		// Await active embedded diffuse/AO images (max 3s) and downsample >1024px textures on mobile
		if (pendingModelMaps.length > 0 && Array.isArray(gltf.images)) {
			const readyList = gltf.images
				.filter((im) => im && im.texture && usedTextures.has(im.texture) && im.ready && typeof im.ready.then === 'function')
				.map((im) => Promise.race([
					im.ready.catch(() => null),
					new Promise((r) => setTimeout(r, 3000)),
				]));
			if (readyList.length > 0) {
				await Promise.all(readyList);
			}
			for (const tex of usedTextures) {
				if (!tex || !tex.image) continue;
				const img = tex.image;
				const nw = img.naturalWidth || img.width || 0;
				const nh = img.naturalHeight || img.height || 0;
				if (nw > maxModelTexDim || nh > maxModelTexDim) {
					try {
						const scale = maxModelTexDim / Math.max(nw, nh);
						const c = document.createElement('canvas');
						c.width = Math.max(2, Math.round(nw * scale));
						c.height = Math.max(2, Math.round(nh * scale));
						const ctx = c.getContext('2d');
						ctx.imageSmoothingEnabled = true;
						ctx.imageSmoothingQuality = 'high';
						ctx.drawImage(img, 0, 0, c.width, c.height);
						tex.image = c;
					} catch (e) {}
				}
				const cw = (tex.image && (tex.image.width || tex.image.naturalWidth)) || 0;
				const ch = (tex.image && (tex.image.height || tex.image.naturalHeight)) || 0;
				const isPot = cw > 0 && ch > 0 && (cw & (cw - 1)) === 0 && (ch & (ch - 1)) === 0;
				if (!this.renderer.isWebgl2 && !isPot) {
					tex.wrapS = gl.CLAMP_TO_EDGE;
					tex.wrapT = gl.CLAMP_TO_EDGE;
					tex.generateMipmaps = false;
					tex.minFilter = gl.LINEAR;
				}
				tex.needsUpdate = true;
			}
		}

		// Auto-select printable mesh if configured targetMesh doesn't match any mesh
		if (!this._findMatchingEntries(this.options.targetMesh).length) {
			const auto = this.guessPrintableMesh();
			if (auto) {
				this.options.targetMesh = auto.name;
			}
		}

		this._initialCamera = { ...SHAPE_PRESETS.custom_glb.camera };
	}

	/**
	 * Automatically detect the dominant front-facing printable UV zone and exact upright text rotation
	 * (0, 90, -90, or 180 deg) for any uploaded UV-mapped .glb model.
	 *
	 * @param {string} targetMesh Optional target mesh name.
	 * @return {Object|null} { box_left, box_top, box_width, box_height, box_rotate }
	 */
	detectFrontPrintZone(targetMesh = '') {
		const meshName = targetMesh || this.options.targetMesh;
		const entry = this._findMatchingEntries(meshName)[0] || this.guessPrintableMesh();
		if (!entry || !entry.hasUv || !entry.mesh || !entry.mesh.geometry) return null;

		this.modelRoot.updateMatrixWorld(true);
		const geo = entry.mesh.geometry;
		const pos = geo.attributes.position && geo.attributes.position.data;
		const norm = geo.attributes.normal && geo.attributes.normal.data;
		const uv = geo.attributes.uv && geo.attributes.uv.data;
		const idx = geo.attributes.index ? geo.attributes.index.data : null;
		if (!pos || !uv) return null;

		const wm = entry.mesh.worldMatrix;
		const v0 = new Vec3(), v1 = new Vec3(), v2 = new Vec3();
		const e1 = new Vec3(), e2 = new Vec3(), fn = new Vec3();
		const triCount = idx ? Math.floor(idx.length / 3) : Math.floor(pos.length / 9);
		const step = Math.max(1, Math.floor(triCount / 4000));

		const frontTris = [];
		for (let t = 0; t < triCount; t += step) {
			const i0 = idx ? idx[t * 3] : t * 3;
			const i1 = idx ? idx[t * 3 + 1] : t * 3 + 1;
			const i2 = idx ? idx[t * 3 + 2] : t * 3 + 2;

			v0.set(pos[i0 * 3], pos[i0 * 3 + 1], pos[i0 * 3 + 2]).applyMatrix4(wm);
			v1.set(pos[i1 * 3], pos[i1 * 3 + 1], pos[i1 * 3 + 2]).applyMatrix4(wm);
			v2.set(pos[i2 * 3], pos[i2 * 3 + 1], pos[i2 * 3 + 2]).applyMatrix4(wm);

			e1.sub(v1, v0);
			e2.sub(v2, v0);
			fn.cross(e1, e2);
			const area = fn.len() * 0.5;
			if (area < 1e-7) continue;
			fn.normalize();

			// Front-facing triangles (+Z camera side) near central silhouette
			if (fn.z < 0.55) continue;
			const cx = (v0.x + v1.x + v2.x) / 3;
			const cy = (v0.y + v1.y + v2.y) / 3;
			if (Math.abs(cx) > 0.45 || Math.abs(cy) > 0.50) continue;

			const u0 = uv[i0 * 2], vv0 = uv[i0 * 2 + 1];
			const u1 = uv[i1 * 2], vv1 = uv[i1 * 2 + 1];
			const u2 = uv[i2 * 2], vv2 = uv[i2 * 2 + 1];
			const du1 = u1 - u0, dv1 = vv1 - vv0;
			const du2 = u2 - u0, dv2 = vv2 - vv0;
			const det = du1 * dv2 - du2 * dv1;
			if (Math.abs(det) < 1e-8) continue;

			const invDet = 1 / det;
			// World-space +U and +V tangent directions (dP/dU, dP/dV)
			const dUx = (e1.x * dv2 - e2.x * dv1) * invDet;
			const dUy = (e1.y * dv2 - e2.y * dv1) * invDet;
			const dVx = (-e1.x * du2 + e2.x * du1) * invDet;
			const dVy = (-e1.y * du2 + e2.y * du1) * invDet;

			const mu = (u0 + u1 + u2) / 3;
			const mv = (vv0 + vv1 + vv2) / 3;
			if (mu < 0 || mu > 1 || mv < 0 || mv > 1) continue;

			frontTris.push({ u: mu, v: mv, area, dUx, dUy, dVx, dVy });
		}

		if (frontTris.length < 4) {
			return { box_left: 20, box_top: 32, box_width: 60, box_height: 28, box_rotate: 0 };
		}

		// Cluster front-facing UVs in a 16x16 grid and pick the largest contiguous island
		const G = 16;
		const cells = new Float32Array(G * G);
		for (const tr of frontTris) {
			const gx = Math.min(G - 1, Math.max(0, Math.floor(tr.u * G)));
			const gy = Math.min(G - 1, Math.max(0, Math.floor(tr.v * G)));
			cells[gy * G + gx] += tr.area;
		}
		const visited = new Uint8Array(G * G);
		let bestCells = [];
		let bestScore = -1;
		for (let i = 0; i < G * G; i++) {
			if (visited[i] || cells[i] <= 0) continue;
			const queue = [i];
			visited[i] = 1;
			const comp = [];
			let score = 0;
			while (queue.length) {
				const cur = queue.pop();
				comp.push(cur);
				score += cells[cur];
				const x = cur % G, y = Math.floor(cur / G);
				const nbrs = [[x - 1, y], [x + 1, y], [x, y - 1], [x, y + 1]];
				for (const [nx, ny] of nbrs) {
					if (nx < 0 || nx >= G || ny < 0 || ny >= G) continue;
					const ni = ny * G + nx;
					if (!visited[ni] && cells[ni] > 0) {
						visited[ni] = 1;
						queue.push(ni);
					}
				}
			}
			if (score > bestScore) {
				bestScore = score;
				bestCells = comp;
			}
		}

		const cellSet = new Set(bestCells);
		let minU = 1, maxU = 0, minV = 1, maxV = 0;
		let sUx = 0, sUy = 0, sVx = 0, sVy = 0;
		for (const tr of frontTris) {
			const gx = Math.min(G - 1, Math.max(0, Math.floor(tr.u * G)));
			const gy = Math.min(G - 1, Math.max(0, Math.floor(tr.v * G)));
			if (!cellSet.has(gy * G + gx)) continue;
			if (tr.u < minU) minU = tr.u;
			if (tr.u > maxU) maxU = tr.u;
			if (tr.v < minV) minV = tr.v;
			if (tr.v > maxV) maxV = tr.v;
			sUx += tr.dUx * tr.area;
			sUy += tr.dUy * tr.area;
			sVx += tr.dVx * tr.area;
			sVy += tr.dVy * tr.area;
		}

		// Determine upright text rotation from world +U/+V directions
		// In 2D canvas, text reads along +X_canvas (+U) with top at -Y_canvas (-V)
		const uLen = Math.hypot(sUx, sUy) || 1;
		const ux = sUx / uLen, uy = sUy / uLen;
		let boxRotate = 0;
		if (Math.abs(ux) >= Math.abs(uy)) {
			boxRotate = ux >= 0 ? 0 : 180;
		} else {
			boxRotate = uy > 0 ? 90 : -90;
		}

		const spanU = Math.max(0.10, maxU - minU);
		const spanV = Math.max(0.10, maxV - minV);
		const padU = spanU * 0.14;
		const padV = spanV * 0.18;
		const w = Math.max(12, Math.min(62, (spanU - padU * 2) * 100));
		const h = Math.max(10, Math.min(40, (spanV - padV * 2) * 100));
		const cu = ((minU + maxU) / 2) * 100;
		const cv = ((minV + maxV) / 2) * 100;

		return {
			box_left: Number(Math.max(1, Math.min(98 - w, cu - w / 2)).toFixed(1)),
			box_top: Number(Math.max(1, Math.min(98 - h, cv - h / 2)).toFixed(1)),
			box_width: Number(w.toFixed(1)),
			box_height: Number(h.toFixed(1)),
			box_rotate: boxRotate,
		};
	}

	/**
	 * Capture a clean studio hero PNG snapshot of the current 3D model (without grid overlays).
	 *
	 * @param {number} size Square output size in pixels.
	 * @return {string} PNG data URL or empty string.
	 */
	captureStudioHeroDataUrl(size = 800) {
		if (!this.renderer || !this.scene || !this.camera || !this.gl || !this.gl.canvas) return '';
		try {
			this.renderer.render({ scene: this.scene, camera: this.camera });
			const out = document.createElement('canvas');
			out.width = size;
			out.height = size;
			const ctx = out.getContext('2d');
			const grad = ctx.createRadialGradient(size * 0.5, size * 0.42, size * 0.05, size * 0.5, size * 0.5, size * 0.68);
			grad.addColorStop(0, '#ffffff');
			grad.addColorStop(0.68, '#f1f5f9');
			grad.addColorStop(1, '#e2e8f0');
			ctx.fillStyle = grad;
			ctx.fillRect(0, 0, size, size);
			ctx.drawImage(this.gl.canvas, 0, 0, size, size);
			return out.toDataURL('image/png');
		} catch (e) {
			return '';
		}
	}

	/**
	 * Estimate a mesh's UV bounding box and true 3D surface aspect ratio (width / height in UV space).
	 */
	_analyzeMeshUv(geometry) {
		const uvData = geometry.attributes.uv.data;
		const posData = geometry.attributes.position ? geometry.attributes.position.data : null;
		const idxData = geometry.attributes.index ? geometry.attributes.index.data : null;

		let minU = Infinity, maxU = -Infinity, minV = Infinity, maxV = -Infinity;
		for (let i = 0; i < uvData.length; i += 2) {
			const u = uvData[i];
			const v = uvData[i + 1];
			if (u < minU) minU = u;
			if (u > maxU) maxU = u;
			if (v < minV) minV = v;
			if (v > maxV) maxV = v;
		}
		if (!Number.isFinite(minU)) {
			return { aspectRatio: 1, minU: 0, maxU: 1, minV: 0, maxV: 1 };
		}

		// Estimate physical aspect ratio from UV-tangent 3D lengths across triangles
		let ratio = 1.0;
		if (posData && uvData.length >= 6) {
			let sumScaleU = 0;
			let sumScaleV = 0;
			let weightSum = 0;
			const triCount = idxData ? Math.floor(idxData.length / 3) : Math.floor(uvData.length / 6);
			const step = Math.max(1, Math.floor(triCount / 800));

			for (let t = 0; t < triCount; t += step) {
				const i0 = idxData ? idxData[t * 3] : t * 3;
				const i1 = idxData ? idxData[t * 3 + 1] : t * 3 + 1;
				const i2 = idxData ? idxData[t * 3 + 2] : t * 3 + 2;

				const du1 = uvData[i1 * 2] - uvData[i0 * 2];
				const dv1 = uvData[i1 * 2 + 1] - uvData[i0 * 2 + 1];
				const du2 = uvData[i2 * 2] - uvData[i0 * 2];
				const dv2 = uvData[i2 * 2 + 1] - uvData[i0 * 2 + 1];
				const det = du1 * dv2 - du2 * dv1;
				if (Math.abs(det) < 1e-8) continue;

				const px1 = posData[i1 * 3] - posData[i0 * 3];
				const py1 = posData[i1 * 3 + 1] - posData[i0 * 3 + 1];
				const pz1 = posData[i1 * 3 + 2] - posData[i0 * 3 + 2];
				const px2 = posData[i2 * 3] - posData[i0 * 3];
				const py2 = posData[i2 * 3 + 1] - posData[i0 * 3 + 1];
				const pz2 = posData[i2 * 3 + 2] - posData[i0 * 3 + 2];

				const invDet = 1 / det;
				const tx = (px1 * dv2 - px2 * dv1) * invDet;
				const ty = (py1 * dv2 - py2 * dv1) * invDet;
				const tz = (pz1 * dv2 - pz2 * dv1) * invDet;

				const bx = (-px1 * du2 + px2 * du1) * invDet;
				const by = (-py1 * du2 + py2 * du1) * invDet;
				const bz = (-pz1 * du2 + pz2 * du1) * invDet;

				const w = Math.abs(det);
				sumScaleU += Math.hypot(tx, ty, tz) * w;
				sumScaleV += Math.hypot(bx, by, bz) * w;
				weightSum += w;
			}

			if (weightSum > 0 && sumScaleV > 1e-6) {
				const rawRatio = sumScaleU / sumScaleV;
				if (Number.isFinite(rawRatio) && rawRatio > 0.15 && rawRatio < 8.0) {
					ratio = Number(rawRatio.toFixed(4));
				}
			}
		}

		return {
			aspectRatio: ratio,
			minU: Number(minU.toFixed(4)),
			maxU: Number(maxU.toFixed(4)),
			minV: Number(minV.toFixed(4)),
			maxV: Number(maxV.toFixed(4)),
		};
	}

	/**
	 * Match target mesh name against entry.name, entry.nodeName, entry.meshName, or entry.materialName.
	 */
	_findMatchingEntries(targetName) {
		if (!targetName || typeof targetName !== 'string') return [];
		const q = targetName.trim().toLowerCase();
		if (!q) return [];

		// Exact match first
		let hits = this.meshEntries.filter((e) => (
			e.name.toLowerCase() === q
			|| e.meshName.toLowerCase() === q
			|| e.nodeName.toLowerCase() === q
			|| e.materialName.toLowerCase() === q
		));
		if (hits.length > 0) return hits;

		// Case-insensitive substring fallback
		hits = this.meshEntries.filter((e) => (
			e.name.toLowerCase().includes(q)
			|| e.meshName.toLowerCase().includes(q)
			|| e.nodeName.toLowerCase().includes(q)
		));
		return hits;
	}

	/**
	 * Heuristically guess the best printable mesh inside an uploaded `.glb`.
	 */
	guessPrintableMesh() {
		const uvMeshes = this.meshEntries.filter((e) => e.hasUv);
		if (uvMeshes.length === 0) return this.meshEntries[0] || null;
		const keywords = ['print', 'design', 'wrap', 'label', 'canvas', 'artwork', 'custom', 'front', 'decal', 'surface'];
		for (const kw of keywords) {
			const match = uvMeshes.find((e) => (
				e.name.toLowerCase().includes(kw)
				|| e.nodeName.toLowerCase().includes(kw)
				|| e.materialName.toLowerCase().includes(kw)
			));
			if (match) return match;
		}
		return uvMeshes[0];
	}

	getMeshList() {
		return this.meshEntries.map((e) => ({
			name: e.name,
			nodeName: e.nodeName,
			meshName: e.meshName,
			materialName: e.materialName,
			role: e.role,
			hasUv: e.hasUv,
			uvAspectRatio: e.uvAspectRatio,
			uvBounds: e.uvBounds,
			vertexCount: e.vertexCount,
		}));
	}

	/**
	 * Resolve all printable mesh names mapped to print sides.
	 */
	getMappedMeshNames() {
		const mapped = new Set();
		if (this.options.targetMesh) mapped.add(String(this.options.targetMesh));
		const sideMap = this.options.sideMeshMap;
		if (sideMap && typeof sideMap === 'object') {
			for (const meshName of Object.values(sideMap)) {
				if (meshName) mapped.add(String(meshName));
			}
		}
		return [...mapped];
	}

	/**
	 * Highlight a mesh softly (used in WP Admin when picking printable mesh).
	 */
	highlightMesh(meshName = '', strength = 0.65) {
		this._highlightMesh = meshName || '';
		const hits = new Set(this._findMatchingEntries(meshName));
		for (const entry of this.meshEntries) {
			if (entry.mesh && entry.mesh.program && entry.mesh.program.uniforms.uHighlight) {
				entry.mesh.program.uniforms.uHighlight.value = hits.has(entry) ? strength : 0.0;
			}
		}
		this.requestRender();
	}

	/**
	 * Re-apply material finish, baseColor, accentColor, and UV transform uniforms to all meshes.
	 */
	applyMaterialSettings(overrides = {}) {
		Object.assign(this.options, overrides);
		const preset = MATERIAL_PRESETS[this.options.materialFinish] || MATERIAL_PRESETS.ceramic_gloss;
		const baseRgb = hexToRgbArray(this.options.baseColor, [1, 1, 1]);
		const accentRgb = hexToRgbArray(this.options.accentColor, baseRgb);

		const mappedNames = this.getMappedMeshNames();
		const printEntries = new Set();
		for (const mn of mappedNames) {
			for (const hit of this._findMatchingEntries(mn)) {
				printEntries.add(hit);
			}
		}

		for (const entry of this.meshEntries) {
			const u = entry.mesh && entry.mesh.program ? entry.mesh.program.uniforms : null;
			if (!u) continue;

			const isPrint = printEntries.has(entry);
			u.uIsPrintSurface.value = isPrint ? 1.0 : 0.0;
			u.uUvOffset.value = [parseFloat(this.options.uvOffsetX) || 0, parseFloat(this.options.uvOffsetY) || 0];
			u.uUvScale.value = [Math.max(0.05, parseFloat(this.options.uvScaleX) || 1), Math.max(0.05, parseFloat(this.options.uvScaleY) || 1)];
			u.uUvFlipY.value = this.options.uvFlipY ? 1.0 : 0.0;

			// Keep lid/base finishes distinct on tumbler, apply finish everywhere else
			if (entry.name !== 'tumbler_lid' && entry.name !== 'tumbler_base') {
				u.uShininess.value = preset.shininess;
				u.uSpecStrength.value = preset.specStrength;
				u.uFresnelStrength.value = preset.fresnelStrength;
				u.uAmbientBoost.value = preset.ambientBoost;
			}

			if (u.uModelMap && u.uHasModelMap && u.uModelMapStrength) {
				u.uModelMap.value = entry.modelMap || this.dummyTexture;
				u.uHasModelMap.value = entry.modelMap ? 1.0 : 0.0;
				u.uModelMapStrength.value = entry.modelMap ? (entry.modelMapStrength || 1.0) : 0.0;
			}

			if (isPrint) {
				u.uBaseColor.value.set(baseRgb[0], baseRgb[1], baseRgb[2]);
				const texSlot = this.printTextures.get(entry.name) || this.printTextures.get('__primary__');
				if (texSlot && texSlot.texture) {
					u.uMap.value = texSlot.texture;
					u.uHasMap.value = 1.0;
				} else {
					u.uMap.value = this.dummyTexture;
					u.uHasMap.value = 0.0;
				}
			} else if (entry.role === 'accent') {
				u.uBaseColor.value.set(accentRgb[0], accentRgb[1], accentRgb[2]);
			} else if (entry.role === 'body' && !entry.gltfMaterial) {
				u.uBaseColor.value.set(baseRgb[0], baseRgb[1], baseRgb[2]);
			} else if (entry.gltfMaterial) {
				const bcf = Array.isArray(entry.gltfMaterial.baseColorFactor)
					? entry.gltfMaterial.baseColorFactor
					: [0.96, 0.96, 0.96];
				u.uBaseColor.value.set(bcf[0], bcf[1], bcf[2]);
				u.uMap.value = this.dummyTexture;
				u.uHasMap.value = 0.0;
			}
		}

		this.requestRender();
	}

	/**
	 * Upload an HTMLCanvasElement directly as the live texture for a printable mesh (zero re-encoding!).
	 *
	 * @param {HTMLCanvasElement} canvas Source design canvas.
	 * @param {string} meshName Target mesh name (defaults to `this.options.targetMesh`).
	 */
	setDesignCanvas(canvas, meshName = '') {
		if (this._destroyed || !this.gl || !canvas) return;
		const targetName = meshName || this.options.targetMesh || 'print_area';
		const matches = this._findMatchingEntries(targetName);
		const keys = matches.length > 0 ? matches.map((m) => m.name) : ['__primary__'];

		const isPot = (n) => n > 0 && (n & (n - 1)) === 0;
		const canMipmap = Boolean(this.renderer && this.renderer.isWebgl2)
			|| (isPot(canvas.width) && isPot(canvas.height));
		const minFilter = canMipmap ? this.gl.LINEAR_MIPMAP_LINEAR : this.gl.LINEAR;
		const maxAniso = (this.renderer && this.renderer.parameters && this.renderer.parameters.maxAnisotropy) || 0;
		const anisotropy = (canMipmap && maxAniso > 0) ? Math.min(4, maxAniso) : 0;

		for (const key of keys) {
			let slot = this.printTextures.get(key);
			if (!slot) {
				const tex = new Texture(this.gl, {
					image: canvas,
					flipY: false,
					generateMipmaps: canMipmap,
					minFilter,
					magFilter: this.gl.LINEAR,
					wrapS: this.gl.CLAMP_TO_EDGE,
					wrapT: this.gl.CLAMP_TO_EDGE,
					anisotropy,
				});
				slot = { texture: tex, canvas };
				this.printTextures.set(key, slot);
			} else {
				slot.canvas = canvas;
				slot.texture.image = canvas;
				slot.texture.generateMipmaps = canMipmap;
				slot.texture.minFilter = minFilter;
				slot.texture.anisotropy = anisotropy;
				slot.texture.needsUpdate = true;
			}
		}

		// Also mirror primary target into __primary__
		if (!meshName || meshName === this.options.targetMesh) {
			const primarySlot = this.printTextures.get(keys[0]);
			if (primarySlot) this.printTextures.set('__primary__', primarySlot);
		}

		this.applyMaterialSettings();
		this.renderNow();
	}

	/**
	 * Render an SVG string onto an offscreen canvas and upload it directly to the 3D mesh.
	 *
	 * @param {string} svgMarkup Complete SVG design markup.
	 * @param {Object} opts { meshName, aspectRatio, maxSize, baseColor, alreadyInlined }
	 * @return {Promise<boolean>}
	 */
	async updateDesignFromSvg(svgMarkup, opts = {}) {
		if (this._destroyed) return false;
		const meshName = opts.meshName || this.options.targetMesh || 'print_area';
		const matches = this._findMatchingEntries(meshName);
		const entry = matches[0] || null;
		const slotKey = (entry && entry.name) || '__primary__';
		const token = (this._textureTokenByMesh.get(slotKey) || 0) + 1;
		this._textureTokenByMesh.set(slotKey, token);

		const hasModelMap = Boolean(entry && entry.modelMap);
		let texAspectRatio = 0;
		if (hasModelMap && entry.modelMap.image && entry.modelMap.image.width > 0 && entry.modelMap.image.height > 0) {
			texAspectRatio = entry.modelMap.image.width / entry.modelMap.image.height;
		} else if (hasModelMap) {
			texAspectRatio = 1.0;
		}
		const meshRatio = (!hasModelMap && entry && entry.uvAspectRatio > 0.15) ? entry.uvAspectRatio : 0;
		const ratio = Math.max(0.25, Math.min(5.0, texAspectRatio || meshRatio || parseFloat(opts.aspectRatio) || parseFloat(this.options.aspectRatio) || 1.0));
		const maxDim = Math.max(256, Math.min(2048, opts.maxSize || 1024));

		let texW = maxDim;
		let texH = Math.round(maxDim / ratio);
		if (texH > maxDim) {
			texH = maxDim;
			texW = Math.round(maxDim * ratio);
		}
		texW = Math.max(64, Math.round(texW / 2) * 2);
		texH = Math.max(64, Math.round(texH / 2) * 2);

		const existingCanvas = this.printTextures.has(slotKey) ? this.printTextures.get(slotKey).canvas : null;

		const canvas = await rasterizeSvgToCanvas(svgMarkup, {
			canvas: existingCanvas || document.createElement('canvas'),
			width: texW,
			height: texH,
			baseColor: hasModelMap ? 'transparent' : (opts.baseColor || this.options.baseColor || '#ffffff'),
			alreadyInlined: Boolean(opts.alreadyInlined),
		});

		if (this._destroyed || token !== this._textureTokenByMesh.get(slotKey)) {
			return false;
		}

		this.setDesignCanvas(canvas, meshName);
		return true;
	}

	/**
	 * Generate a clean, ready-to-use 2D UV map template PNG from the active 3D model's printable mesh.
	 * This PNG acts as the background image in WP Admin's 2D Studio Visuel so admins place
	 * Text, OpenType-SVG 3D, Normal Image, and AI Image fields directly onto the UV map!
	 *
	 * @param {string} meshName Target printable mesh name.
	 * @param {Object} opts { maxWidth, showWireframe, baseColor }
	 * @return {Object|null} { dataUrl, width, height, aspectRatio, suggestedRealW, suggestedRealH, uvBounds }
	 */
	generateUvTemplateDataUrl(meshName = '', opts = {}) {
		const target = meshName || this.options.targetMesh || 'print_area';
		const matches = this._findMatchingEntries(target);
		const entry = matches[0] || this.meshEntries.find((e) => e.hasUv) || null;
		if (!entry || !entry.mesh || !entry.mesh.geometry || !entry.mesh.geometry.attributes.uv) {
			return null;
		}

		const shape = this.options.shapePreset || 'mug_11oz';
		const shapeDef = SHAPE_PRESETS[shape] || SHAPE_PRESETS.mug_11oz;

		// Determine physical aspect ratio & suggested cm dimensions
		let aspectRatio = entry.uvAspectRatio || 1.0;
		let suggestedRealW = shapeDef.realWidth || 20;
		let suggestedRealH = shapeDef.realHeight || 9.5;
		if (shape === 'mug_11oz' && entry.name === 'print_area') {
			suggestedRealW = 20;
			suggestedRealH = 9.5;
			aspectRatio = 20 / 9.5;
		} else if (shape === 'tumbler' && entry.name === 'print_area') {
			suggestedRealW = 22;
			suggestedRealH = 13;
			aspectRatio = 22 / 13;
		} else if (shape === 'flat_3d') {
			aspectRatio = Math.max(0.35, Math.min(3.5, parseFloat(this.options.aspectRatio) || 1.5));
			suggestedRealW = Number((15).toFixed(1));
			suggestedRealH = Number((15 / aspectRatio).toFixed(1));
		} else if (entry.modelMap) {
			const texImg = entry.modelMap.image;
			const imgRatio = (texImg && texImg.width > 0 && texImg.height > 0) ? (texImg.width / texImg.height) : 1.0;
			aspectRatio = Math.max(0.25, Math.min(4.0, imgRatio));
			suggestedRealW = 20;
			suggestedRealH = Number((20 / aspectRatio).toFixed(1));
		} else {
			// Custom .glb: derive clean cm dimensions matching the mesh's UV surface aspect ratio
			aspectRatio = Math.max(0.25, Math.min(4.0, entry.uvAspectRatio || 1.0));
			if (aspectRatio >= 1) {
				suggestedRealW = 20;
				suggestedRealH = Number((20 / aspectRatio).toFixed(1));
			} else {
				suggestedRealH = 20;
				suggestedRealW = Number((20 * aspectRatio).toFixed(1));
			}
		}

		const maxW = Math.max(400, Math.min(1600, opts.maxWidth || 1200));
		let width = maxW;
		let height = Math.round(maxW / aspectRatio);
		if (height > maxW) {
			height = maxW;
			width = Math.round(maxW * aspectRatio);
		}

		const canvas = document.createElement('canvas');
		canvas.width = width;
		canvas.height = height;
		const ctx = canvas.getContext('2d');

		const geo = entry.mesh.geometry;
		const uvData = geo.attributes.uv.data;
		const idxData = geo.attributes.index ? geo.attributes.index.data : null;
		const triCount = idxData ? Math.floor(idxData.length / 3) : Math.floor(uvData.length / 6);
		const flipY = Boolean(this.options.uvFlipY);

		const isFullRectUv = (
			entry.uvBounds.minU <= 0.02 && entry.uvBounds.maxU >= 0.98
			&& entry.uvBounds.minV <= 0.02 && entry.uvBounds.maxV >= 0.98
			&& shape !== 'custom_glb'
		);

		const bgFill = opts.baseColor || this.options.baseColor || '#ffffff';

		if (isFullRectUv) {
			// Clean studio printable canvas matching exact wrap/face dimensions
			ctx.fillStyle = bgFill;
			ctx.fillRect(0, 0, width, height);

			// Very subtle clean frame border (keeps the 2D background clean like a product surface)
			ctx.strokeStyle = 'rgba(148, 163, 184, 0.35)';
			ctx.lineWidth = 2;
			ctx.strokeRect(1, 1, width - 2, height - 2);
		} else {
			// Custom .glb UV island silhouette: neutral light matte outside, pure printable surface inside UV islands!
			ctx.fillStyle = '#f1f5f9';
			ctx.fillRect(0, 0, width, height);

			// Build UV island path
			ctx.beginPath();
			for (let t = 0; t < triCount; t++) {
				const i0 = idxData ? idxData[t * 3] : t * 3;
				const i1 = idxData ? idxData[t * 3 + 1] : t * 3 + 1;
				const i2 = idxData ? idxData[t * 3 + 2] : t * 3 + 2;

				const u0 = uvData[i0 * 2] * width;
				const v0 = (flipY ? (1 - uvData[i0 * 2 + 1]) : uvData[i0 * 2 + 1]) * height;
				const u1 = uvData[i1 * 2] * width;
				const v1 = (flipY ? (1 - uvData[i1 * 2 + 1]) : uvData[i1 * 2 + 1]) * height;
				const u2 = uvData[i2 * 2] * width;
				const v2 = (flipY ? (1 - uvData[i2 * 2 + 1]) : uvData[i2 * 2 + 1]) * height;

				ctx.moveTo(u0, v0);
				ctx.lineTo(u1, v1);
				ctx.lineTo(u2, v2);
				ctx.closePath();
			}
			ctx.fillStyle = bgFill;
			ctx.fill();

			// Composite original glTF diffuse/AO UV atlas clipped strictly inside the UV islands
			const modelImg = entry.modelMap && entry.modelMap.image;
			const hasReadyModelImg = modelImg && (
				(modelImg.width > 1 && modelImg.height > 1)
				|| (modelImg.naturalWidth > 1 && modelImg.naturalHeight > 1)
			);
			if (hasReadyModelImg) {
				ctx.save();
				ctx.clip();
				if (entry.modelMapKind === 'occlusion') {
					ctx.globalAlpha = entry.modelMapStrength || 0.45;
				}
				if (flipY) {
					ctx.translate(0, height);
					ctx.scale(1, -1);
				}
				ctx.drawImage(modelImg, 0, 0, width, height);
				ctx.restore();
			}

			// Draw delicate UV boundary / wireframe only when requested or for non-rectangular UV maps
			if (opts.showWireframe !== false) {
				ctx.strokeStyle = hasReadyModelImg ? 'rgba(100, 116, 139, 0.08)' : 'rgba(100, 116, 139, 0.14)';
				ctx.lineWidth = 1;
				ctx.stroke();
			}

			// Draw subtle bounding box around the UV printable region
			const bx = Math.max(0, entry.uvBounds.minU * width);
			const by = Math.max(0, (flipY ? (1 - entry.uvBounds.maxV) : entry.uvBounds.minV) * height);
			const bw = Math.min(width - bx, (entry.uvBounds.maxU - entry.uvBounds.minU) * width);
			const bh = Math.min(height - by, (entry.uvBounds.maxV - entry.uvBounds.minV) * height);
			if (bw > 8 && bh > 8) {
				ctx.save();
				ctx.setLineDash([8, 6]);
				ctx.strokeStyle = 'rgba(37, 99, 235, 0.30)';
				ctx.lineWidth = 1.5;
				ctx.strokeRect(bx + 1, by + 1, bw - 2, bh - 2);
				ctx.restore();
			}
		}

		return {
			dataUrl: canvas.toDataURL('image/png'),
			width,
			height,
			aspectRatio: Number(aspectRatio.toFixed(4)),
			suggestedRealW,
			suggestedRealH,
			uvBounds: entry.uvBounds,
			meshName: entry.name,
		};
	}

	/* ========================================================================
	 * Camera & Render-on-Demand Lifecycle
	 * ====================================================================== */

	setAutoRotate(enabled) {
		this.options.autoRotate = Boolean(enabled);
		if (this.controls) {
			this.controls.autoRotate = Boolean(enabled);
		}
		this.requestRender();
	}

	resetCamera(instant = false) {
		if (!this.controls || !this.camera) return;
		const { theta, phi, radius } = this._initialCamera;
		if (instant) {
			const sinPhiR = radius * Math.sin(phi);
			this.camera.position.set(
				sinPhiR * Math.sin(theta),
				radius * Math.cos(phi),
				sinPhiR * Math.cos(theta)
			);
			this.controls.target.set(0, 0, 0);
			this.controls.forcePosition();
		} else if (typeof this.controls.setView === 'function') {
			this.controls.setView(theta, phi, radius);
		}
		this.requestRender();
	}

	/**
	 * Smoothly focus the camera toward a specific side ('front' or 'back').
	 */
	focusSide(sideId = 'front') {
		if (!this.controls || typeof this.controls.setView !== 'function') return;
		const { theta, phi, radius } = this._initialCamera;
		const targetTheta = sideId === 'back' ? (theta + Math.PI) : theta;
		this.controls.setView(targetTheta, phi, radius);
		this.requestRender();
	}

	setVisible(visible) {
		const next = Boolean(visible);
		this._isVisible = next;
		if (!next) {
			if (this._rafId) {
				cancelAnimationFrame(this._rafId);
				this._rafId = null;
			}
		} else {
			this.requestRender();
		}
	}

	renderNow() {
		if (this._destroyed || this._contextLost || !this.renderer || !this.scene || !this.camera) return;
		if (this.controls) {
			this.controls.update();
		}
		this.renderer.render({ scene: this.scene, camera: this.camera });
		this.requestRender();
	}

	requestRender() {
		if (this._destroyed || this._contextLost || !this._isVisible) return;
		if (typeof document !== 'undefined' && document.hidden) return;
		this._dirty = true;
		if (!this._rafId) {
			this._rafId = requestAnimationFrame(() => this._tick());
		}
	}

	_tick() {
		this._rafId = null;
		if (this._destroyed || this._contextLost || !this._isVisible || !this.renderer || !this.scene || !this.camera) return;
		if (typeof document !== 'undefined' && document.hidden) return;

		if (this.controls) {
			this.controls.update();
		}

		this.renderer.render({ scene: this.scene, camera: this.camera });
		this._dirty = false;

		// Keep animating ONLY while auto-rotating, actively dragging, or camera inertia is settling
		const settled = this.controls && typeof this.controls.isSettled === 'function'
			? this.controls.isSettled()
			: !this.options.autoRotate;

		if (!settled || this._dirty) {
			this._rafId = requestAnimationFrame(() => this._tick());
		}
	}

	destroy() {
		this._destroyed = true;
		if (this._rafId) {
			cancelAnimationFrame(this._rafId);
			this._rafId = null;
		}
		if (this._resizeObserver) {
			this._resizeObserver.disconnect();
			this._resizeObserver = null;
		}
		if (this._intersectionObserver) {
			this._intersectionObserver.disconnect();
			this._intersectionObserver = null;
		}
		if (this._onViewportResize && typeof window !== 'undefined' && window.visualViewport) {
			window.visualViewport.removeEventListener('resize', this._onViewportResize);
			window.visualViewport.removeEventListener('scroll', this._onViewportResize);
			this._onViewportResize = null;
		}
		if (this._onVisibilityChange && typeof document !== 'undefined') {
			document.removeEventListener('visibilitychange', this._onVisibilityChange);
			this._onVisibilityChange = null;
		}
		if (this.controls && typeof this.controls.remove === 'function') {
			this.controls.remove();
		}
		if (this.gl) {
			this.clearCurrentModel();
			if (this.shadowMesh) {
				this._disposeMeshGpuResources([this.shadowMesh]);
				this.shadowMesh = null;
			}
			const seenTex = new Set();
			for (const slot of this.printTextures.values()) {
				const glTex = slot && slot.texture && slot.texture.texture;
				if (glTex && !seenTex.has(glTex)) {
					seenTex.add(glTex);
					try { this.gl.deleteTexture(glTex); } catch (e) {}
				}
			}
			if (this.dummyTexture && this.dummyTexture.texture) {
				try { this.gl.deleteTexture(this.dummyTexture.texture); } catch (e) {}
				this.dummyTexture = null;
			}
			if (this.gl.canvas) {
				if (this._onWake) {
					['mousedown', 'mousemove', 'wheel', 'touchstart', 'touchmove'].forEach((evt) => {
						this.gl.canvas.removeEventListener(evt, this._onWake);
					});
				}
				if (this._onContextLost) {
					this.gl.canvas.removeEventListener('webglcontextlost', this._onContextLost);
				}
				if (this._onContextRestored) {
					this.gl.canvas.removeEventListener('webglcontextrestored', this._onContextRestored);
				}
				if (this.gl.canvas.parentNode) {
					this.gl.canvas.parentNode.removeChild(this.gl.canvas);
				}
			}
			const loseExt = this.gl.getExtension && this.gl.getExtension('WEBGL_lose_context');
			if (loseExt) {
				try { loseExt.loseContext(); } catch (e) {}
			}
		}
		this.printTextures.clear();
		this._textureTokenByMesh.clear();
		this.allMeshes = [];
		this.meshEntries = [];
		this.renderer = null;
		this.gl = null;
	}
}
