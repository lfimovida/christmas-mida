<?php

namespace App\Http\Controllers;

use App\Models\BankContact;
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

    public function index()
    {
        return Inertia::render('BancosMutuantes/Index', [
            'banks' => BankContact::with('rates')->orderBy('bank_name')->get()->map(function ($b) {
                return [
                    'id' => $b->id,
                    'bank_name' => $b->bank_name,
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
            'logo' => ['nullable', 'image', 'max:16384'],
        ]);

        $logoUrl = null;
        if ($request->hasFile('logo')) {
            $logoUrl = Storage::url($request->file('logo')->store('bancos', 'public'));
        }

        $bank = BankContact::create([
            'bank_name' => $data['bank_name'],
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
            'logo' => ['nullable', 'image', 'max:16384'],
        ]);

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

        DB::transaction(function () use ($banco, $data, $logoUrl, $previousName) {
            $banco->update([
                'bank_name' => $data['bank_name'],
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
     * Lightweight update of just the responsible-manager contact fields of a
     * bank. Used from the process detail ("Dados do Gestor Responsável"), where
     * the GC can fill/edit them inline. Only the fields sent are changed.
     */
    public function updateGestor(Request $request, BankContact $banco)
    {
        $data = $request->validate([
            'gestor_nome' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'gestor_contacto' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $banco->fill($data)->save();

        return redirect()->back()->with('success', 'Gestor atualizado.');
    }

    public function destroy(BankContact $banco)
    {
        $banco->delete();

        return redirect()->route('bancos-mutuantes.index')
            ->with('success', 'Banco removido.');
    }
}
