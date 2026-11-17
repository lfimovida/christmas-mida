<?php

namespace App\Services\Academy;

use App\Models\AcademyConsultantContract;
use App\Models\AcademyModule;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademyTrainee;
use App\Models\User;
use App\Services\EmailNotificationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * LF-100170 — Academia → Consultor: fluxo automático.
 *
 *  1. O formando passa os testes (avaliação positiva) → o sistema gera a
 *     minuta do contrato de consultor pré-preenchida com os dados da
 *     candidatura e avisa-o por email.
 *  2. O formando devolve o contrato assinado + cópia do BI/CC pela área do
 *     formando (disco privado, tipo verificado no servidor).
 *  3. Academia / CEO confere a assinatura contra o BI e Valida ou Rejeita
 *     (com motivo). A validação é o que converte o formando em consultor e lhe
 *     dá acesso à plataforma — via AcademyTraineeConversionService, o mesmo
 *     código do antigo "Concluir Formação".
 *
 * Tudo o que envia email é best-effort (regra da casa): nunca trava o fluxo.
 */
class AcademyConsultantContractService
{
    public const DISK = 'private';

    public const KIND_MINUTA = 'minuta';
    public const KIND_ASSINADO = 'assinado';
    public const KIND_IDENTIFICACAO = 'identificacao';

    /** MIME aceites por ficheiro — verificados pelo conteúdo, não pela extensão. */
    public const SIGNED_CONTRACT_MIMES = ['application/pdf'];
    public const ID_DOCUMENT_MIMES = ['application/pdf', 'image/jpeg', 'image/png'];

    private const MIME_EXTENSIONS = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function __construct(private readonly AcademyTraineeConversionService $conversion)
    {
    }

    // ------------------------------------------------------------------
    // 1. Avaliação positiva → minuta
    // ------------------------------------------------------------------

    /** Fração da pontuação máxima que conta como aprovação (mesmo critério do aviso de reprovação, LF-072). */
    public function passingThreshold(): float
    {
        $t = (float) config('academy.contract_passing_threshold', 0.5);

        return ($t > 0 && $t <= 1) ? $t : 0.5;
    }

    /**
     * Uma tentativa conta como aprovada quando está totalmente avaliada (as
     * escolhas múltiplas são corrigidas na submissão; perguntas de texto ou a
     * opção "Outra" só depois de o formador avaliar) e a pontuação atinge o
     * limiar sobre a pontuação máxima do teste.
     */
    public function attemptPassed(AcademyQuizAttempt $attempt): bool
    {
        if (!in_array($attempt->status, ['completed', 'graded'], true)) {
            return false;
        }

        $attempt->loadMissing(['quiz.questions', 'answers']);

        if (!$attempt->quiz) {
            return false;
        }

        // Ainda há respostas à espera de correção manual → não é uma avaliação.
        if ($attempt->status !== 'graded' && $attempt->answers->contains(fn ($a) => $a->is_correct === null)) {
            return false;
        }

        $max = (float) ($attempt->quiz->pontuacao_maxima ?? 0);
        if ($max <= 0) {
            $max = (float) $attempt->quiz->questions->sum('pontuacao');
        }
        if ($max <= 0) {
            return false;
        }

        return (float) $attempt->score >= $max * $this->passingThreshold();
    }

    /**
     * "Acabou a Academia" = tem uma tentativa aprovada num teste ativo de CADA
     * módulo ativo do seu perfil que tenha testes. Sem módulos com teste não há
     * nada que aprove — devolve false em vez de disparar contratos a esmo.
     */
    public function traineeCompletedAcademy(AcademyTrainee $trainee): bool
    {
        $trainee->loadMissing(['candidate', 'currentClass']);

        $tipo = AcademyModule::tipoForCargo($trainee->candidate?->cargo_pretendido)
            ?? $trainee->currentClass?->tipo
            ?? 'consultor';

        $moduleIds = AcademyModule::where('is_active', true)
            ->where('tipo', $tipo)
            ->whereHas('quizzes', fn ($q) => $q->where('is_active', true))
            ->pluck('id');

        if ($moduleIds->isEmpty()) {
            return false;
        }

        $attempts = AcademyQuizAttempt::where('trainee_id', $trainee->id)
            ->whereIn('status', ['completed', 'graded'])
            ->with(['quiz.questions', 'answers'])
            ->get();

        foreach ($moduleIds as $moduleId) {
            $passed = $attempts->first(fn ($a) => $a->quiz
                && (int) $a->quiz->module_id === (int) $moduleId
                && $a->quiz->is_active
                && $this->attemptPassed($a));

            if (!$passed) {
                return false;
            }
        }

        return true;
    }

    /**
     * Ponto de entrada chamado depois de uma tentativa ficar avaliada (submissão
     * de escolha múltipla ou correção do formador). Gera a minuta UMA vez por
     * formando, e só quando a Academia está concluída com aproveitamento.
     */
    public function handleEvaluatedAttempt(AcademyQuizAttempt $attempt): ?AcademyConsultantContract
    {
        $attempt->loadMissing(['trainee.candidate', 'trainee.user']);
        $trainee = $attempt->trainee;

        if (!$trainee || !$trainee->user) {
            return null;
        }

        if (!in_array($trainee->status, ['registered', 'in_training'], true)) {
            return null;
        }

        // Uma minuta por formando — mas um contrato EXPURGADO pela retenção
        // (LF-1159) já não é contrato: os ficheiros saíram do disco e o processo
        // de recrutamento tinha acabado. Contá-lo aqui tornava impossível a minuta
        // nova que as duas páginas indicam como caminho para retomar: esta é a
        // única entrada para o generateContract(), e a linha expurgada fica
        // (revisão de 11/09). O generateContract() limpa a marca ao gerar.
        if (AcademyConsultantContract::where('trainee_id', $trainee->id)->whereNull('contract_purged_at')->exists()) {
            return null;
        }

        if (!$this->attemptPassed($attempt)) {
            return null;
        }

        if (!$this->traineeCompletedAcademy($trainee)) {
            return null;
        }

        return $this->generateContract($trainee, $attempt);
    }

