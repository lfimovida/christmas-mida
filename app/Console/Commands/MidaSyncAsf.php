<?php

namespace App\Console\Commands;

class MidaSyncAsf extends MidaSyncExternalSource
{
    protected $signature = 'mida:sync-asf
                            {--dry-run : Descarrega, extrai e divide sem gerar embeddings nem escrever na base de dados}
                            {--limit=5 : Número máximo de documentos oficiais a processar (1-10)}
                            {--force : Reindexa mesmo quando o documento não mudou}';

    protected $description = 'Sincroniza documentos regulatórios oficiais da ASF com a Mida';

    protected string $sourceKey = 'asf';
}
