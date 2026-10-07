<?php

namespace Tests\Feature;

/**
 * Os mesmos casos com as FKs ligadas (instalação InnoDB): o delete do processo
 * anula proposal_rgpd_consents.proposal_id e apaga fine_extractions em cascata,
 * por isso o serviço tem de ler ids e caminhos antes dele (LF-100163, LF-100405).
 */
class DeleteCreditProcessErasesRgpdWithForeignKeysTest extends DeleteCreditProcessErasesRgpdTest
{
    protected bool $foreignKeys = true;
}
