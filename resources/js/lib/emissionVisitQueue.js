// LF-100561 — the one visit queue of the proposal emission wizard (CC and
// important document uploads/deletes, the submit). See visitQueue.js.
import { router } from '@inertiajs/react';
import { handleToast, dismissToast } from '@/Components/toast';
import { NOTICE_TOAST_DURATION } from './networkError';
import { createVisitQueue, pageStaysAfterDrop } from './visitQueue';

export { isSkippedVisit, asInterruptedUpload } from './visitQueue';

export const queueVisit = createVisitQueue();

// Inertia fires «before» synchronously when a visit starts, before it cancels
// the one in flight.
router.on('before', () => queueVisit.visitStarting());

/** Resolves true when the visit that dropped a queued one stayed on this page. */
export const whenPageStays = () => pageStaysAfterDrop(
    (callback) => router.on('finish', callback),
    () => window.location.pathname,
);

const DROPPED_ACTION_TOAST_ID = 'emission-action-dropped';

/**
 * A queued removal or «Enviar Proposta» dropped while it waited because
 * another visit started on the same page (e.g. a support ticket): say so
 * instead of losing the click silently. Leaving the page («Anterior») drops
 * it too, and then there is nothing to say. The CC pages close it when they
 * unmount.
 */
export function notifyDroppedAction() {
    whenPageStays().then((stays) => {
        if (!stays) return;
        handleToast({
            id: DROPPED_ACTION_TOAST_ID,
            type: 'error',
            message: 'Ação interrompida',
            description: 'A ação foi interrompida antes de terminar. Tente novamente.',
            duration: NOTICE_TOAST_DURATION,
            closeButton: true,
        });
    });
}

export const dismissDroppedAction = () => dismissToast(DROPPED_ACTION_TOAST_ID);
