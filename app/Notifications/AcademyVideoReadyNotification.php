<?php

namespace App\Notifications;

/**
 * LF-100445 — o vídeo que a Mida gerou a partir de um guião ficou pronto (ou
 * falhou). Enviado pelo VideoGenerationService a quem fez o pedido.
 */
class AcademyVideoReadyNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $titulo = $this->data['titulo'] ?? 'Vídeo da formação';

        return ($this->data['status'] ?? null) === 'failed'
            ? "A Mida não conseguiu gerar o vídeo: {$titulo}"
            : "Vídeo da formação pronto: {$titulo}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.academy-video-ready';
    }

    protected function getTypeKey(): string
    {
        return 'academy_video_ready';
    }
}
