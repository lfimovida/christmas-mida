<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProposalStatus extends Model
{
    use HasFactory;
    public $timestamps = false;

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function businessSector()
    {
        return $this->belongsTo(BusinessSector::class);
    }

    static public function insuranceStatuses() {
        return ProposalStatus::where('business_sector_id', BusinessSector::where('slug', 'insurances')->first()->id)->get();
    }

    static public function fundingStatuses() {
        return ProposalStatus::where('business_sector_id', BusinessSector::where('slug', 'fundings')->first()->id)->get();
    }

    /**
     * The value the "Pendentes" filter and counter agree on.
     *
     * "Pendente" is not one status but six — validação, aceitação, elementos,
     * motivos médicos, motivos genéricos and pagamento — so nothing can point
     * at a single id. The rule lives here rather than being spelled out at
     * each call site: the dashboard counter, the review list's filter and the
     * "pendentes de meses anteriores" banner all read it, and a seventh
     * pending status added later must not make them disagree.
     */
    const PENDING_INSURANCE_SLUG_PREFIX = 'insurance-pending';

    /** What the review list accepts as status_id to mean "any of the six". */
    const PENDING_FILTER_VALUE = 'pending';

    static public function insurancePendingIds() {
        return ProposalStatus::where('business_sector_id', BusinessSector::where('slug', 'insurances')->first()?->id ?? 0)
            ->where('slug', 'like', self::PENDING_INSURANCE_SLUG_PREFIX . '%')
            ->pluck('id');
    }
}
