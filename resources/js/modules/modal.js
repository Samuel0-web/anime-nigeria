// resources/js/modules/modal.js
import { loadPhpComponent } from './load-php-component.js';

let instance = null;
let uid = 0;

const FOCUSABLE_SELECTOR = [
    'button:not([disabled])',
    '[href]',
    'input:not([disabled])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
].join(',');

async function createModalShell() {
    const id = `akd-modal-${++uid}`;
    const overlay = await loadPhpComponent('/components/modal');
    const modal = overlay.querySelector('.akd-modal');
    modal.id = id;
    const top = modal.querySelector('.akd-modal__top');
    const dragHandle = modal.querySelector('.akd-modal__drag-handle');
    const header = modal.querySelector('.akd-modal__header');
    const title = modal.querySelector('.akd-modal__title');
    title.id = `${id}-title`;
    const subtitle = modal.querySelector('.akd-modal__subtitle');
    subtitle.id = `${id}-subtitle`;
    const closeButton = modal.querySelector('[data-modal-close]');
    const body = modal.querySelector('[data-modal-body]');
    const footer = modal.querySelector('[data-modal-footer]');

    return { id, overlay, modal, top, dragHandle, header, title, subtitle, closeButton,
        body, footer
    };
}

function getFocusable(modal) {
    return Array.from(modal.querySelectorAll(FOCUSABLE_SELECTOR))
        .filter((el) => !el.closest('[inert]'));
}

