# Imobiliário Backend Integration - Structure Proposal

## Overview
This document outlines the proposed structure for integrating the real estate (imobiliário) feature with the backend, including database schema, roles, permissions, and management interfaces.

---

## 1. Database Structure

### 1.1 Houses Table (`houses`)
```php
Schema::create('houses', function (Blueprint $table) {
    $table->id();
    $table->string('title')->nullable(); // Optional title for the property
    $table->enum('listing_type', ['buy', 'rent']); // Para comprar / Para arrendar
    $table->string('location'); // Full location string (e.g., "Pt - Vila Real, Parada de Cunhos")
    $table->string('city'); // City name (e.g., "Vila Real")
    $table->string('district')->nullable(); // District/neighborhood (e.g., "Parada de Cunhos")
    $table->string('property_type'); // e.g., "Moradia T3", "Apartamento T2", "Duplex T5"
    $table->decimal('price', 12, 2); // Price in euros (stored as number, formatted for display)
    $table->integer('bedrooms'); // Number of bedrooms
    $table->integer('bathrooms'); // Number of bathrooms
    $table->decimal('area', 8, 2); // Area in m²
    $table->decimal('lot_size', 8, 2)->nullable(); // Lot size in m²
    $table->integer('year_built')->nullable(); // Year built
    $table->string('energy_rating', 1)->nullable(); // Energy rating (A, B, C, etc.)
    $table->text('description')->nullable(); // Main description
    $table->text('location_description')->nullable(); // Location-specific description
    $table->boolean('is_highlighted')->default(false); // Highlight with primary color
    $table->string('highlight_message')->nullable(); // Message for highlight (e.g., "Descida de Preço")
    $table->boolean('is_active')->default(true); // Show/hide property
    $table->foreignId('agent_id')->nullable()->constrained('users')->nullOnDelete(); // Linked user/agent
    $table->string('agent_photo')->nullable(); // Separate field for agent photo (different from user photo)
    $table->string('agent_name')->nullable(); // Agent name (can be different from user name)
    $table->decimal('agent_rating', 3, 1)->nullable(); // Agent rating (e.g., 5.6)
    $table->integer('agent_max_rating')->default(6); // Max rating (default 6)
    $table->decimal('latitude', 10, 8)->nullable(); // Latitude for map
    $table->decimal('longitude', 11, 8)->nullable(); // Longitude for map
    $table->timestamps();
    $table->softDeletes();
    
    // Indexes
    $table->index('listing_type');
    $table->index('city');
    $table->index('property_type');
    $table->index('is_active');
    $table->index('is_highlighted');
});
```

### 1.2 House Images Table (`house_images`)
```php
Schema::create('house_images', function (Blueprint $table) {
    $table->id();
    $table->foreignId('house_id')->constrained('houses')->cascadeOnDelete();
    $table->string('image_path'); // Path to image file
    $table->integer('order')->default(0); // Display order
    $table->timestamps();
    
    $table->index(['house_id', 'order']);
});
```

### 1.3 Real Estate Settings Table (`real_estate_settings`)
```php
Schema::create('real_estate_settings', function (Blueprint $table) {
    $table->id();
    $table->boolean('is_simplified_mode')->default(true); // Toggle between simplified and complete version
    $table->text('hero_text')->default('O Grupo L&F é o teu aliado'); // Hero section text
    $table->timestamps();
    
    // Only one row should exist
    $table->unique('id');
});
```

### 1.4 Real Estate Statistics Table (`real_estate_statistics`)
```php
Schema::create('real_estate_statistics', function (Blueprint $table) {
    $table->id();
    $table->string('image_path'); // Background image for the statistic card
    $table->text('text'); // Statistic text (e.g., "+8 anos no mercado")
    $table->integer('order')->default(0); // Display order (1, 2, 3)
    $table->boolean('is_active')->default(true); // Show/hide statistic
    $table->timestamps();
    
    $table->index('order');
    $table->index('is_active');
});
```

---

## 2. Roles & Permissions

### 2.1 New Role: `RealEstateManager`
- **Display Name**: "Gestor(a) de Imobiliário"
- **Purpose**: Dedicated role for managing real estate properties
- **Access**: Full CRUD access to houses management

