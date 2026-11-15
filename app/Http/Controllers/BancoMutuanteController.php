<?php

namespace App\Http\Controllers;

use App\Models\BankContact;
use App\Models\UserBankContact;
use App\Support\BankManagerPrecedence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

/**
 * "Gestão dos Bancos Mutuantes" — the Gestora de Crédito's catalogue of lending
 * banks: commercial-manager contact, business hours, preferred channel and the
 * current rate table. These records feed the process detail page (gestor
 * responsável + FINES submission). Access is limited to the credit management
 * roles (route middleware); the frontend is a grid of bank cards plus an inline
 * detail form.
 */
class BancoMutuanteController extends Controller
{
    /** Default rows for the "Taxas Atuais" table, seeded on a new bank. */
    private const DEFAULT_RATES = [
        ['tipo' => 'TAN Fixa', 'anos' => '2 anos'],
        ['tipo' => 'TAN Fixa', 'anos' => '5 anos'],
        ['tipo' => 'TAN Fixa', 'anos' => '10 anos'],
        ['tipo' => 'TAN Variável', 'anos' => ''],
        ['tipo' => 'TAEG', 'anos' => ''],
    ];

    /**
     * LF-1102 — quem edita as PREDEFINIÇÕES DA EMPRESA (o registo partilhado).
     * A Gestora de Crédito (CreditTeamManager) deixou de as editar: tem o seu
     * próprio contacto por banco (user_bank_contacts). A rota já o impõe
     * (middleware das rotas store/update/destroy); isto é para o ecrã.
     */
    public const COMPANY_EDITOR_ROLES = ['CEO', 'AdministrativeCoordinator', 'CreditManager'];

