<?php

namespace App\Src\Policy;

use Carbon\Carbon;

class ProposalData
{
    public Carbon $data_de_inicio;
    public Carbon $date_de_;
    public bool $is_policyholder_first_insured;
    public Policyholder $policyholder;
    public InsuredPerson $first_insured_person;
    public InsuredPerson $second_insured_person;
    public InsuredPerson $third_insured_person;
    public InsuredPerson $forth_insured_person;
    public PaymentSplitting $payment_splitting;
    public CoveragesPlan $coverages_plan;
    public string $iban;
    public string $starting_date;
}
