<?php

namespace App\Support;

/**
 * Tirar o cliente de um payload que vai para quem nunca o pode ver (os
 * Coordenadores — ClientContactVisibility::NEVER_ROLES).
 *
 * Vivia dentro do ProposalsController (LF-1374), que era o único a precisar
 * dele. LF-100324: a lista «Apólices em Risco» mandava o nome e o NIF do
 * tomador aos mesmos papéis, por isso a regra passou para aqui e os dois
 * sítios aplicam a MESMA — uma segunda lista de chaves seria uma segunda
 * coisa a ficar desactualizada.
 */
class ClientIdentityScrubber
{
    /**
     * Anything that names, identifies or describes a person, wherever it sits
     * in the payload.
     *
     * Deliberately keys, not paths. The first version of this walked three
     * known paths and listed the fields it knew about, and two sites walked
     * straight through it: `client_name`, a flattened copy of the holder's name
     * that the list writes onto every row for the search box, and the proposal
     * detail, which was never passed through the strip at all and shipped the
     * holder's citizen card, address, phone, email and HEALTH ISSUES. A list of
     * known field names is exactly the kind of guard that goes stale; a key
     * seen anywhere in the tree is not.
     */
    private const CLIENT_IDENTITY_KEYS = [
        'holder_name', 'client_name', 'clientName', 'anonymized_name',
        'taxpayer_number', 'nif', 'vat_number',
        'citizen_card', 'citizen_card_expiration', 'identification_document',
        'birth_date', 'date_of_birth', 'birthdate', 'place_of_birth',
        'citizenship', 'nationality', 'marital_status', 'profession',
        'health_issues', 'health_questionnaire', 'weight', 'height',
        'client_email', 'secondary_email', 'client_phone',
        'phone', 'phone_number', 'mobile_phone', 'telephone', 'contact',
        'address', 'morada', 'zip_code', 'postal_code', 'city', 'county', 'district', // morada: LF-100916
        'iban', 'swift', 'bank_account',
    ];

    /**
     * Containers whose `name` is a CLIENT's name.
     *
     * `name` cannot be blanked wherever it appears — half the payload is names
     * of statuses, insurance types, sectors and members of staff, and the page
     * would be unreadable. So the key is only a person's name inside one of
     * these, and the rule is inherited downwards (an insured person hanging off
     * a policy holder is still a client).
     */
    private const CLIENT_RECORD_KEYS = [
        'policy_holder', 'policyHolder', 'policyholder', 'policyholders',
        'insured_people', 'insuredPeople', 'insured_person',
        'account_holders', 'accountHolders', 'holders', 'titulars', 'titular',
        'client', 'clients', 'person', 'people', 'beneficiaries', 'beneficiary',
    ];

    /**
     * Keys that are a person's only inside a client record.
     *
     * `name` is the obvious one — half the payload is names of statuses,
     * insurance types and members of staff. `email` turned out to be the same
     * problem with a quieter symptom: blanked everywhere, it emptied
     * `policy.user.email`, which is the CONSULTANT's address, and the policy
     * screen rendered a blank Email in the "Consultor" card for coordinators.
     * A client's address still goes, because a policyholder or an insured
     * person is a client record; a colleague's does not.
     */
    private const CLIENT_SCOPED_KEYS = ['name', 'email'];

    /**
     * Reference tables that hang off a client record and are not the client.
     *
     * "Feminino" and "Cônjuge" are rows of a lookup table shared by everybody;
     * blanking them says nothing about who the person is and only leaves the
     * screen with empty fields. The inheritance stops here.
     */
    private const LOOKUP_KEYS = [
        'gender', 'family_relationship', 'familyRelationship',
        'status', 'proposal_status', 'policy_status', 'insurance_type',
        'payment_splitting', 'business_sector', 'plan', 'type', 'risk',
        'coverage', 'coverages', 'insurance_coverages',
    ];

    /**
     * Strip the client out of anything serialised for a coordinator.
     *
     * Applied to the ARRAY that goes to the browser, not to what the JSX
     * renders: the pages happened not to print most of it (the policy screen
     * reads a `policy.nif` that does not even exist), so the name, the NIF and
     * — on the proposal detail — the citizen card, address, phone, email and
     * health issues of every client in the network were travelling in the
     * Inertia payload, one `console.log` away. Stripping here means the page
     * cannot leak what it was never sent.
     *
     * THIS IS A DENYLIST. It removes the keys it knows about, so a client
     * field arriving under a key nobody listed goes straight through — which
     * is exactly how `client_name` leaked the first time round. What keeps the
     * two lists safe today is that their relations are loaded narrowly
     * (`policyHolder:id,insurance_proposal_id,name` — the eager loads at
     * ProposalsController::reviewProposals(), each carrying the same
     * warning), so there is very little client data in the payload to begin
     * with.
     *
     * Widening one of those eager loads, or adding a column to `policyholders`
     * / `insured_people` that the detail pages serialise whole, reopens the
     * hole unless the key is added to CLIENT_IDENTITY_KEYS.
     *
     * The net under the list is the test, not the list:
     * NationalCoordinatorDashboardNumbersTest walks the whole props tree
     * looking for planted VALUES rather than for known field names, so it
     * catches a client field arriving under a key this denylist never heard of
     * — but only for the fields the fixture plants.
     */
    public static function withoutClientIdentity(array $row): array
    {
        return self::scrubClientIdentity($row, false);
    }

    /**
     * @param bool $insideClientRecord whether this node hangs under one of
     *        CLIENT_RECORD_KEYS, which is what makes a bare `name` a client's.
     */
    private static function scrubClientIdentity(array $node, bool $insideClientRecord): array
    {
        foreach ($node as $key => $value) {
            $isClientRecord = is_string($key) && in_array($key, self::LOOKUP_KEYS, true)
                ? false
                : $insideClientRecord
                    || (is_string($key) && in_array($key, self::CLIENT_RECORD_KEYS, true));

            if (is_array($value)) {
                $node[$key] = self::scrubClientIdentity($value, $isClientRecord);
                continue;
            }

            if ($value === null) {
                continue;
            }

            if (is_string($key) && in_array($key, self::CLIENT_IDENTITY_KEYS, true)) {
                $node[$key] = null;
                continue;
            }

            if ($insideClientRecord && is_string($key) && in_array($key, self::CLIENT_SCOPED_KEYS, true)) {
                $node[$key] = null;
            }
        }

        return $node;
    }

    /** What a coordinator sees where a client's name would be. */
    public const ANONYMOUS_CLIENT = 'Cliente (Anónimo)';
}
