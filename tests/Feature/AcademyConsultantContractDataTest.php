<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyTrainee;
use App\Models\User;
use App\Services\Academy\AcademyConsultantContractService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * LF-1509 (parte 1) — dados da minuta do contrato de consultor: candidatura
 * ganha, utilizador cobre o que falta, local e data do fecho preenchidos.
 */
class AcademyConsultantContractDataTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private int $seq = 0;

    private function trainee(array $candidate, array $user): AcademyTrainee
    {
        $n = ++$this->seq;
        $u = User::factory()->create($user + ['name' => 'Utilizador Teste', 'email' => "user-lf1509-$n@example.test"]);
        $c = AcademyCandidate::create($candidate + [
            'nome_completo' => 'Candidato Teste',
            'email' => "cand-lf1509-$n@example.test",
            'contacto' => '',
            'status' => 'registered',
        ]);
        $class = AcademyClass::create(['nome' => 'Turma A', 'tipo' => 'consultor', 'status' => 'in_progress']);

        return AcademyTrainee::create([
            'candidate_id' => $c->id,
            'user_id' => $u->id,
            'class_id' => $class->id,
            'registration_date' => now()->toDateString(),
            'status' => 'in_training',
        ])->load('candidate', 'user');
    }

    private function data(AcademyTrainee $t): array
    {
        return app(AcademyConsultantContractService::class)->contractData($t);
    }

    public function test_application_only_values_are_used(): void
    {
        $d = $this->data($this->trainee([
            'nif' => '123456789', 'numero_cc' => '12345678', 'morada' => 'Rua das Flores, 1',
            'codigo_postal' => '1000-001', 'localidade' => 'Lisboa', 'telemovel' => '910000000',
            'data_nascimento' => '1990-05-04', 'validade_cc' => '2030-01-02',
        ], ['taxpayer_number' => null, 'iban' => null, 'morada' => null, 'birth_date' => null, 'phone_number' => null]));

        $this->assertSame('123456789', $d['nif']);
        $this->assertSame('12345678', $d['numero_cc']);
        $this->assertSame('Rua das Flores, 1', $d['morada']);
        $this->assertSame('1000-001 Lisboa', $d['codigo_postal_localidade']);
        $this->assertSame('910000000', $d['telemovel']);
        $this->assertSame('04/05/1990', $d['data_nascimento']);
        $this->assertSame('02/01/2030', $d['validade_cc']);
        $this->assertSame('', $d['iban']);
    }

    public function test_user_fills_what_the_application_lacks(): void
    {
        $d = $this->data($this->trainee(
            ['nif' => '  ', 'morada' => '', 'telemovel' => null],
            ['taxpayer_number' => '987654321', 'iban' => 'PT50000201231234567890154', 'morada' => 'Rua do Utilizador, 9',
                'birth_date' => '1985-12-31', 'phone_number' => '920000000']
        ));

        $this->assertSame('987654321', $d['nif']);
        $this->assertSame('PT50000201231234567890154', $d['iban']);
        $this->assertSame('Rua do Utilizador, 9', $d['morada']);
        $this->assertSame('31/12/1985', $d['data_nascimento']);
        $this->assertSame('920000000', $d['telemovel']);
        $this->assertSame('', $d['numero_cc']);
        $this->assertSame('', $d['validade_cc']);
    }

    public function test_application_wins_when_both_have_a_value(): void
    {
        $d = $this->data($this->trainee(
            ['nif' => '111111111', 'morada' => 'Rua A', 'data_nascimento' => '1990-01-01'],
            ['taxpayer_number' => '222222222', 'morada' => 'Rua B', 'birth_date' => '1980-02-02']
        ));

        $this->assertSame('111111111', $d['nif']);
        $this->assertSame('Rua A', $d['morada']);
        $this->assertSame('01/01/1990', $d['data_nascimento']);
        $this->assertSame('Candidato Teste', $d['nome']);
    }

    public function test_place_and_issue_date_are_filled(): void
    {
        Carbon::setTestNow('2026-10-24 10:00:00');
        config(['academy.contract_place' => 'Vila Real']);

        $d = $this->data($this->trainee([], []));

        $this->assertSame('Vila Real', $d['local_celebracao']);
        $this->assertSame('24 de outubro de 2026', $d['data_emissao_extenso']);
        $this->assertSame('24/10/2026', $d['data_emissao']);
    }

    public function test_contract_place_default_is_the_head_office_locality(): void
    {
        $this->assertSame('Vila Real', config('academy.contract_place'));
    }

    public function test_rendered_closing_line_and_blanks(): void
    {
        Carbon::setTestNow('2026-10-24 10:00:00');
        config(['academy.contract_place' => 'Vila Real']);

        $data = $this->data($this->trainee(['nif' => '123456789'], ['iban' => null]));
        $html = view('pdf.academy.consultant-contract', $data)->render();

        $this->assertStringContainsString('celebrado em Vila Real, com data de 24 de outubro de 2026', $html);
        // CC em falta: linha em branco visível, nunca "null".
        $this->assertStringContainsString('cartão de cidadão n.º <span class="blank">____', $html);
        $this->assertStringNotContainsString('null', strtolower(strip_tags($html)));

        config(['academy.contract_place' => '']);
        $html = view('pdf.academy.consultant-contract', $this->data($this->trainee([], [])))->render();
        $this->assertStringContainsString('celebrado em <span class="blank">____', $html);

        $this->assertNotEmpty(Pdf::loadView('pdf.academy.consultant-contract', $data)->output());
    }
}
