<?php

namespace Intranet\Modules\Elternsprechtag\Support;

use Intranet\Modules\Elternsprechtag\Models\Plan;
use Intranet\Modules\Elternsprechtag\Models\PlanTag;

/**
 * Rechnet aus Start, Ende, Pausen, Gesprächslänge und Vorbereitung die
 * Terminslots eines Tages.
 *
 * Das erste Gespräch beginnt zur Startzeit, zwischen zwei Gesprächen liegt die
 * Vorbereitungszeit. Ein Gespräch, das in eine Pause ragen würde, rückt hinter
 * die Pause; eines, das über das Ende hinausginge, entfällt.
 */
class Slots
{
    /** Markierungen im einheitlichen Raster (Schlüssel = gespeicherter Wert). */
    public const STATUS = ['frei' => 'frei', 'telefon' => 'Telefon', 'pause' => 'Pause', 'gesperrt' => 'gesperrt', 'backup' => 'Reserve', 'dazu' => 'dazugebucht', 'aus' => 'nicht da',
        'lang' => 'Doppeltermin · nur Wunsch', 'lang_alle' => 'Doppeltermin'];

    /**
     * Zusammengelegte Termine (Doppeltermin): die erste Uhrzeit trägt „lang" (nur für
     * Eltern, mit denen die Lehrkraft sprechen möchte) bzw. „lang_alle" (für alle),
     * die folgende „mit" – sie geht im ersten auf.
     */
    public const ZUSAMMEN = ['lang' => 'mit nächster zusammenlegen – nur Wunschgespräche', 'lang_alle' => 'mit nächster zusammenlegen – für alle'];

    /** Was die Lehrkraft selbst wählen kann („dazu" entsteht durch Dazubuchen). */
    public const MARKIERBAR = ['frei' => 'frei', 'telefon' => 'Telefon', 'pause' => 'Pause', 'gesperrt' => 'gesperrt', 'backup' => 'Reserve'];

    /** Buchbare Status: „frei" vor Ort, „telefon" nur als Telefontermin. */
    public const BUCHBAR = ['frei', 'telefon', 'lang', 'lang_alle'];

    /**
     * Buchbare Termine eines Tages: „frei" – und „Reserve", sobald alle übrigen
     * Termine der Lehrkraft vergeben sind (s. {@see reserveOffen()}).
     *
     * @return list<array{von: string, bis: string, status: string}>
     */
    public static function fuer(Plan $plan, PlanTag $tag): array
    {
        $raster = self::raster($plan, $tag);
        $reserve = in_array('backup', array_column($raster, 'status'), true) && self::reserveOffen($plan);

        return array_values(array_filter($raster, fn (array $s) => in_array($s['status'], self::BUCHBAR, true) || ($reserve && $s['status'] === 'backup')));
    }

