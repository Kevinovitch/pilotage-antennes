import 'bootstrap/dist/css/bootstrap.min.css';
import { ApiError, createApiClient } from './api-client.js';
import { renderAntennas } from './antenna-table.js';

const dashboard = document.getElementById('dashboard');
const alertBox = document.getElementById('alert');
const tbody = document.getElementById('antennas');
const api = createApiClient(dashboard.dataset);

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

async function loadAntennas() {
    try {
        const { data } = await api.listAntennas();
        renderAntennas(tbody, data);
    } catch (error) {
        if (!(error instanceof ApiError)) {
            throw error;
        }
        showAlert('danger', errorMessage(error));
    }
}

loadAntennas();
