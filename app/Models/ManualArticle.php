<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ManualArticle extends Model
{
    public const PRIVILEGED_ROLES = [
        'CEO', 'SuperAdmin', 'FinancialDirector', 'OperationsDirector',
        'MarketingDirector', 'AcademyDirector', 'Trainer',
    ];

    use HasFactory;

    protected $fillable = [
        'slug',
        'seed_slug',
        'title',
        'category',
        'feature_key',
        'summary',
        'body',
        'is_general',
        'include_in_mida',
        'status',
        'order',
        'created_by',
        'updated_by',
        'admin_edited_at',
    ];

    protected $casts = [
        'is_general' => 'boolean',
        'include_in_mida' => 'boolean',
        'order' => 'integer',
        'admin_edited_at' => 'datetime',
    ];

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'manual_article_role', 'article_id', 'role_id');
    }

    public function images()
    {
        return $this->hasMany(ManualImage::class, 'article_id')->orderBy('order');
    }

    public function chunks()
    {
        return $this->hasMany(ManualArticleChunk::class, 'article_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    public function isVisibleTo(?User $user): bool
    {
        if (! $user || ! $this->isPublished()) {
            return false;
        }

        return $this->is_general || $user->hasAnyRole(self::PRIVILEGED_ROLES)
            || $this->roles->pluck('name')->intersect($user->roles->pluck('name'))->isNotEmpty();
    }

    public function scopePublished($query)
    {
        return $query->where('status', 'published');
    }
}
