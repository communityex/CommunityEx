<?php
declare(strict_types=1);

function adSensePublisherValid(string $publisher): bool {
    return preg_match('/^ca-pub-[0-9]{16}$/D',$publisher)===1;
}

function adSenseAvailable(): bool {
    return !defined('HOSTED_GAME') && !defined('HOSTED_PATH') && !Assurance::restricted();
}

function adSensePublisher(): string {
    // An invalid or deliberately empty override keeps network ads off.
    $server=getenv('CX_ADSENSE_PUBLISHER');
    return $server===false?setting('adsense_publisher'):$server;
}

// Only a trusted server-side consent integration can enable the vendor.
// HTTP headers and unverified visitor cookies never grant consent here.
function adSensePermitted(array $request, string $publisher): bool {
    return adSensePublisherValid($publisher)
        && ($request['CX_ADS_CONSENT']??null)==='granted'
        && ($request['HTTP_SEC_GPC']??null)!=='1'
        && ($request['HTTP_DNT']??null)!=='1'
        && ($request['REQUEST_METHOD']??'')==='GET';
}

function adSenseSlot(string $slot): string {
    global $me,$route,$secure,$adNonce;
    if (!$secure || $me || !in_array($route,['home','board'],true) || !adSenseAvailable()
        || !preg_match('/^[0-9]{10}$/D',$slot)) return '';
    $publisher=adSensePublisher();
    if (!adSensePermitted($_SERVER,$publisher)) return '';
    $first=empty($adNonce);
    $adNonce??=base64_encode(random_bytes(24));
    $loader=$first?'<script async nonce="'.$adNonce.'" src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client='.$publisher.'" crossorigin="anonymous"></script>':'';
    return $loader.'<ins class="adsbygoogle" style="display:block" data-ad-client="'.$publisher.'" data-ad-slot="'.$slot.
        '" data-ad-format="auto" data-full-width-responsive="true"></ins><script nonce="'.$adNonce.'">(window.adsbygoogle=window.adsbygoogle||[]).push({});</script>';
}

function forumContentPolicy(string $html): string {
    global $adNonce,$route;
    if (!empty($adNonce)) {
        // Apply nonces only to our known assets in the document head.
        $end=strpos($html,'</head>');
        if($end===false) return $html;
        $head=preg_replace('~<script src="((?:app|editor)\.js\?v=[0-9]+)" defer></script>~',
            '<script nonce="'.$adNonce.'" src="$1" defer></script>',substr($html,0,$end));
        $localFrame=str_contains($html,'<iframe class="raw-block"')?"'self' ":'';
        header("Content-Security-Policy: default-src 'self'; script-src 'nonce-$adNonce' 'strict-dynamic'; ".
            "style-src 'self' 'unsafe-inline'; frame-src {$localFrame}https://*.googlesyndication.com https://*.doubleclick.net https://*.google.com; ".
            "img-src 'self' data: https://*.googlesyndication.com https://*.doubleclick.net https://*.google.com; ".
            "connect-src 'self' https://*.googlesyndication.com https://*.doubleclick.net https://*.google.com; ".
            "object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
        return $head.substr($html,$end);
    }
    if (in_array($route,['topic','new','edit','downloads','events'],true) && !Assurance::restricted() && setting('embed_youtube','0')==='1'){
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; frame-src https://www.youtube-nocookie.com; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
    }
    return $html;
}
