(() => {
    const { heartbeatUrl, csrfToken } = document.currentScript.dataset;
    const requestHeaders = { Accept: 'application/json' };

    function poll(update, interval, onlyWhenVisible = false) {
        let pending = false;
        let stopped = false;

        async function run() {
            if (pending || stopped || (onlyWhenVisible && document.hidden)) return;

            pending = true;
            try {
                stopped = (await update()) === false;
                if (stopped) window.clearInterval(timer);
            } catch {
                // Retry on the next interval if the connection is temporarily unavailable.
            } finally {
                pending = false;
            }
        }

        const timer = window.setInterval(run, interval);
        document.addEventListener('visibilitychange', run);
        window.addEventListener('pageshow', run);
        window.addEventListener('online', run);
        run();

        return run;
    }

    function sessionEnded(response) {
        return [401, 403, 419].includes(response.status);
    }

    poll(async () => {
        const response = await fetch(heartbeatUrl, {
            method: 'POST',
            headers: { ...requestHeaders, 'X-CSRF-TOKEN': csrfToken },
        });

        return !sessionEnded(response);
    }, 30000);

    if (!document.getElementById('userDirectory')) return;

    const dateFormatter = new Intl.DateTimeFormat('es-MX', {
        dateStyle: 'short',
        timeStyle: 'short',
        hourCycle: 'h23',
    });

    function setLastLogin(element, value) {
        element.dataset.lastLogin = value ?? '';
        element.textContent = value ? dateFormatter.format(new Date(value)) : 'Sin registro';
    }

    function setStatus(row, online) {
        const status = row.querySelector('[data-presence-state]');
        status.textContent = online === null ? 'Sin actualizar' : online ? 'En línea' : 'Desconectado';
        status.parentElement.classList.toggle('bg-emerald-50', online === true);
        status.parentElement.classList.toggle('text-emerald-700', online === true);
        status.parentElement.classList.toggle('bg-slate-100', online !== true);
        status.parentElement.classList.toggle('text-slate-600', online !== true);
    }

    function formatDirectoryDates() {
        document.querySelectorAll('#userDirectory [data-last-login]').forEach(element => {
            setLastLogin(element, element.dataset.lastLogin);
        });
    }

    formatDirectoryDates();

    const refresh = poll(async () => {
        const directory = document.getElementById('userDirectory');
        const rows = Array.from(directory.querySelectorAll('[data-presence-user]'));
        if (!rows.length) return;

        const url = new URL(directory.dataset.presenceUrl, location.href);
        rows.forEach(row => url.searchParams.append('ids[]', row.dataset.presenceUser));

        const response = await fetch(url, { headers: requestHeaders, cache: 'no-store' });
        if (sessionEnded(response)) {
            rows.forEach(row => setStatus(row, null));
            return false;
        }
        if (!response.ok) return;

        const { users } = await response.json();
        if (!directory.isConnected) return;

        const byId = new Map(users.map(user => [String(user.id), user]));
        rows.forEach(row => {
            const user = byId.get(row.dataset.presenceUser);
            setStatus(row, user?.online ?? false);
            if (user) setLastLogin(row.querySelector('[data-last-login]'), user.last_login);
        });
    }, 10000, true);

    document.addEventListener('user-directory:updated', () => {
        formatDirectoryDates();
        refresh();
    });
})();
