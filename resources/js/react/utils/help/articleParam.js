const PARAM = "article";
const SLUG = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;

/** The requested article from /member/help?article=slug, or null. Never throws. */
export function readArticleParam(search = window.location.search) {
    try {
        const slug = new URLSearchParams(search).get(PARAM);
        return slug && slug.length <= 120 && SLUG.test(slug) ? slug : null;
    } catch {
        return null;
    }
}

/** Keeps the address bar in step with the open article (no extra history entry). */
export function writeArticleParam(slug) {
    try {
        const url = new URL(window.location.href);
        if (slug) url.searchParams.set(PARAM, slug);
        else url.searchParams.delete(PARAM);
        window.history.replaceState(window.history.state, "", url.pathname + url.search + url.hash);
    } catch {
        // Non-critical.
    }
}