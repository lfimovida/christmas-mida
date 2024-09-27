<?php

namespace App\Src\Proposal;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\InsuredPerson;
use App\Models\Policyholder;

class ProposalData
{
    public BusinessSector $business_sector;
    public InsuranceType $insurance_type;
    public bool $is_policyholder_first_insured;
    public Policyholder $policyholder;
    public InsuredPerson $first_insured_person;
    public InsuredPerson $second_insured_person;
    public InsuredPerson $third_insured_person;
    public InsuredPerson $forth_insured_person;
}
