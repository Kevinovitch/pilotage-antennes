import 'bootstrap/dist/css/bootstrap.min.css';
import { ApiError, createApiClient } from './api-client.js';
import { renderAntennas, setCloseButtonBusy } from './antenna-table.js';

const TOKEN_KEY = 'apiToken';

const dashboard = document.getElementById('dashboard');
const alertBox = document.getElementById('alert');
const tbody = document.getElementById('antennas');
const tokenInput = document.getElementById('api-token');
const filtersForm = document.getElementById('filters');
const api = createApiClient(dashboard.dataset);

// Filters applied by the last submit, not what is currently typed
const filters = { city: '', status: '' };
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
    const params = {};
    if (filters.city !== '') {
        params.city = filters.city;
    }
    if (filters.status !== '') {
        params.status = filters.status;
    }

    return params;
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
        renderAntennas(tbody, body.data, closeIntervention);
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
    loadAntennas();
});

loadAntennas();
