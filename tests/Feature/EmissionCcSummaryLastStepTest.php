<?php

namespace Tests\Feature;

use App\Http\Controllers\CCDocumentController;
use App\Support\EmissionCitizenCard;
use App\Support\WizardTempUpload;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LF-1934 (3) — validação do Francisco (18/11, GC 5112): o CC carregado no
 * último passo da emissão, de volta ao passo do 1.º titular, aparecia como
 * «Cartão de Cidadão ainda não carregado (pode carregá-lo no último passo).».
 * O resumo do passo só via os ficheiros do próprio passo do CC (cc_first).
 */
class EmissionCcSummaryLastStepTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config([
            'services.citizen_card.enabled' => true,
            'services.citizen_card.legal_approved' => true,
            'services.citizen_card.provider_approved' => true,
            'services.citizen_card.emission_enabled' => true,
            'services.mida.azure.endpoint' => 'https://synthetic.invalid',
            'services.mida.azure.api_key' => 'synthetic-not-a-secret',
            'services.mida.azure.deployment' => 'synthetic',
        ]);
        $this->assertTrue(EmissionCitizenCard::enabled(), 'fixture: the CC step is on');
    }

    private function upload(string $type, int $index, string $doc, string $side, bool $onDisk = true): array
    {
        $path = WizardTempUpload::CC_DIRECTORY."{$type}-{$index}-{$doc}-{$side}.png";
        if ($onDisk) {
            Storage::disk('local')->put($path, 'png');
        }

        // As the upload records it (CCDocumentController::upload): the step and who sat there.
        $step = $index === 0 ? 'proposal.first-holder' : 'proposal.second-holder';

        return ["{$type}_{$index}_{$doc}_{$side}" => ['temp_path' => $path, 'original_name' => "{$doc}-{$side}-{$index}.png",
            'size' => 3, 'titular_type' => $type, 'titular_index' => $index, 'document_type' => $doc, 'side' => $side,
            'titular_step' => $step, 'titular_holder' => CCDocumentController::fundingHolderFields(self::HOLDERS[$step]),
            'titular_fingerprint' => CCDocumentController::fundingTitularToken($step, self::HOLDERS[$step])]];
    }

    private const HOLDERS = [
        'proposal.first-holder' => ['name' => 'Titular Um', 'birth_date' => '1980-01-01', 'email' => 'um@example.invalid'],
        'proposal.second-holder' => ['name' => 'Titular Dois', 'birth_date' => '1982-02-02', 'email' => 'dois@example.invalid'],
    ];

    private function funding(array $ccDocuments): array
    {
        return ['steps' => [
            'proposal.business-sector' => ['business_sector' => 2],
            ...self::HOLDERS,
        ], 'cc_documents' => $ccDocuments];
    }

    public function test_the_card_uploaded_in_the_last_step_shows_on_the_first_holder_step(): void
    {
        $proposal = $this->funding($this->upload('account_holder', 0, 'cc', 'front') + $this->upload('account_holder', 0, 'cc', 'back'));

        $files = EmissionCitizenCard::props('proposal.first-holder', $proposal)['files'];

        $this->assertSame('cc-front-0.png', $files['front']['name']);
        $this->assertSame('cc-back-0.png', $files['back']['name']);
    }

    public function test_only_this_persons_card_and_only_a_citizen_card_on_disk(): void
    {
        $proposal = $this->funding(
            $this->upload('account_holder', 1, 'cc', 'front')          // the second holder's
            + $this->upload('account_holder', 0, 'passport', 'single')  // not a CC
            + $this->upload('account_holder', 0, 'cc', 'back', onDisk: false), // file gone
        );

        $this->assertSame(['front' => null, 'back' => null], EmissionCitizenCard::props('proposal.first-holder', $proposal)['files']);
        $this->assertSame('cc-front-1.png', EmissionCitizenCard::props('proposal.second-holder', $proposal)['files']['front']['name']);
    }

    /** a2 t3z LOW-1: the file follows the person, not the slot. */
    public function test_another_person_in_the_step_does_not_get_the_file_name(): void
    {
        $proposal = $this->funding($this->upload('account_holder', 0, 'cc', 'front') + $this->upload('account_holder', 0, 'cc', 'back'));
        $proposal['steps']['proposal.first-holder'] = ['name' => 'Outra Pessoa', 'birth_date' => '1990-09-09', 'email' => 'outra@example.invalid'];

        $this->assertSame(['front' => null, 'back' => null], EmissionCitizenCard::props('proposal.first-holder', $proposal)['files']);
    }

    public function test_a_file_waiting_for_confirmation_is_not_counted_yet(): void
    {
        $docs = $this->upload('account_holder', 0, 'cc', 'front');
        $docs['account_holder_0_cc_front']['unconfirmed'] = true;

        $this->assertNull(EmissionCitizenCard::props('proposal.first-holder', $this->funding($docs))['files']['front']);
    }

    public function test_a_file_read_in_the_cc_step_still_wins(): void
    {
        $proposal = $this->funding($this->upload('account_holder', 0, 'cc', 'front'));
        Storage::disk('local')->put($path = WizardTempUpload::CC_DIRECTORY.'first-step.png', 'png');
        $proposal['cc_first']['proposal.first-holder']['front'] = ['temp_path' => $path, 'original_name' => 'lido-no-passo.png', 'size' => 3];

        $this->assertSame('lido-no-passo.png', EmissionCitizenCard::props('proposal.first-holder', $proposal)['files']['front']['name']);
    }
}
