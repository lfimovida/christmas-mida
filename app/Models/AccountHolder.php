<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AccountHolder extends Model
{
    use HasFactory;

    /**
     * Where a WhatsApp opt-in was granted. Stored on whatsapp_opt_in_source so
     * the proof can name the act instead of inferring it from a null _by, which
     * would otherwise mean both "the client granted it" and "a row from before
     * we kept evidence".
     */
    public const WHATSAPP_SOURCE_RGPD_PAGE = 'rgpd_page';
    public const WHATSAPP_SOURCE_STAFF = 'staff';

    /**
     * The sentence the CLIENT reads and agrees to on the RGPD signing page. Stored verbatim on every consent it
     * produces, exactly like MarketingConsent::CONSENT_TEXT — change this and
     * older consents keep the wording their owner actually saw.
     *
     * Mirrored in resources/js/Components/WhatsAppConsentCheckbox.jsx. Change
     * one and you must change the other; a test asserts they match.
     */
    public const WHATSAPP_CONSENT_TEXT = 'Autorizo o Grupo L&F a contactar-me por WhatsApp sobre o meu processo de crédito, no número indicado acima.';

    /**
     * The label a member of staff ticks on the holder card. Deliberately NOT
     * WHATSAPP_CONSENT_TEXT: storing the client's first-person sentence against
     * a consent the team recorded would claim he read something he was never
     * shown, and "no número indicado acima" is not true of the backoffice card.
     *
     * Mirrored in the HolderCard block of Pages/ProcessManagement/Detail.jsx.
     */
    public const WHATSAPP_CONSENT_TEXT_STAFF = 'O cliente autorizou o contacto via WhatsApp (RGPD)';

    protected $casts = [
        // RGPD opt-in for the WhatsApp channel (LF-152). Off by default; the
        // WhatsAppService refuses to message a holder unless this is true.
        // The _at/_by/_source/_text/_ip set is the evidence for it — see the
        // migrations. The last three are plain strings, hence no cast.
        'whatsapp_opt_in' => 'boolean',
        'whatsapp_opt_in_at' => 'datetime',
        'added_at' => 'datetime',
    ];

    /**
     * Record (or withdraw) the WhatsApp opt-in together with its evidence.
     *
     * The transition rule lives HERE and nowhere else, because it has two
     * callers — the RGPD signing page and the staff holder card — and writing it
     * out twice is how the bug this method encodes gets reintroduced in one of
     * them:
     *
     *   false → true   stamp everything: this is the moment consent was given.
     *   true  → true   touch NOTHING. An unrelated re-save must not move the
     *                  date (it is the Art. 7 record of WHEN the person agreed),
     *                  must not relabel a client-given consent as staff-given,
     *                  and must not rewrite the stored wording with today's —
     *                  which would defeat the whole point of keeping it.
     *                  One exception: a consent the TEAM recorded that the
     *                  client then gives himself on the signing page is
     *                  restamped as his. The team typically records it so the
     *                  RGPD request can go by WhatsApp, and the signing page is
     *                  the client's first chance to authorise the channel
     *                  himself; keeping "registado pela equipa" would throw away
     *                  the stronger proof he has just produced.
     *   → false        clear the lot. A date or a sentence left behind on a
     *                  withdrawn consent reads as a permission that still stands.
     *
     * $userId is the staff member who recorded it, and is null whenever the
     * client consented himself: the signing page has no authenticated user,
     * and a sentinel would collide with the User::find() the detail page runs.
     * $source is what tells those two apart afterwards.
     *
     * Does not save — the caller owns that, so this composes with the other
     * writes already happening on the holder in the same request.
     */
    public function recordWhatsAppOptIn(
        bool $optIn,
        string $source,
        string $text,
        ?int $userId = null,
        ?string $ip = null
    ): void {
        // Only the 1st titular has a WhatsApp channel, so only he can consent
        // to one. Every client-facing message except the RGPD request is
        // addressed to the 1st titular — the document request is a single one
        // that covers both, which the 2nd titular's own card says on screen —
        // and the RGPD request goes out before any consent exists, by email.
        // A 2nd titular could therefore tick the box and never be sent a single
        // WhatsApp message: a consent collected for a purpose we do not have.
        //
        // The refusal lives here rather than in the three callers (signing
        // page, the WhatsApp-only toggle on the confirmation page, and the
        // staff card) because a rule written out three times is a rule that
        // comes back through the fourth caller nobody remembered.
        if ($optIn && ! $this->first_holder) {
            return;
        }

        // LF-252: the titular withdrew his consent on a funded process. The
        // team cannot record a WhatsApp consent on his behalf afterwards; only
        // he can give a new one.
        if ($optIn && $source === self::WHATSAPP_SOURCE_STAFF && $this->exists
            && \App\Services\RgpdConsentWithdrawalService::holderPartiallyWithdrew((int) $this->id)) {
            return;
        }

        $clientConfirmsStaffRecord = $optIn
            && $this->whatsapp_opt_in
            && $this->whatsapp_opt_in_source === self::WHATSAPP_SOURCE_STAFF
            && $source === self::WHATSAPP_SOURCE_RGPD_PAGE;

        if (($optIn && !$this->whatsapp_opt_in) || $clientConfirmsStaffRecord) {
            $this->whatsapp_opt_in_at = now();
            $this->whatsapp_opt_in_by = $userId;
            $this->whatsapp_opt_in_source = $source;
            $this->whatsapp_opt_in_text = $text;
            $this->whatsapp_opt_in_ip = $ip;
        } elseif (!$optIn) {
            $this->whatsapp_opt_in_at = null;
            $this->whatsapp_opt_in_by = null;
            $this->whatsapp_opt_in_source = null;
            $this->whatsapp_opt_in_text = null;
            $this->whatsapp_opt_in_ip = null;
        }

        $this->whatsapp_opt_in = $optIn;
    }

    public function fundingProposal()
    {
        return $this->belongsTo(FundingProposal::class);
    }

    /**
     * Staff member who added this titular to a process already running. NULL
     * for every titular registered when the process was created — see the
     * add_added_tracking_to_account_holders migration.
     */
    public function addedBy()
    {
        return $this->belongsTo(User::class, 'added_by_user_id');
    }

    /**
     * Whether this titular joined a process that was already under way instead
     * of being registered with it. Drives the "adicionado em …" note on the
     * detail page, so the 2nd titular's RGPD/documents dates don't read as if
     * they belonged to the same moment as the 1st's.
     */
    public function wasAddedMidProcess(): bool
    {
        return $this->added_at !== null;
    }
}
