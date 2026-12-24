/**
 * Airlines Command — Interactive DOM Spotlight Tour Engine
 * Pure zero-dependency RTL overlay (z-[60], strictly below z-[80] toast stack)
 * Hooks Livewire `livewire:navigated` for seamless multi-page 10-mission coaching.
 */

const STORAGE_KEY_PREFIX = 'airlines_tour_spotlight_step_';

class TourSpotlightEngine {
    constructor() {
        this.active = false;
        this.matchId = null;
        this.missions = [];
        this.stepIndex = 0;
        this.root = null;
        this.ring = null;
        this.backdrop = null;
        this.card = null;
        this.rafId = null;
        this.settleTimer = null;
        this._boundReposition = () => this.scheduleReposition();
        this._boundKeydown = (e) => this.handleKeydown(e);
        this._boundNavigated = () => this.handleNavigated();
        this._boundStopEvent = () => this.stop();
        this._booted = false;
    }

    boot() {
        if (this._booted) return;
        this._booted = true;
        window.addEventListener('resize', this._boundReposition, { passive: true });
        window.addEventListener('scroll', this._boundReposition, { passive: true, capture: true });
        window.addEventListener('keydown', this._boundKeydown);
        window.addEventListener('tour-spotlight-stop', this._boundStopEvent);
        document.addEventListener('livewire:navigated', this._boundNavigated);
    }

    storageKey(matchId) {
        return `${STORAGE_KEY_PREFIX}${matchId || 'global'}`;
    }

    syncMissions(missions, matchId) {
        this.boot();
        const wasActive = this.active;
        if (Array.isArray(missions) && missions.length > 0) {
            this.missions = missions;
        }
        if (matchId) {
            this.matchId = String(matchId);
        }

        // Resume persisted spotlight across Livewire wire:navigate transitions & resync live completion badges
        const saved = this.readSavedStep();
        if (saved !== null && this.missions.length > 0) {
            const clamped = Math.max(0, Math.min(this.missions.length - 1, saved));
            this.active = true;
            this.stepIndex = clamped;
            this.renderStep({ scroll: !wasActive });
        } else if (this.active) {
            this.renderStep({ scroll: false });
        }
    }

    start(missions, stepIndex = 0, matchId = null) {
        this.boot();
        if (Array.isArray(missions) && missions.length > 0) {
            this.missions = missions;
        }
        if (matchId) {
            this.matchId = String(matchId);
        }
        if (!this.missions.length) return;

        this.stepIndex = Math.max(0, Math.min(this.missions.length - 1, Number(stepIndex) || 0));
        this.active = true;
        this.saveStep(this.stepIndex);
        this.renderStep({ scroll: true });
    }

    goToStep(index) {
        if (!this.missions.length) return;
        this.stepIndex = Math.max(0, Math.min(this.missions.length - 1, Number(index) || 0));
        this.saveStep(this.stepIndex);
        this.renderStep({ scroll: true });
    }

    next() {
        if (this.stepIndex < this.missions.length - 1) {
            this.goToStep(this.stepIndex + 1);
        } else {
            this.stop();
        }
    }

    prev() {
        if (this.stepIndex > 0) {
            this.goToStep(this.stepIndex - 1);
        }
    }

    stop() {
        this.active = false;
        this.clearSavedStep();
        if (this.settleTimer) {
            clearTimeout(this.settleTimer);
            this.settleTimer = null;
        }
        if (this.rafId) {
            cancelAnimationFrame(this.rafId);
            this.rafId = null;
        }
        if (this.root && this.root.parentNode) {
            this.root.parentNode.removeChild(this.root);
        }
        this.root = null;
        this.ring = null;
        this.backdrop = null;
        this.card = null;
    }

    isActive() {
        return this.active;
    }

    saveStep(idx) {
        try {
            sessionStorage.setItem(this.storageKey(this.matchId), String(idx));
        } catch (_) {}
    }

