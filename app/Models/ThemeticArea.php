<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ThemeticArea extends Model
{
    use HasFactory;
    protected $table = "thematic_area";

    public const DEFAULT_ICON = 'fa-pen';

    public function subthemes(){
        return $this->hasMany(SubThemeticArea::class,"thematic_area_id","id");
    }

    public function getIconAttribute($value): string
    {
        return self::normalizeIcon($value);
    }

    public function setIconAttribute($value): void
    {
        $this->attributes['icon'] = self::normalizeIcon($value);
    }

    /**
     * Empty / accidental Select2 first-option values fall back to the pen icon.
     */
    public static function normalizeIcon(mixed $value): string
    {
        $icon = self::extractFaName((string) ($value ?? ''));

        // Only names the shipped solid font can draw; brand picks like
        // fa-accusoft/fa-amilia rendered as missing-glyph boxes on the cards.
        if ($icon === null || $icon === 'fa-ad' || ! \App\Support\FontAwesomeIcons::solidExists($icon)) {
            return self::DEFAULT_ICON;
        }

        return $icon;
    }

    /** Pull the fa-… token out of whatever was stored ("fa fa-pen", "fas fa-pen", "pen"). */
    public static function extractFaName(string $value): ?string
    {
        foreach (preg_split('/\s+/', strtolower(trim($value)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (preg_match('/^fa-[a-z0-9][a-z0-9-]*$/', $token)) {
                return $token;
            }
        }

        $single = strtolower(trim($value));
        if ($single !== '' && preg_match('/^[a-z0-9][a-z0-9-]*$/', $single)) {
            return 'fa-'.$single;
        }

        return null;
    }

    public function getDescriptionAttribute($value)
    {
        return normalize_multilingual_text(is_string($value) ? $value : (string) $value);
    }

    public function setDescriptionAttribute($value): void
    {
        $this->attributes['description'] = normalize_multilingual_text(is_string($value) ? $value : (string) $value);
    }

    public function getDetailedDescriptionAttribute($value)
    {
        if ($value === null || $value === '') {
            return $value;
        }

        return normalize_multilingual_text(is_string($value) ? $value : (string) $value);
    }

    public function setDetailedDescriptionAttribute($value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['detailed_description'] = null;

            return;
        }

        $this->attributes['detailed_description'] = normalize_multilingual_text(is_string($value) ? $value : (string) $value);
    }
}
