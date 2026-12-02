let connectionPromise;
let connectionUsers = 0;

function connectInbox() {
    const key = import.meta.env.VITE_REVERB_APP_KEY;
    const host = import.meta.env.VITE_REVERB_HOST;
    if (!key || !host) return Promise.resolve(null);

    connectionPromise ??= Promise.all([import('laravel-echo'), import('pusher-js')])
        .then(([{ default: Echo }, { default: Pusher }]) => {
            const secure = import.meta.env.VITE_REVERB_SCHEME !== 'http';
            const port = Number(import.meta.env.VITE_REVERB_PORT || (secure ? 443 : 80));
            return new Echo({
                broadcaster: 'reverb',
                key,
                withoutInterceptors: true,
                client: new Pusher(key, {
                    cluster: '',
                    wsHost: host,
                    wsPort: port,
                    wssPort: port,
                    forceTLS: secure,
                    enabledTransports: ['ws', 'wss'],
                    enableStats: false,
                    channelAuthorization: {
                        endpoint: '/broadcasting/auth',
                        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
                    },
                }),
            });
        }).catch(() => null);
    return connectionPromise;
}

export function createInbox(wire, recipient, mode, interval, connect = connectInbox) {
    let echo, channel, fallback, refreshTimer;
    let stopped = false;
    let subscribed = false;
    let pending = false;
    let refreshAgain = false;
    const channelName = `inbox.${recipient}`;

    const refresh = () => {
        if (stopped || document.hidden || !navigator.onLine || refreshTimer) return;
        if (pending) {
            refreshAgain = true;
            return;
        }
        refreshTimer = setTimeout(async () => {
            refreshTimer = null;
            pending = true;
            try {
                await wire.refreshInbox();
            } catch {
                // The next connection or polling tick can retry the refresh.
            } finally {
                pending = false;
                if (refreshAgain) {
                    refreshAgain = false;
                    refresh();
                }
            }
        }, 200);
    };

    const reconnect = ({ current }) => {
        if (current !== 'connected') subscribed = false;
    };
    const onSubscribed = () => {
        subscribed = true;
        refresh();
    };

    return {
        async init() {
            connectionUsers++;
            if (mode === 'hybrid') {
                fallback = setInterval(() => { if (!subscribed) refresh(); }, interval * 1000);
            }
            window.addEventListener('online', refresh);
            document.addEventListener('visibilitychange', refresh);
            echo = await connect();
            if (!echo || stopped) return;

            echo.connector.pusher.connection.bind('state_change', reconnect);
            channel = echo.private(channelName);
            channel.listen('.inbox.changed', refresh);
            channel.subscription.bind('pusher:subscription_succeeded', onSubscribed);
            if (channel.subscription.subscribed) onSubscribed();
        },
        destroy() {
            stopped = true;
            clearInterval(fallback);
            clearTimeout(refreshTimer);
            window.removeEventListener('online', refresh);
            document.removeEventListener('visibilitychange', refresh);
            channel?.stopListening('.inbox.changed', refresh);
            channel?.subscription.unbind('pusher:subscription_succeeded', onSubscribed);
            echo?.connector.pusher.connection.unbind('state_change', reconnect);
            if (--connectionUsers === 0) {
                connectionPromise?.then(client => client?.disconnect());
                connectionPromise = undefined;
            }
        },
    };
}

window.simpramInbox = createInbox;
