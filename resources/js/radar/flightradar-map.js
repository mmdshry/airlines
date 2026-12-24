import * as maplibregl from 'maplibre-gl';
import maplibreWorkerUrl from 'maplibre-gl/dist/maplibre-gl-worker.mjs?url';

maplibregl.setWorkerUrl(maplibreWorkerUrl);

const EARTH_RADIUS_KM = 6371.0;
const KTS_TO_MS = 0.5144444;
const GRAVITY_MS2 = 9.80665;
const AUDIO_STORAGE_KEY = 'airlines_radar_audio_muted';

const TIER_COLORS_BY_THEME = {
    dark: {
        own: '#FACC15',       // Flightradar24 signature gold
        ally: '#22D3EE',      // Alliance cyan
        rival: '#E2E8F0',     // Clean radar white-silver
        charter: '#FB923C',   // Express Freight / VIP Charter orange
        ferry: '#A855F7',     // Empty Positioning Ferry Flight violet
        returning: '#EF4444', // Emergency / Diversion / RTB crimson
        stroke: '#020617',
    },
    light: {
        own: '#D97706',       // Deep high-contrast amber on daylight basemap
        ally: '#0284C7',      // Crisp aviation sky blue
        rival: '#1E293B',     // High-contrast dark slate on light basemap
        charter: '#EA580C',   // Deep express orange
        ferry: '#7E22CE',     // Rich ferry violet
        returning: '#DC2626', // Crisp emergency crimson
        stroke: '#FFFFFF',
    },
};

function getTierPalette(themeKey) {
    return themeKey === 'light' ? TIER_COLORS_BY_THEME.light : TIER_COLORS_BY_THEME.dark;
}

function ltrIsolate(text) {
    return `\u2066${text}\u2069`;
}

const BASEMAPS = {
    dark: {
        baseTiles: ['https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Base/MapServer/tile/{z}/{y}/{x}'],
        labelTiles: ['https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Dark_Gray_Reference/MapServer/tile/{z}/{y}/{x}'],
        attribution: '© Esri World Dark Gray Canvas',
    },
    light: {
        baseTiles: ['https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}'],
        labelTiles: null,
        attribution: '© Esri World Street Map',
    },
    satellite: {
        baseTiles: ['https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}'],
        labelTiles: ['https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}'],
        attribution: '© Esri World Imagery',
    },
};

const SVG_SHAPES = {
    narrowbody: '<path d="M32 4 L35 18 L57 32 L57 37 L35 31 L35 49 L44 55 L44 59 L32 56 L20 59 L20 55 L29 49 L29 31 L7 37 L7 32 L29 18 Z"/>',
    widebody: '<path d="M32 3 L36 16 L60 31 L60 37 L36 31 L36 48 L47 55 L47 60 L32 56 L17 60 L17 55 L28 48 L28 31 L4 37 L4 31 L28 16 Z"/>',
    heavy_quad: '<path d="M32 2 L36 15 L61 31 L61 37 L47 34 L47 39 L44 39 L44 33 L36 31 L36 48 L48 55 L48 60 L32 56 L16 60 L16 55 L28 48 L28 31 L20 33 L20 39 L17 39 L17 34 L3 37 L3 31 L28 15 Z"/>',
    cargo: '<path d="M32 3 L37 16 L60 30 L60 37 L37 32 L37 49 L46 56 L46 60 L32 57 L18 60 L18 56 L27 49 L27 32 L4 37 L4 30 L27 16 Z"/>',
    regional: '<path d="M32 7 L34.5 21 L52 33 L52 37 L34.5 32 L34.5 48 L43 54 L43 58 L32 55 L21 58 L21 54 L29.5 48 L29.5 32 L12 37 L12 33 L29.5 21 Z"/>',
    prop: '<path d="M32 8 L34.5 23 L54 27 L54 31 L34.5 31 L34.5 49 L42 54 L42 57 L32 55 L22 57 L22 54 L29.5 49 L29.5 31 L10 31 L10 27 L29.5 23 Z"/>',
    private_jet: '<path d="M32 6 L34.2 21 L51 35 L51 39 L34.2 34 L34.2 49 L42 54 L42 57 L32 54.5 L22 57 L22 54 L29.8 49 L29.8 34 L13 39 L13 35 L29.8 21 Z"/>',
    supersonic: '<path d="M32 2 L35 20 L54 47 L54 53 L35 49 L34 59 L32 61 L30 59 L29 49 L10 53 L10 47 L29 20 Z"/>',
};

// ---------------------------------------------------------------------------
// 100% Offline Web Audio API Synthesizer (VHF Squelch, TCAS, MAYDAY, Tower)
// ---------------------------------------------------------------------------
class RadarAudioEngine {
    constructor() {
        this.ctx = null;
        this.muted = this._loadMuted();
        this._lastChirpTs = 0;
        this._bindUnlock();
    }

    _loadMuted() {
        try {
            return window.localStorage?.getItem(AUDIO_STORAGE_KEY) === '1';
        } catch (_) {
            return false;
        }
    }

    _saveMuted(val) {
        try {
            window.localStorage?.setItem(AUDIO_STORAGE_KEY, val ? '1' : '0');
        } catch (_) {}
    }

    _bindUnlock() {
        const unlock = () => {
            this._ensureContext();
            if (this.ctx && this.ctx.state === 'suspended') {
                this.ctx.resume().catch(() => {});
            }
        };
        window.addEventListener('pointerdown', unlock, { once: true, passive: true });
        window.addEventListener('keydown', unlock, { once: true, passive: true });
    }

    _ensureContext() {
        if (this.ctx) return this.ctx;
        const AudioCtx = window.AudioContext || window.webkitAudioContext;
        if (!AudioCtx) return null;
        try {
            this.ctx = new AudioCtx();
        } catch (_) {
            this.ctx = null;
        }
        return this.ctx;
    }

    isMuted() {
        return this.muted;
    }

    setMuted(muted) {
        this.muted = Boolean(muted);
        this._saveMuted(this.muted);
        window.dispatchEvent(new CustomEvent('radar-audio-state', { detail: { muted: this.muted } }));
        if (!this.muted) {
            this._ensureContext();
            this.playRadioSquelch(true);
        }
        return this.muted;
    }

    toggleMute() {
        return this.setMuted(!this.muted);
    }

    _canPlay(minGapMs = 350) {
        if (this.muted) return false;
        const now = performance.now();
        if (now - this._lastChirpTs < minGapMs) return false;
        const ctx = this._ensureContext();
        if (!ctx || ctx.state !== 'running') return false;
        this._lastChirpTs = now;
        return true;
    }

    /** Subtle VHF radio squelch burst + soft carrier chirp */
    playRadioSquelch(force = false) {
        if (!force && !this._canPlay(900)) return;
        if (this.muted) return;
        const ctx = this._ensureContext();
        if (!ctx) return;
        if (ctx.state === 'suspended') {
            ctx.resume().catch(() => {});
            return;
        }

        const t0 = ctx.currentTime;
        // Short bandpass white noise burst (VHF squelch tail)
        const sampleCount = Math.floor(ctx.sampleRate * 0.085);
        const buf = ctx.createBuffer(1, sampleCount, ctx.sampleRate);
        const data = buf.getChannelData(0);
        for (let i = 0; i < sampleCount; i++) {
            const env = Math.sin((i / sampleCount) * Math.PI);
            data[i] = (Math.random() * 2 - 1) * env * 0.28;
        }
        const noise = ctx.createBufferSource();
        noise.buffer = buf;

        const filter = ctx.createBiquadFilter();
        filter.type = 'bandpass';
        filter.frequency.setValueAtTime(1750, t0);
        filter.Q.setValueAtTime(2.6, t0);

        const gain = ctx.createGain();
        gain.gain.setValueAtTime(0.055, t0);
        gain.gain.exponentialRampToValueAtTime(0.001, t0 + 0.085);

        noise.connect(filter);
        filter.connect(gain);
        gain.connect(ctx.destination);
        noise.start(t0);

        // Soft 1320Hz roger-beep click
        const osc = ctx.createOscillator();
        const oGain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.setValueAtTime(1320, t0 + 0.02);
        oGain.gain.setValueAtTime(0.025, t0 + 0.02);
        oGain.gain.exponentialRampToValueAtTime(0.0008, t0 + 0.075);
        osc.connect(oGain);
        oGain.connect(ctx.destination);
        osc.start(t0 + 0.02);
        osc.stop(t0 + 0.08);
    }

    /** Authentic TCAS RA dual-tone attention alert */
    playTcasAlert() {
        if (!this._canPlay(1200)) return;
        const ctx = this.ctx;
        const t0 = ctx.currentTime;
        const notes = [
            { freq: 880, start: 0.0, dur: 0.14 },
            { freq: 1175, start: 0.16, dur: 0.18 },
        ];
        for (const n of notes) {
            const osc = ctx.createOscillator();
            const g = ctx.createGain();
            osc.type = 'triangle';
            osc.frequency.setValueAtTime(n.freq, t0 + n.start);
            g.gain.setValueAtTime(0.001, t0 + n.start);
            g.gain.linearRampToValueAtTime(0.075, t0 + n.start + 0.015);
            g.gain.exponentialRampToValueAtTime(0.001, t0 + n.start + n.dur);
            osc.connect(g);
            g.connect(ctx.destination);
            osc.start(t0 + n.start);
            osc.stop(t0 + n.start + n.dur + 0.01);
        }
    }

    /** Urgent MAYDAY 7700 master-warning triple chime */
    playMaydayChime() {
        if (!this._canPlay(1500)) return;
        const ctx = this.ctx;
        const t0 = ctx.currentTime;
        const pulses = [
            { f1: 740, f2: 587, start: 0.0 },
            { f1: 740, f2: 587, start: 0.26 },
            { f1: 740, f2: 587, start: 0.52 },
        ];
        for (const p of pulses) {
            const osc = ctx.createOscillator();
            const g = ctx.createGain();
            osc.type = 'sawtooth';
            const lpf = ctx.createBiquadFilter();
            lpf.type = 'lowpass';
            lpf.frequency.setValueAtTime(1600, t0 + p.start);

            osc.frequency.setValueAtTime(p.f1, t0 + p.start);
            osc.frequency.setValueAtTime(p.f2, t0 + p.start + 0.11);

            g.gain.setValueAtTime(0.001, t0 + p.start);
            g.gain.linearRampToValueAtTime(0.065, t0 + p.start + 0.015);
            g.gain.exponentialRampToValueAtTime(0.001, t0 + p.start + 0.22);

            osc.connect(lpf);
            lpf.connect(g);
            g.connect(ctx.destination);
            osc.start(t0 + p.start);
            osc.stop(t0 + p.start + 0.23);
        }
    }

    /** Twin-tone SELCAL / Tower incoming ATC request chime */
    playTowerRequestChime() {
        if (!this._canPlay(700)) return;
        const ctx = this.ctx;
        const t0 = ctx.currentTime;
        const notes = [
            { freq: 659.25, start: 0.0, dur: 0.14 },
            { freq: 987.77, start: 0.13, dur: 0.22 },
        ];
        for (const n of notes) {
            const osc = ctx.createOscillator();
            const g = ctx.createGain();
            osc.type = 'sine';
            osc.frequency.setValueAtTime(n.freq, t0 + n.start);
            g.gain.setValueAtTime(0.001, t0 + n.start);
            g.gain.linearRampToValueAtTime(0.065, t0 + n.start + 0.012);
            g.gain.exponentialRampToValueAtTime(0.0008, t0 + n.start + n.dur);
            osc.connect(g);
            g.connect(ctx.destination);
            osc.start(t0 + n.start);
            osc.stop(t0 + n.start + n.dur + 0.02);
        }
    }

    destroy() {
        if (this.ctx) {
            try { this.ctx.close(); } catch (_) {}
            this.ctx = null;
        }
    }
}

// ---------------------------------------------------------------------------
// Spherical Geometry & Exact TrajectoryEvaluator (1:1 Port of PHP Engine!)
// ---------------------------------------------------------------------------
function toRad(deg) { return (deg * Math.PI) / 180; }
function toDeg(rad) { return (rad * 180) / Math.PI; }
function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }
function wrapDeg(deg) {
    const w = deg % 360;
    return w < 0 ? w + 360 : w;
}
function smoothstep(t) {
    const x = clamp(t, 0, 1);
    return x * x * (3 - 2 * x);
}
function shortestAngleDelta(fromDeg, toDegVal) {
    const diff = ((toDegVal - fromDeg + 540) % 360) - 180;
    return diff < -180 ? diff + 360 : diff;
}

function haversineKm(lat1Deg, lon1Deg, lat2Deg, lon2Deg) {
    const lat1 = toRad(lat1Deg);
    const lat2 = toRad(lat2Deg);
    const dLat = lat2 - lat1;
    const dLon = toRad(lon2Deg - lon1Deg);
    const h = Math.sin(dLat / 2) ** 2 + Math.cos(lat1) * Math.cos(lat2) * Math.sin(dLon / 2) ** 2;
    return 2 * EARTH_RADIUS_KM * Math.asin(Math.min(1, Math.sqrt(Math.max(0, h))));
}

function slerpPoint(lat1Deg, lon1Deg, lat2Deg, lon2Deg, fraction) {
    const f = clamp(fraction, 0, 1);
    if (f <= 0) return [lon1Deg, lat1Deg];
    if (f >= 1) return [lon2Deg, lat2Deg];

    const p1 = toRad(lat1Deg);
    const l1 = toRad(lon1Deg);
    const p2 = toRad(lat2Deg);
    const l2 = toRad(lon2Deg);

    const ax = Math.cos(p1) * Math.cos(l1);
    const ay = Math.cos(p1) * Math.sin(l1);
    const az = Math.sin(p1);
    const bx = Math.cos(p2) * Math.cos(l2);
    const by = Math.cos(p2) * Math.sin(l2);
    const bz = Math.sin(p2);

    const dot = clamp(ax * bx + ay * by + az * bz, -1, 1);
    const omega = Math.acos(dot);
    if (omega < 1e-6) {
        return [lon1Deg + (lon2Deg - lon1Deg) * f, lat1Deg + (lat2Deg - lat1Deg) * f];
    }

    const sinO = Math.sin(omega);
    const w1 = Math.sin((1 - f) * omega) / sinO;
    const w2 = Math.sin(f * omega) / sinO;

    const x = ax * w1 + bx * w2;
    const y = ay * w1 + by * w2;
    const z = az * w1 + bz * w2;
    const len = Math.max(1e-12, Math.sqrt(x * x + y * y + z * z));

    return [toDeg(Math.atan2(y / len, x / len)), toDeg(Math.asin(clamp(z / len, -1, 1)))];
}

function greatCircleBearing(lat1Deg, lon1Deg, lat2Deg, lon2Deg) {
    const p1 = toRad(lat1Deg);
    const p2 = toRad(lat2Deg);
    const dLon = toRad(lon2Deg - lon1Deg);
    const y = Math.sin(dLon) * Math.cos(p2);
    const x = Math.cos(p1) * Math.sin(p2) - Math.sin(p1) * Math.cos(p2) * Math.cos(dLon);
    return wrapDeg(toDeg(Math.atan2(y, x)));
}

function finalBearing(lat1Deg, lon1Deg, lat2Deg, lon2Deg) {
    return wrapDeg(greatCircleBearing(lat2Deg, lon2Deg, lat1Deg, lon1Deg) + 180);
}

function offsetGeoPointKm(lng, lat, bearingDeg, distanceKm) {
    const ang = distanceKm / EARTH_RADIUS_KM;
    const brng = toRad(bearingDeg);
    const lat1 = toRad(lat);
    const lon1 = toRad(lng);
    const lat2 = Math.asin(Math.sin(lat1) * Math.cos(ang) + Math.cos(lat1) * Math.sin(ang) * Math.cos(brng));
    const lon2 = lon1 + Math.atan2(Math.sin(brng) * Math.sin(ang) * Math.cos(lat1), Math.cos(ang) - Math.sin(lat1) * Math.sin(lat2));
    return [toDeg(lon2), toDeg(lat2)];
}

function buildGeodesicCircleRing(lng, lat, radiusKm, steps = 36) {
    const ring = [];
    for (let i = 0; i <= steps; i++) {
        ring.push(offsetGeoPointKm(lng, lat, (i / steps) * 360, radiusKm));
    }
    return ring;
}

