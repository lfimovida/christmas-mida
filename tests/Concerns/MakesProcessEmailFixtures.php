<?php

namespace Tests\Concerns;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Models\UserMailbox;
use App\Services\ProcessEmail\MailboxConnector;
use Spatie\Permission\Models\Role;
use Tests\Support\FakeMailboxConnector;

/**
 * Fixtures do email dos processos (LF-100372): gestoras, processos com um
 * titular e consentimento assinado, caixas ligadas e um servidor IMAP falso
 * (Tests\Support\FakeMailboxConnector) para o poller correr sem rede.
 * O servidor a sério (GreenMail) é usado só no ProcessEmailImapIntegrationTest.
 */
trait MakesProcessEmailFixtures
{
    protected FakeMailboxConnector $imap;

    protected function setUpProcessEmail(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant', 'OperationsDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        foreach ([
            ['funding-pending-validation', 'Pendente de Validação'],
            ['funding-rgpd-rejected', 'Recusado RGPD'],
        ] as [$slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 2])->save();
            }
        }

        config([
            'process_email.enabled'    => true,
            'process_email.domains'    => ['lfimovida.pt'],
            'process_email.poll_minutes' => 5,
        ]);

        // LF-100454 (deploy 11): por omissão só o CEO vê a caixa. Estes testes
        // são sobre a regra dos Bancos Mutuantes com os três cargos — a lista
        // é posta EXPLICITAMENTE, como o CEO a deixará quando alargar.
        $this->processEmailRoles(\App\Support\ProcessEmailAccess::ROLES);

        $this->imap = new FakeMailboxConnector();
        $this->app->instance(MailboxConnector::class, $this->imap);
    }

    /** «Quem vê a caixa de email» (Definições). */
    protected function processEmailRoles(array $roles): void
    {
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => \App\Support\ProcessEmailAccess::SETTING_KEY],
            ['value' => json_encode(array_values($roles)), 'type' => 'json']
        );
    }

    protected function staff(string $role, string $email): User
    {
        $user = User::factory()->create([
            'email'                => $email,
            'email_verified_at'    => now(),
            'can_access_insurance' => true,
        ]);
        $user->assignRole($role);

        return $user;
    }

    /**
     * Um processo de crédito com um titular e consentimento RGPD assinado.
     *
     * @return array{0: Proposal, 1: AccountHolder, 2: ProposalRgpdConsent}
     */
    protected function creditProcess(User $gc, string $number, string $holderName = 'Joana Martins', string $nif = '245678913'): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $gc->id,
            'credit_manager_id'  => $gc->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => $number,
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => $holderName,
            'email'               => strtolower(str_replace(' ', '.', $holderName)) . '@cliente.test',
            'phone_number'        => '912 345 678',
            'nif'                 => $nif,
            'first_holder'        => true,
        ])->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'  => $proposal->id,
            'client_name'  => $holderName,
            'client_email' => $holder->email,
            'client_nif'   => $nif,
            'token'        => bin2hex(random_bytes(16)),
            'sent_at'      => now()->subDay(),
            'signed_at'    => now()->subHours(2),
        ])->save();

        return [$proposal->fresh(), $holder, $consent];
    }

    protected function connectMailbox(User $user, string $password = 'Segredo123'): UserMailbox
    {
        $this->imap->account($user->email, $password);

        return UserMailbox::create([
            'user_id'      => $user->id,
            'email'        => $user->email,
            'password'     => $password,
            'status'       => UserMailbox::STATUS_ACTIVE,
            'connected_at' => now()->subHour(),
            'next_poll_at' => now()->subMinute(),
        ]);
    }

    /** Uma mensagem RFC 822 simples, com anexos opcionais [nome, tipo, bytes]. */
    protected function rawEmail(array $opts): string
    {
        $headers = [
            'From: ' . ($opts['from'] ?? 'Gestor BPI <gestor@bpi.test>'),
            'To: ' . ($opts['to'] ?? 'gc.teste@lfimovida.pt'),
            'Subject: ' . ($opts['subject'] ?? 'Sem token'),
            'Date: ' . ($opts['date'] ?? now()->format(DATE_RFC2822)),
            'Message-ID: <' . ($opts['message_id'] ?? uniqid('m', true) . '@banco.test') . '>',
            'MIME-Version: 1.0',
        ];
        if (! empty($opts['in_reply_to'])) {
            $headers[] = 'In-Reply-To: <' . $opts['in_reply_to'] . '>';
        }
        if (! empty($opts['references'])) {
            $headers[] = 'References: ' . $opts['references'];
        }

        $body = $opts['body'] ?? 'Bom dia, segue a informação.';
        $attachments = $opts['attachments'] ?? [];

        if ($attachments === []) {
            return implode("\r\n", $headers) . "\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $body . "\r\n";
        }

        $boundary = 'b' . md5(uniqid('', true));
        $raw = implode("\r\n", $headers) . "\r\nContent-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n\r\n";
        $raw .= "--{$boundary}\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n{$body}\r\n";
        foreach ($attachments as [$name, $mime, $bytes]) {
            $raw .= "--{$boundary}\r\nContent-Type: {$mime}; name=\"{$name}\"\r\nContent-Disposition: attachment; filename=\"{$name}\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($bytes)) . "\r\n";
        }

        return $raw . "--{$boundary}--\r\n";
    }

    protected function pdfBytes(string $marker = 'FINE'): string
    {
        return "%PDF-1.4\n% {$marker}\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    }
}
