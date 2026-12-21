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

namespace oat\tao\model\export\Form;

use core_kernel_classes_Resource;
use oat\tao\helpers\Template;
use oat\tao\model\form\Modifier\AbstractFormModifier;
use tao_helpers_form_elements_template_Template;
use tao_helpers_form_Form;
use tao_helpers_form_FormFactory;
use tao_helpers_Uri;

class BulkExportFormModifier extends AbstractFormModifier
{
    public const OPTION_CONTEXT = 'bulkExport';

    private const SUMMARY_NAME = 'exportSelectionSummary';

    public function modify(tao_helpers_form_Form $form, array $options = []): void
    {
        $context = $options[self::OPTION_CONTEXT] ?? null;
        if (!is_array($context)) {
            return;
        }

        $this->addBulkInstancesElement($form, $context);
        $this->addSelectionSummaryElement($form, $context['selection'] ?? null);
    }

    private function addBulkInstancesElement(tao_helpers_form_Form $form, array $context): void
    {
        $uris = [];
        foreach ($context['resources'] as $resource) {
            if ($resource instanceof core_kernel_classes_Resource) {
                $uris[] = tao_helpers_Uri::encode($resource->getUri());
            }
        }

        $instances = tao_helpers_form_FormFactory::getElement('bulkInstances', 'Hidden');
        $instances->setValue(rawurlencode(json_encode($uris)));
        $form->addElement($instances);

        // Preserve the display data when changing the export format re-submits the form.
        if (isset($context['selection']) && is_array($context['selection'])) {
            $selection = tao_helpers_form_FormFactory::getElement('selection', 'Hidden');
            $selection->setValue(rawurlencode(json_encode($context['selection'])));
            $form->addElement($selection);
        }
    }

    private function addSelectionSummaryElement(tao_helpers_form_Form $form, ?array $selection): void
    {
        $selection = $selection ?? [];
        $classes = is_array($selection['classes'] ?? null)
            ? array_values(array_filter($selection['classes'], 'is_array'))
            : [];
        $instances = is_array($selection['instances'] ?? null)
            ? array_values(array_filter($selection['instances'], 'is_array'))
            : [];

        $summary = new tao_helpers_form_elements_template_Template(self::SUMMARY_NAME);
        $summary->setPath(Template::getTemplate('form/exportSelectionSummary.tpl', 'tao'));
        $summary->setVariables([
            'classes' => $classes,
            'instances' => $instances,
            'total' => isset($selection['total']) ? (int)$selection['total'] : count($classes) + count($instances),
        ]);

        $elements = $form->getElements();
        $hasInstances = false;
        foreach ($elements as $index => $element) {
            if ($element->getName() === 'instances') {
                $elements[$index] = $summary;
                $hasInstances = true;
            }
        }

        // Register the display-only element as system data to exclude it from form values.
        $form->addElement($summary, true);
        if (!$hasInstances) {
            $form->createGroup('exportSelection', ' ', [self::SUMMARY_NAME]);

            return;
        }

        $form->setElements($elements);
        $groups = $form->getGroups();
        foreach ($groups as &$group) {
            $group['elements'] = array_map(static function (string $name): string {
                return $name === 'instances' ? self::SUMMARY_NAME : $name;
            }, $group['elements']);
        }
        unset($group);
        $form->setGroups($groups);
    }
}