function speedAndDistanceFraction(v0, v1, profile, u) {
    const x = clamp(u, 0, 1);
    if (profile === 'linear') {
        const v = v0 + (v1 - v0) * x;
        const avg = 0.5 * (v0 + v1);
        const f = avg > 1e-6 ? ((v0 * x) + (0.5 * (v1 - v0) * x * x)) / avg : x;
        return [v, clamp(f, 0, 1)];
    }
    if (profile === 'scurve') {
        const s = x * x * (3 - 2 * x);
        const v = v0 + (v1 - v0) * s;
        const avg = 0.5 * (v0 + v1);
        const f = avg > 1e-6 ? ((v0 * x) + ((v1 - v0) * ((x * x * x) - (0.5 * x * x * x * x)))) / avg : x;
        return [v, clamp(f, 0, 1)];
    }
    return [v0, x];
}

function isaAirspeeds(tasKts, altFt) {
    const h = Math.max(0, altFt);
    let tempK;
    let sigma;
    if (h <= 36089) {
        tempK = Math.max(216.65, 288.15 - (0.0019812 * h));
        sigma = Math.pow(tempK / 288.15, 4.25588);
    } else {
        tempK = 216.65;
        sigma = 0.297076 * Math.exp(-0.0000480634 * (h - 36089));
    }
    const soundKts = 38.967854 * Math.sqrt(tempK);
    const iasKts = tasKts * Math.sqrt(Math.max(0.02, sigma));
    const mach = soundKts > 1 ? (tasKts / soundKts) : 0;
    return [iasKts, mach];
}

function isGroundPhase(phase) {
    return [
        'GATE_BOARDING', 'PUSHBACK', 'TAXI_OUT', 'LINEUP_WAIT',
        'TAKEOFF_ROLL', 'FLARE_ROLLOUT', 'TAXI_IN', 'OFFBOARDING',
    ].includes(String(phase || '').toUpperCase());
}

function phaseToLegacyKey(phase) {
    const map = {
        GATE_BOARDING: 'onboarding',
        PUSHBACK: 'pushback',
        TAXI_OUT: 'taxi_out',
        LINEUP_WAIT: 'lineup',
        TAKEOFF_ROLL: 'takeoff',
        SID_CLIMB: 'climb',
        ENROUTE_CRUISE: 'cruise',
        HOLDING: 'holding',
        STAR_APPROACH: 'approach',
        FLARE_ROLLOUT: 'landing',
        TAXI_IN: 'taxi_in',
        OFFBOARDING: 'offboarding',
    };
    return map[String(phase || '').toUpperCase()] || String(phase || 'cruise').toLowerCase();
}

function phaseToPersianLabel(phase, f, altFt) {
    const isCargo = f.flight_mode === 'cargo';
    const isFerry = Boolean(f.is_ferry);
    const depRwy = f.active_runway_dep || f.trajectory?.dep_runway || '';
    const arrRwy = f.active_runway_arr || f.trajectory?.arr_runway || '';
    const gate = f.assigned_gate_code || f.trajectory?.dep_gate || '';
    const flTag = ltrIsolate(`FL${Math.round(altFt / 100)}`);
    const depRwyIso = depRwy ? ltrIsolate(depRwy) : '';
    const arrRwyIso = arrRwy ? ltrIsolate(arrRwy) : '';
    const gateIso = gate ? ltrIsolate(gate) : '';

    switch (String(phase || '').toUpperCase()) {
        case 'GATE_BOARDING':
            if (f.status === 'delayed') return `تأخیر در گیت ${gateIso}`;
            if (isCargo) return `در حال بارگیری محموله (استند ${gateIso || ltrIsolate('C01')})`;
            if (isFerry) return `آماده‌سازی پرواز انتقال خالی (${gateIso})`;
            return `در حال سوارشدن مسافران (گیت ${gateIso || ltrIsolate('P01')})`;
        case 'PUSHBACK':
            return `پوش‌بک از ${isCargo ? 'استند' : 'گیت'} ${gateIso}`;
        case 'TAXI_OUT':
            return `تاکسی به باند ${depRwyIso}`;
        case 'LINEUP_WAIT':
            return `تراز روی باند ${depRwyIso} (انتظار مجوز تیک‌آف)`;
        case 'TAKEOFF_ROLL':
            return `تیک‌آف روی باند ${depRwyIso}`;
        case 'SID_CLIMB':
            return `صعود SID به ${flTag}`;
        case 'HOLDING':
            return `مدار انتظار Holding (${flTag})`;
        case 'STAR_APPROACH':
            return f.is_diverting
                ? `تقرب اضطراری ILS باند ${arrRwyIso} (${ltrIsolate(f.diverted_to_iata || '')})`
                : (f.is_returning ? `بازگشت و تقرب ILS باند ${arrRwyIso}` : `نزول و تقرب ILS باند ${arrRwyIso}`);
        case 'FLARE_ROLLOUT':
            return `فرود و ترمز روی باند ${arrRwyIso}`;
        case 'TAXI_IN':
            return `تاکسی به ${isCargo ? 'پایانه بار' : 'گیت پارکینگ'}`;
        case 'OFFBOARDING':
            if (isCargo) return 'تخلیه محموله باری در پایانه';
            if (isFerry) return 'پایان پرواز انتقال خالی';
            return 'پیاده‌شدن مسافران در گیت';
        default:
            if (f.is_diverting) return `انحراف اضطراری به ${f.diverted_to_iata ? ltrIsolate(f.diverted_to_iata) : 'فرودگاه جایگزین'} • ${flTag}`;
            if (f.is_returning) return `بازگشت به مبدأ • ${flTag}`;
            if (f.tcas_active) return `جداسازی TCAS • ${flTag}`;
            return `پرواز کروز • ${flTag}`;
    }
}

function evaluateHolding(hold, elapsedMs) {
    const fixLng = Number(hold.fix_lng || 0);
    const fixLat = Number(hold.fix_lat || 0);
    const inboundHdg = Number(hold.inbound_hdg || 0);
    const turnDir = Number(hold.turn_dir ?? 1) >= 0 ? 1 : -1;
    const rKm = Math.max(0.8, Number(hold.turn_radius_km || 3.5));
    const legKm = Math.max(2.0, Number(hold.leg_length_km || 7.0));
    const lapMs = Math.max(2000, Number(hold.lap_duration_ms || 24000));

    const elapsed = Math.max(0, elapsedMs);
    const lapFrac = (elapsed % lapMs) / lapMs;
    const perimeter = (2 * legKm) + (2 * Math.PI * rKm);
    const s = lapFrac * perimeter;

    const inRad = toRad(inboundHdg);
    const fx = Math.sin(inRad);
    const fy = Math.cos(inRad);
    const rx = turnDir * Math.cos(inRad);
    const ry = -turnDir * Math.sin(inRad);

    const halfCircle = Math.PI * rKm;
    const rampRad = toRad(15.0);
    let eastKm = 0;
    let northKm = 0;
    let hdg = inboundHdg;
    let bank = 0;

    if (s < halfCircle) {
        const theta = s / rKm;
        eastKm = (rKm * rx) + rKm * (Math.sin(theta) * fx - Math.cos(theta) * rx);
        northKm = (rKm * ry) + rKm * (Math.sin(theta) * fy - Math.cos(theta) * ry);
        hdg = wrapDeg(inboundHdg + (turnDir * toDeg(theta)));
        const rampIn = smoothstep(clamp(theta / rampRad, 0, 1));
        const rampOut = smoothstep(clamp((Math.PI - theta) / rampRad, 0, 1));
        bank = turnDir * 25.0 * Math.min(rampIn, rampOut);
    } else if (s < halfCircle + legKm) {
        const d = s - halfCircle;
        eastKm = (-d * fx) + (2 * rKm * rx);
        northKm = (-d * fy) + (2 * rKm * ry);
        hdg = wrapDeg(inboundHdg + 180);
        bank = 0;
    } else if (s < (2 * halfCircle) + legKm) {
        const theta = (s - halfCircle - legKm) / rKm;
        const c2x = (-legKm * fx) + (rKm * rx);
        const c2y = (-legKm * fy) + (rKm * ry);
        eastKm = c2x + rKm * (-Math.sin(theta) * fx + Math.cos(theta) * rx);
        northKm = c2y + rKm * (-Math.sin(theta) * fy + Math.cos(theta) * ry);
        hdg = wrapDeg(inboundHdg + 180 + (turnDir * toDeg(theta)));
        const rampIn = smoothstep(clamp(theta / rampRad, 0, 1));
        const rampOut = smoothstep(clamp((Math.PI - theta) / rampRad, 0, 1));
        bank = turnDir * 25.0 * Math.min(rampIn, rampOut);
    } else {
        const d = s - ((2 * halfCircle) + legKm);
        eastKm = (-legKm + d) * fx;
        northKm = (-legKm + d) * fy;
        hdg = wrapDeg(inboundHdg);
        bank = 0;
    }

    const lat = fixLat + (northKm / 111.32);
    const cosLat = Math.max(0.15, Math.cos(toRad(fixLat)));
    const lng = fixLng + (eastKm / (111.32 * cosLat));
    return { lng, lat, heading_deg: hdg, bank_deg: bank };
}

function sampleHoldingRacetrackCoords(hold, steps = 48) {
    const lapMs = Math.max(2000, Number(hold.lap_duration_ms || 24000));
    const coords = [];
    for (let i = 0; i <= steps; i++) {
        const pt = evaluateHolding(hold, (i / steps) * lapMs);
        coords.push([pt.lng, pt.lat]);
    }
    return coords;
}

function evaluatePolylineSegment(points, cumPtsIn, targetKm, segLenKmIn, seg, u, gsKts, isGround, maxBank) {
    const n = points ? points.length : 0;
    if (n === 0) {
        return { lng: 0, lat: 0, heading_deg: Number(seg.heading_start || 0), bank_deg: 0 };
    }
    if (n === 1 || segLenKmIn < 1e-6) {
        const hStart = Number(seg.heading_start || 0);
        const hEnd = Number(seg.heading_end ?? hStart);
        return {
            lng: Number(points[0][0]),
            lat: Number(points[0][1]),
            heading_deg: wrapDeg(hStart + shortestAngleDelta(hStart, hEnd) * smoothstep(u)),
            bank_deg: 0,
        };
    }

    let cumPts = cumPtsIn;
    if (!Array.isArray(cumPts) || cumPts.length !== n) {
        cumPts = [0];
        let acc = 0;
        for (let k = 0; k < n - 1; k++) {
            acc += haversineKm(points[k][1], points[k][0], points[k + 1][1], points[k + 1][0]);
            cumPts.push(acc);
        }
    }

    const totalLen = Number(cumPts[n - 1] || 0);
    const d = clamp(targetKm, 0, totalLen);

    let lo = 0;
    let hi = n - 2;
    while (lo < hi) {
        const mid = (lo + hi) >> 1;
        if (cumPts[mid + 1] < d) lo = mid + 1;
        else hi = mid;
    }
    const i = lo;
    const d0 = Number(cumPts[i]);
    const d1 = Number(cumPts[i + 1]);
    const legLen = Math.max(1e-6, d1 - d0);
    const alpha = clamp((d - d0) / legLen, 0, 1);

    const pA = points[i];
    const pB = points[i + 1];
    const [lng, lat] = slerpPoint(pA[1], pA[0], pB[1], pB[0], alpha);

    // Pushback: 2-stage J-curve (hold gate heading straight back for 55%, then curved tail swing 45% to taxi heading)
    if (seg.reverse_heading) {
        const hStart = Number(seg.heading_start || 0);
        const hEnd = Number(seg.heading_end ?? hStart);
        const straightFrac = clamp(Number(seg.pushback_straight_frac ?? 0.55), 0, 0.9);
        let hdg;
        if (u <= straightFrac) {
            hdg = wrapDeg(hStart);
        } else {
            const tSwing = (u - straightFrac) / Math.max(0.01, 1 - straightFrac);
            hdg = wrapDeg(hStart + shortestAngleDelta(hStart, hEnd) * smoothstep(tSwing));
        }
        return { lng, lat, heading_deg: hdg, bank_deg: 0 };
    }

    // Exact analytical geodesic tangent bearing on current sub-leg (1:1 mirror of PHP TrajectoryEvaluator!)
    const hStartLeg = greatCircleBearing(pA[1], pA[0], pB[1], pB[0]);
    const hEndLeg = finalBearing(pA[1], pA[0], pB[1], pB[0]);
    let geoTangent;
    if (legLen < 5.0) {
        geoTangent = wrapDeg(hStartLeg + shortestAngleDelta(hStartLeg, hEndLeg) * alpha);
    } else if (alpha <= 0.005) {
        geoTangent = hStartLeg;
    } else if (alpha >= 0.995) {
        geoTangent = hEndLeg;
    } else {
        geoTangent = greatCircleBearing(lat, lng, pB[1], pB[0]);
    }

    let turnAtA = 0;
    let vHdgA = hStartLeg;
    if (i > 0) {
        const pPrev = points[i - 1];
        const prevEndHdg = finalBearing(pPrev[1], pPrev[0], pA[1], pA[0]);
        turnAtA = shortestAngleDelta(prevEndHdg, hStartLeg);
        vHdgA = wrapDeg(prevEndHdg + 0.5 * turnAtA);
    } else if (seg.heading_start !== undefined && seg.heading_start !== null) {
        const segHStart = wrapDeg(Number(seg.heading_start));
        const diffStart = shortestAngleDelta(segHStart, hStartLeg);
        if (Math.abs(diffStart) <= 75.0) {
            vHdgA = segHStart;
            turnAtA = diffStart;
        }
    }

    let turnAtB = 0;
    let vHdgB = hEndLeg;
    if (i < n - 2) {
        const pNext = points[i + 2];
        const nextStartHdg = greatCircleBearing(pB[1], pB[0], pNext[1], pNext[0]);
        turnAtB = shortestAngleDelta(hEndLeg, nextStartHdg);
        vHdgB = wrapDeg(hEndLeg + 0.5 * turnAtB);
    } else if (seg.heading_end !== undefined && seg.heading_end !== null) {
        const segHEnd = wrapDeg(Number(seg.heading_end));
        const diffEnd = shortestAngleDelta(hEndLeg, segHEnd);
        if (Math.abs(diffEnd) <= 75.0) {
            vHdgB = segHEnd;
            turnAtB = diffEnd;
        }
    }

    // Identical corner-blending and arc-chord rule to PHP TrajectoryEvaluator!
    const maxArcChordKm = isGround ? 0.025 : 2.5;
    const isSmoothArc = (legLen <= maxArcChordKm)
        && (Math.abs(turnAtA) <= 18.0)
        && (Math.abs(turnAtB) <= 18.0)
        && ((Math.abs(turnAtA) > 0.4) || (Math.abs(turnAtB) > 0.4));

    const deltaLegHdg = shortestAngleDelta(vHdgA, vHdgB);
    let hdg;
    let curvature = 0;

    if (isSmoothArc) {
        hdg = wrapDeg(vHdgA + deltaLegHdg * alpha);
        curvature = toRad(deltaLegHdg) / Math.max(10.0, legLen * 1000.0);
        const entryStraight = (i === 0 || Math.abs(turnAtA) < 1.2);
        const exitStraight = (i === n - 2 || Math.abs(turnAtB) < 1.2);
        if (entryStraight && exitStraight) {
            curvature *= Math.sin(Math.PI * alpha);
        } else if (entryStraight) {
            curvature *= Math.sin(Math.PI * 0.5 * alpha);
        } else if (exitStraight) {
            curvature *= Math.cos(Math.PI * 0.5 * alpha);
        }
    } else {
        const blendKm = Math.min(legLen * 0.35, isGround ? 0.035 : 4.0);
        const localD = alpha * legLen;
        const deltaStart = shortestAngleDelta(vHdgA, hStartLeg);
        const deltaEnd = shortestAngleDelta(hEndLeg, vHdgB);

        if (blendKm > 1e-5 && Math.abs(deltaStart) > 0.05 && localD < blendKm) {
            const t = localD / blendKm;
            const w = Math.sin(Math.PI * 0.5 * t);
            hdg = wrapDeg(vHdgA + shortestAngleDelta(vHdgA, geoTangent) * w);
            curvature = (toRad(deltaStart) * (Math.PI * 0.5) * Math.cos(Math.PI * 0.5 * t)) / (blendKm * 1000.0);
        } else if (blendKm > 1e-5 && Math.abs(deltaEnd) > 0.05 && (legLen - localD) < blendKm) {
            const t = (legLen - localD) / blendKm;
            const w = Math.sin(Math.PI * 0.5 * t);
            hdg = wrapDeg(vHdgB + shortestAngleDelta(vHdgB, geoTangent) * w);
            curvature = (toRad(deltaEnd) * (Math.PI * 0.5) * Math.cos(Math.PI * 0.5 * t)) / (blendKm * 1000.0);
        } else {
            hdg = geoTangent;
            curvature = 0;
        }
    }

    let bankDeg = 0;
    if (!isGround && Math.abs(curvature) > 1e-8 && gsKts > 40) {
        const vMs = gsKts * KTS_TO_MS;
        const tanPhi = (vMs * vMs * curvature) / GRAVITY_MS2;
        bankDeg = clamp(toDeg(Math.atan(tanPhi)), -maxBank, maxBank);
    }

    return { lng, lat, heading_deg: hdg, bank_deg: bankDeg };
}

