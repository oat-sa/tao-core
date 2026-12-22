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
 * Copyright (c) 2022-2023 (original work) Open Assessment Technologies SA.
 *
 * @author Andrei Shapiro <andrei.shapiro@taotesting.com>
 */

declare(strict_types=1);

namespace oat\tao\model\resources\Service;

use core_kernel_classes_Resource;
use InvalidArgumentException;
use core_kernel_classes_Class;
use oat\generis\model\data\Ontology;
use oat\tao\model\resources\Command\ResourceTransferCommand;
use oat\tao\model\resources\Contract\ClassCopierInterface;
use oat\tao\model\resources\Contract\PermissionCopierInterface;
use oat\tao\model\resources\Contract\ClassMetadataCopierInterface;
use oat\tao\model\resources\Contract\ClassMetadataMapperInterface;
use oat\tao\model\resources\Contract\ResourceTransferInterface;
use oat\tao\model\resources\Contract\RootClassesListServiceInterface;
use oat\tao\model\resources\ResourceTransferResult;
use oat\tao\model\TaoOntology;

class ClassCopier implements ClassCopierInterface, ResourceTransferInterface
{
    private RootClassesListServiceInterface $rootClassesListService;
    private ClassMetadataCopierInterface $classMetadataCopier;
    private ResourceTransferInterface $instanceCopier;
    private ClassMetadataMapperInterface $classMetadataMapper;
    private PermissionCopierInterface $permissionCopier;
    private Ontology $ontology;
    private array $copiedClasses = [];
    private bool $assertionCompleted = false;
    private array $sourceTree = [];

    public function __construct(
        RootClassesListServiceInterface $rootClassesListService,
        ClassMetadataCopierInterface $classMetadataCopier,
        ResourceTransferInterface $instanceCopier,
        ClassMetadataMapperInterface $classMetadataMapper,
        Ontology $ontology
    ) {
        $this->rootClassesListService = $rootClassesListService;
        $this->classMetadataCopier = $classMetadataCopier;
        $this->instanceCopier = $instanceCopier;
        $this->classMetadataMapper = $classMetadataMapper;
        $this->ontology = $ontology;
    }

    public function withPermissionCopier(PermissionCopierInterface $permissionCopier): void
    {
        $this->permissionCopier = $permissionCopier;
    }

    /**
     * This method is to be used with tagged_iterator() from service providers
     * (but only the last copier from the iterable is effectively applied).
     */
    public function withPermissionCopiers(iterable $copiers): void
    {
        foreach ($copiers as $copier) {
            $this->withPermissionCopier($copier);
        }
    }

    /**
     * Copy the source class tree to the destination class.
     *
     * When the command includes OPTION_SELECTED_INSTANCE_URIS, only those
     * instances are copied into their corresponding classes in the new tree.
     * Without that option, all non-translation instances are copied.
     *
     * @param ResourceTransferCommand $command Transfer options and source and destination URIs.
     * @return ResourceTransferResult The URI of the copied class.
     */
    public function transfer(ResourceTransferCommand $command): ResourceTransferResult
    {
        $class = $this->ontology->getClass($command->getFrom());
        $destinationClass = $this->ontology->getClass($command->getTo());
        $this->prepareSourceTree($class, $destinationClass);
        $selectedInstanceUris = $command->getOptions()[ResourceTransferCommand::OPTION_SELECTED_INSTANCE_URIS] ?? null;
        $instanceCopyCallback = $command->getOptions()[ResourceTransferCommand::OPTION_INSTANCE_COPY_CALLBACK] ?? null;
        $newClass = $this->doCopy(
            $class,
            $destinationClass,
            $command->keepOriginalAcl(),
            is_array($selectedInstanceUris) ? array_fill_keys($selectedInstanceUris, true) : null,
            is_callable($instanceCopyCallback) ? $instanceCopyCallback : null,
            !empty($command->getOptions()[ResourceTransferCommand::OPTION_COPY_TRANSLATIONS])
        );

        return new ResourceTransferResult($newClass->getUri());
    }

    /**
     * Snapshot and copy a complete class tree into the destination.
     *
     * @param core_kernel_classes_Class $class Source class.
     * @param core_kernel_classes_Class $destinationClass Destination parent class.
     * @return core_kernel_classes_Class The copied class.
     */
    public function copy(
        core_kernel_classes_Class $class,
        core_kernel_classes_Class $destinationClass
    ): core_kernel_classes_Class {
        $this->prepareSourceTree($class, $destinationClass);

        return $this->doCopy($class, $destinationClass);
    }

