<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.
 *
 * Copyright (c) 2022-2025 (original work) Open Assessment Technologies SA.
 *
 * @author Andrei Shapiro <andrei.shapiro@taotesting.com>
 */

declare(strict_types=1);

namespace oat\tao\test\unit\models\classes\resources\Service;

use oat\generis\model\data\Ontology;
use oat\oatbox\event\EventManager;
use oat\tao\model\resources\Command\ResourceTransferCommand;
use oat\tao\model\resources\Event\InstanceCopiedEvent;
use oat\tao\model\resources\ResourceTransferResult;
use RuntimeException;
use core_kernel_classes_Class;
use PHPUnit\Framework\TestCase;
use core_kernel_classes_Resource;
use PHPUnit\Framework\MockObject\MockObject;
use oat\tao\model\resources\Service\InstanceCopier;
use oat\tao\model\resources\Contract\InstanceContentCopierInterface;
use oat\tao\model\resources\Contract\InstanceMetadataCopierInterface;

class InstanceCopierTest extends TestCase
{
    private InstanceCopier $sut;
    private InstanceMetadataCopierInterface|MockObject $instanceMetadataCopier;
    private InstanceContentCopierInterface|MockObject $instanceContentCopier;
    private Ontology|MockObject $ontology;
    private EventManager|MockObject $eventManager;

    protected function setUp(): void
    {
        $this->instanceMetadataCopier = $this->createMock(InstanceMetadataCopierInterface::class);
        $this->instanceContentCopier = $this->createMock(InstanceContentCopierInterface::class);
        $this->ontology = $this->createMock(Ontology::class);
        $this->eventManager = $this->createMock(EventManager::class);

        $this->sut = new InstanceCopier($this->instanceMetadataCopier, $this->ontology);
        $this->sut->withEventManager($this->eventManager);
    }

    public function testBulkFamilyOptionDelegatesToTranslationCopyService(): void
    {
        $source = $this->createInstance('original', 'original');
        $copy = $this->createInstance('copy', 'copy');
        $destination = $this->createClass($copy, 'original');
        $this->ontology->method('getResource')->with('original')->willReturn($source);
        $this->ontology->method('getClass')->with('destination')->willReturn($destination);
        $familyCopier = $this->createMock(\oat\tao\model\resources\Service\TranslationCopyService::class);
        $familyCopier->expects($this->once())->method('copy')->with($source, $destination, $this->isType('callable'))
            ->willReturnCallback(static function ($original, $target, $transfer) {
                return $transfer($original, $target, static function (): void {
                });
            });
        $this->instanceMetadataCopier->expects($this->once())->method('copy')->with($source, $copy);
        $sut = new InstanceCopier($this->instanceMetadataCopier, $this->ontology, $familyCopier);

        $result = $sut->transfer(new ResourceTransferCommand(
            'original',
            'destination',
            ResourceTransferCommand::ACL_KEEP_ORIGINAL,
            ResourceTransferCommand::TRANSFER_MODE_COPY,
            [ResourceTransferCommand::OPTION_COPY_TRANSLATIONS => true]
        ));

        $this->assertSame('copy', $result->getDestination());
    }

    /**
     * @dataProvider transferDataProvider
     */
    public function testTransfer(string $originalLabel, string $newLabel, array $transferOptions): void
    {
        $instance = $this->createInstance($originalLabel, 'instanceUri');
        $newInstance = $this->createInstance($newLabel, 'newInstanceUri');
        $destinationClass = $this->createClass($newInstance, $newLabel);

        $this->ontology
            ->expects($this->once())
            ->method('getResource')
            ->willReturn($instance);

        $this->ontology
            ->expects($this->once())
            ->method('getClass')
            ->willReturn($destinationClass);

        $this->instanceMetadataCopier
            ->expects($this->once())
            ->method('copy')
            ->with($instance, $newInstance);

        $this->instanceContentCopier
            ->expects($this->never())
            ->method('copy');

        $this->eventManager
            ->expects($this->once())
            ->method('trigger')
            ->with(new InstanceCopiedEvent('newInstanceUri', 'instanceUri', $transferOptions));

        $this->assertEquals(
            new ResourceTransferResult(
                'newInstanceUri'
            ),
            $this->sut->transfer(
                new ResourceTransferCommand(
                    'instanceUri',
                    'destinationClassUri',
                    ResourceTransferCommand::ACL_KEEP_ORIGINAL,
                    ResourceTransferCommand::TRANSFER_MODE_COPY,
                    $transferOptions
                )
            )
        );
    }