    /**
     * LF-1755 — it goes into the subject of every email to the bank: letters,
     * digits, space and . / _ - only. No brackets (a «[LF-…]» would read as a
     * process token on a reply) and no line breaks.
     */
    private const INTERNAL_NUMBER_RULES = ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9 .\/_-]+$/'];

    /** #1075 validation: say which characters are allowed, with the field's own name. */
    private const INTERNAL_NUMBER_MESSAGES = [
        'lf_internal_number.regex' => 'O número interno só pode ter letras, números, espaços e os sinais . / _ -',
    ];

    private const INTERNAL_NUMBER_ATTRIBUTES = ['lf_internal_number' => 'número interno L&F'];

    /** Quem tem contacto próprio por banco: as gestoras, que são atribuídas a processos. */
    public const PERSONAL_LAYER_ROLES = ['CreditTeamManager', 'CreditManager'];

    public function index(Request $request)
    {
        $user = $request->user();
        // Só as linhas da PRÓPRIA utilizadora: o padrão de outra gestora nunca
        // viaja para esta página.
        $mine = UserBankContact::where('user_id', $user->id)->get()->keyBy('bank_contact_id');

        return Inertia::render('BancosMutuantes/Index', [
            'canEditCompany' => $user->hasAnyRole(self::COMPANY_EDITOR_ROLES),
            'hasPersonalLayer' => $user->hasAnyRole(self::PERSONAL_LAYER_ROLES),
            'banks' => BankContact::with('rates')->orderBy('bank_name')->get()->map(function ($b) use ($mine) {
                $own = $mine[$b->id] ?? null;

                return [
                    'mine' => $own && (BankManagerPrecedence::hasContact($own) || !empty($own->horario)) ? [
                        'gestor_nome' => $own->gestor_nome,
                        'gestor_contacto' => $own->gestor_contacto,
                        'email' => $own->email,
                        'horario' => $own->horario,
                    ] : null,
                    'id' => $b->id,
                    'bank_name' => $b->bank_name,
                    'lf_internal_number' => $b->lf_internal_number,
                    'gestor_nome' => $b->gestor_nome,
                    'gestor_contacto' => $b->gestor_contacto,
                    'email' => $b->email,
                    'horario' => $b->horario,
                    'canal_preferencial' => $b->canal_preferencial,
                    'logo' => $b->logo,
                    'rates' => $b->rates->map(fn ($r) => [
                        'id' => $r->id,
                        'tipo' => $r->tipo,
                        'anos' => $r->anos,
                        'valor' => $r->valor,
                        'observacoes' => $r->observacoes,
                    ])->values(),
                ];
            })->values(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:255'],
            // LF-1755: L&F's own number at this bank (quoted in every email to it).
            'lf_internal_number' => self::INTERNAL_NUMBER_RULES,
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:16384'],
        ], self::INTERNAL_NUMBER_MESSAGES, self::INTERNAL_NUMBER_ATTRIBUTES);

        $logoUrl = null;
        if ($request->hasFile('logo')) {
            $logoUrl = Storage::url($request->file('logo')->store('bancos', 'public'));
        }

        $bank = BankContact::create([
            'bank_name' => $data['bank_name'],
            'lf_internal_number' => self::cleanInternalNumber($data['lf_internal_number'] ?? null),
            'logo' => $logoUrl,
        ]);

        foreach (self::DEFAULT_RATES as $i => $row) {
            $bank->rates()->create([
                'order' => $i,
                'tipo' => $row['tipo'],
                'anos' => $row['anos'],
            ]);
        }

        return redirect()->route('bancos-mutuantes.index')
            ->with('success', 'Banco adicionado.');
    }

    public function update(Request $request, BankContact $banco)
    {
        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:255'],
            'lf_internal_number' => self::INTERNAL_NUMBER_RULES,
            'gestor_nome' => ['nullable', 'string', 'max:255'],
            'gestor_contacto' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'horario' => ['nullable', 'array'],
            'canal_preferencial' => ['nullable', 'string', 'max:255'],
            'rates' => ['nullable', 'array'],
            'rates.*.tipo' => ['nullable', 'string', 'max:255'],
            'rates.*.anos' => ['nullable', 'string', 'max:255'],
            'rates.*.valor' => ['nullable', 'string', 'max:255'],
            'rates.*.observacoes' => ['nullable', 'string', 'max:1000'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:16384'],
        ], self::INTERNAL_NUMBER_MESSAGES, self::INTERNAL_NUMBER_ATTRIBUTES);

        // Replace the logo when a new file is uploaded; keep the existing one
        // otherwise. Only delete previously uploaded files (under /storage/),
        // never the seeded logos shipped in public/img/bancos.
        $logoUrl = $banco->logo;
        if ($request->hasFile('logo')) {
            if ($banco->logo && str_starts_with($banco->logo, '/storage/')) {
                Storage::disk('public')->delete(str_replace('/storage/', '', $banco->logo));
            }
            $logoUrl = Storage::url($request->file('logo')->store('bancos', 'public'));
        }

        $previousName = (string) $banco->bank_name;

        // LF-1755: a form that does not send the field keeps the number; sent
        // empty clears it (ConvertEmptyStringsToNull makes '' null).
        $internalNumber = $request->exists('lf_internal_number')
            ? self::cleanInternalNumber($data['lf_internal_number'] ?? null)
            : $banco->lf_internal_number;

        DB::transaction(function () use ($banco, $data, $logoUrl, $previousName, $internalNumber) {
            $banco->update([
                'bank_name' => $data['bank_name'],
                'lf_internal_number' => $internalNumber,
                'gestor_nome' => $data['gestor_nome'] ?? null,
                'gestor_contacto' => $data['gestor_contacto'] ?? null,
                'email' => $data['email'] ?? null,
                'horario' => $data['horario'] ?? null,
                'canal_preferencial' => $data['canal_preferencial'] ?? null,
                'logo' => $logoUrl,
            ]);

            // Replace the rate rows wholesale — the table is small and the form
            // sends the full desired state each save.
            $banco->rates()->delete();
            foreach (($data['rates'] ?? []) as $i => $row) {
                $banco->rates()->create([
                    'order' => $i,
                    'tipo' => $row['tipo'] ?? null,
                    'anos' => $row['anos'] ?? null,
                    'valor' => $row['valor'] ?? null,
                    'observacoes' => $row['observacoes'] ?? null,
                ]);
            }

            self::carryProcessRowsToNewName($previousName, $data['bank_name']);
        });

        return redirect()->route('bancos-mutuantes.index')
            ->with('success', 'Banco atualizado.');
    }

    /**
     * LF-100133: the per-process rows still keyed by the bank's NAME follow a
     * rename — the bank's reply / reminder opt-out (proposal_bank_responses) and
     * the manager contact the GC set on that process (proposal_bank_managers).
     * Left on the old name, a bank later created under that name would inherit
     * them (the renamed bank, which already replied, is chased again), and the
     * process's own manager email vanished from the send grid.
     *
     * A process that already holds a row under the new name keeps both: the
     * (proposal_id, bank_name) pair is unique, and BankIdentity still reads the
     * old row through the process's history.
     */
    private static function cleanInternalNumber(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    private static function carryProcessRowsToNewName(string $from, string $to): void
    {
        // Same name up to case/spaces: the collation already matches it, and
        // BankIdentity compares names normalised.
        if (mb_strtolower(trim($from)) === mb_strtolower(trim($to))) {
            return;
        }

        foreach (['proposal_bank_responses', 'proposal_bank_managers'] as $table) {
            $taken = DB::table($table)->where('bank_name', $to)->pluck('proposal_id')->all();

            DB::table($table)
                ->where('bank_name', $from)
                ->whereNotIn('proposal_id', $taken)
                ->update(['bank_name' => $to, 'updated_at' => now()]);
        }
    }

    /**
     * LF-1102 — o contacto habitual da PRÓPRIA utilizadora para este banco (a
     * camada do meio: processo > o meu padrão > empresa). O dono é sempre quem
     * está autenticada: não há user_id no pedido, por isso não há como escrever
     * o padrão de outra gestora. O contacto vale por inteiro (nome + email +
     * telefone); tudo vazio, ou igual ao da empresa, apaga-o e volta-se à
     * empresa. O horário é opcional (null = o da empresa).
     */
    public function updateMine(Request $request, BankContact $banco)
    {
        $data = $request->validate([
            'gestor_nome' => ['nullable', 'string', 'max:255'],
            'gestor_contacto' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'horario' => ['nullable', 'array'],
            'horario.*' => ['nullable', 'string', 'max:32'],
        ]);

        $contact = [];
        foreach (BankManagerPrecedence::FIELDS as $field) {
            $contact[$field] = trim((string) ($data[$field] ?? ''));
        }
        $horario = !empty($data['horario']) && $data['horario'] !== $banco->horario ? $data['horario'] : null;
        $sameAsCompany = $contact === BankManagerPrecedence::contactOf($banco);
        $where = ['user_id' => $request->user()->id, 'bank_contact_id' => $banco->id];

        if (($sameAsCompany || !BankManagerPrecedence::hasContact($contact)) && $horario === null) {
            UserBankContact::where($where)->delete();

            return redirect()->route('bancos-mutuantes.index')
                ->with('success', 'O teu contacto foi reposto: vale o da empresa.');
        }

        UserBankContact::updateOrCreate($where, [
            'gestor_nome' => $sameAsCompany ? null : ($contact['gestor_nome'] ?: null),
            'gestor_contacto' => $sameAsCompany ? null : ($contact['gestor_contacto'] ?: null),
            'email' => $sameAsCompany ? null : ($contact['email'] ?: null),
            'horario' => $horario,
        ]);

        return redirect()->route('bancos-mutuantes.index')
            ->with('success', 'O teu contacto para este banco foi guardado.');
    }

    public function destroy(BankContact $banco)
    {
        DB::transaction(function () use ($banco) {
            // Sem FK (MyISAM em DEV): o padrão de cada gestora para este banco
            // sai com ele, senão um banco novo com o mesmo id herdava-o.
            UserBankContact::where('bank_contact_id', $banco->id)->delete();
            $banco->delete();
        });

        return redirect()->route('bancos-mutuantes.index')
            ->with('success', 'Banco removido.');
    }
}
