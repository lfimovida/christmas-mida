<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Flyers do imóvel — LF-100243.
 *
 * Decisão do André (22/09): **2 ou 3 modelos que se geram sozinhos** a partir
 * dos dados do próprio imóvel (fotografias, áreas, tipologia, preço,
 * localização), com o consultor a **editar o criativo por cima** — imagem e
 * texto. Não é um ecrã de desenho livre, e não há ecrã no XD para isto.
 * Satisfaz na mesma a resposta da Margarida de 09/09 («editar todo o
 * criativo»).
 *
 * Duas colunas fazem o trabalho:
 *  - `fields` — o criativo: o que o consultor vê e edita. Nasce preenchido a
 *    partir do imóvel, e a partir daí é dele.
 *  - `source_snapshot` — **os dados do imóvel no momento em que o flyer foi
 *    preenchido**. Não serve para mostrar nada: serve para o ecrã poder dizer
 *    «o preço mudou desde que fizeste este flyer» em vez de garantir que está
 *    actualizado. A garantia seria uma frase verdadeira sobre um estado que já
 *    não existe; a comparação é derivada e não pode mentir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('real_estate_flyers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('real_estate_process_id')->constrained()->cascadeOnDelete();
            $table->string('template', 32);
            $table->json('fields');
            $table->json('source_snapshot');
            // A fotografia principal escolhida entre as do imóvel. `nullOnDelete`
            // e não cascade: apagar a fotografia não pode apagar o flyer — o
            // ecrã avisa que a escolha desapareceu e o consultor escolhe outra.
            $table->foreignId('hero_house_image_id')->nullable()->constrained('house_images')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('real_estate_process_id', 're_flyers_process_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('real_estate_flyers');
    }
};
