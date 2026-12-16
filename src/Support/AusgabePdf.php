<?php

namespace Intranet\Modules\Newsletter\Support;

use App\Mail\Vorlagen\VorlagenMailer;
use Barryvdh\DomPDF\Facade\Pdf;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intranet\Modules\Newsletter\Models\Kampagne;

/**
 * Eine Ausgabe als PDF – aus demselben HTML wie die Mail, für dompdf aufbereitet:
 *
 *  - Mail-Layouts bestehen aus verschachtelten Tabellen. dompdf kann eine Tabellenzelle
 *    nicht über eine Seitengrenze umbrechen; alles unterhalb ginge verloren. Einspaltige
 *    Tabellen werden deshalb zu Blöcken aufgelöst, mehrspaltige bleiben.
 *  - Bilder werden vorab geholt, verkleinert und eingebettet. dompdf selbst lädt nichts
 *    nach (`isRemoteEnabled` bleibt aus).
 *
 * Das fertige PDF liegt im Speicher, bis sich am HTML etwas ändert. Fehlte beim Bauen ein
 * Bild, wird es nicht aufgehoben – der nächste Abruf versucht es neu.
 */
class AusgabePdf
{
    /** Anrede statt des Empfängernamens: Das PDF gilt für alle. */
    private const NAME = 'liebe Leserinnen und Leser';

    /** Hochzählen, wenn sich der Aufbau ändert – alte PDFs werden dann neu gebaut. */
    private const FASSUNG = 1;

    /** Nutzbare Breite auf A4 in CSS-Pixeln (210 mm minus Ränder, 96 dpi). */
    private const BREITE = 690;

    private const MAX_BILD = 10 * 1024 * 1024;

    /** Längste Wartezeit für alle fremden Bilder zusammen, in Sekunden. */
    private const MAX_WARTEN = 20;

    private float $bildzeit = 0;

    private bool $vollstaendig = true;

    public function __construct(private VorlagenMailer $mailer) {}

    public static function titel(Kampagne $kampagne): string
    {
        // Der Betreff ist der Titel, den auch die Empfänger kennen.
        return trim(preg_replace('/\{\{\s*\w+\s*\}\}/', '', (string) $kampagne->betreff)) ?: (string) $kampagne->titel;
    }

    public static function dateiname(Kampagne $kampagne): string
    {
        $titel = Str::slug(self::titel($kampagne), '-', 'de') ?: 'ausgabe';
        $datum = ($kampagne->versand_ab ?? $kampagne->freigegeben_am)?->format('Y-m-d');

        return ucfirst(Str::limit($titel, 80, '')).($datum ? '_'.$datum : '').'.pdf';
    }

    public function inhalt(Kampagne $kampagne): string
    {
        $html = $this->mailHtml($kampagne);
        $ordner = storage_path('app/newsletter-pdf');
        $datei = $ordner.'/'.$kampagne->id.'-'.sha1(self::FASSUNG.$html).'.pdf';

        if (is_file($datei)) {
            return (string) file_get_contents($datei);
        }

        $pdf = $this->bauen($html, self::titel($kampagne), $kampagne);

        if ($this->vollstaendig) {
            if (! is_dir($ordner)) {
                @mkdir($ordner, 0775, true);
            }
            foreach (glob($ordner.'/'.$kampagne->id.'-*.pdf') ?: [] as $alt) {
                @unlink($alt);
            }
            @file_put_contents($datei, $pdf, LOCK_EX);
        }

        return $pdf;
    }

    private function mailHtml(Kampagne $kampagne): string
    {
        return Zusteller::rendern(
            $this->mailer,
            $kampagne->mitRahmen(),
            (string) $kampagne->betreff,
            $kampagne->alsHtml(),
            $kampagne->alsText(),
            ['name' => self::NAME, 'betreff' => (string) $kampagne->betreff, 'ausgabe' => (string) $kampagne->titel],
            $kampagne->vorlage(),
        )['html'];
    }

    private function bauen(string $html, string $titel, Kampagne $kampagne): string
    {
        $temp = storage_path('app/dompdf-tmp');
        if (! is_dir($temp)) {
            @mkdir($temp, 0775, true);
        }

        $datum = ($kampagne->versand_ab ?? $kampagne->freigegeben_am)?->format('d.m.Y');

        return Pdf::setOption([
            'tempDir' => $temp,
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'isFontSubsettingEnabled' => true,
            'defaultFont' => 'Helvetica',
        ])
            ->loadHTML($this->aufbereiten($html, $titel.($datum ? ' · '.$datum : '')), 'UTF-8')
            ->setPaper('a4')
            ->output();
    }