    /**
     * Reserve öffnet, wenn die Lehrkraft an allen Tagen keinen freien Termin mehr
     * hat – jeder „frei"-Termin ist gebucht oder schon vorbei. Wird danach ein
     * Termin wieder frei, schließt die Reserve; dort Gebuchtes bleibt.
     */
    public static function reserveOffen(Plan $plan): bool
    {
        $plan->loadMissing(['tage.tag', 'termine']);
        foreach ($plan->tage as $pt) {
            if ($pt->tag === null) {
                continue;
            }
            $vergeben = $plan->termine->where('tag_id', $pt->tag_id)->pluck('von')->all();
            foreach (self::raster($plan, $pt) as $s) {
                // Doppeltermine nur für Wunschgespräche zählen nicht – die kann nicht jeder buchen.
                if (in_array($s['status'], ['frei', 'telefon', 'lang_alle'], true) && ! in_array($s['von'], $vergeben, true)
                    && $pt->tag->datum->copy()->setTimeFromTimeString($s['von'])->isFuture()) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Alle Termine eines Tages mit Status. Einheitliches Raster: Zeiten des Tages
     * und Dauer des Sprechtags, keine Vorbereitung, statt Pausen-Zeiträumen die
     * Markierung je Uhrzeit. Sonst: eigene Zeiten und Pausen der Lehrkraft, alles frei.
     *
     * @return list<array{von: string, bis: string, status: string}>
     */
    public static function raster(Plan $plan, PlanTag $tag): array
    {
        $sprechtag = $plan->sprechtag;
        if ($sprechtag?->einheitlich() && $tag->tag) {
            $markiert = (array) ($tag->markierungen ?? []);
            $slots = self::berechnen((string) ($tag->tag->standard_von ?: $tag->von), (string) ($tag->tag->standard_bis ?: $tag->bis),
                (int) $sprechtag->slot_minuten, 0, []);
            // Eigene Zeiten der Lehrkraft (Beginn/Ende im Plan): was außerhalb liegt, ist „nicht da".
            $von = self::minuten($tag->von) ?? 0;
            $bis = self::minuten($tag->bis) ?? 24 * 60;
            $slots = array_map(fn (array $s) => $s + ['status' => self::minuten($s['von']) < $von || self::minuten($s['bis']) > $bis ? 'aus'
                : (isset(self::MARKIERBAR[$markiert[$s['von']] ?? '']) || isset(self::ZUSAMMEN[$markiert[$s['von']] ?? '']) || ($markiert[$s['von']] ?? '') === 'mit'
                    ? $markiert[$s['von']] : 'frei')], $slots);
            // Doppeltermine: die folgende Uhrzeit („mit") geht im ersten auf.
            $zusammen = [];
            foreach ($slots as $i => $s) {
                if ($s['status'] === 'mit') {
                    $vorher = end($zusammen);
                    if ($vorher && isset(self::ZUSAMMEN[$vorher['status']]) && $vorher['bis'] === $s['von'] && ! ($vorher['verbunden'] ?? false)) {
                        $zusammen[array_key_last($zusammen)]['bis'] = $s['bis'];
                        $zusammen[array_key_last($zusammen)]['verbunden'] = true;

                        continue;
                    }
                    $s['status'] = 'frei';
                }
                $zusammen[] = $s;
            }
            // Ein „lang" ohne Partner (z. B. nach geänderten Zeiten) ist ein normaler freier Termin.
            $slots = array_map(function (array $s) {
                if (isset(self::ZUSAMMEN[$s['status']]) && ! ($s['verbunden'] ?? false)) {
                    $s['status'] = 'frei';
                }
                unset($s['verbunden']);

                return $s;
            }, $zusammen);
        } else {
            $slots = array_map(fn (array $s) => $s + ['status' => 'frei'],
                self::berechnen($tag->von, $tag->bis, (int) $plan->slot_minuten, (int) $plan->vorbereitung_minuten, $tag->pausenListe()));
        }

        // Dazugebucht: Zeiten, zu denen die Lehrkraft bei einer Kollegin mitsitzt, sind bei ihr selbst nicht buchbar.
        $dazu = self::dazuVon((int) $plan->user_id, (int) $tag->tag_id);
        if ($dazu->isNotEmpty()) {
            foreach ($slots as &$s) {
                $a = self::minuten($s['von']);
                $e = self::minuten($s['bis']);
                $t = $dazu->first(fn ($d) => self::minuten($d->von) < $e && $a < self::minuten($d->bis));
                if ($t && in_array($s['status'], ['frei', 'telefon', 'backup', 'lang', 'lang_alle'], true)) {
                    $s['status'] = 'dazu';
                    $s['hinweis'] = 'dabei bei '.Namen::anzeige($t->plan?->user?->name).' ('.Namen::anzeige($t->kind?->name).($t->ort() !== '' ? ', Raum '.$t->ort() : '').')';
                }
            }
            unset($s);
        }

        return $slots;
    }

    /**
     * Termine anderer Lehrkräfte, zu denen diese Lehrkraft an dem Tag dazukommt.
     * Einmal je Anfrage geladen (die Slots werden oft gerechnet).
     */
    public static function dazuVon(int $userId, int $tagId): \Illuminate\Support\Collection
    {
        $attr = request()->attributes;
        $cache = $attr->get('elternsprechtag.dazu', []);
        if (! array_key_exists($userId, $cache)) {
            $cache[$userId] = \Intranet\Modules\Elternsprechtag\Models\Termin::with(['plan.user', 'kind'])
                ->whereHas('dazu', fn ($q) => $q->where('users.id', $userId))->get();
            $attr->set('elternsprechtag.dazu', $cache);
        }

        return $cache[$userId]->where('tag_id', $tagId)->values();
    }

    /**
     * @param  list<array{von: string, bis: string}>  $pausen
     * @return list<array{von: string, bis: string}>
     */
    public static function berechnen(string $von, string $bis, int $dauer, int $vorbereitung, array $pausen): array
    {
        $start = self::minuten($von);
        $ende = self::minuten($bis);

        if ($dauer < 1 || $start === null || $ende === null || $ende <= $start) {
            return [];
        }

        $sperren = [];
        foreach ($pausen as $p) {
            $a = self::minuten($p['von'] ?? '');
            $b = self::minuten($p['bis'] ?? '');
            if ($a !== null && $b !== null && $b > $a) {
                $sperren[] = [$a, $b];
            }
        }
        usort($sperren, fn ($x, $y) => $x[0] <=> $y[0]);

        $slots = [];
        $t = $start;
        while ($t + $dauer <= $ende) {
            foreach ($sperren as [$a, $b]) {
                if ($t < $b && $t + $dauer > $a) {
                    $t = $b;

                    continue 2;
                }
            }
            $slots[] = ['von' => self::uhrzeit($t), 'bis' => self::uhrzeit($t + $dauer)];
            $t += $dauer + max(0, $vorbereitung);
        }

        return $slots;
    }

    public static function minuten(?string $uhrzeit): ?int
    {
        if (! is_string($uhrzeit) || ! preg_match('/^(\d{1,2}):(\d{2})$/', $uhrzeit, $m)) {
            return null;
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    public static function uhrzeit(int $minuten): string
    {
        return sprintf('%02d:%02d', intdiv($minuten, 60), $minuten % 60);
    }
}
