<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyEmailHistory;
use App\Models\AcademyTrainee;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100423 — a ficha do candidato (Academia → Candidatos → ver) carregava o
 * utilizador do formando, o referenciador, o dono e quem enviou os emails como
 * registos User inteiros: IBAN, NIF, telefone e data de nascimento de quatro
 * pessoas iam nas props. A página só lê o nome do referenciador e se já há
 * registo de formando.
 *
 * Os valores sensíveis são únicos por pessoa e procurados no JSON inteiro das
 * props (fora de `auth`): uma relação que volte a vir inteira fica vermelha.
 */
class AcademyCandidateShowPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private const SECRETS = [
        'iban' => 'PT50003506517777666655554',
        'taxpayer_number' => '276543218',
        'phone_number' => '936543210',
    ];

    private const BIRTH_DATE = '1987-11-23';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['AcademyDirector', 'CEO', 'SuperAdmin', 'TeamDirector', 'Trainee', 'Agent', 'Coordinator'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    /** Utilizador com IBAN, NIF, telefone (com sufixo único) e data de nascimento. */
    private function personWithData(string $role, string $name, string $suffix): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole($role);
        $user->forceFill([
            'iban' => self::SECRETS['iban'].$suffix,
            'taxpayer_number' => self::SECRETS['taxpayer_number'].$suffix,
            'phone_number' => self::SECRETS['phone_number'].$suffix,
            'birth_date' => self::BIRTH_DATE,
        ])->save();

        return $user;
    }

    public static function viewerRoles(): array
    {
        return [
            'AcademyDirector' => ['AcademyDirector'],
            'CEO' => ['CEO'],
            'SuperAdmin' => ['SuperAdmin'],
            // Escalão de diretores: o Diretor de Equipa dono do candidato (policy view).
            'TeamDirector dono' => ['owner'],
        ];
    }

    /** @dataProvider viewerRoles */
    public function test_candidate_page_sends_no_personal_data_of_related_users(string $role): void
    {
        $traineeUser = $this->personWithData('Trainee', 'Tiago Formando', 'f');
        $referrer = $this->personWithData('Agent', 'Rita Referenciadora', 'r');
        $owner = $this->personWithData('TeamDirector', 'Diogo Dono', 'o');
        $sender = $this->personWithData('AcademyDirector', 'Sara Remetente', 's');

        $candidate = AcademyCandidate::create([
            'nome_completo' => 'Tiago Formando',
            'email' => $traineeUser->email,
            'contacto' => '910000000',
            'status' => 'registered',
            'referrer_id' => $referrer->id,
            'owner_id' => $owner->id,
        ]);
        $trainee = AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $traineeUser->id,
            'status' => 'registered',
            'registration_date' => now()->toDateString(),
        ]);
        AcademyEmailHistory::create([
            'candidate_id' => $candidate->id,
            'email_type' => 'welcome',
            'sent_at' => now(),
            'sent_by' => $sender->id,
        ]);

        $viewer = $role === 'owner' ? $owner : $this->userWithRole($role);

        $props = $this->actingAs($viewer)
            ->get(route('academy.candidates.show', $candidate->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Academy/Candidates/Show'))
            ->viewData('page')['props'];

        // Âncoras positivas: o que Show.jsx lê continua a chegar.
        $this->assertSame('Rita Referenciadora', $props['candidate']['referrer']['name']);
        $this->assertSame($trainee->id, $props['candidate']['trainee']['id']);

        // Só as colunas necessárias em cada relação carregada.
        $this->assertSame(['id', 'name'], array_keys($props['candidate']['referrer']));
        $this->assertArrayNotHasKey('user', $props['candidate']['trainee']);
        $this->assertArrayNotHasKey('owner', $props['candidate']);
        $this->assertArrayNotHasKey('email_history', $props['candidate']);

        // Nenhum dado pessoal das quatro pessoas, em nenhuma chave. `auth.user`
        // é quem está a ver (HandleInertiaRequests): não é dado de terceiros.
        $json = json_encode(array_diff_key($props, ['auth' => true]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // O dono, quando é ele a ver, só aparece em `auth` (fora do JSON).
        foreach (['f', 'r', 'o', 's'] as $suffix) {
            foreach (self::SECRETS as $field => $value) {
                $this->assertStringNotContainsString($value.$suffix, $json, "{$field} ({$suffix}) saiu nas props");
            }
        }
        $this->assertStringNotContainsString(self::BIRTH_DATE, $json, 'data de nascimento saiu nas props');
    }

    /**
     * LF-100436 — a lista de documentos só vai para quem a policy deixa ver os
     * documentos (viewDocuments), e só com as colunas que a ficha lê. Um
     * Coordenador lê a ficha de qualquer candidato (view), mas os documentos só
     * dos da sua estrutura.
     */
    public function test_document_list_goes_only_to_who_may_see_the_documents(): void
    {
        $owner = $this->personWithData('TeamDirector', 'Diogo Dono', 'o');
        $candidate = AcademyCandidate::create([
            'nome_completo' => 'Carolina Candidata',
            'email' => 'candidata.docs@invalid.example',
            'contacto' => '910000000',
            'status' => 'pending',
            'owner_id' => $owner->id,
        ]);
        $doc = Document::forceCreate([
            'candidate_id' => $candidate->id,
            'document_type' => 'cc',
            'name' => 'cc-carolina-LF100436.pdf',
            'path' => 'candidates/secreto-LF100436/cc.pdf',
            'url' => 'https://invalid.example/secreto-LF100436/cc.pdf',
            'size' => 1234,
        ]);

        // Âncora positiva: a Diretora da Academia recebe o documento, só com o
        // que a ficha lê (id, tipo, nome).
        $props = $this->actingAs($this->userWithRole('AcademyDirector'))
            ->get(route('academy.candidates.show', $candidate->id))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertTrue($props['canViewDocuments']);
        $this->assertSame([[
            'id' => $doc->id,
            'candidate_id' => $candidate->id,
            'document_type' => 'cc',
            'name' => 'cc-carolina-LF100436.pdf',
        ]], $props['candidate']['documents']);
        $this->assertStringNotContainsString('secreto-LF100436', json_encode($props));

        // O Coordenador lê a ficha, mas o candidato não é da sua estrutura: sem documentos.
        $props = $this->actingAs($this->userWithRole('Coordinator'))
            ->get(route('academy.candidates.show', $candidate->id))
            ->assertOk()
            ->viewData('page')['props'];
        $this->assertSame('Carolina Candidata', $props['candidate']['nome_completo']);
        $this->assertFalse($props['canViewDocuments']);
        $this->assertSame([], $props['candidate']['documents']);
        $this->assertStringNotContainsString('LF100436', json_encode($props));
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }
}
