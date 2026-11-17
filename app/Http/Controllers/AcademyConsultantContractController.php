<?php

namespace App\Http\Controllers;

use App\Models\AcademyConsultantContract;
use App\Models\AcademyTrainee;
use App\Services\Academy\AcademyConsultantContractService;
use App\Support\ConsultantContractAccess;
use App\Support\PortugueseIds;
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
 *
 * LF-1161 — a página do contrato e o contrato assinado continuam abertos, só em
 * leitura, a quem JÁ FOI formando e foi convertido: é o histórico do próprio
 * contrato e o único sítio onde o titular lê que a cópia do BI/CC foi eliminada.
 * Essas duas rotas saem do grupo role:Trainee e a regra vive em ownContract().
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

    /**
     * LF-1161 — quem pode abrir a página: o formando (como sempre) ou quem foi
     * formando e foi convertido, com o contrato assinado entregue — a regra
     * vive em ConsultantContractAccess, a mesma que desenha o cartão da
     * homepage. Este último só LÊ: nada de minuta, entrega, nem cópia do BI/CC.
     * Qualquer outro utilizador recebe o mesmo que o middleware de papel lhe
     * dava antes — volta à homepage.
     *
     * @return array{0: ?AcademyTrainee, 1: ?AcademyConsultantContract, 2: bool}|null
     *         [formando, contrato, sóLeitura] ou null quando não tem acesso.
     */
    private function contractAccess(): ?array
    {
        if (Auth::user()->hasRole('Trainee')) {
            [$trainee, $contract] = $this->ownContract();

            return [$trainee, $contract, false];
        }

        $contract = ConsultantContractAccess::convertedContract(Auth::user());

        return $contract ? [$contract->trainee, $contract, true] : null;
    }

    private function denied()
    {
        // O mesmo que RoleMiddleware devolvia quando estas rotas eram role:Trainee.
        if (request()->expectsJson()) {
            return response()->json(['message' => 'Não tem permissão para aceder a este recurso.'], 403);
        }

        return redirect()->route('homepage')->with('error', 'Não tem permissão para aceder a esta página.');
    }

    public function show()
    {
        $access = $this->contractAccess();
        if (!$access) {
            return $this->denied();
        }
        [$trainee, $contract, $readOnly] = $access;

        if ($contract) {
            $contract->loadMissing(['validator:id,name', 'rejecter:id,name']);
        }

        // LF-1509 — antes da minuta, o formando confirma os dados quando falta
        // algum ou algum foi lido do Cartão de Cidadão. A leitura do CC (se
        // ligada) corre aqui, uma vez por contrato, e só preenche o que falta.
        $confirmation = null;
        if (!$readOnly && $this->service->needsConfirmation($contract, $trainee)) {
            $this->service->prefillFromCitizenCard($trainee, $contract);
            $confirmation = $this->service->confirmationForm($trainee, $contract);
        }

        return Inertia::render('Academy/Trainee/Contract', [
            'confirmation' => $confirmation,
            'trainee' => $trainee ? [
                'id' => $trainee->id,
                'status' => $trainee->status,
            ] : null,
            'contract' => $contract,
            'readOnly' => $readOnly,
            'limits' => [
                'max_mb' => 16,
                'signed_contract' => AcademyConsultantContractService::SIGNED_CONTRACT_MIMES,
                'id_document' => AcademyConsultantContractService::ID_DOCUMENT_MIMES,
            ],
        ]);
    }

    public function file(string $kind)
    {
        $access = $this->contractAccess();
        if (!$access) {
            return $this->denied();
        }
        [, $contract, $readOnly] = $access;
        if (!$contract) {
            abort(404);
        }

        // Depois da conversão só o contrato assinado continua a ser dele para
        // abrir: a minuta já não tem uso e a cópia do BI/CC foi eliminada.
        if ($readOnly && $kind !== AcademyConsultantContractService::KIND_ASSINADO) {
            abort(404);
        }

        // LF-1509 — a minuta só sai depois de o formando confirmar os dados.
        if ($kind === AcademyConsultantContractService::KIND_MINUTA && !$readOnly
            && $this->service->needsConfirmation($contract, $access[0])) {
            return redirect()->route('academy.trainee.contract')
                ->withErrors(['error' => 'Antes de descarregar a minuta, confirme os seus dados no formulário desta página.']);
        }

        return $this->service->fileResponse($contract, $kind);
    }

    /**
     * LF-1509 — o formando confirma ou completa os dados da minuta. Só os SEUS:
     * o formando e o contrato vêm da sessão (ownContract), nunca do pedido.
     */
    public function confirmData(Request $request)
    {
        [$trainee, $contract] = $this->ownContract();
        if (!$contract || !$trainee) {
            abort(404, 'Ainda não há contrato disponível.');
        }

        // Sem candidatura não há onde gravar (needsConfirmation já não mostra o formulário).
        if (!$trainee->candidate) {
            return redirect()->route('academy.trainee.contract')
                ->withErrors(['error' => 'Não foi possível guardar os dados: a sua inscrição na Academia não foi encontrada. Fale com a Academia.']);
        }

        if (!$this->service->needsConfirmation($contract, $trainee)) {
            return redirect()->route('academy.trainee.contract')
                ->withErrors(['error' => 'Os dados deste contrato já não podem ser alterados aqui. Fale com a Academia se algum estiver errado.']);
        }

        $trainee->loadMissing('user');
        $ibanEditable = trim((string) $trainee->user?->iban) === '';

        $request->merge([
            'nif' => preg_replace('/\s+/', '', (string) $request->input('nif')),
            'iban' => strtoupper(preg_replace('/\s+/', '', (string) $request->input('iban'))),
        ]);

        $validated = $request->validate([
            'nome_completo' => 'required|string|max:150',
            'data_nascimento' => 'required|date_format:Y-m-d|before:today',
            'nif' => ['required', 'string', function ($attribute, $value, $fail) {
                if (PortugueseIds::nif($value) === null) {
                    $fail('O NIF não é válido. Confirme os 9 algarismos.');
                }
            }],
            'numero_cc' => ['required', 'string', 'max:20', 'regex:/^[0-9A-Za-z][0-9A-Za-z \-]{5,19}$/'],
            'validade_cc' => 'required|date_format:Y-m-d|after:today',
            'morada' => 'required|string|max:255',
            'codigo_postal' => ['required', 'regex:/^\d{4}-\d{3}$/'],
            'localidade' => 'required|string|max:100',
            'telemovel' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 ]{9,19}$/'],
            'iban' => $ibanEditable ? ['required', 'regex:/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/'] : ['nullable'],
        ], [
            'nome_completo.required' => 'Indique o nome completo.',
            'data_nascimento.required' => 'Indique a data de nascimento.',
            'data_nascimento.before' => 'A data de nascimento tem de ser anterior a hoje.',
            'data_nascimento.date_format' => 'Indique a data de nascimento.',
            'nif.required' => 'Indique o NIF.',
            'numero_cc.required' => 'Indique o n.º do Cartão de Cidadão.',
            'numero_cc.regex' => 'O n.º do Cartão de Cidadão tem um formato inválido.',
            'numero_cc.max' => 'O n.º do Cartão de Cidadão tem um formato inválido.',
            'validade_cc.required' => 'Indique a validade do Cartão de Cidadão.',
            'validade_cc.date_format' => 'Indique a validade do Cartão de Cidadão.',
            'validade_cc.after' => 'O Cartão de Cidadão tem de estar dentro da validade.',
            'morada.required' => 'Indique a morada.',
            'codigo_postal.required' => 'Indique o código postal.',
            'codigo_postal.regex' => 'O código postal tem de ter o formato 0000-000.',
            'localidade.required' => 'Indique a localidade.',
            'telemovel.required' => 'Indique o telemóvel.',
            'telemovel.regex' => 'O telemóvel não é válido.',
            'iban.required' => 'Indique o IBAN.',
            'iban.regex' => 'O IBAN não é válido.',
        ]);

        // LF-1509 — o email não entra: liga a candidatura ao utilizador
        // (READ_ONLY_FIELDS) e um email enviado no pedido é ignorado.
        $validated['nif'] = PortugueseIds::nif($validated['nif']);
        // Um n.º de CC com o formato e o dígito de controlo certos fica como vem impresso.
        $validated['numero_cc'] = PortugueseIds::citizenCardNumber($validated['numero_cc']) ?? trim($validated['numero_cc']);
        $validated = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $validated);
        if (!$ibanEditable) {
            unset($validated['iban']);
        }

        $this->service->confirmData($trainee, $contract, $validated);

        return redirect()->route('academy.trainee.contract')
            ->with('success', 'Dados confirmados. A minuta foi atualizada e já a pode descarregar.');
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

    public function managementFile(Request $request, int $id, string $kind)
    {
        $contract = $this->contractForTrainee($id);

        // LF-100652 — o link da página de revisão leva o token: se a entrega
        // mudou entretanto, não se abre outro ficheiro em nome da revisão.
        $token = $request->query('review_token');
        if (is_string($token) && $contract->awaitsDecision() && !hash_equals($contract->reviewToken(), $token)) {
            abort(409, 'Os ficheiros do contrato mudaram depois da revisão; reveja de novo.');
        }

        return $this->service->fileResponse($contract, $kind);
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
            'review_token' => ['required', 'string'],
        ], [
            'review_token.required' => 'Os ficheiros do contrato mudaram depois da revisão; reveja de novo.',
            'target_role.required' => 'Indique o cargo de destino.',
            'target_role.in' => 'Cargo de destino inválido.',
            'agent_code.required' => 'O código de agente é obrigatório.',
            'agent_code.unique'   => 'Este código de agente já está atribuído a outro utilizador.',
            'agent_code.max'      => 'O código de agente não pode ter mais de 50 caracteres.',
        ]);

        try {
            $this->service->validateSignature($contract, $request->user(), $validated['target_role'], $validated['agent_code'], $validated['review_token']);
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
            'review_token' => ['required', 'string'],
        ], [
            'review_token.required' => 'Os ficheiros do contrato mudaram depois da revisão; reveja de novo.',
            'reason.required' => 'Indique o motivo da rejeição.',
            'reason.min' => 'Descreva o motivo da rejeição.',
        ]);

        try {
            $this->service->reject($contract, $request->user(), $validated['reason'], $validated['review_token']);
        } catch (\RuntimeException $e) {
            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }

        return redirect()->back()->with('success', 'Entrega rejeitada. O formando foi avisado e pode voltar a submeter.');
    }
}
