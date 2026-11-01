<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\PropertyRequiredDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-1502 — o Certificado Energético entregue num processo de Imobiliário
 * conta para a casa na Gestão de Imóveis. Os documentos do processo ficam no
 * processo (real_estate_process_id), nunca com house_id.
 */
class HouseEnergyCertificateProcessTest extends TestCase
{
    use MakesRealEstateProcesses, RefreshDatabase;

    public function test_the_certificate_delivered_in_the_process_counts_and_another_slot_does_not(): void
    {
        $this->seedRealEstateWorld();
        $consultant = $this->userWithRole('Consultant');
        $process = $this->makeProcess($consultant);
        $house = $process->house;

        $certificate = PropertyRequiredDocument::all()->first(
            fn ($d) => PropertyRequiredDocument::titleKey($d->title) === PropertyRequiredDocument::titleKey('Certificado Energético')
        );
        $other = PropertyRequiredDocument::all()->first(fn ($d) => $d->id !== $certificate?->id);
        $this->assertNotNull($certificate, 'Premissa: a checklist semeada tem o Certificado Energético.');

        $deliver = fn (PropertyRequiredDocument $slot) => Document::create([
            'name' => 'ficheiro.pdf', 'path' => 'x/'.$slot->id.'.pdf', 'size' => 1, 'url' => null, 'is_public' => false,
            'real_estate_process_id' => $process->id, 'property_required_document_id' => $slot->id,
            'created_by' => $consultant->id,
        ]);

        $deliver($other);
        $this->assertFalse($house->fresh()->hasEnergyCertificate());

        $deliver($certificate);
        $this->assertTrue($house->fresh()->hasEnergyCertificate());
        $this->assertTrue($house->fresh()->mayBePublished());
    }
}
