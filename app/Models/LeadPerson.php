<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LF-1137 (decisão do André, 05/09, tarde) — a PESSOA por trás das leads.
 *
 * «Better to treat leads as separate entities but they can be linked to a
 * single person.» Cada lead é um cartão próprio — o seu estado, o seu
 * responsável, a sua cronologia — e a pessoa é o que as liga. Uma lead ganha
 * fica ganha, com o consultor que a ganhou; uma pessoa que volta a simular
 * ganha uma lead NOVA ligada à mesma pessoa, e o histórico está a um clique.
 *
 * Regras:
 *  - encontra-se por email OU telefone normalizado (a regra de dedupe do
 *    #267), em qualquer origem de lead;
 *  - só ACUMULA contactos: um detalhe novo (um email para quem só tinha
 *    telefone) é acrescentado; o que já lá está nunca é reescrito por uma
 *    submissão pública;
 *  - quando o email casa com uma pessoa e o telefone com outra, fica a do
 *    email e regista-se um aviso — nunca se fundem pessoas às cegas;
 *  - os contactos de CADA lead ficam como foram submetidos nessa lead: a
 *    pessoa não os reescreve, nem a lead reescreve a pessoa;
 *  - duas pessoas nunca partilham um email nem um telefone (índices únicos,
 *    revisão v2 do #286): duas primeiras submissões em simultâneo dão UMA
 *    pessoa — a segunda encontra a que a primeira acabou de criar.
 *
 * Toda a lead nova de qualquer origem nasce ligada a uma pessoa
 * (Lead::booted → creating), desde que tenha pelo menos um contacto; uma
 * lead sem email nem telefone (só ligação imobiliária) fica sem pessoa —
 * não haveria por onde a reencontrar.
 */
class LeadPerson extends Model
{
    protected $table = 'lead_people';

    protected $fillable = ['name', 'email', 'phone', 'phone_normalized'];

    public function setEmailAttribute($value): void
    {
        $this->attributes['email'] = self::normaliseEmail(is_string($value) ? $value : null);
    }

    public function setNameAttribute($value): void
    {
        $this->attributes['name'] = self::cleanName(is_string($value) ? $value : null);
    }

    /** Pelo mutator: phone (E.164) + phone_normalized (chave de dedupe), como na Lead. */
    public function setPhoneAttribute($value): void
    {
        $this->attributes['phone'] = $value ? (Lead::normaliseE164($value) ?? $value) : null;
        $this->attributes['phone_normalized'] = Lead::normalisePhone($value);
    }

    public function leads()
    {
        return $this->hasMany(Lead::class, 'person_id');
    }

    public static function normaliseEmail(?string $email): ?string
    {
        $email = $email !== null ? Str::lower(trim($email)) : '';

        return $email !== '' ? $email : null;
    }

    /**
     * Um nome que valha a pena guardar — ou null. O «Sem nome» com que o
     * LeadCaptureService preenche uma captura pública sem nome é um
     * marcador da LEAD, não o nome da pessoa: sem isto, a primeira captura
     * anónima batizava a pessoa de «Sem nome» para sempre (o nome só se
     * acrescenta quando falta). Revisão v2 do #286.
     */
    public static function cleanName(?string $name): ?string
    {
        $name = $name !== null ? trim($name) : '';

        if ($name === '' || Str::lower($name) === Str::lower(Lead::PLACEHOLDER_NAME)) {
            return null;
        }

        return $name;
    }

    /** O que mostrar: nome, senão o email, senão o telefone. */
    public function displayName(): string
    {
        return $this->name ?: ($this->email ?: ($this->phone ?: ('#' . $this->id)));
    }

    /**
     * A pessoa destes contactos — encontrada por email OU telefone — ou uma
     * pessoa nova. Um contacto que a pessoa ainda não tinha é acrescentado
     * (ver addContacts); nada é reescrito. Devolve null quando não há
     * contacto nenhum por onde a encontrar.
     *
     * Corrida (duas primeiras submissões da mesma pessoa ao mesmo tempo): o
     * índice único rejeita a segunda criação e volta-se a procurar — a
     * pessoa que a primeira submissão acabou de criar é a que se devolve.
     */
    public static function resolveFor(?string $email, ?string $phone, ?string $name = null, bool $enrich = true): ?self
    {
        $email = self::normaliseEmail($email);
        $phoneKey = Lead::normalisePhone($phone);

        if ($email === null && $phoneKey === null) {
            return null;
        }

        $person = self::matchByContacts($email, $phoneKey);

        if ($person === null) {
            try {
                return static::create([
                    'name' => $name,
                    'email' => $email,
                    'phone' => $phoneKey !== null ? $phone : null,
                ]);
            } catch (QueryException $e) {
                $person = self::matchByContacts($email, $phoneKey);
                if ($person === null) {
                    throw $e;
                }
                Log::info('LF-1137: pessoa criada em simultâneo por outra submissão — reaproveitada.', ['person_id' => $person->id]);
            }
        }

        // LF-100637 — $enrich=false: um formulário público anónimo encontra a
        // pessoa, mas um contacto por provar não lhe acrescenta nada. Quem traz
        // os dois contactos que ela já tem pode dar-lhe o nome que lhe falta.
        if ($enrich || ($email !== null && $phoneKey !== null && $person->email === $email && $person->phone_normalized === $phoneKey)) {
            $person->addContacts($email, $phone, $name);
        }

        return $person;
    }

    /**
     * A pessoa com este email OU este telefone. Quando o email casa com uma
     * pessoa e o telefone com OUTRA, ganha a do email e fica um aviso no log:
     * pode ser um telefone partilhado (casal, empresa) ou um erro de escrita,
     * e nenhum dos dois se resolve fundindo pessoas às cegas.
     */
    public static function matchByContacts(?string $email, ?string $phoneKey): ?self
    {
        $byEmail = $email !== null ? static::query()->where('email', $email)->orderBy('id')->first() : null;
        $byPhone = $phoneKey !== null ? static::query()->where('phone_normalized', $phoneKey)->orderBy('id')->first() : null;

        if ($byEmail && $byPhone && $byEmail->id !== $byPhone->id) {
            Log::warning('LF-1137: o email e o telefone apontam para pessoas diferentes — fica a do email, sem fundir.', [
                'person_by_email' => $byEmail->id,
                'person_by_phone' => $byPhone->id,
            ]);
        }

        return $byEmail ?? $byPhone;
    }

    /**
     * Acrescenta à pessoa o que ela ainda não tem: email, telefone, nome. Um
     * contacto que já pertença a OUTRA pessoa não é copiado para esta (seria
     * fundir as duas por uma porta lateral). O que a pessoa já tem fica.
     * Devolve true se algo foi acrescentado.
     */
    public function addContacts(?string $email, ?string $phone, ?string $name = null): bool
    {
        $email = self::normaliseEmail($email);
        $phoneKey = Lead::normalisePhone($phone);
        $dirty = false;

        if ($this->email === null && $email !== null
            && ! static::query()->where('email', $email)->where('id', '!=', $this->id)->exists()) {
            $this->email = $email;
            $dirty = true;
        }

        if ($this->phone_normalized === null && $phoneKey !== null
            && ! static::query()->where('phone_normalized', $phoneKey)->where('id', '!=', $this->id)->exists()) {
            $this->phone = $phone;
            $dirty = true;
        }

        $name = self::cleanName($name);
        if ($this->name === null && $name !== null) {
            $this->name = $name;
            $dirty = true;
        }

        if ($dirty) {
            $this->save();
        }

        return $dirty;
    }

    /**
     * RGPD (revisão v2 do #286) — depois de apagar uma lead, a pessoa só
     * pode ficar com o que as leads que RESTAM lhe trouxeram: um email que
     * só existia na lead apagada sai da pessoa (senão o apagamento deixava o
     * contacto vivo em lead_people). Sem leads, a pessoa desaparece. O nome
     * segue a mesma regra (o das leads restantes, a mais antiga primeiro).
     */
    public function refreshFromLeads(): void
    {
        $leads = $this->leads()->orderBy('created_at')->orderBy('id')->get();

        if ($leads->isEmpty()) {
            $this->delete();

            return;
        }

        $emails = $leads->map(fn (Lead $l) => self::normaliseEmail($l->email))->filter()->values();
        $phones = $leads->map(fn (Lead $l) => $l->phone_normalized)->filter()->values();
        $names = $leads->map(fn (Lead $l) => self::cleanName($l->name))->filter()->values();

        if ($this->email !== null && ! $emails->contains($this->email)) {
            $this->email = null;
        }
        if ($this->phone_normalized !== null && ! $phones->contains($this->phone_normalized)) {
            $this->phone = null;
        }
        if ($this->name !== null && ! $names->contains(fn ($n) => Str::lower($n) === Str::lower($this->name))) {
            $this->name = $names->first();
        }

        if ($this->isDirty()) {
            $this->save();
        }
    }
}
