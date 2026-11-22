<?php

namespace App\Http\Controllers;

use App\Services\CitizenCard\CitizenCardExtractionService;
use App\Services\CitizenCard\CitizenCardReader;
use App\Support\EmissionCitizenCard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * LF-1556 — o passo «Cartão de Cidadão» no topo do formulário de cada pessoa
 * da emissão (ver App\Support\EmissionCitizenCard).
 *
 * RGPD: antes de a proposta existir não há consentimento assinado a
 * verificar (a #691 exige-o no detalhe do processo). A regra aqui é que o
 * consultor declara, em cada leitura, que o titular autorizou a leitura
 * automática do seu CC para preencher esta proposta — sem essa declaração o
 * pedido é recusado antes de qualquer ficheiro ser guardado ou lido. O
 * resultado vai só na resposta (no-store): nada do que foi lido fica na
 * sessão, na base de dados ou no log.
 */
class EmissionCitizenCardController extends Controller
{
    private const FILE_RULE = ['file', 'mimes:pdf,jpg,jpeg,png', 'max:16384'];

    public function read(Request $request): JsonResponse
    {
        if (! EmissionCitizenCard::enabled()) {
            return $this->json(['message' => 'A leitura do Cartão de Cidadão não está disponível. Preencha os dados manualmente.'], 403);
        }

        // Never flash the upload into the session on validation errors.
        $validator = Validator::make($request->all(), [
            'step' => ['required', 'string', Rule::in(array_keys(EmissionCitizenCard::STEPS))],
            'front' => ['required', ...self::FILE_RULE],
            'back' => ['nullable', ...self::FILE_RULE],
            'holder_authorised' => ['required', 'accepted'],
        ], [
            'front.required' => 'Carregue a frente do Cartão de Cidadão (ou o PDF com as duas faces).',
            'front.mimes' => 'A frente tem de ser uma imagem JPG/PNG ou um PDF.',
            'back.mimes' => 'O verso tem de ser uma imagem JPG/PNG ou um PDF.',
            'front.max' => 'A frente não pode ter mais de 16 MB.',
            'back.max' => 'O verso não pode ter mais de 16 MB.',
            'front.file' => 'O ficheiro da frente não foi carregado corretamente. Tente de novo.',
            'back.file' => 'O ficheiro do verso não foi carregado corretamente. Tente de novo.',
            'holder_authorised.required' => 'Confirme que o titular autorizou a leitura automática do Cartão de Cidadão.',
            'holder_authorised.accepted' => 'Confirme que o titular autorizou a leitura automática do Cartão de Cidadão.',
        ]);
        if ($validator->fails()) {
            return $this->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()->toArray()], 422);
        }
        $step = (string) $request->input('step');

        $proposal = session()->get('proposal');
        if (! is_array($proposal) || ! EmissionCitizenCard::stepBelongs($step, $proposal)) {
            return $this->json(['message' => 'Sessão de proposta não encontrada. Recarregue a página.'], 409);
        }

        // The files ARE this person's CC upload: kept like the «Carregar CC»
        // step keeps them, and bound to the person when the form is submitted.
        $proposal = EmissionCitizenCard::discard($proposal, $step);
        $pending = [];
        foreach (['front', 'back'] as $side) {
            $file = $request->file($side);
            if ($file instanceof UploadedFile) {
                $pending[$side] = [
                    'temp_path' => $file->store(CCDocumentController::sessionTempDir(CCDocumentController::CC_TEMP_DIR), 'local'),
                    'original_name' => $file->getClientOriginalName(),
                    'size' => $file->getSize(),
                    'mime_type' => $file->getMimeType(),
                ];
            }
        }

        $suggestions = [];
        $failed = false;
        try {
            $images = [];
            foreach (['front', 'back'] as $side) {
                $file = $request->file($side);
                if ($file instanceof UploadedFile) {
                    $bytes = (string) file_get_contents($file->getRealPath());
                    $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
                    array_push($images, ...app(CitizenCardExtractionService::class)->readableImages($bytes, $mime));
                    unset($bytes);
                }
            }
            // LF-1773: the reading goes to the model now — remember when and
            // by whom (never what), for the person's RGPD page.
            $proposal = EmissionCitizenCard::noteRead($proposal, $step, Auth::id());
            $read = app(CitizenCardReader::class)->readImages($images, ['user_id' => Auth::id(), 'step' => $step], EmissionCitizenCard::readFields(EmissionCitizenCard::STEPS[$step]));
            unset($images);
            $suggestions = EmissionCitizenCard::suggestions($read, EmissionCitizenCard::STEPS[$step]);
        } catch (Throwable $e) {
            // Only the class: the message can carry document bytes or text.
            Log::warning('LF-1556 CC reading in emission failed', ['error' => $e::class, 'user_id' => Auth::id(), 'step' => $step]);
            $failed = true;
        }

        $pending['suggested'] = $suggestions !== [];
        $proposal['cc_first'][$step] = $pending;
        session()->put('proposal', $proposal);

        return $this->json([
            'suggestions' => (object) $suggestions,
            'files' => EmissionCitizenCard::props($step, $proposal)['files'],
            'message' => $failed
                ? 'Não foi possível ler o Cartão de Cidadão. Os ficheiros ficaram carregados; preencha os dados manualmente.'
                : ($suggestions === [] ? 'Não foi possível ler dados do Cartão de Cidadão com segurança. Os ficheiros ficaram carregados; preencha os dados manualmente.' : null),
        ]);
    }

    public function discard(Request $request): JsonResponse
    {
        $step = (string) $request->input('step');
        $proposal = session()->get('proposal');
        if (! isset(EmissionCitizenCard::STEPS[$step]) || ! is_array($proposal)) {
            return $this->json(['message' => 'Sessão de proposta não encontrada. Recarregue a página.'], 409);
        }
        session()->put('proposal', EmissionCitizenCard::discard($proposal, $step));

        return $this->json(['files' => ['front' => null, 'back' => null]]);
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)
            ->header('Cache-Control', 'private, no-store')
            ->header('Pragma', 'no-cache');
    }
}
