// LF-100561 — Inertia v1 cancels the visit in flight when another one starts,
// so choosing a second document (CC front/back, the important document) while
// the first was still uploading cancelled the first: «Carregamento
// interrompido». The upload and delete visits of these pages go through one
// queue instead: each starts when the previous one has finished, whatever its
// outcome.

/**
 * A queue of visits. `task` starts the visit and returns a Promise that
 * settles when it finishes (Inertia's onFinish always runs). The returned
 * Promise settles like the task's own.
 */
export function createVisitQueue() {
    let tail = Promise.resolve();

    return (task) => {
        const run = tail.then(() => task());
        tail = run.then(() => undefined, () => undefined);
        return run;
    };
}

/** The one queue shared by every uploader on the page. */
export const queueVisit = createVisitQueue();