    public function aufbereiten(string $html, string $kopfzeile): string
    {
        // Emojis kennt keine der PDF-Schriften – lieber weg als ein leeres Kästchen.
        $html = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]/u', '', $html) ?? $html;
        $html = self::cssEntschaerfen($html);

        $dom = new DOMDocument;
        $vorher = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($vorher);

        $xpath = new DOMXPath($dom);
        foreach (iterator_to_array($xpath->query('//comment()|//script|//iframe|//object|//embed|//link|//base|//form|//video|//audio|//meta')) as $knoten) {
            $knoten->parentNode?->removeChild($knoten);
        }

        foreach (iterator_to_array($dom->getElementsByTagName('img')) as $img) {
            $this->bildEinbetten($img);
        }

        // Von außen nach innen: Die äußerste Tabelle ist die graue Fläche hinter der
        // Mail, auf Papier ist sie überflüssig.
        foreach (iterator_to_array($xpath->query('//table')) as $tabelle) {
            $aussen = $xpath->query('ancestor::table|ancestor::div[@data-zelle]', $tabelle)->length === 0;
            $this->tabelleAufloesen($tabelle, $aussen);
        }

        $stile = '';
        foreach ($dom->getElementsByTagName('style') as $stil) {
            $stile .= $stil->textContent."\n";
        }
        $inhalt = '';
        foreach ($dom->getElementsByTagName('body')->item(0)?->childNodes ?? [] as $kind) {
            if ($kind->nodeName !== 'style') {
                $inhalt .= $dom->saveHTML($kind);
            }
        }

