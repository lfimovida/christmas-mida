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

        // LF-1694 — o passo «Tomador» da proposta 2.0 grava o mesmo tomador.
        $isPolicyHolderRoute = $this->routeIs('proposal.policyholder-post', 'proposal.insurance.holder-post');
        $entityType = $isPolicyHolderRoute ? $this->input('entity_type', 'singular') : 'singular';
        $isCompany = $isPolicyHolderRoute && $entityType === 'company';

        $taxpayerRules = $isForeignTaxpayer
            ? ['required', 'string', 'regex:/^[A-Z0-9]+$/i', 'min:5', 'max:20']
            : ['required', 'string', 'regex:/^[123][0-9]{8}$/'];

        if ($isCompany && !$isForeignTaxpayer) {
            // Pessoas coletivas: 5 (sociedades comerciais), 6 (entidades
            // públicas), 7 (não residentes / casos específicos), 8 (associações
            // e fundações), 9 (situações especiais / não residentes).
            $taxpayerRules = ['required', 'string', 'regex:/^[56789][0-9]{8}$/'];
        }

        $rules = [
            'name' => 'required|string|max:255',
            'taxpayer_number_is_foreign' => ['nullable', 'boolean'],
            'taxpayer_number' => $taxpayerRules,
            // LF-1113 — `filter` as well: the RFC rule alone accepts «x@exemplo»,
            // the RGPD consent request cannot go out to it and nothing edits the
            // email once the proposal is submitted. Only the insurance wizard uses
            // this request; the credit wizard keeps its own rules.
            'email' => 'required|string|email:rfc,filter|max:255',
            'phone_number' => ['required', 'regex:/^[0-9+\s-]{7,20}$/'],
            'address' => 'required|string|max:500',
            'zip_code' => 'required|string|max:20',
            'resides_in_portugal' => ['required', 'boolean'],
            'residence_country' => ['nullable', 'required_if:resides_in_portugal,false', 'string', 'max:100'],
        ];

        if ($isCompany) {
            $rules['entity_type'] = ['required', 'string', Rule::in(['singular', 'company'])];
            // (singular branch below also requires entity_type for the
            // policyholder route — see else block.)
            $rules['identity_document_type'] = ['nullable', 'string', Rule::in(['cc', 'passport', 'titulo_residencia', 'other'])];
            $rules['citizen_card'] = ['nullable', 'string', 'max:50'];
            $rules['citizen_card_expiration'] = ['nullable', 'date'];
            $rules['birth_date'] = ['nullable', 'date', 'before_or_equal:today'];
            $rules['place_of_birth'] = ['nullable', 'string', 'max:255'];
            $rules['citizenship'] = ['nullable', 'string', 'max:100'];
            $rules['gender'] = ['nullable', 'integer', 'exists:genders,id'];
            $rules['marital_status'] = ['nullable', 'string', 'max:50'];
            $rules['profession'] = ['nullable', 'string', 'max:255'];
            $rules['weight'] = ['nullable'];
            $rules['height'] = ['nullable'];
            $rules['health_issues'] = ['nullable', 'string', 'max:1000'];
        } else {
            if ($isPolicyHolderRoute) {
                $rules['entity_type'] = ['required', 'string', Rule::in(['singular', 'company'])];
            }
            $rules['identity_document_type'] = ['required', 'string', Rule::in(['cc', 'passport', 'titulo_residencia', 'other'])];
            $rules['citizen_card'] = ['required', 'string', 'max:50'];
            $rules['birth_date'] = ['required', 'date', 'before_or_equal:today'];
            $rules['place_of_birth'] = 'required|string|max:255';
            $rules['citizenship'] = 'required|string|max:100';
            $rules['gender'] = 'required|integer|exists:genders,id';
            $rules['marital_status'] = 'required|string|max:50';
            $rules['profession'] = 'required|string|max:255';
            $rules['weight'] = ['required', 'numeric', 'min:1', 'max:500'];
            $rules['height'] = ['required', 'numeric', 'min:1', 'max:300'];
            $rules['health_issues'] = 'required|string|max:1000';

            if ($isCC) {
                $rules['citizen_card'][] = 'regex:/^[0-9]{8}/';
                $rules['citizen_card_expiration'] = 'required|date';
            } else {
                $rules['citizen_card_expiration'] = 'nullable|date';
            }
        }

        $steps = session()->get('proposal')['steps'] ?? [];
        $currentRoute = $this->route()?->getName() ?? '';
        $isHealthInsurance = (int) ($steps['proposal.insurance-type']['insurance'] ?? 0) === 1;
        $isInsuredPersonForm = str_contains($currentRoute, 'insured-person');
        $tomadorIsFirstInsured = (bool) ($steps['proposal.policyholder-question']['is_first_insured'] ?? false);
        $isFirstInsuredAndTomador = $currentRoute === 'proposal.first-insured-person-post' && $tomadorIsFirstInsured;
        $policyHolderIsCompany = ($steps['proposal.policyholder']['entity_type'] ?? null) === 'company';

        // LF-1773: the consultant records, on the policyholder's own step, the
        // client's answer to receiving WhatsApp messages (required, nothing
        // pre-selected). Email is not asked: it counts as authorised until the
        // client answers (19/11). The policyholder's step is «Dados do
        // tomador», or the first insured person's when the policyholder is
        // that person. Off with INSURANCE_CONTACT_CONSENT_ENABLED.
        if (($isPolicyHolderRoute || $isFirstInsuredAndTomador) && \App\Models\ClientContactConsent::insuranceEnabled()) {
            $rules['contact_consent_whatsapp'] = ['required', 'boolean'];
        }

        $requiresRelationship = $isHealthInsurance && $isInsuredPersonForm && !$isFirstInsuredAndTomador && !$policyHolderIsCompany;

        $rules['family_relationship_id'] = $requiresRelationship
            ? ['required', 'integer', 'exists:family_relationships,id']
            : ['nullable', 'integer', 'exists:family_relationships,id'];

        // Peso/altura/problemas de saúde aplicam-se às pessoas seguras, não a
        // quem contrata o seguro. Para qualquer policyholder singular (em
        // qualquer ramo) estes campos são opcionais. Tomador empresa já é
        // tratado no bloco $isCompany acima.
        if ($isPolicyHolderRoute && !$isCompany) {
            $rules['weight'] = ['nullable'];
            $rules['height'] = ['nullable'];
            $rules['health_issues'] = ['nullable', 'string', 'max:1000'];
        }

        if ($this->routeIs('proposal.policyholder-post', 'proposal.insurance.holder-post') || $this->routeIs('proposal.fourth-insured-person-post')){
            $rules['add_new_insured_person'] = 'nullable';
        } else if ($this->routeIs('proposal.second-insured-person-post')) {

            $rules['add_new_insured_person'] = [
                function ($attribute, $value, $fail) {
                    // LF-1670: without an insurance type the controller sends the user back to choose one.
                    $insuranceId = session()->get('proposal')['steps']['proposal.insurance-type']['insurance'] ?? null;
                    $number_of_insured_people_allowed = $insuranceId === null ? 0
                        : (InsuranceType::where('id', $insuranceId)->first()?->numberOfInsuredPeopleAllowed() ?? 0);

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
     * LF-1556 — quando o passo do CC preencheu este formulário com valores
     * lidos, o consultor confirma que os viu antes de seguir: uma leitura
     * nunca chega à proposta sem ninguém olhar para ela.
     */
    public function after(): array
    {
        return [
            function (\Illuminate\Validation\Validator $validator) {
                $step = session()->get('proposal')['current_route'] ?? null;
                // A company policyholder has no CC (the page hides the step and
                // the box); its files are dropped when the step is stored.
                $isCompany = $this->routeIs('proposal.policyholder-post', 'proposal.insurance.holder-post') && $this->input('entity_type') === 'company';
                if (! $isCompany && \App\Support\EmissionCitizenCard::needsReview(is_string($step) ? $step : null) && ! $this->boolean('cc_read_reviewed')) {
                    $validator->errors()->add('cc_read_reviewed', \App\Support\EmissionCitizenCard::REVIEW_MESSAGE);
                }
            },
        ];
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
            'contact_consent_whatsapp.required' => 'Responde à pergunta do WhatsApp para continuar.',
            'name.required' => 'O nome é obrigatório.',
            'name.max' => 'O nome não pode ter mais de 255 caracteres.',
            'taxpayer_number.required' => 'O número de contribuinte é obrigatório.',
            'taxpayer_number.regex' => $this->boolean('taxpayer_number_is_foreign')
                ? 'O NIF estrangeiro deve ser alfanumérico.'
                : ($this->routeIs('proposal.policyholder-post', 'proposal.insurance.holder-post') && $this->input('entity_type') === 'company'
                    ? 'O NIF de empresa deve começar por 5, 6, 7, 8 ou 9 e ter 9 dígitos.'
                    : 'O NIF de pessoa singular deve começar por 1, 2 ou 3 e ter 9 dígitos.'),
            'entity_type.required' => 'Indique o tipo de tomador (Pessoa Singular ou Empresa).',
            'entity_type.in' => 'O tipo de tomador selecionado é inválido.',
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
