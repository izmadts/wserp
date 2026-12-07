<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Category extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
        'parent_id',
        'is_active'
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    // Auto generate slug
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($category) {
            $category->slug = static::uniqueSlug($category->name);
        });

        static::updating(function ($category) {
            $category->slug = static::uniqueSlug($category->name, $category->id);
        });
    }

    // `name` is validated unique, but different names can still produce the
    // same slug ("Spice's" / "Spices", or any two Urdu-only names, which
    // Str::slug() turns into ""), and categories.slug has a DB unique index -
    // that crashed live on 2026-08-28. Slug is display-only (no lookups by
    // it), so suffixing -2, -3... on a clash is safe.
    protected static function uniqueSlug(?string $name, $ignoreId = null): string
    {
        $base = Str::slug((string) $name) ?: 'category';
        $slug = $base;
        $i = 2;

        while (static::where('slug', $slug)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }

    // Parent category
    public function parent()
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    // Child categories
    public function children()
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    // Products in this category
    public function products()
    {
        return $this->hasMany(Product::class);
    }

    // Scope for active categories
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