    readSavedStep() {
        try {
            const raw = sessionStorage.getItem(this.storageKey(this.matchId));
            if (raw === null || raw === '') return null;
            const parsed = Number.parseInt(raw, 10);
            return Number.isFinite(parsed) ? parsed : null;
        } catch (_) {
            return null;
        }
    }

    clearSavedStep() {
        try {
            sessionStorage.removeItem(this.storageKey(this.matchId));
        } catch (_) {}
    }

    handleKeydown(e) {
        if (!this.active) return;
        if (e.key === 'Escape') {
            e.preventDefault();
            this.stop();
        }
    }

    handleNavigated() {
        if (!this.matchId) return;
        const saved = this.readSavedStep();
        if (saved === null) {
            if (this.active) this.stop();
            return;
        }
        // Let Livewire DOM settle on the new page, then lock spotlight onto the target
        if (this.settleTimer) clearTimeout(this.settleTimer);
        this.settleTimer = setTimeout(() => {
            if (this.missions.length > 0 && this.readSavedStep() !== null) {
                this.active = true;
                this.stepIndex = Math.max(0, Math.min(this.missions.length - 1, saved));
                this.renderStep({ scroll: true });
            }
        }, 220);
    }

    ensureElements() {
        if (this.root && document.body.contains(this.root)) return;

        const root = document.createElement('div');
        root.id = 'airlines-tour-spotlight-root';
        root.setAttribute('dir', 'rtl');
        root.className = 'fixed inset-0 z-[65] pointer-events-none';

        const backdrop = document.createElement('div');
        backdrop.className = 'fixed inset-0 bg-slate-950/65 transition-opacity duration-200 pointer-events-auto';
        backdrop.addEventListener('click', () => this.stop());

        const ring = document.createElement('div');
        ring.className = 'fixed rounded-2xl border-2 border-amber-400 pointer-events-none transition-all duration-200 ease-out';
        ring.style.boxShadow = '0 0 0 9999px rgba(2, 6, 23, 0.72), 0 0 0 4px rgba(251, 191, 36, 0.35), 0 0 28px rgba(251, 191, 36, 0.55)';

        const card = document.createElement('div');
        card.setAttribute('role', 'dialog');
        card.setAttribute('aria-modal', 'false');
        card.setAttribute('aria-label', 'راهنمای تعاملی مأموریت');
        card.className = 'fixed w-[min(92vw,370px)] rounded-2xl bg-base-100 text-base-content border-2 border-amber-400 shadow-2xl p-4 pointer-events-auto transition-all duration-200 space-y-3 text-xs';

        root.appendChild(backdrop);
        root.appendChild(ring);
        root.appendChild(card);
        document.body.appendChild(root);

        this.root = root;
        this.backdrop = backdrop;
        this.ring = ring;
        this.card = card;
    }

    findTargetElement(mission) {
        if (!mission || !mission.data_tour_target) return null;
        const primary = document.querySelector(`[data-tour="${CSS.escape(mission.data_tour_target)}"]`);
        if (primary && this.isVisible(primary)) return primary;

        // Secondary smart target for ATC step when Pilot Command Deck is visible
        if (mission.key === 'atc_interaction') {
            const deck = document.querySelector('[data-tour="pilot-command-deck"]');
            if (deck && this.isVisible(deck)) return deck;
        }
        return null;
    }

    isVisible(el) {
        if (!el) return false;
        const rect = el.getBoundingClientRect();
        return rect.width > 0 && rect.height > 0;
    }

    escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    renderStep({ scroll = false } = {}) {
        const mission = this.missions[this.stepIndex];
        if (!mission) {
            this.stop();
            return;
        }

        this.ensureElements();
        const target = this.findTargetElement(mission);

        if (target && scroll) {
            try {
                const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                target.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center', inline: 'nearest' });
            } catch (_) {}
            if (this.settleTimer) clearTimeout(this.settleTimer);
            this.settleTimer = setTimeout(() => this.positionElements(target), 280);
        }

        const total = this.missions.length;
        const stepNum = mission.step || (this.stepIndex + 1);
        const isDone = Boolean(mission.completed);
        const onCurrentPage = Boolean(target);
        const isLast = this.stepIndex >= total - 1;

        this.card.innerHTML = `
            <div class="flex items-start justify-between gap-2 border-b border-base-300 pb-2.5">
                <div class="space-y-1 min-w-0">
                    <div class="flex items-center gap-1.5 flex-wrap">
                        <span class="badge badge-warning badge-sm text-slate-950 font-black tabular-nums-ltr">گام ${stepNum}/${total}</span>
                        ${isDone
                            ? '<span class="badge badge-success badge-xs font-black">✓ تکمیل‌شده</span>'
                            : '<span class="badge badge-info badge-xs font-bold">مأموریت فعال</span>'}
                    </div>
                    <h4 class="font-black text-sm text-base-content leading-snug">${this.escapeHtml(mission.title_fa)}</h4>
                </div>
                <button type="button" data-tour-action="close" aria-label="بستن راهنما"
                        class="btn btn-sm btn-ghost btn-circle shrink-0 min-h-[44px] min-w-[44px]">✕</button>
            </div>

            <p class="text-[11.5px] text-base-content/85 leading-relaxed">${this.escapeHtml(mission.short_fa)}</p>

            <div class="p-2.5 rounded-xl bg-amber-500/10 border border-amber-500/35 text-[11px] text-base-content/90 leading-relaxed">
                <span class="font-black text-amber-700 dark:text-amber-400">نکته فرماندهی: </span>
                ${this.escapeHtml(mission.coach_tip_fa)}
            </div>

            ${!onCurrentPage && mission.url ? `
                <div class="p-2 rounded-xl bg-sky-500/10 border border-sky-500/35 text-[11px] text-sky-800 dark:text-cyan-200 font-bold">
                    بخش مربوط به این مأموریت در صفحه دیگری از مسابقه است. با دکمه زیر مستقیم وارد آن شوید تا المان موردنظر هایلایت شود.
                </div>
            ` : ''}

            <div class="flex flex-wrap items-center gap-2 pt-1">
                ${!onCurrentPage && mission.url ? `
                    <a href="${this.escapeHtml(mission.url)}" data-tour-action="navigate"
                       class="btn btn-warning btn-sm text-slate-950 font-black flex-1 min-h-[44px]">
                        برو به بخش مربوطه
                    </a>
                ` : ''}

                <div class="flex items-center gap-2 ${(!onCurrentPage && mission.url) ? 'w-full' : 'flex-1'}">
                    ${this.stepIndex > 0 ? `
                        <button type="button" data-tour-action="prev"
                                class="btn btn-ghost btn-sm border border-base-300 min-h-[44px] px-3.5 font-bold">
                            قبلی
                        </button>
                    ` : ''}
                    <button type="button" data-tour-action="next"
                            class="btn ${isLast ? 'btn-success' : 'btn-primary'} btn-sm font-black flex-1 min-h-[44px]">
                        ${isLast ? 'پایان تور ✓' : 'گام بعدی ←'}
                    </button>
                </div>
            </div>

            <div class="flex items-center justify-between gap-2 pt-2 border-t border-base-300 text-[11px]">
                <a href="${this.escapeHtml(mission.academy_url || '/academy')}" data-tour-action="academy"
                   class="font-bold text-amber-700 dark:text-amber-400 hover:underline truncate min-h-[44px] inline-flex items-center">
                    مطالعه عمیق در آکادمی پرواز
                </a>
                <button type="button" data-tour-action="dismiss"
                        class="text-base-content/75 hover:text-error font-bold shrink-0 cursor-pointer min-h-[44px] inline-flex items-center px-2">
                    توقف تور
                </button>
            </div>
        `;

        // Bind card controls
        this.card.querySelector('[data-tour-action="close"]')?.addEventListener('click', () => this.stop());
        this.card.querySelector('[data-tour-action="prev"]')?.addEventListener('click', () => this.prev());
        this.card.querySelector('[data-tour-action="next"]')?.addEventListener('click', () => this.next());
        this.card.querySelector('[data-tour-action="dismiss"]')?.addEventListener('click', () => {
            this.stop();
            window.dispatchEvent(new CustomEvent('onboarding-dismiss-requested'));
        });

        const navLink = this.card.querySelector('[data-tour-action="navigate"]');
        if (navLink && mission.url) {
            navLink.addEventListener('click', (e) => {
                this.saveStep(this.stepIndex);
                if (window.Livewire && typeof window.Livewire.navigate === 'function') {
                    e.preventDefault();
                    window.Livewire.navigate(mission.url);
                }
            });
        }

        const academyLink = this.card.querySelector('[data-tour-action="academy"]');
        if (academyLink && mission.academy_url) {
            academyLink.addEventListener('click', (e) => {
                this.stop();
                if (window.Livewire && typeof window.Livewire.navigate === 'function') {
                    e.preventDefault();
                    window.Livewire.navigate(mission.academy_url);
                }
            });
        }

        this.positionElements(target);
    }