### 2.2 Roles with Housing Management Access
The following roles should have access to housing management:
1. **RealEstateManager** (new role) - Full access
2. **CEO** - Full access
3. **SuperAdmin** - Full access
4. **AdministrativeCoordinator** - Full access
5. **MarketingDirector** - Full access

### 2.3 Permission: `manage-houses`
- Permission name: `manage-houses`
- Assigned to all roles listed above

---

## 3. Backend Structure

### 3.1 Models

#### `app/Models/House.php`
```php
class House extends Model
{
    use HasFactory, SoftDeletes;
    
    protected $fillable = [
        'title', 'listing_type', 'location', 'city', 'district',
        'property_type', 'price', 'bedrooms', 'bathrooms', 'area',
        'lot_size', 'year_built', 'energy_rating', 'description',
        'location_description', 'is_highlighted', 'highlight_message',
        'is_active', 'agent_id', 'agent_photo', 'agent_name',
        'agent_rating', 'agent_max_rating', 'latitude', 'longitude'
    ];
    
    protected $casts = [
        'price' => 'decimal:2',
        'area' => 'decimal:2',
        'lot_size' => 'decimal:2',
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
        'agent_rating' => 'decimal:1',
        'is_highlighted' => 'boolean',
        'is_active' => 'boolean',
        'year_built' => 'integer',
        'bedrooms' => 'integer',
        'bathrooms' => 'integer',
    ];
    
    // Relationships
    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }
    
    public function images()
    {
        return $this->hasMany(HouseImage::class)->orderBy('order');
    }
    
    // Accessors
    public function getFormattedPriceAttribute()
    {
        return number_format($this->price, 0, ',', '.') . '€';
    }
    
    public function getFormattedAreaAttribute()
    {
        return number_format($this->area, 0, ',', '.') . ' m²';
    }
}
```

#### `app/Models/HouseImage.php`
```php
class HouseImage extends Model
{
    use HasFactory;
    
    protected $fillable = ['house_id', 'image_path', 'order'];
    
    public function house()
    {
        return $this->belongsTo(House::class);
    }
}
```

#### `app/Models/RealEstateSetting.php`
```php
class RealEstateSetting extends Model
{
    use HasFactory;
    
    protected $fillable = ['is_simplified_mode', 'hero_text'];
    
    protected $casts = [
        'is_simplified_mode' => 'boolean',
    ];
    
    /**
     * Get the single settings instance (singleton pattern)
     */
    public static function getSettings()
    {
        return static::firstOrCreate(['id' => 1], [
            'is_simplified_mode' => true,
            'hero_text' => 'O Grupo L&F é o teu aliado',
        ]);
    }
}
```

#### `app/Models/RealEstateStatistic.php`
```php
class RealEstateStatistic extends Model
{
    use HasFactory;
    
    protected $fillable = ['image_path', 'text', 'order', 'is_active'];
    
    protected $casts = [
        'is_active' => 'boolean',
        'order' => 'integer',
    ];
    
    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('order');
    }
}
```

### 3.2 Controllers

#### `app/Http/Controllers/RealEstateController.php`
- `index()` - List all properties (public) - checks simplified_mode setting
- `show($id)` - Show property details (public)
- `search()` - Search/filter properties (public) - only available in complete mode
- `favorites()` - Show favorites page (public)

#### `app/Http/Controllers/Admin/HouseController.php`
- `index()` - List all houses (admin)
- `create()` - Show create form
- `store()` - Store new house
- `edit($id)` - Show edit form
- `update($id)` - Update house
- `destroy($id)` - Delete house
- `toggleActive($id)` - Toggle active status

#### `app/Http/Controllers/Admin/RealEstateSettingsController.php`
- `index()` - Show settings page (admin)
- `update()` - Update settings (simplified mode, hero text)
- `updateStatistics()` - Update statistics (CRUD operations)

### 3.3 Middleware

#### `app/Http/Middleware/HousingManagementAccess.php`
```php
class HousingManagementAccess
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        
        if (!$user) {
            return redirect()->route('login');
        }
        
        $allowedRoles = [
            'RealEstateManager',
            'CEO',
            'SuperAdmin',
            'AdministrativeCoordinator',
            'MarketingDirector'
        ];
        
        if (!$user->hasAnyRole($allowedRoles)) {
            return redirect()->route('homepage')
                ->with('error', 'Não tem permissão para aceder à gestão de imobiliário.');
        }
        
        return $next($request);
    }
}
```