/**
 * Exact 1:1 JS port of App\Services\TrajectoryEvaluator::evaluateTrajectory()
 */
function evaluateTrajectoryJS(traj, nowMs, tcasAltOffsetFt = 0) {
    const segments = traj?.segments || [];
    const segCount = segments.length;
    if (segCount === 0) return null;

    const timeScale = Math.max(0.01, Number(traj.time_scale || 60));
    const totalDistKm = Math.max(0.001, Number(traj.total_distance_km || 1));
    const maxBank = Number(traj.max_bank_deg || 25);

    let segIdx = segCount - 1;
    if (nowMs <= Number(segments[0].start_ms || 0)) {
        segIdx = 0;
    } else {
        for (let i = 0; i < segCount; i++) {
            const sEnd = Number(segments[i].end_ms ?? segments[i].start_ms ?? 0);
            if (nowMs <= sEnd || i === segCount - 1) {
                segIdx = i;
                break;
            }
        }
    }

    const seg = segments[segIdx];
    const sStart = Number(seg.start_ms || 0);
    const sEnd = Math.max(sStart + 1, Number(seg.end_ms ?? (sStart + 1)));
    const durRealMs = sEnd - sStart;
    const u = clamp((nowMs - sStart) / durRealMs, 0, 1);

    const phase = String(seg.phase || 'ENROUTE_CRUISE');
    const kind = String(seg.kind || 'geodesic');
    const v0 = Number(seg.v_start_kts || 0);
    const v1 = Number(seg.v_end_kts ?? v0);
    const profile = String(seg.accel_profile || 'constant');
    const alt0 = Number(seg.start_alt_ft || 0);
    const alt1 = Number(seg.end_alt_ft ?? alt0);
    const altProfile = String(seg.alt_profile || 'linear');
    const w0 = seg.wind_start_kts !== undefined && seg.wind_start_kts !== null
        ? Number(seg.wind_start_kts)
        : Number(seg.wind_kts ?? traj.wind_component_kts ?? 0);
    const w1 = seg.wind_end_kts !== undefined && seg.wind_end_kts !== null ? Number(seg.wind_end_kts) : w0;
    const windKts = w0 + (w1 - w0) * u;
    const segLenKm = Math.max(0, Number(seg.length_km || 0));
    const cumStartKm = Math.max(0, Number(seg.cum_dist_start_km || 0));

    let [gsKts, distFrac] = speedAndDistanceFraction(v0, v1, profile, u);

    const durGameMin = Math.max(0.001, (durRealMs / 1000) * timeScale / 60);
    const dAlt = alt1 - alt0;
    let altFt;
    let vsFpm;
    if (altProfile === 'takeoff_rotation') {
        if (u < 0.85) {
            altFt = alt0;
            vsFpm = 0;
        } else {
            const tRot = (u - 0.85) / 0.15;
            altFt = alt0 + dAlt * (tRot * tRot);
            vsFpm = (dAlt * (2 * tRot / 0.15)) / durGameMin;
        }
    } else if (altProfile === 'ils_flare') {
        const flareStart = 0.94;
        const linearSpan = flareStart + 0.55 * (1 - flareStart);
        const rate = dAlt / Math.max(0.001, linearSpan);
        if (u <= flareStart) {
            altFt = alt0 + rate * u;
            vsFpm = rate / durGameMin;
        } else {
            const tF = (u - flareStart) / (1 - flareStart);
            const integral = (tF - 0.45 * tF * tF) * (1 - flareStart);
            altFt = alt0 + rate * (flareStart + integral);
            vsFpm = (rate * (1 - 0.90 * tF)) / durGameMin;
        }
    } else if (altProfile === 'hermite') {
        const m0Raw = seg.vs_start_fpm !== undefined && seg.vs_start_fpm !== null ? Number(seg.vs_start_fpm) * durGameMin : dAlt;
        const m1Raw = seg.vs_end_fpm !== undefined && seg.vs_end_fpm !== null ? Number(seg.vs_end_fpm) * durGameMin : dAlt;
        if (Math.abs(dAlt) < 1e-3) {
            altFt = alt0;
            vsFpm = 0;
        } else {
            const sign = dAlt > 0 ? 1 : -1;
            const maxSlope = 2.4 * Math.abs(dAlt);
            const m0 = sign * clamp(m0Raw * sign, 0, maxSlope);
            const m1 = sign * clamp(m1Raw * sign, 0, maxSlope);
            const u2 = u * u;
            const u3 = u2 * u;
            const h00 = (2 * u3) - (3 * u2) + 1;
            const h10 = u3 - (2 * u2) + u;
            const h01 = (-2 * u3) + (3 * u2);
            const h11 = u3 - u2;
            altFt = (h00 * alt0) + (h10 * m0) + (h01 * alt1) + (h11 * m1);
            const dh00 = (6 * u2) - (6 * u);
            const dh10 = (3 * u2) - (4 * u) + 1;
            const dh01 = (-6 * u2) + (6 * u);
            const dh11 = (3 * u2) - (2 * u);
            vsFpm = ((dh00 * alt0) + (dh10 * m0) + (dh01 * alt1) + (dh11 * m1)) / durGameMin;
        }
    } else if (altProfile === 'scurve') {
        const sAlt = u * u * (3 - 2 * u);
        altFt = alt0 + dAlt * sAlt;
        vsFpm = (dAlt * (6 * u * (1 - u))) / durGameMin;
    } else {
        altFt = alt0 + dAlt * u;
        vsFpm = dAlt / durGameMin;
    }

    const ground = isGroundPhase(phase);
    if (!ground && tcasAltOffsetFt !== 0) {
        altFt = Math.max(1500, altFt + tcasAltOffsetFt);
    }

    let lng = 0;
    let lat = 0;
    let headingDeg = Number(seg.heading_start || 0);
    let bankDeg = 0;
    let segFlownKm = segLenKm * distFrac;

    if (kind === 'stationary') {
        const pt = seg.points?.[0] || [0, 0];
        lng = Number(pt[0]);
        lat = Number(pt[1]);
        const hStart = Number(seg.heading_start || 0);
        const hEnd = Number(seg.heading_end ?? hStart);
        headingDeg = wrapDeg(hStart + shortestAngleDelta(hStart, hEnd) * smoothstep(u));
        gsKts = 0;
        vsFpm = 0;
        bankDeg = 0;
        segFlownKm = 0;
    } else if (kind === 'holding' && seg.hold) {
        const hRes = evaluateHolding(seg.hold, nowMs - sStart);
        lng = hRes.lng;
        lat = hRes.lat;
        headingDeg = hRes.heading_deg;
        bankDeg = hRes.bank_deg;
        segFlownKm = segLenKm * u;
    } else {
        const pRes = evaluatePolylineSegment(seg.points, seg.cum_pts_km, segFlownKm, segLenKm, seg, u, gsKts, ground, maxBank);
        lng = pRes.lng;
        lat = pRes.lat;
        headingDeg = pRes.heading_deg;
        bankDeg = pRes.bank_deg;
    }

    let tasKts;
    let iasKts;
    let mach;
    if (ground) {
        tasKts = gsKts;
        iasKts = gsKts;
        mach = 0;
        bankDeg = 0;
    } else {
        tasKts = Math.max(55, gsKts - windKts);
        [iasKts, mach] = isaAirspeeds(tasKts, altFt);
    }

    const flownKm = cumStartKm + segFlownKm;
    const remainingKm = Math.max(0, totalDistKm - flownKm);
    const trajStartMs = Number(traj.start_ms ?? segments[0].start_ms ?? sStart);
    const trajEndMs = Math.max(trajStartMs + 1, Number(traj.end_ms ?? segments[segCount - 1].end_ms ?? sEnd));
    const progress = totalDistKm > 0.5
        ? clamp(flownKm / totalDistKm, 0, 1)
        : clamp((nowMs - trajStartMs) / (trajEndMs - trajStartMs), 0, 1);

    return {
        lat,
        lng,
        heading_deg: wrapDeg(headingDeg),
        alt_ft: Math.max(0, Math.round(altFt)),
        vs_fpm: Math.round(clamp(vsFpm, -6000, 6000)),
        gs_kts: Math.max(0, Math.round(gsKts)),
        ias_kts: Math.max(0, Math.round(iasKts)),
        tas_kts: Math.max(0, Math.round(tasKts)),
        mach: Math.round(Math.max(0, mach) * 1000) / 1000,
        bank_deg: Math.round(clamp(bankDeg, -maxBank, maxBank) * 10) / 10,
        phase,
        phase_key: phaseToLegacyKey(phase),
        progress,
        flown_km: Math.round(flownKm * 100) / 100,
        remaining_km: Math.round(remainingKm * 100) / 100,
        segment_index: segIdx,
        seg_dist_km: Math.round(segFlownKm * 10000) / 10000,
        wind_kts: Math.round(windKts * 10) / 10,
        on_ground: ground,
        is_airborne: !ground,
    };
}

/**
 * Legacy fallback evaluator (when flight.trajectory is null) using exact analytical tangents.
 */
function evaluateLegacyFlightJS(f, nowMs) {
    const waypoints = (Array.isArray(f.waypoints) && f.waypoints.length >= 2)
        ? f.waypoints
        : [[f.origin.lng, f.origin.lat], [f.destination.lng, f.destination.lat]];

    const depMs = Number(f.departed_at_ms || nowMs);
    const landMs = Math.max(depMs + 1000, Number(f.landed_at_ms || depMs + 60000));
    let progress = clamp((nowMs - depMs) / Math.max(1, landMs - depMs), 0, 1);
    if (f.status === 'boarding' || f.status === 'delayed') progress = 0;
    else if (f.status === 'offboarding' || f.status === 'landed') progress = 1;

    const cum = [0];
    let totalKm = 0;
    for (let i = 0; i < waypoints.length - 1; i++) {
        totalKm += haversineKm(waypoints[i][1], waypoints[i][0], waypoints[i + 1][1], waypoints[i + 1][0]);
        cum.push(totalKm);
    }

    const flownKm = totalKm * progress;
    const remainingKm = Math.max(0, totalKm - flownKm);
    const cruiseAlt = Number(f.cleared_cruise_alt_ft || f.cruise_alt_ft || 36000);
    const cruiseKts = Number(f.speed_kts || 440);
    const windKts = Number(f.wind_component_kts || 0);
    const ground = f.status === 'boarding' || f.status === 'delayed' || f.status === 'offboarding';
    const line = evaluatePolylineSegment(waypoints, cum, flownKm, Math.max(0.001, totalKm), { heading_start: f.bearing || 0 }, progress, cruiseKts, ground, 25);

    let phase = 'ENROUTE_CRUISE';
    let altFt = cruiseAlt + Number(f.tcas_altitude_offset_ft || 0);
    let gsKts = Math.max(110, cruiseKts + windKts);
    let vsFpm = 0;

    if (f.status === 'boarding' || f.status === 'delayed') {
        phase = 'GATE_BOARDING';
        altFt = 0;
        gsKts = 0;
    } else if (f.status === 'offboarding' || f.status === 'landed') {
        phase = 'OFFBOARDING';
        altFt = 0;
        gsKts = 0;
    } else if (progress < 0.14) {
        const c = progress / 0.14;
        phase = 'SID_CLIMB';
        altFt = cruiseAlt * smoothstep(c);
        gsKts = 160 + (cruiseKts - 160) * smoothstep(c);
        vsFpm = 2100;
    } else if (progress > 0.86) {
        const d = (progress - 0.86) / 0.14;
        phase = 'STAR_APPROACH';
        altFt = cruiseAlt * (1 - smoothstep(d));
        gsKts = cruiseKts + (145 - cruiseKts) * smoothstep(d);
        vsFpm = -1750;
    }

    const tasKts = ground ? 0 : Math.max(60, gsKts - windKts);
    const [iasKts, mach] = ground ? [0, 0] : isaAirspeeds(tasKts, altFt);

    return {
        lat: line.lat,
        lng: line.lng,
        heading_deg: wrapDeg(line.heading_deg),
        alt_ft: Math.max(0, Math.round(altFt)),
        vs_fpm: Math.round(vsFpm),
        gs_kts: Math.max(0, Math.round(gsKts)),
        ias_kts: Math.max(0, Math.round(iasKts)),
        tas_kts: Math.max(0, Math.round(tasKts)),
        mach: Math.round(Math.max(0, mach) * 1000) / 1000,
        bank_deg: Math.round(line.bank_deg * 10) / 10,
        phase,
        phase_key: phaseToLegacyKey(phase),
        progress,
        flown_km: Math.round(flownKm * 100) / 100,
        remaining_km: Math.round(remainingKm * 100) / 100,
        segment_index: 0,
        seg_dist_km: Math.round(flownKm * 10000) / 10000,
        wind_kts: Math.round(windKts * 10) / 10,
        on_ground: ground,
        is_airborne: !ground,
    };
}

// ---------------------------------------------------------------------------
// Cached Segment-Indexed Curved Route Geometry Builder (per flight.id + route_version!)
// - Slices strictly by (segIdx, segDistKm): ZERO +68km HOLDING line spike!
// - Never drops seg[k+1].points[0] across segment gaps!
// - Separates ground taxiway lines (zoom >= 12) from airborne routes!
// - Slerps every leg > 30 km smoothly along Great Circles!
// ---------------------------------------------------------------------------
function buildCachedFlightRouteGeometry(f) {
    const traj = f.trajectory;
    const segGeoms = [];
    const holdingLoops = [];

    if (traj && Array.isArray(traj.segments) && traj.segments.length > 0) {
        for (const seg of traj.segments) {
            if (seg.kind === 'stationary') {
                segGeoms.push(null);
                continue;
            }
            if (seg.kind === 'holding' && seg.hold) {
                holdingLoops.push(sampleHoldingRacetrackCoords(seg.hold, 48));
                segGeoms.push(null);
                continue;
            }
            const pts = seg.points || [];
            if (pts.length < 2) {
                segGeoms.push(null);
                continue;
            }

            const coords = [];
            for (let i = 0; i < pts.length - 1; i++) {
                const a = pts[i];
                const b = pts[i + 1];
                const legKm = haversineKm(a[1], a[0], b[1], b[0]);
                const subSteps = legKm > 30.0 ? Math.min(48, Math.max(2, Math.ceil(legKm / 30.0))) : 1;
                for (let s = 0; s <= subSteps; s++) {
                    if (s === 0 && i > 0) continue;
                    const pt = subSteps === 1 ? (s === 0 ? a : b) : slerpPoint(a[1], a[0], b[1], b[0], s / subSteps);
                    coords.push(pt);
                }
            }

            const cumKm = [0];
            let totalKm = 0;
            for (let i = 0; i < coords.length - 1; i++) {
                totalKm += haversineKm(coords[i][1], coords[i][0], coords[i + 1][1], coords[i + 1][0]);
                cumKm.push(totalKm);
            }

            segGeoms.push({
                isGround: isGroundPhase(seg.phase),
                coords,
                cumKm,
                totalKm,
            });
        }
    } else {
        const wps = (Array.isArray(f.waypoints) && f.waypoints.length >= 2)
            ? f.waypoints
            : [[f.origin.lng, f.origin.lat], [f.destination.lng, f.destination.lat]];
        const coords = [];
        for (let i = 0; i < wps.length - 1; i++) {
            const a = wps[i];
            const b = wps[i + 1];
            const legKm = haversineKm(a[1], a[0], b[1], b[0]);
            const subSteps = legKm > 30.0 ? Math.min(48, Math.max(2, Math.ceil(legKm / 30.0))) : 1;
            for (let s = 0; s <= subSteps; s++) {
                if (s === 0 && i > 0) continue;
                coords.push(subSteps === 1 ? (s === 0 ? a : b) : slerpPoint(a[1], a[0], b[1], b[0], s / subSteps));
            }
        }
        const cumKm = [0];
        let totalKm = 0;
        for (let i = 0; i < coords.length - 1; i++) {
            totalKm += haversineKm(coords[i][1], coords[i][0], coords[i + 1][1], coords[i + 1][0]);
            cumKm.push(totalKm);
        }
        segGeoms.push({ isGround: false, coords, cumKm, totalKm });
    }

    return {
        segGeoms,
        holdingLoops,
        flownHistory: Array.isArray(f.flown_history) ? f.flown_history : [],
    };
}

