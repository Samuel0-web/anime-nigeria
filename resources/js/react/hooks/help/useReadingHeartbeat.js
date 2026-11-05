import { useEffect } from "react";
import { sendReadBeat } from "../../utils/help/helpApi";

const INTERVAL = 10000;

/**
 * Tells the server the article is being read: once on open, then every 10 s, only while the tab is visible.
 * The server measures the time itself and never reports progress, so there is nothing to read back here.
 */
export default function useReadingHeartbeat(slug, active) {
    useEffect(() => {
        if (!slug || !active) return undefined;
        let stopped = false;
        let timer = 0;

        const beat = () => {
            if (stopped) {
                window.clearInterval(timer);
                return;
            }

            if (document.visibilityState !== "visible") return;

            sendReadBeat(slug).catch((error) => {
                if ([401, 403, 404].includes(error?.status)) stopped = true;
            });
        };

        beat();
        timer = window.setInterval(beat, INTERVAL);

        return () => {
            stopped = true;
            window.clearInterval(timer);
        };
    }, [slug, active]);
}