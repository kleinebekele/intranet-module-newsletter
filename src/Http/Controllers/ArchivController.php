<?php

namespace Intranet\Modules\Newsletter\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Intranet\Modules\Newsletter\Models\Kampagne;
use Intranet\Modules\Newsletter\Support\AusgabePdf;

/**
 * Ausgaben für eine Homepage: Liste (JSON) und PDF, abgeholt vom Server der Homepage mit
 * Schlüssel (Middleware HomepageSchluessel); die Anmeldung der Leser prüft die Homepage.
 * Ausgaben an die Eltern stehen von selbst darin, andere nach Freischaltung
 * ({@see Kampagne::scopeOeffentlich()}).
 */
class ArchivController
{
    public function liste(Request $request): JsonResponse
    {
        $anzahl = max(1, min(100, (int) $request->query('anzahl', 10)));

        $ausgaben = Kampagne::oeffentlich()
            ->orderByRaw('COALESCE(versand_ab, freigegeben_am) DESC')->orderByDesc('id')
            ->limit($anzahl)->get()
            ->map(fn (Kampagne $k) => [
                'id' => $k->id,
                'titel' => AusgabePdf::titel($k),
                'datum' => ($k->versand_ab ?? $k->freigegeben_am)?->format('d.m.Y'),
            ]);

        return response()->json(['ausgaben' => $ausgaben]);
    }

    public function pdf(Request $request, AusgabePdf $pdf, int $id): Response
    {
        return $this->antwort($pdf, Kampagne::oeffentlich()->findOrFail($id), $request->boolean('download'));
    }

    /** Dieselbe Datei für die Redaktion im Intranet, auch vor der Freigabe. */
    public function ansehen(AusgabePdf $pdf, Kampagne $kampagne): Response
    {
        return $this->antwort($pdf, $kampagne, false);
    }

    /** Ausgabe auf der Homepage zeigen bzw. wieder herausnehmen. */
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
            ? 'Die Ausgabe steht jetzt auf der Homepage.'
            : 'Die Ausgabe steht nicht mehr auf der Homepage.');
    }

    private function antwort(AusgabePdf $pdf, Kampagne $kampagne, bool $download): Response
    {
        return response($pdf->inhalt($kampagne), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($download ? 'attachment' : 'inline').'; filename="'.AusgabePdf::dateiname($kampagne).'"',
        ]);
    }
}
