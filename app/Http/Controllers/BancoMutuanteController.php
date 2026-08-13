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

        DB::transaction(function () use ($banco, $data, $logoUrl) {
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
        });

        return redirect()->route('bancos-mutuantes.index')
            ->with('success', 'Banco atualizado.');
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
