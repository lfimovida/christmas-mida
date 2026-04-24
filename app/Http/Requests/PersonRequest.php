<?php

namespace App\Http\Requests;

use App\Models\InsuranceType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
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
     * Prepare the data for validation (normalize email to lowercase).
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('email') && is_string($this->email)) {
            $this->merge(['email' => Str::lower($this->string('email'))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $identityDocumentType = $this->input('identity_document_type', 'cc');
        $isCC = $identityDocumentType === 'cc';

        $isForeignTaxpayer = $this->boolean('taxpayer_number_is_foreign');

        $rules = [
            'name' => 'required|string|max:255',
            'taxpayer_number_is_foreign' => ['nullable', 'boolean'],
            'taxpayer_number' => $isForeignTaxpayer
                ? ['required', 'string', 'regex:/^[A-Z0-9]+$/i', 'min:5', 'max:20']
                : ['required', 'string', 'regex:/^[0-9]{9}$/'],
            'identity_document_type' => ['required', 'string', Rule::in(['cc', 'passport', 'titulo_residencia', 'other'])],
            'citizen_card' => ['required', 'string', 'max:50'],
            'birth_date' => ['required', 'date', 'before_or_equal:today'],
            'place_of_birth' => 'required|string|max:255',
            'citizenship' => 'required|string|max:100',
            'gender' => 'required|integer|exists:genders,id',
            'email' => 'required|string|email|max:255',
            'phone_number' => ['required', 'regex:/^[0-9+\s-]{7,20}$/'],
            'address' => 'required|string|max:500',
            'zip_code' => 'required|string|max:20',
            'marital_status' => 'required|string|max:50',
            'profession' => 'required|string|max:255',
            'weight' => ['required', 'numeric', 'min:1', 'max:500'],
            'height' => ['required', 'numeric', 'min:1', 'max:300'],
            'health_issues' => 'required|string|max:1000',
            'resides_in_portugal' => ['required', 'boolean'],
            'residence_country' => ['nullable', 'required_if:resides_in_portugal,false', 'string', 'max:100'],
        ];

        // Add CC-specific validation for document number
        if ($isCC) {
            $rules['citizen_card'][] = 'regex:/^[0-9]{8}/';
            $rules['citizen_card_expiration'] = 'required|date';
        } else {
            // For non-CC documents, expiration is optional
            $rules['citizen_card_expiration'] = 'nullable|date';
        }

        $steps = session()->get('proposal')['steps'] ?? [];
        $currentRoute = $this->route()?->getName() ?? '';
        $isHealthInsurance = (int) ($steps['proposal.insurance-type']['insurance'] ?? 0) === 1;
        $isInsuredPersonForm = str_contains($currentRoute, 'insured-person');
        $tomadorIsFirstInsured = (bool) ($steps['proposal.policyholder-question']['is_first_insured'] ?? false);
        $isFirstInsuredAndTomador = $currentRoute === 'proposal.first-insured-person-post' && $tomadorIsFirstInsured;

        $requiresRelationship = $isHealthInsurance && $isInsuredPersonForm && !$isFirstInsuredAndTomador;

        $rules['family_relationship_id'] = $requiresRelationship
            ? ['required', 'integer', 'exists:family_relationships,id']
            : ['nullable', 'integer', 'exists:family_relationships,id'];

        $isHealthPolicyholderForm = $isHealthInsurance && $currentRoute === 'proposal.policyholder-post';
        if ($isHealthPolicyholderForm) {
            $rules['weight'] = ['nullable'];
            $rules['height'] = ['nullable'];
            $rules['health_issues'] = ['nullable', 'string', 'max:1000'];
        }

        if ($this->routeIs('proposal.policyholder-post') || $this->routeIs('proposal.fourth-insured-person-post')){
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
        $identityDocumentType = $this->input('identity_document_type', 'cc');
        $documentTypeLabel = match($identityDocumentType) {
            'cc' => 'cartão de cidadão',
            'passport' => 'passaporte',
            'titulo_residencia' => 'título de residência',
            'other' => 'documento',
            default => 'documento',
        };

        return [
            'name.required' => 'O nome é obrigatório.',
            'name.max' => 'O nome não pode ter mais de 255 caracteres.',
            'taxpayer_number.required' => 'O número de contribuinte é obrigatório.',
            'taxpayer_number.regex' => $this->boolean('taxpayer_number_is_foreign')
                ? 'O NIF estrangeiro deve ser alfanumérico.'
                : 'O número de contribuinte deve ter exatamente 9 dígitos.',
            'taxpayer_number.min' => 'O NIF estrangeiro deve ter entre 5 e 20 caracteres.',
            'taxpayer_number.max' => 'O NIF estrangeiro deve ter entre 5 e 20 caracteres.',
            'identity_document_type.required' => 'O tipo de documento de identificação é obrigatório.',
            'identity_document_type.in' => 'O tipo de documento de identificação selecionado é inválido.',
            'citizen_card.required' => "O número do {$documentTypeLabel} é obrigatório.",
            'citizen_card.max' => "O número do {$documentTypeLabel} não pode ter mais de 50 caracteres.",
            'citizen_card.regex' => 'O número do cartão de cidadão deve começar com 8 dígitos.',
            'citizen_card_expiration.required' => 'A validade do cartão de cidadão é obrigatória.',
            'citizen_card_expiration.date' => 'A validade do cartão de cidadão deve ser uma data válida.',
            'birth_date.required' => 'A data de nascimento é obrigatória.',
            'birth_date.date' => 'A data de nascimento deve ser uma data válida.',
            'birth_date.before_or_equal' => 'A data de nascimento deve ser no passado ou hoje.',
            'place_of_birth.required' => 'A naturalidade é obrigatória.',
            'place_of_birth.max' => 'A naturalidade não pode ter mais de 255 caracteres.',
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
            'family_relationship_id.required' => 'O grau de parentesco com o tomador é obrigatório.',
            'family_relationship_id.integer' => 'O grau de parentesco selecionado é inválido.',
            'family_relationship_id.exists' => 'O grau de parentesco selecionado é inválido.',
            'resides_in_portugal.required' => 'Indique se reside em Portugal.',
            'resides_in_portugal.boolean' => 'O valor indicado para a residência é inválido.',
            'residence_country.required_if' => 'Indique o país de residência.',
            'residence_country.max' => 'O país de residência não pode ter mais de 100 caracteres.',
        ];
    }
}
