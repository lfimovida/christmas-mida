// LF-100561 — Inertia v1 cancels the visit in flight when another one starts,
// so choosing a second document (CC front/back, the important document) while
// the first was still uploading cancelled the first: «Carregamento
// interrompido». The emission wizard's upload/delete/submit visits go through
// one queue instead: each starts when the previous one has finished, whatever
// its outcome. They cannot simply run in parallel (e.g. through axios): each
// request rewrites the whole session, so two at once lose one of the files.
//
// A visit that does not come from the queue (a link, «Anterior») leaves the
// page: whatever is still waiting is dropped, so it never fires on — and
// cancels — the page the user went to.

/**
 * A queue of visits. `task` starts the visit and returns a Promise that
 * settles when it finishes (Inertia's onFinish always runs). The returned
 * Promise settles like the task's own, or rejects with `visitSkipped` when
 * another visit started while it was waiting.
 */
export function createVisitQueue() {
    let tail = Promise.resolve();
    let generation = 0;
    let starting = false;

    const queue = (task) => {
        const queuedIn = generation;
        const run = tail.then(() => {
            if (generation !== queuedIn) {
                throw Object.assign(new Error('visit skipped'), { visitSkipped: true });
            }
            starting = true;
            try {
                return task();
            } finally {
                starting = false;
            }
        });
        tail = run.then(() => undefined, () => undefined);
        return run;
    };

    /** A visit started; unless it is the one the queue is starting, drop what waits. */
    queue.visitStarting = () => {
        if (!starting) generation += 1;
    };

    return queue;
}

/** A queued visit dropped because the user left the page: nothing to report. */
export const isSkippedVisit = (error) => error?.visitSkipped === true;

/**
 * Whether the visit that dropped a queued one ends on the same page (e.g. a
 * support ticket sent from it) or somewhere else («Anterior», a link): only
 * the first deserves a notice. `onNextFinish(callback)` subscribes to the end
 * of the next visit and returns its unsubscribe; `currentPath()` reads where
 * the browser is.
 */
export function pageStaysAfterDrop(onNextFinish, currentPath) {
    const before = currentPath();
    return new Promise((resolve) => {
        const off = onNextFinish(() => {
            off?.();
            resolve(currentPath() === before);
        });
    });
}

/**
 * A dropped upload reads as interrupted: another visit can start without
 * leaving the page (e.g. sending a support ticket), and the file the user
 * chose must not vanish silently. Where the page was left, its uploader's
 * unmount closes the notice. Any other error is returned as it is.
 */
export const asInterruptedUpload = (error) => (isSkippedVisit(error)
    ? Object.assign(new Error('upload skipped'), { uploadUnfinished: 'interrupted' })
    : error);
