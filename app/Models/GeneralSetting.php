<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class GeneralSetting extends Model
{
    use HasFactory;

    public const VH_EURIBOR_RULE = 'nullable|numeric|min:0|max:5';

    protected $casts = ['vh_euribor_revision' => 'integer'];

    public static function vhEuriborRevision(?self $setting): int
    {
        $revision = $setting?->getAttribute('vh_euribor_revision');
        if (! is_int($revision) || $revision < 0) {
            throw new RuntimeException('A revisão VH requer a migration e uma linha válida.');
        }

        return $revision;
    }

    /**
     * A housing Euribor change bumps `vh_euribor_revision` under a row lock, which only means
     * something on InnoDB. On MyISAM (DEV is a prod dump) the change is refused.
     */
    public static function vhEuriborWritable(): bool
    {
        $engine = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'general_settings')->value('ENGINE');

        return strtolower((string) $engine) === 'innodb';
    }

    /** Version of the same row snapshot shown by the form or locked by a writer. */
    public static function vhEuriborVersion(?self $setting): string
    {
        return hash('sha256', json_encode([
            'vh-revision-v2', $setting?->id, self::vhEuriborRevision($setting), $setting?->value,
        ], JSON_THROW_ON_ERROR));
    }

    protected $fillable = [
        'key',
        'value',
        'type',
        'description',
    ];

    /**
     * Get a setting value by key
     * 
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function getValue(string $key, $default = null)
    {
        $setting = self::where('key', $key)->first();
        
        if (!$setting) {
            return $default;
        }

        return self::castValue($setting->value, $setting->type);
    }

    /**
     * Set a setting value by key
     * 
     * @param string $key
     * @param mixed $value
     * @return bool
     */
    public static function setValue(string $key, $value): bool
    {
        $setting = self::where('key', $key)->first();
        
        if (!$setting) {
            return false;
        }

        // Convert value to string for storage
        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        } elseif (is_array($value)) {
            $value = json_encode($value);
        }

        if ($key === 'vh_default_euribor') {
            // LF-100579: the Definições Gerais form sends the Euribor on EVERY save. Checking the
            // engine first made an unchanged value throw on MyISAM (DEV, a prod dump), so saving
            // the Mida voice, or any other field, returned 500. Nothing to write needs no revision.
            if ($setting->value === (string) $value) {
                return true;
            }
            if (! self::vhEuriborWritable()) {
                throw new RuntimeException('A revisão VH requer general_settings em InnoDB.');
            }

            return DB::transaction(function () use ($key, $value) {
                $row = self::where('key', $key)->lockForUpdate()->firstOrFail();
                $revision = self::vhEuriborRevision($row);
                if ($row->value === (string) $value) {
                    return true;
                }
                if ($revision === PHP_INT_MAX) {
                    throw new RuntimeException('A revisão VH atingiu o limite suportado.');
                }
                $row->value = (string) $value;
                $row->vh_euribor_revision = $revision + 1;

                return $row->saveOrFail();
            });
        }

        $setting->value = (string) $value;
        return $setting->save();
    }

    /**
     * Cast value to its proper type
     * 
     * @param string|null $value
     * @param string $type
     * @return mixed
     */
    protected static function castValue(?string $value, string $type)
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

    /**
     * Check if CC upload is mandatory for proposals
     *
     * @return bool
     */
    public static function isCCUploadMandatory(): bool
    {
        return self::getValue('cc_upload_mandatory', true);
    }

    /**
     * Whether the CC upload step is mandatory when EMITTING a funding proposal.
     * Separate from the global flag (which also covers insurance) so funding can
     * be made optional without touching insurance. Defaults to false (optional).
     */
    public static function isCCUploadMandatoryFunding(): bool
    {
        return self::getValue('cc_upload_mandatory_funding', false);
    }

    /**
     * LF-1145 — what the Mapa de Simulações asks Real Vida for when it quotes
     * OUR life insurance: the optional covers and whether the insured capital
     * follows the loan. Defaults = the "Solução Recomendada … com Doenças
     * Graves" of Real Vida's simulator, which is what the GCs' manual quotes to
     * clients carry (GC 202: 30,34 €, GC 234: 7,22 € — reproduced to the cent).
     * Editable in Admin → Configurações Gerais, no deploy needed.
     *
     * @return array{itp60: bool, doencas_graves: bool, update_capital: bool}
     */
    public static function lifeQuoteOptions(): array
    {
        return [
            'itp60' => (bool) self::getValue('life_quote_itp60', true),
            'doencas_graves' => (bool) self::getValue('life_quote_doencas_graves', true),
            'update_capital' => (bool) self::getValue('life_quote_update_capital', true),
        ];
    }

    /**
     * Which source drives commission generation:
     *   - 'xls'    : the 5 xls importers (legacy).
     *   - 'pdf'    : the RVS PDF importer (cobrados + anulados ignored).
     *   - 'hybrid' : PDF if uploaded, otherwise xls. Safe rollout default.
     */
    public static function getCommissionSource(): string
    {
        $value = self::getValue('commission_source', 'hybrid');
        return in_array($value, ['xls', 'pdf', 'hybrid'], true) ? $value : 'hybrid';
    }

    /**
     * Get the list of published commission months as an array of ['year' => Y, 'month' => M].
     */
    public static function getPublishedCommissionMonths(): array
    {
        $value = self::getValue('commissions_published_months', []);
        return is_array($value) ? $value : [];
    }

    /**
     * Check whether commissions for a specific month/year have been published to the team.
     */
    public static function isCommissionMonthPublished(int $year, int $month): bool
    {
        foreach (self::getPublishedCommissionMonths() as $entry) {
            if ((int) ($entry['year'] ?? 0) === $year && (int) ($entry['month'] ?? 0) === $month) {
                return true;
            }
        }
        return false;
    }

    /**
     * Mark a given commission month as published (visible to the team).
     */
    public static function publishCommissionMonth(int $year, int $month): void
    {
        $months = self::getPublishedCommissionMonths();
        foreach ($months as $entry) {
            if ((int) ($entry['year'] ?? 0) === $year && (int) ($entry['month'] ?? 0) === $month) {
                return; // already published
            }
        }
        $months[] = ['year' => $year, 'month' => $month];
        self::upsertSetting('commissions_published_months', json_encode($months), 'json');
    }

    /**
     * Mark a given commission month as not published (hidden from the team again).
     */
    public static function unpublishCommissionMonth(int $year, int $month): void
    {
        $months = array_values(array_filter(
            self::getPublishedCommissionMonths(),
            fn($entry) => !((int) ($entry['year'] ?? 0) === $year && (int) ($entry['month'] ?? 0) === $month)
        ));
        self::upsertSetting('commissions_published_months', json_encode($months), 'json');
    }

    /**
     * Upsert a setting (create if it does not exist, update otherwise).
     */
    protected static function upsertSetting(string $key, string $value, string $type, ?string $description = null): void
    {
        $setting = self::firstOrNew(['key' => $key]);
        $setting->value = $value;
        $setting->type = $type;
        if ($description !== null) {
            $setting->description = $description;
        }
        $setting->save();
    }
}
