<?php

namespace App\Support;

use horstoeko\zugferd\codelistsenum\ZugferdCountryCodes;

/**
 * Maps free-text country values (customers.country is free text, prod holds
 * e.g. "Deutschland") to ISO 3166-1 alpha-2 codes for the e-invoice XML.
 */
class CountryCode
{
    /** Lower-case names and common abbreviations => ISO alpha-2 */
    private const ALIASES = [
        'deutschland' => 'DE', 'germany' => 'DE', 'allemagne' => 'DE', 'germania' => 'DE', 'alemania' => 'DE', 'brd' => 'DE', 'deu' => 'DE',
        'österreich' => 'AT', 'oesterreich' => 'AT', 'austria' => 'AT', 'autriche' => 'AT', 'aut' => 'AT',
        'schweiz' => 'CH', 'switzerland' => 'CH', 'suisse' => 'CH', 'svizzera' => 'CH', 'suiza' => 'CH', 'che' => 'CH',
        'liechtenstein' => 'LI',
        'luxemburg' => 'LU', 'luxembourg' => 'LU',
        'frankreich' => 'FR', 'france' => 'FR', 'francia' => 'FR',
        'italien' => 'IT', 'italy' => 'IT', 'italia' => 'IT', 'italie' => 'IT',
        'spanien' => 'ES', 'spain' => 'ES', 'españa' => 'ES', 'espana' => 'ES', 'espagne' => 'ES',
        'niederlande' => 'NL', 'netherlands' => 'NL', 'the netherlands' => 'NL', 'holland' => 'NL', 'nederland' => 'NL', 'pays-bas' => 'NL',
        'belgien' => 'BE', 'belgium' => 'BE', 'belgique' => 'BE', 'belgië' => 'BE',
        'dänemark' => 'DK', 'daenemark' => 'DK', 'denmark' => 'DK', 'danmark' => 'DK',
        'polen' => 'PL', 'poland' => 'PL', 'polska' => 'PL',
        'tschechien' => 'CZ', 'czechia' => 'CZ', 'czech republic' => 'CZ',
        'schweden' => 'SE', 'sweden' => 'SE', 'sverige' => 'SE',
        'norwegen' => 'NO', 'norway' => 'NO', 'norge' => 'NO',
        'finnland' => 'FI', 'finland' => 'FI', 'suomi' => 'FI',
        'irland' => 'IE', 'ireland' => 'IE',
        'portugal' => 'PT',
        'griechenland' => 'GR', 'greece' => 'GR',
        'ungarn' => 'HU', 'hungary' => 'HU',
        'kroatien' => 'HR', 'croatia' => 'HR',
        'slowenien' => 'SI', 'slovenia' => 'SI',
        'slowakei' => 'SK', 'slovakia' => 'SK',
        'rumänien' => 'RO', 'rumaenien' => 'RO', 'romania' => 'RO',
        'bulgarien' => 'BG', 'bulgaria' => 'BG',
        'vereinigtes königreich' => 'GB', 'großbritannien' => 'GB', 'grossbritannien' => 'GB', 'united kingdom' => 'GB', 'great britain' => 'GB', 'england' => 'GB', 'uk' => 'GB',
        'usa' => 'US', 'united states' => 'US', 'united states of america' => 'US', 'vereinigte staaten' => 'US',
        'kanada' => 'CA', 'canada' => 'CA',
    ];

    /**
     * ISO alpha-2 code for a free-text country, or null when unknown/empty.
     */
    public static function resolve(?string $value): ?string
    {
        $normalized = mb_strtolower(trim((string) $value));
        if ($normalized === '') {
            return null;
        }

        if (isset(self::ALIASES[$normalized])) {
            return self::ALIASES[$normalized];
        }

        return self::isValid($normalized) ? strtoupper($normalized) : null;
    }

    /**
     * True for an ISO 3166-1 alpha-2 code (case-insensitive).
     */
    public static function isValid(string $code): bool
    {
        return strlen($code) === 2 && ZugferdCountryCodes::tryFrom(strtoupper($code)) !== null;
    }
}