function appendCoordsToLines(lines, segCoords) {
    if (!segCoords || segCoords.length < 2) return;
    if (lines.length > 0) {
        const prev = lines[lines.length - 1];
        const lastPt = prev[prev.length - 1];
        const firstPt = segCoords[0];
        const gapKm = haversineKm(lastPt[1], lastPt[0], firstPt[1], firstPt[0]);
        if (gapKm <= 0.005) {
            for (let j = 1; j < segCoords.length; j++) prev.push(segCoords[j]);
            return;
        }
    }
    // Preserve segCoords[0] across any gap > 5m (NEVER drop segment start points!)
    lines.push(segCoords.slice());
}

function sliceCachedRouteAtSegment(cached, segIdx, segDistKm, livePos) {
    const flownAir = [];
    const upcomingAir = [];
    const flownGround = [];
    const upcomingGround = [];

    const segGeoms = cached.segGeoms || [];
    for (let k = 0; k < segGeoms.length; k++) {
        const sg = segGeoms[k];
        if (!sg || sg.coords.length < 2) continue;

        const targetFlown = sg.isGround ? flownGround : flownAir;
        const targetUp = sg.isGround ? upcomingGround : upcomingAir;

        if (k < segIdx) {
            appendCoordsToLines(targetFlown, sg.coords);
        } else if (k > segIdx) {
            appendCoordsToLines(targetUp, sg.coords);
        } else {
            const relKm = clamp(segDistKm, 0, sg.totalKm);
            if (relKm <= 0.001) {
                appendCoordsToLines(targetUp, sg.coords);
            } else if (relKm >= sg.totalKm - 0.001) {
                appendCoordsToLines(targetFlown, sg.coords);
            } else {
                const fPts = [];
                const uPts = [];
                const n = sg.coords.length;
                for (let i = 0; i < n; i++) {
                    if (sg.cumKm[i] <= relKm) {
                        fPts.push(sg.coords[i]);
                    } else {
                        if (fPts.length > 0) fPts.push(livePos);
                        uPts.push(livePos);
                        for (let j = i; j < n; j++) uPts.push(sg.coords[j]);
                        break;
                    }
                }
                appendCoordsToLines(targetFlown, fPts);
                appendCoordsToLines(targetUp, uPts);
            }
        }
    }

    return { flownAir, upcomingAir, flownGround, upcomingGround };
}

function ringsToMultiPolygonFeature(rings, properties) {
    const valid = (rings || []).filter((r) => Array.isArray(r) && r.length >= 4);
    if (valid.length === 0) return null;
    return {
        type: 'Feature',
        geometry: {
            type: 'MultiPolygon',
            coordinates: valid.map((r) => [r]),
        },
        properties,
    };
}

function buildDirectGreatCircle(origin, dest, steps = 36) {
    const coords = [];
    for (let i = 0; i <= steps; i++) {
        coords.push(slerpPoint(origin.lat, origin.lng, dest.lat, dest.lng, i / steps));
    }
    return coords;
}

function createAircraftImageBitmap(iconClass, tier, themeKey = 'dark') {
    return new Promise((resolve) => {
        const palette = getTierPalette(themeKey);
        const color = palette[tier] || palette.rival;
        const stroke = palette.stroke || '#020617';
        const strokeWidth = themeKey === 'light' ? '3.2' : '2.5';
        const shape = SVG_SHAPES[iconClass] || SVG_SHAPES.narrowbody;
        const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">
            <g fill="${color}" stroke="${stroke}" stroke-width="${strokeWidth}" stroke-linejoin="round">${shape}</g>
        </svg>`;

        const img = new Image(40, 40);
        img.onload = () => {
            const canvas = document.createElement('canvas');
            canvas.width = 48;
            canvas.height = 48;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(img, 4, 4, 40, 40);
            resolve(ctx.getImageData(0, 0, 48, 48));
        };
        img.onerror = () => resolve(null);
        img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
    });
}

function createWindArrowBitmap(themeKey = 'dark') {
    return new Promise((resolve) => {
        const fill = themeKey === 'light' ? '#0284C7' : '#38BDF8';
        const stroke = themeKey === 'light' ? '#FFFFFF' : '#020617';
        const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 32 32">
            <path d="M16 4 L21 15 L17.5 13.5 L17.5 28 L14.5 28 L14.5 13.5 L11 15 Z" fill="${fill}" stroke="${stroke}" stroke-width="1.8" stroke-linejoin="round"/>
        </svg>`;
        const img = new Image(28, 28);
        img.onload = () => {
            const canvas = document.createElement('canvas');
            canvas.width = 32;
            canvas.height = 32;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(img, 2, 2, 28, 28);
            resolve(ctx.getImageData(0, 0, 32, 32));
        };
        img.onerror = () => resolve(null);
        img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
    });
}

function buildMapStyle(themeKey) {
    const cfg = BASEMAPS[themeKey] || BASEMAPS.dark;
    const sources = {
        basemap: {
            type: 'raster',
            tiles: cfg.baseTiles,
            tileSize: 256,
            attribution: cfg.attribution,
        },
    };
    const layers = [
        {
            id: 'basemap-layer',
            type: 'raster',
            source: 'basemap',
            minzoom: 0,
            maxzoom: 19,
        },
    ];

    if (cfg.labelTiles) {
        sources.basemapLabels = {
            type: 'raster',
            tiles: cfg.labelTiles,
            tileSize: 256,
        };
        layers.push({
            id: 'basemap-labels-layer',
            type: 'raster',
            source: 'basemapLabels',
            minzoom: 0,
            maxzoom: 19,
        });
    }

    return { version: 8, sources, layers };
}

