<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GeneralSetting;
use App\Services\PdfCompressionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class HomepageContentController extends Controller
{
    /**
     * Check if user has CEO or MarketingDirector access
     */
    private function checkAccess(): void
    {
        $user = auth()->user();
        if (!$user || !$user->hasRole(['CEO', 'SuperAdmin', 'MarketingDirector'])) {
            abort(403, 'Apenas o CEO e o Diretor de Marketing têm acesso a esta página.');
        }
    }

    /**
     * Display homepage content management page
     */
    public function index()
    {
        $this->checkAccess();

        $settings = GeneralSetting::whereIn('key', [
            'homepage_welcome_tags',
            'homepage_welcome_title',
            'homepage_welcome_description',
            'homepage_welcome_image',
            'homepage_news_tags',
            'homepage_news_title',
            'homepage_news_description',
            'homepage_news_button_text',
            'homepage_news_button_pdf',
            'homepage_news_image',
        ])->get()->mapWithKeys(function ($setting) {
            return [$setting->key => [
                'value' => $this->castValue($setting->value, $setting->type),
                'type' => $setting->type,
                'description' => $setting->description,
            ]];
        });

        return Inertia::render('Admin/HomepageContent', [
            'settings' => $settings,
        ]);
    }

    /**
     * Update homepage content
     */
    public function update(Request $request)
    {
        $this->checkAccess();

        $validated = $request->validate([
            // Welcome section
            'homepage_welcome_tags' => 'nullable|string|max:255',
            'homepage_welcome_title' => 'required|string|max:255',
            'homepage_welcome_description' => 'required|string',
            'homepage_welcome_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:16384',
            // News section
            'homepage_news_tags' => 'nullable|string|max:255',
            'homepage_news_title' => 'required|string|max:255',
            'homepage_news_description' => 'required|string',
            'homepage_news_button_text' => 'nullable|string|max:100',
            'homepage_news_button_pdf' => 'nullable|mimes:pdf|max:16384',
            'homepage_news_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:16384',
        ], [
            // Welcome section messages
            'homepage_welcome_title.required' => 'O título da secção de boas-vindas é obrigatório.',
            'homepage_welcome_title.max' => 'O título da secção de boas-vindas não pode ter mais de 255 caracteres.',
            'homepage_welcome_description.required' => 'A descrição da secção de boas-vindas é obrigatória.',
            'homepage_welcome_image.image' => 'O ficheiro da imagem de boas-vindas deve ser uma imagem.',
            'homepage_welcome_image.mimes' => 'A imagem de boas-vindas deve ser do tipo: jpeg, png, jpg ou gif.',
            'homepage_welcome_image.max' => 'A imagem de boas-vindas não pode ter mais de 16MB.',
            // News section messages
            'homepage_news_title.required' => 'O título da secção de newsletter é obrigatório.',
            'homepage_news_title.max' => 'O título da secção de newsletter não pode ter mais de 255 caracteres.',
            'homepage_news_description.required' => 'A descrição da secção de newsletter é obrigatória.',
            'homepage_news_button_text.max' => 'O texto do botão não pode ter mais de 100 caracteres.',
            'homepage_news_button_pdf.mimes' => 'O ficheiro do botão deve ser um PDF.',
            'homepage_news_button_pdf.max' => 'O PDF do botão não pode ter mais de 16MB.',
            'homepage_news_image.image' => 'O ficheiro da imagem de newsletter deve ser uma imagem.',
            'homepage_news_image.mimes' => 'A imagem de newsletter deve ser do tipo: jpeg, png, jpg ou gif.',
            'homepage_news_image.max' => 'A imagem de newsletter não pode ter mais de 16MB.',
        ]);

        // Custom validation: PDF is required when button text is filled
        if (!empty($validated['homepage_news_button_text'])) {
            $hasNewPdf = $request->hasFile('homepage_news_button_pdf');
            $hasExistingPdf = GeneralSetting::getValue('homepage_news_button_pdf');
            
            if (!$hasNewPdf && !$hasExistingPdf) {
                return redirect()->back()->withErrors([
                    'homepage_news_button_pdf' => 'O PDF do botão é obrigatório quando o texto do botão é preenchido.'
                ])->withInput();
            }
        }

        // Update welcome section
        // Always update tags fields if they are present in the request (even if empty)
        if ($request->has('homepage_welcome_tags')) {
            GeneralSetting::setValue('homepage_welcome_tags', $request->input('homepage_welcome_tags', ''));
        }
        if (isset($validated['homepage_welcome_title'])) {
            GeneralSetting::setValue('homepage_welcome_title', $validated['homepage_welcome_title']);
        }
        if (isset($validated['homepage_welcome_description'])) {
            GeneralSetting::setValue('homepage_welcome_description', $validated['homepage_welcome_description']);
        }
        if ($request->hasFile('homepage_welcome_image')) {
            // Delete old image if exists
            $oldImage = GeneralSetting::getValue('homepage_welcome_image');
            if ($oldImage && Storage::disk('public')->exists($oldImage)) {
                Storage::disk('public')->delete($oldImage);
            }
            $imagePath = $request->file('homepage_welcome_image')->store('homepage', 'public');
            GeneralSetting::setValue('homepage_welcome_image', $imagePath);
        }

        // Update news section
        // Always update tags fields if they are present in the request (even if empty)
        if ($request->has('homepage_news_tags')) {
            GeneralSetting::setValue('homepage_news_tags', $request->input('homepage_news_tags', ''));
        }
        if (isset($validated['homepage_news_title'])) {
            GeneralSetting::setValue('homepage_news_title', $validated['homepage_news_title']);
        }
        if (isset($validated['homepage_news_description'])) {
            GeneralSetting::setValue('homepage_news_description', $validated['homepage_news_description']);
        }
        if (isset($validated['homepage_news_button_text'])) {
            GeneralSetting::setValue('homepage_news_button_text', $validated['homepage_news_button_text']);
        }
        if ($request->hasFile('homepage_news_button_pdf')) {
            // Delete old PDF if exists
            $oldPdf = GeneralSetting::getValue('homepage_news_button_pdf');
            if ($oldPdf && Storage::disk('public')->exists($oldPdf)) {
                Storage::disk('public')->delete($oldPdf);
            }

            // Compress PDF server-side if applicable
            $pdfFile = $request->file('homepage_news_button_pdf');
            $pdfService = app(PdfCompressionService::class);
            if ($pdfService->isAvailable()) {
                $pdfService->compress($pdfFile->getRealPath());
            }

            $pdfPath = $pdfFile->store('homepage', 'public');
            GeneralSetting::setValue('homepage_news_button_pdf', $pdfPath);
        }
        if ($request->hasFile('homepage_news_image')) {
            // Delete old image if exists
            $oldImage = GeneralSetting::getValue('homepage_news_image');
            if ($oldImage && Storage::disk('public')->exists($oldImage)) {
                Storage::disk('public')->delete($oldImage);
            }
            $imagePath = $request->file('homepage_news_image')->store('homepage', 'public');
            GeneralSetting::setValue('homepage_news_image', $imagePath);
        }

        return redirect()->back()->with('success', 'Conteúdo da página inicial atualizado com sucesso.');
    }

    /**
     * Cast value to its proper type
     */
    protected function castValue(?string $value, string $type)
    {
        if ($value === null) {
            return null;
        }

        switch ($type) {
            case 'boolean':
                return $value === 'true' || $value === '1';
            case 'integer':
                return (int) $value;
            case 'json':
                return json_decode($value, true);
            default:
                return $value;
        }
    }
}