---

## 4. Frontend Structure

### 4.1 Public Pages (No Changes Needed)
- `resources/js/Pages/RealEstate.jsx` - Main listing page (update to use API)
- `resources/js/Pages/PropertyDetails.jsx` - Property details page (update to use API)

### 4.2 New Admin Pages

#### `resources/js/Pages/Admin/Houses/Index.jsx`
- List all houses with filters
- Actions: Edit, Delete, Toggle Active
- Search and filter functionality

#### `resources/js/Pages/Admin/Houses/Create.jsx`
- Form to create new house
- Image upload (multiple images)
- Agent selection dropdown
- Highlight checkbox + message field

#### `resources/js/Pages/Admin/Houses/Edit.jsx`
- Form to edit existing house
- Same fields as Create

#### `resources/js/Pages/Admin/RealEstateSettings.jsx`
- Toggle for simplified/complete mode
- Hero text editor
- Statistics management:
  - List all statistics (3 cards)
  - Edit each statistic (image + text)
  - Reorder statistics
  - Toggle active/inactive

### 4.3 Favorites Functionality

#### Local Storage Implementation
- Store favorites in `localStorage` as array of house IDs
- Key: `realEstateFavorites`
- Show favorites page link in navigation when favorites exist
- Warning message: "Os favoritos são guardados localmente no seu navegador."

#### New Page: `resources/js/Pages/Favorites.jsx`
- Display favorited properties
- Remove from favorites functionality
- Warning banner about local storage

### 4.4 Updates to Existing Pages

#### `resources/js/Pages/RealEstate.jsx`
- Replace dummy data with API call
- **Simplified Mode** (when `is_simplified_mode = true`):
  - Hide search form and filters
  - Show only "Novidades" section (newest houses)
  - No search functionality
- **Complete Mode** (when `is_simplified_mode = false`):
  - Show full search form
  - Show filters sidebar
  - Show search results section
  - Show "Novidades" section
- Hero text: Use `hero_text` from settings (default: "O Grupo L&F é o teu aliado")
- Statistics section: Load from `real_estate_statistics` table (ordered by `order`)
  - Default statistics:
    - Card 1: "+8 anos no mercado"
    - Card 2: "+400 pessoas rede L&F"
    - Card 3: "Casas em todo o país"
- Update "Fala connosco" link to WhatsApp:
  - Change from `mailto:` to WhatsApp link: `https://wa.me/351912653866`
- Add favorites page link in header/navigation when favorites exist

---

## 5. Routes

### 5.1 Public Routes
```php
Route::get('/imobiliario', [RealEstateController::class, 'index'])->name('real-estate');
Route::get('/imobiliario/{id}', [RealEstateController::class, 'show'])->name('property-details');
Route::get('/imobiliario/search', [RealEstateController::class, 'search'])->name('real-estate.search');
Route::get('/favoritos', [RealEstateController::class, 'favorites'])->name('favorites');
```

### 5.2 Admin Routes
```php
Route::middleware(['auth', 'housing-management-access'])->prefix('admin/houses')->name('admin.houses.')->group(function () {
    Route::get('/', [HouseController::class, 'index'])->name('index');
    Route::get('/create', [HouseController::class, 'create'])->name('create');
    Route::post('/', [HouseController::class, 'store'])->name('store');
    Route::get('/{id}/edit', [HouseController::class, 'edit'])->name('edit');
    Route::put('/{id}', [HouseController::class, 'update'])->name('update');
    Route::delete('/{id}', [HouseController::class, 'destroy'])->name('destroy');
    Route::patch('/{id}/toggle-active', [HouseController::class, 'toggleActive'])->name('toggle-active');
});

Route::middleware(['auth', 'housing-management-access'])->prefix('admin/real-estate')->name('admin.real-estate.')->group(function () {
    Route::get('/settings', [RealEstateSettingsController::class, 'index'])->name('settings');
    Route::put('/settings', [RealEstateSettingsController::class, 'update'])->name('settings.update');
    Route::get('/statistics', [RealEstateSettingsController::class, 'statistics'])->name('statistics');
    Route::post('/statistics', [RealEstateSettingsController::class, 'storeStatistic'])->name('statistics.store');
    Route::put('/statistics/{id}', [RealEstateSettingsController::class, 'updateStatistic'])->name('statistics.update');
    Route::delete('/statistics/{id}', [RealEstateSettingsController::class, 'destroyStatistic'])->name('statistics.destroy');
});
```

