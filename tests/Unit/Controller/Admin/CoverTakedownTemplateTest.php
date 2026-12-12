<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller\Admin;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * Freezes what the cover takedown page shows for an encrypted cover
 * (ADR-077 D1): no image, since the bytes are not one, a notice in its
 * place, and the same removal form, which needs the two ids only.
 *
 * Renders the real template; only its back office layout and the two
 * framework functions it calls are replaced.
 */
final class CoverTakedownTemplateTest extends TestCase
{
    private const NODE_ID = '94df3033-4a30-4307-8b82-1c5941474b99';
    private const BOOK_ID = '019f09b8-4a66-703e-ac96-7054b37b83d0';

    /**
     * @param array<string, mixed> $match
     */
    private function render(array $match): string
    {
        $twig = new Environment(
            new ChainLoader([
                new ArrayLoader(['@EasyAdmin/page/content.html.twig' => '{% block main %}{% endblock %}']),
                new FilesystemLoader(dirname(__DIR__, 4) . '/templates'),
            ]),
            ['strict_variables' => true, 'autoescape' => 'html'],
        );
        $twig->addFunction(new TwigFunction(
            'path',
            static fn (string $name, array $parameters = []): string => '/' . $name . '?' . http_build_query($parameters),
        ));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => 'token'));

        return $twig->render('admin/cover_takedown.html.twig', [
            'query' => '/api/directory/' . self::NODE_ID . '/covers/' . self::BOOK_ID,
            'result' => ['kind' => 'url', 'matches' => [$match + [
                'node_id' => self::NODE_ID,
                'book_id' => self::BOOK_ID,
                'library' => 'Library A',
                'title' => null,
                'stored' => true,
                'encrypted' => false,
                'blocked' => false,
            ]]],
            'blocks' => [],
            'csrf_id' => 'cover-takedown',
        ]);
    }

    private static function assertOffersTheRemoval(string $html): void
    {
        self::assertStringContainsString('action="/admin_cover_takedown_block?"', $html);
        self::assertStringContainsString('name="node_id" value="' . self::NODE_ID . '"', $html);
        self::assertStringContainsString('name="book_id" value="' . self::BOOK_ID . '"', $html);
        self::assertStringContainsString('Remove from the directory', $html);
    }

    public function testAnEncryptedCoverIsNotDisplayedAndCanStillBeRemoved(): void
    {
        $html = $this->render(['encrypted' => true]);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('api_directory_cover_get', $html);
        self::assertStringContainsString('Encrypted, not viewable', $html);
        self::assertOffersTheRemoval($html);
    }

    public function testAClearCoverIsStillDisplayed(): void
    {
        $html = $this->render(['encrypted' => false]);

        self::assertStringContainsString('<img src="/api_directory_cover_get?', $html);
        self::assertStringNotContainsString('Encrypted, not viewable', $html);
        self::assertOffersTheRemoval($html);
    }

    public function testACoverWithNoStoredFileShowsNeitherImageNorEncryptedNotice(): void
    {
        $html = $this->render(['stored' => false]);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('Encrypted, not viewable', $html);
        self::assertStringContainsString('No file stored', $html);
        self::assertOffersTheRemoval($html);
    }
}
