<?php

/**
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; under version 2
 * of the License (non-upgradable).
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\tao\test\unit\actions;

use core_kernel_classes_Class;
use core_kernel_classes_Property;
use core_kernel_classes_Resource;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use tao_actions_RdfController;
use tao_models_classes_ClassService;

class BulkCopyMetadataTest extends TestCase
{
    public function testDiffCombinesAllInstanceTypesAndDeduplicatesProperties(): void
    {
        $destination = $this->createMock(core_kernel_classes_Class::class);
        $typeA = $this->createMock(core_kernel_classes_Class::class);
        $typeB = $this->createMock(core_kernel_classes_Class::class);
        $typeC = $this->createMock(core_kernel_classes_Class::class);
        $item = $this->createMock(core_kernel_classes_Resource::class);
        $item->method('getTypes')->willReturn([$typeA, $typeB]);
        $matchingItem = $this->createMock(core_kernel_classes_Resource::class);
        $matchingItem->method('getTypes')->willReturn([$typeC]);
        $property = $this->createMock(core_kernel_classes_Property::class);
        $property->method('getUri')->willReturn('urn:property');
        $property->method('getLabel')->willReturn('Metadata');
        $service = $this->createMock(tao_models_classes_ClassService::class);
        $service->method('getPropertyDiff')->willReturnCallback(
            fn ($type, $target) => $target === $destination && ($type === $typeA || $type === $typeB)
                ? [$property]
                : []
        );
        $controller = $this->getMockBuilder(tao_actions_RdfController::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getResource', 'getClassService'])
            ->getMockForAbstractClass();
        $controller->method('getResource')->willReturnMap([
            ['urn:item', $item],
            ['urn:matching', $matchingItem],
        ]);
        $controller->method('getClassService')->willReturn($service);
        $method = new ReflectionMethod(tao_actions_RdfController::class, 'getCopyMetadataDiff');
        $method->setAccessible(true);

        $this->assertSame([['label' => 'Metadata']], $method->invoke($controller, ['urn:item'], $destination));
        $this->assertSame([], $method->invoke($controller, ['urn:matching'], $destination));
        $this->assertSame([], $method->invoke($controller, [], $destination));
    }
}
