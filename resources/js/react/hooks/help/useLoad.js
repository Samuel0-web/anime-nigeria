import { useCallback, useEffect, useRef, useState } from "react";

/**
 * Loads once per change of `deps`, aborting a request that is superseded.
 * status: "loading" | "ready" | "missing" (HTTP 404) | "error".
 */
export default function useLoad(load, deps) {
    const [state, setState] = useState({ status: "loading", data: null });
    const [attempt, setAttempt] = useState(0);
    const loadRef = useRef(load);
    loadRef.current = load;

    useEffect(() => {
        const controller = new AbortController();
        setState({ status: "loading", data: null });

        loadRef.current(controller.signal)
            .then((data) => {
                if (!controller.signal.aborted) setState({ status: "ready", data });
            })
            .catch((error) => {
                if (controller.signal.aborted) return;
                setState({ status: error?.status === 404 ? "missing" : "error", data: null });
            });

        return () => controller.abort();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [...deps, attempt]);

    const reload = useCallback(() => setAttempt((n) => n + 1), []);
    return { ...state, reload };
}