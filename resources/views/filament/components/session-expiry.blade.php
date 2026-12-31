{{-- Session ended (long absence, computer asleep, signed out by an administrator): reload, which leads to the sign-in page and back here after signing in. --}}
<script>
    if (! window.bbSessionExpiry) {
        window.bbSessionExpiry = true;
        let leaving = false;
        const leave = () => {
            if (leaving) return;
            leaving = true;
            window.onbeforeunload = null;
            window.addEventListener('beforeunload', (e) => e.stopImmediatePropagation(), { capture: true });
            document.documentElement.style.visibility = 'hidden';
            window.location.reload();
        };

        const hook = () => window.Livewire.hook('request', ({ fail }) => fail(({ status, preventDefault }) => {
            if (status === 419 || status === 401) {
                preventDefault();
                leave();
            }
        }));
        window.Livewire ? hook() : document.addEventListener('livewire:init', hook, { once: true });

        // Coming back after a while: ask at once instead of waiting for the next click.
        const AWAY = 60000;
        let seen = Date.now();
        const check = () => {
            const away = Date.now() - seen;
            seen = Date.now();
            if (away < AWAY || document.querySelector('.fi-simple-layout')) return;
            fetch(@js(route('session.alive', absolute: false)), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
                .then((r) => { if (r.status === 401) leave(); })
                .catch(() => { seen = 0; }); // the network may still be waking up: try again at the next tick
        };
        setInterval(() => { if (! document.hidden) check(); }, 5000);
        document.addEventListener('visibilitychange', () => { if (! document.hidden) check(); });
        window.addEventListener('pageshow', (e) => { if (e.persisted) { seen = 0; check(); } });
    }
</script>