    /**
     * Copy a snapshot branch, optionally restricting instances and reporting completed copies.
     *
     * @param core_kernel_classes_Class $class Source class.
     * @param core_kernel_classes_Class $destinationClass Destination parent class.
     * @param bool $keepOriginalPermission Whether to retain source permissions.
     * @param array|null $selectedInstanceUris Selected instance URIs indexed as keys, or null for all.
     * @param callable|null $instanceCopyCallback Called with each successfully copied selected URI.
     * @return core_kernel_classes_Class The copied class.
     */
    private function doCopy(
        core_kernel_classes_Class $class,
        core_kernel_classes_Class $destinationClass,
        bool $keepOriginalPermission = true,
        ?array $selectedInstanceUris = null,
        ?callable $instanceCopyCallback = null,
        bool $copyTranslations = false
    ): core_kernel_classes_Class {
        if (in_array($class->getUri(), $this->copiedClasses, true)) {
            return $class;
        }

        $this->assertInSameRootClass($class, $destinationClass);

        $newClass = $destinationClass->createSubClass($class->getLabel());
        $newClassUri = $newClass->getUri();

        $this->copiedClasses[] = $newClassUri;

        $this->classMetadataCopier->copy($class, $newClass);

        if (isset($this->permissionCopier)) {
            $this->permissionCopier->copy(
                $keepOriginalPermission ? $class : $destinationClass,
                $newClass
            );
        }

        foreach ($this->sourceTree[spl_object_id($class)]['instances'] as $instance) {
            if ($selectedInstanceUris !== null && !isset($selectedInstanceUris[$instance->getUri()])) {
                continue;
            }
            if ($selectedInstanceUris === null && $this->isTranslationInstance($instance)) {
                continue;
            }

            $aclMode = $keepOriginalPermission ?
                ResourceTransferCommand::ACL_KEEP_ORIGINAL :
                ResourceTransferCommand::ACL_USE_DESTINATION;

            $this->instanceCopier->transfer(
                new ResourceTransferCommand(
                    $instance->getUri(),
                    $newClassUri,
                    $aclMode,
                    ResourceTransferCommand::TRANSFER_MODE_COPY,
                    $copyTranslations ? [ResourceTransferCommand::OPTION_COPY_TRANSLATIONS => true] : []
                )
            );
            if ($instanceCopyCallback !== null && isset($selectedInstanceUris[$instance->getUri()])) {
                $instanceCopyCallback($instance->getUri());
            }
        }

        foreach ($this->sourceTree[spl_object_id($class)]['children'] as $subClass) {
            if ($selectedInstanceUris !== null && !$this->containsSelection($subClass, $selectedInstanceUris)) {
                continue;
            }
            $this->doCopy(
                $subClass,
                $newClass,
                $keepOriginalPermission,
                $selectedInstanceUris,
                $instanceCopyCallback,
                $copyTranslations
            );
        }

        $this->classMetadataMapper->remove($newClass->getProperties());

        return $newClass;
    }

    /**
     * Reset state and snapshot the source before the destination tree is modified.
     *
     * @param core_kernel_classes_Class $class Root of the source tree.
     * @param core_kernel_classes_Class $destinationClass Destination parent class.
     * @return void
     */
    private function prepareSourceTree(
        core_kernel_classes_Class $class,
        core_kernel_classes_Class $destinationClass
    ): void {
        $this->sourceTree = [];
        $this->copiedClasses = [];
        $this->assertionCompleted = false;
        $this->assertInSameRootClass($class, $destinationClass);
        $this->snapshotSourceTree($class);
    }

    /**
     * Capture instances and children recursively so newly created classes are not traversed.
     *
     * @param core_kernel_classes_Class $class Source branch to capture.
     * @return void
     */
    private function snapshotSourceTree(core_kernel_classes_Class $class): void
    {
        $uri = spl_object_id($class);
        if (isset($this->sourceTree[$uri])) {
            return;
        }
        $this->sourceTree[$uri] = [
            'instances' => $class->getInstances(),
            'children' => $class->getSubClasses(),
        ];
        foreach ($this->sourceTree[$uri]['children'] as $child) {
            $this->snapshotSourceTree($child);
        }
    }

    /**
     * Determine whether a source branch contains a selected instance.
     *
     * @param core_kernel_classes_Class $class Source branch to inspect.
     * @param array $selection Selected instance URIs indexed as keys.
     * @return bool Whether the branch contains a selected instance.
     */
    private function containsSelection(core_kernel_classes_Class $class, array $selection): bool
    {
        foreach ($this->sourceTree[spl_object_id($class)]['instances'] as $instance) {
            if (isset($selection[$instance->getUri()])) {
                return true;
            }
        }
        foreach ($this->sourceTree[spl_object_id($class)]['children'] as $child) {
            if ($this->containsSelection($child, $selection)) {
                return true;
            }
        }

        return false;
    }

    private function assertInSameRootClass(
        core_kernel_classes_Class $class,
        core_kernel_classes_Class $destinationClass
    ): void {
        if ($this->assertionCompleted) {
            return;
        }

        foreach ($this->rootClassesListService->list() as $rootClass) {
            if (
                ($class->equals($rootClass) || $class->isSubClassOf($rootClass))
                && !$destinationClass->equals($rootClass)
                && !$destinationClass->isSubClassOf($rootClass)
            ) {
                throw new InvalidArgumentException(
                    sprintf(
                        'Selected class (%s) and destination class (%s) must be in the same root class (%s).',
                        $class->getUri(),
                        $destinationClass->getUri(),
                        $rootClass->getUri()
                    )
                );
            }
        }

        $this->assertionCompleted = true;
    }

    private function isTranslationInstance(core_kernel_classes_Resource $instance): bool
    {
        $originalProperty = $instance->getProperty(TaoOntology::PROPERTY_TRANSLATION_ORIGINAL_RESOURCE_URI);

        return $originalProperty && !empty($instance->getOnePropertyValue($originalProperty));
    }
}