export function initFlightRadarMap(options) {
    const {
        containerId,
        matchId,
        airlineId,
        snapshotUrl,
        initialSnapshot,
        initialTheme,
        onStateUpdate,
        onFlightsListUpdate,
        onSelectFlight,
        onSelectAirport,
        onConnectionError,
    } = options;

    const container = document.getElementById(containerId);
    if (!container) return null;

    if (window.__fr24ActiveRadar) {
        try { window.__fr24ActiveRadar.destroy(); } catch (_) {}
        window.__fr24ActiveRadar = null;
    }
    container.innerHTML = '';

    const audio = new RadarAudioEngine();

    let currentTheme = BASEMAPS[initialTheme] ? initialTheme : 'dark';
    let filterMode = 'all'; // all | own | ally | charter | cargo | passenger | alerts
    let showAllRoutes = true;
    let showNoFlyZones = true;
    let showNotams = true;
    let showDiversions = true;
    let showStorms = true;
    let showWind = true;
    let searchQuery = '';
    let selectedFlightId = null;
    let followFlight = false;

    let snapshot = initialSnapshot || {
        airports: [],
        diversion_airports: [],
        flights: [],
        no_fly_zones: [],
        active_notams: [],
        rival_airspace_polygons: {},
        recent_crashes: [],
        recent_atc: [],
        pending_atc_requests: [],
        active_storms: [],
        metars: {},
        server_now_ms: Date.now(),
        speed_multiplier: 1.0,
        effective_time_scale: 60.0,
    };
    let snapshotFetchedAtMs = Date.now();
    let serverOffsetMs = (snapshot.server_now_ms || Date.now()) - Date.now();
    let hasClockSync = typeof snapshot.server_now_ms === 'number';

    function currentRadarNowMs() {
        return snapshot.is_paused
            ? (snapshot.server_now_ms || Date.now())
            : (Date.now() + serverOffsetMs);
    }

    // Static geometry cache (20 hub runway/taxiway graphs & 77 diversion airports) for compact 10s polls
    const cachedAirportRunways = new Map();
    let cachedDiversionAirports = [];

    function hydrateStaticCache(data) {
        if (!data) return;
        for (const ap of (data.airports || [])) {
            if (ap && ap.id && ap.runway) {
                cachedAirportRunways.set(ap.id, ap.runway);
            }
        }
        if (Array.isArray(data.diversion_airports) && data.diversion_airports.length > 0) {
            cachedDiversionAirports = data.diversion_airports.map((d) => ({ ...d }));
        }
    }

    hydrateStaticCache(snapshot);

    // Cached curved route geometry per (flight.id, route_version) & per-flight visual heading smoother
    const routeGeomCache = new Map();
    const displayHeadingMap = new Map();
    let trailDirty = true;

    // Critically-damped camera follow state (NO overlapping easeTo!)
    const camState = { initialized: false, lng: 44.0, lat: 34.0, vLng: 0, vLat: 0 };

    // Audio & Event dedup sets (seeded from initialSnapshot so load stays quiet!)
    const seenAtcIds = new Set((snapshot.recent_atc || []).map((t) => t.id));
    const seenAtcReqIds = new Set((snapshot.pending_atc_requests || []).map((r) => r.id));
    const seenEmergencyKeys = new Set(
        (snapshot.flights || [])
            .filter((f) => f.emergency_type)
            .map((f) => `${f.id}:${f.emergency_type}`)
    );
    const seenTcasIds = new Set(
        (snapshot.flights || []).filter((f) => f.tcas_active).map((f) => f.id)
    );

    let rafId = null;
    let resizeRafId = null;
    let styleEpoch = 0;
    let pollTimer = null;
    let echoMatchChannel = null;
    let echoAirlineChannel = null;
    let resizeObserver = null;
    let isDestroyed = false;

    const map = new maplibregl.Map({
        container,
        style: buildMapStyle(currentTheme),
        center: [44.0, 34.0],
        zoom: window.innerWidth < 640 ? 1.8 : 2.6,
        minZoom: 1.4,
        maxZoom: 16.5,
        attributionControl: false,
    });

    map.addControl(new maplibregl.NavigationControl({ showCompass: true }), 'top-right');

    // Release camera follow cleanly if user manually pans the map and sync Alpine Follow button
    map.on('dragstart', () => {
        if (followFlight) {
            followFlight = false;
            camState.initialized = false;
            window.dispatchEvent(new CustomEvent('radar-follow-changed', { detail: { follow: false } }));
        }
    });

    const scheduleMapResize = () => {
        if (isDestroyed) return;
        if (resizeRafId) cancelAnimationFrame(resizeRafId);
        resizeRafId = requestAnimationFrame(() => {
            resizeRafId = null;
            if (!isDestroyed) {
                try { map.resize(); } catch (_) {}
            }
        });
    };

    if (typeof ResizeObserver !== 'undefined') {
        resizeObserver = new ResizeObserver(scheduleMapResize);
        resizeObserver.observe(container);
    }
    window.addEventListener('resize', scheduleMapResize, { passive: true });
    window.addEventListener('orientationchange', scheduleMapResize, { passive: true });

    async function registerSprites(forceReload = false, themeKey = currentTheme, expectedEpoch = styleEpoch) {
        const iconClasses = Object.keys(SVG_SHAPES);
        const tiers = ['own', 'ally', 'rival', 'charter', 'ferry', 'returning'];
        for (const ic of iconClasses) {
            for (const tier of tiers) {
                if (isDestroyed || expectedEpoch !== styleEpoch) return;
                const name = `plane-${ic}-${tier}`;
                if (!forceReload && map.hasImage(name)) continue;
                const data = await createAircraftImageBitmap(ic, tier, themeKey);
                if (isDestroyed || expectedEpoch !== styleEpoch || !data) continue;
                try {
                    if (map.hasImage(name)) map.removeImage(name);
                    map.addImage(name, data, { pixelRatio: 2 });
                } catch (_) {}
            }
        }
        if (isDestroyed || expectedEpoch !== styleEpoch) return;
        if (forceReload || !map.hasImage('wind-arrow')) {
            const windImg = await createWindArrowBitmap(themeKey);
            if (!isDestroyed && expectedEpoch === styleEpoch && windImg) {
                try {
                    if (map.hasImage('wind-arrow')) map.removeImage('wind-arrow');
                    map.addImage('wind-arrow', windImg, { pixelRatio: 2 });
                } catch (_) {}
            }
        }
    }

    function ensureLayers() {
        const emptyFC = { type: 'FeatureCollection', features: [] };

        const sources = [
            'no-fly-buffers', 'no-fly-borders', 'no-fly-centers',
            'notam-buffers', 'notam-borders', 'notam-centers',
            'rival-no-fly-buffers', 'rival-no-fly-borders',
            'enroute-storms', 'enroute-storms-centers',
            'runway-taxiways', 'runway-pavement', 'runway-labels', 'airport-gates',
            'diversion-airports', 'airports', 'storms', 'wind-arrows',
            'routes-blocked-direct', 'routes-holding',
            'routes-ground-upcoming', 'routes-ground-flown',
            'routes-upcoming', 'routes-flown',
            'tcas-rings', 'bank-rings', 'crash-sites', 'flights',
        ];
        for (const s of sources) {
            if (!map.getSource(s)) map.addSource(s, { type: 'geojson', data: emptyFC });
        }

        // 1. Crimson Personal Sanction No-Fly Zones
        if (!map.getLayer('no-fly-buffer-fill')) {
            map.addLayer({
                id: 'no-fly-buffer-fill', type: 'fill', source: 'no-fly-buffers',
                paint: { 'fill-color': '#EF4444', 'fill-opacity': currentTheme === 'light' ? 0.08 : 0.10 },
            });
        }
        if (!map.getLayer('no-fly-buffer-outline')) {
            map.addLayer({
                id: 'no-fly-buffer-outline', type: 'line', source: 'no-fly-buffers',
                paint: { 'line-color': currentTheme === 'light' ? '#DC2626' : '#F87171', 'line-width': 1.7, 'line-dasharray': [4, 3], 'line-opacity': 0.88 },
            });
        }
        if (!map.getLayer('no-fly-border-fill')) {
            map.addLayer({
                id: 'no-fly-border-fill', type: 'fill', source: 'no-fly-borders',
                paint: { 'fill-color': '#DC2626', 'fill-opacity': currentTheme === 'light' ? 0.22 : 0.28 },
            });
        }
        if (!map.getLayer('no-fly-border-line')) {
            map.addLayer({
                id: 'no-fly-border-line', type: 'line', source: 'no-fly-borders',
                paint: { 'line-color': '#B91C1C', 'line-width': 2.0, 'line-opacity': 0.95 },
            });
        }

        // 2. Amber NOTAM Blanket Closures
        if (!map.getLayer('notam-buffer-fill')) {
            map.addLayer({
                id: 'notam-buffer-fill', type: 'fill', source: 'notam-buffers',
                paint: { 'fill-color': '#F59E0B', 'fill-opacity': currentTheme === 'light' ? 0.10 : 0.13 },
            });
        }
        if (!map.getLayer('notam-buffer-outline')) {
            map.addLayer({
                id: 'notam-buffer-outline', type: 'line', source: 'notam-buffers',
                paint: { 'line-color': currentTheme === 'light' ? '#D97706' : '#FBBF24', 'line-width': 2.0, 'line-dasharray': [5, 3], 'line-opacity': 0.95 },
            });
        }
        if (!map.getLayer('notam-border-fill')) {
            map.addLayer({
                id: 'notam-border-fill', type: 'fill', source: 'notam-borders',
                paint: { 'fill-color': '#EA580C', 'fill-opacity': currentTheme === 'light' ? 0.22 : 0.28 },
            });
        }
        if (!map.getLayer('notam-border-line')) {
            map.addLayer({
                id: 'notam-border-line', type: 'line', source: 'notam-borders',
                paint: { 'line-color': '#F59E0B', 'line-width': 2.3, 'line-opacity': 0.98 },
            });
        }

        // 3. Rival Sanction Temporary Highlight
        if (!map.getLayer('rival-no-fly-buffer-outline')) {
            map.addLayer({
                id: 'rival-no-fly-buffer-outline', type: 'line', source: 'rival-no-fly-buffers',
                paint: { 'line-color': '#F97316', 'line-width': 1.6, 'line-dasharray': [4, 3], 'line-opacity': 0.85 },
            });
        }
        if (!map.getLayer('rival-no-fly-border-fill')) {
            map.addLayer({
                id: 'rival-no-fly-border-fill', type: 'fill', source: 'rival-no-fly-borders',
                paint: { 'fill-color': '#EA580C', 'fill-opacity': 0.20 },
            });
        }
        if (!map.getLayer('rival-no-fly-border-line')) {
            map.addLayer({
                id: 'rival-no-fly-border-line', type: 'line', source: 'rival-no-fly-borders',
                paint: { 'line-color': '#EA580C', 'line-width': 2.0, 'line-opacity': 0.92 },
            });
        }

        // 4. En-Route Convective Storm Cells (True Geodesic Radius Polygons!)
        if (!map.getLayer('enroute-storms-fill')) {
            map.addLayer({
                id: 'enroute-storms-fill',
                type: 'fill',
                source: 'enroute-storms',
                paint: {
                    'fill-color': ['case', ['==', ['get', 'severity'], 'severe'], '#DC2626', '#A855F7'],
                    'fill-opacity': ['case', ['==', ['get', 'severity'], 'severe'], 0.24, 0.16],
                },
            });
        }
        if (!map.getLayer('enroute-storms-outline')) {
            map.addLayer({
                id: 'enroute-storms-outline',
                type: 'line',
                source: 'enroute-storms',
                paint: {
                    'line-color': ['case', ['==', ['get', 'severity'], 'severe'], '#F87171', '#C084FC'],
                    'line-width': 1.8,
                    'line-dasharray': [3, 2],
                    'line-opacity': 0.88,
                },
            });
        }
        if (!map.getLayer('enroute-storms-label')) {
            map.addLayer({
                id: 'enroute-storms-label',
                type: 'symbol',
                source: 'enroute-storms-centers',
                minzoom: 2.3,
                layout: {
                    'text-field': ['get', 'label'],
                    'text-size': 10,
                    'text-allow-overlap': false,
                },
                paint: {
                    'text-color': '#FDE047',
                    'text-halo-color': '#020617',
                    'text-halo-width': 1.6,
                },
            });
        }

        if (!map.getLayer('no-fly-label')) {
            map.addLayer({
                id: 'no-fly-label', type: 'symbol', source: 'no-fly-centers',
                layout: { 'text-field': ['get', 'label'], 'text-size': 10.5, 'text-offset': [0, -1.9], 'text-anchor': 'bottom', 'text-allow-overlap': true },
                paint: { 'text-color': currentTheme === 'light' ? '#991B1B' : '#FCA5A5', 'text-halo-color': currentTheme === 'light' ? '#FFFFFF' : '#020617', 'text-halo-width': 1.8 },
            });
        }
        if (!map.getLayer('notam-label')) {
            map.addLayer({
                id: 'notam-label', type: 'symbol', source: 'notam-centers',
                layout: { 'text-field': ['get', 'label'], 'text-size': 11, 'text-offset': [0, -2.0], 'text-anchor': 'bottom', 'text-allow-overlap': true },
                paint: { 'text-color': currentTheme === 'light' ? '#B45309' : '#FDE68A', 'text-halo-color': currentTheme === 'light' ? '#FFFFFF' : '#020617', 'text-halo-width': 2.0 },
            });
        }

        // 5. Real Multi-Runway, Taxiway Graph & Typed Pax/Cargo Gates (Zoom 9 -> 16.5)
        if (!map.getLayer('runway-taxiways-line')) {
            map.addLayer({
                id: 'runway-taxiways-line', type: 'line', source: 'runway-taxiways', minzoom: 10.0,
                paint: { 'line-color': currentTheme === 'light' ? '#64748B' : '#475569', 'line-width': ['interpolate', ['linear'], ['zoom'], 10, 1.5, 13, 4.2, 16, 8.5], 'line-opacity': 0.88 },
            });
        }
        if (!map.getLayer('runway-taxiways-center')) {
            map.addLayer({
                id: 'runway-taxiways-center', type: 'line', source: 'runway-taxiways', minzoom: 11.5,
                paint: { 'line-color': '#FACC15', 'line-width': ['interpolate', ['linear'], ['zoom'], 11.5, 0.7, 15, 1.7], 'line-opacity': 0.85 },
            });
        }
        if (!map.getLayer('runway-pavement-base')) {
            map.addLayer({
                id: 'runway-pavement-base', type: 'line', source: 'runway-pavement', minzoom: 9.0,
                paint: { 'line-color': currentTheme === 'light' ? '#1E293B' : '#0F172A', 'line-width': ['interpolate', ['linear'], ['zoom'], 9, 3, 12, 8, 15, 20], 'line-opacity': 0.96 },
            });
        }
        if (!map.getLayer('runway-pavement-edge')) {
            map.addLayer({
                id: 'runway-pavement-edge', type: 'line', source: 'runway-pavement', minzoom: 10.0,
                paint: {
                    'line-color': ['case', ['get', 'is_active'], '#FACC15', '#CBD5E1'],
                    'line-width': ['interpolate', ['linear'], ['zoom'], 10, 0.9, 14, 2.0],
                    'line-dasharray': [3, 3],
                    'line-opacity': 0.95,
                },
            });
        }
        if (!map.getLayer('airport-gates-dot')) {
            map.addLayer({
                id: 'airport-gates-dot', type: 'circle', source: 'airport-gates', minzoom: 11.5,
                paint: {
                    'circle-radius': ['interpolate', ['linear'], ['zoom'], 11.5, 2.6, 15, 5.5],
                    'circle-color': ['case', ['==', ['get', 'gate_type'], 'cargo'], '#F59E0B', '#38BDF8'],
                    'circle-stroke-width': 1.5,
                    'circle-stroke-color': '#020617',
                },
            });
        }
        if (!map.getLayer('airport-gates-label')) {
            map.addLayer({
                id: 'airport-gates-label', type: 'symbol', source: 'airport-gates', minzoom: 13.0,
                layout: { 'text-field': ['get', 'gate_code'], 'text-size': 9.5, 'text-offset': [0, -1.2], 'text-anchor': 'bottom' },
                paint: {
                    'text-color': ['case', ['==', ['get', 'gate_type'], 'cargo'], '#FCD34D', currentTheme === 'light' ? '#0369A1' : '#7DD3FC'],
                    'text-halo-color': currentTheme === 'light' ? '#FFFFFF' : '#020617',
                    'text-halo-width': 1.4,
                },
            });
        }
        if (!map.getLayer('runway-labels-text')) {
            map.addLayer({
                id: 'runway-labels-text', type: 'symbol', source: 'runway-labels', minzoom: 10.8,
                layout: { 'text-field': ['get', 'label'], 'text-size': 10.5, 'text-allow-overlap': true },
                paint: { 'text-color': '#FACC15', 'text-halo-color': '#020617', 'text-halo-width': 1.8 },
            });
        }

        // Hub Storm Halos
        if (!map.getLayer('storms-circle')) {
            map.addLayer({
                id: 'storms-circle', type: 'circle', source: 'storms',
                paint: { 'circle-radius': 30, 'circle-color': 'rgba(239, 68, 68, 0.22)', 'circle-stroke-width': 2, 'circle-stroke-color': 'rgba(248, 113, 113, 0.85)', 'circle-blur': 0.3 },
            });
        }

        // 6. Routes, Ground Taxi Lines (zoom >= 12) & Holding Racetracks
        if (!map.getLayer('routes-blocked-direct-line')) {
            map.addLayer({
                id: 'routes-blocked-direct-line', type: 'line', source: 'routes-blocked-direct',
                paint: { 'line-color': currentTheme === 'light' ? '#64748B' : '#94A3B8', 'line-width': 1.6, 'line-opacity': 0.65, 'line-dasharray': [2, 4] },
            });
        }
        if (!map.getLayer('routes-ground-upcoming-line')) {
            map.addLayer({
                id: 'routes-ground-upcoming-line', type: 'line', source: 'routes-ground-upcoming', minzoom: 12.0,
                paint: {
                    'line-color': ['get', 'color'],
                    'line-width': ['case', ['get', 'selected'], 2.4, 1.4],
                    'line-opacity': ['case', ['get', 'selected'], 0.85, 0.45],
                    'line-dasharray': [2, 2],
                },
            });
        }
        if (!map.getLayer('routes-ground-flown-line')) {
            map.addLayer({
                id: 'routes-ground-flown-line', type: 'line', source: 'routes-ground-flown', minzoom: 12.0,
                paint: {
                    'line-color': ['get', 'color'],
                    'line-width': ['case', ['get', 'selected'], 2.8, 1.6],
                    'line-opacity': ['case', ['get', 'selected'], 0.9, 0.55],
                },
            });
        }
        if (!map.getLayer('routes-holding-line')) {
            map.addLayer({
                id: 'routes-holding-line', type: 'line', source: 'routes-holding',
                paint: { 'line-color': '#F59E0B', 'line-width': 2.0, 'line-opacity': 0.85, 'line-dasharray': [4, 2] },
            });
        }
        if (!map.getLayer('routes-upcoming-line')) {
            map.addLayer({
                id: 'routes-upcoming-line', type: 'line', source: 'routes-upcoming',
                paint: {
                    'line-color': ['get', 'color'],
                    'line-width': ['case', ['get', 'selected'], 2.8, ['get', 'alert'], 2.1, 1.3],
                    'line-opacity': ['case', ['get', 'selected'], 0.92, ['get', 'alert'], 0.78, 0.34],
                    'line-dasharray': [3, 3],
                },
            });
        }
        if (!map.getLayer('routes-flown-line')) {
            map.addLayer({
                id: 'routes-flown-line', type: 'line', source: 'routes-flown',
                paint: {
                    'line-color': ['get', 'color'],
                    'line-width': ['case', ['get', 'selected'], 3.6, ['get', 'alert'], 2.6, 2.0],
                    'line-opacity': ['case', ['get', 'selected'], 0.98, ['get', 'alert'], 0.92, 0.65],
                },
            });
        }

        // 7. 77 Real Diversion / ETOPS Alternate Airport Pins (Highlight reachable alternates during MAYDAY!)
        if (!map.getLayer('diversion-airports-halo')) {
            map.addLayer({
                id: 'diversion-airports-halo',
                type: 'circle',
                source: 'diversion-airports',
                minzoom: 2.0,
                filter: ['==', ['get', 'reachable_emergency'], true],
                paint: {
                    'circle-radius': 11,
                    'circle-color': 'rgba(16, 185, 129, 0.28)',
                    'circle-stroke-width': 2.2,
                    'circle-stroke-color': '#10B981',
                },
            });
        }
        if (!map.getLayer('diversion-airports-dot')) {
            map.addLayer({
                id: 'diversion-airports-dot',
                type: 'circle',
                source: 'diversion-airports',
                minzoom: 2.6,
                paint: {
                    'circle-radius': ['case', ['get', 'reachable_emergency'], 5.8, ['get', 'is_etops'], 4.2, 3.2],
                    'circle-color': ['case', ['get', 'reachable_emergency'], '#10B981', ['get', 'is_etops'], '#38BDF8', '#94A3B8'],
                    'circle-stroke-width': 1.2,
                    'circle-stroke-color': '#020617',
                    'circle-opacity': ['case', ['get', 'reachable_emergency'], 1.0, 0.82],
                },
            });
        }
        if (!map.getLayer('diversion-airports-label')) {
            map.addLayer({
                id: 'diversion-airports-label',
                type: 'symbol',
                source: 'diversion-airports',
                minzoom: 3.8,
                layout: {
                    'text-field': ['get', 'label'],
                    'text-size': 9.2,
                    'text-offset': [0, 1.15],
                    'text-anchor': 'top',
                    'text-allow-overlap': false,
                },
                paint: {
                    'text-color': ['case', ['get', 'reachable_emergency'], '#34D399', currentTheme === 'light' ? '#334155' : '#94A3B8'],
                    'text-halo-color': currentTheme === 'light' ? '#FFFFFF' : '#020617',
                    'text-halo-width': 1.3,
                },
            });
        }

        // 8. 20 Main Hub Airports & Live METAR Wind Direction Arrows
        if (!map.getLayer('airports-dot')) {
            map.addLayer({
                id: 'airports-dot', type: 'circle', source: 'airports', maxzoom: 11.5,
                paint: {
                    'circle-radius': ['case', ['get', 'is_mine'], 7.5, ['get', 'is_neutral'], 5.2, 6.4],
                    'circle-color': [
                        'case',
                        ['get', 'is_under_notam'], '#F59E0B',
                        ['get', 'is_sanctioning_viewer'], '#EF4444',
                        ['get', 'is_mine'], '#FACC15',
                        ['get', 'is_neutral'], '#64748B',
                        '#0284C7',
                    ],
                    'circle-stroke-width': 2,
                    'circle-stroke-color': '#020617',
                },
            });
        }
        if (!map.getLayer('airports-label')) {
            map.addLayer({
                id: 'airports-label', type: 'symbol', source: 'airports',
                layout: { 'text-field': ['get', 'iata'], 'text-size': 11, 'text-offset': [0, 1.35], 'text-anchor': 'top', 'text-allow-overlap': true },
                paint: { 'text-color': currentTheme === 'light' ? '#0f172a' : '#f8fafc', 'text-halo-color': currentTheme === 'light' ? '#ffffff' : '#020617', 'text-halo-width': 1.6 },
            });
        }
        if (!map.getLayer('wind-arrows-icon')) {
            map.addLayer({
                id: 'wind-arrows-icon',
                type: 'symbol',
                source: 'wind-arrows',
                minzoom: 3.2,
                layout: {
                    'icon-image': 'wind-arrow',
                    'icon-size': 0.72,
                    'icon-rotate': ['get', 'arrow_deg'],
                    'icon-rotation-alignment': 'map',
                    'icon-allow-overlap': true,
                    'text-field': ['get', 'wind_label'],
                    'text-size': 9,
                    'text-offset': [1.6, 0],
                    'text-anchor': 'left',
                    'text-allow-overlap': false,
                },
                paint: {
                    'text-color': currentTheme === 'light' ? '#0369A1' : '#7DD3FC',
                    'text-halo-color': currentTheme === 'light' ? '#FFFFFF' : '#020617',
                    'text-halo-width': 1.4,
                },
            });
        }

        // 9. TCAS RA Rings, Subtle Bank Attitude Rings & Crash Markers
        if (!map.getLayer('tcas-rings-circle')) {
            map.addLayer({
                id: 'tcas-rings-circle', type: 'circle', source: 'tcas-rings',
                paint: { 'circle-radius': ['get', 'radius'], 'circle-color': 'rgba(245, 158, 11, 0.16)', 'circle-stroke-width': 2.4, 'circle-stroke-color': '#F59E0B' },
            });
        }
        if (!map.getLayer('bank-rings-circle')) {
            map.addLayer({
                id: 'bank-rings-circle', type: 'circle', source: 'bank-rings',
                paint: {
                    'circle-radius': 15,
                    'circle-color': 'rgba(56, 189, 248, 0.08)',
                    'circle-stroke-width': 1.6,
                    'circle-stroke-color': ['case', ['>', ['get', 'bank_deg'], 0], '#38BDF8', '#A78BFA'],
                    'circle-stroke-opacity': 0.72,
                },
            });
        }
        if (!map.getLayer('crash-sites-circle')) {
            map.addLayer({
                id: 'crash-sites-circle', type: 'circle', source: 'crash-sites',
                paint: { 'circle-radius': 14, 'circle-color': 'rgba(239, 68, 68, 0.35)', 'circle-stroke-width': 2.5, 'circle-stroke-color': '#EF4444' },
            });
        }
        if (!map.getLayer('crash-sites-label')) {
            map.addLayer({
                id: 'crash-sites-label', type: 'symbol', source: 'crash-sites',
                layout: { 'text-field': ['get', 'label'], 'text-size': 10.5, 'text-offset': [0, -1.6], 'text-anchor': 'bottom', 'text-allow-overlap': true },
                paint: { 'text-color': '#FCA5A5', 'text-halo-color': '#020617', 'text-halo-width': 2.0 },
            });
        }

        // 10. 60fps Aircraft Icons (Unrounded float heading!) & Telemetry Tags
        if (!map.getLayer('flights-icons')) {
            map.addLayer({
                id: 'flights-icons', type: 'symbol', source: 'flights',
                layout: {
                    'icon-image': ['get', 'sprite'],
                    'icon-size': ['case', ['get', 'selected'], 1.28, 0.94],
                    'icon-rotate': ['get', 'heading'],
                    'icon-rotation-alignment': 'map',
                    'icon-allow-overlap': true,
                    'icon-ignore-placement': true,
                },
            });
        }
        if (!map.getLayer('flights-labels')) {
            map.addLayer({
                id: 'flights-labels', type: 'symbol', source: 'flights', minzoom: 3.4,
                layout: { 'text-field': ['get', 'label'], 'text-size': 10, 'text-offset': [0, 1.8], 'text-anchor': 'top', 'text-allow-overlap': false },
                paint: { 'text-color': currentTheme === 'light' ? '#0f172a' : '#FACC15', 'text-halo-color': currentTheme === 'light' ? '#ffffff' : '#020617', 'text-halo-width': 1.7 },
            });
        }
    }

    function filterFlights(flights) {
        const q = searchQuery.trim().toLowerCase();
        return flights.filter((f) => {
            if (filterMode === 'own' && !f.is_mine) return false;
            if (filterMode === 'ally' && f.tier !== 'ally' && !f.is_mine) return false;
            if (filterMode === 'charter' && f.tier !== 'charter' && !f.is_ferry) return false;
            if (filterMode === 'cargo' && f.flight_mode !== 'cargo') return false;
            if (filterMode === 'passenger' && f.flight_mode === 'cargo') return false;
            if (filterMode === 'alerts' && !f.is_returning && !f.is_diverting && !f.emergency_type && !(f.detour_distance_km > 0) && !f.is_ferry && !f.tcas_active && !(f.fuel && f.fuel.is_mayday)) return false;
            if (q) {
                const hay = `${f.flight_number} ${f.callsign} ${f.airline_name} ${f.origin.iata} ${f.origin.city_fa} ${f.destination.iata} ${f.destination.city_fa} ${f.aircraft_name} ${f.diverted_to_iata || ''}`.toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });
    }

    function evaluateFlightLive(f, nowMs) {
        const evalRes = (f.trajectory && Array.isArray(f.trajectory.segments) && f.trajectory.segments.length > 0)
            ? evaluateTrajectoryJS(f.trajectory, nowMs, Number(f.tcas_altitude_offset_ft || 0))
            : evaluateLegacyFlightJS(f, nowMs);

        // Smooth live client-side fuel drain between 10s snapshot polls
        let liveFuel = f.fuel ? { ...f.fuel } : null;
        if (liveFuel && !snapshot.is_paused && !evalRes.on_ground && liveFuel.loaded_kg > 0) {
            const elapsedSincePollSec = Math.max(0, (Date.now() - snapshotFetchedAtMs) / 1000);
            const effScale = Number(snapshot.effective_time_scale || ((snapshot.speed_multiplier || 1) * 60));
            const gameMinsPassed = (elapsedSincePollSec * effScale) / 60;
            const extraBurn = Math.round(gameMinsPassed * (liveFuel.burn_kg_per_min || 0));
            const remKg = Math.max(0, liveFuel.remaining_kg - extraBurn);
            liveFuel.remaining_kg = remKg;
            liveFuel.remaining_pct = Math.round(clamp((remKg / liveFuel.loaded_kg) * 100, 0, 100) * 10) / 10;
            liveFuel.endurance_game_minutes = liveFuel.burn_kg_per_min > 0 ? Math.floor(remKg / liveFuel.burn_kg_per_min) : 0;
            liveFuel.is_mayday = liveFuel.remaining_pct <= 8.0;
            liveFuel.is_low = liveFuel.remaining_pct <= 18.0;
        }

        const endMs = Number(f.trajectory?.end_ms || f.landed_at_ms || nowMs);
        const remSec = Math.max(0, Math.round((endMs - nowMs) / 1000));
        const phaseFa = phaseToPersianLabel(evalRes.phase, f, evalRes.alt_ft);

        return {
            pos: [evalRes.lng, evalRes.lat],
            heading: evalRes.heading_deg, // Exact unrounded float!
            altFt: evalRes.alt_ft,
            vsFpm: evalRes.vs_fpm,
            gsKts: evalRes.gs_kts,
            iasKts: evalRes.ias_kts,
            tasKts: evalRes.tas_kts,
            mach: evalRes.mach,
            windKts: evalRes.wind_kts,
            bankDeg: evalRes.bank_deg,
            phase: evalRes.phase,
            phaseKey: evalRes.phase_key,
            phaseFa,
            onGround: Boolean(evalRes.on_ground),
            segIdx: Number(evalRes.segment_index || 0),
            segDistKm: Number(evalRes.seg_dist_km || 0),
            progress: evalRes.progress,
            flownKm: evalRes.flown_km,
            remainingKm: evalRes.remaining_km,
            remSec,
            enriched: {
                ...f,
                fuel: liveFuel || f.fuel,
                vs_fpm: evalRes.vs_fpm,
                ias_kts: evalRes.ias_kts,
                tas_kts: evalRes.tas_kts,
                gs_kts: evalRes.gs_kts,
                mach: evalRes.mach,
                wind_kts: evalRes.wind_kts,
                bank_deg: evalRes.bank_deg,
                on_ground: Boolean(evalRes.on_ground),
                is_airborne: !evalRes.on_ground,
                live_on_ground: Boolean(evalRes.on_ground),
                live_progress: Math.round(evalRes.progress * 100),
                live_altitude_ft: evalRes.alt_ft,
                live_speed_kts: evalRes.gs_kts,
                live_heading: Math.round(evalRes.heading_deg * 10) / 10,
                live_phase: evalRes.phase_key,
                live_phase_code: evalRes.phase,
                live_phase_fa: phaseFa,
                live_flown_km: evalRes.flown_km,
                live_remaining_km: evalRes.remaining_km,
                live_remaining_sec: remSec,
                live_lng: evalRes.lng,
                live_lat: evalRes.lat,
            },
        };
    }

    function getCachedRouteGeom(f) {
        const key = `${f.id}:${f.route_version || 1}`;
        let cached = routeGeomCache.get(key);
        if (!cached) {
            cached = buildCachedFlightRouteGeometry(f);
            routeGeomCache.set(key, cached);
        }
        return cached;
    }

    function updateDiversionAirportsLayer() {
        const divSrc = map.getSource('diversion-airports');
        if (!divSrc) return;

        if (!showDiversions) {
            divSrc.setData({ type: 'FeatureCollection', features: [] });
            return;
        }

        const selFlight = selectedFlightId
            ? (snapshot.flights || []).find((x) => x.id === selectedFlightId)
            : null;
        const isEmergencySelected = Boolean(
            selFlight && (selFlight.emergency_type || selFlight.is_diverting || selFlight.fuel?.is_mayday || selFlight.fuel?.is_low)
        );

        let selPos = null;
        let maxReachKm = 0;
        let minRwyM = 1600;
        if (isEmergencySelected && selFlight) {
            const nowMs = snapshot.is_paused ? (snapshot.server_now_ms || Date.now()) : (Date.now() + serverOffsetMs);
            const live = evaluateFlightLive(selFlight, nowMs);
            selPos = live.pos;
            const endurMin = Number(live.enriched.fuel?.endurance_game_minutes || 90);
            const spdKmh = Math.max(250, Number(selFlight.speed_kmh || 780));
            maxReachKm = (endurMin / 60) * spdKmh * 0.9;
            minRwyM = Number(selFlight.landing_runway_m || 1600) * (selFlight.emergency_type === 'hydraulic_fault' ? 1.3 : 1.0);
        }

        const features = (snapshot.diversion_airports || []).map((d) => {
            let reachable = false;
            if (isEmergencySelected && selPos) {
                const distKm = haversineKm(selPos[1], selPos[0], d.lat, d.lng);
                reachable = distKm <= maxReachKm && Number(d.runway_length_m || 0) >= minRwyM * 0.88;
            }
            return {
                type: 'Feature',
                geometry: { type: 'Point', coordinates: [d.lng, d.lat] },
                properties: {
                    id: d.id,
                    iata: d.iata,
                    icao: d.icao,
                    is_etops: Boolean(d.is_etops_critical),
                    reachable_emergency: reachable,
                    label: reachable ? ltrIsolate(`✚ ${d.iata} • ${d.runway_length_m}m`) : ltrIsolate(`${d.iata}`),
                },
            };
        });

        divSrc.setData({ type: 'FeatureCollection', features });
    }

    function updateRivalHighlightLayer() {
        const rBufSrc = map.getSource('rival-no-fly-buffers');
        const rBorSrc = map.getSource('rival-no-fly-borders');
        if (!rBufSrc || !rBorSrc) return;

        const bufFeatures = [];
        const borFeatures = [];

        if (showNoFlyZones && selectedFlightId) {
            const f = (snapshot.flights || []).find((x) => x.id === selectedFlightId);
            if (f && !f.is_mine && Array.isArray(f.avoided_countries)) {
                const dict = snapshot.rival_airspace_polygons || {};
                for (const ac of f.avoided_countries) {
                    const poly = dict[ac.iata];
                    if (!poly) continue;
                    const borFeat = ringsToMultiPolygonFeature(poly.border_polygons, { iata: poly.iata, country_fa: poly.country_fa });
                    const bufFeat = ringsToMultiPolygonFeature(poly.nofly_polygons, { iata: poly.iata, country_fa: poly.country_fa });
                    if (borFeat) borFeatures.push(borFeat);
                    if (bufFeat) bufFeatures.push(bufFeat);
                }
            }
        }

        rBufSrc.setData({ type: 'FeatureCollection', features: bufFeatures });
        rBorSrc.setData({ type: 'FeatureCollection', features: borFeatures });
    }

    function updateAirportsAndZonesSources() {
        const src = map.getSource('airports');
        const stormSrc = map.getSource('storms');
        const windSrc = map.getSource('wind-arrows');
        const enrouteStormSrc = map.getSource('enroute-storms');
        const enrouteStormCenterSrc = map.getSource('enroute-storms-centers');
        const nfzBufSrc = map.getSource('no-fly-buffers');
        const nfzBorSrc = map.getSource('no-fly-borders');
        const nfzCenterSrc = map.getSource('no-fly-centers');
        const notamBufSrc = map.getSource('notam-buffers');
        const notamBorSrc = map.getSource('notam-borders');
        const notamCenterSrc = map.getSource('notam-centers');
        const rwyPaveSrc = map.getSource('runway-pavement');
        const rwyTaxiSrc = map.getSource('runway-taxiways');
        const rwyLabelSrc = map.getSource('runway-labels');
        const gatesSrc = map.getSource('airport-gates');
        const crashSrc = map.getSource('crash-sites');

        if (!src || !stormSrc || !nfzBufSrc || !notamBufSrc || !rwyPaveSrc) return;

        const airportFeatures = [];
        const stormFeatures = [];
        const windFeatures = [];
        const rwyPaveFeatures = [];
        const rwyTaxiFeatures = [];
        const rwyLabelFeatures = [];
        const gateFeatures = [];

        for (const ap of (snapshot.airports || [])) {
            airportFeatures.push({
                type: 'Feature',
                geometry: { type: 'Point', coordinates: [ap.lng, ap.lat] },
                properties: {
                    id: ap.id,
                    iata: ap.iata,
                    is_mine: ap.is_mine,
                    is_neutral: ap.is_neutral,
                    is_sanctioning_viewer: Boolean(ap.is_sanctioning_viewer),
                    is_under_notam: Boolean(ap.is_under_notam),
                },
            });

            if (ap.is_storm) {
                stormFeatures.push({
                    type: 'Feature',
                    geometry: { type: 'Point', coordinates: [ap.lng, ap.lat] },
                    properties: { iata: ap.iata },
                });
            }

            if (showWind && ap.metar && typeof ap.metar.wind_dir_deg === 'number') {
                // Meteorological dir is FROM; arrow points in direction wind blows TOWARD
                const arrowDeg = wrapDeg(ap.metar.wind_dir_deg + 180);
                const offsetPt = offsetGeoPointKm(ap.lng, ap.lat, 50, 58);
                windFeatures.push({
                    type: 'Feature',
                    geometry: { type: 'Point', coordinates: offsetPt },
                    properties: {
                        iata: ap.iata,
                        arrow_deg: arrowDeg,
                        wind_label: ltrIsolate(`${String(ap.metar.wind_dir_deg).padStart(3, '0')}°/${ap.metar.wind_kts}kt`),
                    },
                });
            }

            if (ap.runway) {
                const rw = ap.runway;
                const activeRwyId = String(ap.active_runway_id || rw.runway_id || '');

                // Multi-runway geometry rendering
                const rwList = Array.isArray(rw.runways) && rw.runways.length > 0
                    ? rw.runways
                    : (rw.threshold_start && rw.threshold_end ? [{
                        id: `${rw.runway_id}/${rw.reciprocal_id}`,
                        end_a: rw.runway_id,
                        end_b: rw.reciprocal_id,
                        threshold_a: rw.threshold_start,
                        threshold_b: rw.threshold_end,
                    }] : []);

                for (const r of rwList) {
                    if (!r.threshold_a || !r.threshold_b) continue;
                    const isActive = activeRwyId === r.end_a || activeRwyId === r.end_b;
                    rwyPaveFeatures.push({
                        type: 'Feature',
                        geometry: { type: 'LineString', coordinates: [r.threshold_a, r.threshold_b] },
                        properties: { iata: ap.iata, runway_id: r.id, is_active: isActive },
                    });
                    rwyLabelFeatures.push({
                        type: 'Feature',
                        geometry: { type: 'Point', coordinates: r.threshold_a },
                        properties: { label: ltrIsolate(`${r.end_a === activeRwyId ? '★ ' : ''}${r.end_a}`) },
                    });
                    rwyLabelFeatures.push({
                        type: 'Feature',
                        geometry: { type: 'Point', coordinates: r.threshold_b },
                        properties: { label: ltrIsolate(`${r.end_b === activeRwyId ? '★ ' : ''}${r.end_b}`) },
                    });
                }

                // Connected taxi_nodes / taxi_edges graph rendering
                if (Array.isArray(rw.taxi_nodes) && Array.isArray(rw.taxi_edges) && rw.taxi_edges.length > 0) {
                    const nodeMap = {};
                    for (const n of rw.taxi_nodes) {
                        if (n?.id && Array.isArray(n.coords)) nodeMap[n.id] = n.coords;
                    }
                    for (const e of rw.taxi_edges) {
                        const a = nodeMap[e.from];
                        const b = nodeMap[e.to];
                        if (a && b) {
                            rwyTaxiFeatures.push({
                                type: 'Feature',
                                geometry: { type: 'LineString', coordinates: [a, b] },
                                properties: { iata: ap.iata },
                            });
                        }
                    }
                } else if (Array.isArray(rw.taxiway_path) && rw.taxiway_path.length >= 2) {
                    rwyTaxiFeatures.push({
                        type: 'Feature',
                        geometry: { type: 'LineString', coordinates: rw.taxiway_path },
                        properties: { iata: ap.iata },
                    });
                }

                // Typed Pax (P01..P12) & Cargo (C01..C04) Gates
                for (const g of (rw.gates || [])) {
                    if (!Array.isArray(g.coords)) continue;
                    const gType = g.type || (String(g.gate_code || '').startsWith('C') ? 'cargo' : 'pax');
                    gateFeatures.push({
                        type: 'Feature',
                        geometry: { type: 'Point', coordinates: g.coords },
                        properties: { iata: ap.iata, gate_code: g.gate_code, gate_type: gType },
                    });
                }
            }
        }

        // En-Route Storm Cells (True geodesic radius polygons)
        const enrouteStormPolys = [];
        const enrouteStormCenters = [];
        if (showStorms) {
            for (const st of (snapshot.active_storms || [])) {
                const radKm = Math.max(80, Number(st.radius_km || 180));
                const ring = buildGeodesicCircleRing(Number(st.lng), Number(st.lat), radKm, 36);
                enrouteStormPolys.push({
                    type: 'Feature',
                    geometry: { type: 'Polygon', coordinates: [ring] },
                    properties: { id: st.id, severity: st.severity || 'moderate' },
                });
                enrouteStormCenters.push({
                    type: 'Feature',
                    geometry: { type: 'Point', coordinates: [Number(st.lng), Number(st.lat)] },
                    properties: { label: `⛈ ${st.severity === 'severe' ? 'طوفان شدید' : 'توده تندری'} • ${ltrIsolate(`FL${Math.round((st.top_alt_ft || 40000) / 100)}`)}` },
                });
            }
        }

        // Crimson Sanction Polygons
        const zones = showNoFlyZones ? (snapshot.no_fly_zones || []) : [];
        const bufferFeatures = [];
        const borderFeatures = [];
        const centerFeatures = [];
        for (const z of zones) {
            const props = { iata: z.iata, country_fa: z.country_fa, imposer_name: z.imposer_name };
            const borFeat = ringsToMultiPolygonFeature(z.border_polygons, props);
            const bufFeat = ringsToMultiPolygonFeature(z.nofly_polygons, props);
            if (borFeat) borderFeatures.push(borFeat);
            if (bufFeat) bufferFeatures.push(bufFeat);
            centerFeatures.push({
                type: 'Feature',
                geometry: { type: 'Point', coordinates: [z.lng, z.lat] },
                properties: { label: `⛔ حریم تحریم‌شده: ${z.country_fa}` },
            });
        }

        // Amber NOTAM Polygons
        const notams = showNotams ? (snapshot.active_notams || []) : [];
        const notamBufFeatures = [];
        const notamBorFeatures = [];
        const notamCenterFeatures = [];
        for (const n of notams) {
            const props = { iata: n.iata, country_fa: n.country_fa, notam_code: n.notam_code };
            const borFeat = ringsToMultiPolygonFeature(n.border_polygons, props);
            const bufFeat = ringsToMultiPolygonFeature(n.nofly_polygons, props);
            if (borFeat) notamBorFeatures.push(borFeat);
            if (bufFeat) notamBufFeatures.push(bufFeat);
            notamCenterFeatures.push({
                type: 'Feature',
                geometry: { type: 'Point', coordinates: [n.lng, n.lat] },
                properties: { label: `⚠ ${ltrIsolate(`NOTAM ${n.notam_code}`)} — حریم هوایی ${n.country_fa} بسته است` },
            });
        }

        const crashFeatures = (snapshot.recent_crashes || []).map((c) => ({
            type: 'Feature',
            geometry: { type: 'Point', coordinates: [c.lng, c.lat] },
            properties: { label: `💥 سقوط ${ltrIsolate(c.flight_number)} • ${c.airline_name}` },
        }));

        src.setData({ type: 'FeatureCollection', features: airportFeatures });
        stormSrc.setData({ type: 'FeatureCollection', features: stormFeatures });
        if (windSrc) windSrc.setData({ type: 'FeatureCollection', features: windFeatures });
        if (enrouteStormSrc) enrouteStormSrc.setData({ type: 'FeatureCollection', features: enrouteStormPolys });
        if (enrouteStormCenterSrc) enrouteStormCenterSrc.setData({ type: 'FeatureCollection', features: enrouteStormCenters });
        rwyPaveSrc.setData({ type: 'FeatureCollection', features: rwyPaveFeatures });
        rwyTaxiSrc.setData({ type: 'FeatureCollection', features: rwyTaxiFeatures });
        rwyLabelSrc.setData({ type: 'FeatureCollection', features: rwyLabelFeatures });
        gatesSrc.setData({ type: 'FeatureCollection', features: gateFeatures });
        nfzBufSrc.setData({ type: 'FeatureCollection', features: bufferFeatures });
        nfzBorSrc.setData({ type: 'FeatureCollection', features: borderFeatures });
        nfzCenterSrc.setData({ type: 'FeatureCollection', features: centerFeatures });
        notamBufSrc.setData({ type: 'FeatureCollection', features: notamBufFeatures });
        notamBorSrc.setData({ type: 'FeatureCollection', features: notamBorFeatures });
        notamCenterSrc.setData({ type: 'FeatureCollection', features: notamCenterFeatures });
        if (crashSrc) crashSrc.setData({ type: 'FeatureCollection', features: crashFeatures });

        updateDiversionAirportsLayer();
        updateRivalHighlightLayer();
    }

    function detectAudioAndEventsOnSnapshot(data) {
        // 1. New pending ATC requests -> Tower incoming chime + custom event
        for (const req of (data.pending_atc_requests || [])) {
            if (!seenAtcReqIds.has(req.id)) {
                seenAtcReqIds.add(req.id);
                if (req.is_emergency) audio.playMaydayChime();
                else if (req.is_my_tower || req.is_mine) audio.playTowerRequestChime();
                window.dispatchEvent(new CustomEvent('radar-atc-request-created', { detail: { request: req, source: 'snapshot' } }));
            }
        }

        // 2. New emergencies -> MAYDAY chime + custom event
        for (const f of (data.flights || [])) {
            if (f.emergency_type) {
                const eKey = `${f.id}:${f.emergency_type}`;
                if (!seenEmergencyKeys.has(eKey)) {
                    seenEmergencyKeys.add(eKey);
                    audio.playMaydayChime();
                    window.dispatchEvent(new CustomEvent('radar-emergency-declared', { detail: { flight: f, source: 'snapshot' } }));
                }
            }
            if (f.tcas_active && !seenTcasIds.has(f.id)) {
                seenTcasIds.add(f.id);
                audio.playTcasAlert();
            }
        }

        // 3. New ATC radio transmissions -> subtle VHF squelch chirp
        let hadNewRadio = false;
        for (const tx of (data.recent_atc || [])) {
            if (!seenAtcIds.has(tx.id)) {
                seenAtcIds.add(tx.id);
                if (tx.is_mine || tx.severity === 'warning' || tx.severity === 'danger') {
                    hadNewRadio = true;
                }
            }
        }
        if (hadNewRadio) {
            audio.playRadioSquelch();
        }
    }

    function pruneCaches() {
        const flights = snapshot.flights || [];
        const activeKeys = new Set(flights.map((f) => `${f.id}:${f.route_version || 1}`));
        for (const k of routeGeomCache.keys()) {
            if (!activeKeys.has(k)) routeGeomCache.delete(k);
        }
        const activeIds = new Set(flights.map((f) => f.id));
        for (const id of displayHeadingMap.keys()) {
            if (!activeIds.has(id)) displayHeadingMap.delete(id);
        }
    }

    function emitLiveFlightsList(nowMsOverride = null) {
        if (!onFlightsListUpdate) return;
        const nowMs = snapshot.is_paused
            ? (snapshot.server_now_ms || Date.now())
            : (nowMsOverride ?? currentRadarNowMs());
        const visible = filterFlights(snapshot.flights || []);
        const list = visible.map((f) => evaluateFlightLive(f, nowMs).enriched);
        onFlightsListUpdate(list);
    }

    // -----------------------------------------------------------------------
    // Uncapped 60fps RAF Loop (5Hz Trail Throttling, Critically-Damped Follow)
    // -----------------------------------------------------------------------
    let lastFrameTs = 0;
    let lastTrailTs = 0;
    let lastListEmitTs = 0;
    let lastHudEmitTs = 0;

    function renderFrame(ts) {
        if (isDestroyed) return;
        rafId = requestAnimationFrame(renderFrame);

        const dtSec = lastFrameTs > 0 ? Math.min(0.08, Math.max(0.001, (ts - lastFrameTs) / 1000)) : 0.0167;
        lastFrameTs = ts;

        const flightsSrc = map.getSource('flights');
        const flownSrc = map.getSource('routes-flown');
        const upSrc = map.getSource('routes-upcoming');
        const groundFlownSrc = map.getSource('routes-ground-flown');
        const groundUpSrc = map.getSource('routes-ground-upcoming');
        const holdSrc = map.getSource('routes-holding');
        const blockedDirectSrc = map.getSource('routes-blocked-direct');
        const tcasSrc = map.getSource('tcas-rings');
        const bankSrc = map.getSource('bank-rings');
        if (!flightsSrc || !flownSrc || !upSrc || !blockedDirectSrc) return;

        const nowMs = currentRadarNowMs();

        const shouldUpdateTrails = trailDirty || (ts - lastTrailTs >= 200); // ~5 Hz trail GeoJSON updates!
        if (shouldUpdateTrails) {
            lastTrailTs = ts;
            trailDirty = false;
        }

        const visible = filterFlights(snapshot.flights || []);
        const flightFeatures = [];
        const bankFeatures = [];
        const flownFeatures = shouldUpdateTrails ? [] : null;
        const upcomingFeatures = shouldUpdateTrails ? [] : null;
        const groundFlownFeatures = shouldUpdateTrails ? [] : null;
        const groundUpcomingFeatures = shouldUpdateTrails ? [] : null;
        const holdingFeatures = shouldUpdateTrails ? [] : null;
        const blockedDirectFeatures = shouldUpdateTrails ? [] : null;
        const tcasFeatures = shouldUpdateTrails ? [] : null;

        let selectedLive = null;
        const emitListNow = Boolean(onFlightsListUpdate && ts - lastListEmitTs >= 500);
        const enrichedList = emitListNow ? [] : null;
        const pulseRadius = 16 + Math.sin(ts / 220) * 6;
        const maxHeadingStepDeg = 90.0 * dtSec; // Max 90°/s visual slew rate on screen!

        for (const f of visible) {
            const live = evaluateFlightLive(f, nowMs);

            // Per-flight visual heading slew-rate smoothing so turns glide organically even at 240x!
            let displayHeading;
            if (!displayHeadingMap.has(f.id) || snapshot.is_paused) {
                displayHeading = live.heading;
            } else {
                const prevHdg = displayHeadingMap.get(f.id);
                const diffHdg = shortestAngleDelta(prevHdg, live.heading);
                displayHeading = wrapDeg(prevHdg + clamp(diffHdg, -maxHeadingStepDeg, maxHeadingStepDeg));
            }
            displayHeadingMap.set(f.id, displayHeading);
            live.displayHeading = displayHeading;
            live.enriched.live_heading = Math.round(displayHeading * 10) / 10;

            if (emitListNow) enrichedList.push(live.enriched);

            const isSelected = selectedFlightId === f.id;
            const isEmergency = Boolean(f.emergency_type || f.is_diverting || f.fuel?.is_mayday);
            const isAlert = Boolean(f.is_returning || isEmergency || f.is_holding || f.detour_distance_km > 0 || f.tcas_active);
            const palette = getTierPalette(currentTheme);
            const color = (f.is_returning || isEmergency)
                ? palette.returning
                : (f.is_holding
                    ? (currentTheme === 'light' ? '#D97706' : '#F59E0B')
                    : (f.is_ferry
                        ? palette.ferry
                        : (palette[f.tier] || palette.rival)));

            const labelPrefix = isEmergency
                ? 'SOS '
                : (f.tcas_active ? 'TCAS ' : (f.is_holding ? 'HOLD ' : (f.is_returning ? 'RTB ' : (f.is_ferry ? 'FERRY ' : (f.flight_mode === 'cargo' ? 'CARGO ' : '')))));
            const altTag = live.altFt > 400 ? `FL${Math.round(live.altFt / 100)}` : `${live.gsKts}kt`;

            flightFeatures.push({
                type: 'Feature',
                geometry: { type: 'Point', coordinates: live.pos },
                properties: {
                    id: f.id,
                    sprite: `plane-${f.icon_class || 'narrowbody'}-${f.tier || 'rival'}`,
                    heading: displayHeading,
                    bank_deg: live.bankDeg,
                    selected: isSelected,
                    label: ltrIsolate(`${labelPrefix}${f.flight_number} • ${altTag}`),
                },
            });

            // Subtle bank cue ring on selected or steeply banking aircraft
            if (isSelected && Math.abs(live.bankDeg) >= 5.0) {
                bankFeatures.push({
                    type: 'Feature',
                    geometry: { type: 'Point', coordinates: live.pos },
                    properties: { bank_deg: live.bankDeg },
                });
            }

            if (shouldUpdateTrails) {
                if (f.tcas_active) {
                    tcasFeatures.push({
                        type: 'Feature',
                        geometry: { type: 'Point', coordinates: live.pos },
                        properties: { radius: pulseRadius },
                    });
                }

                if (isSelected || showAllRoutes || isAlert) {
                    const cached = getCachedRouteGeom(f);
                    // 1. Permanently preserved flown_history trails (ZERO RTB / Diversion wipes!)
                    for (const histLine of cached.flownHistory) {
                        if (Array.isArray(histLine) && histLine.length >= 2) {
                            flownFeatures.push({
                                type: 'Feature',
                                geometry: { type: 'LineString', coordinates: histLine },
                                properties: { color, selected: isSelected, alert: isAlert },
                            });
                        }
                    }

                    // 2. Segment-indexed slicing (fixes +68 km HOLDING spike & separates ground lines at zoom >= 12!)
                    const { flownAir, upcomingAir, flownGround, upcomingGround } = sliceCachedRouteAtSegment(
                        cached,
                        live.segIdx,
                        live.segDistKm,
                        live.pos
                    );
                    for (const line of flownAir) {
                        flownFeatures.push({
                            type: 'Feature',
                            geometry: { type: 'LineString', coordinates: line },
                            properties: { color, selected: isSelected, alert: isAlert },
                        });
                    }
                    for (const line of upcomingAir) {
                        upcomingFeatures.push({
                            type: 'Feature',
                            geometry: { type: 'LineString', coordinates: line },
                            properties: { color, selected: isSelected, alert: isAlert },
                        });
                    }
                    for (const line of flownGround) {
                        groundFlownFeatures.push({
                            type: 'Feature',
                            geometry: { type: 'LineString', coordinates: line },
                            properties: { color, selected: isSelected, alert: isAlert },
                        });
                    }
                    for (const line of upcomingGround) {
                        groundUpcomingFeatures.push({
                            type: 'Feature',
                            geometry: { type: 'LineString', coordinates: line },
                            properties: { color, selected: isSelected, alert: isAlert },
                        });
                    }

                    // 3. Holding racetrack ovals
                    for (const loopCoords of cached.holdingLoops) {
                        if (loopCoords.length >= 4) {
                            holdingFeatures.push({
                                type: 'Feature',
                                geometry: { type: 'LineString', coordinates: loopCoords },
                                properties: {},
                            });
                        }
                    }
                }

                if (isSelected && f.detour_distance_km > 0 && !f.is_returning && !f.is_diverting) {
                    blockedDirectFeatures.push({
                        type: 'Feature',
                        geometry: { type: 'LineString', coordinates: buildDirectGreatCircle(f.origin, f.destination, 36) },
                        properties: {},
                    });
                }
            }

            if (isSelected) {
                selectedLive = live;
            }
        }

        // 60fps Marker Update!
        flightsSrc.setData({ type: 'FeatureCollection', features: flightFeatures });
        if (bankSrc) bankSrc.setData({ type: 'FeatureCollection', features: bankFeatures });

        // 5Hz Trail GeoJSON Update!
        if (shouldUpdateTrails) {
            flownSrc.setData({ type: 'FeatureCollection', features: flownFeatures });
            upSrc.setData({ type: 'FeatureCollection', features: upcomingFeatures });
            if (groundFlownSrc) groundFlownSrc.setData({ type: 'FeatureCollection', features: groundFlownFeatures });
            if (groundUpSrc) groundUpSrc.setData({ type: 'FeatureCollection', features: groundUpcomingFeatures });
            if (holdSrc) holdSrc.setData({ type: 'FeatureCollection', features: holdingFeatures });
            blockedDirectSrc.setData({ type: 'FeatureCollection', features: blockedDirectFeatures });
            if (tcasSrc) tcasSrc.setData({ type: 'FeatureCollection', features: tcasFeatures });
        }

        if (emitListNow) {
            lastListEmitTs = ts;
            onFlightsListUpdate(enrichedList);
        }

        if (selectedLive) {
            // Critically-damped smooth jumpTo camera follow (ZERO easeTo fighting!)
            if (followFlight) {
                const targetLng = selectedLive.pos[0];
                const targetLat = selectedLive.pos[1];
                if (!camState.initialized || haversineKm(camState.lat, camState.lng, targetLat, targetLng) > 1500) {
                    const c = map.getCenter();
                    camState.lng = c.lng;
                    camState.lat = c.lat;
                    camState.vLng = 0;
                    camState.vLat = 0;
                    camState.initialized = true;
                }
                const omega = 8.0; // Natural frequency (rad/s) for critically-damped spring (zeta = 1)
                const eLng = camState.lng - targetLng;
                const eLat = camState.lat - targetLat;
                const exp = Math.exp(-omega * dtSec);
                const newLng = targetLng + (eLng + (camState.vLng + omega * eLng) * dtSec) * exp;
                const newLat = targetLat + (eLat + (camState.vLat + omega * eLat) * dtSec) * exp;
                camState.vLng = (camState.vLng - omega * (camState.vLng + omega * eLng) * dtSec) * exp;
                camState.vLat = (camState.vLat - omega * (camState.vLat + omega * eLat) * dtSec) * exp;
                camState.lng = newLng;
                camState.lat = newLat;
                map.jumpTo({ center: [camState.lng, camState.lat] });
            }

            // Expose live HUD telemetry cleanly to Alpine (~10 Hz to avoid DOM thrash while staying crisp)
            if (ts - lastHudEmitTs >= 100) {
                lastHudEmitTs = ts;
                if (onSelectFlight) onSelectFlight(selectedLive.enriched, true);
                window.dispatchEvent(new CustomEvent('radar-telemetry-updated', {
                    detail: {
                        flight_id: selectedLive.enriched.id,
                        vs_fpm: selectedLive.vsFpm,
                        ias_kts: selectedLive.iasKts,
                        tas_kts: selectedLive.tasKts,
                        gs_kts: selectedLive.gsKts,
                        mach: selectedLive.mach,
                        wind_kts: selectedLive.windKts,
                        bank_deg: selectedLive.bankDeg,
                        alt_ft: selectedLive.altFt,
                        heading_deg: selectedLive.heading,
                        phase: selectedLive.phase,
                    },
                }));
            }
        }
    }

    async function fetchSnapshot(forceFull = false) {
        if (isDestroyed) return null;
        const reqStart = Date.now();
        try {
            const hasStaticCache = cachedAirportRunways.size > 0 && cachedDiversionAirports.length > 0;
            const useCompact = !forceFull && hasStaticCache;
            let requestUrl = snapshotUrl;
            if (useCompact) {
                const rvEntries = [];
                for (const fl of (snapshot.flights || [])) {
                    if (fl && fl.id && fl.trajectory) {
                        const rv = Number(fl.route_version || 1);
                        const endMs = Number(fl.trajectory_end_ms || fl.trajectory?.end_ms || fl.landed_at_ms || 0);
                        rvEntries.push(`${fl.id}:${rv}:${endMs}`);
                    }
                }
                const sep = snapshotUrl.includes('?') ? '&' : '?';
                requestUrl = `${snapshotUrl}${sep}compact=1${rvEntries.length > 0 ? `&rv=${encodeURIComponent(rvEntries.join(','))}` : ''}`;
            }

            const { data } = await window.axios.get(requestUrl);
            if (isDestroyed) return null;
            const reqEnd = Date.now();
            const rttMs = Math.max(0, reqEnd - reqStart);

            // Hydrate static geometry cache or merge compact delta payload seamlessly
            if (data.compact) {
                let missingTrajectory = false;
                const prevFlightsById = new Map((snapshot.flights || []).map((f) => [f.id, f]));

                if (Array.isArray(data.airports)) {
                    for (const ap of data.airports) {
                        if (!ap.runway && cachedAirportRunways.has(ap.id)) {
                            ap.runway = cachedAirportRunways.get(ap.id);
                        }
                    }
                }

                if (!Array.isArray(data.diversion_airports)) {
                    const metars = data.metars || {};
                    data.diversion_airports = cachedDiversionAirports.map((d) => ({
                        ...d,
                        metar: metars[d.iata] ?? d.metar ?? null,
                    }));
                }

                if (Array.isArray(data.flights)) {
                    for (const fl of data.flights) {
                        if (fl.trajectory_unchanged) {
                            const prev = prevFlightsById.get(fl.id);
                            if (prev && prev.trajectory) {
                                fl.trajectory = prev.trajectory;
                                fl.flown_history = prev.flown_history || [];
                            } else {
                                missingTrajectory = true;
                            }
                        }
                    }
                }

                if (missingTrajectory && !forceFull) {
                    return fetchSnapshot(true);
                }
            } else {
                hydrateStaticCache(data);
            }

            if (typeof data.server_now_ms === 'number') {
                // RTT-compensated clock offset + low-pass filter (alpha = 0.15, max ±40ms step)
                // Eliminates ±11 km 10s poll teleports at 240x!
                const measuredOffset = data.server_now_ms - (reqStart + rttMs * 0.5);
                if (!hasClockSync || data.is_paused || Math.abs(measuredOffset - serverOffsetMs) > 5000) {
                    serverOffsetMs = measuredOffset;
                    hasClockSync = true;
                } else {
                    const step = clamp((measuredOffset - serverOffsetMs) * 0.15, -40, 40);
                    serverOffsetMs += step;
                }
            }

            snapshot = data;
            snapshotFetchedAtMs = reqEnd;
            trailDirty = true;
            pruneCaches();
            updateAirportsAndZonesSources();
            detectAudioAndEventsOnSnapshot(data);
            emitLiveFlightsList(currentRadarNowMs());
            if (onConnectionError) onConnectionError(false);
            if (onStateUpdate) onStateUpdate(data);
            return data;
        } catch (_) {
            if (onConnectionError) onConnectionError(true);
            return null;
        }
    }

    let activeStyleLoadHandler = null;
    let mapListenersBound = false;
    let hydratedEpoch = -1;

    function bindMapInteractionsAndLoop() {
        if (mapListenersBound || isDestroyed) return;
        mapListenersBound = true;

        map.on('click', 'flights-icons', (e) => {
            const feat = e.features?.[0];
            if (!feat) return;
            selectFlightInternal(Number(feat.properties.id), false);
        });

        map.on('click', 'airports-dot', (e) => {
            const feat = e.features?.[0];
            if (!feat) return;
            const id = Number(feat.properties.id);
            const ap = (snapshot.airports || []).find((x) => x.id === id);
            if (ap && onSelectAirport) onSelectAirport(ap);
        });

        map.on('click', 'diversion-airports-dot', (e) => {
            const feat = e.features?.[0];
            if (!feat) return;
            const id = Number(feat.properties.id);
            const divAp = (snapshot.diversion_airports || []).find((x) => x.id === id);
            if (divAp) {
                window.dispatchEvent(new CustomEvent('radar-diversion-airport-clicked', { detail: divAp }));
            }
        });

        map.on('mouseenter', 'flights-icons', () => { map.getCanvas().style.cursor = 'pointer'; });
        map.on('mouseleave', 'flights-icons', () => { map.getCanvas().style.cursor = ''; });
        map.on('mouseenter', 'airports-dot', () => { map.getCanvas().style.cursor = 'pointer'; });
        map.on('mouseleave', 'airports-dot', () => { map.getCanvas().style.cursor = ''; });
        map.on('mouseenter', 'diversion-airports-dot', () => { map.getCanvas().style.cursor = 'pointer'; });
        map.on('mouseleave', 'diversion-airports-dot', () => { map.getCanvas().style.cursor = ''; });

        if (!rafId) {
            rafId = requestAnimationFrame(renderFrame);
        }
    }

    async function hydrateStyleLayers(themeKey, expectedEpoch) {
        if (isDestroyed || expectedEpoch !== styleEpoch || hydratedEpoch === expectedEpoch) return;
        hydratedEpoch = expectedEpoch;
        await registerSprites(true, themeKey, expectedEpoch);
        if (isDestroyed || expectedEpoch !== styleEpoch) return;
        ensureLayers();
        updateAirportsAndZonesSources();
        trailDirty = true;
        lastTrailTs = 0;
        emitLiveFlightsList(currentRadarNowMs());
        scheduleMapResize();
        bindMapInteractionsAndLoop();
        try { map.triggerRepaint(); } catch (_) {}
    }

    map.on('load', () => {
        hydrateStyleLayers(currentTheme, styleEpoch);
    });

    function selectFlightInternal(id, shouldFlyTo) {
        const f = (snapshot.flights || []).find((x) => x.id === id);
        if (!f) return;
        selectedFlightId = id;
        trailDirty = true;
        camState.initialized = false;
        updateRivalHighlightLayer();
        updateDiversionAirportsLayer();

        const nowMs = snapshot.is_paused ? (snapshot.server_now_ms || Date.now()) : (Date.now() + serverOffsetMs);
        const live = evaluateFlightLive(f, nowMs);
        if (shouldFlyTo) {
            const isOnGroundPhase = ['onboarding', 'pushback', 'taxi_out', 'lineup', 'takeoff', 'landing', 'taxi_in', 'offboarding'].includes(live.phaseKey);
            map.flyTo({
                center: live.pos,
                zoom: isOnGroundPhase ? 13.8 : Math.min(6.0, Math.max(map.getZoom(), 4.2)),
                duration: 850,
            });
        }
        if (onSelectFlight) onSelectFlight(live.enriched, false);
    }

    // Echo Private Channels (Reverb real-time push with standardized snake_case payloads + graceful polling fallback)
    const handleEchoAtcCreated = (payload, sourceTag) => {
        const reqId = payload?.id ?? null;
        const isDuplicate = Boolean(reqId && seenAtcReqIds.has(reqId));
        if (!isDuplicate) {
            if (reqId) seenAtcReqIds.add(reqId);
            if (payload?.is_emergency) audio.playMaydayChime();
            else audio.playTowerRequestChime();
            window.dispatchEvent(new CustomEvent('radar-atc-request-created', { detail: { request: payload, source: sourceTag } }));
        }
        fetchSnapshot();
    };

    const handleEchoEmergencyDeclared = (payload, sourceTag) => {
        const eKey = (payload?.flight_id && payload?.emergency_type)
            ? `${payload.flight_id}:${payload.emergency_type}`
            : null;
        const isDuplicate = Boolean(eKey && seenEmergencyKeys.has(eKey));
        if (!isDuplicate) {
            if (eKey) seenEmergencyKeys.add(eKey);
            audio.playMaydayChime();
            window.dispatchEvent(new CustomEvent('radar-emergency-declared', { detail: { emergency: payload, source: sourceTag } }));
        }
        fetchSnapshot();
    };

    if (window.Echo && matchId) {
        try {
            echoMatchChannel = window.Echo.private(`match.${matchId}`);
            echoMatchChannel
                .listen('.match.ticked', () => fetchSnapshot())
                .listen('.atc.request.created', (payload) => handleEchoAtcCreated(payload, 'echo'))
                .listen('.atc.request.resolved', (payload) => {
                    audio.playRadioSquelch();
                    window.dispatchEvent(new CustomEvent('radar-atc-request-resolved', { detail: { request: payload, source: 'echo' } }));
                    fetchSnapshot();
                })
                .listen('.flight.emergency.declared', (payload) => handleEchoEmergencyDeclared(payload, 'echo'));

            if (airlineId) {
                echoAirlineChannel = window.Echo.private(`airline.${airlineId}`);
                echoAirlineChannel
                    .listen('.atc.request.created', (payload) => handleEchoAtcCreated(payload, 'echo-airline'))
                    .listen('.atc.request.resolved', (payload) => {
                        audio.playRadioSquelch();
                        window.dispatchEvent(new CustomEvent('radar-atc-request-resolved', { detail: { request: payload, source: 'echo-airline' } }));
                        fetchSnapshot();
                    })
                    .listen('.flight.emergency.declared', (payload) => handleEchoEmergencyDeclared(payload, 'echo-airline'));
            }
        } catch (_) {
            // Polling fallback handles updates seamlessly
        }
    }
    pollTimer = setInterval(fetchSnapshot, 10000);

    // Custom browser event listeners (UI <-> Radar Audio & Alerts)
    const onToggleAudioEvent = (e) => {
        if (typeof e?.detail?.muted === 'boolean') {
            audio.setMuted(e.detail.muted);
        } else {
            audio.toggleMute();
        }
    };
    const onExternalAtcReqEvent = (e) => {
        if (e?.detail?.source === 'snapshot' || e?.detail?.source === 'echo' || e?.detail?.source === 'echo-airline') return;
        if (e?.detail?.is_emergency) audio.playMaydayChime();
        else audio.playTowerRequestChime();
        fetchSnapshot();
    };
    const onExternalEmergencyEvent = (e) => {
        if (e?.detail?.source === 'snapshot' || e?.detail?.source === 'echo' || e?.detail?.source === 'echo-airline') return;
        audio.playMaydayChime();
        fetchSnapshot();
    };
    window.addEventListener('radar-toggle-audio', onToggleAudioEvent);
    window.addEventListener('radar-atc-request-created', onExternalAtcReqEvent);
    window.addEventListener('radar-emergency-declared', onExternalEmergencyEvent);

    // Announce initial audio mute state to Alpine UI
    window.dispatchEvent(new CustomEvent('radar-audio-state', { detail: { muted: audio.isMuted() } }));

    const onNavigateAway = () => {
        api.destroy();
    };

    const api = {
        setTheme(theme) {
            if (!BASEMAPS[theme] || theme === currentTheme) return;
            currentTheme = theme;
            const epoch = ++styleEpoch;
            if (activeStyleLoadHandler) {
                map.off('style.load', activeStyleLoadHandler);
                activeStyleLoadHandler = null;
            }
            const handler = () => {
                if (activeStyleLoadHandler === handler) {
                    activeStyleLoadHandler = null;
                }
                hydrateStyleLayers(currentTheme, epoch);
            };
            activeStyleLoadHandler = handler;
            // Register BEFORE setStyle() with diff:false so MapLibre v6 never fires style.load synchronously before listener attachment
            map.once('style.load', handler);
            map.setStyle(buildMapStyle(currentTheme), { diff: false });
        },
        setFilter(mode) {
            filterMode = mode;
            trailDirty = true;
            emitLiveFlightsList(currentRadarNowMs());
        },
        setShowRoutes(val) {
            showAllRoutes = Boolean(val);
            trailDirty = true;
        },
        setShowNoFlyZones(val) {
            showNoFlyZones = Boolean(val);
            updateAirportsAndZonesSources();
        },
        setShowNotams(val) {
            showNotams = Boolean(val);
            updateAirportsAndZonesSources();
        },
        setShowDiversions(val) {
            showDiversions = Boolean(val);
            updateDiversionAirportsLayer();
        },
        setShowStorms(val) {
            showStorms = Boolean(val);
            updateAirportsAndZonesSources();
        },
        setShowWind(val) {
            showWind = Boolean(val);
            updateAirportsAndZonesSources();
        },
        setAudioMuted(val) { return audio.setMuted(Boolean(val)); },
        toggleAudio() { return audio.toggleMute(); },
        isAudioMuted() { return audio.isMuted(); },
        setSearch(q) {
            searchQuery = q || '';
            trailDirty = true;
            emitLiveFlightsList(currentRadarNowMs());
        },
        setFollow(val) {
            followFlight = Boolean(val);
            camState.initialized = false;
        },
        selectFlightById(id, { flyTo = true } = {}) {
            selectFlightInternal(Number(id), flyTo);
        },
        clearSelection() {
            selectedFlightId = null;
            followFlight = false;
            camState.initialized = false;
            trailDirty = true;
            updateRivalHighlightLayer();
            updateDiversionAirportsLayer();
        },
        focusAirport(lng, lat) {
            map.flyTo({ center: [lng, lat], zoom: 5.2, duration: 900 });
        },
        focusRunway(lng, lat) {
            map.flyTo({ center: [lng, lat], zoom: 14.2, duration: 1000 });
        },
        focusCountry(lng, lat) {
            map.flyTo({ center: [lng, lat], zoom: 4.5, duration: 900 });
        },
        refreshNow() { return fetchSnapshot(); },
        destroy() {
            if (isDestroyed) return;
            isDestroyed = true;
            if (activeStyleLoadHandler) {
                try { map.off('style.load', activeStyleLoadHandler); } catch (_) {}
                activeStyleLoadHandler = null;
            }
            if (rafId) {
                cancelAnimationFrame(rafId);
                rafId = null;
            }
            if (resizeRafId) {
                cancelAnimationFrame(resizeRafId);
                resizeRafId = null;
            }
            if (pollTimer) {
                clearInterval(pollTimer);
                pollTimer = null;
            }
            if (resizeObserver) {
                resizeObserver.disconnect();
                resizeObserver = null;
            }
            window.removeEventListener('resize', scheduleMapResize);
            window.removeEventListener('orientationchange', scheduleMapResize);
            window.removeEventListener('radar-toggle-audio', onToggleAudioEvent);
            window.removeEventListener('radar-atc-request-created', onExternalAtcReqEvent);
            window.removeEventListener('radar-emergency-declared', onExternalEmergencyEvent);
            document.removeEventListener('livewire:navigating', onNavigateAway);
            if (window.Echo && matchId) {
                try { window.Echo.leave(`match.${matchId}`); } catch (_) {}
                if (airlineId) {
                    try { window.Echo.leave(`airline.${airlineId}`); } catch (_) {}
                }
            }
            audio.destroy();
            try { map.remove(); } catch (_) {}
            if (window.__fr24ActiveRadar === api) {
                window.__fr24ActiveRadar = null;
            }
        },
    };

    document.addEventListener('livewire:navigating', onNavigateAway);
    window.__fr24ActiveRadar = api;

    return api;
}
