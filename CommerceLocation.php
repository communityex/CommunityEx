<?php
declare(strict_types=1);

// A trusted web-server GeoIP module sets the country after proxy resolution.
// Ignore HTTP_* headers and store neither the client's IP nor this hint.
function commerceCountry(array $server): ?string {
    if (getenv('CX_COMMERCE_GEOIP')!=='1') return null;
    $country=$server['GEOIP_COUNTRY_CODE']??'';
    if (!is_string($country) || !preg_match('/^[A-Z]{2}$/D',$country) || in_array($country,['XX','ZZ','EU','AP'],true)) return null;
    return $country;
}
function commerceLocationNotice(): void {
    $country=commerceCountry($_SERVER);
    if (!$country || setting('commerce_country_hint','show')!=='show') return;
    $name=class_exists(Locale::class)?Locale::getDisplayRegion('en_'.$country,cxLocale()):$country;
    echo '<p class="muted">'.cxHtml('Estimated country from your connection').' · '.esc($name?:$country).
        '. '.cxHtml('Check your billing country at checkout. Your IP address does not determine the tax charged.').'</p>';
}
