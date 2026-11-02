<?php

namespace App\Http\Controllers;

use App\Models\House;
use App\Models\HouseVirtualTour;
use App\Models\RealEstateSetting;
use App\Models\RealEstateStatistic;
use App\Support\Features;
use Illuminate\Http\Request;
use Inertia\Inertia;

class RealEstateController extends Controller
{
    /**
     * Display the real estate listing page
     */
    public function index()
    {
        $settings = RealEstateSetting::getSettings();
        $statistics = RealEstateStatistic::active()->get()->map(function ($stat) {
            return [
                'id' => $stat->id,
                'image_path' => $stat->image_path,
                'text' => $stat->text,
            ];
        });

        // Get newest houses for "Novidades" section
        $houses = House::publiclyAdvertised()
            ->with(['images', 'agent', 'documents' => function ($query) {
                $query->where('is_public', true);
            }])
            ->orderBy('created_at', 'desc')
            ->take(12)
            ->get()
            ->map(function ($house) {
                return $this->formatHouse($house);
            });

        return Inertia::render('RealEstate', [
            'settings' => [
                'is_simplified_mode' => $settings->is_simplified_mode,
                'hero_text' => $settings->hero_text,
            ],
            'statistics' => $statistics,
            'houses' => $houses,
        ]);
    }

    /**
     * Display property details
     */
    public function show($id)
    {
        $house = House::publiclyAdvertised()
            ->with(['images', 'agent', 'documents' => function ($query) {
                $query->where('is_public', true);
            }])
            ->findOrFail($id);

        // If request wants JSON (for API calls), return JSON
        if (request()->wantsJson()) {
            return response()->json([
                'property' => $this->formatHouse($house, true),
            ]);
        }

        return Inertia::render('PropertyDetails', [
            'property' => $this->formatHouse($house, true),
        ]);
    }

    /**
     * Search/filter properties (only available in complete mode)
     */
    public function search(Request $request)
    {
        $settings = RealEstateSetting::getSettings();
        
        if ($settings->is_simplified_mode) {
            return response()->json(['error' => 'A pesquisa não está disponível no modo simplificado.'], 403);
        }

        $query = House::publiclyAdvertised()->with(['images', 'agent', 'documents' => function ($query) {
            $query->where('is_public', true);
        }]);

        // Apply filters
        if ($request->has('listing_type')) {
            $query->where('listing_type', $request->listing_type);
        }

        if ($request->has('city') && $request->city) {
            $query->where('city', 'like', '%' . $request->city . '%');
        }

        if ($request->has('property_type') && $request->property_type) {
            $query->where('property_type', $request->property_type);
        }

        if ($request->has('min_price')) {
            $query->where('price', '>=', $request->min_price);
        }

        if ($request->has('max_price')) {
            $query->where('price', '<=', $request->max_price);
        }

        if ($request->has('min_bedrooms')) {
            $query->where('bedrooms', '>=', $request->min_bedrooms);
        }

        if ($request->has('max_bedrooms')) {
            $query->where('bedrooms', '<=', $request->max_bedrooms);
        }

        if ($request->has('min_bathrooms')) {
            $query->where('bathrooms', '>=', $request->min_bathrooms);
        }

        if ($request->has('max_bathrooms')) {
            $query->where('bathrooms', '<=', $request->max_bathrooms);
        }

        if ($request->has('min_area')) {
            $query->where('area', '>=', $request->min_area);
        }

        if ($request->has('max_area')) {
            $query->where('area', '<=', $request->max_area);
        }

        if ($request->has('price_drop') && $request->price_drop !== null) {
            $query->where('is_highlighted', $request->price_drop);
        }

        $houses = $query->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($house) {
                return $this->formatHouse($house);
            });

