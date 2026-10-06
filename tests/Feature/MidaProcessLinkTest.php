<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\MidaConversation;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100199 — a Mida guarda a pergunta e a resposta, e a resposta repete o que a
 * ferramenta leu do processo (as notas, que são texto sobre o cliente). Nada
 * ligava essas mensagens ao processo, pelo que a retirada de consentimento não
 * tinha por onde as encontrar. Cada turno que lê ou escreve um processo passa a
 * ficar ligado a ele em `mida_message_proposals`.
 */
class MidaProcessLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('CEO', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    public function test_a_turn_that_reads_a_process_is_linked_to_it(): void
    {
        $user = User::factory()->create();
        $user->assignRole('CEO');
        $proposal = $this->makeProcess();
        $other = $this->makeProcess();

        $this->fakeProvider([
            $this->toolCall('get_process', ['id' => $proposal->id]),
            $this->finalAnswer('O processo tem a nota: a Joana está desempregada.'),
        ]);

        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $assistant = app(MidaChatService::class)->send($conversation, $user, 'O que se passa no processo?');

        $question = $conversation->messages()->where('role', 'user')->first();

        $links = DB::table('mida_message_proposals')->orderBy('mida_message_id')->get(['mida_message_id', 'proposal_id']);
        $this->assertEquals(
            [
                (object) ['mida_message_id' => $question->id, 'proposal_id' => $proposal->id],
                (object) ['mida_message_id' => $assistant->id, 'proposal_id' => $proposal->id],
            ],
            $links->all(),
        );
        $this->assertFalse(DB::table('mida_message_proposals')->where('proposal_id', $other->id)->exists());
    }

    public function test_document_review_links_both_messages_to_the_process(): void
    {
        $user = User::factory()->create();
        $user->assignRole('CEO');
        $proposal = $this->makeProcess();
        $this->fakeProvider([
            $this->toolCall('get_process_documents_status', ['process_id' => $proposal->id]),
            $this->finalAnswer('Consultei os estados documentais da plataforma.'),
        ]);
        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Revisão documental']);
        app(MidaChatService::class)->send($conversation, $user, 'Revê os documentos deste processo.');

        $this->assertSame(2, DB::table('mida_message_proposals')->where('proposal_id', $proposal->id)->count());
    }

    public function test_the_process_argument_of_a_write_tool_links_the_turn_too(): void
    {
        $user = User::factory()->create();
        $user->assignRole('CEO');
        $proposal = $this->makeProcess();

        $this->fakeProvider([
            $this->toolCall('add_process_note', ['process_id' => $proposal->id, 'note' => 'Joana pediu para ligar amanhã', 'dry_run' => true]),
            $this->finalAnswer('Confirma que quer adicionar a nota?'),
        ]);

        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        app(MidaChatService::class)->send($conversation, $user, 'Adiciona uma nota');

        $this->assertSame(2, DB::table('mida_message_proposals')->where('proposal_id', $proposal->id)->count());
    }

    /** Uma ferramenta que falhou (processo inexistente ou fora do âmbito) não leu nada. */
    public function test_a_failed_lookup_links_nothing(): void
    {
        $user = User::factory()->create();
        $user->assignRole('CEO');

        $this->fakeProvider([
            $this->toolCall('get_process', ['id' => 999999]),
            $this->finalAnswer('Não encontrei esse processo.'),
        ]);

        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        app(MidaChatService::class)->send($conversation, $user, 'Processo 999999?');

        $this->assertSame(0, DB::table('mida_message_proposals')->count());
    }

    /**
     * A1-M3 — o histórico da conversa volta ao modelo a cada turno, por isso um
     * "e o que achas?" sem ferramenta nenhuma continua a repetir as notas do
     * processo lido antes. Uma vez que a conversa tocou o processo, os turnos
     * seguintes ficam ligados a ele.
     */
    public function test_a_follow_up_turn_without_tools_stays_linked_to_the_process(): void
    {
        $user = User::factory()->create();
        $user->assignRole('CEO');
        $proposal = $this->makeProcess();

        $this->fakeProvider([
            $this->toolCall('get_process', ['id' => $proposal->id]),
            $this->finalAnswer('A nota diz que a cliente está desempregada.'),
            // 2.º turno: sem ferramentas, só o histórico.
            $this->finalAnswer('Acho que o banco vai pedir mais recibos — pela situação dela.'),
        ]);

        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $chat = app(MidaChatService::class);
        $chat->send($conversation, $user, 'Resume o processo');
        $followUp = $chat->send($conversation, $user, 'E o que achas?');

        $this->assertTrue(
            DB::table('mida_message_proposals')
                ->where('mida_message_id', $followUp->id)
                ->where('proposal_id', $proposal->id)
                ->exists(),
            'a resposta de seguimento repete as notas e tem de ficar ligada na mesma',
        );
        $this->assertSame(4, DB::table('mida_message_proposals')->where('proposal_id', $proposal->id)->count());
    }

    /**
     * As conversas que só falaram de LEADS não tinham ligação nenhuma e
     * escapavam inteiras à retirada — e o `list_leads` devolve nome, telefone e
     * email (achado da re-verificação de 11/09). A lead resolve-se pelo
     * `leads.proposal_id`, a mesma ligação que o expurgo usa.
     */
    public function test_a_turn_that_touches_a_lead_is_linked_to_the_lead_process(): void
    {
        $user = User::factory()->create();
        $user->assignRole('CEO');
        $proposal = $this->makeProcess();
        $lead = \App\Models\Lead::create([
            'source' => 'site_simulador', 'name' => 'Joana Martins', 'email' => 'joana@teste.pt',
            'phone' => '912345678', 'interest' => 'financiamento', 'proposal_id' => $proposal->id,
        ]);

        $this->fakeProvider([
            $this->toolCall('add_lead_note', ['lead_id' => $lead->id, 'note' => 'Ligou hoje', 'dry_run' => true]),
            $this->finalAnswer('Nota registada para a Joana Martins.'),
        ]);

        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        app(MidaChatService::class)->send($conversation, $user, 'Regista uma nota na lead');

        $this->assertSame(2, DB::table('mida_message_proposals')->where('proposal_id', $proposal->id)->count());
    }

    public function test_a_lead_listing_links_the_processes_of_the_leads_it_returned(): void
    {
        $user = User::factory()->create();
        $user->assignRole('CEO');
        $proposal = $this->makeProcess();
        $lead = \App\Models\Lead::create([
            'source' => 'site_simulador', 'name' => 'Joana Martins', 'email' => 'joana@teste.pt',
            'phone' => '912345678', 'interest' => 'financiamento', 'proposal_id' => $proposal->id,
        ]);
        // Uma lead sem processo não liga nada — não há processo a que pertença.
        \App\Models\Lead::create([
            'source' => 'manual', 'name' => 'Rui Costa', 'email' => 'rui@teste.pt',
            'interest' => 'seguro',
        ]);

        $this->fakeProvider([
            $this->toolCall('list_leads', ['limit' => 10]),
            $this->finalAnswer('Tens 2 leads: Joana Martins (912345678) e Rui Costa.'),
        ]);

        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        app(MidaChatService::class)->send($conversation, $user, 'Mostra-me as leads');

        $links = DB::table('mida_message_proposals')->pluck('proposal_id')->unique()->values()->all();
        $this->assertSame([$proposal->id], $links, 'só a lead que deu processo liga');
    }

    /**
     * As notificações vêm em bruto para a Mida, e as de processo trazem o nome e
     * o email do cliente. A listagem liga os processos das notificações que
     * devolveu (revisão do #309, 28/09); uma notificação sem processo não liga.
     */
    public function test_a_notification_listing_links_the_processes_it_returned(): void
    {
        $user = User::factory()->create();
        $user->assignRole('CEO');
        $proposal = $this->makeProcess();
        $viaPayload = $this->makeProcess();
        $now = now();
        DB::table('notifications')->insert([
            [
                'id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'App\\Notifications\\RgpdConsentExpiredNotification',
                'notifiable_type' => User::class, 'notifiable_id' => $user->id,
                'data' => json_encode(['type' => 'rgpd_consent_expired', 'data' => ['client_name' => 'Joana Martins', 'client_email' => 'joana@teste.pt'],
                    'related_model_type' => \App\Models\Proposal::class, 'related_model_id' => $proposal->id]),
                'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'App\\Notifications\\ProcessNoteAddedNotification',
                'notifiable_type' => User::class, 'notifiable_id' => $user->id,
                'data' => json_encode(['type' => 'process_note_added', 'data' => ['proposal_id' => $viaPayload->id, 'client_name' => 'Rui Costa'],
                    'related_model_type' => null, 'related_model_id' => null]),
                'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'App\\Notifications\\NewsPublishedNotification',
                'notifiable_type' => User::class, 'notifiable_id' => $user->id,
                'data' => json_encode(['type' => 'news_published', 'data' => ['title' => 'Campanha'], 'related_model_type' => 'App\\Models\\News', 'related_model_id' => 999999]),
                'created_at' => $now, 'updated_at' => $now,
            ],
        ]);

        $this->fakeProvider([
            $this->toolCall('list_notifications', ['limit' => 10]),
            $this->finalAnswer('A Joana Martins (joana@teste.pt) não confirmou o RGPD.'),
        ]);

        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        app(MidaChatService::class)->send($conversation, $user, 'Que notificações tenho?');

        $links = DB::table('mida_message_proposals')->pluck('proposal_id')->unique()->sort()->values()->all();
        $this->assertSame([$proposal->id, $viaPayload->id], $links, 'os dois processos, e não o id da notícia');
    }

    /**
     * O mapa de ligação não pode ficar para trás quando entra uma ferramenta
     * nova. Toda a ferramenta do catálogo com um parâmetro `process_id` (ou o
     * `id` do get_process) tem de estar em PROCESS_ARGUMENT — senão lê ou
     * escreve um processo sem ligar a conversa, e o expurgo não a encontra.
     */
    public function test_every_catalog_tool_that_takes_a_process_is_in_the_link_map(): void
    {
        $registry = app(\App\Services\Mida\MidaToolRegistry::class);
        $catalog = (new \ReflectionMethod($registry, 'catalog'))->invoke($registry);

        $missing = [];
        foreach ($catalog as $name => $tool) {
            $properties = $tool['def']['parameters']['properties'] ?? [];
            $properties = is_array($properties) ? $properties : [];

            if (array_key_exists('process_id', $properties)
                && ! array_key_exists($name, \App\Services\Mida\MidaToolRegistry::PROCESS_ARGUMENT)) {
                $missing[] = $name;
            }

            // O mesmo para as leads: uma ferramenta que recebe uma lead tem de
            // resolver o processo dela, senão a conversa escapa ao expurgo.
            if (array_key_exists('lead_id', $properties)
                && ! array_key_exists($name, \App\Services\Mida\MidaToolRegistry::LEAD_ARGUMENT)) {
                $missing[] = $name;
            }
        }

        $this->assertSame([], $missing, 'Ferramentas que recebem um processo e não ligam a conversa: ' . implode(', ', $missing));

        // E o contrário: o mapa não fala de ferramentas que já não existem.
        foreach (array_merge(
            array_keys(\App\Services\Mida\MidaToolRegistry::PROCESS_ARGUMENT),
            \App\Services\Mida\MidaToolRegistry::PROCESS_RESULT,
            array_keys(\App\Services\Mida\MidaToolRegistry::LEAD_ARGUMENT),
            \App\Services\Mida\MidaToolRegistry::LEAD_LIST_TOOLS
        ) as $name) {
            $this->assertArrayHasKey($name, $catalog, "O mapa de ligação cita `{$name}`, que não está no catálogo.");
        }
    }

    public function test_a_turn_with_no_tools_links_nothing(): void
    {
        $user = User::factory()->create();
        $user->assignRole('CEO');

        $this->fakeProvider([$this->finalAnswer('Olá!')]);

        $conversation = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        app(MidaChatService::class)->send($conversation, $user, 'Olá');

        $this->assertSame(0, DB::table('mida_message_proposals')->count());
    }

    /** @param array<int, array<string, mixed>> $responses */
    private function fakeProvider(array $responses): void
    {
        $this->app->instance(MidaProvider::class, new class($responses) implements MidaProvider {
            public function __construct(private array $responses)
            {
            }

            public function chat(array $messages, array $tools = []): array
            {
                return array_shift($this->responses) ?? [
                    'content' => 'fim', 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 1,
                ];
            }

            public function name(): string
            {
                return 'fake';
            }
        });
    }

    private function toolCall(string $name, array $args): array
    {
        return [
            'content'       => '',
            'tool_calls'    => [['id' => 'call_' . $name, 'name' => $name, 'arguments' => json_encode($args)]],
            'finish_reason' => 'tool_calls',
            'total_tokens'  => 10,
        ];
    }

    private function finalAnswer(string $content): array
    {
        return ['content' => $content, 'tool_calls' => [], 'finish_reason' => 'stop', 'total_tokens' => 10];
    }

    private function makeProcess(): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
        ]);
    }
}
