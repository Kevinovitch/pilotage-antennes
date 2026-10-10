const STATUS_BADGES = { UP: 'text-bg-success', DOWN: 'text-bg-danger' };
const PRIORITY_BADGES = { LOW: 'text-bg-secondary', MEDIUM: 'text-bg-warning', HIGH: 'text-bg-danger' };
const COLUMN_COUNT = 8;

// No time zone given: dates are shown in the browser's local time
const dateFormat = new Intl.DateTimeFormat('fr-FR', { dateStyle: 'medium', timeStyle: 'short' });

function cell(...children) {
    const td = document.createElement('td');
    td.append(...children);

    return td;
}

function badge(text, className) {
    const span = document.createElement('span');
    span.className = `badge ${className}`;
    span.textContent = text;

    return span;
}

function interventionCells(intervention) {
    if (intervention === null) {
        return ['—', '—', '—', '—'].map((text) => cell(text));
    }

    return [
        cell(intervention.description),
        cell(intervention.technician_identity),
        cell(badge(intervention.priority, PRIORITY_BADGES[intervention.priority])),
        cell(dateFormat.format(new Date(intervention.created_at))),
    ];
}

function closeButton(interventionId, onClose) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-sm btn-outline-primary text-nowrap';
    button.textContent = 'Clôturer';
    button.addEventListener('click', () => onClose(button, interventionId));

    return button;
}

export function setCloseButtonBusy(button, busy) {
    button.disabled = busy;
    if (!busy) {
        button.textContent = 'Clôturer';

        return;
    }

    const spinner = document.createElement('span');
    spinner.className = 'spinner-border spinner-border-sm me-1';
    spinner.setAttribute('aria-hidden', 'true');
    button.replaceChildren(spinner, 'Clôture…');
}

function antennaRow(antenna, onClose) {
    const tr = document.createElement('tr');
    tr.append(
        cell(antenna.name),
        cell(antenna.city),
        cell(badge(antenna.status, STATUS_BADGES[antenna.status])),
        ...interventionCells(antenna.last_intervention),
        antenna.last_intervention?.ended_at === null ? cell(closeButton(antenna.last_intervention.id, onClose)) : cell(),
    );

    return tr;
}

export function renderAntennas(tbody, antennas, onClose) {
    if (antennas.length === 0) {
        const td = cell('Aucune antenne ne correspond à la recherche.');
        td.colSpan = COLUMN_COUNT;
        const tr = document.createElement('tr');
        tr.append(td);
        tbody.replaceChildren(tr);

        return;
    }

    tbody.replaceChildren(...antennas.map((antenna) => antennaRow(antenna, onClose)));
}
