import { api } from "../../../modules/api";

const ENDPOINT = "/member/api/bug-reports";

function failureMessage(error) {
    switch (error?.status) {
        case 0:
            return "You're offline. Check your connection and try again.";
        case 401:
        case 403:
            return error.data?.message ?? "Your session has expired. Refresh the page and try again.";
        case 413:
            return error.data?.message ?? "Your report is too large. Try smaller screenshots.";
        case 429:
            return error.data?.message ?? "You've sent several reports recently. Please try again later.";
        default:
            return "Something went wrong sending your report. Please try again.";
    }
}

/**
 * Sends a bug report. Resolves { ok: true } only after the server confirms the report was saved.
 * Never throws: failures resolve { ok: false, message, errors } so the form can show them.
 *
 * @param {{ description: string, page: string, images: File[], context: object }} payload
 */
export async function submitBugReport({ description, page, images, context }) {
    const body = new FormData();
    body.append("description", description);
    body.append("page", page);
    body.append("context", JSON.stringify(context));
    images.forEach((file) => body.append("images[]", file, file.name));

    try {
        const result = await api(ENDPOINT, { method: "POST", body });
        if (result.success === true) return { ok: true };

        // api() returns validation (422) bodies instead of throwing them.
        return {
            ok: false,
            message: result.message ?? "Please check your report and try again.",
            errors: result.errors ?? {},
        };
    } catch (error) {
        return { ok: false, message: failureMessage(error), errors: {} };
    }
}