// The shared Anime Awards card: "My Vote" and "Winners". Drawn on a native canvas (no extra library), so the
// in-page preview is the very image that gets downloaded or shared. 16:9, navy-to-maroon diagonal gradient with
// small gold rings, an Anime Nigeria brand block and a poster grid. A layout solver picks the number of columns so
// the posters stay as large as they can for any number of categories.
//
// It only draws what it is handed: { mode: 'vote' | 'winners', year, logo, items: [{ category, title, subtitle,
// image }] }. The page decides what is allowed in there (saved votes only, published winners only). Missing
// artwork gets a plain tile, never an invented entry.

const W = 1920;
const H = 1080;
const PAD = 72;
const GAP_X = 20;
const GAP_Y = 26;
const ASPECT = 1.5;          // poster height / width
const MAX_POSTER_H = 330;
const MIN_POSTER_H = 90;
const CAT_LINE = 17;
const NOM_LINE = 24;
const LABEL_GAP = 12;
const LABEL_H = 2 * CAT_LINE + 2 * NOM_LINE + LABEL_GAP;

// Same values as _tokens.scss ($gold) and the navy-to-maroon backdrop of the approved design.
const GOLD = '#DF9A1B';
const WHITE = '#f5f5f2';
const SANS = '"Atkinson Hyperlegible", system-ui, -apple-system, "Segoe UI", Arial, sans-serif';
const MONO = '"JetBrains Mono", "SFMono-Regular", Consolas, monospace';

const FAILED = 'We couldn’t create the card. Please try again.';
const LOADING = 'Preparing your card…';

// =============================================================================
// Layout
// =============================================================================
/**
 * Picks the grid for `count` posters. The brand block takes the first `span` cells of row 1 (3 of 9 for the
 * reference 24-category card). Returns the brand box and one box per poster.
 */
export function solveLayout(count) {
    const aw = W - 2 * PAD;
    const ah = H - 2 * PAD;
    let best = null;

    for (let cols = 3; cols <= 12; cols += 1) {
        const span = Math.max(2, Math.round(cols / 3));
        if (span >= cols) continue;
        const cells = count + span;
        const rows = Math.ceil(cells / cols);
        const cw = (aw - (cols - 1) * GAP_X) / cols;
        const ch = (ah - (rows - 1) * GAP_Y) / rows;
        const ph = Math.min(cw * ASPECT, ch - LABEL_H, MAX_POSTER_H);
        if (ph < MIN_POSTER_H) continue;
        const empty = rows * cols - cells;
        const score = ph * (1 - 0.03 * empty);
        if (best === null || score > best.score + 1e-6) best = { cols, span, rows, cw, ph, score };
    }

    if (best === null) { // far more categories than any real edition: keep it drawable
        const cols = 12;
        const span = 4;
        const rows = Math.ceil((count + span) / cols);
        const cw = (aw - (cols - 1) * GAP_X) / cols;
        const ch = (ah - (rows - 1) * GAP_Y) / rows;
        best = { cols, span, rows, cw, ph: Math.max(40, Math.min(cw * ASPECT, ch - LABEL_H)) };
    }

    const { cols, span, rows, cw, ph } = best;
    const pw = ph / ASPECT;
    const rowH = ph + LABEL_H;
    const top = PAD + (ah - (rows * rowH + (rows - 1) * GAP_Y)) / 2;
    const cells = count + span;
    const tiles = [];

    for (let i = 0; i < count; i += 1) {
        const index = i + span;
        const row = Math.floor(index / cols);
        const col = index % cols;
        const inRow = Math.min(cols, cells - row * cols);
        const shift = row === rows - 1 && rows > 1 && inRow < cols ? ((cols - inRow) * (cw + GAP_X)) / 2 : 0;
        tiles.push({ x: PAD + col * (cw + GAP_X) + shift, y: top + row * (rowH + GAP_Y), cw, pw, ph });
    }

    return {
        cols, rows, span, cw, pw, ph, rowH, tiles,
        brand: { x: PAD, y: top, w: span * cw + (span - 1) * GAP_X, h: rowH },
    };
}

