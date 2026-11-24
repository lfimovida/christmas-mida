<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class FineExtraction extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'extracted' => 'array',
        'confidence' => 'array',
        'mapped' => 'array',
        // One normalized block per offer scenario described in the FINE (LF-343).
        'scenarios' => 'array',
    ];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** A análise terminou e espera a confirmação da GC (ou já foi aplicada). */
    public const STATUS_COMPLETED = 'completed';

    /** A GC clicou «Cancelar» no diálogo de revisão (LF-100130). */
    public const STATUS_CANCELLED = 'cancelled';

    /** Limpeza diária: ninguém confirmou nem cancelou (separador fechado). */
    public const STATUS_ABANDONED = 'abandoned';

    /** Idade a partir da qual uma análise sem FINE submetida é considerada abandonada. */
    public const ABANDON_AFTER_HOURS = 24;

    /**
     * Uma FINE submetida (BankFine) que aponta para o mesmo ficheiro. O
     * submitAnalysedFine promove o PDF analisado SEM segunda cópia, por isso
     * `bank_fines.path` == `stored_path` é a marca «aplicada»: esse ficheiro já
     * é da FINE e não pode ser apagado daqui.
     */
    public function isApplied(): bool
    {
        return $this->stored_path !== null
            && BankFine::where('proposal_id', $this->proposal_id)
                ->where('path', $this->stored_path)
                ->exists();
    }

    /**
     * LF-100130 — apaga o PDF da análise que nunca chegou a FINE submetida e
     * limpa o que o modelo leu dele. A LINHA fica (estado `cancelled` /
     * `abandoned`, banco, cenário, autor, datas): a extração pode ter custado
     * tokens e o histórico da FINE precisa de saber que ela existiu — como o
     * expurgo RGPD, guarda o facto e não a pessoa.
     *
     * @return bool false = nada foi feito (já aplicada, ou o disco não apagou o
     *              ficheiro: os discos não lançam exceção, por isso o retorno
     *              de delete() é verificado e a linha mantém o caminho para uma
     *              nova tentativa).
     */
    public function discardUnapplied(string $status): bool
    {
        if ($this->purged_at !== null) {
            return true;
        }
        if ($this->isApplied()) {
            return false;
        }

        $path = $this->stored_path;
        if ($path !== null) {
            $disk = Storage::disk(\App\Http\Controllers\ProcessManagementController::FINE_DISK);
            if ($disk->exists($path) && ! $disk->delete($path)) {
                return false;
            }
        }

        $this->forceFill([
            'status' => $status,
            'stored_path' => null,
            'extracted' => null,
            'confidence' => null,
            'mapped' => null,
            'scenarios' => null,
            'raw_response' => null,
            'error_message' => null,
        ])->save();

        return true;
    }
}
