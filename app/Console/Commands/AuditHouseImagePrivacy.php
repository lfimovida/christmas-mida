<?php

namespace App\Console\Commands;

use App\Models\HouseImage;
use Illuminate\Console\Command;

/**
 * «As fotografias dos imóveis estão mesmo fora do disco público?» — LF-1421.
 *
 * A migração corre uma vez e escreve o resultado no log. Este comando faz a
 * mesma pergunta **quando se quiser**, que é o que falta depois de um deploy:
 * um `migrate` que diz DONE não prova que o disco ficou limpo, e a versão
 * anterior desta correcção só sabia relatar o que tinha tentado mover — uma
 * linha numa forma de `image_path` inesperada nem sequer era escolhida.
 *
 * Sai com código 1 quando sobra alguma coisa, para poder ser usado num passo
 * de CI ou num script de deploy.
 */
class AuditHouseImagePrivacy extends Command
{
    protected $signature = 'imoveis:auditar-fotografias';

    protected $description = 'Verifica que nenhuma fotografia de imóvel ficou no disco público (LF-1421).';

    public function handle(): int
    {
        $audit = HouseImage::publicDiskAudit();

        $this->line('Linhas por migrar (image_path ainda a apontar para /storage): ' . $audit['rows_left']);
        $this->line('Ficheiros ainda em storage/app/public/houses: ' . $audit['files_left']);

        if ($audit['clean']) {
            $this->info('Limpo — nenhuma fotografia de imóvel está acessível por URL direto.');

            return self::SUCCESS;
        }

        $this->error('NÃO está limpo. Há fotografias de imóveis acessíveis sem autenticação.');

        foreach ($audit['examples'] as $example) {
            $this->line('  · ' . $example);
        }

        return self::FAILURE;
    }
}