// =============================================================================
// Loading
// =============================================================================
const images = new Map();

function loadImage(src) {
    if (!src) return Promise.resolve(null);
    if (images.has(src)) return images.get(src);

    const promise = new Promise((resolve) => {
        const img = new Image();
        let foreign = false;

        try {
            foreign = !src.startsWith('data:') && new URL(src, window.location.href).origin !== window.location.origin;
        } catch (err) {
            foreign = false;
        }

        // Same-origin artwork needs nothing. Anything else must allow CORS, or the canvas could not be exported.
        if (foreign) img.crossOrigin = 'anonymous';
        const timer = window.setTimeout(() => resolve(null), 20000);
        img.onload = () => { window.clearTimeout(timer); resolve(img.naturalWidth > 0 ? img : null); };
        img.onerror = () => { window.clearTimeout(timer); resolve(null); };
        img.src = src;
    });

    images.set(src, promise);
    return promise;
}

async function ensureFonts() {
    if (!document.fonts || typeof document.fonts.load !== 'function') return;
    const wanted = [`700 40px ${SANS}`, `400 20px ${SANS}`, `600 20px ${SANS}`, `600 14px ${MONO}`];

    try {
        await Promise.race([
            Promise.all(wanted.map((font) => document.fonts.load(font))),
            new Promise((resolve) => { window.setTimeout(resolve, 4000); }),
        ]);
    } catch (err) {
        // the fallback fonts in the stacks are fine
    }
}

// =============================================================================
// Drawing helpers
// =============================================================================
function roundRect(ctx, x, y, w, h, r) {
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.arcTo(x + w, y, x + w, y + h, r);
    ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r);
    ctx.arcTo(x, y, x + w, y, r);
    ctx.closePath();
}

function ring(ctx, x, y, radius, width, alpha) {
    ctx.save();
    ctx.globalAlpha = alpha;
    ctx.strokeStyle = GOLD;
    ctx.lineWidth = width;
    ctx.beginPath();
    ctx.arc(x, y, radius, 0, Math.PI * 2);
    ctx.stroke();
    ctx.restore();
}

function star(ctx, cx, cy, radius) {
    ctx.beginPath();

    for (let i = 0; i < 10; i += 1) {
        const r = i % 2 === 0 ? radius : radius * 0.42;
        const angle = -Math.PI / 2 + (i * Math.PI) / 5;
        ctx.lineTo(cx + Math.cos(angle) * r, cy + Math.sin(angle) * r);
    }

    ctx.closePath();
}

function setSpacing(ctx, px) {
    if ('letterSpacing' in ctx) ctx.letterSpacing = `${px}px`;
}

// Breaks text into at most `maxLines` lines that fit `maxWidth`, ending the last one with an ellipsis if cut.
function wrap(ctx, text, maxWidth, maxLines) {
    const words = String(text || '').trim().split(/\s+/).filter(Boolean);
    const lines = [];
    let line = '';

    words.forEach((word) => {
        const test = line ? `${line} ${word}` : word;

        if (ctx.measureText(test).width <= maxWidth) {
            line = test;
            return;
        }

        if (line) {
            lines.push(line);
            line = '';
        }

        let rest = word;

        while (ctx.measureText(rest).width > maxWidth && rest.length > 1) {
            let cut = rest.length;
            while (cut > 1 && ctx.measureText(rest.slice(0, cut)).width > maxWidth) cut -= 1;
            lines.push(rest.slice(0, cut));
            rest = rest.slice(cut);
        }

        line = rest;
    });

    if (line) lines.push(line);

    if (lines.length > maxLines) {
        lines.length = maxLines;
        let last = lines[maxLines - 1];
        while (last.length > 1 && ctx.measureText(`${last}…`).width > maxWidth) last = last.slice(0, -1);
        lines[maxLines - 1] = `${last.replace(/\s+$/, '')}…`;
    }

    return lines;
}

