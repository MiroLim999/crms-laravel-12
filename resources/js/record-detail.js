import { setDisclosureExpanded } from './disclosure-motion.js';

export const RECORD_SCAN_ZOOM_MIN = 1;
export const RECORD_SCAN_ZOOM_MAX = 10;
export const RECORD_SCAN_WHEEL_STEP = 0.1;
// A picked field's writing: 700%, as in the scan workspace's Check & Save.
export const RECORD_SCAN_PICK_ZOOM = 7;

/**
 * The zoom a picked field opens at. The workspace fits a two-page document's pages
 * side by side (its 100% is half the width a page); here a page has the whole width,
 * so half the zoom shows the writing at the same size.
 */
export function recordScanPickZoom(pages = 1) {
    return clampRecordScanZoom(pages > 1 ? RECORD_SCAN_PICK_ZOOM / 2 : RECORD_SCAN_PICK_ZOOM);
}

export function clampRecordScanZoom(value) {
    const numeric = Number(value);
    if (!Number.isFinite(numeric)) return RECORD_SCAN_ZOOM_MIN;

    return Math.min(
        RECORD_SCAN_ZOOM_MAX,
        Math.max(RECORD_SCAN_ZOOM_MIN, Math.round(numeric * 10) / 10),
    );
}

export function recordScanZoomFromWheel(current, deltaY) {
    if (!Number.isFinite(deltaY) || deltaY === 0) return clampRecordScanZoom(current);

    return clampRecordScanZoom(
        current + (deltaY < 0 ? RECORD_SCAN_WHEEL_STEP : -RECORD_SCAN_WHEEL_STEP),
    );
}

export function recordScanPanPosition(scrollLeft, scrollTop, movementX, movementY) {
    return {
        left: Math.max(0, scrollLeft - movementX),
        top: Math.max(0, scrollTop - movementY),
    };
}

/**
 * The record page's people (open, close, find), and the scan card of a saved
 * record's Check & Save (zoom, pan, pages): there `onActivate(fieldId)` hears a
 * box clicked on the scan, and the returned activateField(fieldId) shows one.
 */