    /**
     * Gera a minuta em PDF (DomPDF) para o disco privado e cria o registo.
     * Idempotente: um formando com registo mantém-no (a minuta é regenerada).
     */
    public function generateContract(AcademyTrainee $trainee, ?AcademyQuizAttempt $attempt = null, bool $notify = true): AcademyConsultantContract
    {
        $trainee->loadMissing(['candidate', 'user']);

        $data = $this->contractData($trainee);
        $bytes = Pdf::loadView('pdf.academy.consultant-contract', $data)
            ->setPaper('a4')
            ->output();

        $path = sprintf('academy/contracts/%d/minuta-contrato-%s.pdf', $trainee->id, now()->format('Ymd-His'));
        $this->putPrivate($path, $bytes);

        $contract = AcademyConsultantContract::firstOrNew(['trainee_id' => $trainee->id]);
        if ($contract->exists && $contract->contract_path) {
            $this->deletePrivate($contract->contract_path, except: [$path]);
        }
        $contract->fill([
            'triggered_by_attempt_id' => $attempt?->id ?? $contract->triggered_by_attempt_id,
            'status' => $contract->exists ? $contract->status : AcademyConsultantContract::STATUS_GENERATED,
            'contract_path' => $path,
            'generated_at' => now(),
        ]);

        // Uma minuta nova depois da retenção (LF-1159) é um processo de
        // recrutamento que RECOMEÇA — é o caminho que as duas páginas indicam
        // ("peça à Academia uma minuta nova"). Sem isto a marca de expurgo ficava
        // na linha: o acceptsSubmission() continuava falso (o formando não podia
        // entregar) e a varredura, que só olha para linhas sem marca, nunca mais
        // tocava na minuta nova — o expurgo fabricava o estado em que os dados
        // que apagava ficavam para sempre (revisão de 11/09). Mesma lição do
        // submit(), que limpa as marcas do BI/CC ao receber uma entrega nova.
        //
        // E recomeça mesmo: os ficheiros da entrega anterior já não existem, por
        // isso o estado e a data dessa entrega também saem — senão a página do
        // formando dizia "entrega recebida em …, aguarda validação" sobre nada.
        if ($contract->contract_purged_at) {
            // A cópia do BI/CC do ciclo anterior vai com ele. A varredura do
            // BI/CC conta a partir do `submitted_at`, que aqui fica a NULL: um
            // ficheiro deixado para trás nunca mais seria alcançado por ela
            // (revisão de 11/09).
            $this->deletePrivate($contract->id_document_path);

            $contract->fill([
                'status' => AcademyConsultantContract::STATUS_GENERATED,
                'submitted_at' => null,
                'signed_contract_path' => null,
                'signed_contract_mime' => null,
                'contract_purged_at' => null,
                'contract_purge_reason' => null,
                'id_document_path' => null,
                'id_document_mime' => null,
                'id_document_purged_at' => null,
                'id_document_purge_reason' => null,
                // LF-1509 — um recomeço volta a pedir a confirmação dos dados.
                'cc_read_at' => null,
                'contract_data_sources' => null,
                'data_confirmed_at' => null,
            ]);
        }

        $contract->save();

        // LF-1509 — a minuta regenerada depois de o formando confirmar os dados
        // não é uma minuta nova: o email de «contrato pronto» já saiu.
        if (!$notify) {
            return $contract;
        }

        $this->notify('academy_contract_ready', [
            'trainee_name' => $data['nome'],
            'trainee_user_id' => $trainee->user?->id,
            'cargo' => $data['cargo'],
            'contract_url' => \App\Support\AppUrl::route('academy.trainee.contract'),
            'date' => now()->format('d/m/Y'),
        ], $contract, $trainee->user?->email);

        return $contract;
    }

    /**
     * Campos pré-preenchidos a partir da candidatura (fonte principal) com o
     * utilizador como fallback. Não se acrescentam campos ao formulário de
     * inscrição: o que não existir sai em branco na minuta, marcado
     * "(a preencher)".
     */
    public function contractData(AcademyTrainee $trainee): array
    {
        $c = $trainee->candidate;
        $u = $trainee->user;

        // A candidatura ganha quando tem valor; um valor só com espaços conta
        // como em falta e cai para o utilizador (só campos que existem nos dois).
        $birth = $c?->data_nascimento ?: $u?->birth_date;
        if ($birth && !$birth instanceof Carbon) {
            try {
                $birth = Carbon::parse($birth);
            } catch (\Throwable) {
                $birth = null;
            }
        }

        $ccValidity = $c?->validade_cc;
        $codigoPostal = trim((string) ($c?->codigo_postal ?? ''));
        $localidade = trim((string) ($c?->localidade ?? ''));
        $issued = now()->locale('pt_PT');

        return [
            'nome' => $this->firstFilled($c?->nome_completo, $u?->name),
            'data_nascimento' => $birth?->format('d/m/Y') ?? '',
            'nif' => $this->firstFilled($c?->nif, $u?->taxpayer_number),
            'numero_cc' => $this->firstFilled($c?->numero_cc),
            'validade_cc' => $ccValidity?->format('d/m/Y') ?? '',
            'morada' => $this->firstFilled($c?->morada, $u?->morada),
            'codigo_postal_localidade' => trim($codigoPostal . ' ' . $localidade),
            'email' => $this->firstFilled($c?->email, $u?->email),
            'telemovel' => $this->firstFilled($c?->telemovel, $c?->contacto, $u?->phone_number),
            'iban' => $this->firstFilled($u?->iban),
            'cargo' => $this->firstFilled($c?->cargo_pretendido) ?: 'Consultor',
            'data_emissao' => $issued->format('d/m/Y'),
            'data_emissao_extenso' => $issued->isoFormat('D [de] MMMM [de] YYYY'),
            'local_celebracao' => trim((string) config('academy.contract_place', '')),
        ];
    }

