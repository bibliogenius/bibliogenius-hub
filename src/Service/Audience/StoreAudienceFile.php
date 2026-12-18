<?php

declare(strict_types=1);

namespace App\Service\Audience;

use App\Command\AudienceExportCommand;

/**
 * Reads the store figures file built on the maintainer's machine
 * (scripts/audience-stores/fetch_store_audience.py) in the long format of
 * the analyst's CSV, and checks every line before anything is stored: the
 * first invalid line refuses the whole file.
 *
 * Only store sources are accepted. Hub figures are written by
 * app:audience:snapshot alone, so a file can never overwrite them.
 */
final class StoreAudienceFile
{
    public const SOURCE_GOOGLE_PLAY = 'google_play';
    public const SOURCE_APP_STORE = 'app_store';

    /** Source => the only platform it reports. */
    public const PLATFORMS = [
        self::SOURCE_GOOGLE_PLAY => 'android',
        self::SOURCE_APP_STORE => 'ios_ipados_macos',
    ];

    /**
     * Metric codes accepted per source: the codes of the extract sent to the
     * analyst and the codes reserved for later (metriques-disponibles.md,
     * sections 8.2 and 8.3). A new code is added here on purpose, never
     * guessed by the importer.
     */
    public const METRICS = [
        self::SOURCE_GOOGLE_PLAY => [
            'play_audience_installee', 'play_appareils_actifs', 'play_acquisitions_appareils',
            'play_pertes_appareils', 'play_evenements_installation', 'play_acquisitions_utilisateurs',
            'play_visiteurs_fiche', 'play_utilisateurs_actifs_jour', 'play_utilisateurs_actifs_mois',
            'play_perte_utilisateurs', 'play_taux_perte', 'play_desinstallations', 'play_mises_a_jour',
            'play_premieres_ouvertures', 'play_clics_installer', 'play_taux_clics_fiche',
            'play_note_moyenne', 'play_nombre_notes', 'play_taux_plantages', 'play_taux_anr',
        ],
        self::SOURCE_APP_STORE => [
            'apple_premiers_telechargements', 'apple_mises_a_jour', 'apple_retelechargements',
            'apple_impressions', 'apple_vues_page_produit', 'apple_taux_conversion',
            'apple_telechargements_total', 'apple_sessions', 'apple_impressions_uniques',
            'apple_vues_page_produit_uniques', 'apple_installations', 'apple_suppressions',
            'apple_duree_sessions', 'apple_appareils_actifs', 'apple_plantages', 'apple_taux_accord_partage',
        ],
    ];

    public const GRANULARITIES = ['jour', 'semaine', 'mois', 'periode'];

    /** A larger file is not a weekly store extract: refuse it before parsing. */
    public const MAX_BYTES = 20 * 1024 * 1024;

    /** Same bounds as the audience_snapshot columns. */
    private const MAX_DIMENSION_VALUE = 64;
    private const MAX_SOURCE_FILE = 160;
    private const MAX_NOTE = 255;

