<?php

namespace App\Http\Requests;

use App\Models\InsuranceType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            'name' => 'required|string|max:255',
            'taxpayer_number' => ['required', 'string', 'regex:/^[0-9]{9}$/'],
            'citizen_card' => 'required|string|max:50',
            'citizen_card_expiration' => 'required|date',
            'birth_date' => ['required', 'date', 'before_or_equal:today'],
            'citizenship' => 'required|string|max:100',
            'gender' => 'required|integer|exists:genders,id',
            'email' => 'required|string|lowercase|email|max:255',
            'phone_number' => ['required', 'regex:/^[0-9+\s-]{7,20}$/'],
            'address' => 'required|string|max:500',
            'zip_code' => ['required', 'string', 'regex:/^[0-9]{4}-?[0-9]{3}$/'],
            'marital_status' => 'required|string|max:50',
            'profession' => 'required|string|max:255',
            'weight' => ['required', 'numeric', 'min:1', 'max:500'],
            'height' => ['required', 'numeric', 'min:1', 'max:300'],
            'health_issues' => 'required|string|max:1000',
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

    /**
     * Get custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'O nome é obrigatório.',
            'name.max' => 'O nome não pode ter mais de 255 caracteres.',
            'taxpayer_number.required' => 'O número de contribuinte é obrigatório.',
            'taxpayer_number.regex' => 'O número de contribuinte deve ter exatamente 9 dígitos.',
            'citizen_card.required' => 'O número do cartão de cidadão é obrigatório.',
            'citizen_card.max' => 'O número do cartão de cidadão não pode ter mais de 50 caracteres.',
            'citizen_card_expiration.required' => 'A validade do cartão de cidadão é obrigatória.',
            'citizen_card_expiration.date' => 'A validade do cartão de cidadão deve ser uma data válida.',
            'birth_date.required' => 'A data de nascimento é obrigatória.',
            'birth_date.date' => 'A data de nascimento deve ser uma data válida.',
            'birth_date.before_or_equal' => 'A data de nascimento deve ser no passado ou hoje.',
            'citizenship.required' => 'A nacionalidade é obrigatória.',
            'citizenship.max' => 'A nacionalidade não pode ter mais de 100 caracteres.',
            'gender.required' => 'O género é obrigatório.',
            'gender.integer' => 'O género deve ser um valor válido.',
            'gender.exists' => 'O género selecionado é inválido.',
            'email.required' => 'O email é obrigatório.',
            'email.email' => 'O email deve ser um endereço de email válido.',
            'email.max' => 'O email não pode ter mais de 255 caracteres.',
            'phone_number.required' => 'O número de telefone é obrigatório.',
            'phone_number.regex' => 'O número de telefone deve ter entre 7 e 20 caracteres e conter apenas números, espaços, hífens e o símbolo +.',
            'address.required' => 'O endereço é obrigatório.',
            'address.max' => 'O endereço não pode ter mais de 500 caracteres.',
            'zip_code.required' => 'O código postal é obrigatório.',
            'zip_code.regex' => 'O código postal deve estar no formato 1234-567 ou 1234567.',
            'marital_status.required' => 'O estado civil é obrigatório.',
            'marital_status.max' => 'O estado civil não pode ter mais de 50 caracteres.',
            'profession.required' => 'A profissão é obrigatória.',
            'profession.max' => 'A profissão não pode ter mais de 255 caracteres.',
            'weight.required' => 'O peso é obrigatório.',
            'weight.numeric' => 'O peso deve ser um número.',
            'weight.min' => 'O peso deve ser pelo menos 1 kg.',
            'weight.max' => 'O peso não pode ser superior a 500 kg.',
            'height.required' => 'A altura é obrigatória.',
            'height.numeric' => 'A altura deve ser um número.',
            'height.min' => 'A altura deve ser pelo menos 1 cm.',
            'height.max' => 'A altura não pode ser superior a 300 cm.',
            'health_issues.required' => 'As questões de saúde são obrigatórias.',
            'health_issues.max' => 'As questões de saúde não podem ter mais de 1000 caracteres.',
        ];
    }
}
