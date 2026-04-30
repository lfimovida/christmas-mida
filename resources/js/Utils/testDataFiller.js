/**
 * Utility functions for filling forms with test data in localhost environment
 */

/**
 * Check if the application is running on localhost
 * @returns {boolean} True if running on localhost, false otherwise
 */
export function isLocalhost() {
    if (typeof window === 'undefined') {
        return false;
    }
    
    const hostname = window.location.hostname;
    return hostname === 'localhost' || hostname === '127.0.0.1' || hostname === '::1';
}

/**
 * Generate test data for different form types
 * @param {string} formType - The type of form to fill
 * @param {object} options - Additional options (e.g., available options from props)
 * @returns {object} Object with test data for the form
 */
export function getTestDataForForm(formType, options = {}) {
    const testData = {};

    switch (formType) {
        case 'businessSector':
            // Select first business sector and first creator if available
            if (options.sectors && options.sectors.length > 0) {
                testData.business_sector = options.sectors[0].id.toString();
            }
            if (options.users && options.users.length > 0) {
                testData.creator_id = options.users[0].id;
            }
            break;

        case 'firstHolder':
            testData.name = 'João Silva';
            testData.birth_date = '1990-05-15';
            testData.email = 'joao.silva@teste.pt';
            testData.phone_number = '912345678';
            testData.requested_capital = '50000';
            testData.add_next_holder = true;
            break;

        case 'secondHolder':
            testData.name = 'Maria Santos';
            testData.birth_date = '1992-08-20';
            testData.email = 'maria.santos@teste.pt';
            testData.phone_number = '923456789';
            break;

        case 'insuranceType':
            if (options.insurances && options.insurances.length > 0) {
                testData.insurance = options.insurances[0].id.toString();
            }
            break;

        case 'policyholderQuestion':
            testData.is_first_insured = true;
            break;

        case 'person':
            if (options.entityType === 'company') {
                testData.entity_type = 'company';
                testData.name = 'Empresa Exemplo Lda.';
                testData.taxpayer_number = '500000000';
                testData.email = 'geral@empresa-exemplo.pt';
                testData.phone_number = '215555555';
                testData.address = 'Av. da Liberdade, 100';
                testData.zip_code = '1250-145';
                testData.resides_in_portugal = true;
                testData.residence_country = '';
                if (options.allowMoreInsuredPersons) {
                    testData.add_new_insured_person = false;
                }
                break;
            }
            testData.entity_type = 'singular';
            testData.name = 'Carlos Ferreira';
            testData.taxpayer_number = '123456789';
            testData.identity_document_type = 'cc';
            testData.citizen_card = '12345678';
            testData.citizen_card_expiration = '2030-12-31';
            testData.birth_date = '1985-03-10';
            testData.place_of_birth = 'Lisboa';
            testData.citizenship = 'Portuguesa';
            if (options.genders && options.genders.length > 0) {
                // SingleSelectionInput with eloquent=true expects the id value
                const firstGender = options.genders[0];
                testData.gender = firstGender.id || firstGender;
            }
            testData.email = 'carlos.ferreira@teste.pt';
            testData.phone_number = '934567890';
            testData.address = 'Rua da Liberdade, 123';
            testData.zip_code = '4000-123';
            testData.marital_status = 'Casado';
            testData.profession = 'Engenheiro';
            testData.weight = '75';
            testData.height = '175';
            testData.health_issues = 'Nenhum problema de saúde conhecido';
            testData.resides_in_portugal = true;
            testData.residence_country = '';
            if (options.allowMoreInsuredPersons) {
                testData.add_new_insured_person = false;
            }
            break;

        case 'healthHospitalizationStep1':
            testData.iban = 'PT50000101234567890123456';
            if (options.payment_splittings && options.payment_splittings.length > 0) {
                const firstSplitting = options.payment_splittings[0];
                testData.payment_splitting = firstSplitting.id ? parseInt(firstSplitting.id) : (typeof firstSplitting === 'number' ? firstSplitting : parseInt(firstSplitting));
            }
            if (options.coverages_plans && options.coverages_plans.length > 0) {
                const firstPlan = options.coverages_plans[0];
                testData.coverages_plan = firstPlan.id ? parseInt(firstPlan.id) : (typeof firstPlan === 'number' ? firstPlan : parseInt(firstPlan));
            }
            break;

        case 'healthHospitalizationStep2':
            if (options.coverages && options.coverages.length > 0) {
                const firstCoverage = options.coverages[0];
                const coverageId = firstCoverage.id ? firstCoverage.id : firstCoverage;
                testData.selected_coverages = [String(coverageId)];
            }
            testData.notes = 'Notas de teste para o seguro de saúde';
            break;

        case 'homeLifeInsuranceStep1':
            if (options.insurance_types && options.insurance_types.length > 0) {
                // SingleSelectionInput with eloquent expects the id value
                const firstType = options.insurance_types[0];
                testData.type = firstType.id ? parseInt(firstType.id) : (typeof firstType === 'number' ? firstType : parseInt(firstType));
            }
            testData.loan_deadline = '2040-12-31';
            if (options.payment_splittings && options.payment_splittings.length > 0) {
                // SingleSelectionInput with eloquent expects the id value, and validation requires integer
                const firstSplitting = options.payment_splittings[0];
                testData.payment_splitting = firstSplitting.id ? parseInt(firstSplitting.id) : (typeof firstSplitting === 'number' ? firstSplitting : parseInt(firstSplitting));
            }
            testData.credit_amount = '150000';
            testData.creditor_bank = 'Banco de Teste';
            testData.credits_number = '123456';
            testData.policies_number = '789012';
            testData.iban = 'PT50000101234567890123456';
            if (options.coverages && options.coverages.length > 0) {
                // MultipleSelectionInput works with strings internally, but validation requires integers
                // Laravel will convert string numbers to integers automatically
                const firstCoverage = options.coverages[0];
                const coverageId = firstCoverage.id ? firstCoverage.id : firstCoverage;
                // Send as string to match component's internal format, Laravel will convert
                testData.selected_coverages = [String(coverageId)];
            }
            testData.notes = 'Notas de teste para seguro de vida habitação';
            break;

        case 'personalAccidentsInsuranceStep1':
            testData.iban = 'PT50000101234567890123456';
            if (options.payment_splittings && options.payment_splittings.length > 0) {
                const firstSplitting = options.payment_splittings[0];
                testData.payment_splitting = firstSplitting.id ? parseInt(firstSplitting.id) : (typeof firstSplitting === 'number' ? firstSplitting : parseInt(firstSplitting));
            }
            if (options.risks && options.risks.length > 0) {
                const firstRisk = options.risks[0];
                testData.risk = firstRisk.id ? parseInt(firstRisk.id) : (typeof firstRisk === 'number' ? firstRisk : parseInt(firstRisk));
            }
            if (options.coverages && options.coverages.length > 0) {
                const firstCoverage = options.coverages[0];
                const coverageId = firstCoverage.id ? firstCoverage.id : firstCoverage;
                testData.selected_coverages = [String(coverageId)];
            }
            if (options.coverages_plans && options.coverages_plans.length > 0) {
                const firstPlan = options.coverages_plans[0];
                testData.coverages_plan = firstPlan.id ? parseInt(firstPlan.id) : (typeof firstPlan === 'number' ? firstPlan : parseInt(firstPlan));
            }
            testData.notes = 'Notas de teste para seguro de acidentes pessoais';
            break;

        case 'fullLifeInsuranceStep1':
            testData.insured_amount = '100000';
            testData.iban = 'PT50000101234567890123456';
            if (options.payment_splittings && options.payment_splittings.length > 0) {
                const firstSplitting = options.payment_splittings[0];
                testData.payment_splitting = firstSplitting.id ? parseInt(firstSplitting.id) : (typeof firstSplitting === 'number' ? firstSplitting : parseInt(firstSplitting));
            }
            if (options.coverages && options.coverages.length > 0) {
                const firstCoverage = options.coverages[0];
                const coverageId = firstCoverage.id ? firstCoverage.id : firstCoverage;
                testData.selected_coverages = [String(coverageId)];
            }
            testData.notes = 'Notas de teste para seguro de vida pleno';
            break;

        default:
            console.warn(`Unknown form type: ${formType}`);
    }

    return testData;
}

/**
 * Fill a form with test data using the setData function
 * @param {function} setData - The setData function from useForm hook
 * @param {string} formType - The type of form to fill
 * @param {object} options - Additional options (e.g., available options from props)
 * @param {object} currentData - Optional current form data to merge with
 */
export function fillFormWithTestData(setData, formType, options = {}, currentData = {}) {
    const testData = getTestDataForForm(formType, options);
    
    // Set all fields at once by passing an object to setData
    // This ensures all updates happen in a single batch without intermediate re-renders
    // Merge with current data to preserve any existing values
    setData({
        ...currentData,
        ...testData
    });
}

