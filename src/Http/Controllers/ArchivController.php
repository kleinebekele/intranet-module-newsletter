<?php

namespace Intranet\Modules\Newsletter\Http\Controllers;

use App\Mail\Vorlagen\VorlagenMailer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Intranet\Modules\Newsletter\Models\Kampagne;
use Intranet\Modules\Newsletter\Support\Zusteller;

/**
 * Öffentliches Archiv für eine Homepage: Liste (JSON), Ausgabe als Webseite und das
 * Einbinde-Script. Ohne Anmeldung – zeigt Ausgaben an die Eltern von selbst, andere
 * nur nach ausdrücklicher Freischaltung ({@see Kampagne::scopeOeffentlich()}).
 */
class ArchivController
{
    /** Anrede statt des Empfängernamens: Im Web gibt es keinen Empfänger. */
    private const NAME = 'liebe Leserinnen und Leser';

    public function liste(Request $request)
    {
        $anzahl = max(1, min(100, (int) $request->query('anzahl', 10)));

        $ausgaben = Kampagne::oeffentlich()
            ->orderByRaw('COALESCE(versand_ab, freigegeben_am) DESC')->orderByDesc('id')
            ->limit($anzahl)->get()
            ->map(fn (Kampagne $k) => [
                'id' => $k->id,
                // Der Betreff ist der Titel, den auch die Empfänger kennen.
                'titel' => trim(str_replace('{{ name }}', '', (string) $k->betreff)),
                'datum' => ($k->versand_ab ?? $k->freigegeben_am)?->format('d.m.Y'),
            ]);

        return response()->json(['ausgaben' => $ausgaben])
            ->header('Access-Control-Allow-Origin', '*')
            ->header('Cache-Control', 'public, max-age=300');
    }

    public function ansehen(VorlagenMailer $mailer, int $id)
    {
        $kampagne = Kampagne::oeffentlich()->findOrFail($id);

        $fertig = Zusteller::rendern(
            $mailer,
            $kampagne->mitRahmen(),
            (string) $kampagne->betreff,
            $kampagne->alsHtml(),
            $kampagne->alsText(),
            ['name' => self::NAME, 'betreff' => (string) $kampagne->betreff, 'ausgabe' => (string) $kampagne->titel],
            $kampagne->vorlage(),
        );

        // Wie bei der Mail-Vorschau: `sandbox` nimmt rohem HTML die Herkunft des
        // Intranets und verbietet Skripte. Links dürfen neue Fenster öffnen.
        return response($fertig['html'])
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Content-Security-Policy', 'sandbox allow-popups allow-popups-to-escape-sandbox allow-downloads; '
                ."default-src 'none'; img-src * data:; style-src 'unsafe-inline' *; font-src * data:");
    }

    public function script()
    {
        return response(file_get_contents(__DIR__.'/../../../resources/js/newsletter-archiv.js'), 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    /** Ausgabe im öffentlichen Archiv zeigen bzw. wieder herausnehmen. */
    public function umschalten(Request $request, Kampagne $kampagne): RedirectResponse
    {
        abort_unless(NewsletterController::darfVerwalten($request), 403);
        abort_if($kampagne->istEntwurf(), 403);

        $zeigen = $request->boolean('zeigen');
        $kampagne->forceFill([
            'oeffentlich_seit' => $zeigen ? now() : null,
            'archiv_ausgeblendet' => ! $zeigen,
        ])->save();

        return back()->with('status', $zeigen
            ? 'Die Ausgabe ist jetzt öffentlich im Archiv zu sehen.'
            : 'Die Ausgabe ist nicht mehr öffentlich.');
    }
}
