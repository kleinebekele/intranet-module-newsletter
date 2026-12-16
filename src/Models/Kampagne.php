<?php

namespace Intranet\Modules\Newsletter\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Intranet\Modules\Newsletter\Support\Bausteine;
use Intranet\Modules\Newsletter\Support\Empfaengerkreis;

/**
 * Eine Newsletter-Ausgabe.
 *
 * Lebenslauf: `entwurf` (beliebig oft änderbar) → `versand` (Empfängerliste
 * steht fest, der Command arbeitet sie ab) → `versendet`.
 *
 * Ab der Freigabe ist die Ausgabe unveränderlich. Sonst bekäme die eine Hälfte
 * der Empfänger einen anderen Text als die andere – bei einem Versand, der sich
 * über Stunden zieht, ist das kein theoretischer Fall.
 */
class Kampagne extends Model
{
    public const ENTWURF = 'entwurf';

    public const VERSAND = 'versand';

    public const VERSENDET = 'versendet';

    /** Zusammengeklickt aus Bausteinen. */
    public const MODUS_BAUSTEINE = 'bausteine';

    /** Selbst geschriebenes HTML samt eigener Textfassung. */
    public const MODUS_CODE = 'code';

    /** Ausgaben an diese Rolle stehen nach der Freigabe von selbst im öffentlichen Archiv. */
    public const ARCHIV_ROLLE = 'parent';

    protected $table = 'newsletter_kampagnen';

    protected $fillable = ['titel', 'betreff', 'absender_name', 'antwort_an', 'mail_konto_id', 'modus', 'mit_rahmen', 'vorlage_id', 'bausteine', 'html', 'text', 'zielgruppen', 'erstellt_von'];

    /**
     * Ein frisch erstelltes Objekt ist sofort ein Entwurf – nicht erst, nachdem
     * es einmal aus der DB nachgeladen wurde. Der DB-Default `entwurf` greift
     * sonst nur in der Datenbank, und `istEntwurf()` liefe auf einem gerade per
     * create() erzeugten Objekt ins Leere.
     */
    protected $attributes = [
        'status' => self::ENTWURF,
        'modus' => self::MODUS_BAUSTEINE,
        'mit_rahmen' => true,
    ];

    protected $casts = [
        'mit_rahmen' => 'boolean',
        'bausteine' => 'array',
        'zielgruppen' => 'array',
        'freigegeben_am' => 'datetime',
        'versand_ab' => 'datetime',
        'versand_beendet_am' => 'datetime',
        'oeffentlich_seit' => 'datetime',
        'archiv_ausgeblendet' => 'boolean',
    ];

    /**
     * Im öffentlichen Archiv sichtbar: an die Eltern gerichtet oder von Hand
     * freigeschaltet, nicht ausgeblendet, freigegeben und der Termin ist erreicht.
     * „Alle Benutzer" und manuelle Gruppen zählen bewusst nicht als Eltern.
     */
    public function scopeOeffentlich(\Illuminate\Database\Eloquent\Builder $abfrage): void
    {
        $abfrage->where('archiv_ausgeblendet', false)
            ->where(fn ($q) => $q->whereNotNull('oeffentlich_seit')
                ->orWhereJsonContains('zielgruppen', self::ARCHIV_ROLLE))
            ->whereIn('status', [self::VERSAND, self::VERSENDET])
            ->where(fn ($q) => $q->whereNull('versand_ab')->orWhere('versand_ab', '<=', now()));
    }

    /** Geht (auch) an die Eltern und steht deshalb von selbst im Archiv? */
    public function gehtAnEltern(): bool
    {
        return in_array(self::ARCHIV_ROLLE, $this->zielgruppen ?? [], true);
    }

    /** Für das Archiv vorgesehen – sichtbar wird sie mit Freigabe und Termin. */
    public function imArchiv(): bool
    {
        return ! $this->archiv_ausgeblendet && ($this->oeffentlich_seit !== null || $this->gehtAnEltern());
    }

    /** Freigegeben, aber der gewünschte Versandzeitpunkt liegt noch in der Zukunft? */
    public function wartetAufTermin(): bool
    {
        return $this->status === self::VERSAND
            && $this->versand_ab !== null
            && $this->versand_ab->isFuture();
    }

    public function empfaenger(): HasMany
    {
        return $this->hasMany(Empfaenger::class, 'kampagne_id');
    }

