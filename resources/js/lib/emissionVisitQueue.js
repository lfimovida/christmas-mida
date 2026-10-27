// LF-100561 — the one visit queue of the proposal emission wizard (CC and
// important document uploads/deletes, the submit). See visitQueue.js.
import { router } from '@inertiajs/react';
import { createVisitQueue } from './visitQueue';

export { isSkippedVisit, asInterruptedUpload } from './visitQueue';

export const queueVisit = createVisitQueue();

// Inertia fires «before» synchronously when a visit starts, before it cancels
// the one in flight.
router.on('before', () => queueVisit.visitStarting());
