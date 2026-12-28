@if (auth()->check() && ! auth()->user()->isBorrower() && config('broadcasting.default') === 'reverb' && filled(config('broadcasting.connections.reverb.key')))
@php
    $lkReverbPublicHost = config('broadcasting.connections.reverb.public.host');
    $lkReverbPublicPort = config('broadcasting.connections.reverb.public.port');
    $lkReverbPublicScheme = config('broadcasting.connections.reverb.public.scheme');
    $lkCanAccessMonitor = \App\Services\DeviceAgentReleaseService::canAccessMonitor(auth()->user());
@endphp
<script src="/js/vendor/pusher.min.js?v=8.4.0"></script>
<script src="/js/vendor/laravel-echo.iife.js?v=2.6.3"></script>
<script>
(function () {
    var KEY = @json(config('broadcasting.connections.reverb.key'));
    var PUBLIC_HOST = @json($lkReverbPublicHost ?: null);
    var PUBLIC_PORT = @json($lkReverbPublicPort !== null && $lkReverbPublicPort !== '' ? (int) $lkReverbPublicPort : null);
    var PUBLIC_SCHEME = @json($lkReverbPublicScheme ?: null);
    var CAN_MONITOR = @json($lkCanAccessMonitor);
    var CSRF_TOKEN = @json(csrf_token());
    var booted = false;

    function clearBrokenEchoGlobal() {
        if (window.Echo && typeof window.Echo.private !== 'function') {
            try {
                window.Echo = undefined;
            } catch (e) {}
        }
    }

    function boot() {
        if (booted) return;
        if (!KEY) {
            clearBrokenEchoGlobal();
            return;
        }
        if (!window.Pusher || !window.Echo) {
            clearBrokenEchoGlobal();
            return;
        }
        booted = true;

        try {
            var isHttps = PUBLIC_SCHEME
                ? PUBLIC_SCHEME === 'https'
                : window.location.protocol === 'https:';
            var wsHost = PUBLIC_HOST || window.location.hostname;
            var wsPort = PUBLIC_PORT || (isHttps ? 443 : 80);

            var echo = null;
            if (typeof window.Echo.private === 'function') {
                echo = window.Echo;
            } else {
                var EchoCtor = (window.Echo && window.Echo.default) ? window.Echo.default : window.Echo;
                if (typeof EchoCtor !== 'function') {
                    clearBrokenEchoGlobal();
                    return;
                }

                echo = new EchoCtor({
                    broadcaster: 'reverb',
                    key: KEY,
                    wsHost: wsHost,
                    wsPort: wsPort,
                    wssPort: wsPort,
                    forceTLS: isHttps,
                    enabledTransports: ['ws', 'wss'],
                    authEndpoint: '/broadcasting/auth',
                    auth: {
                        headers: {
                            'X-CSRF-TOKEN': CSRF_TOKEN,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    },
                });
                window.Echo = echo;
            }

            try {
                window.dispatchEvent(new Event('EchoLoaded'));
            } catch (err) {}

            echo.channel('latekaje-lab').listen('.loan.activity', function (e) {
                try {
                    if (window.Livewire) {
                        Livewire.all().forEach(function (c) {
                            try { c.$refresh(); } catch (err) {}
                        });
                    }
                } catch (err) {}

                var msg = e.kind === 'return'
                    ? @json(__('loans.ws_toast_return')).replace(':borrower', e.borrower_name).replace(':code', e.itemCode)
                    : @json(__('loans.ws_toast_borrow')).replace(':borrower', e.borrower_name).replace(':group', e.group).replace(':code', e.itemCode);
                toast(msg);
            });

            if (CAN_MONITOR) {
                var monitorRefreshTimer = null;
                echo.private('device-monitor').listen('.monitor.updated', function () {
                    if (window.location.pathname.indexOf('/admin/device-monitor') === -1) {
                        return;
                    }
                    if (document.querySelector('.lk-dm-modal-backdrop')) {
                        return;
                    }
                    clearTimeout(monitorRefreshTimer);
                    monitorRefreshTimer = setTimeout(function () {
                        if (document.querySelector('.lk-dm-modal-backdrop')) {
                            return;
                        }
                        try {
                            if (window.Livewire) {
                                Livewire.all().forEach(function (c) {
                                    try { c.$refresh(); } catch (err) {}
                                });
                            }
                        } catch (err) {}
                    }, 800);
                });
            }
        } catch (err) {
            clearBrokenEchoGlobal();
        }
    }

    function toast(msg) {
        var box = document.getElementById('latekaje-ws-toasts');
        if (!box) {
            box = document.createElement('div');
            box.id = 'latekaje-ws-toasts';
            box.style.cssText = 'position:fixed;bottom:16px;right:16px;z-index:9999;display:flex;flex-direction:column;gap:8px;max-width:min(360px,90vw);';
            document.body.appendChild(box);
        }
        var el = document.createElement('div');
        el.className = 'lk-toast';
        el.textContent = msg;
        box.appendChild(el);
        setTimeout(function () { el.remove(); }, 6000);
    }

    // Jalankan sinkron segera setelah laravel-echo.iife.js dimuat agar window.Echo
    // sudah berupa instance (memiliki .private()) sebelum Filament/Livewire boot.
    boot();
})();
</script>
@endif