---

## 6. Homepage Integration

### 6.1 Add to Administrative Area
Add new responsibility cards in `AdministrationResponsibilities.jsx`:

#### Houses Management Card
- **Title**: "Casas"
- **Icon**: House/Property icon
- **Route**: `admin.houses.index`
- **Visible to**: RealEstateManager, CEO, SuperAdmin, AdministrativeCoordinator, MarketingDirector

#### Settings Card
- **Title**: "Configurações Imobiliário"
- **Icon**: Settings/Gear icon
- **Route**: `admin.real-estate.settings`
- **Visible to**: RealEstateManager, CEO, SuperAdmin, AdministrativeCoordinator, MarketingDirector

---

## 7. Database Seeders

### 7.1 Roles Seeder Update
Add `RealEstateManager` role to `RolesSeeder.php`

### 7.2 Users Seeder
Create `RealEstateUsersSeeder.php`:
- Create 2-3 users with `RealEstateManager` role
- Example users:
  - Name: "Maria Silva", Email: "maria.silva@lfimovida.pt"
  - Name: "João Santos", Email: "joao.santos@lfimovida.pt"

### 7.3 Houses Seeder
Create `HousesSeeder.php`:
- Seed 5-8 houses based on current dummy data structure
- Link some houses to created users (agent_id)
- Include variety: buy/rent, different cities, different property types
- Include some with `is_highlighted = true` and `highlight_message = "Descida de Preço"`

### 7.4 Real Estate Settings Seeder
Create `RealEstateSettingsSeeder.php`:
- Create default settings row:
  - `is_simplified_mode = true` (start with simplified mode)
  - `hero_text = "O Grupo L&F é o teu aliado"`

### 7.5 Real Estate Statistics Seeder
Create `RealEstateStatisticsSeeder.php`:
- Create 3 default statistics:
  1. Image: `img/house/house-2.png`, Text: "+8 anos no mercado", Order: 1
  2. Image: `img/house/house-3.png`, Text: "+400 pessoas rede L&F", Order: 2
  3. Image: (no image, use secondary background), Text: "Casas em todo o país", Order: 3

---

## 8. Image Storage

### 8.1 Storage Structure
- Store images in: `storage/app/public/houses/{house_id}/`
- Use Laravel's `Storage` facade for file handling
- Support multiple images per house
- First image is the main/featured image

### 8.2 Image Upload
- Use Laravel's file upload handling
- Validate: max size, image types (jpg, png, webp)
- Generate thumbnails if needed

---

## 9. API Response Format

### 9.1 List Properties
```json
{
  "data": [
    {
      "id": 1,
      "listing_type": "buy",
      "location": "Pt - Vila Real, Parada de Cunhos",
      "city": "Vila Real",
      "property_type": "Moradia T3",
      "price": 240000,
      "formatted_price": "240.000€",
      "bedrooms": 3,
      "bathrooms": 2,
      "area": 108,
      "formatted_area": "108 m²",
      "images": [
        "/storage/houses/1/image1.jpg",
        "/storage/houses/1/image2.jpg"
      ],
      "agent": {
        "id": 1,
        "name": "Manuel Tão",
        "photo": "/storage/agents/agent-photo.jpg"
      },
      "agent_photo": "/storage/agents/agent-photo.jpg",
      "agent_name": "Manuel Tão",
      "is_highlighted": true,
      "highlight_message": "Descida de Preço",
      "coordinates": {
        "lat": 41.2953,
        "lng": -7.7453
      }
    }
  ],
  "meta": {
    "total": 24,
    "per_page": 12,
    "current_page": 1
  }
}
```

---

## 10. Implementation Checklist

### Phase 1: Database & Models
- [ ] Create `houses` migration
- [ ] Create `house_images` migration
- [ ] Create `real_estate_settings` migration
- [ ] Create `real_estate_statistics` migration
- [ ] Create `House` model
- [ ] Create `HouseImage` model
- [ ] Create `RealEstateSetting` model
- [ ] Create `RealEstateStatistic` model
- [ ] Update `RolesSeeder` with `RealEstateManager`
- [ ] Create `RealEstateUsersSeeder`
- [ ] Create `HousesSeeder`
- [ ] Create `RealEstateSettingsSeeder`
- [ ] Create `RealEstateStatisticsSeeder`

