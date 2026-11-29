const searchTimers = new Map();
const searchRequests = new Map();

function searchRoot(id) {
    return document.querySelector(`[data-search-results="${id}"]`);
}

function searchUrl(form) {
    const url = new URL(form.action, window.location.href);
    const searchInput = form.querySelector('[data-debounce-search]');
    const roleFilter = form.querySelector('[name="role"]');
    const query = searchInput ? searchInput.value.trim() : '';
    const role = roleFilter ? roleFilter.value : '';

    if (query) {
        url.searchParams.set('q', query);
    } else {
        url.searchParams.delete('q');
    }

    if (role) {
        url.searchParams.set('role', role);
    } else {
        url.searchParams.delete('role');
    }

    url.searchParams.set('page', '1');
    return url;
}

async function loadSearchResults(id, targetUrl, historyMode) {
    const root = searchRoot(id);
    const panel = root ? root.closest('[data-search-panel]') : null;
    if (!root || !panel) {
        return;
    }

    const previousRequest = searchRequests.get(id);
    if (previousRequest) {
        previousRequest.abort();
    }

    const controller = new AbortController();
    searchRequests.set(id, controller);
    root.setAttribute('aria-busy', 'true');
    root.classList.add('opacity-50');
    const status = panel.querySelector('[data-search-status]');
    if (status) {
        status.textContent = 'Memperbarui hasil...';
    }

    try {
        const response = await fetch(targetUrl, {
            cache: 'no-store',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            signal: controller.signal,
        });

        if (!response.ok) {
            throw new Error(`Permintaan pencarian gagal (${response.status}).`);
        }

        const responseHtml = await response.text();
        const parsedDocument = new DOMParser().parseFromString(responseHtml, 'text/html');
        const replacement = parsedDocument.querySelector(`[data-search-results="${id}"]`);
        const parsedPanel = parsedDocument.querySelector(`[data-search-panel="${id}"]`);

        if (!replacement || !parsedPanel) {
            throw new Error('Respons pencarian tidak berisi daftar yang diharapkan.');
        }

        if (searchRequests.get(id) !== controller) {
            return;
        }

        const currentForm = panel.querySelector('[data-search-form]');
        const parsedForm = parsedPanel.querySelector('[data-search-form]');
        if (!currentForm || !parsedForm) {
            throw new Error('Respons pencarian tidak berisi formulir yang diharapkan.');
        }
        const activeElement = document.activeElement;
        const focusTarget = currentForm.contains(activeElement)
            ? activeElement.matches('[data-debounce-search]')
                ? '[data-debounce-search]'
                : activeElement.matches('[data-search-filter]')
                    ? '[data-search-filter]'
                    : null
            : null;
        const searchInput = currentForm.querySelector('[data-debounce-search]');
        const parsedSearchInput = parsedForm.querySelector('[data-debounce-search]');
        const selectionStart = focusTarget === '[data-debounce-search]' ? activeElement.selectionStart : null;
        const selectionEnd = focusTarget === '[data-debounce-search]' ? activeElement.selectionEnd : null;
        if (searchInput && parsedSearchInput) {
            searchInput.value = parsedSearchInput.value;
        }
        const roleFilter = currentForm.querySelector('[data-search-filter]');
        const parsedRoleFilter = parsedForm.querySelector('[data-search-filter]');
        if (roleFilter && parsedRoleFilter) {
            roleFilter.value = parsedRoleFilter.value;
        }
        const resetLink = currentForm.querySelector('[data-search-reset]');
        const parsedResetLink = parsedForm.querySelector('[data-search-reset]');
        if (resetLink && parsedResetLink) {
            resetLink.classList.toggle('d-none', parsedResetLink.classList.contains('d-none'));
        }
        const resultCount = panel.querySelector('[data-search-count]');
        const parsedResultCount = parsedPanel.querySelector('[data-search-count]');
        if (resultCount && parsedResultCount) {
            resultCount.textContent = parsedResultCount.textContent;
        }

        replacement.removeAttribute('aria-busy');
        replacement.classList.remove('opacity-50');
        root.replaceWith(replacement);
        searchRequests.delete(id);
        if (focusTarget) {
            const currentFocus = currentForm.querySelector(focusTarget);
            if (currentFocus) {
                currentFocus.focus({ preventScroll: true });
                if (focusTarget === '[data-debounce-search]' && selectionStart !== null) {
                    const cursorStart = Math.min(selectionStart, currentFocus.value.length);
                    const cursorEnd = Math.min(selectionEnd, currentFocus.value.length);
                    currentFocus.setSelectionRange(cursorStart, cursorEnd);
                }
            }
        }
        if (status) {
            status.textContent = 'Hasil diperbarui.';
        }

        if (historyMode === 'push') {
            window.history.pushState({}, '', targetUrl);
        } else if (historyMode === 'replace') {
            window.history.replaceState({}, '', targetUrl);
        }
    } catch (error) {
        if (error.name === 'AbortError' || searchRequests.get(id) !== controller) {
            return;
        }

        searchRequests.delete(id);
        root.removeAttribute('aria-busy');
        root.classList.remove('opacity-50');
        if (status) {
            status.textContent = 'Pencarian gagal. Periksa koneksi, lalu coba lagi.';
        }
        console.error(error);
    }
}

