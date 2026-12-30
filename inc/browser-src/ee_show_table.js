// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep each table's displayed results aligned with its controls
(() => {
    'use strict';

    const documentRoot = document.documentElement;
    if (documentRoot.dataset.eeTableClient) {
        return;
    }
    documentRoot.dataset.eeTableClient = 'true';

    const tableSelector = '[id$="_content_tables"]';
    const historyTableSelector = tableSelector + '[data-table-history="true"]';
    const formSelector = 'form[id$="_filters"]';
    const sortSelector = '[data-sort-field], [id*="_column_"][data-current-sort]';
    const scopeFields = ['language_code', 'group'];
    const requests = new Map();

    function getTableId(table) {
        return table.dataset.tableId || table.getAttribute('data-tableid');
    }

    function getForm(table) {
        return table.querySelector(formSelector);
    }

    function setHidden(form, name, value) {
        let control = form.elements.namedItem(name);
        if (!control) {
            control = document.createElement('input');
            control.type = 'hidden';
            control.name = name;
            form.append(control);
        }
        control.value = value;
    }

    function setSort(form, name, value) {
        for (const control of form.querySelectorAll('input[type="hidden"][name^="sort_"]')) {
            control.remove();
        }
        if (name && (value === 'ASC' || value === 'DESC')) {
            setHidden(form, name, value);
        }
    }

    function syncPageInputs(table, form, returnedForm = form) {
        const id = getTableId(table);
        const page = returnedForm.elements.namedItem('page')?.value
            || table.querySelector('.pagination .page-item.active [data-page]')?.dataset.page || 1;
        const size = returnedForm.elements.namedItem('rows_per_page')?.value
            || table.ownerDocument.getElementById(id + '-rows-per-page')?.value || 25;
        setHidden(form, 'page', page);
        setHidden(form, 'rows_per_page', size);
    }

    function filterControls(table, form) {
        const prefix = getTableId(table) + '_filter_';
        return Array.from(form.elements).filter(control => control.name.startsWith(prefix));
    }

    function applyFilterValues(table, form, params) {
        for (const control of filterControls(table, form)) {
            const values = params.getAll(control.name);
            if (control instanceof HTMLSelectElement) {
                for (const option of control.options) {
                    option.selected = values.includes(option.value);
                }
                if (!control.multiple && values.length === 0) {
                    control.value = '';
                }
            } else if (control.type === 'checkbox' || control.type === 'radio') {
                control.checked = values.includes(control.value);
            } else {
                control.value = values[0] ?? '';
            }
        }
    }

    function isUrlState(table, name) {
        return name === 'page' || name === 'rows_per_page' || name.startsWith('sort_')
            || name.startsWith(getTableId(table) + '_filter_');
    }

    function setUrlScope(url, data) {
        for (const name of scopeFields) {
            if (data.has(name)) {
                const value = data.get(name);
                if (value === '') {
                    url.searchParams.delete(name);
                } else {
                    url.searchParams.set(name, value);
                }
            }
        }
    }

    function writeHistory(table, data) {
        if (table.dataset.tableHistory !== 'true') {
            return;
        }
        const url = new URL(window.location.href);
        setUrlScope(url, data);
        for (const name of new Set(url.searchParams.keys())) {
            if (isUrlState(table, name)) {
                url.searchParams.delete(name);
            }
        }
        for (const [name, value] of data) {
            if (isUrlState(table, name) && value !== '') {
                url.searchParams.append(name, value);
            }
        }
        if (url.href !== window.location.href) {
            window.history.pushState(null, '', url);
        }
    }

    function getEndpoint(table) {
        const callback = document.getElementById(getTableId(table) + '_callback_function')?.value;
        const path = table.dataset.tableUrl || (callback ? '/admin/' + callback : '');
        if (!path) {
            return null;
        }
        const url = new URL(path, window.location.origin);
        return url.origin === window.location.origin && url.pathname.startsWith('/admin/') ? url : null;
    }

    function formParams(table, form) {
        const params = new URLSearchParams(new FormData(form));
        // Older callbacks merge absent selects with their last rendered values.
        for (const control of filterControls(table, form)) {
            if (control instanceof HTMLSelectElement && !control.disabled && !params.has(control.name)) {
                params.append(control.name, '');
            }
        }
        return params;
    }

    function setStatus(table, state) {
        let status = table.querySelector('[data-table-status]');
        if (!status) {
            status = document.createElement('div');
            status.dataset.tableStatus = '';
            status.className = 'small';
            status.setAttribute('role', 'status');
            table.prepend(status);
        }
        const russian = document.documentElement.lang.toLowerCase().startsWith('ru');
        const messages = {
            loading: status.dataset.loading || (russian ? 'Загрузка...' : 'Loading...'),
            error: status.dataset.error || (russian
                ? 'Не удалось обновить таблицу. Повторите запрос.'
                : 'Could not refresh the table. Try again.')
        };
        status.textContent = messages[state] || '';
        status.classList.toggle('text-danger', state === 'error');
        const results = table.querySelector('[data-table-results], .table-responsive');
        results?.setAttribute('aria-busy', String(state === 'loading'));
    }

    function sortField(button, id) {
        return button.dataset.sortField || button.id.slice((id + '_column_').length).replace(/_(ASC|DESC)$/, '');
    }

    function updateView(table, next, nextForm) {
        const id = getTableId(table);
        const focused = document.activeElement;
        const hadFocus = table.contains(focused);
        const focusedSort = hadFocus && focused.matches(sortSelector) ? sortField(focused, id) : null;
        const focusedPage = hadFocus && focused.matches('.pagination [data-page]');
        const focusedChip = hadFocus && focused.hasAttribute('data-remove-filter');
        const results = table.querySelector('[data-table-results]');
        const nextResults = next.querySelector('[data-table-results]');
        if (results && nextResults) {
            const form = getForm(table);
            syncPageInputs(next, form, nextForm);
            const nextSort = nextForm.querySelector('input[type="hidden"][name^="sort_"]');
            setSort(form, nextSort?.name, nextSort?.value);
            const oldFilters = nextForm.elements.namedItem(id + '_old_filters');
            if (oldFilters) {
                setHidden(form, oldFilters.name, oldFilters.value);
            }
            results.replaceWith(nextResults);
            const summary = table.querySelector('[data-table-filter-summary]');
            const nextSummary = next.querySelector('[data-table-filter-summary]');
            if (summary && nextSummary) {
                summary.replaceWith(nextSummary);
            }
        } else {
            const expanded = document.getElementById(id + '_filtersCollapse')?.classList.contains('show');
            next.ownerDocument.getElementById(id + '_filtersCollapse')?.classList.toggle('show', Boolean(expanded));
            next.ownerDocument.getElementById(id + '_button_filtersCollapse')?.setAttribute('aria-expanded', String(Boolean(expanded)));
            table.replaceWith(next);
            table = next;
        }
        if (hadFocus && !focused.isConnected) {
            let replacement = document.getElementById(focused.id);
            if (focusedSort) {
                replacement = Array.from(table.querySelectorAll(sortSelector)).find(button => sortField(button, id) === focusedSort);
            } else if (focusedPage) {
                replacement = table.querySelector('.pagination [aria-current="page"], .pagination .active .page-link')
                    || document.getElementById(id + '-rows-per-page');
            } else if (focusedChip) {
                replacement = table.querySelector('[data-remove-filter]') || document.getElementById(id + '_filters_reset');
            }
            replacement?.focus();
        }
        return table;
    }

    async function requestTable(table, endpoint, updateHistory = true) {
        const id = getTableId(table);
        const form = getForm(table);
        const current = new AbortController();
        requests.get(id)?.abort();
        requests.set(id, current);
        const method = table.dataset.tableMethod?.toUpperCase() === 'GET' ? 'GET' : 'POST';
        syncPageInputs(table, form);
        const params = formParams(table, form);
        if (method === 'GET') {
            for (const name of new Set(params.keys())) {
                endpoint.searchParams.delete(name);
            }
            for (const [name, value] of params) {
                endpoint.searchParams.append(name, value);
            }
        }
        setStatus(table, 'loading');
        try {
            const response = await fetch(endpoint, {
                method,
                body: method === 'POST' ? params : undefined,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                signal: current.signal
            });
            if (!response.ok) {
                throw new Error('Table request returned ' + response.status);
            }
            const html = await response.text();
            if (requests.get(id) !== current) {
                return;
            }
            const next = new DOMParser().parseFromString(html, 'text/html').getElementById(table.id);
            const nextForm = next && getForm(next);
            if (!nextForm) {
                throw new Error('Table result is missing');
            }
            syncPageInputs(next, nextForm);
            const renderedData = new FormData(nextForm);
            table = updateView(table, next, nextForm);
            if (updateHistory) {
                writeHistory(table, renderedData);
            }
            setStatus(table, '');
        } catch (error) {
            if (requests.get(id) === current && error.name !== 'AbortError') {
                setStatus(table, 'error');
            }
        } finally {
            if (requests.get(id) === current) {
                requests.delete(id);
            }
        }
    }

    function requestAction(table, updateHistory = true) {
        const endpoint = getEndpoint(table);
        if (endpoint) {
            void requestTable(table, endpoint, updateHistory);
        }
    }

    document.addEventListener('submit', event => {
        if (!event.target.matches(formSelector)) {
            return;
        }
        const table = event.target.closest(tableSelector);
        const endpoint = table && getEndpoint(table);
        setHidden(event.target, 'page', 1);
        if (endpoint) {
            event.preventDefault();
            void requestTable(table, endpoint);
        }
    });

    document.addEventListener('reset', event => {
        if (!event.target.matches(formSelector)) {
            return;
        }
        const table = event.target.closest(tableSelector);
        if (!table || !getEndpoint(table)) {
            return;
        }
        event.preventDefault();
        applyFilterValues(table, event.target, new URLSearchParams());
        setHidden(event.target, 'page', 1);
        requestAction(table);
    });

    document.addEventListener('click', event => {
        const control = event.target.closest(sortSelector + ', .pagination [data-page], [data-remove-filter], .expand_nested_table');
        const table = control?.closest(tableSelector);
        if (!table) {
            return;
        }
        if (control.matches('.expand_nested_table')) {
            const detail = document.getElementById(control.getAttribute('data-nested_table')?.replace(/^#/, ''));
            if (detail) {
                const opening = detail.hidden || getComputedStyle(detail).display === 'none';
                detail.hidden = !opening;
                detail.style.display = opening ? 'table-row' : 'none';
                control.setAttribute('aria-expanded', String(opening));
                control.querySelector('i')?.classList.toggle('fa-plus', !opening);
                control.querySelector('i')?.classList.toggle('fa-minus', opening);
            }
            return;
        }
        if (!getEndpoint(table)) {
            return;
        }
        const form = getForm(table);
        event.preventDefault();
        if (control.matches(sortSelector)) {
            setSort(form, 'sort_' + sortField(control, getTableId(table)), control.dataset.currentSort === 'ASC' ? 'DESC' : 'ASC');
            setHidden(form, 'page', 1);
        } else if (control.matches('.pagination [data-page]')) {
            setHidden(form, 'page', control.dataset.page);
        } else {
            const params = formParams(table, form);
            params.delete(control.dataset.removeFilter, control.dataset.filterValue);
            applyFilterValues(table, form, params);
            setHidden(form, 'page', 1);
        }
        requestAction(table);
    });

    document.addEventListener('change', event => {
        if (!event.target.id.endsWith('-rows-per-page')) {
            return;
        }
        const table = event.target.closest(tableSelector);
        if (!table) {
            return;
        }
        const form = getForm(table);
        setHidden(form, 'page', 1);
        setHidden(form, 'rows_per_page', event.target.value);
        requestAction(table);
    });

    function collapseIcon(event) {
        if (!event.target.id.endsWith('_filtersCollapse')) {
            return;
        }
        const table = event.target.closest(tableSelector);
        const icon = table && document.getElementById(getTableId(table) + '_icon_filtersCollapse');
        const expanded = event.type === 'shown.bs.collapse';
        icon?.classList.toggle('fa-filter', !expanded);
        icon?.classList.toggle('fa-filter-circle-xmark', expanded);
    }

    document.addEventListener('shown.bs.collapse', collapseIcon);
    document.addEventListener('hidden.bs.collapse', collapseIcon);

    function normalizeInitialScope() {
        const url = new URL(window.location.href);
        for (const table of document.querySelectorAll(historyTableSelector)) {
            setUrlScope(url, new FormData(getForm(table)));
        }
        if (url.href !== window.location.href) {
            window.history.replaceState(window.history.state, '', url);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', normalizeInitialScope, { once: true });
    } else {
        normalizeInitialScope();
    }

    window.addEventListener('popstate', () => {
        const params = new URL(window.location.href).searchParams;
        for (const table of document.querySelectorAll(historyTableSelector)) {
            const form = getForm(table);
            const scopeChanged = scopeFields.some(name => {
                const field = form.elements.namedItem(name);
                return field && field.value !== (params.get(name) ?? '');
            });
            if (scopeChanged) {
                window.location.reload();
                return;
            }
            applyFilterValues(table, form, params);
            setHidden(form, 'page', params.get('page') || 1);
            setHidden(form, 'rows_per_page', params.get('rows_per_page') || 25);
            const sort = Array.from(params).find(([name]) => name.startsWith('sort_'));
            setSort(form, sort?.[0], sort?.[1]);
            requestAction(table, false);
        }
    });
})();
