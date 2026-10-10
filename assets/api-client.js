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
    } catch {
        throw new ApiError(null, 'API injoignable.');
    }

    const body = await response.json().catch(() => null);
    if (!response.ok) {
        throw new ApiError(response.status, body?.detail ?? response.statusText);
    }

    return body;
}

export function createApiClient({ antennasUrl }) {
    return {
        listAntennas: () => request(antennasUrl),
    };
}
