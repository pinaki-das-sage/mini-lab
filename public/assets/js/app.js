/**
 * Purpose: Provides a small shared Fetch API helper for future IntelliFlow Hub AJAX endpoints.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

/**
 * Requests JSON and turns non-success responses into useful JavaScript errors.
 * Future teams can reuse this helper instead of duplicating Fetch API plumbing.
 *
 * @param {string} url
 * @param {RequestInit} options
 * @returns {Promise<unknown>}
 */
async function intelliFlowFetchJson(url, options = {}) {
    const response = await fetch(url, {
        ...options,
        headers: {
            Accept: "application/json",
            ...options.headers,
        },
    });

    const body = await response.json().catch(() => null);

    if (!response.ok) {
        const message = body && typeof body === "object" && "message" in body
            ? String(body.message)
            : `Request failed with HTTP ${response.status}.`;
        throw new Error(message);
    }

    return body;
}
