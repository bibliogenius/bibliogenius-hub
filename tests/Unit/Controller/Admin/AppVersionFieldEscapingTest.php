<?php

declare(strict_types=1);

namespace App\Tests\Unit\Controller\Admin;

use App\Controller\Admin\LibraryProfileCrudController;
use App\Controller\Admin\RegistrationFailureCrudController;
use App\Repository\LibraryProfileRepository;
use App\Service\DirectoryService;
use Doctrine\DBAL\Connection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * EasyAdmin prints the string returned by a formatValue() callable as raw
 * HTML. The app version is sent by the libraries, so the callable has to
 * escape it: the filter of the API must not be the only protection.
 */
final class AppVersionFieldEscapingTest extends TestCase
{
    #[DataProvider('controllers')]
    public function testTheAppVersionIsEscaped(string $controller, string $placeholder): void
    {
        $format = $this->appVersionFormatter($this->controller($controller));

        self::assertSame('&lt;b title=&quot;x&quot;&gt;1&lt;/b&gt;', $format('<b title="x">1</b>'));
        self::assertSame('1.7.1+460', $format('1.7.1+460'));
        self::assertSame($placeholder, $format(null));
        self::assertSame($placeholder, $format(''));
    }

    /** @return iterable<string, array{string, string}> */
    public static function controllers(): iterable
    {
        yield 'library profiles' => [LibraryProfileCrudController::class, '-'];
        yield 'registration failures' => [RegistrationFailureCrudController::class, '—'];
    }

    private function controller(string $class): AbstractCrudController
    {
        return $class === LibraryProfileCrudController::class
            ? new LibraryProfileCrudController(
                $this->createStub(LibraryProfileRepository::class),
                $this->createStub(DirectoryService::class),
            )
            : new RegistrationFailureCrudController($this->createStub(Connection::class));
    }

    private function appVersionFormatter(AbstractCrudController $controller): callable
    {
        foreach ($controller->configureFields(Crud::PAGE_INDEX) as $field) {
            $dto = $field->getAsDto();
            if ($dto->getProperty() === 'appVersion') {
                $format = $dto->getFormatValueCallable();
                self::assertNotNull($format);

                return $format;
            }
        }

        self::fail('The appVersion field is missing.');
    }
}
