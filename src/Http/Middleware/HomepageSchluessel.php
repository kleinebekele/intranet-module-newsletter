<?php

namespace Intranet\Modules\Newsletter\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;

/**
 * Lässt nur die Homepage durch: Sie schickt ihren Schlüssel im Header mit, hinterlegt
 * ist in der Einstellung `homepage.schluessel` nur dessen SHA-256-Wert. Ohne
 * eingerichteten Schlüssel ist die Schnittstelle zu.
 */
class HomepageSchluessel
{
    public const HEADER = 'X-Homepage-Schluessel';

    public function handle(Request $request, Closure $next): mixed
    {
        $soll = (string) Setting::get('homepage.schluessel', '');
        $ist = hash('sha256', (string) $request->header(self::HEADER, ''));

        abort_unless($soll !== '' && hash_equals($soll, $ist), 403);

        return $next($request);
    }
}
