<?php

namespace Tests\Feature;

use App\Models\PostTrainingFormSubmission;
use App\Models\PostTrainingNote;
use App\Models\PostTrainingQuestionSetVersion;
use App\Models\User;
use Database\Seeders\AcompanhamentoQuestionSetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100921 — the «Acompanhamento pós-formação» list (page and JSON) loaded the
 * trainee, the person who filled the form and each note author as whole User
 * rows. User::$hidden leaves IBAN, NIF, CC and birth date out on purpose, so a
 * TeamDirector viewer got them for his subordinates and for the Academy
 * Director / CEO who filled the form or wrote the notes.
 *
 * The test plants unique values in every PII column of the three people and
 * looks for them ANYWHERE in the response, so a new relation or a renamed key
 * cannot hide a leak.
 */
class PostTrainingFollowupUserShapeTest extends TestCase
{
    use RefreshDatabase;

    private User $director;   // TeamDirector: a viewer of his subordinates
    private User $consultant; // the trainee
    private User $academy;    // AcademyDirector: filled the form, wrote a note

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        foreach (['AcademyDirector', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'CEO', 'SuperAdmin', 'Coordinator', 'NorthCoordinator', 'SouthCoordinator'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->director = $this->person('TeamDirector', 'td');
        $this->academy = $this->person('AcademyDirector', 'ad');
        $this->consultant = $this->person('Consultant', 'co', ['supervisor_id' => $this->director->id]);

        (new AcompanhamentoQuestionSetSeeder())->run();
        $version = PostTrainingQuestionSetVersion::where('is_active', true)->firstOrFail();

        $submission = PostTrainingFormSubmission::create([
            'question_set_version_id' => $version->id,
            'user_id' => $this->consultant->id,
            'filled_by' => $this->academy->id,
            'sent_by' => $this->academy->id,
            'sent_at' => now()->subDays(2),
            'submitted_at' => now()->subDay(),
            'status' => 'submitted',
            'atendeu' => true,
            'consultor_nome' => $this->consultant->name,
        ]);
        PostTrainingNote::create(['submission_id' => $submission->id, 'user_id' => $this->academy->id, 'note' => 'Nota']);
    }

    private function person(string $role, string $tag, array $extra = []): User
    {
        $u = User::factory()->create(array_merge([
            'iban' => "PT50IBAN{$tag}0000000000000",
            'taxpayer_number' => "NIF{$tag}9876",
            'phone_number' => "PHONE{$tag}555",
            'birth_date' => '1971-03-0' . (strlen($tag) % 9 + 1),
        ], $extra));
        $u->forceFill([
            'citizen_card' => "CC{$tag}112233",
            'citizen_card_expiration' => "CCEXP{$tag}",
            'morada' => "MORADA {$tag} Rua Secreta",
        ]);
        foreach (['citizen_card', 'citizen_card_expiration', 'morada'] as $col) {
            if (! \Schema::hasColumn('users', $col)) {
                $u->offsetUnset($col);
            }
        }
        $u->save();
        $u->assignRole($role);

        return $u->fresh();
    }

    /** @return string[] the planted values of the three people */
    private function planted(): array
    {
        $values = [];
        foreach (['co', 'ad', 'td'] as $tag) {
            array_push($values, "PT50IBAN{$tag}", "NIF{$tag}9876", "PHONE{$tag}555", "CC{$tag}112233", "CCEXP{$tag}", "MORADA {$tag}");
        }

        return $values;
    }

    private function assertNoPii(string $body, string $what): void
    {
        foreach ($this->planted() as $value) {
            $this->assertStringNotContainsString($value, $body, "{$what} carries {$value}");
        }
        $this->assertStringNotContainsString('"birth_date"', $body, "{$what} carries a birth_date key");
    }

    private function pageProps(User $viewer): array
    {
        $page = $this->actingAs($viewer)->get(route('post-training-followup.index', ['tab' => 'submissions']))
            ->assertOk()->viewData('page');

        return json_decode(json_encode($page['props']), true);
    }

    public function test_the_viewer_list_sends_names_only(): void
    {
        $props = $this->pageProps($this->director);

        $rows = $props['submissions']['data'];
        $this->assertCount(1, $rows, 'the TeamDirector sees his subordinate');
        $this->assertSame($this->consultant->name, $rows[0]['user']['name']);
        $this->assertSame($this->consultant->email, $rows[0]['user']['email']);
        $this->assertSame($this->academy->name, $rows[0]['filled_by']['name']);
        $this->assertSame($this->academy->name, $rows[0]['notes'][0]['user']['name']);

        $this->assertNoPii(json_encode($props['submissions']), 'viewer submissions');
    }

    public function test_the_admin_list_and_json_send_names_only(): void
    {
        $props = $this->pageProps($this->academy);
        $this->assertCount(1, $props['submissions']['data']);
        $this->assertNoPii(json_encode($props['submissions']), 'admin submissions');

        $json = $this->actingAs($this->academy)->getJson(route('post-training-followup.submissions.list'))->assertOk();
        $this->assertStringContainsString($this->consultant->name, $json->getContent());
        $this->assertNoPii($json->getContent(), 'submissions JSON');
    }
}