    /**
     * @return array<string, list<AudienceRow>> source => rows, in file order
     *
     * @throws \InvalidArgumentException naming the first invalid line
     */
    public static function parse(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new \InvalidArgumentException(sprintf('The file is larger than %d bytes.', self::MAX_BYTES));
        }
        $handle = fopen('php://temp', 'w+');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open a temporary stream.');
        }
        fwrite($handle, $content);
        rewind($handle);

        try {
            $header = fgetcsv($handle, null, ',', '"', '');
            if ($header !== AudienceExportCommand::HEADER) {
                throw new \InvalidArgumentException('Line 1: the header is not the audience CSV header (' . implode(',', AudienceExportCommand::HEADER) . ').');
            }

            $bySource = [];
            $seen = [];
            $line = 1;
            while (($fields = fgetcsv($handle, null, ',', '"', '')) !== false) {
                ++$line;
                if ($fields === [null]) {
                    continue; // blank line
                }
                try {
                    [$source, $row] = self::row($fields);
                } catch (\InvalidArgumentException $e) {
                    throw new \InvalidArgumentException(sprintf('Line %d: %s', $line, $e->getMessage()), 0, $e);
                }
                $key = implode("\x1f", [$source, $row->platform, $row->metric, $row->dimension, $row->dimensionValue, $row->granularity, $row->periodStart]);
                if (isset($seen[$key])) {
                    throw new \InvalidArgumentException(sprintf('Line %d: the same figure appears twice in the file (first on line %d).', $line, $seen[$key]));
                }
                $seen[$key] = $line;
                $bySource[$source][] = $row;
            }
        } finally {
            fclose($handle);
        }

        if ($bySource === []) {
            throw new \InvalidArgumentException('The file has no data row.');
        }

        return $bySource;
    }

    /**
     * @param list<string|null> $fields
     *
     * @return array{string, AudienceRow}
     */
    private static function row(array $fields): array
    {
        if (count($fields) !== count(AudienceExportCommand::HEADER)) {
            throw new \InvalidArgumentException(sprintf('expected %d columns, got %d.', count(AudienceExportCommand::HEADER), count($fields)));
        }
        [$start, $end, $granularity, $source, $platform, $metric, $dimension, $dimensionValue, $value, $unit, $sourceFile, $note] = array_map('strval', $fields);

        if ($source === HubAudienceMeasurer::SOURCE) {
            throw new \InvalidArgumentException('source hub is refused: only app:audience:snapshot writes hub figures.');
        }
        if (!isset(self::PLATFORMS[$source])) {
            throw new \InvalidArgumentException(sprintf('unknown source "%s" (expected %s).', self::clip($source), implode(' or ', array_keys(self::PLATFORMS))));
        }
        if ($platform !== self::PLATFORMS[$source]) {
            throw new \InvalidArgumentException(sprintf('platform "%s" does not match source %s (expected %s).', self::clip($platform), $source, self::PLATFORMS[$source]));
        }
        if (!in_array($metric, self::METRICS[$source], true)) {
            throw new \InvalidArgumentException(sprintf('metric "%s" is not a known code of source %s.', self::clip($metric), $source));
        }
        if (!in_array($granularity, self::GRANULARITIES, true)) {
            throw new \InvalidArgumentException(sprintf('unknown granularity "%s" (expected %s).', self::clip($granularity), implode(', ', self::GRANULARITIES)));
        }
        self::checkDate($start);
        self::checkDate($end);
        if ($end < $start) {
            throw new \InvalidArgumentException('the end date is before the start date.');
        }
        if ($granularity === 'jour' && $end !== $start) {
            throw new \InvalidArgumentException('a jour figure starts and ends on the same date.');
        }
        if ($dimension === '' ? $dimensionValue !== AudienceRow::TOTAL : (preg_match('/^[a-z_]{1,32}$/', $dimension) !== 1 || $dimensionValue === '' || $dimensionValue === AudienceRow::TOTAL)) {
            throw new \InvalidArgumentException('a total has no dimension and valeur_dimension TOTAL; a breakdown has a dimension code and a value.');
        }
        if (mb_strlen($dimensionValue) > self::MAX_DIMENSION_VALUE || self::hasControlChars($dimensionValue) || self::startsLikeAFormula($dimensionValue)) {
            throw new \InvalidArgumentException('invalid dimension value.');
        }
        // NUMERIC(18, 4): at most 14 integer digits and 4 decimals, so the
        // database never rounds a value silently. Dot decimals only.
        if (preg_match('/^\d{1,14}(\.\d{1,4})?$/', $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('invalid value "%s" (a positive number, dot decimal, at most 4 decimals).', self::clip($value)));
        }
        if (preg_match('/^[a-z_]{1,32}$/', $unit) !== 1) {
            throw new \InvalidArgumentException(sprintf('invalid unit "%s".', self::clip($unit)));
        }
        if (mb_strlen($sourceFile) > self::MAX_SOURCE_FILE || self::hasControlChars($sourceFile)
            || mb_strlen($note) > self::MAX_NOTE || self::hasControlChars($note)
            || self::startsLikeAFormula($sourceFile) || self::startsLikeAFormula($note)) {
            throw new \InvalidArgumentException('fichier_source or note is too long, holds a control character, or starts like a spreadsheet formula.');
        }

        // Decimals stay the validated string: a float would round an
        // 18-digit value before PostgreSQL sees it.
        $number = str_contains($value, '.') ? $value : (int) $value;

        return [$source, new AudienceRow($platform, $metric, $dimension, $dimensionValue, $granularity, $start, $end, $number, $unit, $sourceFile, $note)];
    }

    private static function checkDate(string $date): void
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException(sprintf('invalid date "%s" (expected YYYY-MM-DD).', self::clip($date)));
        }
    }

    /** The published CSV is opened in spreadsheets: no cell may start a formula. */
    private static function startsLikeAFormula(string $text): bool
    {
        return $text !== '' && str_contains('=+-@', $text[0]);
    }

    private static function hasControlChars(string $text): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', $text) === 1 || !mb_check_encoding($text, 'UTF-8');
    }

    /** Error messages quote at most a short, printable excerpt of a field. */
    private static function clip(string $text): string
    {
        $clean = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';

        return strlen($clean) > 40 ? substr($clean, 0, 40) . '...' : $clean;
    }
}
