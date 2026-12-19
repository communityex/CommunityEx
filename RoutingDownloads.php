<?php
declare(strict_types=1);
require_once __DIR__.'/FriendlyUrls.php';

/** Read-only templates for operators. The validated URL mount is the only
 * substitution. Server paths, hostnames and request parameters stay out. */
final class RoutingDownloads {
    private const FILES=[
        'apache'=>'communityex-apache.htaccess',
        'nginx'=>'communityex-nginx.conf'
    ];

    public static function configuration(string $engine,array $server): string {
        $base=FriendlyUrls::installationPath($server);
        $template=match ($engine) {
            'apache'=><<<'APACHE'
# CommunityEx friendly URLs for Apache 2.4 with mod_rewrite.
# Merge into the public directory's .htaccess after existing access rules.
# The server must already use index.php as the directory index.
RewriteEngine On
RewriteBase {base}
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [END]
APACHE,
            'nginx'=><<<'NGINX'
# CommunityEx friendly URLs for Nginx.
# Merge this rule into the matching location in your HTTPS server.
# Keep the existing access rules and the PHP handler for {base}index.php.
# The root mapping and index index.php directive must already be configured.
location {base} {
    try_files $uri $uri/ {base}index.php$is_args$args;
}
NGINX,
            default=>throw new Problem('Unknown routing configuration.',404)
        };
        return str_replace('{base}',$base,$template)."\n";
    }

    public static function serve(): never {
        global $admin;
        ensure($admin,'Administrator access required.',403);
        $engine=$_GET['routing']??null;
        ensure(count($_GET)===2 && is_string($engine) && isset(self::FILES[$engine]),'Unknown routing configuration.',404);
        $body=self::configuration($engine,$_SERVER);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Content-Disposition: attachment; filename="'.self::FILES[$engine].'"');
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        if ($_SERVER['REQUEST_METHOD']==='GET') echo $body;
        exit;
    }
}
