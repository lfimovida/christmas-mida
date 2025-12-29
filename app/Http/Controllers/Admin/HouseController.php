<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\House;
use App\Models\HouseImage;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class HouseController extends Controller
{
    /**
     * Display a listing of houses
     */
    public function index()
    {
        $houses = House::with(['images', 'agent'])
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($house) {
                return [
                    'id' => $house->id,
                    'title' => $house->title,
                    'listing_type' => $house->listing_type,
                    'location' => $house->location,
                    'city' => $house->city,
                    'property_type' => $house->property_type,
                    'price' => $house->price,
                    'formatted_price' => $house->formatted_price,
                    'bedrooms' => $house->bedrooms,
                    'bathrooms' => $house->bathrooms,
                    'is_active' => $house->is_active,
                    'is_highlighted' => $house->is_highlighted,
                    'highlight_message' => $house->highlight_message,
                    'main_image' => $house->images->first()?->image_path,
                    'agent_name' => $house->agent_name,
                    'created_at' => $house->created_at->format('Y-m-d H:i:s'),
                ];
            });

        $agents = User::role('RealEstateManager')->get()->map(function ($user) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ];
        });

        return Inertia::render('Admin/Houses/Index', [
            'houses' => $houses,
            'agents' => $agents,
        ]);
    }

    /**
     * Show the form for creating a new house
     */
    public function create()
    {
        $agents = User::role('RealEstateManager')->get()->map(function ($user) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ];
        });

        return Inertia::render('Admin/Houses/Create', [
            'agents' => $agents,
        ]);
    }

    /**
     * Store a newly created house
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'listing_type' => 'required|in:buy,rent',
            'location' => 'required|string|max:255',
            'city' => 'required|string|max:255',
            'district' => 'nullable|string|max:255',
            'property_type' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'bedrooms' => 'required|integer|min:0',
            'bathrooms' => 'required|integer|min:0',
            'area' => 'required|numeric|min:0',
            'lot_size' => 'nullable|numeric|min:0',
            'year_built' => 'nullable|integer|min:1800|max:' . date('Y'),
            'energy_rating' => 'nullable|string|max:2',
            'description' => 'nullable|string',
            'location_description' => 'nullable|string',
            'is_highlighted' => 'boolean',
            'highlight_message' => 'nullable|string|max:255',
            'agent_id' => 'nullable|exists:users,id',
            'agent_photo' => 'nullable|image|max:2048',
            'agent_name' => 'nullable|string|max:255',
            'agent_rating' => 'nullable|numeric|min:0|max:10',
            'agent_max_rating' => 'nullable|integer|min:1|max:10',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'images' => 'nullable|array',
            'images.*' => 'image|max:2048', // 2MB max
        ]);

        $houseData = $validated;
        unset($houseData['images']);
        unset($houseData['agent_photo']); // Handle separately

        $house = House::create($houseData);

        // Handle agent photo upload
        if ($request->hasFile('agent_photo')) {
            $path = $request->file('agent_photo')->store('agents', 'public');
            $house->update([
                'agent_photo' => Storage::url($path),
            ]);
        }

        // Handle image uploads
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $index => $image) {
                $path = $image->store('houses/' . $house->id, 'public');
                HouseImage::create([
                    'house_id' => $house->id,
                    'image_path' => Storage::url($path),
                    'order' => $index,
                ]);
            }
        }

        return redirect()->route('admin.houses.index')->with('success', 'Casa criada com sucesso.');
    }

    /**
     * Show the form for editing a house
     */
    public function edit($id)
    {
        $house = House::with(['images', 'agent'])->findOrFail($id);

        $agents = User::role('RealEstateManager')->get()->map(function ($user) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ];
        });

        return Inertia::render('Admin/Houses/Edit', [
            'house' => [
                'id' => $house->id,
                'title' => $house->title,
                'listing_type' => $house->listing_type,
                'location' => $house->location,
                'city' => $house->city,
                'district' => $house->district,
                'property_type' => $house->property_type,
                'price' => $house->price,
                'bedrooms' => $house->bedrooms,
                'bathrooms' => $house->bathrooms,
                'area' => $house->area,
                'lot_size' => $house->lot_size,
                'year_built' => $house->year_built,
                'energy_rating' => $house->energy_rating,
                'description' => $house->description,
                'location_description' => $house->location_description,
                'is_highlighted' => $house->is_highlighted,
                'highlight_message' => $house->highlight_message,
                'is_active' => $house->is_active,
                'agent_id' => $house->agent_id,
                'agent_photo' => $house->agent_photo,
                'agent_photo_url' => $house->agent_photo, // For Edit.jsx to display current photo
                'agent_name' => $house->agent_name,
                'agent_rating' => $house->agent_rating,
                'agent_max_rating' => $house->agent_max_rating,
                'latitude' => $house->latitude,
                'longitude' => $house->longitude,
                'images' => $house->images->map(function ($image) {
                    return [
                        'id' => $image->id,
                        'image_path' => $image->image_path,
                        'order' => $image->order,
                    ];
                })->sortBy('order')->values(),
            ],
            'agents' => $agents,
        ]);
    }

    /**
     * Update a house
     */
    public function update(Request $request, $id)
    {
        $house = House::findOrFail($id);

        // Ensure listing_type is present, default to existing value if not provided
        if (!$request->has('listing_type') || $request->listing_type === '') {
            $request->merge(['listing_type' => $house->listing_type]);
        }

        $validated = $request->validate([
            'title' => 'nullable|string|max:255',
            'listing_type' => 'required|in:buy,rent',
            'location' => 'required|string|max:255',
            'city' => 'required|string|max:255',
            'district' => 'nullable|string|max:255',
            'property_type' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'bedrooms' => 'required|integer|min:0',
            'bathrooms' => 'required|integer|min:0',
            'area' => 'required|numeric|min:0',
            'lot_size' => 'nullable|numeric|min:0',
            'year_built' => 'nullable|integer|min:1800|max:' . date('Y'),
            'energy_rating' => 'nullable|string|max:2',
            'description' => 'nullable|string',
            'location_description' => 'nullable|string',
            'is_highlighted' => 'boolean',
            'highlight_message' => 'nullable|string|max:255',
            'is_active' => 'boolean',
            'agent_id' => 'nullable|exists:users,id',
            'agent_photo' => 'nullable|image|max:2048',
            'agent_name' => 'nullable|string|max:255',
            'agent_rating' => 'nullable|numeric|min:0|max:10',
            'agent_max_rating' => 'nullable|integer|min:1|max:10',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'images' => 'nullable|array',
            'images.*' => 'image|max:2048', // 2MB max
            'deleted_images' => 'nullable|array',
            'deleted_images.*' => 'integer|exists:house_images,id',
            'image_orders' => 'nullable|array',
            'image_orders.*.id' => 'required|integer|exists:house_images,id',
            'image_orders.*.order' => 'required|integer|min:0',
        ]);

        $houseData = $validated;
        unset($houseData['images'], $houseData['deleted_images'], $houseData['agent_photo'], $houseData['image_orders']); // Handle separately

        $house->update($houseData);

        // Handle agent photo removal
        if ($request->has('remove_agent_photo') && $request->remove_agent_photo) {
            if ($house->agent_photo) {
                $oldPath = str_replace('/storage/', '', $house->agent_photo);
                Storage::disk('public')->delete($oldPath);
            }
            $house->update([
                'agent_photo' => null,
            ]);
        }
        
        // Handle agent photo upload
        if ($request->hasFile('agent_photo')) {
            // Delete old photo if exists
            if ($house->agent_photo) {
                $oldPath = str_replace('/storage/', '', $house->agent_photo);
                Storage::disk('public')->delete($oldPath);
            }
            $path = $request->file('agent_photo')->store('agents', 'public');
            $house->update([
                'agent_photo' => Storage::url($path),
            ]);
        }

        // Handle deleted images
        if ($request->has('deleted_images')) {
            foreach ($request->deleted_images as $imageId) {
                $image = HouseImage::find($imageId);
                if ($image) {
                    // Delete file from storage
                    $path = str_replace('/storage/', '', $image->image_path);
                    Storage::disk('public')->delete($path);
                    $image->delete();
                }
            }
        }

        // Handle image order updates
        if ($request->has('image_orders')) {
            foreach ($request->image_orders as $orderData) {
                $image = HouseImage::find($orderData['id']);
                if ($image && $image->house_id === $house->id) {
                    $image->update(['order' => $orderData['order']]);
                }
            }
        }

        // Handle new image uploads
        if ($request->hasFile('images')) {
            $maxOrder = $house->images()->max('order') ?? -1;
            foreach ($request->file('images') as $index => $image) {
                $path = $image->store('houses/' . $house->id, 'public');
                HouseImage::create([
                    'house_id' => $house->id,
                    'image_path' => Storage::url($path),
                    'order' => $maxOrder + $index + 1,
                ]);
            }
        }

        return redirect()->route('admin.houses.index')->with('success', 'Casa atualizada com sucesso.');
    }

    /**
     * Delete a house
     */
    public function destroy($id)
    {
        $house = House::findOrFail($id);

        // Delete images
        foreach ($house->images as $image) {
            $path = str_replace('/storage/', '', $image->image_path);
            Storage::disk('public')->delete($path);
        }

        // Delete directory
        Storage::disk('public')->deleteDirectory('houses/' . $house->id);

        $house->delete();

        return redirect()->route('admin.houses.index')->with('success', 'Casa eliminada com sucesso.');
    }

    /**
     * Toggle active status
     */
    public function toggleActive($id)
    {
        $house = House::findOrFail($id);
        $house->is_active = !$house->is_active;
        $house->save();

        return redirect()->back()->with('success', 'Estado atualizado com sucesso.');
    }
}