    public function testCopy(): void
    {
        $instance = $this->createInstance('instanceLabel', 'instanceUri');
        $newInstance = $this->createMock(core_kernel_classes_Resource::class);
        $destinationClass = $this->createClass($newInstance);

        $this->instanceMetadataCopier
            ->expects($this->once())
            ->method('copy')
            ->with($instance, $newInstance);

        $this->instanceContentCopier
            ->expects($this->never())
            ->method('copy');

        $this->assertEquals($newInstance, $this->sut->copy($instance, $destinationClass));
    }

    public function testCopyInstanceNotCreated(): void
    {
        $instance = $this->createInstance('instanceLabel', 'instanceUri');
        $destinationClass = $this->createClass(null);

        $this->instanceMetadataCopier
            ->expects($this->never())
            ->method('copy');

        $this->instanceContentCopier
            ->expects($this->never())
            ->method('copy');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'New instance was not created. Original instance uri: instanceUri, ' .
            'destination class uri: destinationClassUri'
        );

        $this->sut->copy($instance, $destinationClass);
    }

    public function testCopyWithInstanceContentCopier(): void
    {
        $instance = $this->createInstance('instanceLabel', 'uri');
        $newInstance = $this->createMock(core_kernel_classes_Resource::class);
        $destinationClass = $this->createClass($newInstance);

        $this->instanceMetadataCopier
            ->expects($this->once())
            ->method('copy')
            ->with($instance, $newInstance);

        $this->instanceContentCopier
            ->expects($this->once())
            ->method('copy')
            ->with($instance, $newInstance);

        $this->sut->withInstanceContentCopier($this->instanceContentCopier);

        $this->assertEquals($newInstance, $this->sut->copy($instance, $destinationClass));
    }

    public function transferDataProvider(): array
    {
        return [
            'Test copy' => [
                'instanceLabel',
                'instanceLabel',
                []
            ],
            'Test copy with increment label option' => [
                'instanceLabel',
                'instanceLabel bis',
                [ResourceTransferCommand::OPTION_INCREMENT_LABEL => true]
            ],
            'Test copy with increment label option (bis)' => [
                'instanceLabel bis',
                'instanceLabel bis 1',
                [ResourceTransferCommand::OPTION_INCREMENT_LABEL => true]
            ],
            'Test copy with increment label option (bis N)' => [
                'instanceLabel bis 1',
                'instanceLabel bis 2',
                [ResourceTransferCommand::OPTION_INCREMENT_LABEL => true]
            ],
            'Test copy with increment label option (multiple bis)' => [
                'instanceLabel bis bis',
                'instanceLabel bis bis 1',
                [ResourceTransferCommand::OPTION_INCREMENT_LABEL => true]
            ],
        ];
    }

    private function createClass(
        ?core_kernel_classes_Resource $newInstance,
        string $newInstanceLabel = 'instanceLabel'
    ): core_kernel_classes_Class {
        $class = $this->createMock(core_kernel_classes_Class::class);
        $class
            ->method('createInstance')
            ->with($newInstanceLabel)
            ->willReturn($newInstance);
        $class
            ->method('getUri')
            ->willReturn('destinationClassUri');

        return $class;
    }

    private function createInstance(string $label, string $uri): core_kernel_classes_Resource
    {
        $instance = $this->createMock(core_kernel_classes_Resource::class);
        $instance
            ->method('getLabel')
            ->willReturn($label);
        $instance
            ->method('getUri')
            ->willReturn($uri);

        return $instance;
    }
}