export function initRecordDetail(root, { onActivate = () => {} } = {}) {
    const setGroupExpanded = (group, expanded) => {
        const body = group.querySelector('.record-field-group__body');
        if (!(body instanceof HTMLElement)) return;

        if (expanded) {
            body.hidden = true;
            group.open = true;
        }
        group.classList.toggle('is-expanded', expanded);
        setDisclosureExpanded(body, expanded).then(() => {
            if (!expanded) group.open = false;
        });
    };

    root.querySelectorAll('.record-field-group').forEach((group) => {
        const body = group.querySelector('.record-field-group__body');
        const summary = group.querySelector('.record-field-group__summary');
        if (!(body instanceof HTMLElement) || !(summary instanceof HTMLElement)) return;

        group.classList.toggle('is-expanded', group.open);
        body.hidden = !group.open;
        summary.addEventListener('click', (event) => {
            event.preventDefault();
            setGroupExpanded(group, !group.classList.contains('is-expanded'));
            syncGroupsToggle();
        });
    });

    // Open all / Close all: every person shown (a filter's results only, while one is typed).
    const groupsToggle = root.querySelector('[data-groups-toggle]');
    const shownGroups = () => [...root.querySelectorAll('.record-field-group')].filter((group) => !group.hidden);
    function syncGroupsToggle() {
        if (!(groupsToggle instanceof HTMLElement)) return;
        const shown = shownGroups();
        const allOpen = shown.length > 0 && shown.every((group) => group.classList.contains('is-expanded'));
        groupsToggle.setAttribute('aria-pressed', allOpen ? 'true' : 'false');
        groupsToggle.querySelector('span').textContent = allOpen ? 'Close all' : 'Open all';
    }
    groupsToggle?.addEventListener('click', () => {
        const open = groupsToggle.getAttribute('aria-pressed') !== 'true';
        shownGroups().forEach((group) => {
            if (group.classList.contains('is-expanded') !== open) setGroupExpanded(group, open);
        });
        syncGroupsToggle();
    });

    // Find a person or value: a person whose number, name or any value holds every
    // word typed stays; the others are hidden until the box is cleared.
    const groupFilter = root.querySelector('[data-group-filter]');
    const filterEmpty = root.querySelector('[data-group-filter-empty]');
    groupFilter?.addEventListener('input', () => {
        const words = groupFilter.value.toLocaleLowerCase().split(/\s+/).filter(Boolean);
        let shown = 0;
        root.querySelectorAll('.record-field-group').forEach((group) => {
            const text = group.textContent.toLocaleLowerCase();
            const match = words.every((word) => text.includes(word));
            group.hidden = !match;
            if (match) shown += 1;
        });
        filterEmpty?.classList.toggle('d-none', shown > 0);
        syncGroupsToggle();
    });
    syncGroupsToggle();

    const viewport = root.querySelector('[data-scan-viewport]');
    const stage = root.querySelector('[data-scan-stage]');
    const zoomLabel = root.querySelector('[data-scan-zoom-reset]');
    const scanImage = root.querySelector('[data-scan-image]');
    let zoom = 1;

    // Stops the glide to a picked field, while one moves.
    let stopGlide = () => {};

    const applyZoom = (nextZoom) => {
        zoom = nextZoom;
        if (stage instanceof HTMLElement) stage.style.inlineSize = `${zoom * 100}%`;
        if (zoomLabel instanceof HTMLButtonElement) zoomLabel.textContent = `${Math.round(zoom * 100)}%`;
    };

    /** Zoom by hand, about the pointer (or the middle of the view). */
    const setZoom = (nextZoom, focalEvent = null) => {
        stopGlide();
        if (!(viewport instanceof HTMLElement) || !(stage instanceof HTMLElement)) return;

        const bounds = viewport.getBoundingClientRect();
        const localX = focalEvent ? focalEvent.clientX - bounds.left : viewport.clientWidth / 2;
        const localY = focalEvent ? focalEvent.clientY - bounds.top : viewport.clientHeight / 2;
        const documentX = (viewport.scrollLeft + localX) / (stage.offsetWidth || 1);
        const documentY = (viewport.scrollTop + localY) / (stage.offsetHeight || 1);

        applyZoom(clampRecordScanZoom(nextZoom));
        viewport.scrollLeft = documentX * stage.offsetWidth - localX;
        viewport.scrollTop = documentY * stage.offsetHeight - localY;
    };

    /**
     * Glide to a picked field: zoomed in on its writing as the scan workspace's
     * Check & Save does, with its box in the middle of the view.
     */
    const glideTo = (marker) => {
        stopGlide();
        if (!(viewport instanceof HTMLElement) || !(stage instanceof HTMLElement)) return;

        const pages = Math.max(1, root.querySelectorAll('[data-scan-page-tab]').length);
        const target = Math.max(zoom, recordScanPickZoom(pages));
        const startZoom = zoom;
        // What is in the middle of the view now, as fractions of the page.
        const stageNow = stage.getBoundingClientRect();
        const viewNow = viewport.getBoundingClientRect();
        const anchor = {
            x: (viewNow.left + viewport.clientWidth / 2 - stageNow.left) / Math.max(1, stageNow.width),
            y: (viewNow.top + viewport.clientHeight / 2 - stageNow.top) / Math.max(1, stageNow.height),
        };

        const apply = (progress) => {
            const eased = 1 - (1 - progress) ** 3;
            applyZoom(startZoom * (target / startZoom) ** eased);

            const view = viewport.getBoundingClientRect();
            const page = stage.getBoundingClientRect();
            const box = marker.getBoundingClientRect();
            const middle = viewport.clientHeight / 2;
            const from = {
                left: viewport.scrollLeft + page.left + anchor.x * page.width - view.left - viewport.clientWidth / 2,
                top: viewport.scrollTop + page.top + anchor.y * page.height - view.top - middle,
            };
            const to = {
                left: viewport.scrollLeft + box.left + box.width / 2 - view.left - viewport.clientWidth / 2,
                top: viewport.scrollTop + box.top + box.height / 2 - view.top - middle,
            };
            viewport.scrollLeft = from.left + (to.left - from.left) * eased;
            viewport.scrollTop = from.top + (to.top - from.top) * eased;
        };

        let frame = 0;
        const loading = scanImage instanceof HTMLImageElement && !scanImage.complete;
        const finish = () => {
            window.cancelAnimationFrame(frame);
            viewport.removeEventListener('wheel', finish);
            viewport.removeEventListener('pointerdown', finish);
            scanImage?.removeEventListener('load', settle);
            stopGlide = () => {};
        };
        // The other page's image came in after the glide began: its shape can differ.
        const settle = () => {
            finish();
            apply(1);
        };
        stopGlide = finish;
        if (loading) scanImage.addEventListener('load', settle);
        viewport.addEventListener('wheel', finish, { passive: true });
        viewport.addEventListener('pointerdown', finish);

        const duration = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 420;
        const began = performance.now();
        const step = (now) => {
            const progress = duration === 0 ? 1 : Math.min(1, Math.max(0, (now - began) / duration));
            apply(progress);
            if (progress < 1) frame = window.requestAnimationFrame(step);
            else if (!loading) finish();
        };
        frame = window.requestAnimationFrame(step);
    };

    root.querySelector('[data-scan-zoom-out]')?.addEventListener('click', () => setZoom(zoom - 0.25));
    root.querySelector('[data-scan-zoom-in]')?.addEventListener('click', () => setZoom(zoom + 0.25));
    zoomLabel?.addEventListener('click', () => setZoom(1));
    viewport?.addEventListener('wheel', (event) => {
        if (!event.ctrlKey || event.deltaY === 0) return;

        event.preventDefault();
        setZoom(recordScanZoomFromWheel(zoom, event.deltaY), event);
    }, { passive: false });

    let panning = false;
    let panX = 0;
    let panY = 0;
    let panStartX = 0;
    let panStartY = 0;
    let suppressPanClick = false;

    viewport?.addEventListener('pointerdown', (event) => {
        if (!event.ctrlKey || event.button !== 0) return;

        event.preventDefault();
        panning = true;
        panX = event.clientX;
        panY = event.clientY;
        panStartX = event.clientX;
        panStartY = event.clientY;
        suppressPanClick = false;
        viewport.setPointerCapture?.(event.pointerId);
        viewport.classList.add('is-panning');
    });

    viewport?.addEventListener('pointermove', (event) => {
        if (!panning) return;

        event.preventDefault();
        const next = recordScanPanPosition(
            viewport.scrollLeft,
            viewport.scrollTop,
            event.clientX - panX,
            event.clientY - panY,
        );
        viewport.scrollLeft = next.left;
        viewport.scrollTop = next.top;
        panX = event.clientX;
        panY = event.clientY;
        if (Math.hypot(event.clientX - panStartX, event.clientY - panStartY) > 3) {
            suppressPanClick = true;
        }
    });

    const finishPan = (event) => {
        if (!panning) return;

        panning = false;
        viewport.classList.remove('is-panning');
        if (event.type === 'pointercancel') suppressPanClick = false;
        if (viewport.hasPointerCapture?.(event.pointerId)) {
            viewport.releasePointerCapture(event.pointerId);
        }
    };

    viewport?.addEventListener('pointerup', finishPan);
    viewport?.addEventListener('pointercancel', finishPan);
    viewport?.addEventListener('click', (event) => {
        if (!suppressPanClick) return;

        event.preventDefault();
        event.stopPropagation();
        suppressPanClick = false;
    }, true);

    // A record saved from a spread: one image at a time, with only its page's boxes.
    const fullSizeLink = root.querySelector('[data-scan-full]');
    let shownPage = '1';
    const showScanPage = (page) => {
        const tab = root.querySelector(`[data-scan-page-tab="${page}"]`);
        if (!(tab instanceof HTMLElement) || !(scanImage instanceof HTMLImageElement)) return;

        stopGlide();
        shownPage = String(page);
        scanImage.src = tab.dataset.src ?? scanImage.src;
        if (fullSizeLink instanceof HTMLAnchorElement && tab.dataset.full) fullSizeLink.href = tab.dataset.full;
        root.querySelectorAll('[data-scan-page-tab]').forEach((other) => other.classList.toggle('active', other === tab));
        root.querySelectorAll('[data-scan-marker]').forEach((box) => {
            box.hidden = (box.dataset.scanPage ?? '1') !== shownPage;
        });
    };
    root.querySelectorAll('[data-scan-page-tab]').forEach((tab) => {
        tab.addEventListener('click', () => showScanPage(tab.dataset.scanPageTab));
    });

    const activateField = (fieldId) => {
        const marker = root.querySelector(`[data-scan-marker="${fieldId}"]`);
        if (!(marker instanceof HTMLElement)) return;
        if ((marker.dataset.scanPage ?? '1') !== shownPage) showScanPage(marker.dataset.scanPage ?? '1');

        root.querySelectorAll('.record-scan-marker.is-active')
            .forEach((element) => element.classList.remove('is-active'));
        marker.classList.add('is-active');
        glideTo(marker);
    };

    root.querySelectorAll('[data-scan-marker]').forEach((marker) => {
        marker.addEventListener('click', () => {
            activateField(marker.dataset.scanMarker);
            onActivate(marker.dataset.scanMarker);
        });
    });

    return { activateField };
}

if (typeof document !== 'undefined') {
    document.querySelectorAll('[data-record-detail]').forEach(initRecordDetail);
}
