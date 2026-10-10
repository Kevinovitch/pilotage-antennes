export class ApiError extends Error {
    constructor(status, detail) {
        super(detail);
        this.status = status;
        this.detail = detail;
    }
}

// Every API error is a Problem Details document: its detail is what the user reads
async function request(url, options = {}) {
    let response;
    try {
        response = await fetch(url, options);
    } catch (error) {
        // A cancelled request is not a network failure: the caller ignores it
        if (error.name === 'AbortError') {
            throw error;
        }
        throw new ApiError(null, 'API injoignable.');
    }

    const body = await response.json().catch(() => null);
    if (!response.ok) {
        throw new ApiError(response.status, body?.detail ?? response.statusText);
    }

    return body;
}

export function createApiClient({ antennasUrl, closeUrl, idPlaceholder }) {
    return {
        listAntennas: (params, signal) => request(`${antennasUrl}?${new URLSearchParams(params)}`, { signal }),
        // Neither body nor Content-Type: the server sets ended_at and refuses any body with a 400
        closeIntervention: (interventionId, token) => request(closeUrl.replace(idPlaceholder, interventionId), {
            method: 'PATCH',
            headers: token === '' ? {} : { Authorization: `Bearer ${token}` },
        }),
    };
}
