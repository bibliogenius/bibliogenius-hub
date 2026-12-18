<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Audience;

use App\Service\Audience\StoreAudienceFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The store figures file built on the maintainer's machine is checked line
 * by line before anything is stored: one bad line refuses the whole file.
 */
final class StoreAudienceFileTest extends TestCase
{
    private const HEADER = 'date_debut,date_fin,granularite,source,plateforme,metrique,dimension,valeur_dimension,valeur,unite,fichier_source,note';

    private const PLAY = '2026-12-01,2026-12-01,jour,google_play,android,play_acquisitions_appareils,,TOTAL,3,appareils,stats/installs/installs_com.bibliogenius.app_202612_overview.csv,';
    private const APPLE = '2026-12-01,2026-12-01,jour,app_store,ios_ipados_macos,apple_taux_accord_partage,,TOTAL,1.61,pourcent,App Store Opt-in,"Users Opting-In / Downloading Users, x 100"';

    public function testValidFileGivesOneRowPerLineGroupedBySource(): void
    {
        $bySource = StoreAudienceFile::parse(self::HEADER . "\n" . self::PLAY . "\n" . self::APPLE . "\n");

        self::assertSame(['google_play', 'app_store'], array_keys($bySource));
        $play = $bySource['google_play'][0];
        self::assertSame('play_acquisitions_appareils', $play->metric);
        self::assertSame(3, $play->value);
        self::assertSame('jour', $play->granularity);
        self::assertSame('stats/installs/installs_com.bibliogenius.app_202612_overview.csv', $play->sourceFile);

        $apple = $bySource['app_store'][0];
        self::assertSame('1.61', $apple->value);
        self::assertSame('ios_ipados_macos', $apple->platform);
        self::assertSame('Users Opting-In / Downloading Users, x 100', $apple->note);
    }

    public function testCountryAndDeviceBreakdownsAreAccepted(): void
    {
        $bySource = StoreAudienceFile::parse(self::HEADER . "\n"
            . "2026-12-01,2026-12-01,jour,google_play,android,play_acquisitions_appareils,pays,FR,2,appareils,x.csv,\n"
            . "2026-12-01,2026-12-01,jour,app_store,ios_ipados_macos,apple_mises_a_jour,appareil,Mac,12,installations,App Store Downloads,\n");

        self::assertSame('FR', $bySource['google_play'][0]->dimensionValue);
        self::assertSame('appareil', $bySource['app_store'][0]->dimension);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidFiles(): iterable
    {
        $ok = self::HEADER . "\n" . self::PLAY . "\n";
        yield 'empty file' => ['', 'header'];
        yield 'other header' => [str_replace('note', 'notes', self::HEADER) . "\n" . self::PLAY . "\n", 'header'];
        yield 'header only' => [self::HEADER . "\n", 'no data row'];
        yield 'hub source' => [$ok . '2026-12-01,2026-12-01,instantane,hub,toutes,hub_profils_inscrits,,TOTAL,513,profils,x,' . "\n", 'app:audience:snapshot'];
        yield 'unknown source' => [$ok . str_replace('google_play', 'microsoft_store', self::PLAY) . "\n", 'source'];
        yield 'unknown metric' => [$ok . str_replace('play_acquisitions_appareils', 'play_made_up', self::PLAY) . "\n", 'metric'];
        yield 'apple code under google_play' => [$ok . str_replace('play_acquisitions_appareils', 'apple_impressions', self::PLAY) . "\n", 'metric'];
        yield 'wrong platform' => [$ok . str_replace(',android,', ',ios_ipados_macos,', self::PLAY) . "\n", 'platform'];
        yield 'invalid date' => [$ok . str_replace('2026-12-01,2026-12-01', '2026-02-30,2026-02-30', self::PLAY) . "\n", 'date'];
        yield 'french date' => [$ok . str_replace('2026-12-01,2026-12-01', '01/12/2026,01/12/2026', self::PLAY) . "\n", 'date'];
        yield 'end before start' => [$ok . str_replace('2026-12-01,2026-12-01,jour', '2026-12-02,2026-12-01,periode', self::PLAY) . "\n", 'date'];
        yield 'day spanning two dates' => [$ok . str_replace('2026-12-01,2026-12-01', '2026-12-01,2026-12-02', self::PLAY) . "\n", 'jour'];
        yield 'decimal comma' => [$ok . str_replace(',TOTAL,3,', ',TOTAL,"1,5",', self::PLAY) . "\n", 'value'];
        yield 'not a number' => [$ok . str_replace(',TOTAL,3,', ',TOTAL,n/a,', self::PLAY) . "\n", 'value'];
        yield 'empty value' => [$ok . str_replace(',TOTAL,3,', ',TOTAL,,', self::PLAY) . "\n", 'value'];
        yield 'negative value' => [$ok . str_replace(',TOTAL,3,', ',TOTAL,-3,', self::PLAY) . "\n", 'value'];
        yield 'five decimals' => [$ok . str_replace(',TOTAL,3,', ',TOTAL,1.23456,', self::PLAY) . "\n", 'value'];
        yield 'unknown granularity' => [$ok . str_replace(',jour,', ',instantane,', self::PLAY) . "\n", 'granularity'];
        yield 'missing column' => [$ok . substr(self::PLAY, 0, -1) . "\n", 'columns'];
        yield 'total under a dimension' => [$ok . str_replace(',,TOTAL,', ',pays,,', self::PLAY) . "\n", 'dimension'];
        yield 'formula in a dimension value' => [$ok . str_replace(',,TOTAL,', ',pays,=HYPERLINK("x"),', self::PLAY) . "\n", 'dimension value'];
        yield 'formula in the note' => [$ok . self::PLAY . '@SUM(A1)' . "\n", 'formula'];
        yield 'duplicate figure' => [$ok . self::PLAY . "\n", 'twice'];
    }

    #[DataProvider('invalidFiles')]
    public function testOneInvalidLineRefusesTheWholeFile(string $content, string $expected): void
    {
        try {
            StoreAudienceFile::parse($content);
            self::fail('The file should have been refused.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($expected, $e->getMessage());
        }
    }

    public function testTheErrorNamesTheLine(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Line 3:');

        StoreAudienceFile::parse(self::HEADER . "\n" . self::PLAY . "\n" . str_replace('play_acquisitions_appareils', 'nope', self::PLAY) . "\n");
    }
}
