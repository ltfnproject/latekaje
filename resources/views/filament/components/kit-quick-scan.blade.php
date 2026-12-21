<div
    class="lk-card"
    style="margin-bottom: 1rem;"
    x-data="{
        onBeep: null,
        onRefocus: null,
        refocusInput() {
            const el = document.getElementById('lk-kit-scan-input');
            if (!el) return;
            el.value = '';
            if (!window.latekajeIsMobileDevice || !window.latekajeIsMobileDevice()) {
                setTimeout(() => {
                    el.value = '';
                    el.focus();
                }, 50);
            }
        },
        init() {
            this.onBeep = () => {
                try {
                    const ctx = new (window.AudioContext || window.webkitAudioContext)();
                    const osc = ctx.createOscillator();
                    const gain = ctx.createGain();
                    osc.type = 'sine';
                    osc.frequency.value = 1046;
                    gain.gain.value = 0.08;
                    osc.connect(gain);
                    gain.connect(ctx.destination);
                    osc.start();
                    setTimeout(() => { osc.stop(); ctx.close(); }, 95);
                } catch (e) {}
                this.refocusInput();
            };

            this.onRefocus = () => {
                this.refocusInput();
            };

            window.addEventListener('lk-cart-beep', this.onBeep);
            window.addEventListener('lk-kit-scan-refocus', this.onRefocus);
        },
        destroy() {
            if (this.onBeep) window.removeEventListener('lk-cart-beep', this.onBeep);
            if (this.onRefocus) window.removeEventListener('lk-kit-scan-refocus', this.onRefocus);
        }
    }"
>
    <div class="lk-card-head">
        <div>
            <h3 class="lk-card-title">Scan Cepat Beruntun Isi Kit (Scan → Scan → Scan)</h3>
            <p class="lk-card-sub">
                Scan QR <strong>Unit Fisik</strong> (boleh kode pendek tanpa <code>TJKT-</code>, <strong>S/N Pabrik</strong>, atau <strong>MAC Address</strong> aktif) maupun <strong>Wadah Massal</strong> (scan ulang otomatis menambah qty).
            </p>
        </div>
    </div>

    <div class="lk-scan-bar">
        <input
            id="lk-kit-scan-input"
            type="text"
            wire:model="scanCode"
            wire:keydown.enter.prevent="scanAddToKit"
            placeholder="Scan QR / S/N / MAC Address via USB Scanner atau ketik kode lalu Enter..."
            autocomplete="off"
            class="lk-input lk-input-lg"
        />
        <button type="button" wire:click="scanAddToKit" class="lk-btn lk-btn-primary">
            + Tambah
        </button>
    </div>

    <div
        class="lk-cam-box"
        wire:ignore
        x-data="latekajeCartScanner('reader-kit-quick-scan', (code) => $wire.scanAddToKit(code), { inputId: 'lk-kit-scan-input', autoStart: false })"
    >
        <div class="lk-cam-toolbar">
            <button type="button" x-show="!running" @click="openCamera()" class="lk-btn">
                📷 Buka Kamera Scan QR
            </button>
            <button type="button" x-show="running" @click="stop()" class="lk-btn lk-btn-danger-outline">
                ⏹ Matikan Kamera
            </button>
            @include('filament.components.scanner-settings-modal')
            <select x-show="running && cameras.length > 1" x-model="cameraId" @change="restart()" class="lk-select lk-select-sm">
                <template x-for="c in cameras" :key="c.id">
                    <option :value="c.id" x-text="c.label || c.id"></option>
                </template>
            </select>
            <span class="lk-status-inline" x-text="status"></span>
        </div>
        <p class="lk-error" x-show="error" x-text="error"></p>
        <div id="reader-kit-quick-scan" class="lk-reader" x-show="running" style="margin-top: 0.65rem;"></div>
    </div>

    @if ($scanFeedback !== '')
        <div class="lk-alert lk-alert-{{ in_array($scanFeedbackType, ['success', 'warning', 'danger', 'info'], true) ? $scanFeedbackType : 'info' }}" style="margin-top: 0.75rem;">
            {{ $scanFeedback }}
        </div>
    @endif
</div>
