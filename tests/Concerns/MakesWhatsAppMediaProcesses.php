<?php

namespace Tests\Concerns;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppMediaService;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

/**
 * Fixtures dos testes dos ficheiros WhatsApp (LF-100371): processo com titular,
 * webhook assinado, e uma Meta falsa (Http::fake) que serve a informação do
 * ficheiro e os bytes. Nenhum teste fala com a Meta a sério.
 */
trait MakesWhatsAppMediaProcesses
{
    protected const WA_SECRET = 'segredo-de-app-media';

    /** Bytes mínimos com a assinatura certa de cada tipo. */
    protected const JPEG_BYTES = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01fotografia-do-cliente\xFF\xD9";
    protected const PNG_BYTES = "\x89PNG\r\n\x1A\n\x00\x00\x00\rIHDRpng-do-cliente";
    protected const PDF_BYTES = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
    protected const OGG_BYTES = "OggS\x00\x02voz-do-cliente";

    /** @var array<string, array{info: mixed, bytes: mixed}> */
    protected array $metaMedia = [];

    /** Chamado quando a Meta falsa recebe um upload (para simular corridas). */
    protected ?\Closure $onMetaUpload = null;

    protected function setUpWhatsAppMedia(): void
    {
        GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );
        config([
            'services.whatsapp.app_secret'      => self::WA_SECRET,
            'services.whatsapp.token'           => 'token-de-teste',
            'services.whatsapp.phone_number_id' => '111222333',
            'services.whatsapp.api_version'     => 'v21.0',
        ]);

        $this->seed(RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        Storage::fake('private');
        $this->fakeMeta();
    }

    /**
     * Uma Meta falsa. `metaMedia[id]` diz o que o GET /{id} devolve (array →
     * JSON 200; int → só esse código) e o que o URL de descarga devolve
     * (string → bytes 200; int → só esse código; Closure → chamada a cada vez).
     */
    protected function fakeMeta(): void
    {
        $sent = 0;
        Http::fake(function ($request) use (&$sent) {
            $url = $request->url();

            if (preg_match('#graph\.facebook\.com/v21\.0/(\d+)$#', $url, $m) && $request->method() === 'GET') {
                $spec = $this->metaMedia[$m[1]]['info'] ?? 404;
                if ($spec instanceof \Closure) {
                    $spec = $spec();
                }

                return is_int($spec) ? Http::response(['error' => ['code' => 100]], $spec) : Http::response($spec, 200);
            }

            if (str_contains($url, 'lookaside.fbsbx.com') || str_contains($url, 'evil.example')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                $spec = $this->metaMedia[$q['mid'] ?? '']['bytes'] ?? 404;
                if ($spec instanceof \Closure) {
                    $spec = $spec();
                }

                return is_int($spec) ? Http::response('', $spec) : Http::response($spec, 200);
            }

            if (str_ends_with($url, '/111222333/media')) {
                if ($this->onMetaUpload instanceof \Closure) {
                    ($this->onMetaUpload)();
                }

                return Http::response(['id' => '990000000001'], 200);
            }

            if (str_ends_with($url, '/111222333/messages')) {
                $sent++;

                return Http::response(['messages' => [['id' => 'wamid.OUT' . $sent]]], 200);
            }

            return Http::response('não falsificado: ' . $url, 599);
        });
    }

    /** Regista um ficheiro na Meta falsa. */
    protected function metaHas(string $mediaId, string $bytes, string $mime, array $overrides = []): void
    {
        $this->metaMedia[$mediaId] = [
            'info' => array_merge([
                'url'       => "https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid={$mediaId}&ext=1&hash=abc",
                'mime_type' => $mime,
                'sha256'    => hash('sha256', $bytes),
                'file_size' => strlen($bytes),
                'id'        => $mediaId,
                'messaging_product' => 'whatsapp',
            ], $overrides),
            'bytes' => $bytes,
        ];
    }

    protected function makeWaStatus(): ProposalStatus
    {
        $s = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $s) {
            $s = new ProposalStatus();
            $s->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        }

        return $s;
    }

    protected function makeWaUser(string $role, array $attrs = []): User
    {
        $u = User::factory()->create($attrs);
        $u->assignRole($role);

        return $u;
    }

    /** @return array{0: Proposal, 1: AccountHolder, 2: User} */
    protected function makeWaProcess(?User $creator = null, string $phone = '912345678', string $financingType = 'Nova Aquisição', string $number = '9001'): array
    {
        $creator ??= $this->makeWaUser('CreditManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $this->makeWaStatus()->id,
            'creator_id' => $creator->id, 'stage' => 'Documentos requisitados',
            'priority' => 'media', 'number' => $number,
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => $financingType, 'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Joana Martins',
            'email' => 'joana@teste.pt', 'phone_number' => $phone,
            'nif' => '245678913', 'whatsapp_opt_in' => true, 'first_holder' => true,
        ]);
        $holder->save();

        return [$proposal->fresh(), $holder, $creator];
    }

    /** Uma mensagem de cliente com anexo, como a Meta a entrega. */
    protected function mediaMessage(string $wamid, string $from, string $type, string $mediaId, string $mime, ?string $filename = null, ?string $caption = null): array
    {
        $media = ['id' => $mediaId, 'mime_type' => $mime, 'sha256' => 'x'];
        if ($filename !== null) {
            $media['filename'] = $filename;
        }
        if ($caption !== null) {
            $media['caption'] = $caption;
        }

        return ['id' => $wamid, 'from' => $from, 'timestamp' => (string) now()->timestamp, 'type' => $type, $type => $media];
    }

    protected function deliverWa(array $message)
    {
        $payload = json_encode(['entry' => [['changes' => [['value' => ['messages' => [$message]]]]]]]);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'HTTP_X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $payload, self::WA_SECRET),
            'CONTENT_TYPE'             => 'application/json',
        ], $payload)->assertOk();
    }

    /** Uma mensagem já guardada, com o ficheiro no disco (falso) privado. */
    protected function storedMedia(Proposal $proposal, AccountHolder $holder, string $bytes, string $mime, string $type = 'image', ?string $name = null): WhatsAppMessage
    {
        $path = WhatsAppMediaService::DIRECTORY . '/' . $proposal->id . '/' . uniqid('f', true) . '.' . WhatsAppMediaService::extensionFor($mime);
        Storage::disk('private')->put($path, $bytes);

        return WhatsAppMessage::create([
            'direction' => 'inbound', 'wa_message_id' => 'wamid.' . uniqid(),
            'phone' => '+351912345678', 'body' => null, 'status' => 'received',
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'media_type' => $type, 'media_id' => (string) random_int(100000, 999999),
            'media_status' => WhatsAppMediaService::STATUS_STORED, 'media_path' => $path,
            'media_mime' => $mime, 'media_size' => strlen($bytes), 'media_original_name' => $name,
            'media_sha256' => hash('sha256', $bytes),
        ]);
    }
}