function scheduleSearch(form) {
    const panel = form.closest('[data-search-panel]');
    if (!panel) {
        return;
    }

    const id = panel.dataset.searchPanel;
    const root = searchRoot(id);
    if (!root) {
        return;
    }
    window.clearTimeout(searchTimers.get(id));
    const currentRequest = searchRequests.get(id);
    if (currentRequest) {
        currentRequest.abort();
        searchRequests.delete(id);
        root.removeAttribute('aria-busy');
        root.classList.remove('opacity-50');
    }

    const status = panel.querySelector('[data-search-status]');
    if (status) {
        status.textContent = '';
    }

    searchTimers.set(id, window.setTimeout(() => {
        loadSearchResults(id, searchUrl(form), 'replace');
    }, 350));
}

document.addEventListener('input', (event) => {
    if (event.target.matches('[data-debounce-search]')) {
        scheduleSearch(event.target.form);
    }
});

document.addEventListener('change', (event) => {
    if (event.target.matches('[data-search-filter]')) {
        const form = event.target.form;
        const panel = form.closest('[data-search-panel]');
        const id = panel.dataset.searchPanel;
        window.clearTimeout(searchTimers.get(id));
        loadSearchResults(id, searchUrl(form), 'replace');
    }
});

document.addEventListener('submit', (event) => {
    const form = event.target.closest('[data-search-form]');
    if (!form) {
        return;
    }

    event.preventDefault();
    const id = form.closest('[data-search-panel]').dataset.searchPanel;
    window.clearTimeout(searchTimers.get(id));
    loadSearchResults(id, searchUrl(form), 'replace');
});

document.addEventListener('click', (event) => {
    const pageLink = event.target.closest('[data-search-page]');
    const resetLink = event.target.closest('[data-search-reset]');
    const link = pageLink || resetLink;
    const panel = link ? link.closest('[data-search-panel]') : null;
    if (!link || !panel) {
        return;
    }

    if (link.closest('.disabled')) {
        event.preventDefault();
        return;
    }

    event.preventDefault();
    const id = panel.dataset.searchPanel;
    window.clearTimeout(searchTimers.get(id));
    loadSearchResults(id, new URL(link.href), pageLink ? 'push' : 'replace');
});

window.addEventListener('popstate', () => {
    const currentRoot = document.querySelector('[data-search-results]');
    if (currentRoot) {
        window.clearTimeout(searchTimers.get(currentRoot.dataset.searchResults));
        loadSearchResults(currentRoot.dataset.searchResults, new URL(window.location.href), 'none');
    }
});
