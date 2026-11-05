/**
 * Diagnostics only the browser can know. Browser, OS and device are NOT detected here: the server
 * derives them from the User-Agent and client hints with the same device-detector the Active Sessions
 * feature uses, which is accurate where regexes were not (iPhones read as macOS, Chrome on iOS read as
 * Safari). Account, IP and timestamp are deliberately absent: the server takes those itself.
 */
export function getAutoBugContext() {
    let timezone = null;

    try {
        timezone = Intl.DateTimeFormat().resolvedOptions().timeZone ?? null;
    } catch {
        // leave it out
    }

    return {
        viewport: { width: window.innerWidth, height: window.innerHeight },
        screen: { width: window.screen.width, height: window.screen.height },
        pixelRatio: window.devicePixelRatio || 1,
        language: window.navigator.language ?? null,
        timezone,
        touchPoints: window.navigator.maxTouchPoints ?? 0,
    };
}