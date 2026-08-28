<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * PR #186 validation round (LF-100072) — guards for the two ways the auto-save
 * could strand itself.
 *
 * The concurrency token (`mapVersionRef`) only ever advanced on a SUCCESSFUL
 * axios response, so any write the server applied but whose response the client
 * never saw froze it: every later auto-save answered 409 and the card sat at
 * "Alterado por outro utilizador" — with a single user, in a single tab — while
 * quietly dropping everything typed after that point. Reproduced live on
 * staging pr181 by cancelling the browser's unsaved-changes prompt (the
 * beforeunload beacon had already been applied: server 824 -> 831, client stuck
 * at 824) and by aborting an in-flight save.
 *
 * The behaviour lives in Detail.jsx, which has no JS test harness here, so —
 * like SimMapPayloadCoverageTest — these are source-level guards. They are
 * deliberately narrow: each one pins a single line that, if it comes back,
 * brings the dead end back with it.
 */
class SimMapConflictRecoveryTest extends TestCase
{
    private function detailSource(): string
    {
        return file_get_contents(base_path('resources/js/Pages/ProcessManagement/Detail.jsx'));
    }

    /** The body of the beforeunload handler, which must only warn. */
    private function beforeUnloadHandler(): string
    {
        $src = $this->detailSource();
        $start = strpos($src, 'const onBeforeUnload = (e) => {');
        $this->assertNotFalse($start, 'onBeforeUnload handler not found in Detail.jsx');
        $end = strpos($src, '};', $start);

        return substr($src, $start, $end - $start);
    }

    /**
     * beforeunload must NOT write. Its prompt can be cancelled, and a beacon
     * fired from there is applied by the server while the page lives on with a
     * stale token — the GC then conflicts with herself for the rest of the
     * page's life. The flush belongs on pagehide, which only fires when the
     * page really is going away.
     */
    public function test_beforeunload_only_warns_and_never_fires_the_beacon(): void
    {
        $handler = $this->beforeUnloadHandler();

        $this->assertStringNotContainsString('beacon()', $handler,
            'beforeunload must not send the save beacon: cancelling the browser prompt would leave the '
            . 'server ahead of the client token and every later auto-save would 409 (PR #186 validation).');
        $this->assertStringContainsString('e.preventDefault()', $handler,
            'beforeunload must still raise the browser\'s unsaved-changes prompt.');
    }

    /** The flush on unload still has to happen — just from pagehide. */
    public function test_pagehide_still_flushes_the_pending_edit(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString('const onPageHide = () => beacon();', $src,
            'the unload flush must stay on pagehide (HIGH-3).');
        $this->assertStringContainsString("window.addEventListener('pagehide', onPageHide)", $src,
            'the pagehide listener must stay registered.');
    }

    /**
     * A 409 must adopt the server's token. Without this the card can never leave
     * the conflict state, because the token only advances on a successful save.
     */
    public function test_the_conflict_branch_adopts_the_servers_current_version(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString('error?.response?.data?.current_version', $src,
            'the 409 handler must read current_version from the response body; the server sends it '
            . 'precisely so the client can re-sync instead of staying frozen (PR #186 validation).');
        $this->assertStringContainsString('conflictRef.current = true', $src,
            'a conflict must pause the auto-save, otherwise every keystroke re-fires a save that can only 409.');
    }

    /**
     * A conflict needs two exits. "Recarregar" alone is a dead end: it throws
     * away everything typed since, which is the very loss this feature exists
     * to prevent.
     */
    public function test_the_conflict_state_offers_both_exits(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString('Recarregar', $src, 'the reload exit must stay.');
        $this->assertStringContainsString('Guardar assim mesmo', $src,
            'a conflict must also let the GC keep her version; otherwise the only way out discards her work.');
        $this->assertStringContainsString('onForceSave', $src,
            'the force-save handler must be wired to the conflict state.');
    }

    /**
     * The token is the map's MAX(id) — strictly monotonic — so a props re-run
     * must never lower it. Re-seeding it blindly put the client behind the
     * server (measured on lf.outsmartis.dev: prop 977 vs server 983) and the
     * next save, the flush on the way out included, died with a 409 and lost
     * the edit.
     */
    public function test_a_props_reload_never_moves_the_token_backwards(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString(
            'mapVersionRef.current = Math.max(mapVersionRef.current ?? 0, initialMapVersion)', $src,
            'the props effect must not re-seed the concurrency token below what the client already knows — '
            . 'the token only ever grows, and a stale prop would strand the next save on a 409.');
        $this->assertStringNotContainsString('mapVersionRef.current = initialMapVersion;', $src,
            'the unconditional re-seed is the bug: it lowers a monotonic token.');
    }

    /**
     * The flush fired while the card unmounts has no UI left to show a conflict
     * on, so a 409 there is silent by construction. It must take the version the
     * server hands back and write once, rather than drop the edit.
     */
    public function test_the_unmount_flush_retries_once_with_the_servers_version(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString('doSaveRef.current?.({ finalFlush: true })', $src,
            'the unmount flush must identify itself, so a 409 there can be recovered instead of swallowed.');
        $this->assertStringContainsString('retryFinalFlush = true', $src,
            'a 409 on the unmount flush must adopt the server version and retry once.');
    }

    /**
     * Without a "Guardar" button, the spot where it used to be must never be
     * blank: either the last-save stamp (seeded from the server, so it survives
     * a refresh) or the plain promise that saving is automatic.
     */
    public function test_the_indicator_is_never_blank_and_survives_a_refresh(): void
    {
        $src = $this->detailSource();

        $this->assertStringContainsString('As alterações são guardadas automaticamente.', $src,
            'a map that was never saved must still say that saving is automatic, instead of showing nothing.');
        $this->assertStringContainsString('initialMapSavedAt', $src,
            'the last-save stamp must be seeded from the server so it does not vanish on every refresh.');
        $this->assertStringContainsString("initialMapSavedAt={proposal?.simulationMapSavedAt || null}", $src,
            'the card must actually receive the server stamp from the page props.');
    }
}