    public function ersteller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'erstellt_von');
    }

    /**
     * Der gewählte SMTP-Absender (Core-Modell `MailKonto`) – oder null für den
     * Standard-Mailer der Instanz. Null auch, wenn das Konto inzwischen gelöscht
     * oder abgeschaltet ist oder der Core die Konten noch nicht kennt.
     */
    public function konto(): ?object
    {
        if (! $this->mail_konto_id || ! class_exists(\App\Models\MailKonto::class)) {
            return null;
        }

        $konto = \App\Models\MailKonto::find($this->mail_konto_id);

        return ($konto && $konto->aktiv) ? $konto : null;
    }

    /**
     * Die gewählte eigene Vorlage (Menüpunkt „Mailvorlagen") – oder null für
     * den allgemeinen Rahmen des Intranets. Null auch, wenn die Vorlage
     * inzwischen gelöscht wurde: Dann geht die Ausgabe im allgemeinen Rahmen
     * raus, statt liegen zu bleiben.
     */
    public function vorlage(): ?Vorlage
    {
        return $this->vorlage_id ? Vorlage::find($this->vorlage_id) : null;
    }

    public function istEntwurf(): bool
    {
        return $this->status === self::ENTWURF;
    }

    public function imCodeModus(): bool
    {
        return $this->modus === self::MODUS_CODE;
    }

    /**
     * Die Referenz, unter der die Mail an einen Empfänger im Ausgangskorb des
     * Core landet. Command und Ausgaben-Seite bauen sie beide hierüber – so
     * findet die Seite später genau die zu ihr gehörenden Maillog-Zeilen.
     */
    public function mailReferenz(int $empfaengerId): string
    {
        return "newsletter:{$this->id}:{$empfaengerId}";
    }

    /**
     * Wird der Inhalt in einen Rahmen (Kopf, Fuß, Anrede) gelegt?
     *
     * `false` = Rahmen-Wahl „keine – nur eigener Code": Die Bausteine (in der
     * Regel ein einziger HTML-Baustein) SIND die ganze Mail.
     */
    public function mitRahmen(): bool
    {
        return (bool) $this->mit_rahmen;
    }

    /**
     * Der Inhalt der Ausgabe als Mail-HTML.
     *
     * Seit v1.9 immer aus den Bausteinen (eigener Code ist ein Baustein). Der
     * Code-Modus alter Ausgaben wird per Migration in einen HTML-Baustein
     * überführt; der Zweig hier bleibt als Rückfall, falls das einmal
     * ausbleibt.
     */
    public function alsHtml(): string
    {
        return $this->imCodeModus()
            ? (string) $this->html
            : Bausteine::alsHtml($this->bausteine ?? []);
    }

    public function alsText(): string
    {
        return $this->imCodeModus()
            ? (string) $this->text
            : Bausteine::alsText($this->bausteine ?? []);
    }

    /** Hat die Ausgabe überhaupt etwas zu verschicken? */
    public function hatInhalt(): bool
    {
        return trim($this->alsHtml()) !== '';
    }

    /**
     * Die Ausgabe freigeben: Empfängerliste festschreiben und den Versand
     * anstoßen.
     *
     * Hier wird noch NICHTS verschickt – es entstehen nur die Zeilen, die der
     * Command danach abarbeitet. Bei 900 Empfängern würde ein Versand im
     * laufenden Aufruf ins Zeitlimit rennen; außerdem wäre ein Abbruch mittendrin
     * nicht wiederaufnehmbar.
     *
     * @return int Anzahl vorgemerkter Empfänger (0 = nichts passiert)
     */
    public function freigeben(User $von, ?\Illuminate\Support\Carbon $versandAb = null): int
    {
        if (! $this->istEntwurf()) {
            return 0;
        }

        $empfaenger = Empfaengerkreis::erreichbare($this->zielgruppen ?? []);

        if ($empfaenger->isEmpty()) {
            return 0;
        }

        $jetzt = now();

        $zeilen = $empfaenger->map(fn (User $u) => [
            'kampagne_id' => $this->id,
            'user_id' => $u->id,
            'email' => $u->email,
            'status' => Empfaenger::WARTEND,
            'created_at' => $jetzt,
            'updated_at' => $jetzt,
        ])->all();

        foreach (array_chunk($zeilen, 500) as $teil) {
            Empfaenger::insertOrIgnore($teil);
        }

        $this->forceFill([
            'status' => self::VERSAND,
            'freigegeben_am' => $jetzt,
            'freigegeben_von' => $von->id,
            // Termin in der Vergangenheit = sofort; dann gar nicht erst merken.
            'versand_ab' => ($versandAb !== null && $versandAb->isFuture()) ? $versandAb : null,
        ])->save();

        return count($zeilen);
    }

    /**
     * @return array{gesamt: int, eingeliefert: int, wartend: int, uebersprungen: int, fehler: int}
     */
    public function fortschritt(): array
    {
        $nach = $this->empfaenger()
            ->selectRaw('status, count(*) as anzahl')
            ->groupBy('status')
            ->pluck('anzahl', 'status');

        return [
            'gesamt' => (int) $nach->sum(),
            'eingeliefert' => (int) $nach->get(Empfaenger::EINGELIEFERT, 0),
            'wartend' => (int) $nach->get(Empfaenger::WARTEND, 0),
            'uebersprungen' => (int) $nach->get(Empfaenger::UEBERSPRUNGEN, 0),
            'fehler' => (int) $nach->get(Empfaenger::FEHLER, 0),
        ];
    }
}
