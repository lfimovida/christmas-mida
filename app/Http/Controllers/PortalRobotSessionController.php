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

    private static function sessionFor(Proposal $proposal, string $uuid): PortalRobotSession
    {
        return PortalRobotSession::where('uuid', $uuid)->where('proposal_id', $proposal->id)->firstOrFail();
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
        ], [
            'holder_id.in' => 'Titular inválido para este processo.',
        ]);

        [$session, $refusal] = PortalRobotSessionService::start(
            $proposal,
            AccountHolder::findOrFail($data['holder_id']),
            $data['portal'],
            $data['docs']
        );
        if (! $session) {
            return response()->json(['message' => $refusal], 422);
        }

        return response()->json([
            'session' => PortalRobotSessionService::payload($session),
            'stream'  => PortalRobotSessionService::stream($session),
        ], 201);
    }

    public function show(string $token, string $uuid): JsonResponse
    {
        $proposal = self::proposalFor($token);

        return response()->json(['session' => PortalRobotSessionService::payload(self::sessionFor($proposal, $uuid))]);
    }

    /** Um bilhete novo (a página voltou a ligar-se: separador recarregado, rede caiu). */
    public function ticket(string $token, string $uuid): JsonResponse
    {
        $proposal = self::proposalFor($token);
        $session = PortalRobotSessionService::refresh(self::sessionFor($proposal, $uuid));
        $stream = PortalRobotSessionService::stream($session);
        if (! $stream) {
            return response()->json(['message' => 'Esta ligação ao portal já terminou.', 'session' => PortalRobotSessionService::payload($session)], 409);
        }

        return response()->json(['stream' => $stream]);
    }

    public function cancel(string $token, string $uuid): JsonResponse
    {
        $proposal = self::proposalFor($token);
        $session = self::sessionFor($proposal, $uuid);
        PortalRobotSessionService::cancel($session);

        return response()->json(['session' => PortalRobotSessionService::payload($session->fresh())]);
    }
}
