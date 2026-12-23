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
 * Foundation, Inc., 31 Milk St # 960789 Boston, MA 02196 USA.
 *
 * Copyright (c) 2026 (original work) Open Assessment Technologies SA;
 */

declare(strict_types=1);

namespace oat\tao\test\unit\model\resources\Service;

use core_kernel_classes_Class;
use core_kernel_classes_Resource;
use common_session_Session;
use DomainException;
use oat\generis\model\data\Ontology;
use oat\oatbox\session\SessionService;
use oat\oatbox\user\User;
use oat\tao\model\accessControl\PermissionCheckerInterface;
use oat\tao\model\resources\Service\TranslationCopyService;
use oat\tao\model\Translation\Entity\ResourceCollection;
use oat\tao\model\Translation\Entity\ResourceTranslation;
use oat\tao\model\Translation\Repository\ResourceTranslationRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

class TranslationCopyServiceTest extends TestCase
{
    private TranslationCopyService $sut;
    private Ontology $ontology;
    private PermissionCheckerInterface $permissions;
    private core_kernel_classes_Resource $source;
    private core_kernel_classes_Resource $translation;
    private core_kernel_classes_Class $destination;

    public function setUp(): void
    {
        $this->ontology = $this->createMock(Ontology::class);
        $this->permissions = $this->createMock(PermissionCheckerInterface::class);
        $this->permissions->method('hasWriteAccess')->willReturn(true);
        $repository = $this->createMock(ResourceTranslationRepository::class);
        $repository->method('find')->willReturn(new ResourceCollection(new ResourceTranslation('translation', 'FR')));
        $this->source = $this->resource('original');
        $this->translation = $this->resource('translation');
        $this->source->expects($this->never())->method('delete');
        $this->translation->expects($this->never())->method('delete');
        $this->source->expects($this->never())->method('editPropertyValues');
        $this->translation->expects($this->never())->method('editPropertyValues');
        $this->ontology->method('getResource')->with('translation')->willReturn($this->translation);
        $this->destination = $this->createMock(core_kernel_classes_Class::class);
        $this->destination->method('getUri')->willReturn('destination');
        $session = $this->createMock(common_session_Session::class);
        $session->method('getUser')->willReturn($this->createMock(User::class));
        $sessions = $this->createMock(SessionService::class);
        $sessions->method('getCurrentSession')->willReturn($session);
        $this->sut = new TranslationCopyService(
            $repository,
            $this->ontology,
            $this->permissions,
            $sessions,
            $this->createMock(LoggerInterface::class)
        );
    }

    public function testCopiesAndRelinksLanguageFamilyInDestinationWithoutChangingOriginals(): void
    {
        $this->permissions->method('hasReadAccess')->willReturn(true);
        $originalCopy = $this->resource('original-copy');
        $translationCopy = $this->resource('translation-copy');
        $origin = $this->createMock(\core_kernel_classes_Property::class);
        $this->ontology->method('getProperty')->willReturn($origin);
        $translationCopy->expects($this->once())->method('editPropertyValues')->with($origin, 'original-copy');
        $calls = [];
        $result = $this->sut->copy($this->source, $this->destination, function (
            $source,
            $destination,
            $track
        ) use (
            &$calls,
            $originalCopy,
            $translationCopy
        ) {
            $this->assertSame($this->destination, $destination);
            $calls[] = $source->getUri();
            $copy = $source === $this->source ? $originalCopy : $translationCopy;
            $track($copy);

            return $copy;
        });

        $this->assertSame(['original', 'translation'], $calls);
        $this->assertSame($originalCopy, $result);
    }

    public function testDeniedLanguageVersionPreventsAnyCopy(): void
    {
        $this->permissions->method('hasReadAccess')->willReturnCallback(static fn($id) => $id !== 'translation');
        $this->expectException(DomainException::class);
        $this->sut->copy($this->source, $this->destination, function () {
            $this->fail('Family permissions must be checked before copying.');
        });
    }

    public function testFailureRemovesAllCreatedCopiesIncludingIncompleteTranslation(): void
    {
        $this->permissions->method('hasReadAccess')->willReturn(true);
        $originalCopy = $this->resource('original-copy');
        $translationCopy = $this->resource('translation-copy');
        $originalCopy->expects($this->once())->method('delete');
        $translationCopy->expects($this->once())->method('delete');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('content copy failed');
        $this->sut->copy($this->source, $this->destination, function (
            $source,
            $destination,
            $track
        ) use (
            $originalCopy,
            $translationCopy
        ) {
            $copy = $source === $this->source ? $originalCopy : $translationCopy;
            $track($copy);
            if ($source === $this->translation) {
                throw new RuntimeException('content copy failed');
            }

            return $copy;
        });
    }

    private function resource(string $uri): core_kernel_classes_Resource
    {
        $resource = $this->createMock(core_kernel_classes_Resource::class);
        $resource->method('getUri')->willReturn($uri);

        return $resource;
    }
}
