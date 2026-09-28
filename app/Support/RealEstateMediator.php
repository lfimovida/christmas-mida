<?php

namespace App\Support;

/**
 * The real-estate mediation identity, read from one place — the counterpart of
 * CreditIntermediary for the real-estate emails and public pages.
 *
 * The content lives in config/real_estate_mediator.php; this class owns the
 * composition of the legal sentence so the email footer and the site footer
 * cannot word it differently.
 */
class RealEstateMediator
{
    /**
     * As the front end consumes it (shared Inertia prop `realEstateMediator`).
     *
     * @return array<string, string|null>
     */
    public static function all(): array
    {
        return [
            'entity' => (string) config('real_estate_mediator.entity'),
            'nif' => (string) config('real_estate_mediator.nif'),
            'address' => (string) config('real_estate_mediator.address'),
            'mapsUrl' => (string) config('real_estate_mediator.maps_url'),
            'email' => (string) config('real_estate_mediator.email'),
            'phone' => (string) config('real_estate_mediator.phone'),
            'phoneE164' => (string) config('real_estate_mediator.phone_e164'),
            'whatsapp' => (string) config('real_estate_mediator.whatsapp'),
            'amiLicense' => config('real_estate_mediator.ami_license') ?: null,
            'disclosure' => self::disclosure(),
        ];
    }

    /** The legal line; the AMI licence is appended only once it is known. */
    public static function disclosure(): string
    {
        $sentence = sprintf(
            'Mediação Imobiliária: serviços prestados por %s (NIF %s). Sede: %s.',
            config('real_estate_mediator.entity'),
            config('real_estate_mediator.nif'),
            config('real_estate_mediator.address'),
        );

        if ($ami = config('real_estate_mediator.ami_license')) {
            $sentence .= ' Licença AMI n.º ' . $ami . '.';
        }

        return $sentence;
    }
}
