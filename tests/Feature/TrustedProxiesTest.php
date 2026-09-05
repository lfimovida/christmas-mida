<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * LF-1129 — trusted proxies.
 *
 * The app only ever receives traffic through Traefik (Coolify), which terminates TLS and
 * forwards the real client data in X-Forwarded-*. Before the fix, AppServiceProvider called
 * Symfony's Request::setTrustedProxies(['*'], …) directly. Symfony has no '*' wildcard (only
 * Laravel's TrustProxies middleware translates it), and that middleware resets the
 * trusted-proxy list to [] on every request anyway — so nothing was trusted and
 * $request->ip() returned the Traefik container IP (172.18.0.x) for every visitor.
 *
 * Blast radius of that bug: every per-IP throttle collapsed into a single global bucket, and
 * every IP written to an audit/legal column (proposal_rgpd_consents.signed_ip /
 * rejected_ip, proposals.bank_selected_confirmed_ip, real_estate_leads.ip_address,
 * sessions.ip_address) recorded the proxy instead of the client.
 */
class TrustedProxiesTest extends TestCase
{
    /** Traefik's address inside the Coolify Docker bridge network. */
    private const PROXY_IP = '172.18.0.5';

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/__lf1129-request-info', fn (Request $request) => response()->json([
            'ip' => $request->ip(),
            'ips' => $request->ips(),
            'trusted' => $request->isFromTrustedProxy(),
            'secure' => $request->isSecure(),
            'host' => $request->getHost(),
        ]));
    }

    /** Issue a request that reaches PHP from $peer, carrying the given forwarded headers. */
    private function fromPeer(string $peer, array $headers = [])
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $peer])
            ->getJson('/__lf1129-request-info', $headers);
    }

    public function test_client_ip_is_taken_from_x_forwarded_for_behind_the_proxy(): void
    {
        $this->fromPeer(self::PROXY_IP, ['X-Forwarded-For' => '203.0.113.9'])
            ->assertOk()
            ->assertJsonPath('trusted', true)
            ->assertJsonPath('ip', '203.0.113.9');
    }

    public function test_forwarded_proto_and_host_are_honoured_so_no_force_scheme_hack_is_needed(): void
    {
        // Traefik terminates TLS. Without HEADER_X_FORWARDED_PROTO/HOST in the trusted set
        // the app would believe it is serving plain HTTP on the container's own host and
        // would need a URL::forceScheme('https') workaround — the codebase has none, and
        // must not grow one.
        $this->fromPeer(self::PROXY_IP, [
            'X-Forwarded-For' => '203.0.113.9',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'lf.outsmartis.dev',
            'X-Forwarded-Port' => '443',
        ])
            ->assertOk()
            ->assertJsonPath('secure', true)
            ->assertJsonPath('host', 'lf.outsmartis.dev');
    }

    public function test_forwarded_for_entries_prepended_by_the_client_do_not_win(): void
    {
        // A client may put anything in X-Forwarded-For before Traefik appends the address it
        // actually saw. Symfony walks the chain, drops the trusted hops and returns the
        // right-most untrusted entry — the address that really reached the proxy — so the
        // attacker-controlled prefix never becomes $request->ip().
        $this->fromPeer(self::PROXY_IP, ['X-Forwarded-For' => '8.8.8.8, 203.0.113.9'])
            ->assertOk()
            ->assertJsonPath('ip', '203.0.113.9')
            ->assertJsonPath('ips', ['203.0.113.9', '8.8.8.8']);
    }

    public function test_a_public_peer_cannot_spoof_its_ip_with_a_forwarded_for_header(): void
    {
        // We trust private ranges only, not Laravel's `at: '*'` ("trust whichever peer
        // connected to us"). A request that did not come through the proxy is therefore not
        // trusted, and its X-Forwarded-For is ignored entirely: ip() stays the real peer.
        $this->fromPeer('198.51.100.4', ['X-Forwarded-For' => '8.8.8.8'])
            ->assertOk()
            ->assertJsonPath('trusted', false)
            ->assertJsonPath('ip', '198.51.100.4');
    }

    public function test_client_ip_survives_when_apache_mod_remoteip_already_rewrote_remote_addr(): void
    {
        // The Dockerfile enables mod_remoteip with RemoteIPInternalProxy 10.0.0.0/8 and
        // 172.16.0.0/12, so Apache may hand PHP the real client as REMOTE_ADDR while leaving
        // an attacker-supplied prefix behind in X-Forwarded-For. Because that public address
        // is not in our trusted set, the leftover header is discarded rather than believed —
        // this is precisely the case `at: '*'` would get wrong, since it would trust the
        // client as if it were the proxy.
        $this->fromPeer('203.0.113.9', ['X-Forwarded-For' => '8.8.8.8'])
            ->assertOk()
            ->assertJsonPath('ip', '203.0.113.9');
    }

    protected function tearDown(): void
    {
        // Trusted proxies live in static state on Symfony's Request — don't leak into the
        // next test.
        Request::setTrustedProxies([], 0);

        parent::tearDown();
    }
}
