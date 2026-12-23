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

namespace oat\tao\test\unit\models\classes\export\Form;

use core_kernel_classes_Resource;
use common_cache_Cache;
use common_ext_Extension;
use common_ext_ExtensionsManager;
use common_persistence_InMemoryKvDriver;
use common_persistence_KeyValuePersistence;
use oat\oatbox\service\ServiceManager;
use oat\tao\model\export\Form\BulkExportFormModifier;
use oat\tao\model\export\ServiceProvider\ExportServiceProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use tao_helpers_form_FormElement;
use tao_helpers_form_FormFactory;
use tao_helpers_form_xhtml_Form;
use tao_helpers_Uri;

class BulkExportFormModifierTest extends TestCase
{
    private BulkExportFormModifier $sut;
    private ServiceManager $previousServiceManager;

    public function setUp(): void
    {
        $this->previousServiceManager = ServiceManager::getServiceManager();
        $cache = $this->createMock(common_cache_Cache::class);
        $cache->method('get')->willReturn([]);
        $extension = $this->createMock(common_ext_Extension::class);
        $extension->method('getConstant')->with('DIR_VIEWS')->willReturn(dirname(__DIR__, 6) . '/views/');
        $extensions = $this->createMock(common_ext_ExtensionsManager::class);
        $extensions->method('getExtensionById')->with('tao')->willReturn($extension);
        $config = new common_persistence_KeyValuePersistence(new common_persistence_InMemoryKvDriver(), []);
        $config->set(common_cache_Cache::SERVICE_ID, $cache);
        $config->set(common_ext_ExtensionsManager::SERVICE_ID, $extensions);
        ServiceManager::setServiceManager(new ServiceManager($config));
        $this->sut = new BulkExportFormModifier();
    }

    public function tearDown(): void
    {
        ServiceManager::setServiceManager($this->previousServiceManager);
    }

    public function testModifierCanBeResolvedFromExportServiceProvider(): void
    {
        $container = new ContainerBuilder();
        $instanceof = [];
        $configurator = new ContainerConfigurator(
            $container,
            new PhpFileLoader($container, new FileLocator()),
            $instanceof,
            __FILE__,
            __FILE__
        );
        (new ExportServiceProvider())($configurator);
        $container->compile();

        $this->assertInstanceOf(BulkExportFormModifier::class, $container->get(BulkExportFormModifier::class));
    }

    public function testLeavesOrdinaryExportsUnchanged(): void
    {
        $form = $this->createForm();
        $elements = $form->getElements();
        $groups = $form->getGroups();

        $this->sut->modify($form);

        $this->assertSame($elements, $form->getElements());
        $this->assertSame($groups, $form->getGroups());
    }

    public function testReplacesGroupedChooserWithoutChangingOrderOrGroupMetadata(): void
    {
        $form = $this->createForm();
        $form->createGroup('resources', 'Resources', ['before', 'instances', 'after'], ['cssClass' => 'custom']);
        $groups = $form->getGroups();
        $groups['resources']['elements'] = ['before', 'exportSelectionSummary', 'after'];

        $this->sut->modify($form, $this->getOptions());

        $this->assertSame($groups, $form->getGroups());
        $this->assertSame(
            ['before', 'exportSelectionSummary', 'after', 'bulkInstances', 'selection'],
            $this->getElementNames($form)
        );
        $this->assertArrayNotHasKey('exportSelectionSummary', $form->getValues());
        $this->assertArrayNotHasKey('instances', $form->getValues());
    }

    public function testReplacesUngroupedChooserInPlace(): void
    {
        $form = $this->createForm();

        $this->sut->modify($form, $this->getOptions());

        $this->assertSame([], $form->getGroups());
        $this->assertSame(
            ['before', 'exportSelectionSummary', 'after', 'bulkInstances', 'selection'],
            $this->getElementNames($form)
        );
    }

    public function testAddsDedicatedGroupWhenExporterHasNoChooser(): void
    {
        $form = new tao_helpers_form_xhtml_Form('exportChooser');

        $this->sut->modify($form, $this->getOptions());

        $this->assertSame(['exportSelectionSummary'], $form->getGroups()['exportSelection']['elements']);
        $this->assertSame(' ', $form->getGroups()['exportSelection']['title']);
    }

    public function testPreservesBulkPayloadAndSelectionAcrossRebuildingForm(): void
    {
        $options = $this->getOptions();
        $resource = $this->createMock(core_kernel_classes_Resource::class);
        $resource->method('getUri')->willReturn('http://example.test/resource#1');
        $options[BulkExportFormModifier::OPTION_CONTEXT]['resources'] = [$resource];

        foreach (['first-format', 'second-format'] as $name) {
            $form = new tao_helpers_form_xhtml_Form($name);
            $this->sut->modify($form, $options);

            $this->assertSame(
                [tao_helpers_Uri::encode($resource->getUri())],
                json_decode(rawurldecode($form->getElement('bulkInstances')->getRawValue()), true)
            );
            $this->assertSame(
                $options[BulkExportFormModifier::OPTION_CONTEXT]['selection'],
                json_decode(rawurldecode($form->getElement('selection')->getRawValue()), true)
            );
        }
    }

    public function testTemplateEscapesSelectionAndIgnoresMalformedLists(): void
    {
        $form = $this->createForm();
        $options = $this->getOptions();
        $options[BulkExportFormModifier::OPTION_CONTEXT]['selection'] = [
            'classes' => 'invalid',
            'instances' => [null, ['label' => '<script>alert("x")</script>', 'classLabel' => 'A & B']],
        ];

        $this->sut->modify($form, $options);
        $html = $form->getElement('exportSelectionSummary')->render();

        $this->assertStringContainsString('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', $html);
        $this->assertStringContainsString('A &amp; B', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('selection-summary-classes', $html);
    }

    private function createForm(): tao_helpers_form_xhtml_Form
    {
        $form = new tao_helpers_form_xhtml_Form('exportChooser');
        foreach (['before', 'instances', 'after'] as $name) {
            $form->addElement(tao_helpers_form_FormFactory::getElement($name, 'Free'));
        }

        return $form;
    }

    private function getElementNames(tao_helpers_form_xhtml_Form $form): array
    {
        return array_map(static function (tao_helpers_form_FormElement $element): string {
            return $element->getName();
        }, $form->getElements());
    }

    private function getOptions(): array
    {
        return [BulkExportFormModifier::OPTION_CONTEXT => [
            'resources' => [],
            'selection' => ['classes' => [], 'instances' => [['label' => 'Resource']], 'total' => 1],
        ]];
    }
}
