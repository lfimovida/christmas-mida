<?php

namespace App\Services\Mida;

use Illuminate\Support\Str;

class MidaDreRelevancePolicy
{
    /**
     * Apply the LF-specific, deliberately conservative DRE relevance rules.
     *
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    public function categories(array $item): array
    {
        return match ($item['series'] ?? null) {
            'I' => $this->seriesOneCategories($item),
            'II' => ($item['part'] ?? null) === 'E' ? $this->seriesTwoPartECategories($item) : [],
            default => [],
        };
    }

    /** @param array<string, mixed> $item */
    public function isRelevant(array $item): bool
    {
        return $this->categories($item) !== [];
    }

    /** @param array<string, mixed> $item
     * @return list<string>
     */
    private function seriesOneCategories(array $item): array
    {
        $allowedTypes = (array) config('services.mida.dre.relevance.series_i.allowed_document_types', []);
        if (! in_array($item['document_type'] ?? null, $allowedTypes, true)) {
            return [];
        }

        $haystack = $this->normalize(($item['document_title'] ?? '').' '.($item['description'] ?? ''));
        $matches = [];
        foreach ((array) config('services.mida.dre.relevance.series_i.topics', []) as $category => $terms) {
            foreach ((array) $terms as $term) {
                if (str_contains($haystack, $this->normalize((string) $term))) {
                    $matches[] = (string) $category;
                    break;
                }
            }
        }

        return array_values(array_unique($matches));
    }

    /** @param array<string, mixed> $item
     * @return list<string>
     */
    private function seriesTwoPartECategories(array $item): array
    {
        $institution = (string) ($item['origin_institution'] ?? '');
        $rules = (array) config('services.mida.dre.relevance.series_ii_e.institutions.'.$institution, []);
        if ($rules === [] || ! in_array($item['document_type'] ?? null, (array) ($rules['allowed_document_types'] ?? []), true)) {
            return [];
        }

        $haystack = $this->normalize(($item['document_title'] ?? '').' '.($item['description'] ?? ''));
        foreach ((array) ($rules['excluded_terms'] ?? []) as $term) {
            if (str_contains($haystack, $this->normalize((string) $term))) {
                return [];
            }
        }

        $requiredTerms = (array) ($rules['required_terms'] ?? []);
        if ($requiredTerms !== []) {
            $matched = false;
            foreach ($requiredTerms as $term) {
                if (str_contains($haystack, $this->normalize((string) $term))) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                return [];
            }
        }

        return [(string) ($rules['category'] ?? 'regulatory')];
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(Str::ascii(preg_replace('/\s+/u', ' ', trim($value))));
    }
}
