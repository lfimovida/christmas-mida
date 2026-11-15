<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publicações para redes sociais do imóvel — LF-100460 (parte 1).
 *
 * O módulo Imobiliário só criava flyers (LF-100243, para imprimir). Uma
 * publicação é o mesmo criativo noutro objeto: uma IMAGEM no tamanho da rede
 * (quadrado, vertical 4:5, story 9:16, horizontal 1,91:1) e o TEXTO que vai
 * por baixo (a legenda). Segue o desenho dos flyers, de propósito:
 *
 *  - `fields` — o texto que vai SOBRE a imagem (etiqueta, título, preço,
 *    localização, chamada); nasce preenchido a partir do imóvel e a partir
 *    daí é do consultor.
 *  - `caption` — a legenda da publicação, também preenchida a partir do
 *    texto do anúncio, preço, localização e contacto do consultor.
 *  - `source_snapshot` — os dados do imóvel quando a publicação foi gravada,
 *    para o ecrã dizer o que mudou desde então (RealEstateFlyer::snapshotOf,
 *    a mesma função dos flyers).
 *
 * Sem chaves estrangeiras (MyISAM em dev/prod): a fotografia apagada deixa um
 * id que já não resolve, e o ecrã diz «sem fotografia», como nos flyers.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('real_estate_social_posts')) {
            return;
        }

        Schema::create('real_estate_social_posts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('real_estate_process_id')->index('re_social_posts_process_idx');
            $table->string('format', 32);
            $table->json('fields');
            $table->text('caption')->nullable();
            $table->json('source_snapshot');
            $table->unsignedBigInteger('hero_house_image_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('real_estate_social_posts');
    }
};
