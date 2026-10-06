<?php

namespace App\Http\Controllers;

use App\Models\AcademyConsultantContract;
use App\Models\AcademyTrainee;
use App\Services\Academy\AcademyConsultantContractService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * LF-100170 — contrato de consultor.
 *
 * Lado do formando (role Trainee): ver o estado, descarregar a minuta, devolver
 * contrato assinado + BI/CC. Lado da Academia / CEO: ver os ficheiros e
 * Validar / Rejeitar. A autorização de papel está nas rotas (routes/academy.php);
 * aqui garante-se que um formando só toca no SEU contrato.
 */
class AcademyConsultantContractController extends Controller
{
    public function __construct(private readonly AcademyConsultantContractService $service)
    {
    }

    // ---------------------------------------------------------------
    // Formando
    // ---------------------------------------------------------------

    private function ownContract(): array
    {
        $trainee = AcademyTrainee::where('user_id', Auth::id())->first();
        $contract = $trainee
            ? AcademyConsultantContract::where('trainee_id', $trainee->id)->first()
            : null;

        return [$trainee, $contract];
    }

    public function show()
    {
        [$trainee, $contract] = $this->ownContract();

        if ($contract) {
            $contract->loadMissing(['validator:id,name', 'rejecter:id,name']);
        }

        return Inertia::render('Academy/Trainee/Contract', [
            'trainee' => $trainee ? [
                'id' => $trainee->id,
                'status' => $trainee->status,
            ] : null,
            'contract' => $contract,
            'limits' => [
                'max_mb' => 16,
                'signed_contract' => AcademyConsultantContractService::SIGNED_CONTRACT_MIMES,
                'id_document' => AcademyConsultantContractService::ID_DOCUMENT_MIMES,
            ],
        ]);
    }

    public function file(string $kind)
    {
        [, $contract] = $this->ownContract();
        if (!$contract) {
            abort(404);
        }

        return $this->service->fileResponse($contract, $kind);
    }

    public function submit(Request $request)
    {
        [, $contract] = $this->ownContract();
        if (!$contract) {
            abort(404, 'Ainda não há contrato disponível.');
        }

        if (!$contract->acceptsSubmission()) {
            // Um contrato expurgado (LF-1159) não foi validado — foi eliminado por
            // ter passado o prazo sem conversão. Dizer-lhe "já foi validado" era
            // mandar o formando esperar por um acesso que ninguém lhe vai dar.
            return redirect()->back()->withErrors(['error' => $contract->contractPurged()
                ? 'O contrato foi eliminado ao abrigo do prazo de retenção: para retomar, volte a fazer um teste da Academia — a aprovação gera uma minuta nova.'
                : 'Este contrato já foi validado.']);
        }

        $messages = [
            'signed_contract.required' => 'Carregue o contrato assinado (PDF).',
            'signed_contract.file' => 'Carregue o contrato assinado (PDF).',
            'signed_contract.mimes' => 'O contrato assinado tem de ser um PDF.',
            'signed_contract.mimetypes' => 'O contrato assinado tem de ser um PDF.',
            'signed_contract.max' => 'O contrato assinado não pode exceder 16MB.',
            'id_document.required' => 'Carregue a cópia do BI/CC (PDF, JPG ou PNG).',
            'id_document.file' => 'Carregue a cópia do BI/CC (PDF, JPG ou PNG).',
            'id_document.mimes' => 'A cópia do BI/CC tem de ser um PDF, JPG ou PNG.',
            'id_document.mimetypes' => 'A cópia do BI/CC tem de ser um PDF, JPG ou PNG.',
            'id_document.max' => 'A cópia do BI/CC não pode exceder 16MB.',
        ];

        // `mimes` e `mimetypes` verificam ambos pelo conteúdo (finfo); o serviço
        // volta a confirmar antes de gravar e deriva a extensão do MIME detetado.
        $request->validate([
            'signed_contract' => 'required|file|mimes:pdf|mimetypes:application/pdf|max:16384',
            'id_document' => 'required|file|mimes:pdf,jpg,jpeg,png|mimetypes:application/pdf,image/jpeg,image/png|max:16384',
        ], $messages);

        $this->service->submit($contract, $request->file('signed_contract'), $request->file('id_document'));

        return redirect()->route('academy.trainee.contract')
            ->with('success', 'Contrato assinado e BI/CC recebidos. A Academia vai validar a assinatura.');
    }

    // ---------------------------------------------------------------
    // Academia / CEO
    // ---------------------------------------------------------------

    private function contractForTrainee(int $traineeId): AcademyConsultantContract
    {
        $trainee = AcademyTrainee::findOrFail($traineeId);

        return AcademyConsultantContract::where('trainee_id', $trainee->id)->firstOrFail();
    }

    public function managementFile(int $id, string $kind)
    {
        return $this->service->fileResponse($this->contractForTrainee($id), $kind);
    }

    public function validateContract(Request $request, int $id)
    {
        $contract = $this->contractForTrainee($id);
        $contract->loadMissing('trainee');

        if (!$contract->awaitsDecision()) {
            return redirect()->back()->withErrors(['error' => 'Não há uma entrega completa (contrato assinado + BI/CC) para validar.']);
        }

        $validated = $request->validate([
            'target_role' => ['required', Rule::in(AcademyTrainee::POST_TRAINEE_ROLES)],
            'agent_code'  => ['required', 'string', 'max:50', Rule::unique('users', 'agent_code')->ignore($contract->trainee->user_id)],
        ], [
            'target_role.required' => 'Indique o cargo de destino.',
            'target_role.in' => 'Cargo de destino inválido.',
            'agent_code.required' => 'O código de agente é obrigatório.',
            'agent_code.unique'   => 'Este código de agente já está atribuído a outro utilizador.',
            'agent_code.max'      => 'O código de agente não pode ter mais de 50 caracteres.',
        ]);

        try {
            $this->service->validateSignature($contract, $request->user(), $validated['target_role'], $validated['agent_code']);
        } catch (\RuntimeException $e) {
            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }

        return redirect()->back()->with('success', 'Assinatura validada. O formando passou a ter acesso à plataforma.');
    }

    public function rejectContract(Request $request, int $id)
    {
        $contract = $this->contractForTrainee($id);

        if (!$contract->awaitsDecision()) {
            return redirect()->back()->withErrors(['error' => 'Não há uma entrega completa (contrato assinado + BI/CC) para rejeitar.']);
        }

        $validated = $request->validate([
            'reason' => 'required|string|min:5|max:2000',
        ], [
            'reason.required' => 'Indique o motivo da rejeição.',
            'reason.min' => 'Descreva o motivo da rejeição.',
        ]);

        $this->service->reject($contract, $request->user(), $validated['reason']);

        return redirect()->back()->with('success', 'Entrega rejeitada. O formando foi avisado e pode voltar a submeter.');
    }
}