    scheduleReposition() {
        if (!this.active) return;
        if (this.rafId) return;
        this.rafId = requestAnimationFrame(() => {
            this.rafId = null;
            const mission = this.missions[this.stepIndex];
            if (!mission) return;
            const target = this.findTargetElement(mission);
            this.positionElements(target);
        });
    }

    positionElements(target) {
        if (!this.card || !this.ring || !this.backdrop) return;

        const vw = window.innerWidth;
        const vh = window.innerHeight;
        const margin = 12;

        if (target && this.isVisible(target)) {
            const r = target.getBoundingClientRect();
            const pad = 8;
            const top = Math.max(4, r.top - pad);
            const left = Math.max(4, r.left - pad);
            const width = Math.min(vw - left - 4, r.width + pad * 2);
            const height = Math.min(vh - top - 4, r.height + pad * 2);

            // Use ring's massive box-shadow cutout; hide full backdrop so highlighted control stays clickable!
            this.backdrop.style.display = 'none';
            this.ring.style.display = 'block';
            this.ring.style.top = `${top}px`;
            this.ring.style.left = `${left}px`;
            this.ring.style.width = `${Math.max(24, width)}px`;
            this.ring.style.height = `${Math.max(24, height)}px`;

            const cardRect = this.card.getBoundingClientRect();
            const cw = cardRect.width || Math.min(vw - 24, 370);
            const ch = cardRect.height || 260;

            let cardTop = top + height + 14;
            if (cardTop + ch > vh - margin) {
                cardTop = top - ch - 14;
            }
            if (cardTop < margin) {
                cardTop = Math.max(margin, Math.min(vh - ch - margin, vh - ch - 16));
            }

            // Prefer aligning right edge with highlighted element in RTL
            let cardLeft = left + width - cw;
            cardLeft = Math.max(margin, Math.min(vw - cw - margin, cardLeft));

            this.card.style.top = `${Math.round(cardTop)}px`;
            this.card.style.left = `${Math.round(cardLeft)}px`;
            this.card.style.transform = 'none';
        } else {
            // Target is on another match route -> clean centered modal-like coaching card
            this.ring.style.display = 'none';
            this.backdrop.style.display = 'block';
            this.card.style.top = '50%';
            this.card.style.left = '50%';
            this.card.style.transform = 'translate(-50%, -50%)';
        }
    }
}

export const tourSpotlight = new TourSpotlightEngine();

export function initTourSpotlight() {
    tourSpotlight.boot();
    window.AirlinesTourSpotlight = tourSpotlight;
    return tourSpotlight;
}
