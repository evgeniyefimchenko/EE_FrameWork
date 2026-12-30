// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep each filter operation and its result in sync
(() => {
    const panel = document.getElementById('facet-panel');
    if (!panel) {
        return;
    }
    if (typeof setActiveNavLink === 'function') {
        setActiveNavLink('/admin/filters_panel');
    }

    const form = document.getElementById('facet-rebuild-form');
    const status = document.getElementById('facet-operation-status');
    const table = document.getElementById('filters-table-container');
    const modal = document.getElementById('filterDetailModal');
    const modalTitle = document.getElementById('filterDetailModalLabel');
    const modalBody = modal.querySelector('.modal-body');
    const ajax = {headers: {'X-Requested-With': 'XMLHttpRequest'}, redirect: 'error'};
    let rebuilding = false;
    let detailsRequest = null;

    function showStatus(message, kind) {
        status.textContent = message;
        status.className = 'mb-3 alert alert-' + kind;
    }

    function setWorking(value) {
        rebuilding = value;
        table.setAttribute('aria-busy', String(value));
        for (const button of panel.querySelectorAll('button[type="submit"]')) {
            button.disabled = value;
        }
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (rebuilding || !event.submitter) {
            return;
        }

        const button = event.submitter;
        const body = new FormData(form);
        body.append(button.name, button.value);
        const hadFocus = document.activeElement === button;
        setWorking(true);
        showStatus(status.dataset.running, 'info');
        try {
            const response = await fetch(form.action, {...ajax, method: 'POST', body});
            const result = await response.json();
            if (response.status === 409 && result.status === 'busy') {
                showStatus(status.dataset.busy, 'warning');
                return;
            }
            if (!response.ok || !Number.isInteger(result.processed_count) || !Number.isInteger(result.failed_count)) {
                throw new Error('Invalid filter regeneration result');
            }

            const message = status.dataset.result
                .replace('{processed}', result.processed_count)
                .replace('{failed}', result.failed_count);
            const failedIds = (result.failed_category_ids ?? []).map(id => '#' + id).join(', ');
            const operationResult = failedIds ? message + ' ' + failedIds : message;
            const kind = result.status === 'success' ? 'success' : result.status === 'partial' ? 'warning' : 'danger';
            showStatus(operationResult, kind);

            try {
                const refreshed = await fetch(table.dataset.refreshUrl, ajax);
                if (!refreshed.ok) {
                    throw new Error('Could not refresh filters');
                }
                const markup = new DOMParser().parseFromString(await refreshed.text(), 'text/html');
                if (!markup.querySelector('#facet-table-caption')) {
                    throw new Error('Invalid filter table response');
                }
                table.replaceChildren(...markup.body.childNodes);
            } catch {
                showStatus(operationResult + ' ' + status.dataset.refreshFailed, kind === 'success' ? 'warning' : kind);
            }
        } catch {
            showStatus(status.dataset.failed, 'danger');
        } finally {
            setWorking(false);
            if (hadFocus && (document.activeElement === document.body || document.activeElement === button)) {
                const replacement = [...panel.querySelectorAll('button[form="facet-rebuild-form"]')]
                    .find(item => item.name === button.name && item.value === button.value);
                (button.isConnected ? button : replacement || table.querySelector('[tabindex]'))?.focus();
            }
        }
    });

    function element(tag, value) {
        const node = document.createElement(tag);
        node.textContent = value;
        return node;
    }

    function translated(key) {
        return typeof AppCore === 'undefined' ? '' : AppCore.getLangVar(key) || '';
    }

    function renderDetails(filters) {
        const list = document.createElement('dl');
        for (const filter of filters) {
            list.append(element('dt', filter.property_name ?? ''));
            const details = document.createElement('dd');
            try {
                const payload = JSON.parse(filter.filter_options);
                const fields = Array.isArray(payload.fields) ? payload.fields : [payload];
                for (const field of fields) {
                    const label = String(field.label ?? '');
                    const showLabel = label.trim().toLowerCase() !== String(filter.property_name ?? '').trim().toLowerCase();
                    if (showLabel && label !== '') {
                        details.append(element('strong', label));
                    }
                    if (field.filter_type === 'range') {
                        details.append(element('div', [
                            translated('sys.range_from'), field.min_value,
                            translated('sys.range_to'), field.max_value,
                            translated('sys.found_count'), field.count ?? 0,
                        ].join(' ')));
                    }
                    if (field.filter_type === 'options' && Array.isArray(field.options)) {
                        const options = document.createElement('ul');
                        for (const option of field.options) {
                            options.append(element('li', option.label + ' (' + (option.count ?? 0) + ')'));
                        }
                        details.append(options);
                    }
                }
            } catch {
                details.append(element('p', modalBody.dataset.error));
            }
            if (!details.hasChildNodes()) {
                details.append(element('p', modalBody.dataset.empty));
            }
            list.append(details);
        }
        modalBody.replaceChildren(list);
    }

    modal.addEventListener('show.bs.modal', async (event) => {
        document.body.classList.add('filter-detail-modal-open');
        const trigger = event.relatedTarget;
        if (!trigger?.dataset.entityId) {
            return;
        }

        detailsRequest?.abort();
        const request = new AbortController();
        detailsRequest = request;
        modalTitle.textContent = trigger.dataset.entityName + ' (#' + trigger.dataset.entityId + ')';
        modalBody.setAttribute('aria-busy', 'true');
        modalBody.replaceChildren(element('p', modalBody.dataset.loading));
        const url = new URL('/admin/get_filter_details', window.location.origin);
        url.searchParams.set('language_code', form.elements.language_code.value);
        url.searchParams.set('entity_id', trigger.dataset.entityId);

        try {
            const response = await fetch(url, {...ajax, signal: request.signal});
            const payload = await response.json();
            if (!response.ok || payload.status !== 'success' || !Array.isArray(payload.data)) {
                throw new Error('Invalid filter details response');
            }
            if (detailsRequest === request) {
                if (payload.data.length > 0) {
                    renderDetails(payload.data);
                } else {
                    modalBody.replaceChildren(element('p', modalBody.dataset.empty));
                }
            }
        } catch {
            if (detailsRequest === request && !request.signal.aborted) {
                modalBody.replaceChildren(element('p', modalBody.dataset.error));
            }
        } finally {
            if (detailsRequest === request) {
                modalBody.setAttribute('aria-busy', 'false');
            }
        }
    });

    modal.addEventListener('hide.bs.modal', () => {
        detailsRequest?.abort();
        detailsRequest = null;
        modalBody.setAttribute('aria-busy', 'false');
    });
    modal.addEventListener('hidden.bs.modal', () => {
        document.body.classList.remove('filter-detail-modal-open');
    });
})();