        return response()->json([
            'data' => $houses,
            'total' => $houses->count(),
        ]);
    }

    /**
     * Display favorites page
     */
    public function favorites(Request $request)
    {
        // If IDs are provided via query string (for API call), return JSON
        if ($request->has('ids')) {
            $favoriteIds = is_array($request->ids) ? $request->ids : explode(',', $request->ids);
            $favoriteIds = array_filter(array_map('intval', $favoriteIds));
            
            $houses = [];
            if (!empty($favoriteIds)) {
                $houses = House::publiclyAdvertised()
                    ->with(['images', 'agent', 'documents' => function ($query) {
                        $query->where('is_public', true);
                    }])
                    ->whereIn('id', $favoriteIds)
                    ->get()
                    ->map(function ($house) {
                        return $this->formatHouse($house);
                    });
            }

            return response()->json(['houses' => $houses]);
        }

        // Otherwise render Inertia page (will load favorites client-side)
        return Inertia::render('Favorites');
    }

    /**
     * The responsible consultant of the process that advertises this house,
     * or null when no process does (LF-100243).
     */
    private function advertisingConsultant(House $house): ?\App\Models\User
    {
        $advertising = $house->publicationState()['advertising_process'];

        return $advertising
            ? \App\Models\RealEstateProcess::with(['assignee', 'creator'])->find($advertising->id)?->responsibleConsultant()
            : null;
    }

    /**
     * As visitas virtuais que a página pública mostra (LF-1554): publicadas,
     * pela ordem, e só as que têm o que mostrar — um panorama sem divisões fica
     * de fora, e um link externo só sai se o domínio continuar na lista
     * (HouseVirtualTour::EXTERNAL_HOSTS), lida outra vez aqui e não só ao
     * gravar: tirar um domínio da lista tira-o também das casas que já o têm.
     * O 3D (LF-1555) nunca sai daqui.
     */
    private function publicVirtualTours(House $house): array
    {
        if (! Features::virtualTours()) {
            return [];
        }

        return $house->virtualTours()
            ->where('is_published', true)
            ->with('scenes')
            ->get()
            ->filter(fn (HouseVirtualTour $tour) => $tour->hasContent())
            ->map(fn (HouseVirtualTour $tour) => [
                'id' => $tour->id,
                'name' => $tour->name,
                'type' => $tour->type,
                'cover_url' => $tour->coverUrl(),
                'external_url' => $tour->type === HouseVirtualTour::TYPE_EXTERNAL ? HouseVirtualTour::normaliseExternalUrl($tour->external_url) : null,
                'scenes' => $tour->type === HouseVirtualTour::TYPE_PANORAMA
                    ? $tour->scenes->map(fn ($scene) => [
                        'id' => $scene->id,
                        'name' => $scene->name,
                        'url' => $scene->url('viewer'),
                        'thumb_url' => $scene->url('thumb'),
                    ])->values()->all()
                    : [],
            ])
            ->values()
            ->all();
    }

    /**
     * Format house data for frontend
     */
    private function formatHouse($house, $fullDetails = false)
    {
        // LF-100243 — while a real-estate process advertises the house, the
        // buyer's «Contacta-me» goes to that process's responsible consultant:
        // `houses.agent_id` is whoever registered the house and does not
        // follow a re-angariação. Houses without a process keep the old rule.
        $contact = $this->advertisingConsultant($house);

        // Get agent name: use house agent_name if specified, otherwise use agent's profile name
        $agentName = $contact ? $contact->name : $house->agent_name;
        if (empty($agentName) && $house->agent) {
            $agentName = $house->agent->name;
        }

        // Get agent rating from profile only (not from house)
        $agentRating = null;
        $agentMaxRating = null;
        $profile = $contact ?? $house->agent;
        if ($profile) {
            // Check if agent has rating fields (we'll add these if they don't exist)
            $agentRating = $profile->rating ?? null;
            $agentMaxRating = $profile->max_rating ?? null;
        }
        $agentPhone = $profile ? $profile->phone_number : null;
        $agentPhoto = $contact
            ? ($contact->photo ? (str_starts_with($contact->photo, '/') || str_starts_with($contact->photo, 'http') ? $contact->photo : '/storage/' . $contact->photo) : null)
            : $house->agent_photo;

        $data = [
            'id' => $house->id,
            'listing_type' => $house->listing_type,
            // Só a localidade, nunca a rua: `houses.location` é a «Morada» do
            // proprietário. O ecrã mostra `location`, por isso leva a localidade.
            'location' => $house->publicLocality(),
            'city' => $house->city,
            'property_type' => $house->property_type,
            'price' => $house->price,
            'formatted_price' => $house->formatted_price,
            'bedrooms' => $house->bedrooms,
            'bathrooms' => $house->bathrooms,
            'area' => $house->area,
            'formatted_area' => $house->formatted_area,
            // ->url e nao ->image_path (LF-1421): as fotografias sairam do
            // disco publico e sao servidas por uma rota que so as mostra
            // enquanto o imovel estiver anunciado.
            'images' => $house->images->map(function ($image) {
                return $image->url;
            })->toArray(),
            'is_highlighted' => $house->is_highlighted,
            'highlight_message' => $house->highlight_message,
            'agent_photo' => $agentPhoto,
            'agent_name' => $agentName,
                'agent_rating' => $agentRating,
                'agent_max_rating' => $agentMaxRating,
                'agent_phone' => $agentPhone,
                'public_documents' => $house->documents->map(function ($document) {
                    return [
                        'id' => $document->id,
                        'name' => $document->name,
                        // The file is on the private disk (LF-100089); this
                        // route serves it to anyone, but only while the document
                        // is still flagged is_public.
                        'url' => route('documents.public.download', $document->id),
                        'size' => $document->size,
                    ];
                })->toArray(),
            ];

        if ($fullDetails) {
            $data = array_merge($data, [
                'title' => $house->title,
                'district' => $house->district,
                'lot_size' => $house->lot_size,
                'formatted_lot_size' => $house->formatted_lot_size,
                'year_built' => $house->year_built,
                'energy_rating' => $house->energy_rating,
                'description' => $house->description,
                // CP7 só com os 4 primeiros algarismos: o completo aponta para uma rua.
                'location_description' => $house->publicLocationDescription(),
                // Sem coordenadas: um ponto exato no mapa é a morada. O mapa
                // procura a localidade (PropertyMap geocodifica `location`).
                'agent_id' => $house->agent_id,
                'agent_phone' => $agentPhone,
                // LF-1554 — só com a flag ligada; só as publicadas, pela ordem.
                'virtual_tours' => $this->publicVirtualTours($house),
                'public_documents' => $house->documents->map(function ($document) {
                    return [
                        'id' => $document->id,
                        'name' => $document->name,
                        // The file is on the private disk (LF-100089); this
                        // route serves it to anyone, but only while the document
                        // is still flagged is_public.
                        'url' => route('documents.public.download', $document->id),
                        'size' => $document->size,
                    ];
                })->toArray(),
            ]);
        }

        return $data;
    }
}