function background(ctx) {
    const base = ctx.createLinearGradient(0, 0, W, H);
    base.addColorStop(0, '#0a1d4a');
    base.addColorStop(0.5, '#2b1747');
    base.addColorStop(1, '#601733');
    ctx.fillStyle = base;
    ctx.fillRect(0, 0, W, H);

    const glowA = ctx.createRadialGradient(W * 0.12, H * 0.05, 0, W * 0.12, H * 0.05, W * 0.5);
    glowA.addColorStop(0, 'rgba(60, 110, 220, 0.28)');
    glowA.addColorStop(1, 'rgba(60, 110, 220, 0)');
    ctx.fillStyle = glowA;
    ctx.fillRect(0, 0, W, H);

    const glowB = ctx.createRadialGradient(W * 0.95, H * 0.95, 0, W * 0.95, H * 0.95, W * 0.5);
    glowB.addColorStop(0, 'rgba(200, 50, 90, 0.3)');
    glowB.addColorStop(1, 'rgba(200, 50, 90, 0)');
    ctx.fillStyle = glowB;
    ctx.fillRect(0, 0, W, H);

    // Small gold rings on the edges.
    ring(ctx, W - 36, 58, 40, 5, 0.9);
    ring(ctx, W - 36, 58, 24, 3, 0.55);
    ring(ctx, 30, H - 70, 36, 5, 0.85);
    ring(ctx, 30, H - 70, 20, 3, 0.5);
    ring(ctx, W - 150, H - 28, 16, 3, 0.45);
}

function drawBrand(ctx, brand, headline, logo) {
    const { x, y, w, h } = brand;
    const logoH = Math.max(44, Math.min(96, h * 0.28));
    let logoW = 0;

    if (logo) logoW = Math.min(w * 0.6, logoH * (logo.naturalWidth / logo.naturalHeight));

    let size = Math.min(100, h * 0.34);
    ctx.font = `700 ${size}px ${SANS}`;
    while (size > 36 && ctx.measureText(headline).width > w) {
        size -= 2;
        ctx.font = `700 ${size}px ${SANS}`;
    }

    const kickerSize = 15;
    const group = logoH + 20 + kickerSize + 22 + size;
    let cursor = y + Math.max(0, (h - group) / 2);

    if (logo) {
        ctx.drawImage(logo, x, cursor, logoW, logoH);
    } else {
        ctx.fillStyle = GOLD;
        ctx.textBaseline = 'top';
        ctx.font = `700 ${Math.round(logoH * 0.5)}px ${SANS}`;
        ctx.fillText('ANIME NIGERIA', x, cursor + logoH * 0.2);
    }

    cursor += logoH + 20;
    ctx.textBaseline = 'top';
    ctx.fillStyle = GOLD;
    ctx.font = `600 ${kickerSize}px ${MONO}`;
    setSpacing(ctx, 2);
    ctx.fillText('ANIME NIGERIA ANIME AWARDS', x, cursor);
    setSpacing(ctx, 0);

    cursor += kickerSize + 22;
    ctx.fillStyle = WHITE;
    ctx.font = `700 ${size}px ${SANS}`;
    ctx.fillText(headline, x, cursor);
}

