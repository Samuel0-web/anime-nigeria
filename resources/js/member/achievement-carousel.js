// Swipeable achievement carousel used by the achievement modal (achievements.js).
//
// Layout:  stage (prev | viewport > track > heads | next)  ->  dots  ->  story  ->  status
// - The head (artwork, name, description, date) slides; the story below swaps in step with it.
// - Touch/pen swipe only. Vertical scrolling is left to the browser (touch-action: pan-y).
// - Boundaries are hard stops; controls use aria-disabled so focus is never lost.
// - No global listeners: everything is attached to the carousel's own elements.

const SWIPE_LOCK_PX = 8;
const SWIPE_COMMIT_MIN_PX = 40;
const SWIPE_COMMIT_RATIO = 0.18;
const SWIPE_FLICK_MIN_PX = 24;
const SWIPE_FLICK_VELOCITY = 0.45; // px per ms
const EDGE_RESISTANCE = 0.35;
const DOT_STRETCH_MS = 150;

const prefersReducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

function create(tag, className) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    return node;
}

function createNavButton(direction, label, iconClass) {
    const button = create('button', `akd-achievement-carousel__nav akd-achievement-carousel__nav--${direction}`);
    button.type = 'button';
    button.setAttribute('aria-label', label);
    const icon = create('i', `fa-solid ${iconClass}`);
    icon.setAttribute('aria-hidden', 'true');
    button.append(icon);
    return button;
}

/**
 * @param {HTMLElement[]} slideEls server-rendered [data-achievement-slide] elements,
 *                                 already ordered newest first (index 0 opens first).
 */