export function useModal() {
    if (instance) return instance.api;
    let el = null;
    let shellPromise = null;
    let isOpen = false;
    let openVersion = 0;
    let lastFocusedEl = null;
    let closeHandler = null;
    let closeRequest = null;

    // --- SWIPE TO DISMISS STATE ---
    let startX = 0, startY = 0;
    let currentX = 0, currentY = 0;
    let isPending = false;
    let isDragging = false;
    let isMobile = false;
    let activePointerId = null;
    let velocitySamples = [];
    let sheetHeight = 0;
    let rafId = null;
    let lastDisplacement = 0;
    let lastOpacity = 1;

    function canScrollDown(target) {
        let node = target;
        while (node && node !== el.modal && node !== document.body) {
            if (node.scrollHeight > node.clientHeight) {
                const style = window.getComputedStyle(node);
                if (style.overflowY === 'auto' || style.overflowY === 'scroll' || style.overflowY === 'overlay') {
                    // If scrollTop > 1, the content can still scroll up (user swiping down)
                    if (node.scrollTop > 1) {
                        return true;
                    }
                }
            }
            node = node.parentElement;
        }
        return false;
    }

    function applyDragStyles() {
        if (!el) return;
        el.modal.style.transform = `translateY(${lastDisplacement}px)`;
        el.overlay.style.opacity = lastOpacity.toString();
        rafId = null;
    }

    function cancelGesture() {
        isPending = false;
        isDragging = false;
        activePointerId = null;
        window.removeEventListener('pointermove', onPointerMove);
        window.removeEventListener('pointerup', onPointerUp);
        window.removeEventListener('pointercancel', onPointerCancel);

        if (rafId) {
            cancelAnimationFrame(rafId);
            rafId = null;
        }
    }

    function snapBack() {
        if (!el) return;
        el.modal.classList.remove('is-dragging');
        el.overlay.classList.remove('is-dragging');
        el.modal.style.transform = '';
        el.overlay.style.opacity = '';
    }

    async function handleSwipeDismiss() {
        el.modal.classList.remove('is-dragging');
        el.overlay.classList.remove('is-dragging');
        
        // Trigger visual dismiss animation
        el.modal.style.transform = 'translateY(100%)';
        el.overlay.style.opacity = '0';
        
        const closePromise = requestClose();

        // Wait for the visual transition to finish before resolving
        await new Promise(resolve => {
            const onEnd = (e) => {
                if (e.target === el.modal && e.propertyName === 'transform') {
                    el.modal.removeEventListener('transitionend', onEnd);
                    resolve();
                }
            };
            el.modal.addEventListener('transitionend', onEnd);
            setTimeout(resolve, 500); // Fallback
        });

        try {
            await closePromise;
        } catch (err) {
            console.error('Swipe dismiss close error:', err);
        }

        // If the modal is still open, beforeClose returned false.
        // Animate smoothly back to the resting position.
        if (isOpen) {
            el.modal.style.transform = '';
            el.overlay.style.opacity = '';
        }
    }

    function onPointerDown(e) {
        if (!isOpen || !el) return;

        // Safe check for drag handle existence
        if (!el.dragHandle) return;

        // Check if mobile layout is active
        isMobile = window.getComputedStyle(el.dragHandle).display !== 'none';
        if (!isMobile) return;

        // Ignore interactive elements
        const interactive = e.target.closest('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"]), [contenteditable="true"]');
        if (interactive) return;

        // Ignore non-primary mouse clicks
        if (e.pointerType === 'mouse' && e.button !== 0) return;

        startX = e.clientX;
        startY = e.clientY;
        currentX = startX;
        currentY = startY;
        isPending = true;
        isDragging = false;
        activePointerId = e.pointerId;
        velocitySamples = [{ y: startY, time: performance.now() }];

        window.addEventListener('pointermove', onPointerMove, { passive: false });
        window.addEventListener('pointerup', onPointerUp);
        window.addEventListener('pointercancel', onPointerCancel);
    }

    function onPointerMove(e) {
        if (!isPending && !isDragging) return;
        if (e.pointerId !== activePointerId) return;

        currentX = e.clientX;
        currentY = e.clientY;
        const dx = currentX - startX;
        const dy = currentY - startY;

        if (isPending) {
            const threshold = 8;
            if (Math.abs(dx) > threshold || Math.abs(dy) > threshold) {
                if (window.getSelection().type === 'Range') {
                    cancelGesture();
                    return;
                }
                // Horizontal or upward swipes remain native
                if (Math.abs(dx) > Math.abs(dy) || dy < 0) {
                    cancelGesture();
                    return;
                }
                // Downward swipe: check if content can still scroll up
                if (canScrollDown(e.target)) {
                    cancelGesture();
                    return;
                }

                // Take ownership of the gesture
                isPending = false;
                isDragging = true;
                sheetHeight = el.modal.offsetHeight;
                el.modal.classList.add('is-dragging');
                el.overlay.classList.add('is-dragging');

                if (e.cancelable) e.preventDefault();
            }
        } else if (isDragging) {
            if (e.cancelable) e.preventDefault();
            
            lastDisplacement = Math.max(0, dy);
            lastOpacity = Math.max(0, 1 - (lastDisplacement / sheetHeight));

            const now = performance.now();
            velocitySamples.push({ y: currentY, time: now });
            while (velocitySamples.length > 0 && now - velocitySamples[0].time > 100) {
                velocitySamples.shift();
            }

            if (!rafId) {
                rafId = requestAnimationFrame(applyDragStyles);
            }
        }
    }

    function onPointerUp(e) {
        if (e.pointerId !== activePointerId) return;

        if (isDragging) {
            let velocity = 0;
            const now = performance.now();
            velocitySamples.push({ y: currentY, time: now });

            while (velocitySamples.length > 0 && now - velocitySamples[0].time > 100) {
                velocitySamples.shift();
            }

            if (velocitySamples.length > 1) {
                const first = velocitySamples[0];
                const last = velocitySamples[velocitySamples.length - 1];
                const dt = last.time - first.time;
                if (dt > 0) {
                    velocity = (last.y - first.y) / dt;
                }
            }

            const displacement = Math.max(0, currentY - startY);
            const distanceThreshold = sheetHeight > 0 ? sheetHeight * 0.3 : 100;
            const velocityThreshold = 0.5;
            const minVelocityDisplacement = 20;

            const shouldDismiss = displacement > distanceThreshold ||
                                  (velocity > velocityThreshold && displacement > minVelocityDisplacement);

            if (shouldDismiss) {
                handleSwipeDismiss();
            } else {
                snapBack();
            }
        }
        cancelGesture();
    }

    function onPointerCancel(e) {
        if (isDragging) {
            snapBack();
        }
        cancelGesture();
    }
    // --- END SWIPE STATE ---

    function ensureShell() {
        if (el) return Promise.resolve(el);
        if (shellPromise) return shellPromise;

        shellPromise = createModalShell().then((shell) => {
            el = shell;
            el.closeButton.addEventListener('click', requestClose);
            el.overlay.addEventListener('click', (event) => {
                if (event.target === el.overlay) requestClose();
            });
            el.modal.addEventListener('pointerdown', onPointerDown);
            return el;
        }).finally(() => {
            shellPromise = null;
        });
        return shellPromise;
    }

    // SINGLE MERGED CLEANUP FUNCTION
    function cleanup() {
        if (!el) return;
        el.body.replaceChildren();
        el.footer.replaceChildren();
        el.footer.hidden = true;
        el.modal.removeAttribute('aria-labelledby');
        el.modal.removeAttribute('aria-describedby');
        delete el.modal.dataset.size;
        el.modal.className = 'akd-modal';
        
        // CRITICAL: Reset drag states and inline styles so the next open() starts fresh
        el.modal.style.transform = '';
        el.overlay.style.opacity = '';
        el.modal.style.transition = '';
        el.overlay.style.transition = '';
        el.modal.classList.remove('is-dragging');
        el.overlay.classList.remove('is-dragging');
        cancelGesture();
    }

    function restoreFocus() {
        const toFocus = lastFocusedEl;
        lastFocusedEl = null;
        toFocus?.focus();
    }

    function handleKeydown(event) {
        if (!isOpen) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            requestClose();
            return;
        }
        if (event.key !== 'Tab') return;
        const focusables = getFocusable(el.modal);
        if (!focusables.length) {
            event.preventDefault();
            el.modal.focus();
            return;
        }
        const first = focusables[0];
        const last = focusables[focusables.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }

    function setTitle(value) {
        el.title.textContent = value || '';
        el.title.hidden = !value;
        if (value) el.modal.setAttribute('aria-labelledby', el.title.id);
        else el.modal.removeAttribute('aria-labelledby');
    }

    function setSubtitle(value) {
        el.subtitle.textContent = value || '';
        el.subtitle.hidden = !value;
        if (value) el.modal.setAttribute('aria-describedby', el.subtitle.id);
        else el.modal.removeAttribute('aria-describedby');
    }

    function setContent(content) {
        el.body.replaceChildren();
        if (content instanceof Node) el.body.appendChild(content);
        else if (typeof content === 'string') el.body.innerHTML = content;
    }

    function setFooter(content) {
        el.footer.replaceChildren();
        if (!content) {
            el.footer.hidden = true;
            return;
        }
        el.footer.hidden = false;
        if (content instanceof Node) el.footer.appendChild(content);
        else if (typeof content === 'string') el.footer.innerHTML = content;
    }

    function setSize(size = 'default') {
        if (size === 'default') delete el.modal.dataset.size;
        else el.modal.dataset.size = size;
    }

    function setClassName(className) {
        el.modal.className = 'akd-modal';
        if (className) {
            el.modal.classList.add(...className.split(' ').filter(Boolean));
        }
    }

    function reallyClose() {
        if (!isOpen) return;
        isOpen = false;
        openVersion += 1;
        el?.overlay.classList.remove('is-open');
        document.body.style.overflow = '';
        document.removeEventListener('keydown', handleKeydown);
        closeHandler = null;
        cleanup();
        restoreFocus();
    }

    async function requestClose() {
        if (!isOpen) return;
        if (closeRequest) return closeRequest;

        const request = (async () => {
            if (typeof closeHandler === 'function') {
                const result = await closeHandler();
                if (result === false || !isOpen) return;
            }
            if (el) {
                reallyClose();
                return;
            }
            isOpen = false;
            openVersion += 1;
            closeHandler = null;
            restoreFocus();
        })();

        closeRequest = request;
        try {
            await request;
        } finally {
            if (closeRequest === request) closeRequest = null;
        }
    }

    function open({ title = '', subtitle = '', content = null, footer = null, 
        size = 'default', className = '', beforeClose = null, initialFocus = null,
    } = {}) {
        if (isOpen) {
            if (el) reallyClose();
            else {
                isOpen = false;
                openVersion += 1;
                closeHandler = null;
                restoreFocus();
            }
        }

        const version = ++openVersion;
        closeRequest = null;
        lastFocusedEl = document.activeElement;
        closeHandler = beforeClose;
        isOpen = true;

        return ensureShell().then(() => {
            if (!isOpen || version !== openVersion) return;

            document.body.appendChild(el.overlay);
            setTitle(title);
            setSubtitle(subtitle);
            setContent(content);
            setFooter(footer);
            setSize(size);
            setClassName(className);
            el.overlay.classList.add('is-open');
            document.body.style.overflow = 'hidden';
            document.addEventListener('keydown', handleKeydown);

            requestAnimationFrame(() => {
                if (!isOpen || version !== openVersion) return;
                if (initialFocus instanceof HTMLElement) {
                    initialFocus.focus();
                    return;
                }
                const first = getFocusable(el.modal)[0];
                (first || el.modal).focus();
            });
        }).catch((error) => {
            if (version === openVersion) {
                isOpen = false;
                closeHandler = null;
                restoreFocus();
            }
            console.error(error);
        });
    }

    function isModalOpen() {
        return isOpen;
    }

    instance = {
        get elements() { return el; },
        api: {
            open,
            close: requestClose,
            isOpen: isModalOpen,
            getBody: () => el?.body ?? null,
            getFooter: () => el?.footer ?? null,
            getModal: () => el?.modal ?? null,
            getOverlay: () => el?.overlay ?? null,
        },
    };

    return instance.api;
}