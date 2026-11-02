<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Os flyers já gravados guardam o seu próprio texto: os que nasceram antes de
 * o flyer passar a usar só a localidade levam em `fields.location_label` a
 * «Morada» do imóvel (rua e número de porta) e imprimem-na.
 *
 * Reescreve-se a localização para a localidade (`houses.city`) SÓ quando ela
 * contém a morada do imóvel, i.e. o texto que o flyer recebeu por omissão ou
 * que o consultor deixou com a rua. Uma localização que o consultor escreveu à
 * mão sem a rua fica como está. Os outros campos não se mexem.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('real_estate_flyers') || ! Schema::hasTable('houses')) {
            return;
        }

        $changed = 0;

        DB::table('real_estate_flyers')
            ->join('real_estate_processes', 'real_estate_processes.id', '=', 'real_estate_flyers.real_estate_process_id')
            ->join('houses', 'houses.id', '=', 'real_estate_processes.house_id')
            ->select('real_estate_flyers.id', 'real_estate_flyers.fields', 'houses.location', 'houses.city')
            ->orderBy('real_estate_flyers.id')
            ->chunk(200, function ($rows) use (&$changed) {
                foreach ($rows as $row) {
                    $street = trim((string) $row->location);
                    $town = trim((string) $row->city);
                    $fields = json_decode((string) $row->fields, true);
                    // Uma «morada» curta ou igual à localidade (ex.: «Braga»)
                    // apanharia rótulos que só têm a localidade.
                    if (mb_strlen($street) < 6 || mb_strtolower($street) === mb_strtolower($town) || ! is_array($fields)) {
                        continue;
                    }
                    $label = (string) ($fields['location_label'] ?? '');
                    if ($label === '' || mb_stripos($label, $street) === false) {
                        continue;
                    }
                    $fields['location_label'] = $town;
                    DB::table('real_estate_flyers')->where('id', $row->id)->update([
                        'fields' => json_encode($fields, JSON_UNESCAPED_UNICODE),
                    ]);
                    $changed++;
                }
            });

        Log::info("Flyers: localização reduzida à localidade em {$changed} flyer(s).");
    }

    public function down(): void
    {
        // Sem volta: a morada continua no imóvel, não no flyer.
    }
};
