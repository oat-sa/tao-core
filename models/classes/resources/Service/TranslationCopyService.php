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

namespace oat\tao\model\resources\Service;

use core_kernel_classes_Class;
use core_kernel_classes_Resource;
use DomainException;
use oat\generis\model\data\Ontology;
use oat\oatbox\session\SessionService;
use oat\tao\model\accessControl\PermissionCheckerInterface;
use oat\tao\model\TaoOntology;
use oat\tao\model\Translation\Query\ResourceTranslationQuery;
use oat\tao\model\Translation\Repository\ResourceTranslationRepository;
use Psr\Log\LoggerInterface;
use Throwable;

class TranslationCopyService
{
    private ResourceTranslationRepository $translations;
    private Ontology $ontology;
    private PermissionCheckerInterface $permissions;
    private SessionService $sessions;
    private LoggerInterface $logger;

    public function __construct(
        ResourceTranslationRepository $translations,
        Ontology $ontology,
        PermissionCheckerInterface $permissions,
        SessionService $sessions,
        LoggerInterface $logger
    ) {
        $this->translations = $translations;
        $this->ontology = $ontology;
        $this->permissions = $permissions;
        $this->sessions = $sessions;
        $this->logger = $logger;
    }

    public function copy(
        core_kernel_classes_Resource $source,
        core_kernel_classes_Class $destination,
        callable $copy
    ): core_kernel_classes_Resource {
        $family = [];
        foreach ($this->translations->find(new ResourceTranslationQuery([$source->getUri()])) as $translation) {
            $family[] = $this->ontology->getResource($translation->getResourceUri());
        }
        $user = $this->sessions->getCurrentSession()->getUser();
        if (!$this->permissions->hasWriteAccess($destination->getUri(), $user)) {
            throw new DomainException('Permission denied to write in the destination class.');
        }
        foreach (array_merge([$source], $family) as $resource) {
            if (!$this->permissions->hasReadAccess($resource->getUri(), $user)) {
                throw new DomainException('Permission denied to copy a resource or related language version.');
            }
        }
        $created = [];
        $track = static function (core_kernel_classes_Resource $resource) use (&$created): void {
            $created[] = $resource;
        };
        try {
            $originalCopy = $copy($source, $destination, $track);
            $origin = $this->ontology->getProperty(TaoOntology::PROPERTY_TRANSLATION_ORIGINAL_RESOURCE_URI);
            foreach ($family as $resource) {
                $translationCopy = $copy($resource, $destination, $track);
                $translationCopy->editPropertyValues($origin, $originalCopy->getUri());
            }

            return $originalCopy;
        } catch (Throwable $exception) {
            foreach (array_reverse($created) as $resource) {
                try {
                    $resource->delete();
                } catch (Throwable $cleanupException) {
                    $this->logger->error('Unable to remove an incomplete language-family copy.', [
                        'uri' => $resource->getUri(),
                        'exception' => $cleanupException,
                    ]);
                }
            }
            throw $exception;
        }
    }
}
