(() => {
    const dialog = document.getElementById('elongaciones-history-dialog');
    if (typeof dialog?.showModal !== 'function') return;

    const requestHeader = 'X-Elongaciones-Historial';
    const status = dialog.querySelector('[data-history-status]');
    const content = dialog.querySelector('[data-history-content]');
    const fallback = dialog.querySelector('[data-history-link]');
    const heading = document.getElementById('elongaciones-history-dialog-title');
    const body = dialog.querySelector('.elongaciones-history-dialog-body');
    let trigger;
    let activeRequest;

    async function loadHistory(url, focusHeading = false) {
        activeRequest?.abort();
        const request = new AbortController();
        activeRequest = request;
        status.textContent = 'Cargando historial de mediciones…';
        status.hidden = false;
        fallback.href = url;
        fallback.hidden = true;
        content.setAttribute('aria-busy', 'true');

        try {
            const response = await fetch(url, {
                cache: 'no-store',
                headers: { [requestHeader]: '1' },
                signal: request.signal,
            });
            if (!response.ok || response.headers.get(requestHeader) !== '1') {
                throw new Error('Historial no disponible');
            }

            const history = await response.text();
            if (request.signal.aborted) return;

            content.innerHTML = history;
            status.hidden = true;
            body.scrollTop = 0;
            if (focusHeading) heading.focus({ preventScroll: true });
        } catch {
            if (!request.signal.aborted) {
                status.textContent = 'No se pudo cargar el historial.';
                fallback.hidden = false;
            }
        } finally {
            if (activeRequest === request) {
                activeRequest = null;
                content.removeAttribute('aria-busy');
            }
        }
    }

    dialog.closest('.elongaciones-dashboard').addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

        const link = event.target.closest('a[data-history-line], [data-elongaciones-history-pagination] a');
        if (!link || link.origin !== window.location.origin) return;

        if (link.hasAttribute('data-history-line')) {
            event.preventDefault();
            trigger = link;
            heading.textContent = `Historial de mediciones de ${link.dataset.historyLine}`;
            content.replaceChildren();
            dialog.showModal();
            loadHistory(link.href);
        } else if (content.contains(link)) {
            event.preventDefault();
            loadHistory(link.href, true);
        }
    });

    dialog.addEventListener('click', event => {
        if (event.target !== dialog) return;

        const { top, right, bottom, left } = dialog.getBoundingClientRect();
        if (event.clientX < left || event.clientX > right || event.clientY < top || event.clientY > bottom) {
            dialog.close();
        }
    });

    dialog.addEventListener('close', () => {
        if (dialog.open) return;

        activeRequest?.abort();
        trigger?.focus({ preventScroll: true });
    });
})();
