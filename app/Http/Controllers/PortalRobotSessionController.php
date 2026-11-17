<?php

namespace App\Http\Controllers;

use App\Models\AccountHolder;
use App\Models\PortalRobotSession;
use App\Models\Proposal;
use App\Services\PortalRobot\PortalRobotSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * LF-1560 (fatia 2) — «Obter automaticamente» na página pública do pedido de
 * documentos (o token é o acesso, como no resto da página).
 *
 * Estas rotas só abrem, consultam e cancelam sessões. O login do cliente não
 * passa por aqui: vai da página diretamente para o serviço de sessões, pelo
 * WebSocket. Com a flag ou o serviço por configurar: 404.
 */
class PortalRobotSessionController extends Controller
{
    private static function proposalFor(string $token): Proposal
    {
        abort_unless(PortalRobotSessionService::available(), 404);
        $proposal = Proposal::where('docs_request_token', $token)->firstOrFail();
        abort_if($proposal->rgpdWithdrawn() || in_array($proposal->stage, Proposal::COMPLETED_STAGES, true), 404);

        return $proposal;
    }

    /**
     * MED-1 (revisão do #805): só o separador que abriu a sessão — o que tem
     * o segredo devolvido pelo start, guardado apenas na memória da página —
     * vê o estado, pede bilhetes ou cancela. Sem ele: 404, como se não existisse.
     */
    private static function sessionFor(Request $request, Proposal $proposal, string $uuid): PortalRobotSession
    {
        $session = PortalRobotSession::where('uuid', $uuid)->where('proposal_id', $proposal->id)->firstOrFail();
        abort_unless(PortalRobotSessionService::tabMatches($session, $request->header(PortalRobotSessionService::TAB_HEADER)), 404);

        return $session;
    }

    /**
     * LF-1629: what the page re-reads while a session runs after the client
     * closed the modal (or from another tab). The same list the page gets on
     * load, no uuid — a plain JSON read, so it never interrupts an upload the
     * way an Inertia reload would.
     */
    public function index(string $token): JsonResponse
    {
        return response()->json(['sessions' => PortalRobotSessionService::pageSessions(self::proposalFor($token))]);
    }

    public function start(Request $request, string $token): JsonResponse
    {
        $proposal = self::proposalFor($token);
        $proposal->loadProposalDetails();
        $holderIds = $proposal->proposalDetails?->accountHolders()->pluck('id')->all() ?? [];

        $data = $request->validate([
            'holder_id' => ['required', 'integer', \Illuminate\Validation\Rule::in($holderIds)],
            'portal'    => ['required', 'in:at,ss'],
            'docs'      => ['required', 'array', 'min:1', 'max:10'],
            'docs.*'    => ['string', \Illuminate\Validation\Rule::in(PortalRobotSessionService::ROBOT_DOCS)],
            // LOW-7: a autorização da página, com a versão do texto que foi mostrado
            'consent'         => ['accepted'],
            'consent_version' => ['required', 'string', \Illuminate\Validation\Rule::in([PortalRobotSessionService::CONSENT_VERSION])],
        ], [
            'holder_id.in'       => 'Titular inválido para este processo.',
            'consent.accepted'   => 'É preciso autorizar a obtenção dos documentos.',
            'consent_version.in' => 'A página está desatualizada. Recarrega-a e tenta de novo.',
        ]);

        [$session, $refusal, $tabKey] = PortalRobotSessionService::start(
            $proposal,
            AccountHolder::findOrFail($data['holder_id']),
            $data['portal'],
            $data['docs'],
            $data['consent_version']
        );
        if (! $session) {
            return response()->json(['message' => $refusal], 422);
        }

        return response()->json([
            'session' => PortalRobotSessionService::payload($session, withId: true),
            'stream'  => PortalRobotSessionService::stream($session),
            // só nesta resposta; a página guarda-o em memória (nunca em storage)
            'tab_key' => $tabKey,
        ], 201);
    }

    public function show(Request $request, string $token, string $uuid): JsonResponse
    {
        $proposal = self::proposalFor($token);

        return response()->json(['session' => PortalRobotSessionService::payload(self::sessionFor($request, $proposal, $uuid), withId: true)]);
    }

    /** Um bilhete novo (a página voltou a ligar-se: separador recarregado, rede caiu). */
    public function ticket(Request $request, string $token, string $uuid): JsonResponse
    {
        $proposal = self::proposalFor($token);
        $session = PortalRobotSessionService::refresh(self::sessionFor($request, $proposal, $uuid));
        $stream = PortalRobotSessionService::stream($session);
        if (! $stream) {
            return response()->json(['message' => 'Esta ligação ao portal já terminou.', 'session' => PortalRobotSessionService::payload($session, withId: true)], 409);
        }

        return response()->json(['stream' => $stream]);
    }

    public function cancel(Request $request, string $token, string $uuid): JsonResponse
    {
        $proposal = self::proposalFor($token);
        $session = self::sessionFor($request, $proposal, $uuid);
        PortalRobotSessionService::cancel($session);

        return response()->json(['session' => PortalRobotSessionService::payload($session->fresh(), withId: true)]);
    }
}
