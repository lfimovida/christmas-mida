<?php

namespace App\Http\Requests;

use App\Models\InsuranceType;
use Illuminate\Foundation\Http\FormRequest;

class PersonRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'name' => 'required',
            'taxpayer_number' => 'required',
            'citizen_card' => 'required',
            'citizen_card_expiration' => 'required|date',
            'birth_date' => 'required|date',
            'citizenship' => 'required',
            'gender' => 'required',
            'email' => 'required|string|lowercase|email|max:255',
            'phone_number' => 'required',
            'address' => 'required',
            'zip_code' => "required",
            'marital_status' => "required",
            'profession' => "required",
            'weight' => "required",
            'height' => "required",
            'health_issues' => "required",
        ];

        if ($this->routeIs('proposal.policyholder-post')){
            $rules['add_new_insured_person'] = 'nullable';
        } else if ($this->routeIs('proposal.second-insured-person-post')) {

            $rules['add_new_insured_person'] = [
                function ($attribute, $value, $fail) {
                    $number_of_insured_people_allowed = InsuranceType::where('id', session()->get('proposal')['steps']['proposal.insurance-type']['insurance'])->first() ->numberOfInsuredPeopleAllowed();

                    $can_add_more_people = $number_of_insured_people_allowed > 2;

                    if ($can_add_more_people and $value === null) {
                        $fail("The $attribute is invalid.");
                    }
                }
            ];
        } else {
            $rules['add_new_insured_person'] = 'required';
        }
        return $rules;
    }
}
