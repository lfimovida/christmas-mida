<?php

namespace App\Enums;

enum IdentityDocumentTypeEnum: string
{
    case CC = 'cc';
    case PASSPORT = 'passport';
    case TITULO_RESIDENCIA = 'titulo_residencia';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::CC => 'Cartão de Cidadão',
            self::PASSPORT => 'Passaporte',
            self::TITULO_RESIDENCIA => 'Título de Residência',
            self::OTHER => 'Outro',
        };
    }

    /**
     * Check if this document type requires both front and back sides
     */
    public function requiresTwoSides(): bool
    {
        return match ($this) {
            self::CC => true,
            self::PASSPORT => false,
            self::TITULO_RESIDENCIA => false,
            self::OTHER => false,
        };
    }

    /**
     * Get valid side values for this document type
     */
    public function getValidSides(): array
    {
        if ($this->requiresTwoSides()) {
            return ['front', 'back'];
        }
        return ['single'];
    }

    /**
     * Get all enum values as array
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Get all enum cases with labels
     */
    public static function options(): array
    {
        return array_map(
            fn($case) => ['value' => $case->value, 'label' => $case->label()],
            self::cases()
        );
    }
}


