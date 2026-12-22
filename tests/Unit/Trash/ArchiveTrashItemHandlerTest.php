<?php

declare(strict_types=1);

namespace Manuxi\SuluArchiveBundle\Tests\Unit\Trash;

use Manuxi\SuluArchiveBundle\Entity\Archive;
use Manuxi\SuluArchiveBundle\Repository\ArchiveRepository;
use Manuxi\SuluArchiveBundle\Trash\ArchiveTrashItemHandler;
use PHPUnit\Framework\TestCase;
use Sulu\Bundle\ActivityBundle\Application\Collector\DomainEventCollectorInterface;
use Sulu\Bundle\TrashBundle\Domain\Model\TrashItemInterface;
use Sulu\Bundle\TrashBundle\Domain\Repository\TrashItemRepositoryInterface;
use Sulu\Content\Application\ContentMerger\ContentMergerInterface;
use Sulu\Content\Application\ContentNormalizer\ContentNormalizerInterface;

class ArchiveTrashItemHandlerTest extends TestCase
{
    public function testRestoreKeepsTheUuidOfTheDeletedArchive(): void
    {
        $added = null;
        $repository = $this->createStub(ArchiveRepository::class);
        $repository->method('findByUuid')->willReturn(null);
        $repository->method('add')->willReturnCallback(static function (Archive $archive) use (&$added): void {
            $added = $archive;
        });

        $trashItem = $this->createStub(TrashItemInterface::class);
        $trashItem->method('getResourceId')->willReturn('0190c0de-0000-7000-8000-000000000001');
        $trashItem->method('getRestoreData')->willReturn(['dimensionContents' => []]);

        $handler = new ArchiveTrashItemHandler(
            $this->createStub(TrashItemRepositoryInterface::class),
            $repository,
            $this->createStub(ContentNormalizerInterface::class),
            $this->createStub(ContentMergerInterface::class),
            [],
            $this->createStub(DomainEventCollectorInterface::class),
        );

        $restored = $handler->restore($trashItem);

        $this->assertInstanceOf(Archive::class, $restored);
        $this->assertSame($restored, $added);
        $this->assertSame('0190c0de-0000-7000-8000-000000000001', $restored->getUuid());
    }
}
