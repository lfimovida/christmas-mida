<?php

namespace App\Support;

use App\Models\BankContact;

/**
 * LF-1755 — L&F's own number at a bank (bank_contacts.lf_internal_number).
 *
 * Every email to a bank about a process quotes it. The bank is found by its
 * registry id when the caller has one (survives a rename), else by name the
 * way BankIdentity resolves names (registry name, then this process's history
 * for an old name). Empty or unknown = null, and null changes nothing.
 */
final class BankInternalNumber
{
    public static function for(?int $bankContactId, ?string $bankName, ?int $proposalId = null): ?string
    {
        $bank = $bankContactId ? BankContact::find($bankContactId) : null;

        if (! $bank && trim((string) $bankName) !== '') {
            $identity = $proposalId ? BankIdentity::forProposal($proposalId) : new BankIdentity();
            $id = $identity->idFor($bankName);
            $bank = $id ? BankContact::find($id) : null;
        }

        $number = trim((string) ($bank?->lf_internal_number ?? ''));

        return $number !== '' ? $number : null;
    }
}