function drawPoster(ctx, tile, img, item, winners) {
    const px = tile.x + (tile.cw - tile.pw) / 2;
    const { y, pw, ph } = tile;

    ctx.save();
    roundRect(ctx, px, y, pw, ph, 8);
    ctx.clip();

    if (img) {
        const scale = Math.max(pw / img.naturalWidth, ph / img.naturalHeight);
        const sw = pw / scale;
        const sh = ph / scale;
        ctx.drawImage(img, (img.naturalWidth - sw) / 2, (img.naturalHeight - sh) / 2, sw, sh, px, y, pw, ph);
    } else {
        const fill = ctx.createLinearGradient(px, y, px + pw, y + ph);
        fill.addColorStop(0, 'rgba(223, 154, 27, 0.35)');
        fill.addColorStop(1, 'rgba(10, 10, 12, 0.9)');
        ctx.fillStyle = fill;
        ctx.fillRect(px, y, pw, ph);
        ctx.fillStyle = GOLD;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.font = `700 ${Math.round(pw * 0.42)}px ${SANS}`;
        ctx.fillText(String(item.title || '?').trim().charAt(0).toUpperCase(), px + pw / 2, y + ph / 2);
        ctx.textAlign = 'left';
    }

    ctx.restore();
    ctx.save();
    roundRect(ctx, px, y, pw, ph, 8);
    ctx.lineWidth = winners ? 3 : 1.5;
    ctx.strokeStyle = winners ? GOLD : 'rgba(255, 255, 255, 0.22)';
    ctx.stroke();
    ctx.restore();

    if (winners) {
        const r = Math.max(11, pw * 0.09);
        ctx.fillStyle = GOLD;
        ctx.beginPath();
        ctx.arc(px + pw - r * 0.9, y + r * 0.9, r, 0, Math.PI * 2);
        ctx.fill();
        ctx.fillStyle = '#1a1206';
        star(ctx, px + pw - r * 0.9, y + r * 0.9 + 0.5, r * 0.62);
        ctx.fill();
    }
}

function drawLabel(ctx, tile, item) {
    const cx = tile.x + tile.cw / 2;
    const maxWidth = tile.cw;
    let cursor = tile.y + tile.ph + LABEL_GAP;

    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';

    ctx.font = `600 12px ${MONO}`;
    ctx.fillStyle = GOLD;
    setSpacing(ctx, 0.3);
    wrap(ctx, String(item.category || '').toUpperCase(), maxWidth, 2).forEach((line) => {
        ctx.fillText(line, cx, cursor);
        cursor += CAT_LINE;
    });
    setSpacing(ctx, 0);

    cursor = tile.y + tile.ph + LABEL_GAP + 2 * CAT_LINE;
    ctx.font = `600 17px ${SANS}`;
    ctx.fillStyle = WHITE;
    wrap(ctx, item.title, maxWidth, 2).forEach((line) => {
        ctx.fillText(line, cx, cursor);
        cursor += NOM_LINE;
    });

    ctx.textAlign = 'left';
}

// =============================================================================
// Public drawing entry point
// =============================================================================
/** Draws the card on `canvas`. Rejects when there is nothing to draw or the canvas cannot be used. */
export async function drawCard(canvas, data) {
    const items = (Array.isArray(data && data.items) ? data.items : []).filter((item) => item && item.title);
    if (items.length === 0) throw new Error('Nothing to draw.');
    const winners = data.mode === 'winners';
    const year = data.year === null || data.year === undefined ? '' : String(data.year);
    const [, logo, ...pictures] = await Promise.all([ensureFonts(), loadImage(data.logo), ...items.map((item) => loadImage(item.image))]);
    canvas.width = W;
    canvas.height = H;
    const ctx = canvas.getContext('2d');
    if (!ctx) throw new Error('No canvas.');
    const layout = solveLayout(items.length);

    background(ctx);
    drawBrand(ctx, layout.brand, winners ? `${year} WINNERS`.trim() : `MY ${year} VOTE`.replace(/\s+/g, ' '), logo);

    items.forEach((item, index) => {
        drawPoster(ctx, layout.tiles[index], pictures[index], item, winners);
        drawLabel(ctx, layout.tiles[index], item);
    });
}

export function cardFileName(data) {
    const mode = data && data.mode === 'winners' ? 'winners' : 'my-vote';
    const year = data && data.year !== undefined && data.year !== null ? String(data.year).replace(/[^0-9]/g, '') : '';

    return `anime-nigeria-${year ? `${year}-` : ''}${mode}.png`;
}

