<?php

namespace App\Providers\Filament;

use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(\App\Filament\Auth\Login::class)
            ->profile()
            ->brandName('LATEKAJE · Inventaris TJKT')
            ->brandLogo(fn () => view('filament.components.brand-logo'))
            ->brandLogoHeight('2.6rem')
            ->favicon('/images/favicon.png?v=2')
            ->darkMode(true)
            ->defaultThemeMode(ThemeMode::Light)
            ->colors([
                'primary' => Color::Emerald,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([])
            ->navigationGroups([
                NavigationGroup::make(fn (): string => __('common.nav_group_transactions')),
                NavigationGroup::make(fn (): string => __('common.nav_group_master')),
                NavigationGroup::make(fn (): string => __('common.nav_group_reports')),
                NavigationGroup::make(fn (): string => __('common.nav_group_system')),
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                \App\Http\Middleware\EnforceSmartMaintenance::class,
            ])
            ->authMiddleware([
                \App\Http\Middleware\EnsureUserIsActive::class,
                Authenticate::class,
                \App\Http\Middleware\EnsurePasswordChanged::class,
            ])
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                function (): string {
                    $scan = json_encode([
                        'preparing' => __('scanner.preparing'),
                        'https_required' => __('scanner.https_required'),
                        'lib_failed' => __('scanner.lib_failed'),
                        'permission_denied' => __('scanner.permission_denied'),
                        'no_camera' => __('scanner.no_camera'),
                        'init_failed' => __('scanner.init_failed'),
                        'opening' => __('scanner.opening'),
                        'aim' => __('scanner.aim'),
                        'cam_fail' => __('scanner.cam_fail'),
                        'detected_ok' => __('scanner.detected_ok'),
                        'detected_noform' => __('scanner.detected_noform'),
                        'stopped' => __('scanner.stopped'),
                    ], JSON_UNESCAPED_UNICODE);

                    return '<script>window.LATEKAJE_SCAN=' . $scan . ';</script>'
                        . <<<'HTML'
                    <link rel="stylesheet" href="/css/latekaje.css?v=10" />
                    <script src="/js/vendor/html5-qrcode.min.js?v=2.3.8"></script>
                    <style>
                    #reader-loan-inline, #reader-table-return, #reader-checkout-cart, #reader-return-partial, #reader-scan-lookup, #reader-stock-opname { background: #000; }
                    </style>
                    <script>
                    window.latekajeQr = {
                        _pending: null,
                        _active: {},
                        ensureLib: function () {
                            if (window.Html5Qrcode) return Promise.resolve();
                            if (this._pending) return this._pending;
                            this._pending = new Promise(function (resolve, reject) {
                                var s = document.createElement('script');
                                s.src = '/js/vendor/html5-qrcode.min.js?v=2.3.8';
                                s.onload = function () { window.Html5Qrcode ? resolve() : reject(new Error('lib')); };
                                s.onerror = function () { reject(new Error('lib')); };
                                document.head.appendChild(s);
                            });
                            return this._pending;
                        }
                    };

                    function latekajeScanner(readerId, inputId) {
                        return {
                            scanner: null,
                            cameras: [],
                            cameraId: '',
                            status: LATEKAJE_SCAN.preparing,
                            error: '',
                            locked: false,
                            observer: null,
                            _gen: 0,
                            async init() {
                                const gen = (++this._gen);
                                const alive = () => gen === this._gen;
                                try {
                                    const prev = window.latekajeQr._active[readerId];
                                    if (prev && prev !== this) { await prev.stopQuiet(); }
                                } catch (e) {}
                                window.latekajeQr._active[readerId] = this;
                                const el = document.getElementById(readerId);
                                if (el) el.innerHTML = '';
                                if (!window.isSecureContext) {
                                    this.status = '';
                                    this.error = LATEKAJE_SCAN.https_required;
                                    return;
                                }
                                try {
                                    await window.latekajeQr.ensureLib();
                                } catch (e) {
                                    this.status = '';
                                    this.error = LATEKAJE_SCAN.lib_failed;
                                    return;
                                }
                                if (!alive()) return;
                                let cams = [];
                                try {
                                    cams = await Html5Qrcode.getCameras();
                                } catch (e) {
                                    this.status = '';
                                    this.error = LATEKAJE_SCAN.permission_denied;
                                    return;
                                }
                                if (!alive()) return;
                                if (!cams || !cams.length) {
                                    this.status = '';
                                    this.error = LATEKAJE_SCAN.no_camera;
                                    return;
                                }
                                this.cameras = cams;
                                const back = cams.find((c) => /back|rear|environment/i.test(c.label || ''));
                                this.cameraId = (back || cams[0]).id;
                                this.watchRemoval();
                                await this.start();
                            },
                            async start() {
                                const gen = this._gen;
                                this.error = '';
                                this.locked = false;
                                this.status = LATEKAJE_SCAN.opening;
                                const elw = document.getElementById(readerId);
                                const box = Math.max(160, Math.min(250, (elw ? elw.clientWidth : 300) - 32));
                                try {
                                    this.scanner = new Html5Qrcode(readerId);
                                } catch (e) {
                                    this.status = '';
                                    this.error = LATEKAJE_SCAN.init_failed;
                                    return;
                                }
                                try {
                                    await this.scanner.start(
                                        this.cameraId,
                                        { fps: 10, qrbox: { width: box, height: box } },
                                        (txt) => this.onScan(txt),
                                        () => {}
                                    );
                                    if (gen !== this._gen) { await this.stopQuiet(); return; }
                                    this.status = LATEKAJE_SCAN.aim;
                                } catch (e) {
                                    if (gen !== this._gen) return;
                                    this.status = '';
                                    this.error = LATEKAJE_SCAN.cam_fail.replace(':msg', ((e && e.message) || e));
                                }
                            },
                            async restart() { await this.stopQuiet(); await this.start(); },
                            async onScan(txt) {
                                if (this.locked) return;
                                this.locked = true;
                                const root = document.getElementById(inputId);
                                const input = root ? (root.tagName === 'INPUT' ? root : root.querySelector('input')) : null;
                                if (input) {
                                    input.focus();
                                    input.value = txt;
                                    input.dispatchEvent(new Event('input', { bubbles: true }));
                                    input.dispatchEvent(new Event('change', { bubbles: true }));
                                }
                                await this.stopQuiet();
                                this.status = input
                                    ? LATEKAJE_SCAN.detected_ok.replace(':code', txt)
                                    : LATEKAJE_SCAN.detected_noform.replace(':code', txt);
                            },
                            async stop() { await this.stopQuiet(); this.status = LATEKAJE_SCAN.stopped; },
                            async stopQuiet() {
                                try { if (this.scanner) { await this.scanner.stop(); this.scanner.clear(); } } catch (e) {}
                                this.scanner = null;
                                if (window.latekajeQr._active[readerId] === this) delete window.latekajeQr._active[readerId];
                            },
                            watchRemoval() {
                                const self = this;
                                try { if (self.observer) self.observer.disconnect(); } catch (e) {}
                                this.observer = new MutationObserver(function () {
                                    if (!document.getElementById(readerId)) {
                                        self._gen++;
                                        self.stopQuiet();
                                        if (self.observer) self.observer.disconnect();
                                    }
                                });
                                this.observer.observe(document.body, { childList: true, subtree: true });
                            }
                        };
                    }

                    function latekajeIsMobileDevice() {
                        try {
                            const coarse = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
                            const ua = /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent || '');
                            return Boolean(coarse || ua);
                        } catch (e) {
                            return false;
                        }
                    }
                    window.latekajeIsMobileDevice = latekajeIsMobileDevice;

                    window.latekajeStopAllScanners = async function () {
                        const active = (window.latekajeQr && window.latekajeQr._active) || {};
                        const jobs = Object.keys(active).map((k) => {
                            try {
                                const inst = active[k];
                                return inst && typeof inst.stop === 'function' ? inst.stop() : null;
                            } catch (e) {
                                return null;
                            }
                        });
                        try { await Promise.all(jobs); } catch (e) {}
                    };

                    function latekajeCartScanner(readerId, onDetected, options) {
                        const opts = options || {};
                        return {
                            scanner: null,
                            cameras: [],
                            cameraId: '',
                            running: false,
                            isMobile: false,
                            status: '',
                            error: '',
                            lastCode: '',
                            lastAt: 0,
                            observer: null,
                            _gen: 0,
                            _inited: false,
                            init() {
                                if (this._inited) return;
                                this._inited = true;
                                this.isMobile = latekajeIsMobileDevice();
                                this.watchRemoval();
                                const autoStart = opts.autoStart !== false;
                                if (this.isMobile && autoStart && window.isSecureContext) {
                                    this.openCamera();
                                } else if (!this.isMobile && opts.inputId) {
                                    setTimeout(() => {
                                        const el = document.getElementById(opts.inputId);
                                        if (el) el.focus();
                                    }, 80);
                                }
                            },
                            async openCamera() {
                                const gen = (++this._gen);
                                this.error = '';
                                this.status = LATEKAJE_SCAN.preparing;
                                try {
                                    const prev = window.latekajeQr._active[readerId];
                                    if (prev && prev !== this) { await prev.stopQuiet(); }
                                } catch (e) {}
                                window.latekajeQr._active[readerId] = this;
                                if (!window.isSecureContext) {
                                    this.status = '';
                                    this.error = LATEKAJE_SCAN.https_required;
                                    return;
                                }
                                try {
                                    await window.latekajeQr.ensureLib();
                                } catch (e) {
                                    this.status = '';
                                    this.error = LATEKAJE_SCAN.lib_failed;
                                    return;
                                }
                                if (gen !== this._gen) return;
                                let cams = [];
                                try {
                                    cams = await Html5Qrcode.getCameras();
                                } catch (e) {
                                    this.status = '';
                                    this.error = LATEKAJE_SCAN.permission_denied;
                                    return;
                                }
                                if (gen !== this._gen) return;
                                if (!cams || !cams.length) {
                                    this.status = '';
                                    this.error = LATEKAJE_SCAN.no_camera;
                                    return;
                                }
                                this.cameras = cams;
                                const back = cams.find((c) => /back|rear|environment/i.test(c.label || ''));
                                this.cameraId = (back || cams[0]).id;
                                this.running = true;
                                await new Promise((r) => setTimeout(r, 60));
                                await this.start();
                            },
                            async start() {
                                const gen = this._gen;
                                this.error = '';
                                this.status = LATEKAJE_SCAN.opening;
                                const el = document.getElementById(readerId);
                                if (!el) return;
                                el.innerHTML = '';
                                const box = Math.max(160, Math.min(250, (el.clientWidth || 300) - 32));
                                try {
                                    this.scanner = new Html5Qrcode(readerId);
                                    await this.scanner.start(
                                        this.cameraId,
                                        { fps: 10, qrbox: { width: box, height: box } },
                                        (txt) => this.handleScan(txt),
                                        () => {}
                                    );
                                    if (gen !== this._gen) { await this.stop(); return; }
                                    this.status = 'Kamera aktif — arahkan QR secara beruntun.';
                                } catch (e) {
                                    this.running = false;
                                    this.status = '';
                                    this.error = LATEKAJE_SCAN.cam_fail.replace(':msg', ((e && e.message) || e));
                                }
                            },
                            async restart() { await this.stopQuiet(); this.running = true; await this.start(); },
                            handleScan(txt) {
                                const now = Date.now();
                                if (txt === this.lastCode && (now - this.lastAt) < 1800) return;
                                if ((now - this.lastAt) < 700) return;
                                this.lastCode = txt;
                                this.lastAt = now;
                                this.status = 'Terbaca: ' + txt + ' — siap scan berikutnya.';
                                try { onDetected(txt); } catch (e) {}
                                setTimeout(() => {
                                    if (!this.running) return;
                                    const vid = document.getElementById(readerId)?.querySelector('video');
                                    if (vid && vid.paused) {
                                        vid.play().catch(() => {});
                                    }
                                }, 180);
                            },
                            async stop() { this._gen++; await this.stopQuiet(); this.running = false; this.status = ''; },
                            async stopQuiet() {
                                try { if (this.scanner) { await this.scanner.stop(); this.scanner.clear(); } } catch (e) {}
                                this.scanner = null;
                                if (window.latekajeQr._active[readerId] === this) delete window.latekajeQr._active[readerId];
                            },
                            watchRemoval() {
                                const self = this;
                                try { if (self.observer) self.observer.disconnect(); } catch (e) {}
                                this.observer = new MutationObserver(function () {
                                    if (!document.getElementById(readerId)) {
                                        self._gen++;
                                        self.stopQuiet();
                                        if (self.observer) self.observer.disconnect();
                                    }
                                });
                                this.observer.observe(document.body, { childList: true, subtree: true });
                            }
                        };
                    }
                    </script>
                    HTML;
                }
            )
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                static fn () => view('filament.components.theme-toggle'),
            )
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE,
                static function (): string {
                    $toggle = '<div class="lk-auth-theme-floating">'.view('filament.components.theme-toggle')->render().'</div>';

                    if (! \App\Services\GovernanceService::isMaintenanceActive()) {
                        return $toggle;
                    }

                    return $toggle
                        .'<div style="margin-bottom:1rem;padding:0.75rem 1rem;border-radius:10px;border:1px solid #f59e0b;background:#fef3c7;color:#92400e;font-size:0.84rem;font-weight:700;line-height:1.45;">'
                        .'Mode Perawatan sedang aktif. Login sementara dibuka khusus untuk Super Admin, KKK, dan Toolman.'
                        .'</div>';
                },
            )
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                static function (): string {
                    if (! \App\Services\GovernanceService::isMaintenanceActive()) {
                        return '';
                    }

                    $user = auth()->user();
                    if (! \App\Services\GovernanceService::canBypassMaintenance($user)) {
                        return '';
                    }

                    $manageLink = ($user && ($user->isSuperadmin() || $user->isKkk()))
                        ? ' <a href="'.e(url('/admin/setting')).'" style="margin-left:0.5rem;text-decoration:underline;font-weight:800;color:#78350f;">Kelola di Setting &rarr;</a>'
                        : '';

                    return '<div style="margin-bottom:1rem;padding:0.75rem 1rem;border-radius:10px;border:1px solid #f59e0b;background:#fef3c7;color:#92400e;font-size:0.86rem;font-weight:700;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:0.5rem;">'
                        .'<span>MODE PERAWATAN AKTIF &mdash; Umum &amp; Peminjam melihat halaman perawatan (503). Akses dibuka untuk Super Admin, KKK, &amp; Toolman.</span>'
                        .$manageLink
                        .'</div>';
                },
            )
            ->renderHook(
                PanelsRenderHook::BODY_END,
                static fn () => view('ws-listener'),
            )
            ->renderHook(
                PanelsRenderHook::FOOTER,
                fn (): string => Blade::render('<div class="lk-footer">LATEKAJE v4 © {{ date("Y") }} · TJKT SMK Walisongo Pecangaan</div>'),
            );
    }
}
