import { createAchievementCarousel } from './achievement-carousel';

const FALLBACK_ICON_CLASS = 'fa-solid fa-medal';
const FOCUSABLE_SELECTOR = 'button:not([disabled]), [href], [tabindex]:not([tabindex="-1"])';

let modalRefs = null;

function buildModal() {
    if (modalRefs) return modalRefs;

    const overlay = document.createElement('div');
    overlay.className = 'akd-modal-overlay';
    overlay.id = 'akdAchievementModalOverlay';

    overlay.innerHTML = `
        <div class="akd-modal akd-achievement-modal" role="dialog" aria-modal="true" aria-labelledby="akdAchievementModalTitle" tabindex="-1">
            <div class="akd-modal__header">
                <h2 class="akd-modal__title" id="akdAchievementModalTitle">Achievement</h2>
                <button type="button" class="akd-modal__close" data-achievement-modal-close aria-label="Close">
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </button>
            </div>
            <div class="akd-modal__body akd-achievement-modal__body" data-achievement-modal-body></div>
        </div>
    `;

    document.body.appendChild(overlay);

    modalRefs = {
        overlay,
        modal: overlay.querySelector('.akd-achievement-modal'),
        closeBtn: overlay.querySelector('[data-achievement-modal-close]'),
        titleEl: overlay.querySelector('#akdAchievementModalTitle'),
        bodyEl: overlay.querySelector('[data-achievement-modal-body]'),
    };

    return modalRefs;
}

// Swap a failed <img> artwork for the fallback icon so the layout never shows a broken image.
function swapBrokenArtwork(img) {
    const icon = document.createElement('i');
    icon.className = `${FALLBACK_ICON_CLASS} akd-artwork akd-artwork--icon`;
    icon.setAttribute('aria-hidden', 'true');
    img.replaceWith(icon);
}

/**
 * Creates the achievement modal once (appended to document.body) and wires a single delegated
 * click listener for ANY .akd-achievement-card on the page. Each card carries a server-rendered
 * <template data-achievement-slides>: one slide shows a plain detail view, two or more show the
 * swipeable carousel. Carousel controls live inside the modal, never inside a card, so they
 * cannot trigger the card handler, and the backdrop only closes when the press STARTED on it.
 */
export function initAchievementModal() {
    let refs = null;
    let carousel = null;
    let lastFocusedEl = null;
    let pointerDownTarget = null;

    function getFocusable() {
        return Array.from(refs.modal.querySelectorAll(FOCUSABLE_SELECTOR))
            .filter((el) => el.getClientRects().length > 0); // skips display:none controls
    }

    function openAchievementModal(trigger) {
        const template = trigger.querySelector('template[data-achievement-slides]');
        if (!template) return;

        const fragment = document.importNode(template.content, true);
        const slideEls = Array.from(fragment.querySelectorAll('[data-achievement-slide]'));
        if (!slideEls.length) return;

        if (!refs) {
            refs = buildModal();
            refs.closeBtn.addEventListener('click', closeAchievementModal);
            refs.overlay.addEventListener('pointerdown', (e) => {
                pointerDownTarget = e.target;
            });
            refs.overlay.addEventListener('click', (e) => {
                const startedOnOverlay = pointerDownTarget === null || pointerDownTarget === refs.overlay;
                pointerDownTarget = null;
                if (e.target === refs.overlay && startedOnOverlay) closeAchievementModal();
            });
        }

        const { overlay, modal, titleEl, bodyEl } = refs;
        lastFocusedEl = trigger;

        carousel?.destroy();
        carousel = null;

        titleEl.textContent = trigger.querySelector('.akd-achievement-card__name')?.textContent.trim() || 'Achievement';

        bodyEl.replaceChildren();
        if (slideEls.length > 1) {
            carousel = createAchievementCarousel(slideEls);
            bodyEl.append(carousel.element);
        } else {
            bodyEl.append(slideEls[0]);
        }
        bodyEl.scrollTop = 0;

        overlay.classList.add('is-open');
        document.body.style.overflow = 'hidden';
        document.addEventListener('keydown', handleKeydown);
        (getFocusable()[0] || modal).focus();
    }

    function closeAchievementModal() {
        if (!refs) return;
        refs.overlay.classList.remove('is-open');
        document.body.style.overflow = '';
        document.removeEventListener('keydown', handleKeydown);
        lastFocusedEl?.focus();
    }

    function handleKeydown(e) {
        if (!refs) return;

        if (e.key === 'Escape') {
            e.preventDefault();
            closeAchievementModal();
            return;
        }

        if (carousel && !e.altKey && !e.ctrlKey && !e.metaKey && !e.shiftKey) {
            if (e.key === 'ArrowLeft') {
                e.preventDefault();
                carousel.prev();
                return;
            }
            if (e.key === 'ArrowRight') {
                e.preventDefault();
                carousel.next();
                return;
            }
        }

        if (e.key === 'Tab') {
            const focusables = getFocusable();
            if (!focusables.length) return;
            const first = focusables[0];
            const last = focusables[focusables.length - 1];

            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        }
    }

    document.addEventListener('click', (e) => {
        const trigger = e.target.closest('.akd-achievement-card');
        if (trigger) openAchievementModal(trigger);
    });

    // Image artwork failures (error events don't bubble, so listen in the capture phase).
    document.addEventListener('error', (e) => {
        const img = e.target;
        if (img instanceof HTMLImageElement && img.hasAttribute('data-achievement-artwork')) {
            swapBrokenArtwork(img);
        }
    }, true);

    // Images that failed before this script ran. SVGs are skipped: they can report a natural
    // width of 0 without being broken.
    document.querySelectorAll('img[data-achievement-artwork]').forEach((img) => {
        const isSvg = /\.svg(?:$|\?)/i.test(img.currentSrc || img.src);
        if (img.complete && img.naturalWidth === 0 && !isSvg) swapBrokenArtwork(img);
    });
}