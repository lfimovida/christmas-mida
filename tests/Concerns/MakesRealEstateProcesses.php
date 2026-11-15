<?php

namespace Tests\Concerns;

use App\Models\House;
use App\Models\RealEstateProcess;
use App\Models\User;
use Database\Seeders\BusinessSectorSeeder;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\PropertyRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;

/**
 * Fixture comum aos testes dos Processos de Imobiliário (LF-1166): papéis,
 * sector, tipos de email e construtores de utilizador/imóvel/processo.
 */
trait MakesRealEstateProcesses
{
    protected function seedRealEstateWorld(): void
    {
        $this->withoutVite();
        $this->seed(RolesSeeder::class);
        $this->seed(BusinessSectorSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);
        // LF-100242 — a checklist de documentos do imóvel é dados, e sem ela um
        // processo nunca chega ao marketing.
        $this->seed(PropertyRequiredDocumentsSeeder::class);
    }

    protected function userWithRole(string $role, ?User $supervisor = null, array $attrs = []): User
    {
        $user = User::factory()->create($attrs + ['supervisor_id' => $supervisor?->id]);
        $user->assignRole($role);

        return $user->fresh();
    }

    protected function makeHouse(array $attrs = []): House
    {
        return House::create($attrs + [
            'listing_type' => 'buy',
            'location' => 'Rua das Flores 12, Parada de Cunhos',
            'city' => 'Vila Real',
            'district' => 'Parada de Cunhos',
            'property_type' => 'Moradia T3',
            'price' => 240000,
            'bedrooms' => 3,
            'bathrooms' => 2,
            'area' => 108,
            'status' => 'pending',
            'is_active' => false,
        ]);
    }

    protected function makeProcess(User $consultant, array $attrs = [], ?User $creator = null): RealEstateProcess
    {
        $house = $attrs['house_id'] ?? null ? House::find($attrs['house_id']) : $this->makeHouse();

        return RealEstateProcess::create($attrs + [
            'owner_name' => 'Maria Proprietária',
            'owner_email' => 'maria.proprietaria@example.test',
            'owner_phone' => '912345678',
            'stage' => 'Novo',
            'priority' => 'media',
            'house_id' => $house->id,
            'creator_id' => ($creator ?? $consultant)->id,
            'assigned_user_id' => $consultant->id,
            'supervisor_id' => $consultant->supervisor_id,
        ])->fresh();
    }

    /** Um pedido RGPD enviado e ainda por assinar (o que torna um lembrete accionável). */
    protected function sendPendingRgpd(RealEstateProcess $process): \App\Models\RealEstateRgpdConsent
    {
        return $process->rgpdConsents()->create([
            'consultant_id' => $process->assigned_user_id,
            'client_email' => $process->owner_email,
            'client_name' => $process->owner_name,
            'sent_at' => now()->subDay(),
        ]);
    }

    /** Assina o RGPD do processo directamente (para os testes do portão). */
    protected function signRgpd(RealEstateProcess $process): void
    {
        $process->rgpdConsents()->create([
            'consultant_id' => $process->assigned_user_id,
            'client_email' => $process->owner_email,
            'client_name' => $process->owner_name,
            'client_nif' => '123456789',
            'client_phone' => $process->owner_phone,
            'sent_at' => now()->subDay(),
            'signed_at' => now(),
            'signed_ip' => '127.0.0.1',
        ]);
    }

    /**
     * Um processo com o portão F2 aberto e na etapa de anúncio — o ponto de
     * partida de tudo o que a F5 faz (LF-100244).
     */
    protected function makeAdvertisedProcess(\App\Models\User $consultant, array $attrs = []): RealEstateProcess
    {
        $process = $this->makeProcess($consultant, $attrs);
        $this->signRgpd($process);
        $this->registerContract($process);
        $this->deliverEnergyCertificate($process);
        $process->house->update(['is_active' => true]);
        $process->forceFill(['stage' => 'Anúncio do Imóvel'])->save();

        return $process->fresh();
    }

    /**
     * LF-1502 — o Certificado Energético entregue na checklist do processo:
     * sem ele (ou a exceção da gestão) a casa não passa a publicada.
     */
    protected function deliverEnergyCertificate(RealEstateProcess $process): \App\Models\Document
    {
        $slot = \App\Models\PropertyRequiredDocument::all()->first(
            fn ($d) => \App\Models\PropertyRequiredDocument::titleKey($d->title) === \App\Models\PropertyRequiredDocument::titleKey(House::ENERGY_CERTIFICATE_TITLE)
        );
        if (! $slot) {
            throw new \LogicException('seedRealEstateWorld() semeia a checklist com o Certificado Energético.');
        }

        return \App\Models\Document::create([
            'name' => 'certificado-energetico.pdf', 'path' => 'x/ce-'.$process->id.'.pdf', 'size' => 1, 'url' => null,
            'is_public' => false, 'real_estate_process_id' => $process->id,
            'property_required_document_id' => $slot->id, 'created_by' => $process->assigned_user_id,
        ]);
    }

    /** Uma proposta REGISTADA (o que o consultor faz à mão). */
    protected function makeRegisteredOffer(RealEstateProcess $process, array $attrs = []): \App\Models\RealEstateOffer
    {
        return $process->offers()->create($attrs + [
            'source' => \App\Models\RealEstateOffer::SOURCE_CONSULTANT,
            'buyer_name' => 'Comprador Teste',
            'buyer_email' => 'comprador@example.test',
            'buyer_phone' => '911111111',
            'amount' => 230000,
            'asking_price_snapshot' => $process->resolvedHouse()?->price,
            'wants_our_credit' => true,
            'received_at' => now(),
            'registered_at' => now(),
            'registered_by' => $process->assigned_user_id,
        ])->fresh();
    }

    /** Regista um contrato de angariação directamente (para os testes do portão). */
    protected function registerContract(RealEstateProcess $process, string $type = 'exclusivo'): void
    {
        $doc = \App\Models\Document::create([
            'name' => 'contrato.pdf',
            'path' => 'real-estate-processes/' . $process->id . '/contract/contrato.pdf',
            'size' => 1234,
            'url' => '',
            'is_public' => false,
            'document_type' => 'listing_contract',
            'real_estate_process_id' => $process->id,
            'created_by' => $process->assigned_user_id,
        ]);

        $process->forceFill([
            'listing_contract_type' => $type,
            'listing_contract_document_id' => $doc->id,
            'listing_contract_registered_by' => $process->assigned_user_id,
            'listing_contract_registered_at' => now(),
        ])->save();
    }
}