        // Die eingebauten Schriften decken Westeuropa ab; nur für andere Zeichen
        // (z. B. türkische oder polnische Namen) kommt die breitere DejaVu.
        $text = html_entity_decode(strip_tags($inhalt), ENT_QUOTES | ENT_HTML5, 'UTF-8').$kopfzeile;
        $west = mb_convert_encoding(mb_convert_encoding($text, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252');
        $schrift = $west === $text ? 'Helvetica' : 'DejaVu Sans';

        return '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><title>'.e($kopfzeile).'</title><style>'
            .$stile
            .'@page{margin:14mm 13mm;}'
            .'html,body{margin:0!important;padding:0!important;background:#ffffff!important;}'
            .'*{font-family:'.$schrift.',sans-serif!important;}'
            .'img{max-width:100%;}'
            .'.pdf-kopf{margin:0 0 12px;padding:0 0 6px;border-bottom:1px solid #d1d5db;font-size:11px;color:#6b7280;}'
            .'</style></head><body><div class="pdf-kopf">'.e($kopfzeile).'</div>'.$inhalt.'</body></html>';
    }

    /** Media-Queries (Handy-Ansicht), Fremdschriften und nachladbare Adressen aus dem CSS nehmen. */
    private static function cssEntschaerfen(string $html): string
    {
        $html = preg_replace('/@media[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/s', '', $html) ?? $html;
        $html = preg_replace('/@font-face\s*\{[^}]*\}|@import[^;]+;/si', '', $html) ?? $html;

        return preg_replace('/url\(\s*(?:["\']|&quot;|&#0?39;)?(?!data:image)[^)]*\)/i', 'none', $html) ?? $html;
    }

    /** Eine Tabelle, deren Zeilen alle nur eine Zelle haben, durch Blöcke ersetzen. */
    private function tabelleAufloesen(DOMElement $tabelle, bool $aussen): void
    {
        $zeilen = [];
        foreach ($tabelle->childNodes as $kind) {
            if (in_array($kind->nodeName, ['thead', 'tbody', 'tfoot'], true)) {
                foreach ($kind->childNodes as $zeile) {
                    if ($zeile->nodeName === 'tr') {
                        $zeilen[] = $zeile;
                    }
                }
            } elseif ($kind->nodeName === 'tr') {
                $zeilen[] = $kind;
            }
        }

        $zellen = [];
        foreach ($zeilen as $zeile) {
            $inZeile = array_values(array_filter(
                iterator_to_array($zeile->childNodes),
                fn ($k) => in_array($k->nodeName, ['td', 'th'], true),
            ));
            if (count($inZeile) > 1) {
                // Echte Spalten: bleibt Tabelle, darf aber nicht breiter als die Seite sein.
                if ((int) $tabelle->getAttribute('width') > self::BREITE && ! str_contains($tabelle->getAttribute('width'), '%')) {
                    $tabelle->setAttribute('width', '100%');
                }

                return;
            }
            if ($inZeile !== []) {
                $zellen[] = [$zeile, $inZeile[0]];
            }
        }

        $block = $tabelle->ownerDocument->createElement('div');
        $block->setAttribute('data-zelle', '1');
        $this->uebernehmen($tabelle, $block, $aussen);

        foreach ($zellen as [$zeile, $zelle]) {
            $neu = $tabelle->ownerDocument->createElement('div');
            $neu->setAttribute('data-zelle', '1');
            $this->uebernehmen($zelle, $neu, $aussen, $this->hintergrund($zeile));
            while ($zelle->firstChild) {
                $neu->appendChild($zelle->firstChild);
            }
            $block->appendChild($neu);
        }

        $tabelle->parentNode->replaceChild($block, $tabelle);
    }

    /** Aussehen einer Tabelle bzw. Zelle auf den Block übertragen, ohne feste Maße. */
    private function uebernehmen(DOMElement $von, DOMElement $nach, bool $aussen, string $zusatz = ''): void
    {
        $weg = 'width|min-width|max-width|display|overflow|border-radius|border-collapse|border-spacing|table-layout|vertical-align|float|position';
        if ($aussen) {
            $weg .= '|background|background-color|padding|margin';
        }
        $stil = preg_replace('/(?:^|(?<=;))\s*(?:'.$weg.')\s*:[^;]*;?/i', '', $von->getAttribute('style')) ?? '';

        if (! $aussen) {
            $stil = $zusatz.$this->hintergrund($von).$stil;
        }
        if (in_array($ausrichtung = strtolower($von->getAttribute('align')), ['left', 'center', 'right'], true)
            && $von->nodeName !== 'table' && ! $aussen) {
            $stil = 'text-align:'.$ausrichtung.';'.$stil;
        }
        if ($stil !== '') {
            $nach->setAttribute('style', $stil);
        }
        // Klassen nur, damit <style>-Regeln der Vorlage weiter greifen.
        if (! $aussen && ($klasse = $von->getAttribute('class')) !== '') {
            $nach->setAttribute('class', $klasse);
        }
    }

    private function hintergrund(DOMElement $element): string
    {
        $farbe = $element->getAttribute('bgcolor');
        if (preg_match('/^#?[0-9a-z]{3,20}$/i', $farbe)) {
            return 'background-color:'.$farbe.';';
        }

        return $element->nodeName === 'tr' && preg_match('/background(?:-color)?\s*:\s*([^;]+)/i', $element->getAttribute('style'), $t)
            ? 'background-color:'.$t[1].';'
            : '';
    }

    private function bildEinbetten(DOMElement $img): void
    {
        $quelle = trim($img->getAttribute('src'));
        $daten = $this->bildLaden($quelle);
        [$uri, $breite] = $daten === null ? [null, 0] : $this->bildWandeln($daten);

        if ($uri === null) {
            // Zählpixel fallen still weg, echte Bilder hinterlassen ihren Alternativtext.
            $pixel = in_array('1', [$img->getAttribute('width'), $img->getAttribute('height')], true);
            $this->vollstaendig = $this->vollstaendig && ($pixel || $quelle === '');
            $alt = $pixel ? '' : trim($img->getAttribute('alt'));
            $img->parentNode->replaceChild($img->ownerDocument->createTextNode($alt === '' ? '' : '['.$alt.']'), $img);

            return;
        }

        $img->setAttribute('src', $uri);
        $img->removeAttribute('srcset');

        // Feste Breite aus Attribut oder Style, sonst die des Bildes – nie breiter als die Seite.
        $stil = $img->getAttribute('style');
        if (preg_match('/(?:^|;)\s*width\s*:\s*([\d.]+)\s*(px|%)/i', $stil, $t)) {
            $soll = $t[2] === '%' ? null : (float) $t[1];
        } elseif (preg_match('/^\s*([\d.]+)\s*(%?)/', $img->getAttribute('width'), $t)) {
            $soll = $t[2] === '%' ? null : (float) $t[1];
            if ($soll === null) {
                $stil .= ';width:'.$t[1].'%';
            }
        } else {
            // Nur die Höhe angegeben (Logo): Breite ergibt sich daraus.
            $soll = preg_match('/(?:^|;)\s*(?:max-)?height\s*:\s*[\d.]+\s*px/i', $stil) || (int) $img->getAttribute('height') > 0
                ? null : (float) $breite;
        }
        if ($soll !== null && $soll > 0) {
            $stil = preg_replace('/(?:^|(?<=;))\s*(?:width|height|max-width)\s*:[^;]*;?/i', '', $stil);
            $img->removeAttribute('width');
            $img->removeAttribute('height');
            $stil .= ';width:'.($soll >= self::BREITE - 60 ? '100%' : round($soll).'px');
        }
        $img->setAttribute('style', ltrim((string) $stil, ';'));
    }

    private function bildLaden(string $quelle): ?string
    {
        if (preg_match('~^data:image/[\w.+-]+;base64,(.+)$~s', $quelle, $t)) {
            return base64_decode($t[1], true) ?: null;
        }
        if (! preg_match('~^https?://~i', $quelle)) {
            return null;
        }

        // Im Intranet hochgeladene Bilder direkt von der Platte – auch, wenn die Adresse
        // aus der Zeit eines anderen Hostnamens stammt.
        $pfad = rawurldecode((string) parse_url($quelle, PHP_URL_PATH));
        $basis = rtrim((string) parse_url(Storage::disk('public')->url(''), PHP_URL_PATH), '/').'/';
        if (str_starts_with($pfad, $basis) && ! str_contains($pfad, '..')) {
            $datei = substr($pfad, strlen($basis));
            if (Storage::disk('public')->exists($datei)) {
                return Storage::disk('public')->get($datei);
            }
        }

        if ($this->bildzeit >= self::MAX_WARTEN) {
            return null;
        }
        $beginn = microtime(true);
        try {
            $antwort = Http::timeout(6)->connectTimeout(3)->get($quelle);

            return $antwort->successful() && strlen($antwort->body()) <= self::MAX_BILD ? $antwort->body() : null;
        } catch (\Throwable) {
            return null;
        } finally {
            $this->bildzeit += microtime(true) - $beginn;
        }
    }

    /**
     * Verkleinern und auf Weiß legen: dompdf bettet Transparenz als eigene Maske ein,
     * die manche PDF-Betrachter als Kreuz zeigen.
     *
     * @return array{0: ?string, 1: int} Data-URI und Breite in Pixeln
     */
    private function bildWandeln(string $daten): array
    {
        if (preg_match('/^\s*(?:<\?xml[^>]*>\s*)?(?:<!--.*?-->\s*)?(?:<!DOCTYPE[^>]*>\s*)?<svg[\s>]/si', $daten)) {
            $breite = preg_match('/<svg[^>]*\swidth="([\d.]+)/i', $daten, $t) ? (int) $t[1] : 150;

            return ['data:image/svg+xml;base64,'.base64_encode($daten), $breite];
        }

        $masse = @getimagesizefromstring($daten);
        // Sehr große Bilder sprengen beim Entpacken den Speicher.
        if (! $masse || $masse[0] * $masse[1] > 40_000_000 || ! ($bild = @imagecreatefromstring($daten))) {
            return [null, 0];
        }

        $breite = imagesx($bild);
        $hoehe = imagesy($bild);
        $neu = min($breite, 1400);
        $neuHoehe = max(1, (int) round($hoehe * $neu / $breite));

        $flaeche = imagecreatetruecolor($neu, $neuHoehe);
        imagefilledrectangle($flaeche, 0, 0, $neu, $neuHoehe, imagecolorallocate($flaeche, 255, 255, 255));
        imagecopyresampled($flaeche, $bild, 0, 0, 0, 0, $neu, $neuHoehe, $breite, $hoehe);

        ob_start();
        $masse[2] === IMAGETYPE_JPEG || $neu > 800 ? imagejpeg($flaeche, null, 85) : imagepng($flaeche);
        $uri = 'data:image/'.($masse[2] === IMAGETYPE_JPEG || $neu > 800 ? 'jpeg' : 'png').';base64,'.base64_encode((string) ob_get_clean());

        return [$uri, $breite];
    }
}