// =============================================================================
// Preview, download, share
// =============================================================================
function canShareFiles() {
    if (typeof navigator.share !== 'function' || typeof navigator.canShare !== 'function') return false;

    try {
        return navigator.canShare({ files: [new File([''], 'card.png', { type: 'image/png' })] });
    } catch (err) {
        return false;
    }
}

/**
 * Wires one card block: the canvas preview, a Download button and, where the browser can share files, a Share
 * button. Call update(data) with the card's data to (re)draw it.
 */
export function mountAwardCard(root) {
    const canvas = root.querySelector('[data-award-card-canvas]');
    const statusEl = root.querySelector('[data-award-card-status]');
    const downloadBtn = root.querySelector('[data-award-card-download]');
    const shareBtn = root.querySelector('[data-award-card-share]');
    if (!canvas || !downloadBtn) return null;
    let current = null;
    let ticket = 0;
    let ready = false;

    if (shareBtn) shareBtn.hidden = !canShareFiles();

    function setStatus(kind, text) {
        if (!statusEl) return;
        statusEl.hidden = kind === '';
        statusEl.textContent = text;
        statusEl.classList.toggle('akd-award-card__status--error', kind === 'error');
    }

    function setBusy(busy) {
        downloadBtn.disabled = busy;
        if (shareBtn) shareBtn.disabled = busy;
    }

    async function update(data) {
        current = data;
        ready = false;
        const mine = ticket + 1;
        ticket = mine;
        setBusy(true);
        setStatus('loading', LOADING);

        try {
            await drawCard(canvas, data);
            if (mine !== ticket) return;
            ready = true;
            setStatus('', '');
        } catch (err) {
            if (mine !== ticket) return;
            setStatus('error', FAILED);
        }

        if (mine === ticket) setBusy(false);
    }

    function blob() {
        return new Promise((resolve, reject) => {
            try {
                canvas.toBlob((result) => (result ? resolve(result) : reject(new Error('Empty image.'))), 'image/png');
            } catch (err) {
                reject(err);
            }
        });
    }

    async function withImage(action) {
        if (!current) return;

        if (!ready) {
            await update(current);
            if (!ready) return;
        }

        setBusy(true);

        try {
            await action(await blob());
        } catch (err) {
            if (!err || err.name !== 'AbortError') setStatus('error', FAILED);
        }

        setBusy(false);
    }

    downloadBtn.addEventListener('click', () => withImage((image) => {
        const url = URL.createObjectURL(image);
        const link = document.createElement('a');
        link.href = url;
        link.download = cardFileName(current);
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    }));

    if (shareBtn) {
        shareBtn.addEventListener('click', () => withImage((image) => {
            const file = new File([image], cardFileName(current), { type: 'image/png' });

            return navigator.share({ files: [file], title: 'Anime Nigeria Anime Awards' });
        }));
    }

    return { update };
}

/** Mounts every Winners card on the page (each carries its own data). Each is drawn when it scrolls into view. */
export function initAwardCards() {
    document.querySelectorAll('[data-award-card]:not([data-award-card-live])').forEach((root) => {
        const script = root.querySelector('[data-award-card-data]');
        if (!script) return;
        let data;

        try {
            data = JSON.parse(script.textContent);
        } catch (err) {
            return;
        }

        const card = mountAwardCard(root);
        if (!card) return;
        const start = () => card.update(data);

        if (!('IntersectionObserver' in window)) {
            start();
            return;
        }

        const observer = new IntersectionObserver((entries) => {
            if (!entries.some((entry) => entry.isIntersecting)) return;
            observer.disconnect();
            start();
        }, { rootMargin: '200px' });

        observer.observe(root);
    });
}

// Starts by itself on any page that has Winners cards. The voting page's own (live) card is mounted by awards-voting.js.
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAwardCards);
} else {
    initAwardCards();
}