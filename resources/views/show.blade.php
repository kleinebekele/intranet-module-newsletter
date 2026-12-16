<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <div class="flex items-center gap-3">
                <h1 class="text-xl font-semibold text-gray-800">{{ $kampagne->titel }}</h1>
                @include('newsletter::partials.status', ['status' => $kampagne->status, 'versandAb' => $kampagne->versand_ab])
            </div>
            <a href="{{ route('module.newsletter.index') }}"
               class="inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-gray-700">
                <x-module-icon name="back" class="text-base" />
                Zurück
            </a>
        </div>
    </x-slot>

    @if (session('error'))
        <div class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {{ session('error') }}
        </div>
    @endif

    <div class="grid gap-6 xl:grid-cols-3">

        {{-- ── Die Ausgabe, so wie sie ankommt ───────────────────────────── --}}
        <section class="rounded-xl border border-gray-200 bg-white p-5 xl:col-span-2">
            <div class="flex items-center justify-between">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Vorschau</h2>
                <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600">
                    @if (! $kampagne->mitRahmen())
                        Ohne Rahmen – nur eigener Code
                    @elseif ($vorlage = $kampagne->vorlage())
                        Vorlage: {{ $vorlage->name }}
                    @else
                        Allgemeiner Rahmen des Intranets
                    @endif
                </span>
            </div>
            <p class="mt-1 text-sm text-gray-500">Betreff: <span class="text-gray-800">{{ $kampagne->betreff }}</span></p>
            @php $konto = $kampagne->konto(); @endphp
            <p class="mt-0.5 text-sm text-gray-500">
                Absender: <span class="text-gray-800">{{ $kampagne->absender_name ?: ($konto?->absender_name ?: config('mail.from.name')) }}</span>
                <span class="text-gray-400">&lt;{{ $konto?->absender_mail ?? config('mail.from.address') }}&gt;</span>
                @if ($konto)
                    <span class="ml-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600">Postfach „{{ $konto->bezeichnung }}"</span>
                @elseif ($kampagne->mail_konto_id)
                    <span class="ml-1 rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-700">gewähltes Postfach fehlt – Standard</span>
                @endif
                @if ($kampagne->antwort_an)
                    · Antworten an: <span class="text-gray-800">{{ $kampagne->antwort_an }}</span>
                @endif
            </p>

            {{-- Die fertige Mail samt Rahmen, Kopf und Fuß – so, wie sie ankommt.
                 Im Iframe, damit das Mail-CSS nicht mit dem Intranet-Layout kollidiert;
                 sandbox (ohne Skripte, ohne eigene Herkunft), damit Roh-HTML aus
                 einem Baustein nicht an die Intranet-Sitzung kommt. --}}
            <div class="mt-4 overflow-hidden rounded-lg border border-gray-200 bg-white">
                <iframe src="{{ route('module.newsletter.mail-vorschau', $kampagne) }}"
                        sandbox="allow-popups allow-popups-to-escape-sandbox"
                        class="h-[40rem] w-full" title="Vorschau der Mail"></iframe>
            </div>

            @unless ($kampagne->hatInhalt())
                <p class="mt-3 text-sm text-gray-500">Diese Ausgabe hat noch keinen Inhalt.</p>
            @endunless

            {{-- '{'.'{' statt '{{': ein literales Doppel-Geschweift im Ausdruck
                 würde Blade als Beginn einer Echo-Direktive missdeuten. --}}
            @if (str_contains($kampagne->alsHtml(), '{'.'{'))
                <p class="mt-3 flex items-start gap-1.5 text-xs text-gray-500">
                    <i class='bx bx-info-circle mt-0.5'></i>
                    <span>
                        Platzhalter sind in dieser Vorschau mit deinen eigenen Daten gefüllt.
                        Beim Versand bekommt jeder Empfänger seine eigenen.
                    </span>
                </p>
            @endif
        </section>

        {{-- ── Steuerung ─────────────────────────────────────────────────── --}}
        <div class="space-y-6">

            <section class="rounded-xl border border-gray-200 bg-white p-5">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Zielgruppen</h2>

                <div class="mt-2 flex flex-wrap gap-1.5">
                    @forelse ($kampagne->zielgruppen ?? [] as $gruppe)
                        <span class="rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700">
                            {{ $gruppe === 'alle' ? 'Alle Benutzer' : ($zielgruppenNamen[$gruppe] ?? $gruppe) }}
                        </span>
                    @empty
                        <span class="text-sm text-gray-500">Keine ausgewählt.</span>
                    @endforelse
                </div>

                @if ($uebersicht)
                    <div class="mt-4 rounded-lg bg-gray-50 p-3 text-sm">
                        <p class="font-medium text-gray-800">
                            Erreicht {{ $uebersicht['erreichbar'] }} von {{ $uebersicht['gesamt'] }} Personen
                        </p>
                        <ul class="mt-1 space-y-0.5 text-xs text-gray-500">
                            @if ($uebersicht['gesperrt'] > 0)
                                <li>{{ $uebersicht['gesperrt'] }} gesperrt</li>
                            @endif
                            @if ($uebersicht['unzustellbar'] > 0)
                                <li>{{ $uebersicht['unzustellbar'] }} ohne echte Mailadresse</li>
                            @endif
                        </ul>
                    </div>
                @endif
            </section>

            @if ($kampagne->istEntwurf())
                <section class="rounded-xl border border-indigo-200 bg-indigo-50/50 p-5">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-indigo-700">Freigabe</h2>
                    <p class="mt-1 text-sm text-gray-600">
                        Danach ist die Ausgabe unveränderlich und der Versand läuft an –
                        gedrosselt über den Ausgangskorb.
                    </p>
                    @if ($kampagne->gehtAnEltern())
                        <p class="mt-2 text-sm text-amber-700">
                            Geht an die Eltern und steht deshalb nach der Freigabe auch auf der Homepage (als PDF).
                        </p>
                    @endif

                    @darfRoute('module.newsletter.freigeben')
                    <form method="POST" action="{{ route('module.newsletter.freigeben', $kampagne) }}"
                          class="mt-3" x-data="{ ab: '' }"
                          data-bestaetigen="Diese Ausgabe an {{ $uebersicht['erreichbar'] ?? 0 }} Empfänger freigeben? Das lässt sich nicht zurücknehmen."
                          data-titel="Ausgabe freigeben" data-knopf="Freigeben">
                        @csrf
                        {{-- Optionaler Termin: leer = sofort. Wird als datetime-local
                             (Ortszeit) geschickt und serverseitig geparst. --}}
                        <label for="versand_ab" class="block text-xs font-medium text-gray-600">
                            Versand frühestens ab <span class="font-normal text-gray-400">(leer = sofort)</span>
                        </label>
                        <input id="versand_ab" name="versand_ab" type="datetime-local" x-model="ab"
                               min="{{ now()->format('Y-m-d\TH:i') }}"
                               class="mt-1 w-full rounded-lg border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        @error('versand_ab') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror

                        <button type="submit"
                                @disabled(($uebersicht['erreichbar'] ?? 0) === 0 || ! $kampagne->hatInhalt())
                                class="mt-3 w-full rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-40"
                                x-text="ab ? 'Freigeben – Versand ab ' + ab.replace('T', ' ') + ' Uhr' : 'Jetzt freigeben und verschicken'">
                            Jetzt freigeben und verschicken
                        </button>
                    </form>
                    @else
                    <p class="mt-3 text-sm text-gray-500">
                        Freigeben darf nur, wer Ausgaben verwalten darf.
                    </p>
                    @enddarfRoute

                    <div class="mt-3 flex items-center justify-between">
                        @darfRoute('module.newsletter.edit')
                        <a href="{{ route('module.newsletter.edit', $kampagne) }}"
                           class="text-sm text-indigo-700 hover:underline">Bearbeiten</a>
                        @enddarfRoute

                        @darfRoute('module.newsletter.destroy')
                        <form method="POST" action="{{ route('module.newsletter.destroy', $kampagne) }}"
                              data-bestaetigen="Diesen Entwurf löschen?"
                              data-titel="Entwurf löschen" data-knopf="Löschen">
                            @csrf @method('DELETE')
                            <button type="submit" class="text-sm text-gray-500 hover:text-red-600">Löschen</button>
                        </form>
                        @enddarfRoute
                    </div>
                </section>
            @else
                <section class="rounded-xl border border-gray-200 bg-white p-5">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Versand</h2>

                    @php
                        $anteil = $fortschritt['gesamt'] > 0
                            ? round(($fortschritt['eingeliefert'] + $fortschritt['uebersprungen'] + $fortschritt['fehler'])
                                / $fortschritt['gesamt'] * 100)
                            : 0;
                    @endphp

                    <div class="mt-3 h-2 w-full overflow-hidden rounded-full bg-gray-100">
                        <div class="h-full rounded-full bg-indigo-600" style="width: {{ $anteil }}%"></div>
                    </div>

                    <dl class="mt-3 space-y-1 text-sm">
                        <div class="flex justify-between">
                            <dt class="text-gray-500">Zugestellt</dt>
                            <dd class="font-medium text-gray-800">{{ $fortschritt['eingeliefert'] }}</dd>
                        </div>
                        @if ($fortschritt['wartend'] > 0)
                            <div class="flex justify-between">
                                <dt class="text-gray-500">Noch offen</dt>
                                <dd class="font-medium text-amber-700">{{ $fortschritt['wartend'] }}</dd>
                            </div>
                        @endif
                        @if ($fortschritt['uebersprungen'] > 0)
                            <div class="flex justify-between">
                                <dt class="text-gray-500">Übersprungen</dt>
                                <dd class="font-medium text-gray-600">{{ $fortschritt['uebersprungen'] }}</dd>
                            </div>
                        @endif
                        @if ($fortschritt['fehler'] > 0)
                            <div class="flex justify-between">
                                <dt class="text-gray-500">Fehlgeschlagen</dt>
                                <dd class="font-medium text-red-700">{{ $fortschritt['fehler'] }}</dd>
                            </div>
                        @endif
                    </dl>

                    <p class="mt-3 text-xs text-gray-500">
                        „Zugestellt" heißt: im Ausgangskorb eingeliefert. Wann sie den Server verlassen,
                        bestimmt das Stundenlimit unter Einstellungen&nbsp;→&nbsp;Mailversand.
                    </p>

                    @if ($kampagne->freigegeben_am)
                        <p class="mt-2 text-xs text-gray-400">
                            Freigegeben am {{ $kampagne->freigegeben_am->format('d.m.Y H:i') }}
                            @if ($kampagne->versand_ab)
                                · Versand ab {{ $kampagne->versand_ab->format('d.m.Y H:i') }}
                            @endif
                        </p>
                    @endif
                </section>

                <section class="rounded-xl border border-gray-200 bg-white p-5">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Homepage</h2>
                    @if ($kampagne->imArchiv())
                        <p class="mt-1 text-sm text-gray-600">
                            @if ($kampagne->wartetAufTermin())
                                Steht mit dem Versand auf der Homepage.
                            @elseif ($kampagne->gehtAnEltern())
                                Auf der Homepage, weil sie an die Eltern ging.
                            @else
                                Auf der Homepage.
                            @endif
                        </p>
                    @else
                        <p class="mt-1 text-sm text-gray-600">Nicht auf der Homepage.</p>
                    @endif
                    <p class="mt-1 text-sm">
                        <a href="{{ route('module.newsletter.pdf', $kampagne) }}" target="_blank" rel="noopener"
                           class="text-indigo-700 hover:underline">PDF ansehen</a>
                    </p>
                    @darfRoute('module.newsletter.oeffentlich')
                    <form method="POST" action="{{ route('module.newsletter.oeffentlich', $kampagne) }}" class="mt-3"
                          @unless ($kampagne->imArchiv())
                          data-bestaetigen="Diese Ausgabe auf der Homepage zeigen? Dann kann sie jeder lesen, der dort angemeldet ist."
                          data-titel="Auf der Homepage zeigen" data-knopf="Zeigen"
                          @endunless>
                        @csrf
                        <input type="hidden" name="zeigen" value="{{ $kampagne->imArchiv() ? 0 : 1 }}">
                        <button type="submit"
                                class="w-full rounded-lg border border-indigo-600 px-3 py-2 text-sm font-medium text-indigo-700 hover:bg-indigo-50">
                            {{ $kampagne->imArchiv() ? 'Von der Homepage nehmen' : 'Auf der Homepage zeigen' }}
                        </button>
                    </form>
                    @enddarfRoute
                </section>

                @darfRoute('module.newsletter.einzelversand')
                <section class="rounded-xl border border-gray-200 bg-white p-5">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Einzeln versenden</h2>
                    <p class="mt-1 text-sm text-gray-600">
                        Schickt diese Ausgabe, so wie sie in der Vorschau steht, an eine beliebige Adresse –
                        ohne [TEST] im Betreff. Zählt nicht zum Versand oben.
                    </p>
                    <form method="POST" action="{{ route('module.newsletter.einzelversand', $kampagne) }}" class="mt-3"
                          data-bestaetigen="Diese Ausgabe an die eingegebene Adresse schicken?"
                          data-titel="Einzeln versenden" data-knopf="Senden">
                        @csrf
                        <input type="email" name="an" required maxlength="191" value="{{ old('an') }}"
                               placeholder="empfaenger@example.org"
                               class="w-full rounded-lg border-gray-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        @error('an', 'einzelversand') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        <button type="submit"
                                class="mt-3 inline-flex w-full items-center justify-center gap-1.5 rounded-lg border border-indigo-600 px-3 py-2 text-sm font-medium text-indigo-700 hover:bg-indigo-50">
                            <i class='bx bx-mail-send'></i>
                            Senden
                        </button>
                    </form>
                </section>
                @enddarfRoute
            @endif
        </div>
    </div>

</x-app-layout>
