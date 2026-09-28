<?php

namespace App\Console\Commands;

class MidaSyncBdp extends MidaSyncExternalSource
{
    protected $signature = 'mida:sync-bdp
                            {--dry-run : Descarrega, extrai e divide sem gerar embeddings nem escrever na base de dados}
                            {--limit=5 : Número máximo de boletins oficiais a processar (1-10)}
                            {--force : Reindexa mesmo quando o documento não mudou}';

    protected $description = 'Sincroniza Boletins Oficiais do Banco de Portugal com a Mida';

    protected string $sourceKey = 'bdp';
}
