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
