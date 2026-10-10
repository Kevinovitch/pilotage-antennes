import 'bootstrap/dist/css/bootstrap.min.css';
import { ApiError, createApiClient } from './api-client.js';
import { renderAntennas, setCloseButtonBusy } from './antenna-table.js';

const TOKEN_KEY = 'apiToken';

const dashboard = document.getElementById('dashboard');
const alertBox = document.getElementById('alert');
const tbody = document.getElementById('antennas');
const tokenInput = document.getElementById('api-token');
const filtersForm = document.getElementById('filters');
const previousButton = document.getElementById('previous-page');
const nextButton = document.getElementById('next-page');
const pageLabel = document.getElementById('page-label');
const api = createApiClient(dashboard.dataset);

// Filters applied by the last submit, not what is currently typed
const filters = { city: '', status: '' };
let page = 1;
let listController = null;

// sessionStorage: the token is forgotten when the tab is closed
tokenInput.value = sessionStorage.getItem(TOKEN_KEY) ?? '';
tokenInput.addEventListener('input', () => sessionStorage.setItem(TOKEN_KEY, tokenInput.value.trim()));

function showAlert(type, message) {
    alertBox.className = `alert alert-${type}`;
    alertBox.textContent = message;
}

function errorMessage(error) {
    if (error.status === null) {
        return error.detail;
    }

    const message = `${error.status} : ${error.detail}`;

    return error.status === 401 ? `${message} — token API absent ou invalide.` : message;
}

// The API refuses an empty filter with a 422: only filled ones are sent
function listParams() {
    const params = { page };
    if (filters.city !== '') {
        params.city = filters.city;
    }
    if (filters.status !== '') {
        params.status = filters.status;
    }

    return params;
}

function renderPagination({ page: current, total_pages: totalPages }) {
    pageLabel.textContent = totalPages === 0 ? 'Aucun résultat' : `Page ${current} sur ${totalPages}`;
    previousButton.disabled = current <= 1;
    nextButton.disabled = current >= totalPages;
}

// Each load cancels the previous one: a slow response can never overwrite a more recent one
async function loadAntennas() {
    listController?.abort();
    const controller = new AbortController();
    listController = controller;

    try {
        const body = await api.listAntennas(listParams(), controller.signal);
        if (controller.signal.aborted) {
            return;
        }

        const { data, meta } = body;
        // The page emptied since it was displayed (e.g. a closure under the DOWN filter): show the last existing one
        if (data.length === 0 && page > 1 && meta.total_pages < page) {
            page = Math.max(meta.total_pages, 1);
            await loadAntennas();

            return;
        }
        renderAntennas(tbody, data, closeIntervention);
        renderPagination(meta);
    } catch (error) {
        if (controller.signal.aborted) {
            return;
        }
        if (!(error instanceof ApiError)) {
            throw error;
        }
        showAlert('danger', errorMessage(error));
    }
}

// The new antenna status is never deduced here: the list is reloaded from the API
async function closeIntervention(button, interventionId) {
    setCloseButtonBusy(button, true);
    try {
        await api.closeIntervention(interventionId, tokenInput.value.trim());
        showAlert('success', 'Intervention clôturée.');
    } catch (error) {
        if (!(error instanceof ApiError)) {
            throw error;
        }
        showAlert(error.status === 409 ? 'warning' : 'danger', errorMessage(error));
        // 404 and 409: the row is out of date. Otherwise nothing changed on the server
        if (error.status !== 404 && error.status !== 409) {
            setCloseButtonBusy(button, false);

            return;
        }
    }
    await loadAntennas();
}

filtersForm.addEventListener('submit', (event) => {
    event.preventDefault();
    const form = new FormData(filtersForm);
    filters.city = String(form.get('city')).trim();
    filters.status = String(form.get('status'));
    page = 1;
    loadAntennas();
});

previousButton.addEventListener('click', () => {
    page -= 1;
    loadAntennas();
});

nextButton.addEventListener('click', () => {
    page += 1;
    loadAntennas();
});

loadAntennas();