export function createAchievementCarousel(slideEls) {
    const total = slideEls.length;
    const heads = slideEls.map((slide) => slide.querySelector('[data-slide-head]') || create('div'));
    const stories = slideEls.map((slide) => slide.querySelector('[data-slide-story]'));

    const root = create('div', 'akd-achievement-carousel');
    root.setAttribute('role', 'group');
    root.setAttribute('aria-roledescription', 'carousel');
    root.setAttribute('aria-label', 'Achievements');

    const stage = create('div', 'akd-achievement-carousel__stage');
    const prevBtn = createNavButton('prev', 'Previous achievement', 'fa-chevron-left');
    const nextBtn = createNavButton('next', 'Next achievement', 'fa-chevron-right');
    const viewport = create('div', 'akd-achievement-carousel__viewport');
    const track = create('div', 'akd-achievement-carousel__track');

    const slides = heads.map((head, i) => {
        const slide = create('div', 'akd-achievement-carousel__slide');
        slide.setAttribute('role', 'group');
        slide.setAttribute('aria-roledescription', 'slide');
        slide.setAttribute('aria-label', `Achievement ${i + 1} of ${total}`);
        slide.append(head);
        track.append(slide);
        return slide;
    });

    viewport.append(track);
    stage.append(prevBtn, viewport, nextBtn);

    // Elastic dots: one resting dot per achievement plus a stretching "pill" for the active one.
    const dots = create('div', 'akd-achievement-dots');
    dots.setAttribute('aria-hidden', 'true');
    dots.dataset.density = total > 24 ? 'xs' : total > 12 ? 'sm' : 'md';
    const rail = create('span', 'akd-achievement-dots__rail');
    for (let i = 0; i < total; i += 1) rail.append(create('span', 'akd-achievement-dots__dot'));
    const pill = create('span', 'akd-achievement-dots__pill');
    rail.append(pill);
    dots.append(rail);

    const storyEl = create('div', 'akd-achievement-carousel__story');
    const status = create('p', 'akd-visually-hidden');
    status.setAttribute('role', 'status');

    root.append(stage, dots, storyEl, status);

    let index = 0;
    let gesture = null;
    let dotTimer = null;

    function setPill(position, span) {
        pill.style.setProperty('--i', String(position));
        pill.style.setProperty('--span', String(span));
    }

    // Stretch across both dots first, then let the trailing edge catch up.
    function updateDots(from, to, animate) {
        window.clearTimeout(dotTimer);
        if (!animate || prefersReducedMotion() || from === to) {
            setPill(to, 0);
            return;
        }
        const low = Math.min(from, to);
        const high = Math.max(from, to);
        setPill(low, high - low);
        dotTimer = window.setTimeout(() => setPill(to, 0), DOT_STRETCH_MS);
    }

    function applyTrack(animate) {
        track.style.transition = animate && !prefersReducedMotion() ? '' : 'none';
        track.style.transform = `translate3d(${-index * 100}%, 0, 0)`;
    }

    function updateSlides() {
        slides.forEach((slide, i) => {
            const active = i === index;
            slide.setAttribute('aria-hidden', active ? 'false' : 'true');
            slide.inert = !active;
        });
    }

    function setDisabled(button, disabled) {
        button.setAttribute('aria-disabled', disabled ? 'true' : 'false');
        button.classList.toggle('is-disabled', disabled);
    }

    function updateControls() {
        setDisabled(prevBtn, index === 0);
        setDisabled(nextBtn, index === total - 1);
        status.textContent = `Achievement ${index + 1} of ${total}`;
    }

    function updateStory(animate) {
        const story = stories[index];
        storyEl.replaceChildren();
        storyEl.hidden = !story;
        storyEl.classList.remove('is-entering');
        if (!story) return;
        storyEl.append(story);
        if (animate && !prefersReducedMotion()) {
            void storyEl.offsetWidth; // restart the CSS animation
            storyEl.classList.add('is-entering');
        }
    }

    function goTo(target, animate = true) {
        const next = Math.max(0, Math.min(total - 1, target));
        if (next === index) {
            applyTrack(animate); // snap back after a partial drag
            return;
        }
        const previous = index;
        index = next;
        applyTrack(animate);
        updateDots(previous, next, animate);
        updateSlides();
        updateStory(animate);
        updateControls();
    }

    // ---- Swipe (touch / pen only) -------------------------------------------------
    function onPointerDown(e) {
        if (e.pointerType === 'mouse' || !e.isPrimary || gesture) return;
        gesture = { id: e.pointerId, startX: e.clientX, startY: e.clientY, startT: e.timeStamp, mode: 'pending' };
    }

    function onPointerMove(e) {
        if (!gesture || e.pointerId !== gesture.id) return;
        const dx = e.clientX - gesture.startX;
        const dy = e.clientY - gesture.startY;

        if (gesture.mode === 'pending') {
            if (Math.abs(dy) > SWIPE_LOCK_PX && Math.abs(dy) > Math.abs(dx)) {
                gesture.mode = 'ignore'; // vertical scroll — the browser owns it
                return;
            }
            if (Math.abs(dx) > SWIPE_LOCK_PX && Math.abs(dx) > Math.abs(dy) * 1.2) {
                gesture.mode = 'drag';
                try { root.setPointerCapture(e.pointerId); } catch { /* not capturable */ }
                track.style.transition = 'none';
            } else {
                return;
            }
        }
        if (gesture.mode !== 'drag') return;

        const atEdge = (index === 0 && dx > 0) || (index === total - 1 && dx < 0);
        const shown = atEdge ? dx * EDGE_RESISTANCE : dx;
        track.style.transform = `translate3d(calc(${-index * 100}% + ${shown}px), 0, 0)`;
    }

    function onPointerUp(e) {
        if (!gesture || e.pointerId !== gesture.id) return;
        const g = gesture;
        gesture = null;
        if (root.hasPointerCapture?.(e.pointerId)) root.releasePointerCapture(e.pointerId);
        if (g.mode !== 'drag') return;

        const dx = e.clientX - g.startX;
        const elapsed = Math.max(1, e.timeStamp - g.startT);
        const width = viewport.clientWidth || 1;
        const farEnough = Math.abs(dx) >= Math.max(SWIPE_COMMIT_MIN_PX, width * SWIPE_COMMIT_RATIO);
        const flicked = Math.abs(dx) >= SWIPE_FLICK_MIN_PX && Math.abs(dx) / elapsed >= SWIPE_FLICK_VELOCITY;

        if (farEnough || flicked) {
            goTo(dx < 0 ? index + 1 : index - 1); // swipe left = next (older)
        } else {
            goTo(index);
        }
    }

    function onPointerCancel(e) {
        if (!gesture || e.pointerId !== gesture.id) return;
        const wasDragging = gesture.mode === 'drag';
        gesture = null;
        if (wasDragging) goTo(index);
    }

    prevBtn.addEventListener('click', () => { if (index > 0) goTo(index - 1); });
    nextBtn.addEventListener('click', () => { if (index < total - 1) goTo(index + 1); });
    root.addEventListener('pointerdown', onPointerDown);
    root.addEventListener('pointermove', onPointerMove);
    root.addEventListener('pointerup', onPointerUp);
    root.addEventListener('pointercancel', onPointerCancel);

    // Initial state: opens on slide 0, the most recently earned.
    applyTrack(false);
    setPill(0, 0);
    updateSlides();
    updateStory(false);
    updateControls();

    return {
        element: root,
        next() { if (index < total - 1) goTo(index + 1); },
        prev() { if (index > 0) goTo(index - 1); },
        destroy() {
            window.clearTimeout(dotTimer);
            gesture = null;
        },
    };
}