    /** O primeiro valor não vazio (depois de aparar), ou '' — nunca null. */
    private function firstFilled(mixed ...$values): string
    {
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    // ------------------------------------------------------------------
    // 1b. Confirmação dos dados antes da minuta (LF-1509, parte 2)
    // ------------------------------------------------------------------

    /**
     * Campos do formulário de confirmação: coluna da candidatura (ou `iban`, do
     * utilizador) => [rótulo, chave em contractData()].
     */
    public const CONFIRM_FIELDS = [
        'nome_completo' => ['Nome completo', 'nome'],
        'data_nascimento' => ['Data de nascimento', 'data_nascimento'],
        'nif' => ['NIF', 'nif'],
        'numero_cc' => ['N.º do Cartão de Cidadão', 'numero_cc'],
        'validade_cc' => ['Validade do Cartão de Cidadão', 'validade_cc'],
        'morada' => ['Morada', 'morada'],
        'codigo_postal' => ['Código postal', null],
        'localidade' => ['Localidade', null],
        'email' => ['Email', 'email'],
        'telemovel' => ['Telemóvel', 'telemovel'],
        'iban' => ['IBAN', 'iban'],
    ];

    /**
     * Campos que o formulário mostra mas não deixa mudar. O email da
     * candidatura é a chave que liga um utilizador à candidatura
     * (AcademyTrainee::registerFromUser procura-a por email, e o email não é
     * único): escrevê-lo aqui deixava um formando apontar a sua candidatura
     * ao email de outra pessoa, que ao registar-se ficaria ligada a ela (NIF,
     * n.º do CC, morada). O telemóvel não liga nada a nada e fica editável.
     */
    public const READ_ONLY_FIELDS = ['email'];

    /** Origem de um campo preenchido pela leitura do CC e ainda por confirmar. */
    public const SOURCE_CC = 'cc';
    /** Lido do CC e confirmado sem alteração pelo formando. */
    public const SOURCE_CC_CONFIRMED = 'cc_confirmado';
    /** Escrito ou corrigido pelo formando no formulário. */
    public const SOURCE_TRAINEE = 'formando';

    /**
     * Os campos do formulário que sairiam em branco na minuta e que o formando
     * pode preencher (os de READ_ONLY_FIELDS não contam: o formulário não os muda).
     */
    public function missingContractFields(AcademyTrainee $trainee): array
    {
        $trainee->loadMissing(['candidate', 'user']);
        $data = $this->contractData($trainee);
        $c = $trainee->candidate;

        return array_keys(array_filter(self::CONFIRM_FIELDS, function ($field, $column) use ($data, $c) {
            if (in_array($column, self::READ_ONLY_FIELDS, true)) {
                return false;
            }
            $value = $field[1] !== null ? $data[$field[1]] : trim((string) ($c?->{$column} ?? ''));

            return $value === '';
        }, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * O formando tem de confirmar os dados antes de descarregar a minuta quando
     * algum campo sairia em branco ou foi lido do CC. Uma minuta já entregue,
     * validada ou expurgada não volta atrás; quem já confirmou não confirma de
     * novo. Sem formulário quando tudo foi escrito por ele.
     *
     * Um formando sem candidatura (órfão: o registo desapareceu, possível nas
     * tabelas MyISAM do dev/prod, sem cascata) não tem onde gravar os dados:
     * fica sem formulário e a minuta descarrega-se como antes do LF-1509, em
     * vez de ficar presa atrás de um formulário que não pode gravar.
     */
    public function needsConfirmation(?AcademyConsultantContract $contract, ?AcademyTrainee $trainee): bool
    {
        if (!$contract || !$trainee || $contract->contractPurged() || $contract->data_confirmed_at
            || !in_array($contract->status, [AcademyConsultantContract::STATUS_GENERATED, AcademyConsultantContract::STATUS_REJECTED], true)) {
            return false;
        }

        $trainee->loadMissing('candidate');
        if (!$trainee->candidate) {
            return false;
        }

        return in_array(self::SOURCE_CC, (array) $contract->contract_data_sources, true)
            || $this->missingContractFields($trainee) !== [];
    }

    /** A leitura do CC está ligada (ACADEMY_CONTRACT_CC_READING_ENABLED, desligada por omissão). */
    public function ccReadingEnabled(): bool
    {
        return (bool) config('academy.contract_cc_reading_enabled', false);
    }

    /**
     * Antes de mostrar o formulário: lê a cópia do CC da candidatura UMA vez
     * por contrato (a marca cc_read_at é escrita antes da leitura, numa escrita
     * condicional: dois pedidos ao mesmo tempo não chamam o Azure os dois, e
     * uma falha também conta) e preenche só os campos da candidatura que
     * continuam vazios NA BASE DE DADOS no fim da leitura. A escrita final
     * corre com o contrato e a candidatura trancados (lockForUpdate, a mesma
     * ordem de confirmData) e não faz nada se, entretanto, o formando já
     * confirmou os dados ou o contrato mudou de estado: a leitura demora até
     * ~20 s e uma confirmação nesse intervalo ganha sempre. Cada campo
     * preenchido fica marcado com a origem `cc` até o formando o confirmar;
     * as outras origens já registadas ficam como estavam.
     */
    public function prefillFromCitizenCard(AcademyTrainee $trainee, AcademyConsultantContract $contract): void
    {
        if (!$this->ccReadingEnabled() || $contract->cc_read_at || !$this->needsConfirmation($contract, $trainee)) {
            return;
        }

        $trainee->loadMissing(['candidate', 'user']);
        $candidate = $trainee->candidate;
        if (!$candidate) {
            return;
        }

        $missing = array_values(array_intersect($this->missingContractFields($trainee), CitizenCardReader::FIELDS));
        if ($missing === []) {
            return;
        }

        // Escrita condicional: dois pedidos ao mesmo tempo não leem o CC duas vezes.
        $claimed = AcademyConsultantContract::whereKey($contract->id)->whereNull('cc_read_at')->update(['cc_read_at' => now()]);
        if ($claimed === 0) {
            return;
        }

        $read = array_intersect_key(app(CitizenCardReader::class)->read($trainee), array_flip($missing));

        if ($read !== []) {
            DB::transaction(function () use ($contract, $candidate, $read) {
                $row = AcademyConsultantContract::whereKey($contract->id)->lockForUpdate()->first();
                if (!$row || $row->data_confirmed_at || $row->contractPurged()
                    || !in_array($row->status, [AcademyConsultantContract::STATUS_GENERATED, AcademyConsultantContract::STATUS_REJECTED], true)) {
                    return;
                }
                $fresh = $candidate->newQuery()->whereKey($candidate->getKey())->lockForUpdate()->first();
                if (!$fresh) {
                    return;
                }

                $sources = (array) $row->contract_data_sources;
                foreach ($read as $column => $value) {
                    if (trim((string) $fresh->getRawOriginal($column)) === '') {
                        $fresh->{$column} = $value;
                        $sources[$column] = self::SOURCE_CC;
                    }
                }

                if ($fresh->isDirty()) {
                    $fresh->save();
                    $row->forceFill(['contract_data_sources' => $sources])->save();
                }
            });
        }

        $contract->refresh();
        $trainee->load(['candidate', 'user']);
    }

    /**
     * O formulário: cada campo com o valor que a minuta usaria (a candidatura,
     * ou o utilizador como recurso), a origem e se é editável. O IBAN é o do
     * utilizador e só se escreve aqui quando ainda não existe: mudar a conta
     * para onde vão as comissões não é coisa deste formulário. O email só se
     * mostra (READ_ONLY_FIELDS).
     */
    public function confirmationForm(AcademyTrainee $trainee, AcademyConsultantContract $contract): array
    {
        $trainee->loadMissing(['candidate', 'user']);
        $c = $trainee->candidate;
        $u = $trainee->user;
        $sources = (array) $contract->contract_data_sources;
        $missing = $this->missingContractFields($trainee);

        $date = function ($value) {
            if (!$value) {
                return '';
            }
            try {
                return ($value instanceof Carbon ? $value : Carbon::parse($value))->toDateString();
            } catch (\Throwable) {
                return '';
            }
        };

        $values = [
            'nome_completo' => $this->firstFilled($c?->nome_completo, $u?->name),
            'data_nascimento' => $date($c?->data_nascimento ?: $u?->birth_date),
            'nif' => $this->firstFilled($c?->nif, $u?->taxpayer_number),
            'numero_cc' => $this->firstFilled($c?->numero_cc),
            'validade_cc' => $date($c?->validade_cc),
            'morada' => $this->firstFilled($c?->morada, $u?->morada),
            'codigo_postal' => $this->firstFilled($c?->codigo_postal),
            'localidade' => $this->firstFilled($c?->localidade),
            'email' => $this->firstFilled($c?->email, $u?->email),
            'telemovel' => $this->firstFilled($c?->telemovel, $c?->contacto, $u?->phone_number),
            'iban' => $this->firstFilled($u?->iban),
        ];

        $fields = [];
        foreach (self::CONFIRM_FIELDS as $column => [$label]) {
            $fields[] = [
                'key' => $column,
                'label' => $label,
                'value' => $values[$column],
                'from_cc' => ($sources[$column] ?? null) === self::SOURCE_CC,
                'missing' => in_array($column, $missing, true),
                'editable' => !in_array($column, self::READ_ONLY_FIELDS, true) && ($column !== 'iban' || $values['iban'] === ''),
            ];
        }

        return ['fields' => $fields];
    }

    /**
     * Grava na candidatura o que o formando confirmou (a candidatura ganha na
     * minuta, por isso é lá que os dados ficam), regista a origem de cada campo,
     * marca a confirmação e regenera a minuta com os dados completos.
     *
     * @param  array<string, string>  $values  já validados pelo controller
     */
    public function confirmData(AcademyTrainee $trainee, AcademyConsultantContract $contract, array $values): AcademyConsultantContract
    {
        $trainee->loadMissing(['candidate', 'user']);
        $user = $trainee->user;
        if (!$trainee->candidate) {
            throw new \RuntimeException('LF-1509: formando sem candidatura, nada onde gravar os dados.');
        }

        $confirmed = DB::transaction(function () use ($trainee, $user, $contract, $values) {
            // Contrato primeiro, candidatura depois: a mesma ordem da leitura do CC.
            $row = AcademyConsultantContract::whereKey($contract->id)->lockForUpdate()->first();
            if (!$row || $row->data_confirmed_at) {
                return false;
            }
            $candidate = $trainee->candidate->newQuery()->whereKey($trainee->candidate_id)->lockForUpdate()->first();
            if (!$candidate) {
                return false;
            }
            $sources = (array) $row->contract_data_sources;

            foreach (array_keys(self::CONFIRM_FIELDS) as $column) {
                // O IBAN é do utilizador (abaixo); o email liga a candidatura ao utilizador e nunca se escreve aqui.
                if ($column === 'iban' || in_array($column, self::READ_ONLY_FIELDS, true) || !array_key_exists($column, $values)) {
                    continue;
                }
                $before = $candidate->{$column} instanceof Carbon ? $candidate->{$column}->toDateString() : trim((string) $candidate->{$column});
                $candidate->{$column} = $values[$column];
                $sources[$column] = ($sources[$column] ?? null) === self::SOURCE_CC && $before === $values[$column]
                    ? self::SOURCE_CC_CONFIRMED
                    : self::SOURCE_TRAINEE;
            }
            $candidate->save();

            if (trim((string) $user?->iban) === '' && !empty($values['iban'])) {
                $user->forceFill(['iban' => $values['iban']])->save();
                $sources['iban'] = self::SOURCE_TRAINEE;
            }

            $row->forceFill([
                'contract_data_sources' => $sources,
                'data_confirmed_at' => now(),
            ])->save();

            return true;
        });

        $contract->refresh();
        // Dois envios ao mesmo tempo: o segundo encontra os dados já confirmados e não regrava.
        if (!$confirmed) {
            return $contract;
        }

        $trainee->load(['candidate', 'user']);

        return $this->generateContract($trainee, notify: false);
    }

    // ------------------------------------------------------------------
    // 2. Devolução pelo formando
    // ------------------------------------------------------------------

    public function submit(AcademyConsultantContract $contract, UploadedFile $signedContract, UploadedFile $idDocument): void
    {
        if (!$contract->acceptsSubmission()) {
            throw new \RuntimeException('Este contrato já foi validado.');
        }

        $signedMime = $this->detectMime($signedContract, self::SIGNED_CONTRACT_MIMES);
        $idMime = $this->detectMime($idDocument, self::ID_DOCUMENT_MIMES);

        $errors = [];
        if (!$signedMime) {
            $errors['signed_contract'] = 'O contrato assinado tem de ser um PDF.';
        }
        if (!$idMime) {
            $errors['id_document'] = 'A cópia do BI/CC tem de ser um PDF, JPG ou PNG.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $contract->loadMissing('trainee.user');
        // LF-100652 — o carimbo ao segundo não basta: duas entregas no mesmo
        // segundo davam os mesmos caminhos (e o mesmo token de revisão). O
        // sufixo aleatório torna cada entrega única.
        $stamp = now()->format('Ymd-His') . '-' . Str::lower(Str::random(8));
        $dir = 'academy/contracts/' . $contract->trainee_id;

        $signedPath = sprintf('%s/contrato-assinado-%s.%s', $dir, $stamp, self::MIME_EXTENSIONS[$signedMime]);
        $idPath = sprintf('%s/identificacao-%s.%s', $dir, $stamp, self::MIME_EXTENSIONS[$idMime]);

        // A verificação lá em cima é uma leitura feita antes de qualquer
        // bloqueio: a varredura da retenção pode ter corrido entretanto e
        // carimbado a linha (o purgeContractFiles() bloqueia esta mesma linha).
        // Sem isto, uma entrega em curso aterrava num contrato já expurgado — o
        // ficheiro ficava no disco e a varredura nunca mais lhe tocava, porque
        // só olha para linhas sem marca (revisão de 11/09).
        DB::transaction(function () use ($contract, $signedContract, $idDocument, $signedPath, $idPath, $signedMime, $idMime) {
            $row = AcademyConsultantContract::whereKey($contract->id)->lockForUpdate()->first();
            if (! $row || ! $row->acceptsSubmission()) {
                throw new \RuntimeException('Este contrato já não aceita entregas.');
            }

        $this->putPrivate($signedPath, file_get_contents($signedContract->getRealPath()));
        $this->putPrivate($idPath, file_get_contents($idDocument->getRealPath()));

        // Uma nova entrega substitui a anterior — a cópia antiga do BI não fica a
        // viver no disco. A exclusão protege o ficheiro acabado de gravar caso
        // os caminhos coincidam (antes do sufixo do LF-100652 coincidiam no
        // mesmo segundo).
        $this->deletePrivate($contract->signed_contract_path, except: [$signedPath, $idPath]);
        $this->deletePrivate($contract->id_document_path, except: [$signedPath, $idPath]);

        $contract->update([
            'status' => AcademyConsultantContract::STATUS_SUBMITTED,
            'signed_contract_path' => $signedPath,
            'signed_contract_mime' => $signedMime,
            'id_document_path' => $idPath,
            'id_document_mime' => $idMime,
            // Uma entrega nova traz um BI/CC novo: a marca de eliminação da
            // cópia anterior (LF-100185) deixa de valer para esta.
            'id_document_purged_at' => null,
            'id_document_purge_reason' => null,
            'submitted_at' => now(),
        ]);
        });

        $traineeName = $contract->trainee?->user?->name ?? 'Formando';
        $this->notify('academy_contract_received', [
            'trainee_name' => $traineeName,
            'trainee_id' => $contract->trainee_id,
            'review_url' => \App\Support\AppUrl::route('academy.trainees.show', $contract->trainee_id),
            'date' => now()->format('d/m/Y'),
        ], $contract);
    }

    /**
     * Verificação do tipo pelo CONTEÚDO (finfo sobre os bytes no disco),
     * independente da extensão, do Content-Type que o browser declarou e do que
     * o objeto UploadedFile diz de si próprio. Devolve o MIME detetado quando
     * está na lista permitida, ou null.
     */
    private function detectMime(UploadedFile $file, array $allowed): ?string
    {
        $path = $file->getRealPath();
        if (!$path || !is_file($path)) {
            return null;
        }

        try {
            $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: null;
        } catch (\Throwable) {
            $detected = null;
        }

        if (!$detected || !in_array($detected, $allowed, true) || !isset(self::MIME_EXTENSIONS[$detected])) {
            return null;
        }

        return $detected;
    }

    // ------------------------------------------------------------------
    // 3. Decisão
    // ------------------------------------------------------------------

    /** LF-100652 — os ficheiros têm de ser os que o revisor viu. */
    private function assertReviewedFiles(?AcademyConsultantContract $contract, ?string $reviewToken): void
    {
        if (!$contract || !is_string($reviewToken) || !hash_equals($contract->reviewToken(), $reviewToken)) {
            throw new \RuntimeException('Os ficheiros do contrato mudaram depois da revisão; reveja de novo.');
        }
    }

    /**
     * Validar = conferiu a assinatura contra o BI. É AQUI que o formando passa
     * a consultor (ou DE / DDJ) e ganha acesso à plataforma.
     */
    public function validateSignature(AcademyConsultantContract $contract, User $actor, string $targetRole, string $agentCode, ?string $reviewToken = null): void
    {
        if (!$contract->awaitsDecision()) {
            throw new \RuntimeException('Não há uma entrega completa (contrato assinado + BI/CC) para validar.');
        }
        $this->assertReviewedFiles($contract, $reviewToken);

        $contract->loadMissing('trainee.user');
        $trainee = $contract->trainee;

        DB::transaction(function () use ($contract, $trainee, $actor, $targetRole, $agentCode, $reviewToken) {
            // LF-100652 — confirma de novo com a linha bloqueada: uma entrega
            // que entre entre a leitura e a conversão não passa.
            $locked = AcademyConsultantContract::whereKey($contract->id)->lockForUpdate()->first();
            // Duas validações em simultâneo: a segunda já não encontra a decisão pendente.
            if (!$locked || !$locked->awaitsDecision()) {
                throw new \RuntimeException('Não há uma entrega completa (contrato assinado + BI/CC) para validar.');
            }
            $this->assertReviewedFiles($locked, $reviewToken);

            $this->conversion->convert(
                $trainee,
                $targetRole,
                $agentCode,
                $actor,
                'Assinatura do contrato de consultor validada contra o BI/CC (LF-100170).'
            );

            $contract->update([
                'status' => AcademyConsultantContract::STATUS_VALIDATED,
                'validated_by' => $actor->id,
                'validated_at' => now(),
                'target_role' => $targetRole,
            ]);
        });

        // LF-100185 — a conferência já foi feita: a cópia do BI/CC perdeu a
        // finalidade e sai do disco na hora. Fica o registo de que existiu e de
        // quem a conferiu (validated_by / validated_at + id_document_purged_at).
        $this->purgeIdDocument($contract, AcademyConsultantContract::PURGE_VALIDATED);

        $this->notify('academy_contract_validated', [
            'trainee_name' => $trainee->user?->name ?? 'Formando',
            'trainee_user_id' => $trainee->user?->id,
            'target_role' => $targetRole,
            'validated_by' => $actor->name,
            'login_url' => \App\Support\AppUrl::route('login'),
            'date' => now()->format('d/m/Y'),
            // LF-1161 — a confirmação ao titular de que a cópia do BI/CC saiu,
            // e onde pode voltar a ler isso (a página do contrato, em leitura).
            // Só quando a purga aconteceu mesmo: purgeIdDocument() pode falhar e
            // deixar a cópia para a corrida seguinte, e aí não se afirma nada.
            'id_document_purged_on' => $contract->id_document_purged_at?->format('d/m/Y'),
            'contract_url' => \App\Support\AppUrl::route('academy.trainee.contract'),
        ], $contract, $trainee->user?->email);
    }

    public function reject(AcademyConsultantContract $contract, User $actor, string $reason, ?string $reviewToken = null): void
    {
        if (!$contract->awaitsDecision()) {
            throw new \RuntimeException('Não há uma entrega completa (contrato assinado + BI/CC) para rejeitar.');
        }

        $contract->loadMissing('trainee.user');

        // LF-100652 — com a linha bloqueada: não rejeita o que outra decisão já validou.
        DB::transaction(function () use ($contract, $actor, $reason, $reviewToken) {
            $locked = AcademyConsultantContract::whereKey($contract->id)->lockForUpdate()->first();
            if (!$locked || !$locked->awaitsDecision()) {
                throw new \RuntimeException('Não há uma entrega completa (contrato assinado + BI/CC) para rejeitar.');
            }
            // LF-100652 — a rejeição também é sobre os ficheiros que o revisor viu.
            $this->assertReviewedFiles($locked, $reviewToken);
            $contract->update([
                'status' => AcademyConsultantContract::STATUS_REJECTED,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);
        });

        // LF-100185 — rejeitada a entrega, a cópia do BI/CC também sai: o
        // formando volta a enviar as duas peças quando corrigir o que falta.
        $this->purgeIdDocument($contract, AcademyConsultantContract::PURGE_REJECTED);

        $this->notify('academy_contract_rejected', [
            'trainee_name' => $contract->trainee?->user?->name ?? 'Formando',
            'trainee_user_id' => $contract->trainee?->user?->id,
            'reason' => $reason,
            'contract_url' => \App\Support\AppUrl::route('academy.trainee.contract'),
            'date' => now()->format('d/m/Y'),
        ], $contract, $contract->trainee?->user?->email);
    }

    // ------------------------------------------------------------------
    // 4. Retenção da cópia do BI/CC (LF-100185)
    // ------------------------------------------------------------------

    /**
     * Janela de retenção, em dias, para a cópia do BI/CC de uma entrega que
     * ninguém decidiu. Um valor inválido (<= 0) cai no defeito de 30 dias em vez
     * de significar "apagar tudo já" — mas o comando agendado NÃO corre com uma
     * janela inválida (recusa-se e não apaga nada), para que um env mal
     * preenchido não passe por 30 dias sem ninguém dar por isso.
     */
    public function idDocumentRetentionDays(): int
    {
        $days = (int) config('academy.contract_id_document_retention_days', 30);

        return $days > 0 ? $days : 30;
    }

    /**
     * Apaga do disco a cópia do BI/CC e deixa na linha a marca de que existiu:
     * quando foi eliminada e porquê. Quem conferiu já está em validated_by /
     * rejected_by. Idempotente — chamar duas vezes não estraga nada.
     *
     * O contrato assinado NÃO é tocado: esse tem finalidade contratual
     * duradoura. Só o documento de identificação é que deixa de ter finalidade
     * assim que a assinatura é conferida.
     */
    public function purgeIdDocument(AcademyConsultantContract $contract, string $reason): bool
    {
        // LF-1509 — a origem dos dados (o que foi lido do CC) segue a cópia do
        // BI/CC: perde a finalidade na mesma decisão. Mesmo sem cópia no disco.
        if ($contract->contract_data_sources !== null) {
            AcademyConsultantContract::whereKey($contract->id)->update(['contract_data_sources' => null]);
            $contract->forceFill(['contract_data_sources' => null])->syncOriginal();
        }

        $path = $contract->id_document_path;

        if (!$path) {
            return false;
        }

        $this->deletePrivate($path);

        // Só se dá a cópia por eliminada quando ela SAIU MESMO do disco. Marcar a
        // linha sem o ficheiro ter desaparecido era o pior dos dois mundos: o
        // ponteiro (id_document_path) desaparecia, o comando agendado — que
        // procura por id_document_path não nulo — nunca mais lhe tocava, e o
        // formando lia na sua área que a cópia tinha sido eliminada quando não
        // tinha. Falhar aqui deixa tudo como estava; a purga volta a ser tentada
        // na corrida seguinte.
        if (Storage::disk(self::DISK)->exists($path)) {
            Log::error('LF-100185 — a cópia do BI/CC não saiu do disco privado; a linha fica por purgar.', [
                'contract_id' => $contract->id,
                'trainee_id' => $contract->trainee_id,
                'reason' => $reason,
            ]);

            return false;
        }

        // Write only while the row still points at the file just removed. A
        // resubmission that landed after $contract was loaded (the sweep loads
        // its whole list up front; validation loads it before converting) carries
        // a NEW ID copy — nulling that path would orphan the new file and leave a
        // delivery nobody can decide.
        $values = [
            'id_document_path' => null,
            'id_document_purged_at' => now(),
            'id_document_purge_reason' => $reason,
        ];

        $updated = AcademyConsultantContract::whereKey($contract->id)
            ->where('id_document_path', $path)
            ->update($values);

        if ($updated === 0) {
            Log::warning('LF-100185 — the contract changed after it was loaded; ID copy purge skipped.', [
                'contract_id' => $contract->id,
                'trainee_id' => $contract->trainee_id,
                'reason' => $reason,
            ]);

            return false;
        }

        $contract->forceFill($values)->syncOriginal();

        return true;
    }

    /**
     * Entregas com BI/CC ainda no disco cuja janela de retenção já passou —
     * contadas a partir da entrega (submitted_at). As decididas (validadas ou
     * rejeitadas) já foram purgadas na hora; isto é a rede para quem entregou e
     * nunca chegou a ser decidido.
     */
    public function contractsWithExpiredIdDocument(?Carbon $now = null)
    {
        $cutoff = ($now ?? now())->copy()->subDays($this->idDocumentRetentionDays());

        return AcademyConsultantContract::whereNotNull('id_document_path')
            ->whereNotNull('submitted_at')
            ->where('submitted_at', '<=', $cutoff)
            ->orderBy('id');
    }

    // ------------------------------------------------------------------
    // 5. Retenção do contrato de quem nunca foi convertido (LF-1159)
    // ------------------------------------------------------------------

    /**
     * Janela de retenção, em dias, do contrato de um formando que nunca chegou
     * a consultor. Mesma regra do BI/CC: um valor inválido cai no defeito aqui,
     * mas o comando agendado recusa-se a correr com ele.
     */
    public function unconvertedContractRetentionDays(): int
    {
        $days = (int) config('academy.unconverted_contract_retention_days', 180);

        return $days > 0 ? $days : 180;
    }

    /**
     * Contratos cujos ficheiros já não têm finalidade: o formando não foi
     * convertido e passou a janela sobre a ÚLTIMA coisa que aconteceu no
     * contrato — a mais recente de rejeição, entrega e geração da minuta. A
     * Academia não tem estado de desistência (LF-1159), por isso é este o
     * "fim do processo de recrutamento" que o sistema sabe reconhecer.
     *
     * A mais RECENTE, e não a primeira que existir: o submit() não limpa o
     * `rejected_at`, e com um COALESCE uma rejeição de há 120 dias ganhava a
     * uma entrega feita hoje — a entrega nova era apagada na corrida dessa
     * noite (revisão de 11/09). O epoch no lugar dos NULL é o que faz um
     * contrato sem data nenhuma entrar na varredura em vez de ficar para
     * sempre (`NULL <= ?` nunca é verdade), e é uma data, não um 0, para a
     * comparação não misturar tipos.
     *
     * Um contrato validado nunca entra: validar é converter. Um contrato sem
     * formando (linha órfã de uma conta apagada) entra — os ficheiros ficariam
     * no disco sem ninguém.
     */
    public function contractsWithExpiredUnconvertedContract(?Carbon $now = null)
    {
        $cutoff = ($now ?? now())->copy()->subDays($this->unconvertedContractRetentionDays());

        return AcademyConsultantContract::whereNull('contract_purged_at')
            ->where(fn ($q) => $q->whereNotNull('contract_path')->orWhereNotNull('signed_contract_path'))
            ->whereIn('status', [
                AcademyConsultantContract::STATUS_GENERATED,
                AcademyConsultantContract::STATUS_SUBMITTED,
                AcademyConsultantContract::STATUS_REJECTED,
            ])
            ->whereDoesntHave('trainee', fn ($q) => $q->where('status', 'completed'))
            ->whereRaw(
                "GREATEST(COALESCE(rejected_at, '1970-01-01 00:00:01'), COALESCE(submitted_at, '1970-01-01 00:00:01'), COALESCE(generated_at, '1970-01-01 00:00:01')) <= ?",
                [$cutoff]
            )
            ->orderBy('id');
    }

    /**
     * Apaga do disco a minuta e o contrato assinado e deixa na linha a marca de
     * que existiram. A minuta vai com o assinado: é gerada pré-preenchida com
     * os mesmos nome, NIF, CC, morada e IBAN.
     *
     * Duas precauções: só se dá por purgado o que SAIU MESMO do disco (senão o
     * ponteiro desaparecia e a varredura nunca mais lhe tocava), e nada — nem a
     * linha nem os ficheiros — é tocado se a linha já não apontar para o que a
     * varredura carregou: uma entrega nova que tenha chegado entretanto fica
     * inteira.
     */
    public function purgeContractFiles(AcademyConsultantContract $contract, string $reason): bool
    {
        if (!$contract->contract_path && !$contract->signed_contract_path) {
            return false;
        }

        // Tudo debaixo do bloqueio da linha, e o disco só é tocado DEPOIS de se
        // confirmar que a linha ainda aponta para os ficheiros que a varredura
        // carregou. A versão anterior apagava primeiro e só depois fazia a
        // escrita condicional: uma entrega que chegasse entretanto ficava com a
        // linha protegida mas com a minuta — que continuava a ser a dela — já
        // fora do disco (revisão de 11/09). O bloqueio ordena isto contra o
        // submit(), que escreve na mesma linha.
        return DB::transaction(function () use ($contract, $reason) {
            $row = AcademyConsultantContract::whereKey($contract->id)->lockForUpdate()->first();

            if (!$row
                || $row->contract_path !== $contract->contract_path
                || $row->signed_contract_path !== $contract->signed_contract_path) {
                Log::warning('LF-1159 — the contract changed after it was loaded; contract purge skipped.', [
                    'contract_id' => $contract->id,
                    'trainee_id' => $contract->trainee_id,
                    'reason' => $reason,
                ]);

                return false;
            }

            $paths = array_values(array_filter([$row->contract_path, $row->signed_contract_path]));

            foreach ($paths as $path) {
                $this->deletePrivate($path);
            }

            $left = array_values(array_filter($paths, fn ($p) => Storage::disk(self::DISK)->exists($p)));

            if ($left !== []) {
                Log::error('LF-1159 — os ficheiros do contrato não saíram do disco privado; a linha fica por purgar.', [
                    'contract_id' => $contract->id,
                    'trainee_id' => $contract->trainee_id,
                    'reason' => $reason,
                    'paths' => $left,
                ]);

                return false;
            }

            $values = [
                'contract_path' => null,
                'signed_contract_path' => null,
                'signed_contract_mime' => null,
                'contract_purged_at' => now(),
                'contract_purge_reason' => $reason,
                // LF-1509 — a origem dos dados da minuta vai com a minuta.
                'contract_data_sources' => null,
            ];

            $row->forceFill($values)->save();
            $contract->forceFill($values)->syncOriginal();

            return true;
        });
    }

    // ------------------------------------------------------------------
    // Ficheiros
    // ------------------------------------------------------------------

    /**
     * Resposta autenticada para um dos três ficheiros. Quem chama já autorizou;
     * aqui só se garante que o tipo servido é o verificado no upload e que o
     * browser não tenta adivinhar outro.
     */
    public function fileResponse(AcademyConsultantContract $contract, string $kind): BinaryFileResponse
    {
        [$path, $mime, $name] = match ($kind) {
            self::KIND_MINUTA => [$contract->contract_path, 'application/pdf', 'minuta-contrato.pdf'],
            self::KIND_ASSINADO => [$contract->signed_contract_path, $contract->signed_contract_mime ?: 'application/pdf', 'contrato-assinado'],
            self::KIND_IDENTIFICACAO => [$contract->id_document_path, $contract->id_document_mime ?: 'application/octet-stream', 'identificacao'],
            default => [null, null, null],
        };

        // LF-100185 — a cópia do BI/CC foi eliminada ao abrigo da regra de
        // retenção: o pedido é legítimo mas o recurso deixou de existir de
        // propósito (410 Gone), não é um 404 acidental.
        if ($kind === self::KIND_IDENTIFICACAO && $contract->idDocumentPurged()) {
            abort(410, 'A cópia do BI/CC foi eliminada em '
                . $contract->id_document_purged_at->format('d/m/Y')
                . ' — só era guardada para conferir a assinatura do contrato.');
        }

        if (!$path) {
            abort(404, 'Ficheiro não encontrado.');
        }

        $fullPath = Storage::disk(self::DISK)->path($path);

        // O registo tem caminho mas o disco não o mostra: ficheiro apagado, ou
        // pasta criada por um processo CLI como root (0700) e intransponível
        // para o processo web. Continua a ser 404 para o utilizador, mas deixa rasto.
        if (!$this->fileExists($path)) {
            $this->logUnreadable('Contrato de consultor: caminho no registo mas o ficheiro não existe para o processo web', $contract, $kind, $path, $fullPath);
            abort(404, 'Ficheiro não encontrado.');
        }

        $ext = self::MIME_EXTENSIONS[$mime] ?? null;
        if ($ext && !str_ends_with($name, '.' . $ext)) {
            $name .= '.' . $ext;
        }

        // LF-1507/LF-1508 — o ficheiro existe mas o processo web não o consegue
        // ler (ex.: gravado por um processo CLI como root, modo 0600). Sem esta
        // guarda o BinaryFileResponse rebenta com «File must be readable.» (500
        // não tratado). Não é um 404: o recurso existe, o servidor é que falha.
        if (!$this->isReadableFile($fullPath)) {
            $this->logUnreadable('Contrato de consultor: ficheiro existe mas não é legível pelo processo web', $contract, $kind, $path, $fullPath);
            abort(500, 'Não foi possível abrir o ficheiro neste momento. Foi registado um erro; tente novamente mais tarde ou contacte o suporte.');
        }

        return response()->file($fullPath, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="' . $name . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
        ]);
    }

    /** Diagnóstico sem PII: dono/permissões do ficheiro e da pasta e o utilizador do processo. */
    private function logUnreadable(string $message, AcademyConsultantContract $contract, string $kind, string $path, string $fullPath): void
    {
        $dir = dirname($fullPath);

        Log::error($message, [
            'contract_id' => $contract->id,
            'kind' => $kind,
            'path' => $path,
            'file_owner_uid' => @fileowner($fullPath) ?: null,
            'file_perms' => file_exists($fullPath) ? substr(sprintf('%o', @fileperms($fullPath)), -4) : null,
            'dir_owner_uid' => @fileowner($dir) ?: null,
            'dir_perms' => is_dir($dir) ? substr(sprintf('%o', @fileperms($dir)), -4) : null,
            'dir_traversable' => is_dir($dir) && is_executable($dir),
            'process_uid' => function_exists('posix_geteuid') ? posix_geteuid() : null,
            'sapi' => PHP_SAPI,
        ]);
    }

    /** Separado para os testes (como root a pasta nunca é intransponível). */
    protected function fileExists(string $path): bool
    {
        return Storage::disk(self::DISK)->exists($path);
    }

    /** Separado para os testes (como root, is_readable() é sempre verdadeiro). */
    protected function isReadableFile(string $fullPath): bool
    {
        return is_file($fullPath) && is_readable($fullPath);
    }

    private function putPrivate(string $path, string $bytes): void
    {
        $disk = Storage::disk(self::DISK);
        if (!$disk->put($path, $bytes)) {
            throw new \RuntimeException("Não foi possível guardar {$path} no disco privado.");
        }
        @chmod($disk->path($path), 0600);
    }

    /** Apaga um ficheiro do disco privado — nunca um dos caminhos em $except (o que acabou de ser gravado). */
    private function deletePrivate(?string $path, array $except = []): void
    {
        if ($path && !in_array($path, $except, true) && Storage::disk(self::DISK)->exists($path)) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    private function notify(string $key, array $data, AcademyConsultantContract $contract, ?string $email = null): void
    {
        try {
            // Chaves literais em cada send(): o ClientFacingKeysCoverageTest (LF-100152)
            // deriva CLIENT_FACING_KEYS lendo-as do código; uma variável derrota-o.
            // As três que levam o email do formando estão em CLIENT_FACING_KEYS.
            match ($key) {
                'academy_contract_ready' => EmailNotificationService::send('academy_contract_ready', $data, $contract, $email),
                'academy_contract_validated' => EmailNotificationService::send('academy_contract_validated', $data, $contract, $email),
                'academy_contract_rejected' => EmailNotificationService::send('academy_contract_rejected', $data, $contract, $email),
                'academy_contract_received' => EmailNotificationService::send('academy_contract_received', $data, $contract),
                default => throw new \InvalidArgumentException("Tipo de email do contrato desconhecido: {$key}"),
            };
        } catch (\Throwable $e) {
            Log::warning("Falha ao enviar '{$key}': " . $e->getMessage());
        }
    }
}