### Phase 2: Backend Controllers & Routes
- [ ] Create `RealEstateController` (public) - handle simplified/complete mode
- [ ] Create `Admin/HouseController` (admin)
- [ ] Create `Admin/RealEstateSettingsController` (admin)
- [ ] Create `HousingManagementAccess` middleware
- [ ] Register routes
- [ ] Add image upload handling

### Phase 3: Frontend Admin
- [ ] Create `Admin/Houses/Index.jsx`
- [ ] Create `Admin/Houses/Create.jsx`
- [ ] Create `Admin/Houses/Edit.jsx`
- [ ] Create `Admin/RealEstateSettings.jsx`
- [ ] Add houses and settings cards to `AdministrationResponsibilities.jsx`
- [ ] Add permission check utility

### Phase 4: Frontend Public Updates
- [ ] Update `RealEstate.jsx` to use API
  - [ ] Implement simplified mode (hide search, show only novidades)
  - [ ] Implement complete mode (full search/filter)
  - [ ] Load hero text from settings
  - [ ] Load statistics from API
- [ ] Update `PropertyDetails.jsx` to use API
- [ ] Change "Fala connosco" to WhatsApp link
- [ ] Implement favorites (localStorage)
- [ ] Create `Favorites.jsx` page
- [ ] Add favorites link to navigation

### Phase 5: Testing & Polish
- [ ] Test CRUD operations
- [ ] Test image uploads
- [ ] Test favorites functionality
- [ ] Test permissions
- [ ] Test search/filter
- [ ] Verify seeded data

---

## 11. Notes

### 11.1 Agent Photo vs User Photo
- `agent_photo` field is separate from user's profile photo
- Allows different photo for real estate listings vs user profile
- If `agent_photo` is null, can fallback to user's photo if `agent_id` is set

### 11.2 Highlight Feature
- `is_highlighted`: Boolean checkbox
- `highlight_message`: Text field (e.g., "Descida de Preço")
- When highlighted, property card uses primary color background
- Message appears as badge on property card

### 11.3 Favorites
- Stored in browser localStorage only
- No backend storage (as per requirements)
- Warning message displayed on favorites page
- Favorites page only visible when at least one favorite exists

### 11.4 Statistics Management
- Statistics are now managed in the backoffice
- Default statistics:
  - "+8 anos no mercado"
  - "+400 pessoas rede L&F"
  - "Casas em todo o país"
- Each statistic has:
  - Background image (optional)
  - Text content
  - Display order
  - Active/inactive toggle
- Statistics are loaded from `real_estate_statistics` table

### 11.5 Simplified vs Complete Mode
- **Simplified Mode** (`is_simplified_mode = true`):
  - No search form
  - No filters
  - Only shows "Novidades" section (newest houses)
  - Simpler, cleaner interface for when there are few houses
- **Complete Mode** (`is_simplified_mode = false`):
  - Full search form
  - Advanced filters sidebar
  - Search results section
  - "Novidades" section
  - Full-featured interface

### 11.6 Hero Text Management
- Hero text is managed in backoffice settings
- Default: "O Grupo L&F é o teu aliado"
- Previous text "O Grupo L&F tem propriedades para venda em +19 países" moved to backoffice for future use

---

## 12. WhatsApp Integration

### 12.1 "Fala Connosco" Link
- Current: `mailto:geral@lfimovida.pt?subject=...`
- New: `https://wa.me/351912653866`
- Can include pre-filled message: `https://wa.me/351912653866?text=Olá, gostaria de obter mais informações sobre as propriedades disponíveis.`

---

## Review Points

1. **Database Schema**: Is the structure appropriate? Any missing fields?
2. **Roles & Permissions**: Are the selected roles correct?
3. **Agent Photo**: Separate field vs using user photo - is this the right approach?
4. **Highlight Feature**: Checkbox + message field sufficient?
5. **Favorites**: Local storage only - confirm this is acceptable?
6. **Statistics**: Are the new numbers correct? Should they be editable in backoffice?
7. **WhatsApp**: Is the phone number correct?
8. **Seeded Data**: How many houses/users should be pre-created?
9. **Simplified Mode**: Default to simplified mode initially?
10. **Hero Text**: Is "O Grupo L&F é o teu aliado" the correct default text?

