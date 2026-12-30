const CHECK_INTERVAL = 20_000;

// Compare with the version delivered alongside the rows, never with an unconfirmed check.
export function watchBookingBoard({ version, readVersion, onChange, onUnchanged, onFailure, onSessionExpired, checkNow = false }) {
    let timer;
    let pending;
    let stopped = false;

    const schedule = () => {
        if (!stopped && !document.hidden) timer = setTimeout(check, CHECK_INTERVAL);
    };

    async function check() {
        if (stopped || document.hidden || pending) return;

        const request = new AbortController();
        pending = request;
        try {
            const current = await readVersion(request.signal);
            if (request.signal.aborted) return;
            if (typeof current !== 'string' || !current) throw new Error('Missing board version');
            if (current === version) onUnchanged();
            else onChange();
        } catch (error) {
            if (request.signal.aborted) return;
            if (error?.response?.status === 401) {
                // A background request cannot sign staff in. Wait for their explicit reload.
                stopped = true;
                onSessionExpired();
                return;
            }
            onFailure();
        } finally {
            if (pending === request) {
                pending = null;
                schedule();
            }
        }
    }

    function visibilityChanged() {
        clearTimeout(timer);
        pending?.abort();
        pending = null;
        if (!document.hidden) check();
    }

    document.addEventListener('visibilitychange', visibilityChanged);
    if (checkNow) check();
    else schedule();

    return () => {
        stopped = true;
        clearTimeout(timer);
        pending?.abort();
        pending = null;
        document.removeEventListener('visibilitychange', visibilityChanged);
    };
}
