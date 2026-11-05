// resources/js/modules/event-stream.js
// Opens an EventSource and returns a function that closes it. getUrl() is called on every
// (re)connect so a dedicated connection can resume from the last row it delivered. While
// readyState is CONNECTING the browser is already reconnecting by itself (the server ends
// each stream after ~50s). CLOSED means the server refused the connection, so retry with
// backoff, then stop.

const RETRY_BASE_MS = 5000;
const RETRY_MAX_MS = 60000;
const RETRY_LIMIT = 6; // consecutive refusals (401, 204, 5xx) before giving up for this page

export function openStream(getUrl, handlers) {
    if (!('EventSource' in window)) {
        return () => {};
    }

    let source = null;
    let timer = null;
    let failures = 0;
    let closed = false;

    const connect = () => {
        if (closed) return;
        source = new EventSource(getUrl());

        source.addEventListener('open', () => { failures = 0; });

        Object.entries(handlers).forEach(([name, handler]) => {
            source.addEventListener(name, (event) => {
                failures = 0;

                try {
                    handler(JSON.parse(event.data));
                } catch {
                    // malformed payload: ignore
                }
            });
        });

        source.addEventListener('error', () => {
            if (source.readyState !== EventSource.CLOSED) return;

            source.close();
            if (closed || failures >= RETRY_LIMIT) return;

            failures += 1;
            timer = window.setTimeout(connect, Math.min(RETRY_BASE_MS * 2 ** (failures - 1), RETRY_MAX_MS));
        });
    };

    connect();

    return () => {
        closed = true;
        window.clearTimeout(timer);
        source?.close();
    };
}