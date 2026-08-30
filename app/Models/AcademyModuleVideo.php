<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class AcademyModuleVideo extends Model
{
    use HasFactory;

    /**
     * Discos onde o ficheiro de um vídeo de módulo pode estar, POR ORDEM DE
     * PREFERÊNCIA — mesmo padrão de DocumentStorageService::diskFor() e de
     * ProcessManagementController::FINE_DISK (`foreach [privado, público]`).
     *
     * PORQUÊ existe: quem LÊ o ficheiro de um vídeo nunca pode assumir um disco
     * fixo. Os vídeos nasceram no disco `public` e estão a ser movidos para o
     * `private` (LF-100090); durante e depois dessa mudança convivem ficheiros
     * nos dois sítios. Um leitor que fixe `public` deixa silenciosamente de
     * encontrar o ficheiro — sem erro, sem log — e no caso da duração
     * autoritativa isso traduz-se em vídeos IMPOSSÍVEIS de concluir pelo
     * formando (falha fechada por desenho). Resolve-se sempre pelo sítio onde o
     * ficheiro ESTÁ, não por onde se julga que ficou.
     */
    public const DISKS = ['private', 'public'];

    protected $fillable = [
        'module_id',
        'section_id',
        'titulo',
        'path',
        'original_name',
        'mime_type',
        'size',
        'ordem',
        'duration',
    ];

    protected $casts = [
        'size' => 'integer',
        'ordem' => 'integer',
        'section_id' => 'integer',
        // Duração autoritativa (segundos) — fonte de verdade do reached_end,
        // preenchida pelo staff ou fixada no primeiro reporte plausível.
        'duration' => 'float',
    ];

    protected $appends = ['url'];

    public function module()
    {
        return $this->belongsTo(AcademyModule::class, 'module_id');
    }

    public function section()
    {
        return $this->belongsTo(AcademyModuleSection::class, 'section_id');
    }

    public function progress()
    {
        return $this->hasMany(AcademyVideoProgress::class, 'video_id');
    }

    /**
     * Nome do disco onde `$path` está realmente guardado, ou null se não estiver
     * em nenhum dos discos conhecidos (ficheiro em falta).
     */
    public static function diskFor(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        foreach (self::DISKS as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        return null;
    }

    /**
     * Disco deste vídeo (null se o ficheiro não existir em lado nenhum).
     */
    public function resolveDisk(): ?string
    {
        return self::diskFor($this->path);
    }

    /**
     * Caminho absoluto no sistema de ficheiros, para quem precisa de abrir o
     * ficheiro (leitura da duração). Null quando o ficheiro não existe.
     */
    public function absolutePath(): ?string
    {
        $disk = $this->resolveDisk();

        return $disk ? Storage::disk($disk)->path($this->path) : null;
    }

    /**
     * URL the frontend uses to play the video. Points to a Range-enabled
     * streaming route (the public storage symlink served by `artisan serve`
     * doesn't support Range requests, which breaks seeking).
     */
    public function getUrlAttribute(): ?string
    {
        return $this->path ? route('academy.modules.videos.stream', $this->id) : null;
    }
}
